/**
 * Settings → API Providers (plan §21.5, §21.10: a tab that saves on its own), ported from Flareo AI 1.1's
 * ProvidersScreen (D8, D27, D30) onto Sigma's admin kit. Every provider's key and connection in one place: the key by where it comes from (wp-config.php, saved here,
 * WordPress Connectors, a filter), a service's connection, "Used by" (the AI agent), Test and Load models (admin clicks
 * only: nothing here calls a provider by itself). Each OpenAI-compatible service is its own provider, and Custom
 * (OpenAI-compatible) can be added several times (custom-<n>). Saves go to /admin/providers/*, never /admin/settings.
 * Left out on purpose (§21.1): a spend cap and embeddings.
 */
import { useEffect, useMemo, useState, type MutableRefObject, type ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { del, errorText, get, post, type ApiError } from './api';
import { ADD_HINT, ADD_LABEL, ProviderMark, isCustom, isNative, labelOf, priceNote } from './Providers';
import { Select, modelOptions } from './Select';
import type { ProviderConnection, ProviderInfo, ProviderKey, ProviderModel, ProviderTest, ProviderUse } from './types';
import { Icon, LoadError, Modal, Notice, ResultNotice, Row, SkeletonRows, Spinner, type ActionResult } from './ui';

type Connection = Required< Pick< ProviderConnection, 'base_url' | 'api_version' | 'deployment' | 'name' > >;
const NO_CONNECTION: Connection = { base_url: '', api_version: '', deployment: '', name: '' };
const CONN_FIELDS = Object.keys( NO_CONNECTION ) as ( keyof Connection )[];

/** "Add provider" → Custom: a new entry the server names custom-<n> on save (POST /admin/providers/custom). */
const NEW_CUSTOM = 'custom';
/** Keyless services on this server (no key field at all). */
const LOCAL = [ 'ollama', 'lmstudio' ];
/** §21.3: the providers with a wp-config constant of their own (SIGMA_{ID}_KEY). Custom, Ollama and LM Studio have none. */
const HAS_CONSTANT = [ 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure' ];
const constantOf = ( id: string ) => `SIGMA_${ id.toUpperCase() }_KEY`;
const hostConstantOf = ( id: string ) => `SIGMA_${ id.toUpperCase() }_HOST`;

/** Where to get each key. Links open in a new tab. */
const KEY_LINK: Record< string, [ string, string ] > = {
	anthropic: [ __( 'Get a key in the <a>Claude Console</a>.', 'sigma' ), 'https://platform.claude.com/settings/keys' ],
	openai: [ __( 'Get a key on the <a>OpenAI API keys page</a>.', 'sigma' ), 'https://platform.openai.com/api-keys' ],
	google: [ __( 'Get a key in <a>Google AI Studio</a>.', 'sigma' ), 'https://aistudio.google.com/apikey' ],
	openrouter: [ __( 'Get a key on <a>OpenRouter\'s Keys page</a>.', 'sigma' ), 'https://openrouter.ai/keys' ],
	mistral: [ __( 'Get a key in the <a>Mistral console</a>.', 'sigma' ), 'https://console.mistral.ai/api-keys' ],
	xai: [ __( 'Get a key in the <a>xAI console</a>.', 'sigma' ), 'https://console.x.ai' ],
	perplexity: [ __( 'Get a key in the <a>Perplexity API console</a>.', 'sigma' ), 'https://console.perplexity.ai' ],
};
const KEY_NOTE: Record< string, string > = {
	azure: __( 'In the Azure portal, open your Azure OpenAI resource, then Keys and Endpoint.', 'sigma' ),
	ollama: __( 'Runs on this server, so no key is needed. Ollama must be running on port 11434.', 'sigma' ),
	lmstudio: __( 'Runs on this server, so no key is needed. Start LM Studio\'s local server on port 1234.', 'sigma' ),
};
function KeyHint( { id }: { id: string } ) {
	const link = KEY_LINK[ id ];
	if ( ! link ) return KEY_NOTE[ id ] ? <p className="setting__note">{ KEY_NOTE[ id ] }</p> : null;
	return (
		<p className="setting__note">
			{ createInterpolateElement( link[ 0 ], {
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text comes from the string.
				a: <a href={ link[ 1 ] } target="_blank" rel="noopener noreferrer" />,
			} ) }
		</p>
	);
}

/** Sigma has one user of a provider: the AI agent (§21.5). */
const featureName = ( u: ProviderUse ) => ( u.feature === 'agent' ? __( 'AI agent', 'sigma' ) : u.feature );

/** A base URL's host, lowercased ('' when it has none). */
const hostOf = ( url = '' ) => {
	try {
		return new URL( url.trim() ).hostname.toLowerCase();
	} catch {
		return '';
	}
};

/**
 * A base URL's origin as the server compares it (Providers::url_origin, #16): scheme, host and port, with the default
 * port filled in. Any change of it clears a saved key ('' when the URL has no host).
 */
const originOf = ( url = '' ) => {
	try {
		const u = new URL( url.trim() );
		if ( ! u.hostname ) return '';
		const port = u.port || ( u.protocol === 'http:' ? '80' : '443' );
		return `${ u.protocol }//${ u.hostname.toLowerCase() }:${ port }`;
	} catch {
		return '';
	}
};

/** Set up = the agent could pick it, or its key needs pasting again. A Custom entry stays until it's deleted; Azure
 *  counts once it has its address (it isn't complete without a deployment). */
const isSetUp = ( p: ProviderInfo ) =>
	p.key?.source === 'unreadable' || !! ( p.configured ?? p.ready ?? p.key?.set ) || isCustom( p.id ) || ( p.id === 'azure' && !! p.connection?.base_url );

/** The card for a Custom entry that isn't saved yet. */
const newCustom = (): ProviderInfo => ( {
	id: NEW_CUSTOM as ProviderInfo[ 'id' ],
	kind: 'custom',
	label: __( 'Custom (OpenAI-compatible)', 'sigma' ),
	needs_key: false,
	connection: { base_url: '', base_url_editable: true, name: '' },
} );

/** "5 mins ago" (like human_time_diff), from the server's ISO time. */
const ago = ( iso: string ) => {
	const s = Math.max( 0, ( Date.now() - Date.parse( iso ) ) / 1000 );
	if ( ! Number.isFinite( s ) || s < 60 ) return __( 'just now', 'sigma' );
	const [ n, unit ] = s < 3600 ? [ s / 60, 'm' ] : s < 86400 ? [ s / 3600, 'h' ] : [ s / 86400, 'd' ];
	const k = Math.round( n );
	/* translators: %s: a number. */
	return sprintf( unit === 'm' ? _n( '%s min ago', '%s mins ago', k, 'sigma' ) : unit === 'h' ? _n( '%s hour ago', '%s hours ago', k, 'sigma' ) : _n( '%s day ago', '%s days ago', k, 'sigma' ), String( k ) );
};

/** "••••abcd". */
const dots = ( last4: string ) => ( last4 ? `••••${ last4 }` : '' );

/**
 * The row's status (§21.4): where the key comes from and its last four characters. An upgraded site's key shows as
 * "Connected · ••••abcd" with no test needed; a failed test or an unreadable key says so.
 */
function StatusBadge( { info }: { info: ProviderInfo } ) {
	const k = info.key;
	const t = info.test;
	let kind = ' badge--success';
	let text: string;
	if ( k?.source === 'unreadable' ) {
		kind = ' badge--danger';
		text = __( 'Key unreadable', 'sigma' );
	} else if ( t && ! t.ok ) {
		kind = ' badge--danger';
		text = __( 'Test failed', 'sigma' );
	} else if ( k?.source === 'constant' ) {
		text = [ __( 'From wp-config.php', 'sigma' ), dots( k.last4 ) ].filter( Boolean ).join( ' · ' );
	} else if ( k?.source === 'connectors' ) {
		text = [ __( 'From Connectors', 'sigma' ), dots( k.last4 ) ].filter( Boolean ).join( ' · ' );
	} else if ( k?.source === 'filter' ) {
		text = __( 'From a filter', 'sigma' );
	} else if ( k?.set ) {
		text = [ __( 'Connected', 'sigma' ), dots( k.last4 ) ].join( ' · ' );
	} else if ( info.ready ) {
		text = __( 'Connected', 'sigma' );
	} else {
		kind = '';
		text = __( 'Not complete', 'sigma' );
	}
	return (
		<span className={ `badge${ kind }` } data-status>
			{ text }
		</span>
	);
}

/**
 * Set-up providers are rows that open one at a time; "Add provider" offers the rest. `dirty` is shared with the
 * Settings screen, which asks before another tab replaces this one; `onChanged` reloads the AI agent's picker list.
 */
export function ProvidersTab( { dirty, onChanged }: { dirty: MutableRefObject< boolean >; onChanged: () => void } ) {
	// Results in place (owner, 0.3.0): each row's under its buttons; one for a provider that left the list, by Add provider.
	const [ results, setResults ] = useState< Record< string, ActionResult > >( {} );
	const [ listResult, setListResult ] = useState< ActionResult >( null );
	const putResult = ( id: string, result: ActionResult ) => {
		setListResult( null );
		setResults( ( m ) => ( { ...m, [ id ]: result } ) );
	};
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const q = new URLSearchParams( window.location.search );
	const [ open, setOpen ] = useState< string | null >( null );
	const [ adding, setAdding ] = useState< string | null >( null );
	const [ picking, setPicking ] = useState( q.get( 'add' ) === '1' );
	const [ savedNote, setSavedNote ] = useState< string | null >( null );
	const [ ask, setAsk ] = useState< { label: string; go: () => void } | null >( null );
	const [ focus, setFocus ] = useState< string | null >( null );
	// First paint uses the copy printed into the page (preloaded), so this resolves without a request.
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' )
			.then( ( r ) => {
				const l = Array.isArray( r?.providers ) ? r.providers : [];
				setList( l );
				// Deep link ?provider=<id>: that row open, or its new card when it isn't set up yet.
				const want = l.find( ( p ) => p.id === q.get( 'provider' ) );
				if ( want ) ( isSetUp( want ) ? setOpen : setAdding )( want.id );
			} )
			.catch( ( e ) => setError( errorText( e ) ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ attempt ] );
	useEffect( () => {
		if ( ! focus ) return;
		document.getElementById( focus )?.focus();
		setFocus( null );
	}, [ focus, list, open, adding, picking ] );
	// Leaving the page with unsaved edits in the open card: the browser asks.
	useEffect( () => {
		const warn = ( e: BeforeUnloadEvent ) => {
			if ( ! dirty.current ) return;
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [] );
	// One draft object for the whole screen: the card resets its fields when `info.connection` changes, so a fresh
	// object on every render (a result showing, a list update) wiped what the admin was typing into a new Custom entry.
	const draftCustom = useMemo( newCustom, [] );
	const replace = ( item: ProviderInfo ) => setList( ( l ) => ( l ?? [] ).map( ( p ) => ( p.id === item.id ? { ...p, ...item } : p ) ) );
	const current = adding === NEW_CUSTOM ? draftCustom : list?.find( ( p ) => p.id === ( adding ?? open ) );
	/** Unsaved edits in the open card: ask first, then go. */
	const guard = ( go: () => void ) => {
		if ( dirty.current && current ) setAsk( { label: labelOf( current ), go } );
		else go();
	};
	const leave = () => {
		dirty.current = false;
		setSavedNote( null );
	};
	const rows = ( list ?? [] ).filter( isSetUp ).sort( ( a, b ) => labelOf( a ).localeCompare( labelOf( b ) ) );
	// The Add list: every provider not set up yet, in the server's order, and Custom always.
	const free = [ ...( list ?? [] ).filter( ( p ) => ! isSetUp( p ) && p.id !== adding ), ...( adding === NEW_CUSTOM ? [] : [ draftCustom ] ) ];
	const section = ( p: ProviderInfo, isNew = false ) => (
		<ProviderSection
			key={ p.id }
			info={ p }
			names={ ( list ?? [] ).filter( ( x ) => x.id !== p.id ).map( labelOf ) }
			isNew={ isNew }
			savedNote={ savedNote === p.id }
			result={ results[ p.id ] ?? null }
			onResult={ ( result ) => putResult( p.id, result ) }
			onDirty={ ( d ) => ( dirty.current = d ) }
			onCancel={ () =>
				guard( () => {
					leave();
					setAdding( null );
					setPicking( true );
					setFocus( 'da-add-provider' );
				} )
			}
			onSaved={ ( item, text ) => {
				dirty.current = false;
				onChanged();
				if ( ( p.id as string ) === NEW_CUSTOM ) {
					putResult( NEW_CUSTOM, null );
					putResult( item.id, { kind: 'success', text } );
					// The server named it custom-<n>: a new row, open, with the next step.
					setList( ( l ) => [ ...( l ?? [] ), item ] );
					setAdding( null );
					setOpen( item.id );
					setSavedNote( item.id );
					setFocus( `da-prow-${ item.id }` );
					return;
				}
				replace( item );
				const now = { ...p, ...item };
				if ( isSetUp( now ) || isNew ) putResult( p.id, { kind: 'success', text } );
				else {
					putResult( p.id, null );
					setListResult( { kind: 'success', text } ); // its row goes: the result shows by Add provider
				}
				if ( isNew && isSetUp( now ) ) {
					setAdding( null );
					setOpen( p.id );
				}
				if ( isSetUp( now ) ) setSavedNote( p.id );
				else if ( ! isNew ) {
					// Its key was removed: the row goes, and the provider is back in the Add list.
					setOpen( null );
					setSavedNote( null );
					setFocus( 'da-add-open' );
				}
			} }
			onRemoved={ ( after ) => {
				onChanged();
				leave();
				setSavedNote( null );
				// A Custom entry is deleted: its row goes. Any other provider is reset; its row stays only while a key
				// from wp-config.php or Connectors still sets it up, otherwise it is back in the Add list.
				if ( after ) replace( after );
				else setList( ( l ) => ( l ?? [] ).filter( ( x ) => x.id !== p.id ) );
				if ( after && isSetUp( after ) ) {
					// The row stays open so the result shows under its buttons (owner, 0.3.0).
					putResult( p.id, { kind: 'success', text: /* translators: %s: the provider's name. */ sprintf( __( 'The saved %s settings were removed. Its key from outside Sigma still works.', 'sigma' ), labelOf( p ) ) } );
					setFocus( `da-prow-${ p.id }` );
					return;
				}
				setOpen( null );
				putResult( p.id, null );
				setListResult( { kind: 'success', text: /* translators: %s: the provider's name. */ sprintf( __( '%s removed.', 'sigma' ), labelOf( p ) ) } );
				setFocus( 'da-add-open' );
			} }
			onTested={ ( r ) => {
				replace( { ...p, test: { ok: r.ok, at: new Date().toISOString(), code: r.code } } );
				setSavedNote( null );
				onChanged();
				// The row stays open with the result under Test connection (owner, 0.3.0: results show where they happen).
			} }
		/>
	);

	return (
		<div className="stack providers" data-tab="api-providers">
			<div className="stack stack--tight">
				<h3 className="card__section-title" id="da-providers-title">
					{ __( 'API Providers', 'sigma' ) }
				</h3>
				<p className="field__hint">{ __( 'Your AI keys, in one place. The AI agent picks one of these providers and its model under AI agent → Connection. Each provider saves on its own.', 'sigma' ) }</p>
			</div>
			<section className="providers__box" aria-labelledby="da-providers-title">
					{ error ? (
						<div className="providers__pad">
							<LoadError
								message={ /* translators: %s: error message. */ sprintf( __( 'The providers did not load: %s', 'sigma' ), error ) }
								onRetry={ () => {
									setError( '' );
									setAttempt( ( n ) => n + 1 );
								} }
							/>
						</div>
					) : ! list ? (
						<div className="providers__pad">
							<SkeletonRows label={ __( 'Loading providers', 'sigma' ) } />
						</div>
					) : (
						<div className="providers__list">
							{ adding && current && <div className="prow prow--open">{ section( current, true ) }</div> }
							{ rows.map( ( p ) => {
								const isOpen = open === p.id;
								const id = `da-prow-${ p.id }`;
								const users = [ ...new Set( ( p.used_by ?? [] ).map( featureName ) ) ];
								return (
									<div key={ p.id } className={ `prow${ isOpen ? ' prow--open' : '' }` } data-row={ p.id }>
										<button
											type="button"
											id={ id }
											className="prow__btn"
											aria-expanded={ isOpen }
											aria-controls={ isOpen ? `${ id }-region` : undefined }
											aria-labelledby={ `${ id }-title` }
											aria-describedby={ `${ id }-meta` }
											onClick={ () =>
												guard( () => {
													leave();
													setAdding( null );
													setOpen( isOpen ? null : p.id );
													setFocus( id );
												} )
											}
										>
											<ProviderMark id={ p.id } />
											<span className="prow__title" id={ `${ id }-title` }>
												{ labelOf( p ) }
												{ isCustom( p.id ) && <span className="prow__preset">{ __( 'Custom', 'sigma' ) }</span> }
												<StatusBadge info={ p } />
											</span>
											<span className="prow__meta" id={ `${ id }-meta` }>
												{ p.test?.ok && (
													<>
														<span>{ /* translators: %s: how long ago, e.g. "5 mins ago". */ sprintf( __( 'Tested %s', 'sigma' ), ago( p.test.at ) ) }</span>
														<span className="prow__sep" aria-hidden="true">·</span>
													</>
												) }
												{ users.length ? (
													<>
														<span>{ __( 'Used by:', 'sigma' ) }</span>
														{ users.map( ( u ) => (
															<span key={ u } className="prow__chip">
																{ u }
															</span>
														) ) }
													</>
												) : (
													<span>{ __( 'Not used yet', 'sigma' ) }</span>
												) }
											</span>
											<span className="prow__chev">
												<Icon name="chevron-down" />
											</span>
										</button>
										{ isOpen && (
											<div className="prow__region" role="region" id={ `${ id }-region` } aria-labelledby={ id }>
												{ section( p ) }
											</div>
										) }
									</div>
								);
							} ) }
							{ ! rows.length && ! adding && ! picking ? (
								<div className="empty-state" data-empty="providers">
									<span className="empty-state__icon" aria-hidden="true">
										<Icon name="key" size="md" />
									</span>
									<h3 className="empty-state__title">{ __( 'No AI provider yet', 'sigma' ) }</h3>
									<p className="empty-state__description">{ __( 'Add one so the AI agent can answer visitors. You pay the provider for what you use.', 'sigma' ) }</p>
									<div className="empty-state__actions">
										<button
											type="button"
											id="da-add-open"
											className="button button--primary"
											onClick={ () => {
												setPicking( true );
												setFocus( 'da-add-provider' );
											} }
										>
											<Icon name="plus" />
											{ __( 'Add provider', 'sigma' ) }
										</button>
									</div>
								</div>
							) : (
								! adding &&
								free.length > 0 && (
									<div className="providers__add">
										{ picking ? (
											<div className="stack stack--tight">
												<label className="setting__label" htmlFor="da-add-provider">
													{ __( 'Add provider', 'sigma' ) }
												</label>
												<div className="setting__inline">
													<Select
														id="da-add-provider"
														width="wide"
														label={ __( 'Add provider', 'sigma' ) }
														placeholder={ __( 'Choose a provider', 'sigma' ) }
														value=""
														options={ free.map( ( p ) => ( { value: p.id, label: ADD_LABEL[ p.id ] ?? labelOf( p ), id: ADD_HINT[ p.id ], icon: <ProviderMark id={ p.id } /> } ) ) }
														onChange={ ( v ) =>
															guard( () => {
																leave();
																setOpen( null );
																setPicking( false );
																setAdding( v );
																setFocus( `da-provider-${ v }` );
															} )
														}
													/>
													<button
														type="button"
														className="button"
														onClick={ () => {
															setPicking( false );
															setFocus( rows.length ? 'da-add-open' : null );
														} }
													>
														{ __( 'Cancel', 'sigma' ) }
													</button>
												</div>
											</div>
										) : (
											<button
												type="button"
												id="da-add-open"
												className="button"
												onClick={ () => {
													setPicking( true );
													setFocus( 'da-add-provider' );
												} }
											>
												<Icon name="plus" />
												{ __( 'Add provider', 'sigma' ) }
											</button>
										) }
									</div>
								)
							) }
							{ /* A provider that left the list (removed, or its key removed): its result, by Add provider. */ }
							<div className="providers__result">
								<ResultNotice result={ listResult } onDismiss={ () => setListResult( null ) } />
							</div>
						</div>
					) }
			</section>
			<p className="field__hint">{ __( 'A key you paste here is stored encrypted and never shown again or sent to the browser. A key in wp-config.php wins over a saved one. Nothing here calls a provider until you click Test connection or Load models.', 'sigma' ) }</p>
			{ ask && (
				<Modal
					title={ __( 'Discard changes?', 'sigma' ) }
					onClose={ () => setAsk( null ) }
					footer={
						<>
							<button type="button" className="button" data-autofocus onClick={ () => setAsk( null ) }>
								{ __( 'Keep editing', 'sigma' ) }
							</button>
							<button
								type="button"
								className="button button--danger"
								onClick={ () => {
									const go = ask.go;
									setAsk( null );
									dirty.current = false;
									go();
								} }
							>
								{ __( 'Discard', 'sigma' ) }
							</button>
						</>
					}
				>
					{ /* translators: %s: provider name. */ }
					<p>{ sprintf( __( 'Your changes to %s aren\'t saved.', 'sigma' ), ask.label ) }</p>
				</Modal>
			) }
		</div>
	);
}

/* ------------------------------------------------------------- one provider */

type SectionProps = {
	info: ProviderInfo;
	/** The other providers' names (a Custom name must be new). */
	names: string[];
	isNew: boolean;
	savedNote: boolean;
	/** The last action's result in this row, under its buttons. */
	result: ActionResult;
	onResult: ( result: ActionResult ) => void;
	onDirty: ( dirty: boolean ) => void;
	onCancel: () => void;
	onSaved: ( item: ProviderInfo, text: string ) => void;
	/** After Remove provider: the reset provider from the server, or nothing for a deleted Custom entry. */
	onRemoved?: ( after?: ProviderInfo ) => void;
	onTested: ( r: ProviderTest ) => void;
};

function ProviderSection( { info, names, isNew, savedNote, result, onResult, onDirty, onCancel, onSaved, onRemoved, onTested }: SectionProps ) {
	const id = info.id as string;
	const label = labelOf( info );
	const custom = isCustom( id );
	const native = isNative( id );
	const status: ProviderKey = info.key ?? { set: false, source: 'none', last4: '' };
	const baseline = (): Connection => ( { ...NO_CONNECTION, ...info.connection, name: info.connection?.name ?? ( custom && ! isNew ? info.label : '' ) } as Connection );
	const saved = baseline();
	const [ key, setKey ] = useState( '' );
	const [ conn, setConn ] = useState< Connection >( saved );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ nameError, setNameError ] = useState( '' );
	const [ blocked, setBlocked ] = useState< ProviderUse[] | null >( null );
	const [ blockedEntry, setBlockedEntry ] = useState( false );
	const [ confirming, setConfirming ] = useState< 'key' | 'entry' | null >( null );
	// A new answer from the server (after a save) is the new baseline.
	useEffect( () => setConn( baseline() ), [ info.connection ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const connChanged = ! native && CONN_FIELDS.some( ( f ) => ( conn[ f ] ?? '' ) !== ( saved[ f ] ?? '' ) );
	// A new keyless service (Ollama, LM Studio) saves its address as it is.
	const local = LOCAL.includes( id );
	const dirty = key.trim() !== '' || connChanged || ( isNew && local );
	useEffect( () => {
		onDirty( dirty && ! ( isNew && local && ! connChanged ) );
	}, [ dirty, connChanged ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const needsKey = info.needs_key ?? ! ( local || custom );
	const uses = info.used_by ?? [];
	const azure = id === 'azure';
	// #16: the server clears a saved key when the address moves to another origin (scheme, host or port), for every
	// OpenAI-compatible provider whose address can be edited.
	const originChange = ! native && ( info.connection?.base_url_editable ?? true ) && originOf( conn.base_url ) !== originOf( saved.base_url );
	// "Add a key, test it" works before the agent picks a model: Test sends a model from the loaded list (first by
	// default, else the one last tested); the server saves it as the provider's test model. Azure tests its deployment.
	const testable = ! native && ! azure ? info.models ?? [] : [];
	const [ testModel, setTestModel ] = useState( '' );
	const pickedModel = [ testModel, info.connection?.test_model ?? '' ].find( ( m ) => m && testable.some( ( x ) => x.id === m ) ) ?? testable[ 0 ]?.id ?? '';
	const save = async ( body: Record< string, unknown >, text: string ): Promise< boolean > => {
		onResult( null );
		setBusy( true );
		setError( '' );
		setBlocked( null );
		try {
			const item = isNew && custom ? await post< ProviderInfo >( '/admin/providers/custom', body ) : await post< ProviderInfo >( `/admin/providers/${ id }`, body );
			setKey( '' );
			onSaved( item, text );
			return true;
		} catch ( e ) {
			const err = e as ApiError & { data?: { used_by?: ProviderUse[] } };
			if ( err?.code === 'provider_in_use' ) {
				setBlockedEntry( false );
				setBlocked( err.data?.used_by ?? uses );
			} else if ( err?.data?.field === 'name' ) setNameError( errorText( e ) );
			else setError( errorText( e ) );
			return false;
		} finally {
			setBusy( false );
		}
	};
	const submit = () => {
		if ( custom ) {
			const name = conn.name.trim();
			if ( ! name ) {
				setNameError( __( 'Give this provider a name.', 'sigma' ) );
				document.getElementById( `da-name-${ id }` )?.focus();
				return;
			}
			if ( names.some( ( n ) => n.trim().toLowerCase() === name.toLowerCase() ) ) {
				/* translators: %s: the name typed. */
				setNameError( sprintf( __( 'You already have a provider called %s. Choose another name.', 'sigma' ), name ) );
				document.getElementById( `da-name-${ id }` )?.focus();
				return;
			}
		}
		setNameError( '' );
		const body: Record< string, unknown > = {};
		if ( key.trim() ) body.key = key.trim();
		// The connection fields only: the test model is saved by Test.
		if ( isNew && custom ) Object.assign( body, { name: conn.name.trim(), base_url: conn.base_url } );
		else if ( connChanged || ( isNew && local ) ) {
			for ( const f of CONN_FIELDS ) {
				if ( f === 'name' ? ! custom : f !== 'base_url' && ! azure ) continue;
				if ( f === 'base_url' && info.connection?.base_url_editable === false ) continue;
				body[ f ] = f === 'name' ? conn.name.trim() : conn[ f ];
			}
		}
		/* translators: %s: provider name. */
		void save( body, sprintf( __( '%s saved.', 'sigma' ), custom ? conn.name.trim() || label : label ) );
	};
	// §21.5: blocked while the agent uses it (409 provider_in_use). Shown before asking, from the list.
	const removeKey = () => {
		if ( uses.length ) {
			setBlockedEntry( false );
			setBlocked( uses );
			return;
		}
		setConfirming( 'key' );
	};
	const askRemoveEntry = () => {
		if ( uses.length ) {
			setBlockedEntry( true );
			setBlocked( uses );
			return;
		}
		setConfirming( 'entry' );
	};
	/** A Custom entry is deleted whole (name, address and key); any other provider is reset to empty (§21.5). */
	const removeEntry = async () => {
		onResult( null );
		setBusy( true );
		setError( '' );
		try {
			const r = await del< { removed: boolean; provider?: ProviderInfo } >( `/admin/providers/${ id }` );
			setConfirming( null );
			onRemoved?.( custom ? undefined : r?.provider );
		} catch ( e ) {
			const err = e as ApiError & { data?: { used_by?: ProviderUse[] } };
			setConfirming( null );
			if ( err?.code === 'provider_in_use' ) {
				setBlockedEntry( true );
				setBlocked( err.data?.used_by ?? uses );
			}
			else setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	const savedYet = ! ( isNew && custom );

	return (
		<div className="stack provider" data-provider={ id }>
			{ isNew && (
				<div className="provider__head">
					<ProviderMark id={ id } />
					<h3 className="card__section-title" id={ `da-provider-${ id }` } tabIndex={ -1 }>
						{ label }
					</h3>
					<span className="badge">{ __( 'Not saved yet', 'sigma' ) }</span>
				</div>
			) }
			<div className="settings">
				{ ! native && <ConnectionRows id={ id } info={ info } conn={ conn } setConn={ setConn } nameError={ nameError } setNameError={ setNameError } /> }
				{ local ? (
					<Row label={ __( 'API key', 'sigma' ) }>
						<KeyHint id={ id } />
						{ originChange && status.source === 'settings' && status.set && <KeyClearNotice /> }
					</Row>
				) : (
					<KeyRow id={ id } status={ status } value={ key } onChange={ setKey } needsKey={ needsKey } hostChange={ originChange } onRemove={ removeKey } busy={ busy } />
				) }
				{ testable.length > 0 && (
					<Row label={ __( 'Model to test with', 'sigma' ) } htmlFor={ `da-test-model-${ id }` } hint={ __( 'Only for Test connection. The AI agent picks its own model.', 'sigma' ) }>
						<Select id={ `da-test-model-${ id }` } width="wide" label={ __( 'Model to test with', 'sigma' ) } searchPlaceholder={ __( 'Search models…', 'sigma' ) } value={ pickedModel } onChange={ setTestModel } options={ modelOptions( testable.map( ( m ) => ( { ...m, note: priceNote( m ) } ) ) ) } />
					</Row>
				) }
				<Row label="">
					<div className="setting__inline provider__actions">
						<button type="button" className="button button--primary" disabled={ ! dirty || busy } onClick={ submit } aria-describedby={ isNew ? `da-provider-${ id }` : undefined }>
							{ busy ? __( 'Saving…', 'sigma' ) : __( 'Save', 'sigma' ) }
						</button>
						{ isNew ? (
							<button type="button" className="button" onClick={ onCancel } disabled={ busy }>
								{ __( 'Cancel', 'sigma' ) }
							</button>
						) : (
							dirty &&
							! busy && (
								<button
									type="button"
									className="button"
									onClick={ () => {
										setKey( '' );
										setConn( saved );
										setError( '' );
										setNameError( '' );
									} }
								>
									{ __( 'Discard', 'sigma' ) }
								</button>
							)
						) }
						{ savedYet && ! native && ! azure && (
							<LoadModels id={ id } info={ info } dirty={ dirty } showCount={ ! result } onStart={ () => onResult( null ) } onFailed={ ( text ) => onResult( { kind: 'warning', text } ) } onLoaded={ ( models ) => onSaved( { ...info, models }, /* translators: %s: number of models. */ sprintf( _n( '%s model loaded.', '%s models loaded.', models.length, 'sigma' ), models.length.toLocaleString() ) ) } />
						) }
						{ savedYet && <TestButton id={ id } label={ label } dirty={ dirty } onStart={ () => onResult( null ) } onOutcome={ onResult } onResult={ onTested } model={ native ? '' : pickedModel } needsModel={ ! native && ! azure && !! saved.base_url && ! pickedModel && ! info.connection?.test_model } /> }
						{ ! isNew && ( custom || info.removable ) && (
							<button type="button" className="button button--link button--link-danger" onClick={ askRemoveEntry } disabled={ busy }>
								{ __( 'Remove provider', 'sigma' ) }
							</button>
						) }
					</div>
					<ResultNotice result={ result } onDismiss={ () => onResult( null ) } />
					<div className="provider__status" role="status" aria-live="polite">
						{ savedNote && ! dirty && <Notice kind="info">{ __( 'Saved. Test the connection to finish.', 'sigma' ) }</Notice> }
						{ error && <Notice kind="danger">{ error }</Notice> }
						{ blocked && <InUse label={ label } uses={ blocked } entry={ blockedEntry } /> }
					</div>
				</Row>
			</div>
			{ confirming &&
				( confirming === 'entry' ? (
					<RemoveDialog
						title={ /* translators: %s: the provider's name. */ sprintf( __( 'Remove %s?', 'sigma' ), label ) }
						text={
							custom
								? __( 'Its name, address and key are deleted from this site.', 'sigma' )
								: local
									? __( 'Its saved address, models, last test and any saved key are deleted from this site.', 'sigma' )
									: native
									? __( 'Its saved key and last test are deleted from this site. A key in wp-config.php or WordPress Connectors stays where it is.', 'sigma' )
									: __( 'Its saved address, key, models and last test are deleted from this site. A key in wp-config.php or WordPress Connectors stays where it is.', 'sigma' )
						}
						action={ __( 'Remove', 'sigma' ) }
						busy={ busy }
						onClose={ () => setConfirming( null ) }
						onConfirm={ () => void removeEntry() }
					/>
				) : (
					<RemoveDialog
						/* translators: %s: provider name. */
						title={ sprintf( __( 'Remove the saved %s key?', 'sigma' ), label ) }
						text={ __( 'The key is deleted from this site. A key in wp-config.php or WordPress Connectors is not affected.', 'sigma' ) }
						action={ __( 'Remove key', 'sigma' ) }
						busy={ busy }
						onClose={ () => setConfirming( null ) }
						onConfirm={ async () => {
							/* translators: %s: provider name. */
							await save( { key: '' }, sprintf( __( 'The saved %s key was removed.', 'sigma' ), label ) );
							setConfirming( null );
						} }
					/>
				) ) }
		</div>
	);
}

/** 409 provider_in_use: the AI agent uses it, with a link to change that first. */
function InUse( { label, uses, entry }: { label: string; uses: ProviderUse[]; entry?: boolean } ) {
	return (
		<Notice kind="warning">
			<span data-in-use>
				{ entry
					? /* translators: %s: provider name. */ sprintf( __( '%s can\'t be removed while the AI agent uses it. Choose another provider there first:', 'sigma' ), label )
					: /* translators: %s: provider name. */ sprintf( __( 'The %s key can\'t be removed while the AI agent uses it. Choose another provider there first:', 'sigma' ), label ) }{ ' ' }
				{ uses.slice( 0, 1 ).map( ( u, i ) => (
					<a key={ i } href="#agent">
						{ /* translators: %s: "AI agent". */ sprintf( __( '%s → Connection', 'sigma' ), featureName( u ) ) }
					</a>
				) ) }
			</span>
		</Notice>
	);
}

/** Remove a saved key, or a whole Custom entry. */
function RemoveDialog( { title, text, action, busy, onClose, onConfirm }: { title: string; text: string; action: string; busy: boolean; onClose: () => void; onConfirm: () => void } ) {
	return (
		<Modal
			title={ title }
			onClose={ onClose }
			footer={
				<>
					<button type="button" className="button" onClick={ onClose } disabled={ busy }>
						{ __( 'Cancel', 'sigma' ) }
					</button>
					<button type="button" className="button button--danger" onClick={ onConfirm } disabled={ busy }>
						{ busy ? __( 'Removing…', 'sigma' ) : action }
					</button>
				</>
			}
		>
			<p>{ text }</p>
		</Modal>
	);
}

/**
 * A service's connection: Custom has a name and base URL; Azure, Ollama and LM Studio an editable base URL (Azure: plus
 * deployment and API version); OpenRouter, Mistral, xAI and Perplexity a fixed address, so no field. No model: that's
 * the agent's choice.
 */
function ConnectionRows( { id, info, conn, setConn, nameError, setNameError }: { id: string; info: ProviderInfo; conn: Connection; setConn: ( c: Connection ) => void; nameError: string; setNameError: ( e: string ) => void } ) {
	const custom = isCustom( id );
	const azure = id === 'azure';
	const editable = info.connection?.base_url_editable ?? ( custom || azure || LOCAL.includes( id ) );
	const change = ( patch: Partial< Connection > ) => setConn( { ...conn, ...patch } );
	const nameId = `da-name-${ id }`;
	let field: ReactNode = null;
	if ( custom ) {
		field = (
			<Row label={ __( 'Name', 'sigma' ) } htmlFor={ nameId }>
				<div className={ nameError ? 'stack stack--tight field--error' : 'stack stack--tight' }>
					<input
						id={ nameId }
						className="field__input field__input--wide"
						type="text"
						maxLength={ 60 }
						placeholder={ __( 'e.g. Company server', 'sigma' ) }
						value={ conn.name }
						aria-invalid={ nameError ? 'true' : undefined }
						aria-describedby={ nameError ? `${ nameId }-error ${ nameId }-hint` : `${ nameId }-hint` }
						onChange={ ( e ) => {
							change( { name: e.target.value } );
							setNameError( '' );
						} }
					/>
					{ nameError && (
						<span className="field__message" id={ `${ nameId }-error` }>
							<Icon name="alert-circle" />
							{ nameError }
						</span>
					) }
					<p className="field__hint" id={ `${ nameId }-hint` }>
						{ __( 'Shown in this list and in the AI agent\'s provider choice.', 'sigma' ) }
					</p>
				</div>
			</Row>
		);
	}
	return (
		<>
			{ field }
			{ editable && (
				<Row label={ __( 'Base URL', 'sigma' ) } htmlFor={ `da-base-url-${ id }` } hint={ azure ? __( 'Your Azure resource, for example https://NAME.openai.azure.com', 'sigma' ) : __( 'https only; http only for a server on this machine (Ollama, LM Studio).', 'sigma' ) }>
					<input
						id={ `da-base-url-${ id }` }
						className="field__input field__input--wide"
						type="url"
						inputMode="url"
						spellCheck={ false }
						placeholder="https://"
						value={ conn.base_url }
						onChange={ ( e ) => change( { base_url: e.target.value.trim() } ) }
						// A Custom entry with no name yet takes the address's host.
						onBlur={ () => custom && ! conn.name.trim() && hostOf( conn.base_url ) && change( { name: hostOf( conn.base_url ) } ) }
					/>
				</Row>
			) }
			{ azure && (
				<>
					<Row label={ __( 'Deployment', 'sigma' ) } htmlFor="da-deployment" hint={ __( 'The deployment name in Azure AI Foundry. Azure lists no models, so type it.', 'sigma' ) }>
						<input id="da-deployment" className="field__input field__input--wide" type="text" spellCheck={ false } value={ conn.deployment ?? '' } onChange={ ( e ) => change( { deployment: e.target.value.trim() } ) } />
					</Row>
					<Row label={ __( 'API version', 'sigma' ) } htmlFor="da-api-version">
						<input id="da-api-version" className="field__input" type="text" spellCheck={ false } placeholder="2024-10-21" value={ conn.api_version ?? '' } onChange={ ( e ) => change( { api_version: e.target.value.trim() } ) } />
					</Row>
				</>
			) }
		</>
	);
}

/** The key, by where it comes from (§21.3 key order: wp-config.php, saved here, Connectors, the sigma_api_key filter). */
/** A new address (another scheme, host or port) clears the saved key on save (#16). */
function KeyClearNotice() {
	return <Notice kind="warning">{ __( 'Saving the new base URL removes the saved key, so it is never sent to a different service. Paste the key for the new address.', 'sigma' ) }</Notice>;
}

function KeyRow( { id, status, value, onChange, needsKey, hostChange, onRemove, busy }: { id: string; status: ProviderKey; value: string; onChange: ( v: string ) => void; needsKey: boolean; hostChange: boolean; onRemove: () => void; busy: boolean } ) {
	const field = `da-key-${ id }`;
	const pins = id === 'azure';
	if ( status.source === 'constant' ) {
		return (
			<Row label={ __( 'API key', 'sigma' ) }>
				<p className="setting__note" data-key-source="constant">
					<span className="badge badge--success">{ __( 'wp-config.php', 'sigma' ) }</span> { /* translators: 1: constant name, 2: the key's last 4 characters. */ sprintf( __( 'Set by %1$s (…%2$s). It wins over any other key.', 'sigma' ), constantOf( id ), status.last4 ) }
				</p>
				{ pins && <HostPin id={ id } status={ status } /> }
			</Row>
		);
	}
	return (
		<Row
			label={ __( 'API key', 'sigma' ) }
			htmlFor={ field }
			hint={
				status.source === 'connectors' || status.source === 'filter'
					? __( 'Optional. A key pasted here is used instead. Stored encrypted, never shown again.', 'sigma' )
					: needsKey
					? __( 'Stored encrypted. It is never shown again or sent to the browser.', 'sigma' )
					: __( 'Optional for this service. Only if your server asks for one.', 'sigma' )
			}
		>
			{ status.source === 'connectors' && (
				<p className="setting__note" data-key-source="connectors">
					<span className="badge badge--success">{ __( 'Connectors', 'sigma' ) }</span> { /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Using the key from WordPress Connectors (…%s). Sigma does not store it.', 'sigma' ), status.last4 ) }
				</p>
			) }
			{ status.source === 'filter' && (
				<p className="setting__note" data-key-source="filter">
					<span className="badge badge--success">{ __( 'Filter', 'sigma' ) }</span> { createInterpolateElement( __( 'Using the key from the <code>sigma_api_key</code> filter. Sigma does not store it.', 'sigma' ), { code: <code /> } ) }
				</p>
			) }
			{ status.source === 'unreadable' && <Notice kind="warning">{ __( 'The saved key can\'t be read (the site\'s security keys changed). Paste it again.', 'sigma' ) }</Notice> }
			<div className="setting__inline">
				<input
					id={ field }
					className="field__input field__input--wide"
					type="password"
					autoComplete="off"
					spellCheck={ false }
					placeholder={ status.source === 'settings' && status.set ? /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Saved (••••%s). Type to replace.', 'sigma' ), status.last4 ) : status.source === 'connectors' || status.source === 'filter' ? __( 'Paste a key to use instead', 'sigma' ) : __( 'Paste the key', 'sigma' ) }
					value={ value }
					onChange={ ( e ) => onChange( e.target.value ) }
				/>
				{ status.source === 'settings' && status.set && (
					<button type="button" className="button button--link" onClick={ onRemove } disabled={ busy }>
						{ __( 'Remove saved key', 'sigma' ) }
					</button>
				) }
			</div>
			{ hostChange && status.source === 'settings' && status.set && ! value && <KeyClearNotice /> }
			<KeyHint id={ id } />
			{ HAS_CONSTANT.includes( id ) && (
				<p className="setting__note">
					{ pins
						? /* translators: 1: key constant, 2: host constant. */ sprintf( __( 'Or define %1$s in wp-config.php, and %2$s with the service\'s host name so the key only ever goes there.', 'sigma' ), constantOf( id ), hostConstantOf( id ) )
						: /* translators: %s: constant name. */ sprintf( __( 'Or define %s in wp-config.php.', 'sigma' ), constantOf( id ) ) }
				</p>
			) }
		</Row>
	);
}

/** Where a wp-config key goes when the base URL is the owner's (Azure). Unpinned: a warning. */
function HostPin( { id, status }: { id: string; status: ProviderKey } ) {
	const host = status.host || __( 'no address yet', 'sigma' );
	if ( status.host_pinned ) {
		return <p className="setting__note">{ /* translators: 1: host name, 2: constant name. */ sprintf( __( 'Sent only to %1$s, as %2$s requires.', 'sigma' ), host, hostConstantOf( id ) ) }</p>;
	}
	if ( status.host_pinned === false ) {
		return (
			<Notice kind="warning">
				{ /* translators: 1: host name, 2: constant name. */ sprintf( __( 'This key goes to %1$s, the base URL saved here, and would follow it if the address changed. Define %2$s in wp-config.php to lock the key to that host.', 'sigma' ), host, hostConstantOf( id ) ) }
			</Notice>
		);
	}
	return null;
}

const TEST_CODES: Record< string, string > = {
	no_key: __( 'There is no API key for this provider yet.', 'sigma' ),
	no_base_url: __( 'Fill in the base URL first.', 'sigma' ),
	needs_model: __( 'Load models, then pick one to test with.', 'sigma' ),
	not_configured: __( 'Fill in the Azure deployment and API version first.', 'sigma' ),
};

/** A refused key says so once; any other refusal is the provider's message with its code, e.g. "Rate limited (status_429)". */
function failureText( r: ProviderTest ): string {
	if ( TEST_CODES[ r.code ] ) return TEST_CODES[ r.code ];
	if ( r.code === 'status_401' || r.code === 'status_403' ) return __( 'The provider refused the key. Check it, or paste a new one.', 'sigma' );
	if ( r.code === 'bad_model' || ! r.code ) return r.message;
	return /* translators: 1: the provider's message, 2: an error code, e.g. status_429. */ sprintf( __( '%1$s (%2$s)', 'sigma' ), r.message, r.code );
}

/**
 * One tiny request (≤ 16 tokens) with the saved key. A service sends the model picked to test with (the agent doesn't
 * have to use the provider yet); the built-ins test their default model. Unsaved changes must be saved first.
 */
function TestButton( { id, label, dirty, model, needsModel, onStart, onOutcome, onResult }: { id: string; label: string; dirty: boolean; model: string; needsModel: boolean; onStart: () => void; onOutcome: ( r: ActionResult ) => void; onResult: ( r: ProviderTest ) => void } ) {
	// The result (success or failure) shows in the row's result spot, under its buttons (owner, 0.3.0).
	const [ busy, setBusy ] = useState( false );
	const [ tested, setTested ] = useState( false );
	const run = async () => {
		onStart();
		setBusy( true );
		try {
			const r = await post< ProviderTest >( `/admin/providers/${ id }/test`, model ? { model } : undefined );
			setTested( true );
			onOutcome(
				r.ok
					? {
							kind: 'success',
							text: /* translators: 1: provider name, 2: seconds, e.g. 0.8. */ sprintf( __( '%1$s is connected. It answered in %2$s s.', 'sigma' ), label, ( r.latency_ms / 1000 ).toLocaleString( undefined, { maximumFractionDigits: 1 } ) ),
					  }
					: { kind: r.code === 'needs_model' ? 'info' : 'danger', text: failureText( r ) }
			);
			// Only a request that was made counts (no key, no address: nothing recorded, as on the server).
			if ( r.ok || ! ( TEST_CODES[ r.code ] || r.code === 'bad_model' ) ) onResult( r );
		} catch ( e ) {
			onOutcome( { kind: 'danger', text: errorText( e ) } );
		} finally {
			setBusy( false );
		}
	};
	return (
		<>
			<button type="button" className="button" disabled={ busy || dirty } onClick={ run } title={ __( 'Sends one very short question with the saved settings. It costs a fraction of a cent.', 'sigma' ) }>
				{ busy ? __( 'Testing…', 'sigma' ) : __( 'Test connection', 'sigma' ) }
			</button>
			{ busy && <Spinner /> }
			{ dirty && <span className="setting__note">{ __( 'Save your changes first.', 'sigma' ) }</span> }
			{ needsModel && ! dirty && ! tested && <span className="badge">{ __( 'Load models to test', 'sigma' ) }</span> }
		</>
	);
}

/** A service's model list, for the agent's picker (every preset and Custom entry). Azure lists none. */
function LoadModels( { id, info, dirty, showCount, onStart, onFailed, onLoaded }: { id: string; info: ProviderInfo; dirty: boolean; showCount: boolean; onStart: () => void; onFailed: ( text: string ) => void; onLoaded: ( models: ProviderModel[] ) => void } ) {
	const [ busy, setBusy ] = useState( false );
	const run = async () => {
		onStart();
		setBusy( true );
		try {
			const r = await post< { models: ProviderModel[] } >( `/admin/providers/${ id }/models/refresh` );
			onLoaded( Array.isArray( r?.models ) ? r.models : [] );
		} catch ( e ) {
			onFailed( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	const count = info.models?.length ?? 0;
	return (
		<>
			<button type="button" className="button" disabled={ busy || dirty || ! info.connection?.base_url } onClick={ run }>
				{ busy ? __( 'Loading…', 'sigma' ) : __( 'Load models', 'sigma' ) }
			</button>
			{ /* How many are loaded, while no result of an action shows under the buttons (that says it then). */ }
			{ count > 0 && showCount && (
				<span className="setting__note" title={ info.models?.map( ( m ) => `${ m.id } (${ priceNote( m ) })` ).join( '\n' ) }>
					{ /* translators: %s: number of models. */ sprintf( _n( '%s model loaded.', '%s models loaded.', count, 'sigma' ), count.toLocaleString() ) }
				</span>
			) }
		</>
	);
}
