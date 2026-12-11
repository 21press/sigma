import { expect, test } from '@playwright/test';

// Owner, 0.3.0: the maker's card puts Delta first; headings sit ~8 px above their text; Setup shows the Sigma lockup.

test( 'the maker\'s card: "Made by team Delta", one primary "About Delta" link, no 21press.com @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	const card = page.locator( 'section.card', { has: page.getByRole( 'heading', { name: 'Made by team Delta' } ) } );
	await expect( card ).toContainText( 'Sigma is free and open source. Delta is our WordPress framework for AI agents.' );
	const links = card.getByRole( 'link' );
	await expect( links ).toHaveCount( 1 );
	const about = card.getByRole( 'link', { name: /^About Delta/ } );
	await expect( about ).toHaveAttribute( 'href', 'https://deltatheme.com' );
	await expect( about ).toHaveAttribute( 'target', '_blank' );
	await expect( about ).toHaveAttribute( 'rel', 'noopener noreferrer' );
	await expect( about ).toHaveClass( /button--primary/ );
	await expect( page.locator( 'a[href*="21press.com"]' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'Made by 21press' ) ).toHaveCount( 0 );
} );

test( 'about 8 px between a heading and its description: sidebar cards and the page header @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( page.locator( '.card__title' ).first() ).toBeVisible();
	const gaps = await page.evaluate( () => {
		const gap = ( t: Element ) => {
			const n = t.nextElementSibling!;
			return Math.round( ( n.getBoundingClientRect().top - t.getBoundingClientRect().bottom ) * 10 ) / 10;
		};
		return {
			cards: [ ...document.querySelectorAll( '.card__title' ) ].filter( ( t ) => t.nextElementSibling?.classList.contains( 'card__description' ) ).map( gap ),
			page: [ ...document.querySelectorAll( '.page-header__title' ) ].map( gap ),
		};
	} );
	expect( gaps.cards.length ).toBeGreaterThanOrEqual( 2 ); // Setup and the maker's card
	for ( const g of [ ...gaps.cards, ...gaps.page ] ) expect( Math.abs( g - 8 ) ).toBeLessThanOrEqual( 0.5 );
} );

test( 'Setup: the Sigma lockup above the steps, mark 40 px, centred, 24 px above the stepper, no overflow @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&providers=empty#setup' );
	const brand = page.getByRole( 'heading', { level: 1, name: 'Sigma' } );
	await expect( brand ).toBeVisible();
	const mark = brand.locator( '.brand-mark' );
	const m = ( await mark.boundingBox() )!;
	expect( m.width ).toBe( 40 );
	expect( m.height ).toBe( 40 );
	expect( await mark.evaluate( ( el ) => el.getAttribute( 'aria-hidden' ) === 'true' || el.getAttribute( 'alt' ) === '' ) ).toBe( true );
	const b = ( await brand.boundingBox() )!;
	const s = ( await page.locator( '.stepper' ).boundingBox() )!;
	expect( Math.abs( s.y - ( b.y + b.height ) - 24 ) ).toBeLessThanOrEqual( 1 );
	// Centred over the stepper: the mark and the name together.
	const box = await brand.evaluate( ( el ) => {
		const r = document.createRange();
		r.selectNodeContents( el );
		const k = r.getBoundingClientRect();
		return { left: k.left, right: k.right };
	} );
	expect( Math.abs( ( box.left + box.right ) / 2 - ( s.x + s.width / 2 ) ) ).toBeLessThanOrEqual( 1 );
	expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );
} );
