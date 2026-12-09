// §20.3: "Send test email" is limited to 5 per hour per user (shared with the send-test-email ability). The sixth
// gets 429 rate_limited; the screen shows the server's message in the mail group and the button still works later.
import { expect, test } from '@playwright/test';

test( 'the sixth test email in an hour shows the limit message @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#human' );
	const send = page.getByRole( 'button', { name: 'Send test email' } );
	for ( let i = 1; i <= 5; i++ ) {
		await send.click();
		await expect( page.getByText( /^Test email sent to / ) ).toBeVisible();
		await expect( send ).toBeEnabled();
	}
	await send.click();
	await expect( page.locator( '.notice--danger', { hasText: 'Too many test emails. Try again in an hour.' } ) ).toBeVisible();
	await expect( page.getByText( /^Test email sent to / ) ).toHaveCount( 0 );
	await expect( send ).toBeEnabled();
} );
