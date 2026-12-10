/* RHYTHM_URL is the local PHP browser-play fixture. */
const assert = require( 'node:assert/strict' ),
	fs = require( 'node:fs' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH || 'playwright' );
const src = fs.readFileSync(
	require.resolve( '../assets/typing/rhythm.js' ),
	'utf8'
);
const { tracks, rows, songChart, rowChart, shiftedJamo, legend, Round } =
	new Function(
		'window',
		src.replace(
			/window\.EduTypingRhythm\s*=\s*\{\s*mount,?\s*\}/,
			'window.EduTypingRhythm={tracks,rows,songChart,rowChart,shiftedJamo,legend,Round}'
		) + ';return window.EduTypingRhythm;'
	)( {} );
function chartOf( id ) {
	return require( '../assets/typing/tracks/' + id + '.json' );
}
assert.equal( tracks.length, 7 );
for ( const track of tracks ) {
	const c = chartOf( track.id ),
		unit = 15000 / c.bpm;
	assert.equal( track.bpm, c.bpm );
	assert( c.previewMs + 8000 < c.durationMs );
	assert(
		c.levels.easy.length < c.levels.normal.length &&
			c.levels.normal.length < c.levels.expert.length
	);
	for ( const level of [ 'easy', 'normal', 'expert' ] ) {
		const raw = songChart(
			{
				chart: c,
			},
			level,
			unit
		);
		for ( let mask = 1; mask < 16; mask++ ) {
			const selected = Object.keys( rows ).filter(
					// Enumerate all 15 nonempty keyboard-row bitmasks in the actual rhythm-chart regression.
					// eslint-disable-next-line no-bitwise
					( r, i ) => mask & ( 1 << i )
				),
				{ notes, sections } = rowChart(
					raw,
					selected,
					unit,
					level,
					true
				);
			const english = rowChart( raw, selected, unit, level );
			assert.deepEqual(
				notes.map( ( n ) => n.key ),
				english.notes.map( ( n ) => n.key )
			);
			const chords = new Map();
			for ( const row of selected ) {
				const frequencies = [ ...rows[ row ] ].map(
					( key ) => notes.filter( ( n ) => n.key === key ).length
				);
				assert(
					Math.max( ...frequencies ) - Math.min( ...frequencies ) <= 1
				);
			}
			for ( const key of Object.keys( shiftedJamo ) ) {
				const same = notes.filter( ( n ) => n.key === key );
				assert(
					Math.abs(
						same.length - 2 * same.filter( ( n ) => n.shift ).length
					) <= 1
				);
				for ( const n of same ) {
					if ( chords.has( n.tick ) ) {
						assert.equal( n.shift, chords.get( n.tick ) );
					}
					chords.set( n.tick, n.shift );
				}
			}
			const round = new Round( notes, unit, () => {} ),
				actions = [];
			for ( const n of notes ) {
				assert.equal(
					n.key,
					rows[ sections[ n.section ].row ][ n.lane ]
				);
				actions.push( [ n.tick * unit, 'down', n.key, !! n.shift ] );
				if ( n.hold ) {
					actions.push( [ ( n.tick + n.hold ) * unit, 'up', n.key ] );
				}
			}
			for ( const [ ms, op, key, modifier ] of actions.sort(
				( a, b ) => a[ 0 ] - b[ 0 ]
			) ) {
				round[ op ]( key, ms, modifier );
			}
			assert.equal(
				round.total,
				1000000,
				track.id + ' ' + level + ' ' + selected
			);
		}
	}
}
for ( const [ err, w ] of [
	[ 0, 100 ],
	[ 25, 100 ],
	[ 26, 90 ],
	[ 55, 90 ],
	[ 56, 70 ],
	[ 90, 70 ],
	[ 91, 40 ],
	[ 145, 40 ],
	[ 146, 0 ],
] ) {
	for ( const sign of [ -1, 1 ] ) {
		const round = new Round(
			[
				{
					tick: 1,
					hold: 0,
					key: 'F',
				},
			],
			500,
			() => {}
		);
		round.down( 'F', 500 + err * sign );
		round.advance( 646 );
		assert.equal( round.total, w * 10000 );
	}
}
async function main() {
	const b = await chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	try {
		const page = await b.newPage(),
			errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		// Control only the recorded track's playback clock here. A separate test uses real audio time.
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
		const panel = page.locator( '.et-rhythm' ),
			r = ( k ) => panel.locator( '[data-r="' + k + '"]' );
		assert.deepEqual(
			await r( 'library' )
				.locator( '[data-song]' )
				.evaluateAll( ( els ) => els.map( ( e ) => e.dataset.song ) ),
			tracks.map( ( t ) => t.id )
		);
		for ( const t of tracks ) {
			await panel.locator( '[data-song="' + t.id + '"]' ).click();
			await r( 'deck' ).waitFor();
			assert.equal( await r( 'title' ).textContent(), t.title );
			await r( 'play' ).click();
			await page.waitForFunction(
				() =>
					document.querySelector( '.et-rhythm' ).dataset.state ===
					'playing'
			);
			await r( 'back' ).click();
		}
		const t = tracks[ 0 ],
			chart = chartOf( t.id ),
			unit = 15000 / chart.bpm,
			events = songChart( { chart }, 'easy', unit ),
			notes = rowChart( events, [ 'home' ], unit, 'easy' ).notes.map(
				( n ) => [ n.tick * unit, n.lane, n.hold * unit ]
			);
		await panel.locator( '[data-song="' + t.id + '"]' ).click();
		await r( 'deck' ).waitFor();
		await r( 'level' ).selectOption( 'easy', { force: true } );
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		const seek = async ( ms ) =>
			page.evaluate( async ( msLocal ) => {
				window.seekSong( msLocal );
				await new Promise( ( ok ) =>
					requestAnimationFrame( () => requestAnimationFrame( ok ) )
				);
			}, ms );
		const signAt = async ( n ) =>
			r( 'deck' ).evaluate( ( deck, key ) => {
				const line =
					deck.getBoundingClientRect().bottom -
					( deck.clientHeight *
						parseFloat(
							deck.style.getPropertyValue( '--strike' )
						) ) /
						100;
				const tile = deck.querySelector(
					'.et-r-lane[data-key="' + key + '"] .et-r-note'
				);
				return tile.getBoundingClientRect().bottom - line;
			}, rows.home[ n[ 1 ] ] );
		for ( const [ idx, offset, grade ] of [
			[ 0, 0, 'PERFECT' ],
			[ 1, -40, 'GREAT' ],
			[ 2, 70, 'GOOD' ],
			[ 3, 110, 'OK' ],
			[ 4, 160, 'MISS' ],
		] ) {
			const note = notes[ idx ];
			await seek( note[ 0 ] + offset );
			if ( grade !== 'MISS' ) {
				const displacement = await signAt( note );
				if ( offset < 0 ) {
					assert( displacement < 0 );
				} else if ( offset > 0 ) {
					assert( displacement > 0 );
				} else {
					assert( Math.abs( displacement ) < 3 );
				}
				await page.keyboard.down( 'Key' + rows.home[ note[ 1 ] ] );
			}
			assert.equal( await r( 'flashGrade' ).textContent(), grade );
			assert( await r( 'flash' ).isVisible() );
			assert.equal( await r( 'grade' ).textContent(), grade );
			if ( grade !== 'MISS' ) {
				if ( note[ 2 ] ) {
					await seek( note[ 0 ] + note[ 2 ] );
				}
				await page.keyboard.up( 'Key' + rows.home[ note[ 1 ] ] );
			}
		}
		await page.keyboard.press( 'ArrowRight' );
		assert.equal( await r( 'speedLabel' ).textContent(), '1.1×' );
		const held = notes.find( ( n ) => n[ 2 ] && n[ 0 ] > notes[ 4 ][ 0 ] );
		await seek( held[ 0 ] );
		await page.keyboard.down( 'Key' + rows.home[ held[ 1 ] ] );
		const score = await r( 'score' ).textContent();
		await seek( held[ 0 ] + held[ 2 ] );
		await page.keyboard.up( 'Key' + rows.home[ held[ 1 ] ] );
		assert.notEqual( await r( 'score' ).textContent(), score );
		await r( 'help' ).click();
		assert.equal( await panel.getAttribute( 'data-state' ), 'paused' );
		await page.waitForFunction(
			() => document.querySelector( '[data-r=diagram]' ).naturalWidth > 0
		);
		await page.setViewportSize( {
			width: 390,
			height: 680,
		} );
		assert(
			await r( 'dialog' ).evaluate(
				( e ) => e.open && e.scrollWidth <= e.clientWidth + 1
			)
		);
		if ( process.env.RHYTHM_HELP_SHOT ) {
			await r( 'dialog' ).screenshot( {
				path: process.env.RHYTHM_HELP_SHOT,
			} );
		}
		await page.keyboard.press( 'Escape' );
		assert( ! ( await r( 'dialog' ).isVisible() ) );
		assert(
			await r( 'play' ).evaluate(
				( e ) =>
					document.documentElement.ownerDocument.activeElement === e
			)
		);
		await r( 'play' ).click();
		await seek( chart.durationMs + 200 );
		assert.equal( await panel.getAttribute( 'data-state' ), 'done' );
		assert.notEqual( await r( 'best' ).textContent(), '0' );
		await r( 'rate' ).selectOption( '0.7', { force: true } );
		assert.equal( await r( 'best' ).textContent(), '0' );
		await r( 'rate' ).selectOption( '1', { force: true } );
		await r( 'alphabet' ).selectOption( 'ko', { force: true } );
		assert.equal( await r( 'best' ).textContent(), '0' );
		assert.equal( await r( 'layout' ).inputValue(), 'upper' );
		const caps = r( 'keyboard' ).locator( 'kbd' );
		assert.equal( await caps.count(), 10 );
		assert.deepEqual( await caps.locator( 'b' ).allTextContents(), [
			...'ㅂㅈㄷㄱㅅㅛㅕㅑㅐㅔ',
		] );
		const korean = rowChart(
			events,
			[ 'upper' ],
			unit,
			'easy',
			true
		).notes;
		const targets = new Set();
		for ( const key of Object.keys( shiftedJamo ) ) {
			for ( const shift of [ false, true ] ) {
				targets.add(
					korean.find( ( n ) => n.key === key && n.shift === shift )
				);
			}
		}
		const long = korean.find( ( n ) => n.shift && n.hold );
		assert( long );
		targets.add( long );
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		for ( const note of korean.filter( ( n ) => targets.has( n ) ) ) {
			await seek( note.tick * unit );
			const tile = r( 'deck' )
				.locator(
					'.et-r-note[data-key="' + note.key + '"][data-due="true"]'
				)
				.first();
			assert.equal(
				await tile.textContent(),
				( note.shift ? '⇧' : '' ) + legend( note.key, true, note.shift )
			);
			const prev = await r( 'score' ).textContent();
			// IME Process events and Latin key names must use the physical key and actual modifier.
			await r( 'board' ).evaluate( ( el, n ) => {
				for ( const type of [ 'keydown', 'keyup' ] ) {
					el.dispatchEvent(
						new KeyboardEvent( type, {
							code: 'Key' + n.key,
							key: 'Process',
							shiftKey: ! n.shift,
							bubbles: true,
						} )
					);
				}
			}, note );
			assert.equal( await r( 'score' ).textContent(), prev );
			if ( note.shift ) {
				await page.keyboard.down( 'Shift' );
			}
			await page.keyboard.down( 'Key' + note.key );
			const head = await r( 'score' ).textContent();
			assert.notEqual( head, prev );
			if ( note.shift ) {
				await page.keyboard.up( 'Shift' );
			}
			if ( note.hold ) {
				await seek( ( note.tick + note.hold ) * unit );
			}
			await page.keyboard.up( 'Key' + note.key );
			if ( note.hold ) {
				assert.notEqual( await r( 'score' ).textContent(), head );
			}
		}
		const last = Math.max(
			...[ ...targets ].map( ( n ) => n.tick + n.hold )
		);
		const pad = korean.find(
			( n ) => n.tick > last && n.shift && ! n.hold
		);
		await seek( pad.tick * unit );
		const padScore = await r( 'score' ).textContent();
		const padKey = r( 'keyboard' ).locator(
			'kbd[data-key="' + pad.key + '"]'
		);
		await padKey.click();
		assert.equal( await r( 'score' ).textContent(), padScore );
		await r( 'padShift' ).click();
		await padKey.click();
		assert.notEqual( await r( 'score' ).textContent(), padScore );
		assert.equal( await r( 'bestLabel' ).textContent(), '패드 최고' );
		await seek( chart.durationMs + 300 );
		const posted = [];
		await page.route( '**/games/typing-rhythm/scores', async ( route ) => {
			const data = route.request().postDataJSON();
			posted.push( data );
			const response = require( 'node:child_process' ).spawnSync(
				process.env.PHP_BINARY || 'D:/php/php.exe',
				[ require.resolve( './rhythm-score.php' ) ],
				{ input: JSON.stringify( data ), encoding: 'utf8' }
			);
			assert.equal( response.status, 0, response.stderr );
			await route.fulfill( { json: JSON.parse( response.stdout ) } );
		} );
		await page.route( '**/games/typing-rhythm/session', ( route ) =>
			route.fulfill( { json: { sessionToken: 'valid-token' } } )
		);
		await r( 'level' ).selectOption( 'normal', { force: true } );
		const first = rowChart(
			songChart( { chart }, 'normal', unit ),
			[ 'upper' ],
			unit,
			'normal',
			true
		).notes[ 0 ];
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		await seek( first.tick * unit );
		if ( first.shift ) {
			await page.keyboard.down( 'Shift' );
		}
		await page.keyboard.press( 'Key' + first.key );
		if ( first.shift ) {
			await page.keyboard.up( 'Shift' );
		}
		await seek( chart.durationMs + 300 );
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-r=result]' )
				.textContent.includes( '공식 순위 1위' )
		);
		assert.equal( posted.length, 1 );
		assert.equal( await r( 'finish' ).isVisible(), true );
		assert.equal(
			await r( 'finishScore' ).innerText(),
			await r( 'score' ).innerText()
		);
		assert.match(
			await r( 'finishStatus' ).innerText(),
			/공식 기록 저장 완료 · 1위/
		);
		await r( 'back' ).click();
		await r( 'back' ).click();
		assert.deepEqual( errors, [] );
		await page.close();
		await require( './typing-rhythm-recording.cjs' )( b );
		await require( './typing-rhythm-import.cjs' )( b );
		console.log(
			'PASS: 7 recordings, 21 charts x 15 row selections, all five on-board timing grades, strike geometry, hold, guide modal and separate scores.'
		);
	} finally {
		await b.close();
	}
}
main().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
