'use strict';
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { playwright, startPreview } = require( './preview-support.cjs' );

async function main() {
	const preview = process.env.RHYTHM_URL
		? null
		: await startPreview( { split: false } );
	const browser = await playwright().chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	const output = path.resolve(
		__dirname,
		'../../_notes/tmp/keybeat-fullscreen-20261207'
	);
	fs.mkdirSync( output, { recursive: true } );
	const states = [];
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.goto(
			process.env.RHYTHM_URL || preview.legacy + '/?game=typing-rhythm'
		);
		await page.addStyleTag( {
			path: path.resolve(
				__dirname,
				'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-palette.css'
			),
		} );
		await page.locator( '[data-song="one-more-stop"]' ).click();
		const panel = page.locator( '.et-rhythm' );
		const r = ( name ) => panel.locator( '[data-r="' + name + '"]' );
		await r( 'board' ).waitFor( { state: 'visible' } );
		await panel.evaluate( ( element ) => {
			window.keybeatOriginalPanel = element;
			window.keybeatOriginalSound =
				element.querySelector( '[data-r="sound"]' );
		} );
		for ( const [ width, height ] of [
			[ 1920, 1080 ],
			[ 1366, 768 ],
			[ 390, 844 ],
			[ 844, 390 ],
		] ) {
			await page.setViewportSize( { width, height } );
			await page.waitForTimeout( 180 );
			const originalWidth = await r( 'board' ).evaluate(
				( element ) => element.getBoundingClientRect().width
			);
			const settings = await r( 'layout' ).inputValue();
			await r( 'expand' ).click();
			await page.locator( '.eg-focus-dialog[open]' ).waitFor();
			await page.waitForTimeout( 180 );
			const measure = () =>
				panel.evaluate( ( element ) => {
					const box = ( query ) =>
						element
							.querySelector( query )
							.getBoundingClientRect()
							.toJSON();
					const toolbar = document
						.querySelector( '.eg-focus-toolbar' )
						.getBoundingClientRect();
					const close = document
						.querySelector( '.eg-focus-toolbar button' )
						.getBoundingClientRect();
					return {
						tools: [
							'.et-r-actions a',
							'[data-r="help"]',
							'[data-r="sound"]',
						].map( box ),
						toolbar: toolbar.toJSON(),
						close: close.toJSON(),
						title: document
							.querySelector( '.eg-focus-toolbar strong' )
							.getBoundingClientRect()
							.toJSON(),
						stage: box( '.et-r-stage' ),
						board: box( '[data-r="board"]' ),
						area: document
							.querySelector( '.eg-focus-area' )
							.getBoundingClientRect()
							.toJSON(),
						overflow:
							document.querySelector( '.eg-focus-area' )
								.scrollWidth -
							document.querySelector( '.eg-focus-area' )
								.clientWidth,
						samePanel: element === window.keybeatOriginalPanel,
						sameSound:
							element.querySelector( '[data-r="sound"]' ) ===
							window.keybeatOriginalSound,
					};
				} );
			const geometry = await measure();
			assert(
				geometry.samePanel && geometry.sameSound,
				'Keep the active game and sound control intact'
			);
			for ( const tool of geometry.tools ) {
				assert(
					tool.top >= geometry.toolbar.top &&
						tool.bottom <= geometry.toolbar.bottom,
					'Tools share the full-screen toolbar'
				);
				assert(
					tool.right < geometry.close.left,
					'Tools must not cover close'
				);
			}
			assert(
				geometry.title.right <= geometry.tools[ 0 ].left,
				'Title must not cover tools'
			);
			assert(
				geometry.stage.top - geometry.area.top < 30,
				'Do not reserve a second header row'
			);
			assert( geometry.overflow <= 1, 'No horizontal page overflow' );
			if ( width >= 1366 ) {
				assert(
					geometry.board.width > originalWidth + 80,
					'Full screen provides a visibly larger play area'
				);
				assert(
					geometry.board.bottom <= height,
					'Desktop keyboard and rail stay visible'
				);
			}
			await page.locator( '.eg-focus-area' ).evaluate( ( element ) => {
				element.scrollTop = 120;
			} );
			assert.equal(
				( await measure() ).tools[ 0 ].top,
				geometry.tools[ 0 ].top,
				'Tools stay in the top bar while scrolling'
			);
			await r( 'help' ).click();
			await r( 'dialog' ).waitFor( { state: 'visible' } );
			await page.keyboard.press( 'Escape' );
			assert.equal(
				await page.locator( '.eg-focus-dialog[open]' ).count(),
				1,
				'Guide Escape closes only the guide'
			);
			assert.equal( await r( 'layout' ).inputValue(), settings );
			for ( const scheme of [ 'light', 'dark' ] ) {
				await page.evaluate( ( value ) => {
					document.documentElement.dataset.ojpScheme = value;
				}, scheme );
				await page.waitForTimeout( 200 );
				await page
					.locator( '.eg-focus-area' )
					.evaluate( ( element ) => {
						element.scrollTop = 0;
					} );
				await page.screenshot( {
					path: path.join(
						output,
						`${ width }-${ height }-${ scheme }.png`
					),
				} );
			}
			await page
				.getByRole( 'button', {
					name: '집중 화면 나가기',
					exact: true,
				} )
				.click();
			assert.equal(
				await r( 'expand' ).evaluate(
					( element ) =>
						element === element.ownerDocument.activeElement
				),
				true
			);
			assert.equal(
				await r( 'board' ).evaluate(
					( element ) => element.getBoundingClientRect().width
				),
				originalWidth
			);
			assert.equal(
				await r( 'help' ).evaluate(
					( element ) =>
						getComputedStyle( element.parentElement ).position
				),
				'static'
			);
			states.push( { width, height, geometry } );
		}
		await page.setViewportSize( { width: 1366, height: 768 } );
		await r( 'expand' ).click();
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		const sound = await r( 'sound' ).getAttribute( 'aria-pressed' );
		await r( 'sound' ).click();
		assert.notEqual(
			await r( 'sound' ).getAttribute( 'aria-pressed' ),
			sound
		);
		assert.equal(
			await panel.getAttribute( 'data-state' ),
			'playing',
			'Changing sound does not pause or restart the song'
		);
		assert.equal(
			await r( 'board' ).evaluate(
				( element ) => element === element.ownerDocument.activeElement
			),
			true
		);
		const score = await r( 'score' ).textContent();
		await page.keyboard.press( 'Escape' );
		assert.equal( await panel.getAttribute( 'data-state' ), 'paused' );
		assert.equal(
			await page.locator( '.eg-focus-dialog[open]' ).count(),
			1
		);
		await page
			.getByRole( 'button', { name: '집중 화면 나가기', exact: true } )
			.click();
		assert.equal( await r( 'score' ).textContent(), score );
		assert.deepEqual( errors, [] );
		fs.writeFileSync(
			path.join( output, 'result.json' ),
			JSON.stringify( { status: 'passed', states, errors }, null, 2 ) +
				'\n'
		);
		console.log(
			'PASS: full-screen toolbar, larger play area, four viewports/two themes, nested guide, live sound and normal-layout restoration.'
		);
	} finally {
		await browser.close();
		await preview?.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
