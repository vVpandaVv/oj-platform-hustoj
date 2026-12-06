const assert = require( 'node:assert/strict' ),
	path = require( 'node:path' ),
	fs = require( 'node:fs' );
const { playwright, startPreview } = require( './preview-support.cjs' );
const { chromium } = playwright();
const out = path.resolve( __dirname, '../../_notes/tmp/edu-game-upgrades' );
fs.mkdirSync( out, {
	recursive: true,
} );
( async () => {
	const preview = await startPreview( {
			split: false,
		} ),
		base = preview.legacy;
	const browser = await chromium
			.launch( {
				headless: true,
				executablePath: process.env.BROWSER_EXECUTABLE,
			} )
			.catch( async ( error ) => {
				await preview.close();
				throw error;
			} ),
		page = await browser.newPage( {
			viewport: {
				width: 1280,
				height: 900,
			},
		} ),
		errors = [];
	let checks = 0;
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	page.setDefaultTimeout( 15000 );
	try {
		for ( const width of [ 1280, 390 ] ) {
			await page.setViewportSize( {
				width,
				height: 900,
			} );
			await page.goto( base + '/?game=device-matching' );
			await page.waitForSelector( '.oj-device-card' );
			await page.waitForTimeout( 120 );
			const geometry = () =>
				page.locator( '.oj-device-deck' ).evaluate( ( e ) => ( {
					columns:
						getComputedStyle( e ).gridTemplateColumns.split( ' ' )
							.length,
					count: e.children.length,
					height: e.firstElementChild.getBoundingClientRect().height,
					width: e.firstElementChild.getBoundingClientRect().width,
					cls: e.firstElementChild.className,
					rows: getComputedStyle( e ).getPropertyValue(
						'--eg-card-rows'
					),
				} ) );
			const before = await geometry();
			assert.equal( before.count, 12 );
			assert( before.columns >= 3 );
			await page.screenshot( {
				path: path.join( out, `cards-ready-${ width }.png` ),
			} );
			await page.locator( '[data-action=start]' ).click();
			await page.waitForTimeout( 150 );
			const after = await geometry();
			assert.equal( after.columns, before.columns );
			assert(
				Math.abs( after.height - before.height ) < 2,
				JSON.stringify( { width, before, after } )
			);
			assert( Math.abs( after.width - before.width ) < 2 );
			assert.equal(
				await page.locator( '.eg-focus-dialog[open]' ).count(),
				0
			);
			checks += 5;
			const imageId = await page
				.locator( '[data-device-matching]' )
				.evaluate(
					( r ) =>
						r.__DeviceMatching.state.cards.find(
							( c ) => c.type === 'image'
						).id
				);
			await page.locator( `[data-card-id="${ imageId }"]` ).click();
			await page
				.locator( '.oj-device-photo-wrap img' )
				.evaluate( ( i ) => i.decode() );
			await page.screenshot( {
				path: path.join( out, `cards-playing-${ width }.png` ),
			} );
			checks++;
			if ( width === 1280 ) {
				const photos = await page
					.locator( '[data-device-matching]' )
					.evaluate( ( r ) =>
						r.__DeviceMatching.rules.devices
							.filter(
								( d ) =>
									d.image.includes( '-modern.webp' ) ||
									d.generated
							)
							.map( ( d ) => d.image )
					);
				assert.equal( photos.length, 13 );
				for ( const src of photos ) {
					const ok = await page.evaluate( async ( srcLocal ) => {
						const i = new Image();
						i.src = srcLocal;
						await i.decode();
						return (
							i.naturalWidth > 100 &&
							i.naturalWidth <= 640 &&
							i.naturalHeight <= 480
						);
					}, src );
					assert( ok );
				}
				checks += photos.length + 1;
			}
			await page.locator( '[data-device-matching]' ).evaluate( ( r ) => {
				const g = r.__DeviceMatching,
					ids = [ 'hdmi-cable', 'ethernet-cable' ];
				g.state.cards = g.state.cards.map( ( c, i ) =>
					i < 2
						? {
								...c,
								id: 'connector-' + i,
								type: 'image',
								faceUp: true,
								device: g.rules.devices.find(
									( d ) => d.id === ids[ i ]
								),
							}
						: {
								...c,
								faceUp: false,
							}
				);
				g.state.openedIds = [];
				g.renderDeck();
			} );
			await page.waitForTimeout( 400 );
			for ( const id of [ 'hdmi-cable', 'ethernet-cable' ] ) {
				const img = page.locator(
					`.oj-device-photo-wrap img[src*="${ id }-modern.webp"]`
				);
				await img.evaluate( ( i ) => i.decode() );
				assert(
					await img.evaluate(
						( i ) =>
							getComputedStyle( i ).objectFit === 'contain' &&
							i.getBoundingClientRect().width > 50 &&
							i.getBoundingClientRect().height > 50
					)
				);
				checks++;
			}
			await page.screenshot( {
				path: path.join( out, `cable-connectors-${ width }.png` ),
			} );
			await page.goto( base + '/?game=binary-arcade' );
			await page.waitForSelector( '.oj-binary-lanes' );
			await page.waitForTimeout( 120 );
			const beforeBinary = await page
				.locator( '.oj-binary-board' )
				.boundingBox();
			await page.screenshot( {
				path: path.join( out, `binary-ready-${ width }.png` ),
			} );
			await page.locator( '[data-action=start]' ).first().click();
			await page.waitForTimeout( 120 );
			const afterBinary = await page
				.locator( '.oj-binary-board' )
				.boundingBox();
			assert( Math.abs( beforeBinary.height - afterBinary.height ) < 2 );
			assert( Math.abs( beforeBinary.width - afterBinary.width ) < 2 );
			assert.equal(
				await page.locator( '.eg-focus-dialog[open]' ).count(),
				0
			);
			checks += 3;
			const levels = await page
				.locator( '[data-binary-arcade]' )
				.evaluate( ( r ) =>
					[ 1, 4, 8, 12, 16 ].map( ( n ) =>
						r.__BinaryArcade.getLevelSettings( n )
					)
				);
			assert(
				levels[ 4 ].lines > levels[ 2 ].lines &&
					levels[ 0 ].valueBits < levels[ 1 ].valueBits &&
					levels.every( ( x ) => x.spawnMs >= 1800 )
			);
			checks++;
			await page.screenshot( {
				path: path.join( out, `binary-playing-${ width }.png` ),
			} );
		}
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.goto( base + '/?game=code-typing' );
		await page.waitForSelector( '[data-typing-keyboard-toggle]' );
		assert( await page.locator( '[data-field=keyboard]' ).isVisible() );
		assert.equal(
			await page
				.locator( '[data-field=keyboard]' )
				.evaluate( ( e ) => !! e.closest( 'dialog' ) ),
			false
		);
		checks += 2;
		await page.locator( '[data-mode=assessment]' ).click();
		for ( const level of [ 'beginner', 'intermediate', 'advanced' ] ) {
			if (
				! ( await page
					.locator( '[data-field=assessment-level]' )
					.isVisible() )
			) {
				await page
					.locator( '[data-typing-configuration] > summary' )
					.click();
			}
			await page
				.locator( '[data-field=assessment-level]' )
				.selectOption( level );
			const sample = await page
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => r.__CodeTyping.currentSample() );
			assert.equal( sample.difficulty, level );
			await page.locator( '[data-action=start]' ).click();
			await page.keyboard.type( sample.content[ 0 ] );
			await page.waitForFunction(
				() =>
					!! document.querySelector( '[data-code-typing]' )
						.__CodeTyping.verified?.remote
			);
			const remote = await page
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => r.__CodeTyping.verified.remote );
			assert.equal( remote.challenge, 'tier-python-' + level );
			assert( remote.samples.length >= 2 );
			checks += 3;
			if ( level === 'beginner' ) {
				await page.screenshot( {
					path: path.join( out, 'typing-beginner.png' ),
				} );
				await page.locator( '[data-typing-keyboard-toggle]' ).uncheck();
				assert(
					await page.locator( '[data-field=keyboard]' ).isHidden()
				);
				await page.locator( '[data-typing-keyboard-toggle]' ).check();
				checks++;
			}
			if ( level === 'advanced' ) {
				await page.setViewportSize( {
					width: 390,
					height: 844,
				} );
				await page.waitForTimeout( 150 );
				assert(
					await page
						.locator( '[data-field=keyboard]' )
						.evaluate(
							( e ) =>
								e.getBoundingClientRect().bottom <= innerHeight
						),
					JSON.stringify(
						await page
							.locator( '.eg-focus-area' )
							.evaluate( ( area ) => ( {
								area: [ area.clientHeight, area.scrollHeight ],
								children: [
									...area.querySelectorAll(
										'.edu-game,.oj-typing-stream,.oj-typing-stats,.oj-typing-configuration,.oj-typing-keyboard-dock,[data-field=keyboard]'
									),
								].map( ( node ) => ( {
									cls: node.className,
									rect: node.getBoundingClientRect().toJSON(),
									available: getComputedStyle(
										node
									).getPropertyValue(
										'--eg-typing-available'
									),
								} ) ),
							} ) )
					)
				);
				await page.screenshot( {
					path: path.join( out, 'typing-active-mobile.png' ),
				} );
				await page.setViewportSize( {
					width: 1280,
					height: 900,
				} );
				checks++;
			}
			await fetch( base + '/_typing-expire?token=' + remote.token );
			await page
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => r.__CodeTyping.verified.finish() );
			await page.waitForFunction(
				() =>
					document.querySelector( '[data-code-typing]' ).__CodeTyping
						.state.status === 'finished'
			);
		}
		if (
			! ( await page
				.locator( '[data-field=assessment-level]' )
				.isVisible() )
		) {
			await page
				.locator( '[data-typing-configuration] > summary' )
				.click();
		}
		await page
			.locator( '[data-field=assessment-level]' )
			.selectOption( 'custom' );
		assert(
			await page
				.locator(
					'[data-field=sample] option[value=py-assessment-report]'
				)
				.count()
		);
		checks++;
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.screenshot( {
			path: path.join( out, 'typing-mobile.png' ),
		} );
		assert(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			)
		);
		assert(
			await page
				.locator( '[data-field=keyboard]' )
				.evaluate( ( e ) => e.scrollWidth <= e.clientWidth + 1 )
		);
		checks += 2;
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: ' +
				checks +
				' consistent ready/play layout, modern photos, binary progression and typing difficulty/docked-keyboard browser checks.'
		);
	} catch ( error ) {
		console.error(
			await page
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => ( {
					state: r.__CodeTyping.state,
					level: r.__CodeTyping.assessmentLevel,
					feedback: r.querySelector( '[data-field=feedback]' )
						?.textContent,
					remote: r.__CodeTyping.verified?.remote,
				} ) )
				.catch( () => ( {
					url: page.url(),
				} ) )
		);
		await page.screenshot( {
			path: path.join( out, 'failure.png' ),
		} );
		throw error;
	} finally {
		await browser.close();
		await preview.close();
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
