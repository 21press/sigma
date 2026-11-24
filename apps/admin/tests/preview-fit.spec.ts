// The open live preview never covers the settings. Where the panel doesn't fit beside the content, the
// preview starts closed (launcher only) and overlays only once it's opened, with its close button in view. Where it
// fits, it opens by itself and no card pixel is under it.
import { expect, test, type Page } from '@playwright/test';

/** The right edge of the page content (cards and the side column) and the open panel's box. */
const boxes = ( p: Page ) =>
	p.evaluate( () => {
		const content = Array.from( document.querySelectorAll< HTMLElement >( '.plugin__body .card, .plugin__body .columns__aside' ) )
			.map( ( el ) => el.getBoundingClientRect() )
			.filter( ( r ) => r.width > 0 );
		const panel = document.querySelector( 'sigma-chat' )?.shadowRoot?.querySelector( '#da-panel' )?.getBoundingClientRect() ?? null;
		return { contentRight: Math.max( ...content.map( ( r ) => r.right ) ), panel: panel && { left: panel.left, top: panel.top, right: panel.right } };
	} );

for ( const width of [ 1280, 1304, 1366, 1440 ] ) {
	test( `${ width } px: the preview starts closed, and opens on request with its close button in view`, async ( { page } ) => {
		await page.setViewportSize( { width, height: 900 } );
		await page.goto( '/?screen=settings#agent' );
		const host = page.locator( 'sigma-chat' );
		await expect( host.locator( '.da-launcher' ) ).toBeVisible();
		await page.waitForTimeout( 600 ); // an auto-open would have happened by now
		await expect( host.locator( '#da-panel' ) ).toHaveCount( 0 );

		await host.locator( '.da-launcher' ).click();
		await expect( host.locator( '#da-panel' ) ).toBeVisible();
		const close = host.getByRole( 'button', { name: /close/i } ).first();
		await expect( close ).toBeInViewport();
		await close.click();
		await expect( host.locator( '#da-panel' ) ).toBeHidden();
	} );
}

for ( const width of [ 1600, 1920 ] ) {
	test( `${ width } px: the preview opens by itself, beside the settings, covering none of them`, async ( { page } ) => {
		await page.setViewportSize( { width, height: 900 } );
		await page.goto( '/?screen=settings#agent' );
		await expect( page.locator( 'sigma-chat #da-panel' ) ).toBeVisible();
		const b = await boxes( page );
		expect( b.panel ).not.toBeNull();
		expect( b.panel!.left ).toBeGreaterThanOrEqual( b.contentRight );
	} );
}

test( 'launcher on the left: measured from the content\'s left edge (here the content starts at the left), so it starts closed', async ( { page } ) => {
	await page.setViewportSize( { width: 1920, height: 900 } );
	await page.goto( '/?screen=settings&position=left#agent' );
	const host = page.locator( 'sigma-chat' );
	await expect( host.locator( '.da-launcher' ) ).toBeVisible();
	await page.waitForTimeout( 600 );
	await expect( host.locator( '#da-panel' ) ).toHaveCount( 0 );
} );
