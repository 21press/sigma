// §21.10 (replaces agent-access.spec.ts): Sigma → MCP Access, its own page. The Agent access switch autosaves only
// abilities_enabled and flips back on an error; SIGMA_ABILITIES locks it; How to connect shows what's active; the list
// shows all 40 abilities by category with their badges, greyed while access is off. The mock answers GET /admin/abilities
// from dev/abilities-fixture.json (?abilities=off | forced-on | forced-off, ?mcp=delta | adapter | both, ?savefail=1).
import { expect, test, type Page } from '@playwright/test';

const toggle = ( p: Page ) => p.getByRole( 'checkbox', { name: /Let AI agents manage Sigma/ } );
const track = ( p: Page ) => p.locator( 'label.toggle', { has: toggle( p ) } ).locator( '.toggle__track' );
const posts = ( p: Page ) =>
	p.evaluate( () => ( window as any ).__kbCalls.filter( ( c: any ) => c.method === 'POST' && c.path.includes( '/admin/settings' ) ).map( ( c: any ) => c.data ) );

test( 'the page: on by default, 40 abilities by category, how to connect @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	await expect( page.getByRole( 'heading', { name: 'MCP Access', level: 2 } ) ).toBeVisible();
	await expect( page.locator( '#da-mcp-title use' ) ).toHaveAttribute( 'href', '#da-i-plug-connected' );
	await expect( page.getByRole( 'heading', { name: 'Agent access', exact: true } ) ).toBeVisible();
	await expect( toggle( page ) ).toBeChecked();
	await expect( toggle( page ) ).toBeEnabled();
	await expect( page.locator( '.mcp__list-head .badge' ) ).toHaveText( '40 abilities' );
	await expect( page.locator( '[data-ability]' ) ).toHaveCount( 40 );
	await expect( page.locator( '.mcp__category-title' ) ).toHaveText( [ 'Overview', 'Settings', 'AI agent', 'Knowledge base', 'Conversations', 'Mail', 'Team', 'Security and usage' ] );
	// No save button and no save bar: it saves on its own.
	await expect( page.getByRole( 'button', { name: /Save/ } ) ).toHaveCount( 0 );
	await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
	// Neither Delta nor the Adapter here: today's note, which names both; the application password link.
	await expect( page.locator( '[data-mcp="detected"] .badge' ) ).toHaveCount( 0 );
	await expect( page.getByText( /Delta theme’s MCP or the WordPress MCP Adapter plugin/ ) ).toBeVisible();
	await expect( page.getByRole( 'link', { name: 'Users → Profile' } ) ).toHaveAttribute( 'href', /profile\.php#application-passwords-section$/ );
	// Loaded from the page's preload: no request.
	const gets = await page.evaluate( () => ( window as any ).__kbCalls.filter( ( c: any ) => c.method === 'GET' ).length );
	expect( gets ).toBe( 0 );
} );

test( 'each category is a closed disclosure with its counts; texts show `code`, never raw backticks (DSGN on #17) @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	const settings = page.locator( 'details[data-category="sigma-settings"]' );
	await expect( page.locator( 'details.mcp__category[open]' ) ).toHaveCount( 0 );
	await expect( settings.locator( '.mcp__category-sum' ) ).toHaveText( '5 abilities · 1 can change data · 2 can delete' );
	await expect( page.locator( 'details[data-category="sigma-overview"] .mcp__category-sum' ) ).toHaveText( '1 ability' );
	await expect( settings.locator( '[data-ability="sigma/update-settings"]' ) ).toBeHidden();
	// Desktop: closed, the whole page fits in about one screen.
	if ( ( page.viewportSize()?.width ?? 0 ) >= 1000 ) expect( await page.evaluate( () => document.documentElement.scrollHeight ) ).toBeLessThan( 2000 );
	await settings.locator( 'summary' ).click();
	await expect( settings.locator( '[data-ability="sigma/update-settings"]' ) ).toBeVisible();
	await expect( settings.locator( '[data-ability="sigma/update-settings"] .mcp__ability-desc code' ).first() ).toHaveText( 'settings' );
	expect( await page.locator( '.mcp__ability-desc, .mcp__category .setting__note' ).evaluateAll( ( els ) => els.filter( ( e ) => e.textContent!.includes( '`' ) ).length ) ).toBe( 0 );
	// The count is a count, not a status: no dot.
	expect( await page.locator( '.mcp__list-head .badge' ).evaluate( ( el ) => getComputedStyle( el, '::before' ).display ) ).toBe( 'none' );
} );

test( 'access off: the list is not faded (it stays readable), the notice says why', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp&abilities=off' );
	await expect( page.locator( '[data-abilities="off"]' ) ).toBeVisible();
	const faded = await page.locator( '.mcp__category, .mcp__category *' ).evaluateAll( ( els ) => els.filter( ( e ) => Number( getComputedStyle( e ).opacity ) < 1 ).length );
	expect( faded ).toBe( 0 );
} );

test( 'the badges follow each ability\'s annotations', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	const badges = ( name: string ) => page.locator( `[data-ability="${ name }"] .mcp__badges .badge` );
	await expect( badges( 'sigma/get-overview' ) ).toHaveText( [ 'Read-only' ] );
	await expect( badges( 'sigma/update-settings' ) ).toHaveText( [ 'Changes data' ] );
	await expect( badges( 'sigma/delete-conversations' ) ).toHaveText( [ 'Deletes' ] );
	await expect( badges( 'sigma/remove-provider' ) ).toHaveText( [ 'Deletes' ] );
	// No Delta: no approval badge anywhere.
	await expect( page.getByText( 'Needs approval in Delta' ) ).toHaveCount( 0 );
} );

test( 'with Delta: its gateway URL, and destructive abilities need approval in Delta @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp&mcp=both' );
	const found = page.locator( '[data-mcp="detected"]' );
	// rest_url( '21press-delta/mcp' ), built from SigmaAdmin.restRoot (the harness sends /wp-json/).
	await expect( found.locator( '.mcp__url' ) ).toHaveText( '/wp-json/21press-delta/mcp' );
	await expect( found ).toContainText( 'WordPress MCP Adapter is active.' );
	await expect( page.locator( '[data-ability="sigma/delete-conversations"] .badge' ) ).toHaveText( [ 'Deletes', 'Needs approval in Delta' ] );
	await expect( page.locator( '[data-ability="sigma/get-overview"] .badge' ) ).toHaveText( [ 'Read-only' ] );
	const destructive = await page.locator( '[data-ability]' ).filter( { hasText: 'Needs approval in Delta' } ).count();
	expect( destructive ).toBe( await page.locator( '[data-ability]' ).filter( { has: page.locator( '.badge--danger' ) } ).count() );
} );

test( 'the switch autosaves only abilities_enabled, says Saved, and a reload keeps it @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	await track( page ).click();
	await expect( toggle( page ) ).not.toBeChecked();
	await expect( page.locator( '.mcp__saved' ) ).toHaveText( 'Saved' );
	expect( await posts( page ) ).toEqual( [ { abilities_enabled: false } ] );
	// Off: the list stays, greyed, with the note.
	await expect( page.locator( '[data-abilities="off"]' ) ).toBeVisible();
	await expect( page.getByText( 'Agents can’t use these while agent access is off.' ) ).toBeVisible();
	await expect( page.locator( '[data-ability]' ) ).toHaveCount( 40 );
	await page.reload();
	await expect( toggle( page ) ).not.toBeChecked();
	await track( page ).click();
	await expect( toggle( page ) ).toBeChecked();
	expect( await posts( page ) ).toEqual( [ { abilities_enabled: true } ] );
	await expect( page.locator( '[data-abilities="on"]' ) ).toBeVisible();
} );

test( 'a failed save flips the switch back and says why @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp&savefail=1' );
	await track( page ).click();
	await expect( page.locator( '.notice--danger' ) ).toContainText( 'Not saved: There has been a critical error on this website.' );
	await expect( toggle( page ) ).toBeChecked();
	await expect( page.locator( '.mcp__saved' ) ).toHaveText( '' );
} );

for ( const [ q, on, text ] of [
	[ 'forced-off', false, 'SIGMA_ABILITIES is false in wp-config.php, so agent access is off whatever this says.' ],
	[ 'forced-on', true, 'SIGMA_ABILITIES is true in wp-config.php, so agent access is on whatever this says.' ],
] as const ) {
	test( `SIGMA_ABILITIES ${ on } in wp-config: the switch is ${ on ? 'on' : 'off' }, disabled, and says why @mobile`, async ( { page } ) => {
		await page.goto( `/wp-admin/admin.php?page=sigma-mcp&abilities=${ q }` );
		await expect( toggle( page ) ).toBeDisabled();
		on ? await expect( toggle( page ) ).toBeChecked() : await expect( toggle( page ) ).not.toBeChecked();
		await expect( page.getByText( text ) ).toBeVisible();
	} );
}

test( 'keyboard: Tab reaches the switch, Space flips and saves it', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	await toggle( page ).focus();
	await expect( toggle( page ) ).toBeFocused();
	await page.keyboard.press( 'Space' );
	await expect( toggle( page ) ).not.toBeChecked();
	await expect( page.locator( '.mcp__saved' ) ).toHaveText( 'Saved' );
	expect( await posts( page ) ).toEqual( [ { abilities_enabled: false } ] );
} );

test( 'light and dark (the switcher, clicked): notes, hints and descriptions are readable, 4.5:1 or more', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp&mcp=both' );
	// Open every category (real clicks): text in a closed disclosure isn't rendered, so its colours aren't current.
	for ( const summary of await page.locator( 'details.mcp__category > summary' ).all() ) await summary.click();
	const ratios = () =>
		page.evaluate( () => {
			// color-mix() badges compute to color(srgb r g b) with 0–1 channels; rgb() has 0–255.
			const rgb = ( c: string ) => ( c.match( /[\d.]+/g ) || [] ).slice( 0, 3 ).map( ( v ) => Number( v ) * ( c.startsWith( 'color(' ) ? 255 : 1 ) );
			const lum = ( c: number[] ) => {
				const [ r, g, b ] = c.map( ( v ) => ( ( v /= 255 ) <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 ) );
				return 0.2126 * r + 0.7152 * g + 0.0722 * b;
			};
			const bg = ( el: Element | null ): string => {
				for ( let e = el; e; e = e.parentElement ) {
					const c = getComputedStyle( e ).backgroundColor;
					if ( c !== 'rgba(0, 0, 0, 0)' && c !== 'transparent' ) return c;
				}
				return 'rgb(255, 255, 255)';
			};
			return Array.from( document.querySelectorAll( '.columns__main :is(.setting__note, .toggle__hint, .mcp__ability-desc, .mcp__ability-name, .mcp__badges .badge)' ) ).map( ( el ) => {
				const a = lum( rgb( getComputedStyle( el ).color ) );
				const b = lum( rgb( bg( el ) ) );
				return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
			} );
		} );
	for ( const look of [ 'light', 'dark' ] ) {
		if ( look === 'dark' ) {
			await page.getByRole( 'switch', { name: 'Dark look' } ).click();
			await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
		}
		await page.waitForTimeout( 1000 ); // let the colour transition finish before reading styles
		const r = await ratios();
		expect( r.length ).toBeGreaterThan( 40 );
		for ( const x of r ) expect( x, look ).toBeGreaterThanOrEqual( 4.5 );
	}
} );

test( 'phone and 1280–1600 px: no sideways scroll @mobile', async ( { page } ) => {
	for ( const width of [ 390, 1280, 1600 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await page.goto( '/wp-admin/admin.php?page=sigma-mcp&mcp=both' );
		await expect( page.locator( '[data-ability]' ) ).toHaveCount( 40 );
		expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ), `${ width }` ).toBe( true );
	}
} );

test( 'the "Abilities" heading and its count pill are centred on one line (within 1 px) @mobile', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=sigma-mcp' );
	const head = page.locator( '.mcp__list-head' );
	const mid = async ( sel: string ) => {
		const b = ( await head.locator( sel ).boundingBox() )!;
		return b.y + b.height / 2;
	};
	expect( Math.abs( ( await mid( '.card__section-title' ) ) - ( await mid( '.badge--count' ) ) ) ).toBeLessThanOrEqual( 1 );
	// The same for every category's title and its counts.
	for ( const c of await page.locator( '.mcp__category-head' ).all() ) {
		const t = ( await c.locator( '.mcp__category-title' ).boundingBox() )!;
		const n = ( await c.locator( '.mcp__category-sum' ).boundingBox() )!;
		if ( n.y >= t.y + t.height - 1 ) continue; // on a phone the summary wraps under its title, by design
		expect( Math.abs( t.y + t.height / 2 - ( n.y + n.height / 2 ) ) ).toBeLessThanOrEqual( 1 );
	}
} );
