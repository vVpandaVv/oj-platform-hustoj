const path = require( 'node:path' ),
	assert = require( 'node:assert/strict' );
const { playwright, startPreview } = require( './preview-support.cjs' );
const { chromium } = playwright();
( async () => {
	const preview = await startPreview(),
		base = preview.split;
	const runtime = path.resolve(
			__dirname,
			'../../_notes/tmp/edu-split-preview'
		),
		browser = await chromium
			.launch( {
				headless: true,
				executablePath:
					process.env.BROWSER_EXECUTABLE ||
					'C:/Users/user/AppData/Local/ms-playwright/chromium_headless_shell-1223/chrome-headless-shell-win64/chrome-headless-shell.exe',
			} )
			.catch( async ( error ) => {
				await preview.close();
				throw error;
			} );
	let checks = 0;
	const errors = [];
	try {
		const p = await browser.newPage();
		p.on( 'pageerror', ( e ) => errors.push( e.message ) );
		for ( const width of [ 1280, 390 ] ) {
			await p.setViewportSize( { width, height: 844 } );
			for ( const query of [
				'activity=network-routing',
				'activity=missing-values',
				'activity=ai-classifier-lab',
				'game=cipher-vault',
				'game=dance-bot',
			] ) {
				await p.goto( base + '/?' + query + '&theme=dark&user=77' );
				await p.waitForTimeout( 150 );
				assert.equal(
					await p.evaluate(
						() =>
							getComputedStyle(
								document.querySelector(
									'[data-concept-lab],[data-edu-arcade]'
								)
							).color
					),
					'rgb(245, 245, 247)'
				);
				assert(
					await p.evaluate(
						() =>
							document.documentElement.scrollWidth <=
							innerWidth + 1
					)
				);
				checks += 2;
				if ( query.startsWith( 'game=' ) ) {
					await p.waitForFunction( () => {
						const game =
							document.querySelector(
								'[data-edu-arcade]'
							)?.__Arcade;
						return game && ! game.pending;
					} );
					await p.locator( '[data-ea=start]' ).click();
					await p
						.waitForFunction(
							() =>
								document.querySelector( '[data-edu-arcade]' )
									.__Arcade.state?.status === 'playing'
						)
						.catch( async ( error ) => {
							console.error(
								'Actual arcade start state',
								query,
								await p
									.locator( '[data-edu-arcade]' )
									.evaluate( ( root ) => ( {
										state: root.__Arcade?.state,
										message:
											root.querySelector(
												'[data-ea-status]'
											)?.textContent,
										text: root.innerText.slice( 0, 1600 ),
									} ) )
							);
							throw error;
						} );
					if ( query.includes( 'cipher' ) ) {
						await p.locator( '[data-vault-id="0"]' ).click();
						await p.waitForSelector( '[data-vault-answer]' );
					}
					const size = await p
						.locator( '.eg-focus-area' )
						.evaluate( ( e ) => ( {
							x: e.scrollWidth - e.clientWidth,
							y: e.scrollHeight - e.clientHeight,
							overflowY: getComputedStyle( e ).overflowY,
						} ) );
					assert(
						size.x <= 1 &&
							( size.y <= 1 ||
								[ 'auto', 'scroll' ].includes(
									size.overflowY
								) ),
						JSON.stringify( { width, query, size } )
					);
					if ( size.y > 1 ) {
						const area = p.locator( '.eg-focus-area' ),
							cipher = query.includes( 'cipher' ),
							first = p
								.locator(
									cipher
										? '[data-vault-id="0"]'
										: '[data-dance-add]'
								)
								.first(),
							last = p.locator(
								cipher ? '[data-vault-answer]' : '[data-ea=run]'
							);
						await first.focus();
						await p.keyboard.press( 'PageUp' );
						await p.waitForFunction(
							() =>
								document.querySelector( '.eg-focus-area' )
									.scrollTop === 0
						);
						await p.keyboard.press( 'PageDown' );
						await p.waitForFunction(
							() =>
								document.querySelector( '.eg-focus-area' )
									.scrollTop > 0
						);
						for ( let tab = 0; tab < 48; tab++ ) {
							if (
								await last.evaluate(
									( element ) =>
										element ===
										element.ownerDocument.activeElement
								)
							) {
								break;
							}
							await p.keyboard.press( 'Tab' );
						}
						assert(
							await last.evaluate(
								( element ) =>
									element ===
									element.ownerDocument.activeElement
							)
						);
						const frame = await area.boundingBox(),
							control = await last.boundingBox();
						assert(
							control.x >= frame.x - 1 &&
								control.x + control.width <=
									frame.x + frame.width + 1 &&
								control.y >= frame.y - 1 &&
								control.y + control.height <=
									frame.y + frame.height + 1,
							JSON.stringify( { width, query, frame, control } )
						);
						checks += 2;
					}
					checks++;
				}
				await p.screenshot( {
					path: path.join(
						runtime,
						'dark-' + query.split( '=' )[ 1 ] + '-' + width + '.png'
					),
					fullPage: true,
				} );
				if ( query.startsWith( 'game=' ) ) {
					await p.locator( '[data-ea=stop]' ).click();
					await p.waitForFunction(
						() =>
							! document.querySelector( '[data-edu-arcade]' )
								.__Arcade.pending
					);
				}
			}
		}
		await p.goto( base + '/?activity=network-routing' );
		await p.waitForTimeout( 200 );
		const icons = await p
			.locator( '.cl-toolbar > button svg' )
			.evaluateAll( ( nodes ) =>
				nodes.map( ( n ) => n.getBBox().width )
			);
		assert.equal( icons.length, 3 );
		assert(
			icons.every( ( w ) => w > 0 ),
			'toolbar icons are visible ' + JSON.stringify( icons )
		);
		checks++;
		const menu = p.getByRole( 'button', {
			name: '체험 메뉴',
			exact: true,
		} );
		await menu.focus();
		await p.keyboard.press( 'Enter' );
		await p.locator( '.cl-more-menu:popover-open' ).waitFor();
		await p.waitForFunction(
			() =>
				document
					.querySelector( '[popovertarget]' )
					?.getAttribute( 'aria-expanded' ) === 'true'
		);
		assert.equal( await menu.getAttribute( 'aria-expanded' ), 'true' );
		const menuIcons = await p
			.locator( '.cl-more-menu:popover-open button svg' )
			.evaluateAll( ( nodes ) =>
				nodes.map( ( n ) => n.getBBox().width )
			);
		assert.equal( menuIcons.length, 3 );
		assert(
			menuIcons.every( ( w ) => w > 0 ),
			'open menu icons are visible ' + JSON.stringify( menuIcons )
		);
		for ( const name of [
			'실험 초기화',
			'경로 비교와 확정 내역',
			'개념과 가정',
		] ) {
			assert(
				await p.getByRole( 'button', { name, exact: true } ).isVisible()
			);
		}
		await p.keyboard.press( 'Escape' );
		await p.waitForFunction(
			() => ! document.querySelector( '.cl-more-menu:popover-open' )
		);
		assert(
			await menu.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			)
		);
		checks += 3;
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: ' +
				checks +
				' dark/mobile active-board and icon rendering checks.'
		);
	} finally {
		await browser.close();
		await preview.close();
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
