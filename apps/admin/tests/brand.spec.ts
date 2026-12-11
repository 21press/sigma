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

test( 'Setup: the Sigma lockup above the steps, mark 40 px, centred, 40 px above the stepper, no overflow @mobile', async ( { page } ) => {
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
	expect( Math.abs( s.y - ( b.y + b.height ) - 40 ) ).toBeLessThanOrEqual( 1 ); // --space-xl (owner, 0.3.0)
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

// The Sigma logo in the dark look (owner, 0.3.0): at least 3:1 on the dark canvas and the header, its mark at least
// 3:1 on the disc, switching with the toggle; light unchanged.
const lum = ( hex: string ) => {
	const c = hex.replace( '#', '' ).match( /../g )!.map( ( x ) => parseInt( x, 16 ) / 255 ).map( ( v ) => ( v <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 ) );
	return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
};
const ratio = ( a: string, b: string ) => ( Math.max( lum( a ), lum( b ) ) + 0.05 ) / ( Math.min( lum( a ), lum( b ) ) + 0.05 );
const hex = ( rgb: string ) => '#' + rgb.match( /\d+/g )!.slice( 0, 3 ).map( ( n ) => Number( n ).toString( 16 ).padStart( 2, '0' ) ).join( '' );

test( 'dark look, Sigma\'s own mark: the disc is #71b0b1 with a #15171b mark, 3:1 or more on the canvas and the header @mobile', async ( { page } ) => {
	await page.addInitScript( () => localStorage.setItem( 'sigma-admin-theme', 'dark' ) );
	await page.goto( '/?screen=settings#chat-box' );
	await expect( page.locator( '.plugin__brand .brand-mark' ) ).toBeVisible();
	const c = await page.evaluate( () => {
		const app = document.querySelector( '.sigma-admin' )!;
		const st = getComputedStyle( app );
		return { disc: st.getPropertyValue( '--sigma-disc' ).trim(), ink: st.getPropertyValue( '--sigma-disc-ink' ).trim(), canvas: st.getPropertyValue( '--color-bg-canvas' ).trim(), header: getComputedStyle( document.querySelector( '.plugin__topbar' )! ).backgroundColor };
	} );
	expect( c.disc ).toBe( '#71b0b1' );
	expect( c.ink ).toBe( '#15171b' );
	expect( c.canvas ).toBe( '#1e1e1e' );
	expect( ratio( c.disc, c.canvas ) ).toBeGreaterThanOrEqual( 3 );
	expect( ratio( c.disc, hex( c.header ) ) ).toBeGreaterThanOrEqual( 3 );
	expect( ratio( c.disc, c.ink ) ).toBeGreaterThanOrEqual( 3 );
	// Light: unchanged (the symbol's own #4E9C9E and white).
	await page.getByRole( 'switch', { name: 'Dark look' } ).click();
	expect( await page.evaluate( () => getComputedStyle( document.querySelector( '.sigma-admin' )! ).getPropertyValue( '--sigma-disc' ).trim() ) ).toBe( '' );
} );

test( 'a built-in Remy icon: the light disc in light, the dark-accent disc in dark, switching with the toggle, in the header and Setup @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&remyicon=1#chat-box' );
	const head = page.locator( '.plugin__brand' );
	await expect( head.locator( '.brand-mark--light' ) ).toBeVisible();
	await expect( head.locator( '.brand-mark--dark' ) ).toBeHidden();
	await page.getByRole( 'switch', { name: 'Dark look' } ).click();
	await expect( head.locator( '.brand-mark--dark' ) ).toBeVisible();
	await expect( head.locator( '.brand-mark--light' ) ).toBeHidden();
	for ( const img of await head.locator( 'img' ).all() ) await expect( img ).toHaveAttribute( 'alt', '' );
	// The dark disc's colours (PHP: the dark-scheme accent, default #f5f5f7, mark #15171b): 3:1 or more.
	const src = decodeURIComponent( ( await head.locator( '.brand-mark--dark' ).getAttribute( 'src' ) )! );
	const [ disc, ink ] = [ src.match( /circle[^>]*fill="(#[0-9a-f]{6})"/i )![ 1 ], src.match( /path fill="(#[0-9a-f]{6})"/i )![ 1 ] ];
	const canvas = await page.locator( '.sigma-admin' ).evaluate( ( el ) => getComputedStyle( el ).getPropertyValue( '--color-bg-canvas' ).trim() );
	expect( canvas ).toBe( '#1e1e1e' );
	const header = hex( await page.locator( '.plugin__topbar' ).evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) );
	expect( ratio( disc, canvas ) ).toBeGreaterThanOrEqual( 3 );
	expect( ratio( disc, header ) ).toBeGreaterThanOrEqual( 3 );
	expect( ratio( disc, ink ) ).toBeGreaterThanOrEqual( 3 );
	// Setup: the same switch on the 40 px lockup.
	await page.goto( '/?screen=settings&providers=empty&remyicon=1#setup' );
	const brand = page.locator( '.onboarding__brand' );
	await expect( brand.locator( '.brand-mark--dark' ) ).toBeVisible();
	await expect( brand.locator( '.brand-mark--light' ) ).toBeHidden();
	expect( ( await brand.locator( '.brand-mark--dark' ).boundingBox() )!.width ).toBe( 40 );
} );
