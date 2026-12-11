// Plan §21 (§21.10 layout): Settings → API Providers, the Connection card's ProviderPicker and Setup step 1, against the in-memory mock
// of WPD's routes (dev/mock-api.ts, ?providers=upgraded | constant | empty | many). §21.6's Playwright cases: an upgraded
// site's state, add / test / rename / remove and the in-use block, Custom twice, the empty state, the Setup step, light
// and dark, phone and 1280–1600 px.
import { expect, test, type Locator, type Page } from '@playwright/test';

const calls = ( p: Page, re: RegExp ) =>
	p.evaluate( ( src ) => ( window as any ).__kbCalls.filter( ( c: any ) => new RegExp( src ).test( `${ c.method } ${ c.path }` ) ).map( ( c: any ) => ( { call: `${ c.method } ${ c.path }`, data: c.data } ) ), re.source );
const row = ( p: Page, id: string ) => p.locator( `.prow[data-row="${ id }"]` );
/** An action's result where it happened (owner, 0.3.0): a row's under its buttons, or the list's by Add provider. */
const result = ( scope: Page | Locator ) => scope.locator( '[data-result]' );
/** The Select's trigger, then the option by its visible label. */
async function choose( p: Page, trigger: string, option: string | RegExp ) {
	await p.locator( trigger ).click();
	await p.getByRole( 'option', { name: option } ).first().click();
}

test.describe( 'an upgraded 0.2.5 site (§21.4: nothing breaks, no admin action)', () => {
	test( 'API Providers: "Connected · ••••abcd", used by the AI agent @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
		await expect( page.locator( '.tabs__tab--current' ) ).toHaveText( 'API Providers' );
		const r = row( page, 'anthropic' );
		await expect( r.locator( '[data-status]' ) ).toHaveText( 'Connected · ••••abcd' );
		await expect( r.locator( '.prow__meta' ) ).toContainText( 'Used by:' );
		await expect( r.locator( '.prow__chip' ) ).toHaveText( 'AI agent' );
		// Only set-up providers are rows; the rest are in the Add list.
		await expect( page.locator( '.prow' ) ).toHaveCount( 1 );
		// Opening it: the key is never shown, only its last 4 (one mask format, DSGN on #17); "Used by" is in the header only.
		await r.locator( '.prow__btn' ).click();
		await expect( page.locator( '#da-key-anthropic' ) ).toHaveAttribute( 'placeholder', 'Saved (••••abcd). Type to replace.' );
		await expect( page.locator( '#da-key-anthropic' ) ).toHaveValue( '' );
		await expect( r.getByText( 'Used by:' ) ).toHaveCount( 1 );
		// Nothing calls the provider by itself.
		expect( await calls( page, /\/test$|models\/refresh/ ) ).toEqual( [] );
	} );

	test( 'a key from wp-config.php: "From wp-config.php · ••••wxyz", no key field', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=constant#api-providers' );
		const r = row( page, 'anthropic' );
		await expect( r.locator( '[data-status]' ) ).toHaveText( 'From wp-config.php · ••••wxyz' );
		await r.locator( '.prow__btn' ).click();
		await expect( r.locator( '[data-key-source="constant"]' ) ).toContainText( 'Set by SIGMA_ANTHROPIC_KEY (…wxyz)' );
		await expect( page.locator( '#da-key-anthropic' ) ).toHaveCount( 0 );
	} );

	test( 'AI agent → Connection: Anthropic already picked, with the same model @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#agent' );
		await expect( page.locator( '#da-provider' ) ).toHaveAttribute( 'data-value', 'anthropic' );
		await expect( page.locator( '#da-provider' ) ).toContainText( 'Anthropic (Claude)' );
		await expect( page.locator( '#da-model' ) ).toHaveAttribute( 'data-value', 'claude-sonnet-5-5' );
		// No key field on the card any more; a link to where keys live.
		await expect( page.locator( '#da-key' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: 'Manage providers' } ) ).toHaveAttribute( 'href', '#api-providers' );
		// Nothing changed, so nothing to save.
		await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
		// The page's preload answered both lists: no request on load.
		expect( await calls( page, /GET .*\/admin\/(settings|providers)/ ) ).toEqual( [] );
	} );

	test( 'the one-time notice on Settings: says it moved, links there, dismisses @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded&notices=moved#agent' );
		const n = page.locator( '[data-notice="providers-moved"]' );
		await expect( n ).toContainText( 'Your AI provider moved to Settings → API Providers. Nothing changed.' );
		await expect( n.getByRole( 'link', { name: 'Open API Providers' } ) ).toHaveAttribute( 'href', /page=sigma#api-providers$/ );
		await n.getByRole( 'button', { name: 'Dismiss this notice' } ).click();
		await expect( n ).toHaveCount( 0 );
		expect( ( await calls( page, /notices/ ) ).map( ( c ) => c.call ) ).toEqual( [ 'POST /sigma/v1/admin/notices/providers-moved/dismiss' ] );
	} );

	test( 'on the API Providers tab itself the notice has no "Open API Providers" button (DSGN on #17)', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=sigma&providers=upgraded&notices=moved#agent' );
		const n = page.locator( '[data-notice="providers-moved"]' );
		await expect( n.getByRole( 'link', { name: 'Open API Providers' } ) ).toBeVisible();
		await page.locator( '.tabs__tab', { hasText: 'API Providers' } ).click();
		await expect( page.locator( '.prow' ) ).toHaveCount( 1 );
		await expect( n ).toContainText( 'Your AI provider moved' );
		await expect( n.getByRole( 'link', { name: 'Open API Providers' } ) ).toHaveCount( 0 );
		await page.locator( '.tabs__tab', { hasText: 'AI agent' } ).click();
		await expect( n.getByRole( 'link', { name: 'Open API Providers' } ) ).toBeVisible();
	} );
} );

test.describe( 'a fresh site (empty state)', () => {
	test( 'API Providers: "No AI provider yet" and Add provider @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=empty#api-providers' );
		const empty = page.locator( '.empty-state[data-empty="providers"]' );
		await expect( empty.getByRole( 'heading', { name: 'No AI provider yet' } ) ).toBeVisible();
		await empty.getByRole( 'button', { name: 'Add provider' } ).click();
		await expect( page.locator( '#da-add-provider' ) ).toBeFocused();
	} );

	test( 'AI agent → Connection: "No AI provider yet · Add one in API Providers" with the link @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=empty#agent' );
		const empty = page.locator( '[data-empty="providers"]' );
		await expect( empty ).toContainText( 'No AI provider yet' );
		await expect( empty.getByRole( 'link', { name: 'Add one in API Providers' } ) ).toHaveAttribute( 'href', '#api-providers' );
		await expect( page.locator( '#da-provider' ) ).toHaveCount( 0 );
		await expect( page.locator( '#da-model' ) ).toHaveCount( 0 );
		// The setup card's step points there too.
		await expect( page.locator( '.columns__aside' ) ).toContainText( 'Choose the AI provider' );
	} );

	test( '?add=1 (from that link) opens the Add list', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=empty&add=1#api-providers' );
		await expect( page.locator( '#da-add-provider' ) ).toBeVisible();
	} );
} );

test( 'add OpenAI: save, test, the row; then pick it for the agent @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await choose( page, '#da-add-provider', /^OpenAI/ );
	await expect( page.locator( '#da-provider-openai' ) ).toBeFocused();
	// Leaving with an unsaved key asks first.
	await page.locator( '#da-key-openai' ).fill( 'sk-test-1234' );
	await row( page, 'anthropic' ).locator( '.prow__btn' ).click();
	await expect( page.getByRole( 'dialog', { name: 'Discard changes?' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Keep editing' } ).click();
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	const r = row( page, 'openai' );
	await expect( r.locator( '[data-status]' ) ).toHaveText( 'Connected · ••••1234' );
	await expect( r ).toContainText( 'Saved. Test the connection to finish.' );
	await expect( r.locator( '.prow__meta' ) ).toContainText( 'Not used yet' );
	expect( ( await calls( page, /POST .*providers\/openai$/ ) )[ 0 ].data ).toEqual( { key: 'sk-test-1234' } );
	await expect( result( r ) ).toHaveText( 'OpenAI saved.' ); // Save's result, in the row
	// Test: one call; the result shows in the row, under its buttons, and the row stays open. No floating notice.
	const testBtn = r.getByRole( 'button', { name: 'Test connection' } );
	await testBtn.click();
	await expect( result( r ) ).toHaveText( 'OpenAI is connected. It answered in 0.6 s.' );
	await expect( r.locator( '.notice--success[data-result]' ) ).toBeVisible();
	await expect( r.locator( '.prow__btn' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	const b = ( await testBtn.boundingBox() )!;
	const n = ( await result( r ).boundingBox() )!;
	expect( n.y ).toBeGreaterThanOrEqual( b.y + b.height ); // under the buttons
	expect( n.y - ( b.y + b.height ) ).toBeLessThan( 120 ); // right under them, in the same card
	await expect( r.locator( '.prow__meta' ) ).toContainText( 'Tested just now' );
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
	expect( ( await calls( page, /openai\/test/ ) ).length ).toBe( 1 );
} );

test( 'the Connection card: switch the agent to another provider and model, save @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=many#agent' );
	await expect( page.locator( '#da-provider' ) ).toHaveAttribute( 'data-value', 'anthropic' );
	await choose( page, '#da-provider', 'OpenRouter' );
	// OpenRouter has 300 models: searchable, grouped by vendor, a typed id allowed.
	await page.locator( '#da-service-model' ).click();
	const search = page.getByRole( 'combobox', { name: 'Search Model' } );
	await expect( search ).toBeFocused();
	await search.fill( 'qwen/model-005' );
	await page.getByRole( 'option', { name: /qwen Model 5\b/ } ).click();
	await expect( page.locator( '#da-service-model' ) ).toHaveAttribute( 'data-value', 'qwen/model-005' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.locator( '.save-bar' ) ).toContainText( 'Changes saved.' );
	const saved = ( await calls( page, /POST .*\/admin\/settings$/ ) ).pop()!.data;
	expect( saved ).toEqual( { agent_provider: 'openrouter', provider_models: { openrouter: 'qwen/model-005' } } );
	// The Test provider is still offered on a local site.
	await page.locator( '#da-provider' ).click();
	await expect( page.getByRole( 'option', { name: /Test provider/ } ) ).toHaveCount( 1 );
} );

test( 'the in-use block: the agent\'s provider can\'t lose its key; another one can @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=many#api-providers' );
	const a = row( page, 'anthropic' );
	await a.locator( '.prow__btn' ).click();
	await a.getByRole( 'button', { name: 'Remove saved key' } ).click();
	const block = a.locator( '[data-in-use]' );
	await expect( block ).toContainText( 'The Anthropic (Claude) key can\'t be removed while the AI agent uses it.' );
	await expect( block.getByRole( 'link', { name: 'AI agent → Connection' } ) ).toHaveAttribute( 'href', '#agent' );
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
	// Replacing it is always allowed.
	await page.locator( '#da-key-anthropic' ).fill( 'sk-ant-new-9999' );
	await a.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( a.locator( '[data-status]' ) ).toHaveText( 'Connected · ••••9999' );

	// OpenRouter isn't used: its key goes after a confirm, and the provider leaves the rows.
	const o = row( page, 'openrouter' );
	await o.locator( '.prow__btn' ).click();
	await o.getByRole( 'button', { name: 'Remove saved key' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Remove the saved OpenRouter key?' } );
	await dialog.getByRole( 'button', { name: 'Remove key' } ).click();
	await expect( o ).toHaveCount( 0 );
	await expect( result( page.locator( '.providers__result' ) ) ).toHaveText( 'The saved OpenRouter key was removed.' );
	await expect( page.locator( '#da-add-open' ) ).toBeFocused();

	// The server's own 409 (another tab switched the agent to the gateway meanwhile) shows the same block.
	await page.evaluate( () => ( ( window as any ).__settings.settings.agent_provider = 'custom-1' ) );
	const c = row( page, 'custom-1' );
	await c.locator( '.prow__btn' ).click();
	await c.getByRole( 'button', { name: 'Remove provider' } ).click();
	await page.getByRole( 'dialog', { name: 'Remove Company gateway?' } ).getByRole( 'button', { name: 'Remove' } ).click();
	await expect( c.locator( '[data-in-use]' ) ).toContainText( 'Company gateway can\'t be removed while the AI agent uses it.' );
	await expect( c ).toHaveCount( 1 );
} );

test( 'Custom twice: two entries, a name must be new, rename, remove', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
	for ( const [ name, url ] of [ [ 'Gateway A', 'https://a.example.com/v1' ], [ 'Gateway B', 'https://b.example.com/v1' ] ] ) {
		await page.getByRole( 'button', { name: 'Add provider' } ).click();
		await choose( page, '#da-add-provider', /^Custom \(OpenAI-compatible\)/ );
		await page.locator( '#da-name-custom' ).fill( name );
		await page.locator( '#da-base-url-custom' ).fill( url );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( result( page ).filter( { hasText: `${ name } saved.` } ) ).toBeVisible();
	}
	await expect( row( page, 'custom-1' ) ).toContainText( 'Gateway A' );
	await expect( row( page, 'custom-2' ) ).toContainText( 'Gateway B' );
	// Custom is still offered after two.
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await page.locator( '#da-add-provider' ).click();
	await expect( page.getByRole( 'option', { name: /^Custom \(OpenAI-compatible\)/ } ) ).toHaveCount( 1 );
	await page.keyboard.press( 'Escape' );
	await page.getByRole( 'button', { name: 'Cancel' } ).click();

	// Rename B to A's name: refused by the screen; to a new name: saved.
	// B is still open from its save.
	const b = row( page, 'custom-2' );
	await expect( b.locator( '.prow__btn' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await page.locator( '#da-name-custom-2' ).fill( 'gateway a' );
	await b.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( b.locator( '.field__message' ) ).toHaveText( 'You already have a provider called gateway a. Choose another name.' );
	await expect( page.locator( '#da-name-custom-2' ) ).toBeFocused();
	await page.locator( '#da-name-custom-2' ).fill( 'Staging gateway' );
	await b.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( b.locator( '.prow__title' ) ).toContainText( 'Staging gateway' );

	// Remove it whole.
	await b.getByRole( 'button', { name: 'Remove provider' } ).click();
	await page.getByRole( 'dialog', { name: 'Remove Staging gateway?' } ).getByRole( 'button', { name: 'Remove' } ).click();
	await expect( b ).toHaveCount( 0 );
	expect( ( await calls( page, /DELETE/ ) ).map( ( c ) => c.call ) ).toEqual( [ 'DELETE /sigma/v1/admin/providers/custom-2' ] );
} );

test( 'a compatible provider: Load models, pick one to test with; a changed address warns that the key goes', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=many#api-providers' );
	const c = row( page, 'custom-1' );
	await expect( c.locator( '[data-status]' ) ).toHaveText( 'Test failed' );
	await c.locator( '.prow__btn' ).click();
	await c.getByRole( 'button', { name: 'Load models' } ).click();
	await expect( result( c ) ).toHaveText( '2 models loaded.' );
	await expect( page.locator( '#da-test-model-custom-1' ) ).toHaveAttribute( 'data-value', 'llama-4-scout' );
	await choose( page, '#da-test-model-custom-1', /qwen-3-32b/ );
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	expect( ( await calls( page, /custom-1\/test/ ) )[ 0 ].data ).toEqual( { model: 'qwen-3-32b' } );
	// A new host: the saved key would go, and the screen says so before Save.
	await c.locator( '.prow__btn' ).click();
	await c.locator( '.prow__btn' ).click();
	await page.locator( '#da-base-url-custom-1' ).fill( 'https://other.example.org/v1' );
	await expect( c ).toContainText( 'Saving the new base URL removes the saved key' );
	await expect( c.getByRole( 'button', { name: 'Test connection' } ) ).toBeDisabled();
	// #16 compares the origin: a port-only change clears the key too; a new path on the same origin doesn't.
	await page.locator( '#da-base-url-custom-1' ).fill( 'https://llm.example.com:8443/v1' );
	await expect( c ).toContainText( 'Saving the new base URL removes the saved key' );
	await page.locator( '#da-base-url-custom-1' ).fill( 'https://llm.example.com:443/v2' );
	await expect( c ).not.toContainText( 'Saving the new base URL removes the saved key' );
	// Saved with a new port: the key is gone, as the server does it.
	await page.locator( '#da-base-url-custom-1' ).fill( 'https://llm.example.com:8443/v1' );
	await c.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( c.locator( '[data-status]' ) ).not.toContainText( '9q8w' );
} );

test( 'other refusals read "message (code)"; a missing test model is info, not an error', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await choose( page, '#da-add-provider', /^Google/ );
	await page.locator( '#da-key-google' ).fill( 'busy-0000' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	const g = row( page, 'google' );
	await g.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( result( g ) ).toHaveText( 'The provider is rate limiting this key, or its quota is used up. (status_429)' );
	await expect( g.locator( '.notice--danger[data-result]' ) ).toBeVisible();
	// A Custom entry with no model picked: the hint is info.
	await page.goto( '/?screen=settings&providers=many#api-providers' );
	const c = row( page, 'custom-1' );
	await c.locator( '.prow__btn' ).click();
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '[data-result="info"]' ) ).toHaveText( 'Load models, then pick one to test with.' ); // the info tone: the kit's plain .notice
	await expect( c.locator( '.notice--danger[data-result]' ) ).toHaveCount( 0 );
} );

test( 'a refused key: "Test failed", the reason, and the row stays open', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await choose( page, '#da-add-provider', /^Google/ );
	await page.locator( '#da-key-google' ).fill( 'bad-key-0000' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	const g = row( page, 'google' );
	await g.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( result( g ) ).toHaveText( 'The provider refused the key. Check it, or paste a new one.' ); // said once, no code
	await expect( g.locator( '.notice--danger[data-result]' ) ).toBeVisible(); // the same spot as a success
	await expect( g.locator( '[data-status]' ) ).toHaveText( 'Test failed' );
	await expect( g.locator( '.prow__btn' ) ).toHaveAttribute( 'aria-expanded', 'true' );
} );

test( 'over the limit (429 rate_limited): Test and Load models say to wait; nothing else changes @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=many&ratelimit=1#api-providers' );
	const o = row( page, 'openrouter' );
	await o.locator( '.prow__btn' ).click();
	await o.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( result( o ) ).toContainText( 'Too many tries for this provider. Wait 42 seconds and try again.' );
	await expect( o.locator( '[data-status]' ) ).toHaveText( /^Connected/ );
	await o.getByRole( 'button', { name: 'Load models' } ).click();
	await expect( o.locator( '.notice--warning' ) ).toContainText( 'Wait 42 seconds' );
	await expect( o.getByRole( 'button', { name: 'Load models' } ) ).toBeEnabled();
} );

test.describe( 'Setup step 1, "AI provider"', () => {
	test( 'a fresh site: pick OpenAI, paste the key, Test: it becomes the agent\'s provider @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=empty#setup' );
		await expect( page.locator( '.ptile' ) ).toHaveCount( 11 );
		await page.locator( '.ptile', { hasText: 'GPT models' } ).click();
		const test1 = page.getByRole( 'button', { name: 'Test connection' } );
		await expect( test1 ).toBeDisabled();
		await page.locator( '#da-setup-key' ).fill( 'sk-test-5678' );
		await test1.click();
		await expect( page.locator( '.notice--success' ) ).toContainText( 'Connected. OpenAI answered. The AI agent now answers with' );
		const flow = ( await calls( page, /POST/ ) ).map( ( c ) => c.call );
		expect( flow ).toEqual( [ 'POST /sigma/v1/admin/providers/openai', 'POST /sigma/v1/admin/providers/openai/test', 'POST /sigma/v1/admin/settings' ] );
		expect( ( await calls( page, /POST .*\/admin\/settings$/ ) )[ 0 ].data ).toEqual( { agent_provider: 'openai' } );
		// Continue goes on (nothing left to save).
		await page.getByRole( 'button', { name: 'Continue' } ).click();
		await expect( page.locator( '.stepper__step--current' ) ).toContainText( 'Knowledge' );
	} );

	test( 'a refused key says so and picks nothing', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=empty#setup' );
		await page.locator( '#da-setup-key' ).fill( 'bad-key' );
		await page.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect( page.locator( '.notice--danger' ) ).toContainText( 'Anthropic (Claude) didn\'t accept this. The provider refused the key.' );
		expect( await calls( page, /POST .*\/admin\/settings$/ ) ).toEqual( [] );
	} );

	test( 'an upgraded site: its provider is listed and in use; another can be added', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#setup' );
		const s = page.locator( '[data-summary="providers"]' );
		await expect( s ).toContainText( 'Anthropic (Claude)' );
		await expect( s.locator( '.badge--success' ) ).toHaveText( 'In use' );
		await s.getByRole( 'button', { name: 'Add another' } ).click();
		await expect( page.locator( '.ptile' ) ).toHaveCount( 11 );
	} );
} );

test.describe( 'layout: light and dark, phone and 1280–1600 px', () => {
	for ( const width of [ 1280, 1440, 1600 ] ) {
		test( `${ width } px: no overflow, the row and Select line up`, async ( { page } ) => {
			await page.setViewportSize( { width, height: 900 } );
			await page.goto( '/?screen=settings&providers=many#api-providers' );
			await expect( page.locator( '.prow' ) ).toHaveCount( 3 );
			expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );
			// The aside sits next to the list, not under it.
			const main = await page.locator( '.columns__main' ).boundingBox();
			const aside = await page.locator( '.columns__aside' ).boundingBox();
			expect( aside!.x ).toBeGreaterThan( main!.x + main!.width - 1 );
			// The Select is the text inputs' twin: same height.
			await row( page, 'openrouter' ).locator( '.prow__btn' ).click();
			await page.goto( '/?screen=settings&providers=many#agent' );
			const trig = await page.locator( '#da-provider' ).boundingBox();
			const input = await page.locator( '#da-bot-name' ).boundingBox();
			expect( Math.abs( trig!.height - input!.height ) ).toBeLessThan( 1 );
		} );
	}

	test( 'phone: no overflow; the Select opens as a bottom sheet @mobile', async ( { page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await page.goto( '/?screen=settings&providers=many#agent' );
		await page.locator( '#da-provider' ).click();
		const sheet = page.locator( '.select__popover--sheet' );
		await expect( sheet ).toBeVisible();
		const box = await sheet.boundingBox();
		expect( Math.round( box!.y + box!.height ) ).toBe( 844 );
		await sheet.getByRole( 'button', { name: 'Close' } ).click();
		await page.goto( '/?screen=settings&providers=many#api-providers' );
		await row( page, 'custom-1' ).locator( '.prow__btn' ).click();
		expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );
	} );

	for ( const theme of [ 'light', 'dark' ] as const ) {
		test( `${ theme }: the status badges and marks are readable`, async ( { page } ) => {
			await page.addInitScript( ( t ) => localStorage.setItem( 'sigma-admin-theme', t === 'dark' ? 'dark' : '' ), theme );
			await page.goto( '/?screen=settings&providers=many#api-providers' );
			await expect( page.locator( `.sigma-admin[data-theme="${ theme }"]` ) ).toBeVisible();
			// Every mark loaded its file (a mask with no image would be a solid square).
			const marks = await page.locator( '.prow .pmark' ).evaluateAll( ( els ) => els.map( ( el ) => getComputedStyle( el ).getPropertyValue( '--pmark' ) ) );
			expect( marks.every( ( m ) => /assets\/providers\/[a-z]+\.svg/.test( m ) ) ).toBe( true );
			// The badge text has at least 4.5:1 on its own background.
			const ratio = await page.locator( '.prow [data-status]' ).first().evaluate( ( el ) => {
				const rgb = ( c: string ) => ( c.match( /[\d.]+/g ) || [] ).slice( 0, 3 ).map( Number );
				const lum = ( c: number[] ) => {
					const [ r, g, b ] = c.map( ( v ) => ( ( v /= 255 ) <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 ) );
					return 0.2126 * r + 0.7152 * g + 0.0722 * b;
				};
				let bgEl: Element | null = el;
				let bg = 'rgba(0, 0, 0, 0)';
				while ( bgEl && /rgba\(0, 0, 0, 0\)|transparent/.test( bg ) ) {
					bg = getComputedStyle( bgEl ).backgroundColor;
					bgEl = bgEl.parentElement;
				}
				const a = lum( rgb( getComputedStyle( el ).color ) );
				const b = lum( rgb( bg ) );
				return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
			} );
			expect( ratio ).toBeGreaterThanOrEqual( 4.5 );
		} );
	}
} );

test.describe( 'the tab saves on its own (§21.10)', () => {
	test( 'the Settings tabs are Chat box, AI agent, Human support, API Providers; no Advanced @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings#chat-box' );
		await expect( page.locator( '.tabs--nav .tabs__tab' ) ).toHaveText( [ 'Chat box', 'AI agent', 'Human support', 'API Providers' ] );
		await expect( page.locator( '.tabs__tab', { hasText: 'API Providers' } ).locator( 'use' ) ).toHaveAttribute( 'href', '#da-i-key' );
	} );

	test( 'no Settings save bar or page-cache notice on the tab, even with unsaved settings @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#agent' );
		await page.locator( '#da-bot-name' ).fill( 'Remy' );
		await expect( page.locator( '.save-bar' ) ).toBeVisible();
		await page.locator( '.tabs__tab', { hasText: 'API Providers' } ).click();
		await expect( page.locator( '.prow' ) ).toHaveCount( 1 );
		await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
		await expect( page.getByText( /clear your page cache/ ) ).toHaveCount( 0 );
		// §21.11: no bar, so no room kept for one at the bottom of the page either.
		await expect( page.locator( '.sigma-admin' ).first() ).toHaveCSS( 'padding-bottom', '0px' );
		// Back on the agent tab the unsaved name is still there, with its bar.
		await page.locator( '.tabs__tab', { hasText: 'AI agent' } ).click();
		await expect( page.locator( '#da-bot-name' ) ).toHaveValue( 'Remy' );
		await expect( page.locator( '.save-bar' ) ).toBeVisible();
	} );

	test( 'leaving the tab with an unsaved row asks "Discard changes?" @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
		await row( page, 'anthropic' ).locator( '.prow__btn' ).click();
		await page.locator( '#da-key-anthropic' ).fill( 'sk-ant-unsaved' );
		await page.locator( '.tabs__tab', { hasText: 'Chat box' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Discard changes?' } );
		await expect( dialog ).toBeVisible();
		await expect( page ).toHaveURL( /#api-providers$/ );
		await dialog.getByRole( 'button', { name: 'Keep editing' } ).click();
		await expect( page.locator( '#da-key-anthropic' ) ).toHaveValue( 'sk-ant-unsaved' );
		await page.locator( '.tabs__tab', { hasText: 'Chat box' } ).click();
		await page.getByRole( 'dialog', { name: 'Discard changes?' } ).getByRole( 'button', { name: 'Discard' } ).click();
		await expect( page ).toHaveURL( /#chat-box$/ );
		// Nothing was sent.
		expect( await calls( page, /providers\/anthropic/ ) ).toEqual( [] );
	} );

	test( 'a provider saved on the tab shows up in the AI agent picker with no page reload @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#agent' );
		await page.locator( '#da-provider' ).click();
		await expect( page.getByRole( 'option', { name: 'OpenAI' } ) ).toHaveCount( 0 );
		await page.keyboard.press( 'Escape' );
		await page.locator( '.tabs__tab', { hasText: 'API Providers' } ).click();
		await page.getByRole( 'button', { name: 'Add provider' } ).click();
		await choose( page, '#da-add-provider', /^OpenAI/ );
		await page.locator( '#da-key-openai' ).fill( 'sk-test-4321' );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( row( page, 'openai' ) ).toBeVisible();
		await page.locator( '.tabs__tab', { hasText: 'AI agent' } ).click();
		await page.locator( '#da-provider' ).click();
		await expect( page.getByRole( 'option', { name: 'OpenAI' } ) ).toHaveCount( 1 );
		expect( await page.evaluate( () => performance.getEntriesByType( 'navigation' ).length ) ).toBe( 1 );
	} );
} );

test( 'the preview fails to load on a phone: its card has a close button, and then Add provider takes a real click @mobile', async ( { page }, info ) => {
	if ( ! info.project.use.isMobile ) await page.setViewportSize( { width: 390, height: 844 } );
	await page.route( '**/build/widget/**', ( r ) => r.abort() );
	await page.goto( '/?screen=settings&providers=empty#api-providers' );
	const card = page.locator( '.preview-loading' );
	await expect( card ).toContainText( 'The chat box preview couldn\'t load.' );
	const add = page.locator( '.empty-state[data-empty="providers"]' ).getByRole( 'button', { name: 'Add provider' } );
	await add.scrollIntoViewIfNeeded();
	// Scrolled under the card, the button can't be clicked (the bug): the card is on top where they overlap.
	const c = ( await card.boundingBox() )!;
	const a = ( await add.boundingBox() )!;
	await page.evaluate( ( dy ) => window.scrollBy( 0, dy ), a.y + a.height / 2 - ( c.y + c.height / 2 ) );
	await page.waitForTimeout( 150 );
	const covered = await page.evaluate( () => {
		const btn = document.querySelector( '.empty-state[data-empty="providers"] button' )!.getBoundingClientRect();
		const box = document.querySelector( '.preview-loading' )!.getBoundingClientRect();
		const x = Math.max( btn.left, box.left ) + 4;
		const y = Math.max( btn.top, box.top ) + 4;
		return !! document.elementFromPoint( x, y )?.closest( '.preview-loading' );
	} );
	expect( covered ).toBe( true );
	const close = card.getByRole( 'button', { name: 'Close the preview message' } );
	await expect( close ).toBeVisible();
	await close.click();
	await expect( card ).toHaveCount( 0 );
	await add.click(); // a real click: nothing may cover it now
	await expect( page.locator( '#da-add-provider' ) ).toBeFocused();
	// Gone for this page load, also on another tab.
	await page.locator( '.tabs__tab', { hasText: 'AI agent' } ).click();
	await expect( card ).toHaveCount( 0 );
} );

test( 'the failed preview card has no close button on a wide screen', async ( { page }, info ) => {
	test.skip( !! info.project.use.isMobile, 'desktop only' );
	await page.setViewportSize( { width: 1280, height: 800 } );
	await page.route( '**/build/widget/**', ( r ) => r.abort() );
	await page.goto( '/?screen=settings#agent' );
	const card = page.locator( '.preview-loading' );
	await expect( card ).toContainText( 'The chat box preview couldn\'t load.' );
	await expect( card.locator( '.preview-loading__close' ) ).toHaveCount( 1 );
	await expect( card.locator( '.preview-loading__close' ) ).toBeHidden();
} );

test.describe( 'Remove provider for any provider nothing uses (ARCH 96ba29ea)', () => {
	test( 'Ollama (no key): saved, then removed; it goes back to the Add list @mobile', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
		await page.getByRole( 'button', { name: 'Add provider' } ).click();
		await choose( page, '#da-add-provider', /^Ollama/ );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( result( row( page, 'ollama' ) ) ).toHaveText( 'Ollama (this server) saved.' );
		const r = row( page, 'ollama' );
		await r.getByRole( 'button', { name: 'Remove provider' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Remove Ollama (this server)?' } );
		await expect( dialog ).toContainText( 'Its saved address, models, last test and any saved key are deleted from this site.' );
		await expect( dialog ).not.toContainText( 'wp-config.php' ); // no key to mention
		await dialog.getByRole( 'button', { name: 'Remove' } ).click();
		await expect( r ).toHaveCount( 0 );
		await expect( result( page.locator( '.providers__result' ) ) ).toHaveText( 'Ollama (this server) removed.' );
		await expect( page.locator( '#da-add-open' ) ).toBeFocused();
		expect( ( await calls( page, /DELETE/ ) ).map( ( c ) => c.call ) ).toEqual( [ 'DELETE /sigma/v1/admin/providers/ollama' ] );
		await page.locator( '#da-add-open' ).click();
		await page.locator( '#da-add-provider' ).click();
		await expect( page.getByRole( 'option', { name: /^Ollama/ } ) ).toHaveCount( 1 );
	} );

	test( 'the agent\'s provider: Remove provider shows the in-use block, no dialog, nothing deleted', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
		const a = row( page, 'anthropic' );
		await a.locator( '.prow__btn' ).click();
		await a.getByRole( 'button', { name: 'Remove provider' } ).click();
		await expect( a.locator( '[data-in-use]' ) ).toContainText( 'Anthropic (Claude) can\'t be removed while the AI agent uses it.' );
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		expect( await calls( page, /DELETE/ ) ).toEqual( [] );
	} );

	test( 'a key in wp-config.php: Remove clears the last test; the row stays "From wp-config.php" with no Remove', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=upgraded&constkey=openai#api-providers' );
		const r = row( page, 'openai' );
		await r.locator( '.prow__btn' ).click();
		await r.getByRole( 'button', { name: 'Remove provider' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Remove OpenAI?' } );
		await expect( dialog ).toContainText( 'A key in wp-config.php or WordPress Connectors stays where it is.' );
		await dialog.getByRole( 'button', { name: 'Remove' } ).click();
		await expect( result( r ) ).toHaveText( 'The saved OpenAI settings were removed. Its key from outside Sigma still works.' );
		await expect( r ).toHaveCount( 1 );
		await expect( page.locator( '#da-prow-openai' ) ).toBeFocused();
		await expect( r.locator( '.prow__meta' ) ).not.toContainText( 'Tested' );
		await expect( r.locator( '.prow__btn' ) ).toHaveAttribute( 'aria-expanded', 'true' ); // the row stays open under the result
		await expect( r ).toContainText( 'wp-config.php' );
		await expect( r.getByRole( 'button', { name: 'Remove provider' } ) ).toHaveCount( 0 );
	} );

	test( 'a key only in wp-config.php, never tested: no Remove provider', async ( { page } ) => {
		await page.goto( '/?screen=settings&providers=constant#api-providers' );
		const a = row( page, 'anthropic' );
		await a.locator( '.prow__btn' ).click();
		await expect( a ).toContainText( 'wp-config.php' );
		await expect( a.getByRole( 'button', { name: 'Remove provider' } ) ).toHaveCount( 0 );
	} );
} );

test( 'a new Custom entry keeps what was typed while the screen re-renders (a result showing) @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=upgraded#api-providers' );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await choose( page, '#da-add-provider', /^Custom \(OpenAI-compatible\)/ );
	await page.locator( '#da-name-custom' ).fill( 'Gateway A' );
	await page.locator( '#da-base-url-custom' ).fill( 'https://a.example.com/v1' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( result( page ).filter( { hasText: 'Gateway A saved.' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await choose( page, '#da-add-provider', /^Custom \(OpenAI-compatible\)/ );
	await page.locator( '#da-name-custom' ).fill( 'Gateway B' );
	await page.locator( '#da-base-url-custom' ).fill( 'https://b.example.com/v1' );
	await page.getByRole( 'switch', { name: 'Dark look' } ).click(); // the screen re-renders here
	await expect( page.locator( '#da-name-custom' ) ).toHaveValue( 'Gateway B' );
	await expect( page.locator( '#da-base-url-custom' ) ).toHaveValue( 'https://b.example.com/v1' );
} );

test( 'the open row\'s accent bar is straight and square, and stops short of the card\'s rounded corners (also in RTL) @mobile', async ( { page } ) => {
	for ( const rtl of [ false, true ] ) {
		await page.goto( `/?screen=settings&providers=many${ rtl ? '&rtl=1' : '' }#api-providers` );
		const first = page.locator( '.providers__list > .prow' ).first();
		await first.locator( '.prow__btn' ).click();
		await expect( first ).toHaveClass( /prow--open/ );
		const m = await first.evaluate( ( el ) => {
			const bar = getComputedStyle( el, '::before' );
			const r = el.getBoundingClientRect();
			const box = el.closest( '.providers__box' )!;
			return {
				radius: parseFloat( getComputedStyle( box ).borderTopLeftRadius ),
				top: parseFloat( bar.top ),
				bottom: parseFloat( bar.bottom ),
				left: bar.left,
				right: bar.right,
				width: bar.width,
				barRadius: bar.borderTopLeftRadius,
				shadow: getComputedStyle( el ).boxShadow,
				isFirst: el === el.parentElement!.firstElementChild,
				h: r.height,
			};
		} );
		expect( m.isFirst ).toBe( true );
		expect( m.radius ).toBeGreaterThan( 0 );
		expect( m.top ).toBeGreaterThanOrEqual( m.radius ); // starts below the corner's curve
		expect( m.bottom ).toBeGreaterThanOrEqual( m.radius );
		expect( m.width ).toBe( '3px' );
		expect( m.barRadius ).toBe( '0px' ); // square ends
		expect( m.shadow ).toBe( 'none' ); // no inset shadow that would bend with the corner
		expect( rtl ? m.right : m.left ).toBe( '0px' ); // on the inline-start side
	}
} );
