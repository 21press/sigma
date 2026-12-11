// Light/dark switch (owner, 0.3.0): a pill-shaped role="switch" named "Dark look", sun on the left and moon on the
// right, a thumb that slides under the active icon (about 200 ms), none of it with reduced motion; kept after a reload.
// The page's colours ease while switching. The PHP frame draws the same switch from data-theme (Admin_Loading_Test).
import { expect, test, type Page } from '@playwright/test';

const toggle = ( p: Page ) => p.getByRole( 'switch', { name: 'Dark look' } );
/** Where the thumb sits in the switch: 'left' (light) or 'right' (dark), from its centre. */
const thumbSide = ( p: Page ) =>
	p.locator( '.plugin__theme-toggle' ).evaluate( ( el ) => {
		const b = el.getBoundingClientRect();
		const t = el.querySelector( '.theme-toggle__thumb' )!.getBoundingClientRect();
		return t.left + t.width / 2 < b.left + b.width / 2 ? 'left' : 'right';
	} );
const iconColour = ( p: Page, icon: 'moon' | 'sun' ) => p.locator( `.theme-toggle__icon--${ icon }` ).evaluate( ( el ) => getComputedStyle( el ).color );
const tokenColour = ( p: Page, token: string ) =>
	p.locator( '.sigma-admin' ).first().evaluate( ( el, t ) => {
		const probe = document.createElement( 'span' );
		probe.style.color = `var(${ t })`;
		el.appendChild( probe );
		const c = getComputedStyle( probe ).color;
		probe.remove();
		return c;
	}, token );

test( 'a switch named "Dark look": click toggles aria-checked, data-theme and the thumb; a reload keeps it @mobile', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	const sw = toggle( page );
	await expect( sw ).toHaveAttribute( 'aria-checked', 'false' );
	await expect( page.locator( 'html' ) ).toHaveAttribute( 'data-theme', 'light' );
	expect( await thumbSide( page ) ).toBe( 'left' );
	// The size: a pill about 56 × 28, at least 24 px tall to hit.
	const box = ( await sw.boundingBox() )!;
	expect( Math.round( box.width ) ).toBe( 56 );
	expect( Math.round( box.height ) ).toBe( 28 );
	// The thumb's edge is the kit's strong border (3:1 against the track); hover strengthens the track's edge, not its fill.
	const strong = await tokenColour( page, '--color-border-strong' );
	expect( await page.locator( '.theme-toggle__thumb' ).evaluate( ( el ) => getComputedStyle( el ).borderTopColor ) ).toBe( strong );
	const fill = await sw.evaluate( ( el ) => getComputedStyle( el ).backgroundColor );
	await sw.hover();
	await expect.poll( () => sw.evaluate( ( el ) => getComputedStyle( el ).borderTopColor ) ).toBe( strong );
	expect( await sw.evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) ).toBe( fill );
	await page.mouse.move( 5, 500 );
	// The icons are decoration: the switch's name is its only label.
	await expect( page.locator( '.plugin__theme-toggle .theme-toggle__icon[aria-hidden="true"]' ) ).toHaveCount( 2 );

	await sw.click();
	await expect( sw ).toHaveAttribute( 'aria-checked', 'true' );
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
	await expect( page.locator( 'html' ) ).toHaveAttribute( 'data-theme', 'dark' );
	await expect.poll( () => thumbSide( page ) ).toBe( 'right' );
	// The active icon is full text colour, the other one secondary.
	const [ on, off ] = [ await tokenColour( page, '--color-text-primary' ), await tokenColour( page, '--color-text-secondary' ) ];
	await expect.poll( () => iconColour( page, 'moon' ) ).toBe( on );
	await expect.poll( () => iconColour( page, 'sun' ) ).toBe( off );

	await page.reload();
	await expect( toggle( page ) ).toHaveAttribute( 'aria-checked', 'true' );
	expect( await thumbSide( page ) ).toBe( 'right' ); // right at once, no slide on load

	await toggle( page ).click();
	await expect( toggle( page ) ).toHaveAttribute( 'aria-checked', 'false' );
	await expect( page.locator( '.sigma-admin[data-theme="light"]' ) ).toBeVisible();
	await expect.poll( () => thumbSide( page ) ).toBe( 'left' );
	const primary = await tokenColour( page, '--color-text-primary' );
	await expect.poll( () => iconColour( page, 'sun' ) ).toBe( primary ); // after its 200 ms fade
} );

test( 'Space and Enter toggle it; keyboard focus shows the kit\'s focus ring', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	const sw = toggle( page );
	await sw.focus();
	await page.keyboard.press( 'Space' );
	await expect( sw ).toHaveAttribute( 'aria-checked', 'true' );
	await page.keyboard.press( 'Enter' );
	await expect( sw ).toHaveAttribute( 'aria-checked', 'false' );
	// Focused and used from the keyboard (:focus-visible): a 2 px outline in the kit's focus colour. (Tab isn't used:
	// WebKit's Tab skips buttons unless the system setting says otherwise.)
	await expect( sw ).toBeFocused();
	const ring = await sw.evaluate( ( el ) => ( { style: getComputedStyle( el ).outlineStyle, width: getComputedStyle( el ).outlineWidth, color: getComputedStyle( el ).outlineColor } ) );
	expect( ring.style ).toBe( 'solid' );
	expect( ring.width ).toBe( '2px' );
	expect( ring.color ).toBe( await tokenColour( page, '--color-focus' ) );
} );

test( 'the thumb slides (about 200 ms ease-out) and the page colours ease while switching, nothing on load', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	await expect( page.locator( '.list-table__primary' ).first() ).toBeVisible();
	const card = page.locator( 'section.card' ).first();
	const none = ( d: string ) => d.split( ',' ).every( ( x ) => parseFloat( x ) < 0.01 );
	expect( none( await card.evaluate( ( el ) => getComputedStyle( el ).transitionDuration ) ) ).toBe( true ); // no ease at load
	const thumb = page.locator( '.theme-toggle__thumb' );
	expect( await thumb.evaluate( ( el ) => getComputedStyle( el ).transitionDuration ) ).toBe( '0.2s' );
	expect( await thumb.evaluate( ( el ) => getComputedStyle( el ).transitionTimingFunction ) ).toBe( 'ease-out' );
	await toggle( page ).click();
	// While the page colours ease, the thumb keeps its slide (the switching rule leaves it alone).
	expect( await card.evaluate( ( el ) => getComputedStyle( el ).transitionDuration ) ).toContain( '0.2s' );
	expect( await thumb.evaluate( ( el ) => getComputedStyle( el ).transitionProperty ) ).toBe( 'transform' );
	await expect.poll( async () => none( await card.evaluate( ( el ) => getComputedStyle( el ).transitionDuration ) ) ).toBe( true ); // gone after the switch
} );

test( 'reduced motion: no slide, no fade, no colour ease; it switches at once @mobile', async ( { page } ) => {
	await page.emulateMedia( { reducedMotion: 'reduce' } );
	await page.goto( '/?screen=knowledge' );
	await expect( page.locator( '.list-table__primary' ).first() ).toBeVisible();
	const durations = () => page.evaluate( () => [ '.theme-toggle__thumb', '.theme-toggle__icon--sun', '.theme-toggle__icon--moon', '.plugin__theme-toggle', 'section.card', '.sigma-admin' ].map( ( s ) => getComputedStyle( document.querySelector( s )! ).transitionDuration ) );
	// Alpha's own reduced-motion rule uses 0.01ms (reported as 1e-05s): anything under 10 ms counts as none.
	const still = ( ds: string[] ) => ds.every( ( d ) => d.split( ',' ).every( ( x ) => parseFloat( x ) < 0.01 ) );
	expect( still( await durations() ), JSON.stringify( await durations() ) ).toBe( true );
	await toggle( page ).click();
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
	expect( still( await durations() ), JSON.stringify( await durations() ) ).toBe( true );
	// No slide: the durations above prove it; the side is read with a normal budget (each read is a round trip,
	// which alone can pass 100 ms on mobile WebKit).
	await expect.poll( () => thumbSide( page ), { timeout: 2000 } ).toBe( 'right' );
} );

test( 'a short screen: the open live preview stops below Sigma\'s header, so the switcher stays clickable', async ( { page } ) => {
	await page.setViewportSize( { width: 1920, height: 700 } ); // wide enough that the preview opens by itself
	await page.goto( '/?screen=settings#chat-box' );
	const panel = page.locator( 'sigma-chat #da-panel' );
	await expect( panel ).toBeVisible();
	const headerBottom = await page.locator( '.plugin__topbar' ).evaluate( ( el ) => el.getBoundingClientRect().bottom );
	const panelTop = ( await panel.boundingBox() )!.y;
	expect( panelTop ).toBeGreaterThanOrEqual( headerBottom );
	await toggle( page ).click(); // would time out if the panel covered it
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
} );

// ARCH (live report): read what the user sees. Three real clicks from each start state; after each, wait 1 s of real
// rendering, then the computed opacity of the moon and sun matches the look: moon in light, sun in dark.
for ( const start of [ 'light', 'dark' ] as const ) {
	test( `three clicks from ${ start }: after each, the thumb and aria-checked match the look @mobile`, async ( { page } ) => {
		await page.addInitScript( ( s ) => {
			if ( ! sessionStorage.getItem( 'seeded' ) ) {
				localStorage.setItem( 'sigma-admin-theme', s === 'dark' ? 'dark' : '' );
				sessionStorage.setItem( 'seeded', '1' );
			}
		}, start );
		await page.goto( '/?screen=knowledge' );
		await expect( page.locator( '.list-table__primary' ).first() ).toBeVisible();
		let look: 'light' | 'dark' = start;
		for ( let click = 0; click <= 3; click++ ) {
			if ( click ) {
				await toggle( page ).click();
				look = look === 'dark' ? 'light' : 'dark';
			}
			await page.waitForTimeout( 1000 );
			const s = {
				theme: await page.locator( '#sigma-admin > .sigma-admin' ).getAttribute( 'data-theme' ),
				checked: await toggle( page ).getAttribute( 'aria-checked' ),
				thumb: await thumbSide( page ),
			};
			const want = look === 'dark' ? { theme: 'dark', checked: 'true', thumb: 'right' } : { theme: 'light', checked: 'false', thumb: 'left' };
			expect( s, `after ${ click } click(s) from ${ start }` ).toEqual( want );
		}
	} );
}

test( 'dark mode covers the whole page: under a short screen and below the last card it is dark, not wp-admin\'s light page', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 1400 } );
	await page.goto( '/?screen=conversations' );
	await expect( toggle( page ) ).toHaveAttribute( 'aria-checked', 'false' );
	const bodyBg = () => page.evaluate( () => getComputedStyle( document.body ).backgroundColor );
	const appBg = () => page.locator( '.sigma-admin' ).first().evaluate( ( el ) => getComputedStyle( el ).backgroundColor );
	const light = await bodyBg();

	await toggle( page ).click();
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
	await expect.poll( appBg ).toBe( 'rgb(30, 30, 30)' );
	await expect.poll( bodyBg ).toBe( 'rgb(30, 30, 30)' ); // the page itself, the same as the app's canvas
	// The bottom of the window, below the app's box on this tall viewport: what paints there is the body, dark.
	const below = await page.evaluate( () => {
		const app = document.querySelector( '.sigma-admin' ) as HTMLElement;
		const y = window.innerHeight - 2;
		const hit = document.elementFromPoint( 20, y ) as HTMLElement;
		return { appBottom: app.getBoundingClientRect().bottom, y, hit: hit === document.body || hit === document.documentElement ? 'page' : hit.className };
	} );
	expect( below.appBottom ).toBeLessThan( below.y );
	expect( below.hit ).toBe( 'page' );

	await page.reload();
	await expect.poll( bodyBg ).toBe( 'rgb(30, 30, 30)' ); // also right after a reload

	await toggle( page ).click();
	await expect( page.locator( '.sigma-admin[data-theme="light"]' ) ).toBeVisible();
	await expect.poll( bodyBg ).toBe( light ); // back to wp-admin's own page in light
} );

test( 'dark: hints on the accent-soft fill (a picked Setup tile, the active Select option) use the lighter secondary text, AA', async ( { page } ) => {
	// The wizard has no switch: dark is picked on Settings and kept (localStorage).
	await page.goto( '/?screen=settings&providers=empty#agent' );
	await toggle( page ).click();
	await page.goto( '/?screen=settings&providers=empty#setup' );
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
	const secondary = ( sel: string ) => page.locator( sel ).first().evaluate( ( el ) => getComputedStyle( el ).getPropertyValue( '--color-text-secondary' ).trim().toLowerCase() );
	await page.locator( '.ptile' ).first().click();
	await expect( page.locator( '.ptile.is-on' ) ).toHaveCount( 1 );
	await expect.poll( () => secondary( '.ptile.is-on' ) ).toBe( '#a7aaad' );
	await expect.poll( () => secondary( '.ptile:not(.is-on)' ) ).toBe( '#949494' );
	await page.goto( '/?screen=settings&providers=many#agent' );
	await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
	await page.locator( '#da-provider' ).click();
	await expect.poll( () => secondary( '.select__option.is-active' ) ).toBe( '#a7aaad' );
} );
