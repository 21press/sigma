/**
 * Sigma → MCP Access (plan §21.10, §20.2): the switch for Sigma's WordPress abilities, which MCP layers (the Delta
 * theme's gateway, the WordPress MCP Adapter) give to AI agents, how to connect one, and every ability with what it may
 * do. The switch saves at once (only `abilities_enabled`); SIGMA_ABILITIES in wp-config.php overrides it. The list is
 * read from the definitions (GET /admin/abilities), so it shows while access is off too.
 */
import { useCallback, useEffect, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { errorText, get, post } from './api';
import type { SettingsResponse } from './types';
import { AppNotices, Group, Icon, withCode, LoadError, MakerCard, Notice, Row, Sections, Shell, SkeletonRows, Toggle } from './ui';

export interface AbilityInfo {
	name: string;
	label: string;
	description: string;
	readonly: boolean;
	destructive: boolean;
}
export interface AbilitiesResponse {
	enabled: boolean;
	/** SIGMA_ABILITIES: true or false when set in wp-config.php, else null. */
	forced: boolean | null;
	count: number;
	/** What's active on this site: the Delta theme (its MCP gateway), the WordPress MCP Adapter plugin. */
	/** §21.10: booleans. A string for delta is taken as the gateway URL the server already built. */
	mcp: { delta: boolean | string; adapter: boolean };
	categories: { slug: string; label: string; description: string; abilities: AbilityInfo[] }[];
}

/** The Delta theme's MCP gateway on this site: rest_url( '21press-delta/mcp' ). */
// rest_url( '21press-delta/mcp' ) from rest_url( 'sigma/v1/' ); works for /wp-json/ and ?rest_route=/ roots.
const deltaGateway = () => ( window.SigmaAdmin?.restRoot ?? '/wp-json/sigma/v1/' ).replace( /sigma\/v1\/?$/, '' ).replace( /\/?$/, '/' ) + '21press-delta/mcp';
const profileUrl = () => window.SigmaAdmin.adminUrl.replace( /admin\.php$/, 'profile.php' ) + '#application-passwords-section';

/** "Sigma: knowledge base" → "Knowledge base" (sentence case, without the plugin prefix). */
function categoryTitle( label: string ): string {
	const t = label.replace( /^Sigma:\s*/, '' );
	return t.charAt( 0 ).toLocaleUpperCase() + t.slice( 1 );
}

export function McpScreen() {
	const [ data, setData ] = useState< AbilitiesResponse | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	useEffect( () => {
		get< AbilitiesResponse >( '/admin/abilities' ).then( setData, ( e ) => setError( errorText( e ) ) );
	}, [ attempt ] );
	return (
		<Shell>
			<div className="plugin__body">
				<AppNotices />
				<div className="columns">
					<div className="columns__main">
						<section className="card card--flush" aria-labelledby="da-mcp-title">
							<div className="card__header">
								<header className="page-header">
									<h2 className="page-header__title cluster" id="da-mcp-title">
										<Icon name="plug-connected" size="lg" />
										{ __( 'MCP Access', 'sigma' ) }
									</h2>
									<p className="page-header__lead">{ __( 'Let AI agents such as Claude or ChatGPT manage Sigma through MCP, signed in as a WordPress user.', 'sigma' ) }</p>
								</header>
							</div>
							<div className="card__body card__body--sections">
								{ error ? (
									<LoadError
										message={ /* translators: %s: error message. */ sprintf( __( 'MCP Access did not load: %s', 'sigma' ), error ) }
										onRetry={ () => {
											setError( '' );
											setAttempt( ( n ) => n + 1 );
										} }
									/>
								) : ! data ? (
									<SkeletonRows rows={ 8 } label={ __( 'Loading MCP Access', 'sigma' ) } />
								) : (
									<McpBody data={ data } setData={ setData } />
								) }
							</div>
						</section>
					</div>
					<aside className="columns__aside" aria-label={ __( 'Sigma', 'sigma' ) }>
						<MakerCard />
					</aside>
				</div>
			</div>
		</Shell>
	);
}

function McpBody( { data, setData }: { data: AbilitiesResponse; setData: ( d: AbilitiesResponse ) => void } ) {
	const forced = data.forced;
	const on = data.enabled;
	const [ state, setState ] = useState< { busy: boolean; saved: boolean; error: string } >( { busy: false, saved: false, error: '' } );
	const clearSaved = useCallback( () => setState( ( st ) => ( { ...st, saved: false } ) ), [] );
	useEffect( () => {
		if ( ! state.saved ) return;
		const t = window.setTimeout( clearSaved, 3000 );
		return () => window.clearTimeout( t );
	}, [ state.saved, clearSaved ] );
	/** Autosave (§21.10): only abilities_enabled; on an error the switch flips back. */
	const flip = async ( v: boolean ) => {
		const before = data;
		setData( { ...data, enabled: v } );
		setState( { busy: true, saved: false, error: '' } );
		try {
			const r = await post< SettingsResponse >( '/admin/settings', { abilities_enabled: v } );
			setData( { ...data, enabled: r.abilities?.enabled ?? r.settings.abilities_enabled ?? v } );
			setState( { busy: false, saved: true, error: '' } );
		} catch ( e ) {
			setData( before );
			setState( { busy: false, saved: false, error: errorText( e ) } );
		}
	};
	const delta = !! data.mcp?.delta;
	const gateway = typeof data.mcp?.delta === 'string' && data.mcp.delta ? data.mcp.delta : deltaGateway();
	const adapter = data.mcp?.adapter;
	return (
		<Sections>
			<Group title={ __( 'Agent access', 'sigma' ) }>
				<Row
					label={ __( 'AI agents', 'sigma' ) }
					hint={
						forced === null
							? undefined
							: forced
							? __( 'SIGMA_ABILITIES is true in wp-config.php, so agent access is on whatever this says.', 'sigma' )
							: __( 'SIGMA_ABILITIES is false in wp-config.php, so agent access is off whatever this says.', 'sigma' )
					}
				>
					<div className="setting__inline mcp__switch">
						<Toggle label={ __( 'Let AI agents manage Sigma', 'sigma' ) } hint={ __( 'Agents act as the WordPress user they sign in as, with that user’s permissions', 'sigma' ) } checked={ on } disabled={ forced !== null || state.busy } onChange={ ( v ) => void flip( v ) } />
						<span className="mcp__saved" role="status" aria-live="polite">
							{ state.busy && __( 'Saving…', 'sigma' ) }
							{ state.saved && (
								<>
									<Icon name="check" size="sm" />
									{ __( 'Saved', 'sigma' ) }
								</>
							) }
						</span>
					</div>
					{ state.error && <Notice kind="danger">{ /* translators: %s: error message. */ sprintf( __( 'Not saved: %s', 'sigma' ), state.error ) }</Notice> }
				</Row>
			</Group>

			<Group title={ __( 'How to connect', 'sigma' ) }>
				<Row label={ __( 'On this site', 'sigma' ) }>
					<div className="stack stack--tight" data-mcp="detected">
						{ delta && (
							<div className="mcp__detected">
								<span className="badge badge--success">{ __( 'Delta theme', 'sigma' ) }</span>
								<span>{ __( 'Its MCP gateway:', 'sigma' ) }</span>
								<code className="mcp__url">{ gateway }</code>
							</div>
						) }
						{ adapter && (
							<div className="mcp__detected">
								<span className="badge badge--success">{ __( 'MCP Adapter', 'sigma' ) }</span>
								<span>{ __( 'WordPress MCP Adapter is active.', 'sigma' ) }</span>
							</div>
						) }
						<p className="setting__note">{ __( 'Connect an AI agent through the Delta theme’s MCP or the WordPress MCP Adapter plugin, signed in as a WordPress user.', 'sigma' ) }</p>
					</div>
				</Row>
				<Row label={ __( 'Signing in', 'sigma' ) }>
					<p className="setting__note">
						{ createInterpolateElement( __( 'Agents sign in with an application password. Create one under <a>Users → Profile</a>.', 'sigma' ), {
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text comes from the string.
							a: <a href={ profileUrl() } />,
						} ) }
					</p>
				</Row>
			</Group>

			<div className={ `stack${ on ? '' : ' mcp__list--off' }` } data-abilities={ on ? 'on' : 'off' }>
				<div className="mcp__list-head">
					<h3 className="card__section-title">{ __( 'Abilities', 'sigma' ) }</h3>
					<span className="badge badge--count">{ /* translators: %s: number of abilities. */ sprintf( _n( '%s ability', '%s abilities', data.count, 'sigma' ), data.count.toLocaleString() ) }</span>
				</div>
				{ ! on && <Notice kind="warning">{ __( 'Agents can’t use these while agent access is off.', 'sigma' ) }</Notice> }
				{ data.categories.map( ( c ) => {
					const writes = c.abilities.filter( ( a ) => ! a.readonly && ! a.destructive ).length;
					const deletes = c.abilities.filter( ( a ) => a.destructive ).length;
					const summary = [
						/* translators: %s: number of abilities. */ sprintf( _n( '%s ability', '%s abilities', c.abilities.length, 'sigma' ), c.abilities.length.toLocaleString() ),
						writes ? /* translators: %s: number of abilities that change data. */ sprintf( _n( '%s can change data', '%s can change data', writes, 'sigma' ), writes.toLocaleString() ) : '',
						deletes ? /* translators: %s: number of abilities that delete. */ sprintf( _n( '%s can delete', '%s can delete', deletes, 'sigma' ), deletes.toLocaleString() ) : '',
					].filter( Boolean );
					return (
						<details key={ c.slug } className="panel mcp__category" data-category={ c.slug }>
							<summary className="panel__header mcp__category-head">
								<span className="mcp__category-title">{ categoryTitle( c.label ) }</span>
								<span className="mcp__category-sum">{ summary.join( ' · ' ) }</span>
								<svg className="panel__chevron icon icon--sm" aria-hidden="true">
									<use href="#da-i-chevron-down" />
								</svg>
							</summary>
							<div className="panel__body stack stack--tight">
								<p className="setting__note">{ withCode( c.description ) }</p>
								<ul className="mcp__abilities">
									{ c.abilities.map( ( a ) => (
										<li key={ a.name } className="mcp__ability" data-ability={ a.name }>
											<div className="mcp__ability-head">
												<span className="mcp__ability-label">{ a.label }</span>
												<code className="mcp__ability-name">{ a.name }</code>
												<span className="mcp__badges">
													{ a.readonly ? <span className="badge">{ __( 'Read-only', 'sigma' ) }</span> : a.destructive ? <span className="badge badge--danger">{ __( 'Deletes', 'sigma' ) }</span> : <span className="badge badge--accent">{ __( 'Changes data', 'sigma' ) }</span> }
													{ a.destructive && delta && <span className="badge">{ __( 'Needs approval in Delta', 'sigma' ) }</span> }
												</span>
											</div>
											<p className="mcp__ability-desc">{ withCode( a.description ) }</p>
										</li>
									) ) }
								</ul>
							</div>
						</details>
					);
				} ) }
			</div>
		</Sections>
	);
}
