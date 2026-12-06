const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	assert = require( 'node:assert/strict' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH );
const runtime = path.resolve( __dirname, '../../_notes/tmp/edu-split-preview' ),
	base =
		process.env.PREVIEW_URL ||
		fs.readFileSync( path.join( runtime, 'url.txt' ), 'utf8' ).trim();
const output =
	process.env.DANCE_TEST_OUTPUT ||
	path.resolve( __dirname, '../../_notes/tmp/edu-dance-editor' );
fs.mkdirSync( output, {
	recursive: true,
} );
( async () => {
	const browser = await chromium.launch( {
		headless: true,
		executablePath: process.env.BROWSER_EXECUTABLE,
	} );
	let checks = 0;
	const errors = [],
		sizes = [];
	const check = ( v, label ) => {
		assert( v, label );
		checks++;
	};
	try {
		for ( const viewport of [
			{
				width: 1280,
				height: 720,
			},
			{
				width: 834,
				height: 1112,
			},
			{
				width: 390,
				height: 844,
			},
		] ) {
			for ( const theme of [ 'light', 'dark' ] ) {
				const page = await browser.newPage( {
					viewport,
				} );
				page.on( 'pageerror', ( e ) => errors.push( e.message ) );
				let requests = 0;
				page.on( 'request', ( r ) => {
					if ( r.url().includes( '/arcade/dance-bot/' ) ) {
						requests++;
					}
				} );
				await page.goto(
					base + '/?game=dance-bot&theme=' + theme + '&user=777'
				);
				await page.locator( '[data-ea=practice]' ).click();
				const commands = ( i = 0 ) =>
					page
						.locator(
							'[data-dance-row="' + i + '"] [data-dance-remove]'
						)
						.evaluateAll( ( nodes ) =>
							nodes.map( ( n ) => n.title ).join( ',' )
						);
				await page.keyboard.press( '1' );
				await page.keyboard.press( '2' );
				await page.keyboard.press( '3' );
				await page.keyboard.down( '4' );
				await page.keyboard.down( '4' );
				await page.keyboard.up( '4' );
				await page.keyboard.press( 'Shift+1' );
				check(
					( await commands() ) === '왼쪽,오른쪽,점프,불빛',
					'keyboard works immediately and ignores held or modified keys: ' +
						( await commands() )
				);
				check(
					await page
						.locator( '[data-dance-select-block="0"]' )
						.evaluate(
							( el ) =>
								el ===
								document.documentElement.ownerDocument
									.activeElement
						),
					'keyboard keeps focus on the edited row'
				);
				check(
					await page
						.locator( '.ea-dance-moves kbd' )
						.allTextContents()
						.then( ( keys ) => keys.join( '' ) === '1234' ),
					'buttons show all four shortcuts'
				);
				await page.locator( '[data-ea=practice]' ).click();
				await page
					.getByRole( 'button', {
						name: '집중 화면',
						exact: true,
					} )
					.click();
				for ( let i = 0; i < 4; i++ ) {
					if ( i ) {
						await page
							.getByRole( 'button', {
								name: '묶음 추가',
								exact: true,
							} )
							.click();
					}
					if ( i % 2 ) {
						await page
							.locator( '[data-dance-repeat="' + i + '"]' )
							.fill( '2' );
					}
					await page.locator( '[data-dance-add=left]' ).click();
					await page.keyboard.press( '3' );
				}
				check(
					( await page.locator( '[data-dance-row]' ).count() ) === 4,
					'four visible rows'
				);
				check(
					( await page.locator( '[data-dance-remove]' ).count() ) ===
						8,
					'all groups show actual commands'
				);
				check(
					await page
						.locator( '[data-dance-row]' )
						.evaluateAll( ( rows ) =>
							rows.every( ( row ) => {
								const r = row.getBoundingClientRect(),
									l =
										row.parentElement.getBoundingClientRect();
								return (
									r.top >= l.top - 1 &&
									r.bottom <= l.bottom + 1
								);
							} )
						),
					'first four groups simultaneously visible'
				);
				await page.locator( '[data-dance-remove="1:0"]' ).click();
				check(
					( await page.locator( '[data-dance-remove]' ).count() ) ===
						8 &&
						( await page
							.locator( '[data-dance-row="1"]' )
							.getAttribute( 'data-selected' ) ) === 'true',
					'inactive step selects row without deleting'
				);
				await page.locator( '[data-dance-select-block="0"]' ).click();
				const input = page.locator( '[data-dance-repeat="0"]' );
				await input.fill( '3' );
				check(
					await input.evaluate(
						( el ) =>
							document.documentElement.ownerDocument
								.activeElement === el
					),
					'repeat retains keyboard focus'
				);
				check(
					( await page
						.locator( '[data-dance-row="0"]' )
						.getAttribute( 'data-repeat' ) ) === '3',
					'row repeat updates without blur'
				);
				await input.press( 'ArrowUp' );
				check(
					( await input.inputValue() ) === '4',
					'native spinner remains usable'
				);
				await input.fill( '' );
				await input.press( '3' );
				await input.press( 'Tab' );
				check(
					( await commands() ) === '왼쪽,점프',
					'typing a repeat never adds a move'
				);
				check(
					( await page.evaluate(
						() =>
							document.querySelector( '[data-edu-arcade]' )
								.__Arcade.program[ 0 ].repeat
					) ) === 3,
					'cleared repeat can be retyped'
				);
				await page.locator( '[data-dance-select-block="1"]' ).focus();
				await page.keyboard.press( 'ArrowDown' );
				check(
					await page
						.locator( '[data-dance-select-block="2"]' )
						.evaluate(
							( el ) =>
								el ===
									document.documentElement.ownerDocument
										.activeElement &&
								el.getAttribute( 'aria-pressed' ) === 'true'
						),
					'arrow keys select and focus group'
				);
				await page.keyboard.press( '4' );
				check(
					( await commands( 2 ) ) === '왼쪽,점프,불빛' &&
						( await commands( 1 ) ) === '왼쪽,점프',
					'shortcut goes only to the navigated row'
				);
				await page.locator( '[data-dance-remove="2:2"]' ).click();
				const measure = () =>
					page.evaluate( () => {
						const area = document.querySelector( '.eg-focus-area' ),
							run = document.querySelector( '[data-ea=run]' ),
							inputLocal = document.querySelector(
								'[data-dance-repeat]'
							),
							rect = area.getBoundingClientRect();
						return {
							x: area.scrollWidth - area.clientWidth,
							y: area.scrollHeight - area.clientHeight,
							run:
								run.getBoundingClientRect().bottom <=
								rect.bottom,
							input:
								inputLocal.getBoundingClientRect().bottom <=
								rect.bottom,
						};
					} );
				let size = await measure();
				sizes.push( {
					viewport,
					theme,
					groups: 4,
					...size,
				} );
				check(
					size.x <= 1 && size.y <= 1 && size.run && size.input,
					'four groups fit ' +
						JSON.stringify( {
							viewport,
							theme,
							size,
						} )
				);
				check(
					await page.evaluate( () => {
						const tools = document
								.querySelector( '.eg-tools' )
								.getBoundingClientRect(),
							metrics = document
								.querySelector( '.ea-metrics' )
								.getBoundingClientRect();
						return tools.bottom <= metrics.top;
					} ),
					'toolbar does not overlap score'
				);
				await page.screenshot( {
					path: path.join(
						output,
						`dance-${ viewport.width }-${ theme }-4.png`
					),
				} );
				const played = [];
				await page.exposeFunction( 'noteBeat', ( value ) =>
					played.push( value )
				);
				await page.evaluate( () => {
					const game =
							document.querySelector(
								'[data-edu-arcade]'
							).__Arcade,
						original = game.updateDancePlayback;
					game.updateDancePlayback = function () {
						original.call( this );
						if ( this.playhead ) {
							window.noteBeat( {
								...this.playhead,
							} );
						}
					};
				} );
				await page.locator( '[data-ea=run]' ).click();
				await page.waitForFunction(
					() =>
						! document.querySelector( '[data-edu-arcade]' ).__Arcade
							.running
				);
				check(
					played.some(
						( p ) => p.block === 0 && p.iteration === 2
					) &&
						played.some(
							( p ) => p.block === 3 && p.iteration === 1
						),
					'playback follows group repeats'
				);
				check(
					await page.locator( '[data-ea=run]' ).isEnabled(),
					'editor unlocks after playback'
				);
				for ( let i = 4; i < 12; i++ ) {
					await page.locator( '[data-ea=add-block]' ).click();
				}
				check(
					await page.locator( '[data-ea=add-block]' ).isDisabled(),
					'twelve group limit'
				);
				size = await measure();
				sizes.push( {
					viewport,
					theme,
					groups: 12,
					...size,
				} );
				check(
					size.x <= 1 && size.y <= 1 && size.run && size.input,
					'twelve group tabs fit ' +
						JSON.stringify( {
							viewport,
							theme,
							size,
						} )
				);
				check(
					await page
						.locator( '.ea-dance-score' )
						.evaluate( ( el ) =>
							el.scrollHeight > el.clientHeight
								? el.scrollTop > 0
								: true
						),
					'added row is revealed within list'
				);
				check(
					requests === 0,
					'all free editing and playback stays local'
				);
				await page.close();
			}
		}
		const page = await browser.newPage( {
			viewport: {
				width: 1280,
				height: 800,
			},
		} );
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto( base + '/?game=dance-bot&user=778' );
		await page.locator( '[data-ea=start]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' ).__Arcade.state
					?.status === 'playing' &&
				! document.querySelector( '[data-edu-arcade]' ).__Arcade.pending
		);
		check(
			await page.locator( '[data-dance-add=left]' ).isEnabled(),
			'official start enables editor'
		);
		await page.waitForSelector( '.eg-focus-dialog[open]' );
		await page.keyboard.press( '2' );
		check(
			( await page
				.locator( '[data-dance-remove="0:0"]' )
				.getAttribute( 'title' ) ) === '오른쪽',
			'official start accepts immediate keyboard input in focus mode'
		);
		await page.locator( '[data-dance-remove="0:0"]' ).click();
		const groups = await page.evaluate( () => {
			const target =
					document.querySelector( '[data-edu-arcade]' ).__Arcade.state
						.target,
				out = [];
			for ( let i = 0; i < target.length; ) {
				let group = null;
				for ( let n = 1; n <= 6 && i + n * 2 <= target.length; n++ ) {
					const commands = target.slice( i, i + n );
					let repeat = 1;
					while (
						repeat < 8 &&
						i + ( repeat + 1 ) * n <= target.length &&
						commands.every(
							( m, j ) => target[ i + repeat * n + j ] === m
						)
					) {
						repeat++;
					}
					if ( repeat > 1 ) {
						group = {
							commands,
							repeat,
						};
						break;
					}
				}
				if ( ! group ) {
					group = {
						commands: [ target[ i ] ],
						repeat: 1,
					};
				}
				out.push( group );
				i += group.commands.length * group.repeat;
			}
			return out;
		} );
		check(
			groups.length <= 12 && groups.some( ( g ) => g.repeat > 1 ),
			'official mixed target includes actual repeats'
		);
		for ( let i = 0; i < groups.length; i++ ) {
			const group = groups[ i ];
			if ( i ) {
				await page.locator( '[data-ea=add-block]' ).click();
			}
			await page
				.locator( '[data-dance-repeat="' + i + '"]' )
				.fill( String( group.repeat ) );
			for ( const command of group.commands ) {
				await page
					.locator( '[data-dance-add=' + command + ']' )
					.click();
			}
		}
		await page.locator( '[data-ea=run]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' ).__Arcade.state
					?.awaitingNext,
			{},
			{
				timeout: 30000,
			}
		);
		check(
			await page.evaluate(
				() =>
					document.querySelector( '[data-edu-arcade]' ).__Arcade.state
						.lastResult.correct
			),
			'server validates actual repeated composition'
		);
		check(
			( await page.locator( '.ea-dance-result' ).textContent() ).includes(
				'명령 절약'
			),
			'score breakdown retained'
		);
		await page.locator( '[data-dance-select-block="0"]' ).click();
		check(
			await page.locator( '[data-dance-repeat="0"]' ).isDisabled(),
			'result allows group review without editing'
		);
		await page.locator( '[data-ea=next]' ).click();
		await page.waitForFunction(
			() =>
				! document.querySelector( '[data-edu-arcade]' ).__Arcade.pending
		);
		check(
			( await page.locator( '[data-dance-add=jump]' ).isEnabled() ) &&
				( await page.locator( '[data-dance-row]' ).count() ) === 1,
			'next round resets one editable group'
		);
		await page.locator( '[data-ea=stop]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' ).__Arcade.state
					.status === 'stopped'
		);
		await page.goto( base + '/?game=cipher-vault&user=779' );
		await page.locator( '[data-ea=start]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' ).__Arcade.state
					?.status === 'playing'
		);
		check(
			( await page.locator( '[data-vault-id]' ).count() ) === 24,
			'shared renderer preserves vault board'
		);
		await page.locator( '[data-ea=stop]' ).click();
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.goto( base + '/?game=dance-bot&theme=dark&user=780' );
		await page.locator( '[data-ea=start]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' ).__Arcade.state
					?.status === 'playing' &&
				! document.querySelector( '[data-edu-arcade]' ).__Arcade.pending
		);
		for ( let i = 0; i < 4; i++ ) {
			if ( i ) {
				await page.locator( '[data-ea=add-block]' ).click();
			}
			await page.locator( '[data-dance-add=left]' ).click();
			await page.locator( '[data-dance-add=jump]' ).click();
		}
		const officialSize = await page
			.locator( '.eg-focus-area' )
			.evaluate( ( el ) => ( {
				x: el.scrollWidth - el.clientWidth,
				y: el.scrollHeight - el.clientHeight,
			} ) );
		check(
			officialSize.x <= 1 && officialSize.y <= 1,
			'official target and four groups fit on phone ' +
				JSON.stringify( officialSize )
		);
		await page.screenshot( {
			path: path.join( output, 'dance-official-390-dark-4.png' ),
		} );
		await page.locator( '[data-ea=stop]' ).click();
		await page.waitForFunction(
			() =>
				! document.querySelector( '[data-edu-arcade]' ).__Arcade.pending
		);
		check(
			errors.length === 0,
			'no browser runtime errors ' + errors.join( '\n' )
		);
		fs.writeFileSync(
			path.join( output, 'result.json' ),
			JSON.stringify(
				{
					checks,
					sizes,
					officialSize,
					errors,
				},
				null,
				2
			)
		);
		console.log( 'PASS: ' + checks + ' dance editor browser checks.' );
	} finally {
		await browser.close();
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
