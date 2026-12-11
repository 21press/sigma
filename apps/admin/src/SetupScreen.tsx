import { useEffect, useState } from 'react';
import type { Draft, SetFn } from './SettingsScreen';
import type { ProviderInfo, ProviderTest, Settings, SettingsResponse } from './types';
import { BrandMark, Check, Icon, Notice, SkeletonRows, Toggle } from './ui';
import { errorText, post } from './api';
import { ADD_HINT, ADD_LABEL, PROVIDER_LABELS, PROVIDER_ORDER, ProviderMark, agentProviderOf, isNative, labelOf, loadProviders, pickable } from './Providers';
import { __, sprintf } from '@wordpress/i18n';

const STEPS = [ __( 'AI provider', 'sigma' ), __( 'Knowledge', 'sigma' ), __( 'Handoffs', 'sigma' ), __( 'Go live', 'sigma' ) ];

/**
 * First-run setup (Settings → #setup): the four things a new site needs, one per step.
 * Each Continue saves what the step changed; Skip setup goes back to the tabs.
 */
export function SetupScreen( { data, setData, s, draft, set, save, busy, error }: { data: SettingsResponse; setData: ( d: SettingsResponse ) => void; s: Settings; draft: Draft; set: SetFn; save: ( changes?: Draft ) => Promise< boolean >; busy: boolean; error: string } ) {
	const [ step, setStep ] = useState( 0 );
	const last = step === STEPS.length - 1;

	const next = async () => {
		if ( Object.keys( draft ).length > 0 && ! ( await save() ) ) {
			return;
		}
		if ( last ) {
			window.location.hash = '#chat-box';
		} else {
			setStep( step + 1 );
		}
	};

	return (
		<div className="onboarding">
			<div className="onboarding__panel">
				{ /* The Sigma lockup, as in the admin header, above the steps (owner, 0.3.0). */ }
				<h1 className="plugin__brand onboarding__brand">
					<BrandMark size={ 40 } />
					{ __( 'Sigma', 'sigma' ) }
				</h1>
				<div className="stepper">
					{ STEPS.map( ( label, i ) => (
						<div key={ label } className={ `stepper__step${ i < step ? ' stepper__step--complete' : '' }${ i === step ? ' stepper__step--current' : '' }` } aria-current={ i === step ? 'step' : undefined }>
							<span className="stepper__marker">{ i < step ? <Icon name="check" /> : i + 1 }</span>
							{ label }
						</div>
					) ) }
				</div>
				<section className="card">
					{ step === 0 && <ProviderStep data={ data } setData={ setData } /> }
					{ step === 1 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'What should the agent answer from?', 'sigma' ) }</h3>
								<p className="card__description">{ __( 'The agent only answers from the content you pick here.', 'sigma' ) }</p>
							</div>
							<div className="field">
								<span className="field__label">{ __( 'Sources', 'sigma' ) }</span>
								<div className="stack stack--tight">
									{ data.post_types.map( ( t ) => (
										<Check key={ t.name } label={ t.label } hint={ /* translators: 1: post type name, 2: number of published posts. */ sprintf( __( '%1$s, %2$d published', 'sigma' ), t.name, t.published ) } checked={ s.sources.includes( t.name ) } onChange={ ( on ) => set( 'sources', on ? [ ...s.sources, t.name ] : s.sources.filter( ( x ) => x !== t.name ) ) } />
									) ) }
								</div>
								<p className="field__hint">{ __( 'Published, public posts of these types. Password-protected posts are left out.', 'sigma' ) }</p>
							</div>
						</>
					) }
					{ step === 2 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'Where do handoffs go?', 'sigma' ) }</h3>
								<p className="card__description">{ __( 'When a visitor asks for a person, their message is emailed here. Replies go straight to the visitor.', 'sigma' ) }</p>
							</div>
							<div className="field">
								<label className="field__label" htmlFor="da-setup-email">
									{ __( 'Email', 'sigma' ) }
								</label>
								<input id="da-setup-email" className="field__input" type="email" placeholder={ data.settings.support_email_effective } value={ s.support_email } onChange={ ( e ) => set( 'support_email', e.target.value ) } />
								<p className="field__hint">{ __( 'Empty: the site admin email. Add your team and mail settings later in Human support.', 'sigma' ) }</p>
							</div>
						</>
					) }
					{ step === 3 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'Go live', 'sigma' ) }</h3>
								<p className="card__description">{ __( 'Test the chat box on your site first. When it works, show it to every visitor.', 'sigma' ) }</p>
							</div>
							<div className="stack stack--tight">
								<Toggle label={ __( 'Show the chat box', 'sigma' ) } checked={ s.enabled } disabled={ data.settings.killed_by_constant } onChange={ ( v ) => set( 'enabled', v ) } />
								<Toggle label={ __( 'Show to admins only', 'sigma' ) } hint={ __( 'turn off to show it to everyone', 'sigma' ) } checked={ s.admins_only } onChange={ ( v ) => set( 'admins_only', v ) } />
							</div>
							<div>
								<a className="button" href={ window.SigmaAdmin.homeUrl } target="_blank" rel="noreferrer">
									{ __( 'Open the site', 'sigma' ) }
								</a>
							</div>
						</>
					) }
					{ error && <Notice kind="danger">{ error }</Notice> }
					<div className="card__footer">
						<button className="button" type="button" disabled={ step === 0 || busy } onClick={ () => setStep( step - 1 ) }>
							{ __( 'Back', 'sigma' ) }
						</button>
						<button className="button button--primary" type="button" disabled={ busy } onClick={ () => void next() }>
							{ busy ? __( 'Saving…', 'sigma' ) : last ? __( 'Finish', 'sigma' ) : __( 'Continue', 'sigma' ) }
						</button>
						<a className="button button--link" href="#chat-box">
							{ __( 'Skip setup', 'sigma' ) }
						</a>
					</div>
				</section>
			</div>
		</div>
	);
}

/* ------------------------------------------------------------------ step 1 · AI provider */

// §21.5: the same providers and calls as API Providers (ported from Flareo's setup step). Each tile shows only the
// fields its provider needs: a key; a model for a service (it tests with it); an address for Azure, Ollama, LM Studio
// and Custom; Azure's deployment; Custom's name. A passing test makes it the agent's provider.
type SetupId = ( typeof PROVIDER_ORDER )[ number ];
const PROVIDER_HOST: Partial< Record< SetupId, string > > = { anthropic: 'api.anthropic.com', openai: 'api.openai.com', google: 'generativelanguage.googleapis.com', openrouter: 'openrouter.ai', mistral: 'api.mistral.ai', xai: 'api.x.ai', perplexity: 'api.perplexity.ai' };
const DEFAULT_URL: Partial< Record< SetupId, string > > = { ollama: 'http://localhost:11434/v1', lmstudio: 'http://localhost:1234/v1' };
const TILE_HINT: Partial< Record< SetupId, string > > = { custom: __( 'Any OpenAI-style API', 'sigma' ) };
const hostOf = ( url: string ) => {
	try {
		return new URL( url.trim() ).hostname.toLowerCase();
	} catch {
		return '';
	}
};
type TestState = { phase: 'idle' | 'testing' | 'ok' | 'refused' | 'unreachable'; message?: string };

function ProviderStep( { data, setData }: { data: SettingsResponse; setData: ( d: SettingsResponse ) => void } ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	const [ provider, setProvider ] = useState< SetupId >( 'anthropic' );
	const [ key, setKey ] = useState( '' );
	const [ show, setShow ] = useState( false );
	const [ model, setModel ] = useState( '' );
	const [ baseUrl, setBaseUrl ] = useState( '' );
	const [ deployment, setDeployment ] = useState( '' );
	const [ apiVersion, setApiVersion ] = useState( '' );
	const [ customName, setCustomName ] = useState( '' );
	// A Custom entry made by an earlier Test here: retries update it rather than add another.
	const [ customId, setCustomId ] = useState( '' );
	const [ test, setTest ] = useState< TestState >( { phase: 'idle' } );
	const [ using, setUsing ] = useState( '' );
	useEffect( () => {
		loadProviders().then( setList, ( e ) => setLoadError( errorText( e ) ) );
	}, [] );
	const chosen = agentProviderOf( data.settings );
	const configured = ( list ?? [] ).filter( pickable );
	const native = isNative( provider );
	const custom = provider === 'custom';
	const azure = provider === 'azure';
	const local = provider === 'ollama' || provider === 'lmstudio';
	const needsKey = ! local && ! custom;
	const needsModel = ! native && ! azure;
	const hasUrl = azure || local || custom;
	const name = custom ? customName.trim() || ADD_LABEL.custom : PROVIDER_LABELS[ provider ] ?? provider;
	const pick = ( id: SetupId ) => {
		setProvider( id );
		setBaseUrl( DEFAULT_URL[ id ] ?? '' );
		setTest( { phase: 'idle' } );
	};
	/** Makes it the agent's provider (§21.5 "preselects the new provider"). */
	const choose = async ( id: string, extra: Record< string, unknown > = {} ) => setData( await post< SettingsResponse >( '/admin/settings', { agent_provider: id, ...extra } ) );

	const runTest = async () => {
		setTest( { phase: 'testing' } );
		try {
			let id: string = provider;
			const k = key.trim() ? { key: key.trim() } : {};
			if ( custom && ! customId ) {
				// With no name typed it is named after the host; when that name is taken, try "host 2", "host 3"…
				// A typed name that is taken says so.
				const auto = ! customName.trim();
				const base = customName.trim() || hostOf( baseUrl );
				let made: ProviderInfo | null = null;
				for ( let n = 1; ! made; n++ ) {
					try {
						made = await post< ProviderInfo >( '/admin/providers/custom', { name: n === 1 ? base : `${ base } ${ n }`, base_url: baseUrl.trim(), ...k } );
					} catch ( e ) {
						if ( ! auto || n >= 9 || ( e as { code?: string } ).code !== 'duplicate_name' ) throw e;
					}
				}
				id = made.id;
				setCustomId( id );
			} else {
				if ( custom ) id = customId;
				const conn = hasUrl ? { base_url: baseUrl.trim(), ...( azure ? { deployment: deployment.trim(), api_version: apiVersion.trim() } : {} ), ...( custom && customName.trim() ? { name: customName.trim() } : {} ) } : {};
				await post( `/admin/providers/${ id }`, { ...k, ...conn } );
			}
			// A service tests with a model from its own list, so load the list first.
			if ( needsModel ) await post( `/admin/providers/${ id }/models/refresh` ).catch( () => undefined );
			const r = await post< ProviderTest >( `/admin/providers/${ id }/test`, needsModel ? { model: model.trim() } : undefined );
			if ( r.ok ) {
				await choose( id, needsModel ? { provider_models: { ...data.settings.provider_models, [ id ]: model.trim() } } : {} );
				setKey( '' );
				setTest( { phase: 'ok' } );
				loadProviders().then( setList, () => undefined );
			} else if ( /^status_40[13]$/.test( r.code ) ) {
				setTest( { phase: 'refused', message: r.message } );
			} else {
				setTest( { phase: 'unreachable', message: r.message } );
			}
		} catch ( e ) {
			setTest( { phase: 'refused', message: errorText( e ) } );
		}
	};
	const useExisting = async ( id: string ) => {
		setUsing( id );
		setLoadError( '' );
		try {
			await choose( id );
		} catch ( e ) {
			setLoadError( errorText( e ) );
		} finally {
			setUsing( '' );
		}
	};
	const canTest = ( ! needsKey || !! key.trim() ) && ( ! needsModel || !! model.trim() ) && ( ! hasUrl || !! baseUrl.trim() ) && ( ! azure || ( !! deployment.trim() && !! apiVersion.trim() ) );
	const info = list?.find( ( p ) => p.id === provider );
	const modelLabel = needsModel ? model.trim() : info?.models?.find( ( m ) => m.default )?.label ?? info?.models?.[ 0 ]?.label ?? '';
	const host = PROVIDER_HOST[ provider ] ?? hostOf( baseUrl );
	const summary = !! list && ( configured.length > 0 || chosen === 'mock' ) && ! adding && test.phase !== 'ok';
	const field = ( id: string, label: string, value: string, set: ( v: string ) => void, extra: { hint?: string; placeholder?: string; type?: string } = {} ) => (
		<div className="field">
			<label className="field__label" htmlFor={ id }>
				{ label }
			</label>
			<input id={ id } className="field__input field__input--wide" type={ extra.type ?? 'text' } spellCheck={ false } placeholder={ extra.placeholder } value={ value } onChange={ ( e ) => set( e.target.value ) } aria-describedby={ extra.hint ? `${ id }-hint` : undefined } />
			{ extra.hint && (
				<p className="field__hint" id={ `${ id }-hint` }>
					{ extra.hint }
				</p>
			) }
		</div>
	);

	return (
		<>
			<div className="card__heading">
				<h3 className="card__title">{ __( 'Connect the AI', 'sigma' ) }</h3>
				<p className="card__description">{ __( 'The agent answers visitors with your AI provider\'s API key. You add it once, and you pay the provider for what you use.', 'sigma' ) }</p>
			</div>
			{ loadError && <Notice kind="danger">{ loadError }</Notice> }
			{ ! list && ! loadError && <SkeletonRows rows={ 3 } label={ __( 'Loading providers', 'sigma' ) } /> }
			{ summary && (
				<div className="stack stack--tight" data-summary="providers">
					{ configured.map( ( p ) => (
						<div key={ p.id } className="psummary">
							<ProviderMark id={ p.id } />
							<div className="psummary__text">
								<div className="psummary__title">{ labelOf( p ) }</div>
								<div className="setting__note">{ chosen === p.id ? __( 'The AI agent uses it', 'sigma' ) : __( 'Set up in API Providers', 'sigma' ) }</div>
							</div>
							{ chosen === p.id ? (
								<span className="badge badge--success">{ __( 'In use', 'sigma' ) }</span>
							) : (
								<button type="button" className="button" disabled={ !! using } onClick={ () => void useExisting( p.id ) }>
									{ using === p.id ? __( 'Saving…', 'sigma' ) : __( 'Use this', 'sigma' ) }
								</button>
							) }
						</div>
					) ) }
					{ chosen === 'mock' && <Notice>{ __( 'The agent uses the Test provider (no AI, local sites only).', 'sigma' ) }</Notice> }
					<div className="setting__inline">
						<button type="button" className="button" onClick={ () => setAdding( true ) }>
							<Icon name="plus" />
							{ __( 'Add another', 'sigma' ) }
						</button>
						<a className="button button--link" href="#api-providers">
							{ __( 'Manage providers', 'sigma' ) }
						</a>
					</div>
				</div>
			) }
			{ list && ! summary && (
				<>
					<fieldset className="field ptiles-field">
						<legend className="field__label">{ __( 'Provider', 'sigma' ) }</legend>
						<div className="ptiles">
							{ PROVIDER_ORDER.map( ( id ) => (
								<label key={ id } className={ `ptile${ provider === id ? ' is-on' : '' }` }>
									<input className="ptile__input" type="radio" name="da-setup-provider" checked={ provider === id } onChange={ () => pick( id ) } />
									<ProviderMark id={ id } />
									<span className="ptile__text">
										<span className="ptile__title">{ ADD_LABEL[ id ] ?? PROVIDER_LABELS[ id ] }</span>
										<span className="ptile__desc">{ TILE_HINT[ id ] ?? ADD_HINT[ id ] }</span>
									</span>
								</label>
							) ) }
						</div>
					</fieldset>
					{ custom && field( 'da-setup-name', __( 'Name', 'sigma' ), customName, setCustomName, { placeholder: __( 'e.g. Company server', 'sigma' ), hint: __( 'Shown in API Providers and in the AI agent\'s provider choice.', 'sigma' ) } ) }
					{ hasUrl &&
						field( 'da-setup-base-url', __( 'Base URL', 'sigma' ), baseUrl, setBaseUrl, {
							type: 'url',
							placeholder: 'https://',
							hint: azure ? __( 'Your Azure resource, for example https://NAME.openai.azure.com', 'sigma' ) : __( 'https only; http only for a server on this machine (Ollama, LM Studio).', 'sigma' ),
						} ) }
					{ azure && (
						<>
							{ field( 'da-setup-deployment', __( 'Deployment', 'sigma' ), deployment, setDeployment, { hint: __( 'The deployment name in Azure AI Foundry. Azure lists no models, so type it.', 'sigma' ) } ) }
							{ field( 'da-setup-api-version', __( 'API version', 'sigma' ), apiVersion, setApiVersion, { placeholder: '2024-10-21' } ) }
						</>
					) }
					{ needsModel && field( 'da-setup-model', __( 'Model', 'sigma' ), model, setModel, { hint: __( 'The model ID as the service lists it. You can change it later under AI agent → Connection.', 'sigma' ) } ) }
					{ local ? (
						<p className="field__hint">{ provider === 'ollama' ? __( 'Runs on this server, so no key is needed. Ollama must be running on port 11434.', 'sigma' ) : __( 'Runs on this server, so no key is needed. Start LM Studio\'s local server on port 1234.', 'sigma' ) }</p>
					) : (
						<div className="field">
							<label className="field__label" htmlFor="da-setup-key">
								{ needsKey ? __( 'API key', 'sigma' ) : __( 'API key (optional)', 'sigma' ) }
							</label>
							<div className="setting__inline">
								<input
									id="da-setup-key"
									className="field__input field__input--wide"
									type={ show ? 'text' : 'password' }
									autoComplete="off"
									spellCheck={ false }
									placeholder={ __( 'Paste the key', 'sigma' ) }
									value={ key }
									aria-invalid={ test.phase === 'refused' || undefined }
									aria-describedby="da-setup-key-hint"
									onChange={ ( e ) => {
										setKey( e.target.value );
										if ( test.phase !== 'testing' ) setTest( { phase: 'idle' } );
									} }
								/>
								<button type="button" className="button" aria-pressed={ show } onClick={ () => setShow( ! show ) }>
									{ show ? __( 'Hide', 'sigma' ) : __( 'Show', 'sigma' ) }
								</button>
							</div>
							<p className="field__hint" id="da-setup-key-hint">
								{ custom ? __( 'Only if your server asks for one.', 'sigma' ) : __( 'Stored encrypted on this site. It is never shown again or sent to the browser.', 'sigma' ) }
							</p>
						</div>
					) }
					<div className="setting__inline">
						<button type="button" className="button button--primary" disabled={ ! canTest || test.phase === 'testing' } onClick={ () => void runTest() }>
							{ test.phase === 'testing' && <span className="spinner spinner--sm" aria-hidden="true" /> }
							{ test.phase === 'testing' ? __( 'Testing…', 'sigma' ) : __( 'Test connection', 'sigma' ) }
						</button>
						{ adding && (
							<button type="button" className="button" onClick={ () => setAdding( false ) }>
								{ __( 'Cancel', 'sigma' ) }
							</button>
						) }
						{ data.settings.mock_allowed && ! adding && (
							<button type="button" className="button button--link" disabled={ !! using } onClick={ () => void useExisting( 'mock' ) }>
								{ __( 'Use the Test provider (no AI, local sites only)', 'sigma' ) }
							</button>
						) }
					</div>
				</>
			) }
			<div role="status" aria-live="polite">
				{ test.phase === 'ok' && (
					<Notice kind="success">
						<strong>{ /* translators: %s: provider name. */ sprintf( __( 'Connected. %s answered.', 'sigma' ), name ) }</strong>{ ' ' }
						{ /* translators: %s: model or provider name. */ sprintf( __( 'The AI agent now answers with %s. The key is stored encrypted on this site.', 'sigma' ), modelLabel || name ) }
					</Notice>
				) }
				{ test.phase === 'refused' && (
					<Notice kind="danger">
						<strong>{ /* translators: %s: provider name. */ sprintf( __( '%s didn\'t accept this.', 'sigma' ), name ) }</strong> { test.message || __( 'Check the key and try again.', 'sigma' ) }
					</Notice>
				) }
				{ test.phase === 'unreachable' && (
					<Notice kind="warning">
						<strong>{ /* translators: %s: provider name. */ sprintf( __( 'Couldn\'t reach %s.', 'sigma' ), name ) }</strong>{ ' ' }
						{ host ? /* translators: %s: host name. */ sprintf( __( 'This site may block outgoing requests. Your host can allow %s.', 'sigma' ), host ) : test.message }
					</Notice>
				) }
			</div>
			<p className="field__hint">{ __( 'Nothing is sent to a provider until you test a key. You can add more providers later in Settings → API Providers.', 'sigma' ) }</p>
		</>
	);
}
