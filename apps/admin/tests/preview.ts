// The live preview's chat for tests: it opens by itself only where it covers nothing (a wide desktop); elsewhere
// (phones, and desktops too narrow for the settings and the panel side by side) it opens from the launcher.
import { expect, type Page } from '@playwright/test';

export async function openPreview( p: Page ): Promise< void > {
	const launcher = p.locator( 'sigma-chat .da-launcher' );
	const panel = p.locator( 'sigma-chat #da-panel' );
	await expect( launcher ).toBeVisible( { timeout: 15000 } );
	await p.waitForTimeout( 600 ); // an auto-open has happened by now; clicking during it would close the panel again
	// Under a full parallel run, mobile WebKit sometimes leaves the first tap without an open panel: tap again once.
	await expect( async () => {
		if ( ! ( await panel.isVisible() ) ) await launcher.click();
		await expect( panel ).toBeVisible( { timeout: 5000 } );
	} ).toPass( { timeout: 20000 } );
}
