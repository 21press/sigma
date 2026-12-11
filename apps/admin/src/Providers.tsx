/**
 * Plan §21 (ported from Flareo AI 1.1, D8/D30): the agent's AI provider and model. Keys and connections live on the
 * API Providers page (ProvidersScreen); the AI agent only points at one of them. `ProviderPicker` lists the providers
 * that are set up, then that provider's models, and never renders a key field.
 */
import { useEffect, useState, type CSSProperties, type ReactElement } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { errorText, get } from './api';
import type { NativeId, ProviderInfo, ProviderModel, Settings, SettingsResponse } from './types';
import { Icon, Notice, Row } from './ui';
import { Select, modelOptions } from './Select';
import type { SetFn } from './SettingsScreen';

export const NATIVE: NativeId[] = [ 'anthropic', 'openai', 'google' ];
export const isNative = ( id: string ): id is NativeId => ( NATIVE as string[] ).includes( id );
export const isCustom = ( id: string ) => id === 'custom' || id.startsWith( 'custom-' );

/** Names for every fixed provider. Custom entries use the owner's name (the server's label). */
export const PROVIDER_LABELS: Partial< Record< string, string > > = {
	anthropic: __( 'Anthropic (Claude)', 'sigma' ),
	openai: __( 'OpenAI', 'sigma' ),
	google: __( 'Google (Gemini)', 'sigma' ),
	openrouter: __( 'OpenRouter', 'sigma' ),
	mistral: __( 'Mistral', 'sigma' ),
	xai: __( 'xAI', 'sigma' ),
	perplexity: __( 'Perplexity', 'sigma' ),
	azure: __( 'Azure OpenAI', 'sigma' ),
	ollama: __( 'Ollama (this server)', 'sigma' ),
	lmstudio: __( 'LM Studio (this server)', 'sigma' ),
};
/** The Add list: label · muted hint. */
export const ADD_LABEL: Record< string, string > = {
	anthropic: __( 'Anthropic', 'sigma' ),
	openai: __( 'OpenAI', 'sigma' ),
	google: __( 'Google', 'sigma' ),
	custom: __( 'Custom (OpenAI-compatible)', 'sigma' ),
};
export const ADD_HINT: Record< string, string > = {
	anthropic: __( 'Claude models', 'sigma' ),
	openai: __( 'GPT models', 'sigma' ),
	google: __( 'Gemini models', 'sigma' ),
	openrouter: __( 'Many providers\' models with one key', 'sigma' ),
	mistral: __( 'Mistral models', 'sigma' ),
	xai: __( 'Grok models', 'sigma' ),
	perplexity: __( 'Sonar models, with web search', 'sigma' ),
	azure: __( 'Your own Azure deployment', 'sigma' ),
	ollama: __( 'Local models, no key needed', 'sigma' ),
	lmstudio: __( 'Local models, no key needed', 'sigma' ),
	custom: __( 'Any service with an OpenAI-style API. You can add more than one.', 'sigma' ),
};

/** Every provider in the server's order, then Custom (the Add list and the setup step). */
export const PROVIDER_ORDER = [ 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ] as const;

/** Each provider's mark, a file in assets/providers/ (no JS cost). Unknown and custom-* ids use the Custom mark. */
const MARKS: string[] = [ ...PROVIDER_ORDER ];
let markRoot: string | undefined;
export function ProviderMark( { id }: { id: string } ) {
	markRoot ??= document.querySelector< HTMLScriptElement >( 'script[src*="/build/admin/admin.js"]' )?.src.replace( /\/build\/admin\/admin\.js.*$/, '/assets/providers/' ) ?? '';
	const key = MARKS.includes( id ) ? id : 'custom';
	return <span className={ `pmark pmark--${ key }` } aria-hidden="true" style={ markRoot ? ( { '--pmark': `url("${ markRoot }${ key }.svg")` } as CSSProperties ) : undefined } />;
}

export const labelOf = ( p: Pick< ProviderInfo, 'id' | 'label' > ) => ( isCustom( p.id ) ? p.label : PROVIDER_LABELS[ p.id ] ?? p.label );

/** The agent's provider: agent_provider, else (a server from before §21) 0.2.5's `provider`. */
export const agentProviderOf = ( s: Partial< Settings > ): string => ( typeof s.agent_provider === 'string' ? s.agent_provider : s.provider ?? '' );

/** The model the agent answers with: natives keep {id}_model, the rest provider_models[id]. */
export const modelOf = ( s: Partial< Settings >, id: string ): string =>
	isNative( id ) ? String( s[ `${ id }_model` as 'anthropic_model' ] ?? '' ) : s.provider_models?.[ id ] ?? '';

// A screen that mounts two lists at once shares one request, so the page's preload (answered once) covers both;
// a later reload (after a save) asks again.
let pending: Promise< ProviderInfo[] > | null = null;
export const loadProviders = () => {
	pending ??= get< { providers: ProviderInfo[] } >( '/admin/providers' )
		.then( ( r ) => ( Array.isArray( r?.providers ) ? r.providers : [] ) )
		.finally( () => window.setTimeout( () => ( pending = null ) ) );
	return pending;
};

/** The provider list (models, readiness, used by). Loaded once per screen; reloaded when `saved` changes. */
export function useProviders( ...saved: unknown[] ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		setError( '' );
		loadProviders()
			.then( setList )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, saved ); // eslint-disable-line react-hooks/exhaustive-deps
	return { list, error };
}

/** What the picker offers: set up, so the agent can point at it. */
export const pickable = ( p: ProviderInfo ): boolean => p.configured ?? ( isNative( p.id ) ? !! p.key?.set : !! p.ready );

/** "$1 / $5": the price per million tokens in and out, or "price unknown". */
export function priceNote( m: Pick< ProviderModel, 'price' | 'price_source' > ): string {
	if ( ! m.price ) return __( 'price unknown', 'sigma' );
	/* translators: 1: USD per million input tokens, 2: USD per million output tokens. */
	return sprintf( __( '$%1$s / $%2$s', 'sigma' ), String( m.price.in ), String( m.price.out ) );
}

/**
 * AI agent → Connection: the provider (only those set up in API Providers) and its model. With none set up, an empty
 * state that links there. A provider that lost its key stays listed as "not set up", with a warning, so the saved
 * choice is never changed silently.
 */
export function ProviderPicker( { data, rev = 0, s, set, streamTest }: { data: SettingsResponse; rev?: number; s: Settings; set: SetFn; streamTest: ReactElement } ) {
	const { list, error } = useProviders( `${ rev }`, data );
	const provider = agentProviderOf( s );
	const nameOf = ( id: string ) => {
		const p = list?.find( ( x ) => x.id === id );
		return p ? labelOf( p ) : PROVIDER_LABELS[ id ] ?? id;
	};
	const offered = ( list ?? [] ).filter( pickable );
	const info = list?.find( ( p ) => p.id === provider );
	const missing = !! list && provider !== '' && provider !== 'mock' && ! offered.some( ( p ) => p.id === provider );
	const mock = !! data.settings.mock_allowed;
	const empty = !! list && offered.length === 0 && ! mock && ! missing;
	const manage = (
		<a className="provider-manage" href="#api-providers">
			{ __( 'Manage providers', 'sigma' ) }
			<Icon name="chevron-right" />
		</a>
	);
	return (
		<>
			{ empty ? (
				<Row label={ __( 'Provider', 'sigma' ) }>
					<div className="provider-empty" data-empty="providers">
						<p className="provider-empty__title">{ __( 'No AI provider yet', 'sigma' ) }</p>
						<p className="setting__note">{ __( 'Add one in API Providers, then pick it here.', 'sigma' ) }</p>
						<div className="setting__inline">
							<a className="button button--primary" href="#api-providers">
								<Icon name="plus" />
								{ __( 'Add one in API Providers', 'sigma' ) }
							</a>
						</div>
					</div>
				</Row>
			) : (
				<Row label={ __( 'Provider', 'sigma' ) } htmlFor="da-provider" hint={ __( 'Only providers set up in API Providers are listed.', 'sigma' ) }>
					<div className="setting__inline">
						<Select
							id="da-provider"
							width="wide"
							label={ __( 'Provider', 'sigma' ) }
							value={ provider }
							placeholder={ __( 'Choose a provider', 'sigma' ) }
							onChange={ ( v ) => set( 'agent_provider', v ) }
							options={ [
								...offered.map( ( p ) => ( { value: p.id, label: labelOf( p ), icon: <ProviderMark id={ p.id } /> } ) ),
								...( missing ? [ { value: provider, label: /* translators: %s: provider name. */ sprintf( __( '%s (not set up)', 'sigma' ), nameOf( provider ) ), icon: <ProviderMark id={ provider } /> } ] : [] ),
								...( ! list && provider !== '' && provider !== 'mock' ? [ { value: provider, label: nameOf( provider ) } ] : [] ),
								...( mock ? [ { value: 'mock', label: __( 'Test provider (no AI, local sites only)', 'sigma' ) } ] : [] ),
							] }
						/>
						{ manage }
					</div>
					{ missing && (
						<Notice kind="warning">
							{ /* translators: %s: provider name. */ sprintf( __( '%s has no key any more, so the agent can\'t answer. Add its key in API Providers, or pick another provider.', 'sigma' ), nameOf( provider ) ) }
						</Notice>
					) }
				</Row>
			) }
			{ error && <Notice kind="warning">{ /* translators: %s: error message. */ sprintf( __( 'The provider list did not load: %s', 'sigma' ), error ) }</Notice> }
			{ provider !== 'mock' && provider !== '' && ( isNative( provider ) ? <ModelSelect provider={ provider } info={ info } s={ s } set={ set } /> : <ServiceModel id={ provider } info={ info } s={ s } set={ set } /> ) }
			<Row label={ __( 'Streaming', 'sigma' ) } hint={ __( 'Shows whether answers can appear word by word on this server.', 'sigma' ) }>
				{ streamTest }
			</Row>
		</>
	);
}

/**
 * Model (plan v1.17): the provider's curated models, newest first, with prices. A stored model that isn't in the list
 * (older or custom) stays selectable, so saving never changes it silently.
 */
function ModelSelect( { provider, info, s, set }: { provider: NativeId; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	const field = `${ provider }_model` as 'anthropic_model' | 'openai_model' | 'google_model';
	const fromSettings = s.models?.[ provider ] ?? [];
	const models: { id: string; label: string; note: string; context?: number; default?: boolean }[] = info?.models?.length
		? info.models.map( ( m ) => ( { id: m.id, label: m.label, note: priceNote( m ), context: m.context, default: m.default } ) )
		: fromSettings.map( ( m ) => ( { id: m.id, label: m.label, note: '', default: m.default } ) );
	const fallback = models.find( ( m ) => m.default )?.id ?? fromSettings.find( ( m ) => m.default )?.id ?? models[ 0 ]?.id ?? '';
	const value = ( s[ field ] as string | undefined ) || fallback;
	const listed = models.some( ( m ) => m.id === value );
	return (
		<Row label={ __( 'Model', 'sigma' ) } htmlFor="da-model" hint={ __( 'Faster models answer sooner and cost less; the most capable ones are slower and cost more. Prices are per million tokens, in and out.', 'sigma' ) }>
			<Select
				id="da-model"
				width="wide"
				label={ __( 'Model', 'sigma' ) }
				searchPlaceholder={ __( 'Search models…', 'sigma' ) }
				value={ value }
				onChange={ ( v ) => set( field, v ) }
				options={ [
					...modelOptions( models.map( ( m ) => ( { ...m, label: m.default ? /* translators: %s: model name. */ sprintf( __( '%s (default)', 'sigma' ), m.label ) : m.label } ) ) ),
					...( ! listed && value ? [ { value, label: /* translators: %s: model id. */ sprintf( __( '%s (current, not in the list)', 'sigma' ), value ), id: value } ] : [] ),
				] }
			/>
		</Row>
	);
}

/** A preset's or Custom entry's model: typed, or picked from the list loaded in API Providers. Azure: the deployment. */
function ServiceModel( { id, info, s, set }: { id: string; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	if ( id === 'azure' ) {
		return (
			<Row label={ __( 'Model', 'sigma' ) }>
				<p className="setting__note">
					{ info?.connection?.deployment
						? /* translators: %s: Azure deployment name. */ sprintf( __( 'Azure OpenAI answers with the deployment %s, set in API Providers.', 'sigma' ), info.connection.deployment )
						: __( 'Azure OpenAI answers with the deployment set in API Providers.', 'sigma' ) }
				</p>
			</Row>
		);
	}
	const models = info?.models ?? [];
	return (
		<Row label={ __( 'Model', 'sigma' ) } htmlFor="da-service-model" hint={ models.length ? __( 'Pick from the service\'s list, or type a model ID it accepts.', 'sigma' ) : __( 'Type the model ID. “Load models” in API Providers fills a list to pick from.', 'sigma' ) }>
			<Select
				id="da-service-model"
				width="wide"
				allowCustom
				label={ __( 'Model', 'sigma' ) }
				searchPlaceholder={ __( 'Search or type a model ID…', 'sigma' ) }
				placeholder={ __( 'Choose a model', 'sigma' ) }
				value={ modelOf( s, id ) }
				onChange={ ( v ) => set( 'provider_models', { ...s.provider_models, [ id ]: v.trim() } ) }
				options={ modelOptions( models.map( ( m ) => ( { ...m, note: priceNote( m ) } ) ) ) }
			/>
		</Row>
	);
}
