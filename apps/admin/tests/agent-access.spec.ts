// §20.2 / §20.6: Settings → Advanced → Agent access, the kill switch for Sigma's WordPress abilities (MCP).
// On by default; saved through the normal save bar; SIGMA_ABILITIES in wp-config.php locks it (the toggle is
// disabled and says why). The mock answers `abilities: { enabled, count: 34, forced }` (?abilities=…).
import { expect, test, type Page } from '@playwright/test';

const toggle = ( p: Page ) => p.getByRole( 'checkbox', { name: /Let AI agents manage Sigma/ } );
const track = ( p: Page ) => p.locator( 'label.toggle', { has: toggle( p ) } ).locator( '.toggle__track' );
const posts = ( p: Page ) =>
	p.evaluate( () => ( window as any ).__kbCalls.filter( ( c: any ) => c.method === 'POST' && c.path.includes( '/admin/settings' ) ).map( ( c: any ) => c.data ) );

test( 'the Advanced tab: on by default, how many abilities, how to connect @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await page.locator( '.tabs__tab', { hasText: 'Advanced' } ).click();
	await expect( page ).toHaveURL( /#advanced$/ );
	await expect( page.locator( '.tabs__tab--current' ) ).toHaveText( 'Advanced' );
	await expect( page.getByRole( 'heading', { name: 'Agent access', exact: true } ) ).toBeVisible();
	await expect( toggle( page ) ).toBeChecked();
	await expect( toggle( page ) ).toBeEnabled();
	await expect( page.getByText( '34 abilities are available to agents.' ) ).toBeVisible();
	await expect( page.getByText( /Delta theme’s MCP or the WordPress MCP Adapter plugin, signed in as a WordPress user/ ) ).toBeVisible();
	await expect( page.getByText( /Agents act as the WordPress user they sign in as/ ) ).toBeVisible();
	await expect( page.getByText( /SIGMA_ABILITIES/ ) ).toHaveCount( 0 );
	// The page-cache warning is about the look and texts; it isn't on this tab.
	await expect( page.getByText( /clear your page cache/ ) ).toHaveCount( 0 );
} );

test( 'switching it off and saving sends abilities_enabled: false and updates the line; on again sends true @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#advanced' );
	await expect( toggle( page ) ).toBeChecked();
	await track( page ).click();
	await expect( toggle( page ) ).not.toBeChecked();
	await expect( page.getByText( 'Agents can’t use any of Sigma’s 34 abilities.' ) ).toBeVisible();
	await expect( page.locator( '.save-bar' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Changes saved.' ) ).toBeVisible();
	await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
	expect( ( await posts( page ) ).at( -1 ) ).toEqual( { abilities_enabled: false } );
	await expect( toggle( page ) ).not.toBeChecked(); // from the server's answer now, not the draft

	await track( page ).click();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
	expect( ( await posts( page ) ).at( -1 ) ).toEqual( { abilities_enabled: true } );
	await expect( page.getByText( '34 abilities are available to agents.' ) ).toBeVisible();
} );

test( 'saved off: it loads off', async ( { page } ) => {
	await page.goto( '/?screen=settings&abilities=off#advanced' );
	await expect( toggle( page ) ).not.toBeChecked();
	await expect( page.getByText( 'Agents can’t use any of Sigma’s 34 abilities.' ) ).toBeVisible();
} );

for ( const [ q, on ] of [ [ 'forced-off', false ], [ 'forced-on', true ] ] as const ) {
	test( `SIGMA_ABILITIES ${ on } in wp-config: the toggle is ${ on ? 'on' : 'off' }, disabled, and says why @mobile`, async ( { page } ) => {
		// forced-on with the setting stored off: the constant wins.
		await page.goto( `/?screen=settings&abilities=${ q }#advanced` );
		await expect( toggle( page ) ).toBeDisabled();
		if ( on ) await expect( toggle( page ) ).toBeChecked();
		else await expect( toggle( page ) ).not.toBeChecked();
		await expect( page.getByText( `SIGMA_ABILITIES is ${ on } in wp-config.php, so agent access is ${ on ? 'on' : 'off' } whatever this says.` ) ).toBeVisible();
		await expect( page.getByText( on ? '34 abilities are available to agents.' : 'Agents can’t use any of Sigma’s 34 abilities.' ) ).toBeVisible();
		await track( page ).click( { force: true } ); // a real click on the locked switch changes nothing
		await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
		if ( on ) await expect( toggle( page ) ).toBeChecked();
		else await expect( toggle( page ) ).not.toBeChecked();
	} );
}

test( 'an older server without the abilities field: the toggle shows, the count line does not', async ( { page } ) => {
	await page.goto( '/?screen=settings&abilities=none#advanced' );
	await expect( toggle( page ) ).toBeChecked();
	await expect( page.getByText( /abilities are available|can’t use any/ ) ).toHaveCount( 0 );
} );

test( 'keyboard: Tab reaches the switch, Space flips it', async ( { page } ) => {
	await page.goto( '/?screen=settings#advanced' );
	await toggle( page ).focus();
	await expect( toggle( page ) ).toBeFocused();
	await page.keyboard.press( 'Space' );
	await expect( toggle( page ) ).not.toBeChecked();
	await expect( page.locator( '.save-bar' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Discard' } ).click();
	await expect( toggle( page ) ).toBeChecked();
} );

test( 'light and dark (the switcher, clicked): the note and hint text are readable, 4.5:1 or more', async ( { page } ) => {
	await page.goto( '/?screen=settings#advanced' );
	const ratios = () =>
		page.evaluate( () => {
			const rgb = ( c: string ) => ( c.match( /[\d.]+/g ) || [] ).slice( 0, 3 ).map( Number );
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
			return Array.from( document.querySelectorAll( '.columns__main .setting__note, .columns__main .toggle__hint' ) ).map( ( el ) => {
				const a = lum( rgb( getComputedStyle( el ).color ) );
				const b = lum( rgb( bg( el ) ) );
				return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
			} );
		} );
	for ( const look of [ 'light', 'dark' ] ) {
		if ( look === 'dark' ) {
			await page.getByRole( 'button', { name: 'Switch to dark look' } ).click();
			await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
		}
		await page.waitForTimeout( 1000 ); // let the colour transition finish before reading styles
		const r = await ratios();
		expect( r.length ).toBeGreaterThanOrEqual( 3 );
		for ( const x of r ) expect( x, look ).toBeGreaterThanOrEqual( 4.5 );
	}
} );

test( 'narrow screen: the tab bar scrolls so the current tab (Advanced, the last) is in view @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( '/?screen=settings#advanced' );
	const cur = page.locator( '.tabs__tab--current' );
	await expect( cur ).toHaveText( 'Advanced' );
	const inNav = () =>
		page.evaluate( () => {
			const n = document.querySelector( '.tabs--nav' )!.getBoundingClientRect();
			const c = document.querySelector( '.tabs__tab--current' )!.getBoundingClientRect();
			return c.left >= n.left - 0.5 && c.right <= n.right + 0.5;
		} );
	await expect.poll( inNav ).toBe( true );
	// Loaded wide, then narrowed (a phone turned): still in view.
	await page.setViewportSize( { width: 1280, height: 844 } );
	await page.reload();
	await expect( cur ).toHaveText( 'Advanced' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await expect.poll( inNav ).toBe( true );
	await page.locator( '.tabs--nav' ).evaluate( ( el ) => ( el.scrollLeft = 0 ) );
	await page.evaluate( () => ( location.hash = '#chat-box' ) );
	await expect( cur ).toHaveText( 'Chat box' );
	await expect.poll( inNav ).toBe( true );
} );
