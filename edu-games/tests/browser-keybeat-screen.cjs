'use strict';
const assert = require( 'node:assert/strict' );
const path = require( 'node:path' );
const fs = require( 'node:fs' );
const { playwright } = require( './preview-support.cjs' );

async function main() {
	const browser = await playwright().chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	const output = path.resolve( __dirname, '../../_notes/tmp/keybeat-screen' );
	fs.mkdirSync( output, { recursive: true } );
	try {
		const page = await browser.newPage( {
			viewport: { width: 1440, height: 900 },
		} );
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.goto( process.env.RHYTHM_URL );
		const r = ( name ) => page.locator( '[data-r="' + name + '"]' );
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await r( 'board' ).waitFor();
		await r( 'mode' ).selectOption( 'words', { force: true } );
		await r( 'alphabet' ).selectOption( 'ko', { force: true } );
		assert.equal( await r( 'passage' ).inputValue(), 'ko-words-all' );
		const first = await r( 'fullText' ).textContent();
		assert( first.split( ' ' ).length >= 330 );
		await r( 'level' ).selectOption( 'expert', { force: true } );
		assert.notEqual(
			first,
			await r( 'fullText' ).textContent(),
			'A fresh chart uses a fresh word order'
		);
		assert.equal(
			await r( 'mode' ).evaluate(
				( el ) => !! el.closest( '.et-r-stage' )
			),
			true
		);
		assert.equal(
			await r( 'play' ).evaluate(
				( el ) => !! el.closest( '.et-r-stage' )
			),
			true
		);
		assert.equal( await r( 'keyboard' ).locator( 'kbd' ).count(), 11 );
		const idle = await r( 'keyboard' )
			.locator( '[data-idle="true"] b' )
			.allTextContents();
		assert( idle.length >= 6 );
		assert(
			idle.every( ( text ) => ! /[A-Z]/.test( text ) ),
			'No English placeholders in Korean lanes'
		);
		assert( idle.some( ( text ) => /ㅂ\s*ㅁ\s*ㅋ/.test( text ) ) );
		for ( const width of [ 1440, 834, 390 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 834 ? 1112 : 900,
			} );
			for ( const dark of [ false, true ] ) {
				await page.evaluate( ( on ) => {
					document.documentElement.dataset.ojpScheme = on
						? 'dark'
						: 'light';
					document.documentElement.style.colorScheme = on
						? 'dark'
						: 'light';
				}, dark );
				await r( 'expand' ).click();
				const focus = page.locator( '.eg-focus-dialog[open]' );
				await focus.waitFor();
				assert.equal(
					await focus.locator( '[data-control="mode"]' ).isVisible(),
					true
				);
				const size = await focus.evaluate( ( el ) => ( {
					width: el.clientWidth,
					overflow: el.scrollWidth > el.clientWidth + 1,
				} ) );
				assert( size.width >= width - 4 );
				assert.equal( size.overflow, false );
				await r( 'passageView' ).click();
				assert( ( await r( 'fullText' ).innerText() ).length > 500 );
				await page.keyboard.press( 'Escape' );
				assert.equal( await r( 'passageDialog' ).isVisible(), false );
				assert.equal( await focus.isVisible(), true );
				await page.screenshot( {
					path: path.join(
						output,
						`focus-${ width }-${ dark ? 'dark' : 'light' }.png`
					),
					fullPage: true,
				} );
				await focus
					.getByRole( 'button', { name: '집중 화면 나가기' } )
					.click();
				assert.equal(
					await page.locator( '.eg-focus-dialog' ).count(),
					0
				);
				assert.equal(
					await r( 'passage' ).inputValue(),
					'ko-words-all'
				);
				assert.equal(
					await r( 'expand' ).evaluate(
						( el ) => el === el.ownerDocument.activeElement
					),
					true
				);
			}
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
		await r( 'mode' ).selectOption( 'keys', { force: true } );
		await r( 'layout' ).selectOption( 'upper', { force: true } );
		assert.match(
			await r( 'keyboard' ).getAttribute( 'aria-label' ),
			/ㅂ ㅈ ㄷ ㄱ ㅅ/
		);
		await r( 'expand' ).click();
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		assert.equal( await r( 'mode' ).isVisible(), false );
		await page.keyboard.press( 'Escape' );
		assert.equal(
			await page.locator( '.et-rhythm' ).getAttribute( 'data-state' ),
			'paused'
		);
		assert.equal(
			await page.locator( '.eg-focus-dialog[open]' ).count(),
			1,
			'Escape pauses the song before closing the screen'
		);
		await page
			.locator( '.eg-focus-toolbar' )
			.getByRole( 'button', { name: '집중 화면 나가기' } )
			.click();
		await r( 'back' ).click();
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: Korean lane labels, large word pool, in-stage controls, focus screen and nested help across 3 widths and 2 themes; playback pause retained.'
		);
	} finally {
		await browser.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
