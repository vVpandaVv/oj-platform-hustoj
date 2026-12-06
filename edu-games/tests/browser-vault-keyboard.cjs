const assert = require( 'node:assert/strict' ),
	path = require( 'node:path' );
const { playwright, startPreview } = require( './preview-support.cjs' );
const { chromium } = playwright();
const out = path.resolve( __dirname, '../../_notes/tmp/edu-split-preview' );
( async () => {
	const preview = await startPreview(),
		base = preview.split;
	const browser = await chromium
			.launch( {
				headless: true,
				executablePath:
					process.env.BROWSER_EXECUTABLE ||
					'C:/Users/user/AppData/Local/ms-playwright/chromium_headless_shell-1223/chrome-headless-shell-win64/chrome-headless-shell.exe',
			} )
			.catch( async ( error ) => {
				await preview.close();
				throw error;
			} ),
		page = await browser.newPage( {
			viewport: {
				width: 1280,
				height: 800,
			},
		} ),
		errors = [];
	let checks = 0;
	const state = () =>
			page
				.locator( '[data-edu-arcade]' )
				.evaluate( ( r ) => r.__Arcade.state ),
		wait = () =>
			page.waitForFunction( () => {
				const a =
					document.querySelector( '[data-edu-arcade]' ).__Arcade;
				return ! a.pending && ! a.vaultBoard.sending;
			} ),
		focused = () =>
			page.evaluate(
				() =>
					document.documentElement.ownerDocument.activeElement.dataset
						.vaultId
			);
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	page.setDefaultTimeout( 10000 );
	try {
		await page.goto( base + '/?game=cipher-vault&user=' + Date.now() );
		await page.waitForSelector( '[data-vault-id]' );
		assert.equal( await focused(), '0' );
		await page.keyboard.press( 'ArrowRight' );
		assert.equal( await focused(), '1' );
		await page.keyboard.press( 'Enter' );
		await wait();
		assert.equal( ( await state() ).active, 1 );
		assert(
			await page
				.locator( '[data-vault-answer]' )
				.evaluate(
					( e ) =>
						e ===
						document.documentElement.ownerDocument.activeElement
				)
		);
		checks += 4;
		const solve = async () => {
			const answer = await page
				.locator( '[data-edu-arcade]' )
				.evaluate( ( r ) => {
					const a = r.__Arcade,
						p = a.state.problem,
						book = a.cfg.codebook,
						inv = Object.fromEntries(
							Object.entries( book ).map( ( [ aLocal, b ] ) => [
								b,
								aLocal,
							] )
						);
					return p.mode === 'encode'
						? p.packets
								.map(
									( x ) =>
										book[
											x.value === '공백' ? ' ' : x.value
										]
								)
								.join( ' ' )
						: p.packets.map( ( x ) => inv[ x.value ] ).join( '' );
				} );
			await page.keyboard.type( answer );
			await page.keyboard.press( 'Enter' );
			await wait();
		};
		await solve();
		assert.equal( ( await state() ).correct, 1 );
		assert( ( await state() ).score > 0 );
		assert.equal( await focused(), '2' );
		checks += 3;
		await page.keyboard.press( 'ArrowRight' );
		assert.equal( await focused(), '3' );
		await page.keyboard.press( 'Enter' );
		await wait();
		assert(
			await page
				.locator( '[data-vault-code]' )
				.evaluate(
					( e ) =>
						e ===
						document.documentElement.ownerDocument.activeElement
				)
		);
		checks += 2;
		const code = await page
			.locator( '[data-edu-arcade]' )
			.evaluate(
				( r ) =>
					r.__Arcade.cfg.codebook[
						r.__Arcade.state.problem.backup.symbol
					]
			);
		await page.keyboard.type( code );
		await page.keyboard.press( 'Enter' );
		await wait();
		assert(
			await page
				.locator( '[data-vault-answer]' )
				.evaluate(
					( e ) =>
						e ===
						document.documentElement.ownerDocument.activeElement
				)
		);
		checks++;
		await page.keyboard.type( 'DRAFT' );
		await page.keyboard.press( 'ArrowLeft' );
		assert.equal(
			await page.locator( '[data-vault-answer]' ).inputValue(),
			'DRAFT'
		);
		await page.keyboard.press( 'Escape' );
		await wait();
		assert.equal( ( await state() ).active, null );
		assert.equal( await focused(), '3' );
		checks += 3;
		await page.keyboard.press( 'Enter' );
		await wait();
		assert.equal(
			await page.locator( '[data-vault-answer]' ).inputValue(),
			'DRAFT'
		);
		await page.keyboard.press( 'Control+A' );
		await page.keyboard.press( 'Backspace' );
		await solve();
		assert.equal( ( await state() ).correct, 2 );
		checks += 2;
		await page.screenshot( {
			path: path.join( out, 'vault-keyboard-desktop.png' ),
		} );
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.waitForTimeout( 150 );
		await page.keyboard.press( 'Alt+KeyG' );
		while ( Number( await focused() ) < 11 ) {
			await page.keyboard.press( 'ArrowRight' );
		}
		await page.keyboard.press( 'ArrowDown' );
		assert.equal( await focused(), '15' );
		assert( await page.locator( '[data-vault-id="15"]' ).isVisible() );
		checks += 2;
		assert(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			)
		);
		await page.screenshot( {
			path: path.join( out, 'vault-keyboard-mobile.png' ),
		} );
		checks++;
		await page.goto(
			base + '/?game=cipher-vault&theme=dark&user=' + ( Date.now() + 1 )
		);
		await page.waitForSelector( '[data-vault-id]' );
		await page.keyboard.press( 'Enter' );
		await wait();
		await page
			.getByRole( 'button', {
				name: '순위와 내 기록',
				exact: true,
			} )
			.focus();
		await page.keyboard.press( 'Enter' );
		await page.waitForSelector( '.eg-panel-dialog[open]' );
		await page.keyboard.press( 'Alt+KeyG' );
		await page.keyboard.press( 'ArrowRight' );
		assert(
			await page.evaluate(
				() =>
					!! document.documentElement.ownerDocument.activeElement.closest(
						'.eg-panel-dialog'
					)
			)
		);
		await page.keyboard.press( 'Escape' );
		await page.waitForSelector( '.eg-panel-dialog[open]', {
			state: 'hidden',
		} );
		assert.equal( ( await state() ).active, 0 );
		checks += 3;
		await page.keyboard.press( 'Alt+KeyG' );
		assert(
			await page
				.locator( '[data-vault-answer]' )
				.evaluate(
					( e ) =>
						e ===
						document.documentElement.ownerDocument.activeElement
				)
		);
		await page.keyboard.press( 'Escape' );
		await wait();
		assert.equal( ( await state() ).active, null );
		await page.screenshot( {
			path: path.join( out, 'vault-keyboard-dark.png' ),
		} );
		checks += 2;
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: ' +
				checks +
				' solo keyboard start, navigation, scoring, repair, close, resume drafts, mobile paging and dark-theme checks.'
		);
	} finally {
		await browser.close();
		await preview.close();
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
