'use strict';
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { playwright } = require( './preview-support.cjs' );

async function main() {
	const browser = await playwright().chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	const output = path.resolve(
		__dirname,
		'../../_notes/tmp/keybeat-design-match'
	);
	fs.mkdirSync( output, { recursive: true } );
	try {
		const page = await browser.newPage( {
			viewport: { width: 1280, height: 1000 },
		} );
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.goto( process.env.RHYTHM_URL );
		await page.addStyleTag( {
			path: path.resolve(
				__dirname,
				'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-palette.css'
			),
		} );
		await page.locator( '[data-song="one-more-stop"]' ).click();
		const panel = page.locator( '.et-rhythm' );
		await panel.locator( '[data-r="board"]' ).waitFor();
		await page.waitForTimeout( 300 );
		const design = await panel.evaluate( ( element ) => {
			const style = ( query ) =>
				getComputedStyle( element.querySelector( query ) );
			const rect = ( query ) =>
				element.querySelector( query ).getBoundingClientRect();
			const buttons = [
				...element.querySelectorAll( '[data-control="mode"] button' ),
			].map( ( button ) => button.getBoundingClientRect().toJSON() );
			return {
				brand: element.querySelector( 'h3' ).textContent,
				font: getComputedStyle( element ).fontFamily,
				boardWidth: rect( '[data-r="board"]' ).width,
				sideWidth: rect( '.et-k-side' ).width,
				coverHeight: rect( '.et-k-cover' ).height,
				capHeight: rect( '[data-r="keyboard"] kbd' ).height,
				buttons,
				selected: style( '[data-control="mode"] [aria-pressed="true"]' )
					.backgroundColor,
				idle: style( '[data-control="mode"] [aria-pressed="false"]' )
					.backgroundColor,
				cover: rect( '.et-r-strip' ).x,
				previous: rect( '[aria-label="이전 곡"]' ).x,
				next: rect( '[aria-label="다음 곡"]' ).x,
				progressTop: rect( '[data-r="progress"]' ).top,
				boardBottom: rect( '[data-r="board"]' ).bottom,
			};
		} );
		assert.equal( design.brand, 'KEYBEAT' );
		assert( design.font.includes( 'system-ui' ) );
		assert.equal( design.boardWidth, 376 );
		assert.equal( design.sideWidth, 242 );
		assert.equal( design.coverHeight, 52 );
		assert.equal( design.capHeight, 65 );
		assert.equal( design.buttons[ 0 ].y, design.buttons[ 1 ].y );
		assert( design.buttons[ 2 ].y > design.buttons[ 0 ].y );
		assert.notEqual( design.selected, design.idle );
		assert( design.previous < design.cover && design.cover < design.next );
		assert( design.progressTop > design.boardBottom );
		const lineError = () =>
			panel.locator( '[data-r="deck"]' ).evaluate( ( deck ) => {
				const line =
					deck.getBoundingClientRect().bottom -
					( deck.clientHeight *
						parseFloat(
							deck.style.getPropertyValue( '--strike' )
						) ) /
						100;
				return Math.abs(
					line -
						deck.parentElement
							.querySelector( '[data-r="keyboard"]' )
							.getBoundingClientRect().top
				);
			} );
		for ( const speed of [ '0.5', '1', '2' ] ) {
			await panel.locator( '[data-r="scroll"]' ).fill( speed );
			await page.waitForTimeout( 150 );
			assert(
				( await lineError() ) < 3,
				'Keyboard edge must align with the real judgement line at speed ' +
					speed
			);
		}
		await panel.locator( '[data-r="scroll"]' ).fill( '1' );
		await panel.locator( ':scope > header h3' ).click();
		for ( const scheme of [ 'light', 'dark' ] ) {
			await page.evaluate( ( value ) => {
				document.documentElement.dataset.ojpScheme = value;
			}, scheme );
			await page.waitForTimeout( 150 );
			await panel.screenshot( {
				path: path.join( output, scheme + '-ready.png' ),
			} );
		}
		await page.evaluate( () => {
			document.documentElement.dataset.ojpScheme = 'light';
		} );
		await panel.locator( '[data-r="play"]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		await page.waitForTimeout( 1000 );
		assert.equal(
			await panel.locator( '.et-k-live-heading' ).isVisible(),
			true
		);
		assert.equal(
			await panel.locator( '[data-r="livePeak"]' ).textContent(),
			'0'
		);
		await panel.screenshot( {
			path: path.join( output, 'light-playing.png' ),
		} );
		await panel.locator( '[data-r="back"]' ).click();
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await panel
			.locator( '[data-control="mode"] [data-value="words"]' )
			.click();
		await panel.locator( '[data-r="play"]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		await panel.locator( '[data-r="passageView"]' ).focus();
		await page.keyboard.press( 'Space' );
		assert.equal(
			await panel.locator( '[data-r="passageDialog"]' ).isVisible(),
			true
		);
		assert.equal( await panel.getAttribute( 'data-state' ), 'paused' );
		assert.equal(
			await panel.locator( '[data-r="grade"]' ).textContent(),
			'READY',
			'Space on the passage button is a button action, not a rhythm input'
		);
		await page.keyboard.press( 'Escape' );
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: approved focus dimensions, 2x2 modes, filled selection, centered cover, 65px caps, header icons, progress below board and real strike alignment at 3 speeds; actual light/dark screenshots.'
		);
	} finally {
		await browser.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
