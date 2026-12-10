'use strict';
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { playwright } = require( './preview-support.cjs' );

function contrast( foreground, background ) {
	const luminance = ( color ) => {
		const channels = color
			.match( /[\d.]+/g )
			.slice( 0, 3 )
			.map( ( value ) => {
				const channel = Number( value ) / 255;
				return channel <= 0.04045
					? channel / 12.92
					: ( ( channel + 0.055 ) / 1.055 ) ** 2.4;
			} );
		return (
			channels[ 0 ] * 0.2126 +
			channels[ 1 ] * 0.7152 +
			channels[ 2 ] * 0.0722
		);
	};
	const a = luminance( foreground ),
		b = luminance( background );
	return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
}

async function main() {
	const browser = await playwright().chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	const output = path.resolve( __dirname, '../../_notes/tmp/keybeat-theme' );
	fs.mkdirSync( output, { recursive: true } );
	try {
		const page = await browser.newPage( {
			viewport: { width: 1280, height: 900 },
		} );
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.addInitScript( () => {
			const native = Object.getOwnPropertyDescriptor(
				BaseAudioContext.prototype,
				'currentTime'
			).get;
			const overrides = new WeakMap();
			Object.defineProperty( AudioContext.prototype, 'currentTime', {
				get() {
					return overrides.get( this ) ?? native.call( this );
				},
			} );
			const start = AudioBufferSourceNode.prototype.start;
			AudioBufferSourceNode.prototype.start = function (
				when,
				offset,
				...rest
			) {
				const result = start.call( this, when, offset, ...rest );
				if ( this.buffer.duration > 30 ) {
					const origin = when - offset / this.playbackRate.value;
					window.seekSong = ( ms ) =>
						overrides.set( this.context, origin + ms / 1000 );
				}
				return result;
			};
		} );
		await page.goto( process.env.RHYTHM_URL );
		// Use the host's real tokens and scheme selectors, not a hand-written test palette.
		await page.addStyleTag( {
			path: path.resolve(
				__dirname,
				'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-palette.css'
			),
		} );
		const r = ( name ) => page.locator( '[data-r="' + name + '"]' );
		const setScheme = async ( scheme, os ) => {
			await page.emulateMedia( { colorScheme: os } );
			await page.evaluate( ( value ) => {
				document.documentElement.dataset.ojpScheme = value;
			}, scheme );
		};
		const colors = async () =>
			page.locator( '.et-rhythm' ).evaluate( ( panel ) => {
				const probe = panel.ownerDocument.createElement( 'span' );
				panel.append( probe );
				const token = ( name ) => {
					probe.style.color = 'var(' + name + ')';
					return getComputedStyle( probe ).color;
				};
				const style = ( selector ) =>
					getComputedStyle( panel.querySelector( selector ) );
				const stage = style( '.et-r-stage' );
				const result = {
					panel: getComputedStyle( panel ).backgroundColor,
					ink: getComputedStyle( panel ).color,
					surface: token( '--ojp-color-surface' ),
					expectedInk: token( '--ojp-color-ink' ),
					stage: stage.backgroundColor,
					stageInk: stage.color,
					scheme: stage.colorScheme,
					controlScheme: style( '[data-r="mode"]' ).colorScheme,
					control: style( '[data-r="mode"]' ).backgroundColor,
					controlInk: style( '[data-r="mode"]' ).color,
					controlDisabled:
						panel.querySelector( '[data-r="mode"]' ).disabled,
					expectedPad: token( '--ojp-color-subtle' ),
					dim: token( '--ojp-color-muted' ),
					modal: style( '[data-r="dialog"]' ).backgroundColor,
					modalInk: style( '[data-r="dialog"]' ).color,
				};
				const head = panel.querySelector( '.et-r-note b' );
				if ( head ) {
					result.note = getComputedStyle( head ).backgroundColor;
					result.noteInk = getComputedStyle( head ).color;
				}
				probe.remove();
				return result;
			} );
		const verify = async ( dark ) => {
			const c = await colors();
			assert.equal( c.panel, c.surface );
			assert.equal( c.ink, c.expectedInk );
			assert.equal( c.stage, c.surface );
			assert.equal( c.stageInk, c.expectedInk );
			assert.equal( c.control, c.expectedPad );
			assert.equal(
				c.controlInk,
				c.controlDisabled ? c.dim : c.expectedInk
			);
			assert.equal( c.modal, c.surface );
			assert.equal( c.modalInk, c.expectedInk );
			assert.equal( c.scheme, dark ? 'dark' : 'light' );
			assert.equal( c.controlScheme, c.scheme );
			assert( contrast( c.stageInk, c.stage ) >= 4.5 );
			assert( contrast( c.dim, c.stage ) >= 4.5 );
			if ( c.note ) {
				assert(
					contrast( c.noteInk, c.note ) >= 4.5,
					'Readable note heads in both schemes'
				);
			}
			return c;
		};
		await setScheme( 'light', 'dark' );
		let light = await verify( false );
		await setScheme( 'dark', 'light' );
		let dark = await verify( true );
		assert.notEqual( light.panel, dark.panel );
		await page.screenshot( {
			path: path.join( output, 'picker-dark.png' ),
			fullPage: true,
		} );
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await r( 'board' ).waitFor();
		await r( 'mode' ).selectOption( 'words', { force: true } );
		await r( 'alphabet' ).selectOption( 'ko', { force: true } );
		const text = await r( 'fullText' ).textContent();
		for ( const width of [ 1280, 834, 390 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 834 ? 1112 : 900,
			} );
			for ( const on of [ false, true ] ) {
				await setScheme( on ? 'dark' : 'light', on ? 'light' : 'dark' );
				await verify( on );
				assert.equal( await r( 'fullText' ).textContent(), text );
				await page.screenshot( {
					path: path.join(
						output,
						`stage-${ width }-${ on ? 'dark' : 'light' }.png`
					),
					fullPage: true,
				} );
				await r( 'expand' ).click();
				await verify( on );
				await r( 'passageView' ).click();
				const modal = await r( 'passageDialog' ).evaluate(
					( el ) => getComputedStyle( el ).backgroundColor
				);
				assert.equal( modal, ( await colors() ).surface );
				await page.keyboard.press( 'Escape' );
				await page
					.locator( '.eg-focus-toolbar' )
					.getByRole( 'button', { name: '집중 화면 나가기' } )
					.click();
			}
		}
		await page.setViewportSize( { width: 1280, height: 900 } );
		await setScheme( 'auto', 'light' );
		light = await verify( false );
		await page.emulateMedia( { colorScheme: 'dark' } );
		dark = await verify( true );
		assert.notEqual( light.stage, dark.stage );
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		await page.evaluate( () => window.seekSong( 0 ) );
		for ( const on of [ false, true ] ) {
			await setScheme( on ? 'dark' : 'light', on ? 'light' : 'dark' );
			await verify( on );
			assert.equal(
				await page.locator( '.et-rhythm' ).getAttribute( 'data-state' ),
				'playing'
			);
			assert.equal( await r( 'fullText' ).textContent(), text );
		}
		await page.evaluate( () => window.seekSong( 200000 ) );
		await r( 'finish' ).waitFor();
		for ( const on of [ false, true ] ) {
			await setScheme( on ? 'dark' : 'light', on ? 'light' : 'dark' );
			await verify( on );
			assert.equal( await r( 'finishScore' ).innerText(), '0' );
			await page.screenshot( {
				path: path.join(
					output,
					`finish-${ on ? 'dark' : 'light' }.png`
				),
				fullPage: true,
			} );
		}
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: actual platform light/dark/auto tokens; opposite OS overrides; picker, stage, help, focused view and results; note contrast; live scheme switches retain the round.'
		);
	} finally {
		await browser.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
