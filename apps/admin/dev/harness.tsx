/**
 * Test harness for the admin app (never shipped): supplies what WordPress gives the built admin.js on a real
 * screen, React as wp.element, ReactJSXRuntime, wp.apiFetch (here the in-memory mock) and SigmaAdmin,
 * then loads build/admin/admin.js exactly as built.
 */
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';
import * as JSXRuntime from 'react/jsx-runtime';
import * as i18n from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import apiFetch from '@wordpress/api-fetch';
import { mockApiFetch } from './mock-api';
import { TEST_LOCALE } from './test-locale';

const w = window as unknown as Record< string, unknown >;
// WordPress's own apiFetch (middlewares included), with the in-memory mock in place of the network.
apiFetch.setFetchHandler( ( options ) => mockApiFetch( options as { path?: string; method?: string; data?: unknown; headers?: Record< string, string > } ) );
w.wp = { element: { ...React, ...ReactDOMClient, createInterpolateElement }, apiFetch, i18n };
// Translations, as WordPress loads them: wp_set_script_translations() prints setLocaleData( <the JSON file>, 'sigma' )
// before admin.js. ?lang=de loads a small test dictionary; ?lang=pseudo brackets every translated string, so text that
// never went through __() stands out.
const lang = new URLSearchParams( location.search ).get( 'lang' );
if ( lang === 'de' ) i18n.setLocaleData( TEST_LOCALE, 'sigma' );
if ( lang === 'pseudo' ) {
	for ( const f of [ 'i18n.gettext_sigma', 'i18n.ngettext_sigma', 'i18n.gettext_with_context_sigma', 'i18n.ngettext_with_context_sigma' ] ) {
		addFilter( f, 'sigma/pseudo', ( t: string ) => `⟦${ t }⟧` );
	}
}
w.ReactJSXRuntime = JSXRuntime;
// adminUrl as WordPress sends it: admin_url( 'admin.php' ).
const q0 = new URLSearchParams( location.search );
w.SigmaAdmin = { canManage: true, adminUrl: `${ location.origin }/wp-admin/admin.php`, homeUrl: location.origin + '/', restRoot: '/wp-json/', nonce: 'test', botName: q0.get( 'bot' ) || 'Sigma', widgetI18n: q0.get( 'lang' ) === 'de' ? { 'Ask a question': 'Stellen Sie eine Frage' } : {} };

// ?remyicon=1: the header icon as PHP sends it for a built-in (Remy_Icon::header_icon): the default accents' discs,
// light #1d1d1f with a white mark and dark #f5f5f7 with a #15171b mark (fixture SVGs in the same shape).
if ( q0.get( 'remyicon' ) === '1' ) {
	const disc = ( bg: string, ink: string ) => 'data:image/svg+xml;utf8,' + encodeURIComponent( `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><circle cx="16" cy="16" r="16" fill="${ bg }"/><path fill="${ ink }" d="M15.75 8.17a2.19 2.19 0 0 1 2.19 2.19v5.98a2.19 2.19 0 0 1 -4.39 0v-5.98a2.19 2.19 0 0 1 2.19 -2.19zM23.53 8.17a2.19 2.19 0 0 1 2.19 2.19v5.98a2.19 2.19 0 0 1 -4.39 0v-5.98a2.19 2.19 0 0 1 2.19 -2.19z"/></svg>` );
	( w.SigmaAdmin as { remyIcon: unknown } ).remyIcon = { kind: 'builtin', url: disc( '#1d1d1f', '#ffffff' ), url_dark: disc( '#f5f5f7', '#15171b' ) };
}

// ?notices=all: one of each notice PHP sends in SigmaAdmin.notices (sample texts for the harness); ?notices=moved: only
// the §21.4 upgrade notice, as an upgraded site's Settings screen gets it.
if ( q0.get( 'notices' ) === 'moved' ) {
	( w.SigmaAdmin as { notices: unknown[] } ).notices = [ { id: 'providers-moved', tone: 'info', text: 'Your AI provider moved to Settings → API Providers. Nothing changed.', dismissible: true, action: { label: 'Open API Providers', url: '/wp-admin/admin.php?page=sigma#api-providers' } } ];
}
if ( q0.get( 'notices' ) === 'all' ) {
	( w.SigmaAdmin as { notices: unknown[] } ).notices = [
		{ id: 'bot-renamed', tone: 'info', text: 'Your bot is now called Sigma (it was Remy). You can change the name under AI agent → Identity.', dismissible: true },
		{ id: 'build-stale', tone: 'danger', title: 'The plugin\'s built files are out of date.', text: 'If you installed Sigma from git, run `npm run build` in the plugin folder.', dismissible: true },
		{ id: 'turnstile-outage', tone: 'warning', text: 'Cloudflare Turnstile can\'t be reached, so messages to your team go through with stricter limits.', dismissible: true, action: { label: 'Spam protection', url: '/wp-admin/admin.php?page=sigma#human' } },
		{ id: 'legacy-constants', tone: 'warning', text: 'Please rename these constants in wp-config.php: `DELTA_ASSISTANT_ANTHROPIC_KEY` → `SIGMA_ANTHROPIC_KEY`.', dismissible: true },
		{ id: 'handoffs-failed', tone: 'warning', text: '2 handoff emails were not sent.', dismissible: true, action: { label: 'Conversations', url: '/wp-admin/admin.php?page=sigma-conversations' } },
		{ id: 'mail-failing', tone: 'danger', text: 'The last 3 emails failed.', dismissible: true, action: { label: 'Mail settings', url: '/wp-admin/admin.php?page=sigma#human' } },
	];
}

const q = new URLSearchParams( location.search );
const root = document.getElementById( 'sigma-admin' )!;
// A wp-admin link (admin.php?page=…) opens its screen, as on a real site; ?screen= picks one directly.
const PAGES: Record< string, string > = { sigma: 'settings', 'sigma-mcp': 'mcp', 'sigma-knowledge': 'knowledge', 'sigma-conversations': 'conversations' };
const screen = q.get( 'screen' ) || PAGES[ q.get( 'page' ) || '' ] || 'knowledge';
root.dataset.screen = screen;

// The screen's first requests, answered from the page as Admin_Page::preload_paths() + rest_preload_api_request do
// (?preload=0: no preload, every request goes to the "server").
const PRELOAD: Record< string, string | string[] > = {
	settings: [ '/sigma/v1/admin/settings', '/sigma/v1/admin/providers' ],
	mcp: '/sigma/v1/admin/abilities',
	knowledge: '/sigma/v1/admin/knowledge?page=1&per_page=20&search=&status=all',
	conversations: '/sigma/v1/admin/conversations?page=1&per_page=20&search=&status=',
};
( async () => {
	if ( q.get( 'preload' ) !== '0' && PRELOAD[ screen ] ) {
		const preloaded: Record< string, { body: unknown; headers: Record< string, string > } > = {};
		for ( const path of ( [] as string[] ).concat( PRELOAD[ screen ] ) ) preloaded[ path ] = { body: await mockApiFetch( { path } ), headers: {} };
		apiFetch.use( apiFetch.createPreloadingMiddleware( preloaded ) );
		( window as unknown as { __kbCalls: unknown[] } ).__kbCalls.length = 0; // the page's own preload is not a request
	}
	const s = document.createElement( 'script' );
	s.src = '/build/admin/admin.js';
	document.body.appendChild( s );
} )();
