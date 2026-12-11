// §21.11: the Settings save bar is fixed to the window's bottom edge, from the admin menu to the right edge, with
// [Save changes] [Discard] and then the message, all on the left. The harness draws wp-admin's menu with ?wpmenu=1
// (?wpmenu=folded folds it, ?rtl=1 mirrors the page), sized as admin-menu.css sizes it.
import { expect, test, type Page } from '@playwright/test';
import { openPreview } from './preview';

const bar = ( p: Page ) => p.locator( '.save-bar' );
const box = async ( p: Page, sel: string ) => ( await p.locator( sel ).first().boundingBox() )!;
const viewport = ( p: Page ) => p.evaluate( () => ( { w: document.documentElement.clientWidth, h: window.innerHeight } ) );

// Short tab: Human support with the handoff switched off (that click is the unsaved change). Long: AI agent.
async function dirtyShort( p: Page, query = 'wpmenu=1' ) {
	await p.goto( `/?screen=settings&${ query }#human` );
	await p.locator( 'label.toggle', { has: p.getByRole( 'checkbox', { name: 'Let visitors reach the team' } ) } ).locator( '.toggle__track' ).click();
	await expect( bar( p ) ).toBeVisible();
}
async function dirtyLong( p: Page, query = 'wpmenu=1' ) {
	await p.goto( `/?screen=settings&${ query }#agent` );
	await p.locator( 'label.toggle', { has: p.getByRole( 'checkbox', { name: 'Answer with AI' } ) } ).locator( '.toggle__track' ).click();
	await expect( bar( p ) ).toBeVisible();
}

async function expectAtBottom( p: Page, label: string ) {
	const b = await box( p, '.save-bar' );
	const v = await viewport( p );
	expect( Math.round( b.y + b.height ), label ).toBe( v.h );
}

test.describe( 'at 1440 × 900', () => {
	test.use( { viewport: { width: 1440, height: 900 } } );

	for ( const [ name, dirty ] of [ [ 'a short tab (Human, handoff off)', dirtyShort ], [ 'a long tab (AI agent)', dirtyLong ] ] as const ) {
		test( `${ name }: the bar sits on the window's bottom edge, at the top and scrolled to the end; nothing ends under it`, async ( { page } ) => {
			await dirty( page );
			await expectAtBottom( page, 'top' );
			await page.evaluate( () => window.scrollTo( 0, document.documentElement.scrollHeight ) );
			await page.waitForTimeout( 100 );
			await expectAtBottom( page, 'scrolled to the end' );
			// The last thing in the page (the cache notice under the tab) ends at or above the bar's top.
			const bar = await box( page, '.save-bar' );
			const last = await page.evaluate( () => {
				const els = Array.from( document.querySelectorAll( '.sigma-admin .columns__main .notice, .sigma-admin .columns__main .card, .sigma-admin .columns__aside > *' ) );
				return Math.max( ...els.map( ( e ) => e.getBoundingClientRect().bottom ) );
			} );
			expect( last ).toBeLessThanOrEqual( bar.y + 0.5 );
		} );
	}

	test( 'the bar starts at the admin menu\'s edge: 160 px, 36 px folded; mirrored in RTL', async ( { page } ) => {
		await dirtyShort( page );
		let b = await box( page, '.save-bar' );
		expect( b.x ).toBe( 160 );
		expect( b.x + b.width ).toBe( ( await viewport( page ) ).w );
		await dirtyShort( page, 'wpmenu=folded' );
		expect( ( await box( page, '.save-bar' ) ).x ).toBe( 36 );
		await dirtyShort( page, 'wpmenu=1&rtl=1' );
		b = await box( page, '.save-bar' );
		expect( b.x ).toBe( 0 );
		expect( b.x + b.width ).toBe( ( await viewport( page ) ).w - 160 );
		// In RTL "left" in the flow is the right: Save sits at the bar's right edge, by the menu.
		const save = await box( page, '.save-bar .button--primary' );
		expect( b.x + b.width - ( save.x + save.width ) ).toBeLessThanOrEqual( 32 );
	} );

	test( 'order: [Save changes] [Discard], then the message, all on the left; Tab goes Save → Discard', async ( { page, browserName } ) => {
		await dirtyShort( page );
		await expect( bar( page ).locator( 'button, .save-bar__message' ) ).toHaveText( [ 'Save changes', 'Discard', 'Unsaved changes' ] );
		const b = await box( page, '.save-bar' );
		const save = await box( page, '.save-bar .button--primary' );
		const discard = await box( page, '.save-bar .button:not(.button--primary)' );
		const msg = await box( page, '.save-bar__message' );
		expect( save.x - b.x ).toBeLessThanOrEqual( 32 ); // the bar's padding
		expect( discard.x ).toBeGreaterThan( save.x + save.width );
		expect( msg.x ).toBeGreaterThan( discard.x + discard.width );
		expect( msg.x + msg.width ).toBeLessThan( b.x + b.width / 2 ); // left, not pushed to the right edge
		// Safari doesn't Tab to buttons unless the user turns that on ("Press Tab to highlight each item").
		test.skip( browserName === 'webkit', 'WebKit skips buttons on Tab by default' );
		await page.getByRole( 'button', { name: 'Save changes' } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'button', { name: 'Discard' } ) ).toBeFocused();
		await page.keyboard.press( 'Shift+Tab' );
		await expect( page.getByRole( 'button', { name: 'Save changes' } ) ).toBeFocused();
	} );

	test( 'dark mode: the same place, a dark surface, readable', async ( { page } ) => {
		await dirtyShort( page );
		await page.getByRole( 'switch', { name: 'Dark look' } ).click();
		await expect( page.locator( '.sigma-admin[data-theme="dark"]' ) ).toBeVisible();
		await page.waitForTimeout( 1000 );
		await expectAtBottom( page, 'dark' );
		const [ bg, fg ] = await bar( page ).evaluate( ( el ) => [ getComputedStyle( el ).backgroundColor, getComputedStyle( el.querySelector( '.save-bar__message' )! ).color ] );
		const lum = ( c: string ) => {
			const [ r, g, b ] = ( c.match( /[\d.]+/g ) || [] ).slice( 0, 3 ).map( ( v ) => ( ( Number( v ) / 255 ) <= 0.03928 ? Number( v ) / 255 / 12.92 : ( ( Number( v ) / 255 + 0.055 ) / 1.055 ) ** 2.4 ) );
			return 0.2126 * r + 0.7152 * g + 0.0722 * b;
		};
		expect( lum( bg ) ).toBeLessThan( 0.1 );
		const ratio = ( Math.max( lum( bg ), lum( fg ) ) + 0.05 ) / ( Math.min( lum( bg ), lum( fg ) ) + 0.05 );
		expect( ratio ).toBeGreaterThanOrEqual( 4.5 );
	} );

	test( 'the live preview on the left: the buttons stay clear of its chat box', async ( { page } ) => {
		// Folded, so the launcher (24 px from the window's edge, 56 px wide) reaches past the menu and over the bar.
		await page.goto( '/?screen=settings&wpmenu=folded&position=left#agent' );
		await page.locator( 'label.toggle', { has: page.getByRole( 'checkbox', { name: 'Answer with AI' } ) } ).locator( '.toggle__track' ).click();
		await expect( bar( page ) ).toBeVisible();
		await openPreview( page );
		const launcher = ( await page.locator( 'sigma-chat .da-launcher' ).boundingBox() )!;
		const save = await box( page, '.save-bar .button--primary' );
		expect( save.x ).toBeGreaterThanOrEqual( launcher.x + launcher.width );
		// And the menu isn't counted twice: the buttons start right after the clearance, not 36 px past it.
		expect( save.x ).toBeLessThanOrEqual( launcher.x + launcher.width + 32 );
	} );
} );

test( 'auto-fold: 36 px at 960 px or less, 0 at 782 px or less', async ( { page } ) => {
	await page.setViewportSize( { width: 900, height: 800 } );
	await dirtyShort( page );
	expect( ( await box( page, '.save-bar' ) ).x ).toBe( 36 );
	await page.setViewportSize( { width: 782, height: 800 } );
	await page.waitForTimeout( 100 );
	expect( ( await box( page, '.save-bar' ) ).x ).toBe( 0 );
} );

test( 'phone (375 px, or the phone projects\' own screens): full width on the bottom edge, the message wraps under the buttons @mobile', async ( { page }, info ) => {
	if ( ! info.project.use.isMobile ) await page.setViewportSize( { width: 375, height: 700 } );
	await dirtyShort( page );
	const b = await box( page, '.save-bar' );
	expect( b.x ).toBe( 0 );
	expect( Math.round( b.width ) ).toBe( ( await viewport( page ) ).w );
	await expectAtBottom( page, 'phone' );
	const save = await box( page, '.save-bar .button--primary' );
	const msg = await box( page, '.save-bar__message' );
	expect( msg.y ).toBeGreaterThanOrEqual( save.y + save.height - 1 );
	const over = await page.evaluate( () => ( document.querySelector( '.save-bar' ) as HTMLElement ).scrollWidth - ( document.querySelector( '.save-bar' ) as HTMLElement ).clientWidth );
	expect( over ).toBe( 0 );
	await page.evaluate( () => window.scrollTo( 0, document.documentElement.scrollHeight ) );
	await page.waitForTimeout( 100 );
	await expectAtBottom( page, 'phone, scrolled' );
} );

test( 'the preview fails to load (widget blocked): its card sits above the bar, and Save still saves @mobile', async ( { page }, info ) => {
	if ( ! info.project.use.isMobile ) await page.setViewportSize( { width: 390, height: 844 } );
	await page.route( '**/build/widget/**', ( r ) => r.abort() );
	await page.goto( '/?screen=settings#agent' );
	const card = page.locator( '.preview-loading' );
	await expect( card ).toContainText( 'The chat box preview couldn\'t load.' );
	await page.locator( 'label.toggle', { has: page.getByRole( 'checkbox', { name: 'Answer with AI' } ) } ).locator( '.toggle__track' ).click();
	await expect( bar( page ) ).toBeVisible();
	await page.waitForTimeout( 100 );
	const c = ( await card.boundingBox() )!;
	const b = await box( page, '.save-bar' );
	expect( c.y + c.height ).toBeLessThanOrEqual( b.y + 0.5 );
	await page.getByRole( 'button', { name: 'Save changes' } ).click(); // a real click: nothing may cover it
	await expect( bar( page ) ).toContainText( 'Changes saved.' );
	await expect( bar( page ) ).toHaveCount( 0 );
} );

test( 'more room in the bar (owner, 0.3.0): 20 px above and below on desktop, 16 px on a phone; the page spacer is the bar\'s height @mobile', async ( { page }, info ) => {
	const phone = !! info.project.use.isMobile;
	if ( ! phone ) await page.setViewportSize( { width: 1440, height: 900 } );
	await dirtyShort( page );
	const pad = await page.locator( '.save-bar' ).evaluate( ( el ) => [ getComputedStyle( el ).paddingTop, getComputedStyle( el ).paddingBottom ] );
	expect( pad ).toEqual( phone ? [ '16px', '16px' ] : [ '20px', '20px' ] ); // no home-indicator inset in the test browsers
	// The buttons sit in the middle: as much room above Save changes as below it.
	const b = await box( page, '.save-bar' );
	const s = await box( page, '.save-bar .button--primary' );
	if ( ! phone ) expect( Math.abs( ( s.y - b.y ) - ( b.y + b.height - ( s.y + s.height ) ) ) ).toBeLessThanOrEqual( 1.5 );
	// The page keeps exactly the bar's height free at its end, so the bar never covers the last field.
	const spacer = await page.locator( '#sigma-admin > .sigma-admin' ).evaluate( ( el ) => parseFloat( getComputedStyle( el ).paddingBottom ) );
	expect( spacer ).toBe( Math.ceil( b.height ) );
} );

test( 'Save changes: the bar itself says "Changes saved." with a check for about 3 s, then hides; no floating notice @mobile', async ( { page } ) => {
	await dirtyShort( page );
	const before = await box( page, '.save-bar' );
	await expect( bar( page ).getByRole( 'status' ) ).toBeEmpty(); // the live region is there before the save (WPD)
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( bar( page ) ).toHaveAttribute( 'data-state', 'saved' );
	await expect( bar( page ).locator( '.save-bar__saved' ) ).toHaveText( 'Changes saved.' );
	// The same height as the bar with its buttons (DSGN, 0.3.0), and the message centred in it.
	const after = await box( page, '.save-bar' );
	expect( Math.abs( after.height - before.height ) ).toBeLessThanOrEqual( 0.5 );
	const m = ( await bar( page ).locator( '.save-bar__saved .icon' ).boundingBox() )!;
	expect( Math.abs( m.y + m.height / 2 - ( after.y + after.height / 2 ) ) ).toBeLessThanOrEqual( 1 );
	await expect( bar( page ).locator( '.save-bar__saved svg' ) ).toBeVisible();
	await expect( bar( page ).getByRole( 'button' ) ).toHaveCount( 0 );
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
	await page.waitForTimeout( 2500 );
	await expect( bar( page ) ).toBeVisible(); // still there at 2.5 s
	await expect( bar( page ) ).toHaveCount( 0, { timeout: 1500 } ); // gone by about 3 s
	// The page's spacer goes with it.
	expect( await page.locator( '#sigma-admin > .sigma-admin' ).evaluate( ( el ) => getComputedStyle( el ).paddingBottom ) ).toBe( '0px' );
} );

test( 'focus after Save changes (owner, 0.3.0): on "Changes saved.", then back on the field used when the bar hides; never <body> @mobile', async ( { page } ) => {
	await dirtyShort( page );
	const field = page.getByRole( 'checkbox', { name: 'Let visitors reach the team' } );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( bar( page ) ).toHaveAttribute( 'data-state', 'saved' );
	await expect( bar( page ).getByRole( 'status' ) ).toBeFocused();
	await expect( bar( page ) ).toHaveCount( 0, { timeout: 4000 } );
	await expect( field ).toBeFocused();
	expect( await page.evaluate( () => document.activeElement === document.body ) ).toBe( false );
	// From the keyboard too: Enter on Save changes, same path.
	await field.press( 'Space' );
	await expect( bar( page ) ).toHaveAttribute( 'data-state', 'dirty' );
	await page.getByRole( 'button', { name: 'Save changes' } ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( bar( page ).getByRole( 'status' ) ).toBeFocused();
	// The ring hugs the message, inside the bar, not around the whole bar (DSGN, 0.3.0).
	const ring = await bar( page ).evaluate( ( el ) => {
		const s = el.querySelector( '.save-bar__saved' )!;
		const m = el.querySelector( '.save-bar__saved-msg' )!;
		const o = getComputedStyle( m );
		return { bar: el.getBoundingClientRect().toJSON(), msg: m.getBoundingClientRect().toJSON(), width: parseFloat( o.outlineWidth ), style: o.outlineStyle, offset: parseFloat( o.outlineOffset ) || 0, statusOutline: getComputedStyle( s ).outlineStyle };
	} );
	expect( ring.style ).toBe( 'solid' );
	expect( ring.statusOutline ).toBe( 'none' );
	const pad = ring.width + ring.offset;
	expect( ring.msg.left - pad ).toBeGreaterThan( ring.bar.left );
	expect( ring.msg.right + pad ).toBeLessThan( ring.bar.right );
	expect( ring.msg.top - pad ).toBeGreaterThan( ring.bar.top );
	expect( ring.msg.bottom + pad ).toBeLessThan( ring.bar.bottom );
	await expect( bar( page ) ).toHaveCount( 0, { timeout: 4000 } );
	await expect( field ).toBeFocused();
} );
