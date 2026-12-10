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
	const output = path.resolve( __dirname, '../../_notes/tmp/keybeat-focus' );
	fs.mkdirSync( output, { recursive: true } );
	try {
		const page = await browser.newPage( {
			viewport: { width: 1366, height: 768 },
		} );
		const errors = [],
			requests = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		page.on( 'request', ( request ) => {
			if ( request.url().includes( '/wp-json/' ) ) {
				requests.push( request.url() );
			}
		} );
		await page.goto( process.env.RHYTHM_URL );
		await page.addStyleTag( {
			path: path.resolve(
				__dirname,
				'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-palette.css'
			),
		} );
		// Model actual site chrome without changing any platform production styles.
		await page.evaluate( () => {
			const nav = document.querySelector( 'body > nav' );
			if ( nav ) {
				nav.hidden = true;
			}
			document.body.style.paddingTop = '106px';
			document.body.style.margin = '0';
			for ( const [ title, top, height ] of [
				[ '사이트 메뉴', 0, 64 ],
				[ '상단 도구 바', 64, 34 ],
			] ) {
				const bar = document.createElement( 'header' );
				bar.textContent = title;
				bar.style.cssText = `position:fixed;top:${ top }px;height:${ height }px;inset-inline:0;z-index:1000;background:Canvas;color:CanvasText;border-bottom:1px solid ButtonBorder;`;
				document.body.append( bar );
			}
			const bottom = document.createElement( 'div' );
			bottom.dataset.ojpBottomBar = '';
			bottom.style.cssText =
				'position:fixed;bottom:0;height:26px;inset-inline:0;background:Canvas;z-index:1000';
			document.body.append( bottom );
		} );
		const r = ( name ) => page.locator( '[data-r="' + name + '"]' );
		const pick = ( id, value ) =>
			page
				.locator( `[data-control="${ id }"] [data-value="${ value }"]` )
				.click();
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await pick( 'mode', 'words' );
		await pick( 'alphabet', 'ko' );
		assert.equal( await r( 'passage' ).inputValue(), 'ko-words-all' );
		await pick( 'pattern', 'layered' );
		await pick( 'rate', '0.85' );
		await pick( 'level', 'easy' );
		assert.equal( await r( 'rate' ).inputValue(), '0.85' );
		await page
			.getByRole( 'button', { name: '다음 연습 글', exact: true } )
			.click();
		assert.notEqual( await r( 'passage' ).inputValue(), 'ko-words-all' );
		await pick( 'mode', 'keys' );
		await page
			.getByRole( 'button', { name: '다음 연습 줄', exact: true } )
			.click();
		assert.equal( await r( 'layout' ).inputValue(), 'lower' );
		await page
			.getByRole( 'button', { name: '이전 연습 줄', exact: true } )
			.click();
		assert.equal( await r( 'layout' ).inputValue(), 'upper' );
		for ( let i = 0; i < 2; i++ ) {
			await page
				.getByRole( 'button', { name: '이전 연습 줄', exact: true } )
				.click();
		}
		assert.equal( await r( 'layout' ).inputValue(), 'custom' );
		await r( 'rows' ).getByLabel( '윗줄', { exact: true } ).check();
		assert.equal( await r( 'rows' ).locator( 'input:checked' ).count(), 2 );
		for ( let i = 0; i < 2; i++ ) {
			await page
				.getByRole( 'button', { name: '다음 연습 줄', exact: true } )
				.click();
		}
		await page.emulateMedia( { reducedMotion: 'reduce' } );
		await pick( 'alphabet', 'en' );
		assert.equal(
			await page
				.locator( '[data-control="alphabet"]' )
				.evaluate( ( group ) => group.getAnimations().length ),
			0
		);
		await page.emulateMedia( { reducedMotion: 'no-preference' } );
		await pick( 'alphabet', 'ko' );
		await page
			.getByRole( 'button', { name: '다음 곡', exact: true } )
			.click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-r="title"]' ).textContent ===
				'Gym-Funk Groove'
		);
		await page
			.getByRole( 'button', { name: '이전 곡', exact: true } )
			.click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-r="title"]' ).textContent ===
				'한 정거장 더'
		);
		await page.screenshot( {
			path: path.join( output, 'ready-controls.png' ),
		} );
		for ( const [ width, height ] of [
			[ 1366, 768 ],
			[ 1440, 900 ],
			[ 1920, 1080 ],
			[ 1024, 600 ],
			[ 834, 1112 ],
			[ 390, 844 ],
		] ) {
			await page.setViewportSize( { width, height } );
			await page.evaluate( () => window.scrollTo( 0, 0 ) );
			await r( 'play' ).click();
			await page.waitForFunction(
				() =>
					document.querySelector( '.et-rhythm' ).dataset.state ===
					'playing'
			);
			await page.waitForTimeout( width === 1366 ? 3500 : 200 );
			const fit = await r( 'board' ).evaluate( ( board ) => {
				const play = document.querySelector( '[data-r="play"]' );
				return {
					top: board.getBoundingClientRect().top,
					bottom: board.getBoundingClientRect().bottom,
					playBottom: play.getBoundingClientRect().bottom,
					pageOverflow:
						document.documentElement.scrollWidth > innerWidth,
				};
			} );
			assert( fit.top >= 98, JSON.stringify( { width, height, fit } ) );
			assert(
				fit.bottom <= height - 26,
				JSON.stringify( { width, height, fit } )
			);
			assert(
				fit.playBottom <= height - 26,
				JSON.stringify( { width, height, fit } )
			);
			assert.equal( fit.pageOverflow, false );
			if ( width > 760 ) {
				assert(
					await r( 'tally' ).evaluate(
						( tally ) =>
							tally.getBoundingClientRect().bottom <=
							tally.parentElement.getBoundingClientRect().bottom +
								1
					),
					'All timing grades must fit without clipping: ' +
						width +
						'x' +
						height
				);
			}
			for ( const scheme of [ 'light', 'dark' ] ) {
				await page.evaluate( ( value ) => {
					document.documentElement.dataset.ojpScheme = value;
				}, scheme );
				await page.screenshot( {
					path: path.join( output, `${ width }-${ scheme }.png` ),
				} );
			}
			await r( 'play' ).click();
			if ( width > 760 ) {
				await page
					.getByRole( 'button', { name: '연주 설정', exact: true } )
					.click();
				assert.equal( await r( 'mode' ).isDisabled(), true );
				assert.equal(
					await page.locator( '[data-control="mode"]' ).isVisible(),
					true
				);
				await page
					.getByRole( 'button', { name: '연주 설정', exact: true } )
					.click();
			}
			await r( 'back' ).click();
			await page.locator( '[data-song="one-more-stop"]' ).click();
		}
		await page.setViewportSize( { width: 1366, height: 768 } );
		await r( 'expand' ).click();
		await page.locator( '.eg-focus-dialog[open]' ).waitFor();
		await pick( 'mode', 'long' );
		await r( 'passageView' ).click();
		await page.keyboard.press( 'Escape' );
		assert.equal(
			await page.locator( '.eg-focus-dialog[open]' ).count(),
			1
		);
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		await page.waitForTimeout( 250 );
		assert(
			await r( 'board' ).evaluate(
				( board ) => board.getBoundingClientRect().bottom <= innerHeight
			)
		);
		await page.screenshot( {
			path: path.join( output, 'fullscreen-text.png' ),
		} );
		const count = requests.length;
		await page.keyboard.type( 'asdf qwer' );
		assert.equal(
			requests.length,
			count,
			'Presentation adds no API requests per keystroke'
		);
		await page.keyboard.press( 'Escape' );
		await page
			.locator( '.eg-focus-toolbar' )
			.getByRole( 'button', { name: '집중 화면 나가기' } )
			.click();
		assert.equal(
			await r( 'expand' ).evaluate(
				( button ) => button === button.ownerDocument.activeElement
			),
			true
		);
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: focus controls, song/row motion, Korean modes, fixed site chrome + bottom bar at 6 viewports, both themes, fullscreen nested dialog and no per-key requests.'
		);
	} finally {
		await browser.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
