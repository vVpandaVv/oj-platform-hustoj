const assert = require( 'node:assert/strict' ),
	fs = require( 'node:fs' ),
	path = require( 'node:path' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH || 'playwright' );
const url = process.env.RHYTHM_URL;
const output = path.resolve( __dirname, '../../_notes/tmp/keybeat-text' );
fs.mkdirSync( output, { recursive: true } );
async function main() {
	const browser = await chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	try {
		const page = await browser.newPage( {
				viewport: { width: 1280, height: 800 },
			} ),
			errors = [],
			rankPosts = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		page.on( 'request', ( r ) => {
			if (
				r.method() === 'POST' &&
				/games\/typing-rhythm\/(session|scores)/.test( r.url() )
			) {
				rankPosts.push( r.url() );
			}
		} );
		await page.addInitScript( () => {
			Math.random = () => 0.999999;
			const native = Object.getOwnPropertyDescriptor(
					BaseAudioContext.prototype,
					'currentTime'
				).get,
				overrides = new WeakMap();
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
		await page.goto( url );
		const r = ( k ) => page.locator( '[data-r="' + k + '"]' );
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await r( 'board' ).waitFor();
		await r( 'alphabet' ).selectOption( 'ko', { force: true } );
		await r( 'mode' ).selectOption( 'words', { force: true } );
		await r( 'pattern' ).selectOption( 'layered', { force: true } );
		const firstWord = ( await r( 'fullText' ).textContent() ).split(
			' '
		)[ 0 ];
		assert.equal( await r( 'word' ).innerText(), firstWord );
		assert.equal(
			( await r( 'units' ).innerText() ).replace( /\s/g, '' ),
			await page.evaluate(
				( word ) =>
					window.EduKeybeatText.tokenize( word + ' ' )
						.map( ( token ) => token.glyph )
						.join( '' ),
				firstWord
			)
		);
		await r( 'passageView' ).click();
		assert(
			( await r( 'fullText' ).innerText() ).split( ' ' ).length >= 330
		);
		await r( 'passageDialog' )
			.getByRole( 'button', { name: '닫기' } )
			.click();
		const data = JSON.parse(
			fs.readFileSync(
				path.join(
					__dirname,
					'../assets/typing/tracks/one-more-stop.json'
				),
				'utf8'
			)
		);
		const unit = 15000 / data.bpm;
		const planFor = async ( language, mode, index = 0 ) =>
			page.evaluate(
				( args ) => {
					const e = window.EduKeybeatText;
					return e.chart(
						{
							chart: args.data,
							duration: args.data.durationMs / 1000,
						},
						'normal',
						args.unit,
						document.querySelector( '[data-r="fullText"]' )
							.textContent,
						'layered',
						args.mode !== 'long'
					);
				},
				{ data, unit, language, mode, index }
			);
		const seek = async ( ms ) =>
			page.evaluate( async ( value ) => {
				window.seekSong( value );
				await new Promise( ( ok ) =>
					requestAnimationFrame( () => requestAnimationFrame( ok ) )
				);
			}, ms );
		const play = async () => {
			await r( 'play' ).click();
			await page.waitForFunction(
				() =>
					document.querySelector( '.et-rhythm' ).dataset.state ===
					'playing'
			);
		};
		const perform = async ( plan, length ) => {
			const events = [];
			for ( const n of plan.notes.slice( 0, length ) ) {
				events.push(
					{ ms: n.tick * unit, type: 'keydown', n },
					{
						ms: ( n.tick + n.hold ) * unit + ( n.hold ? 0 : 18 ),
						type: 'keyup',
						n,
					}
				);
			}
			events.sort(
				( a, b ) => a.ms - b.ms || ( a.type === 'keyup' ? -1 : 1 )
			);
			for ( const event of events ) {
				await seek( event.ms );
				await r( 'board' ).evaluate( ( el, input ) => {
					const n = input.n,
						codes = {
							'.': 'Period',
							',': 'Comma',
							'/': 'Slash',
							';': 'Semicolon',
							"'": 'Quote',
							'-': 'Minus',
							' ': 'Space',
						};
					const code =
						codes[ n.key ] ||
						( /^[0-9]$/.test( n.key )
							? 'Digit' + n.key
							: 'Key' + n.key );
					el.dispatchEvent(
						new KeyboardEvent( input.type, {
							code,
							key: 'Process',
							shiftKey: !! n.shift,
							bubbles: true,
							cancelable: true,
						} )
					);
				}, event );
			}
		};
		const korean = await planFor( 'ko', 'words' );
		await play();
		await seek( korean.notes[ 0 ].tick * unit );
		await page.keyboard.press( 'Key' + korean.notes[ 1 ].key );
		assert.equal(
			await r( 'score' ).innerText(),
			'0',
			'Do not enter a later letter before the first'
		);
		// Restart after the deliberate out-of-order attempt.
		await r( 'back' ).click();
		await page.locator( '[data-song="one-more-stop"]' ).click();
		await play();
		await perform( korean, 18 );
		assert.notEqual( await r( 'score' ).innerText(), '0' );
		await seek( data.durationMs + 300 );
		assert.equal(
			await page.locator( '.et-rhythm' ).getAttribute( 'data-state' ),
			'done'
		);
		assert.equal( await r( 'finish' ).isVisible(), true );
		assert.equal(
			await r( 'finishScore' ).innerText(),
			await r( 'score' ).innerText()
		);
		assert.equal( await r( 'board' ).isVisible(), false );
		assert.equal(
			await r( 'play' ).evaluate( ( el ) => el.parentElement.dataset.r ),
			'finishActions'
		);
		assert.equal(
			await r( 'finish' ).evaluate(
				( el ) => el === el.ownerDocument.activeElement
			),
			true
		);
		await r( 'passage' ).selectOption( 'ko-words-6', { force: true } );
		assert.equal( await r( 'finish' ).isVisible(), false );
		assert.equal(
			await r( 'play' ).evaluate( ( el ) => el.parentElement.tagName ),
			'FOOTER'
		);
		const shifted = await planFor( 'ko', 'words', 6 );
		await play();
		await seek( shifted.notes[ 0 ].tick * unit );
		await page.keyboard.press( 'KeyR' );
		assert.equal( await r( 'score' ).innerText(), '0' );
		await page.keyboard.down( 'Shift' );
		await page.keyboard.press( 'KeyR' );
		await page.keyboard.up( 'Shift' );
		assert.notEqual( await r( 'score' ).innerText(), '0' );
		await seek( data.durationMs + 300 );
		await r( 'alphabet' ).selectOption( 'en', { force: true } );
		const english = await planFor( 'en', 'words' );
		assert.equal(
			await r( 'word' ).innerText(),
			english.phrases[ 0 ].word
		);
		await play();
		const repeated = english.phrases.findIndex( ( phrase ) =>
			/(.)\1/.test( phrase.word )
		);
		assert( repeated >= 0 );
		const afterRepeated = english.phrases[ repeated + 1 ];
		await perform( english, afterRepeated.start );
		assert.equal(
			await r( 'word' ).innerText(),
			afterRepeated.word,
			'English spelling including repeated letters must advance in order'
		);
		await seek( data.durationMs + 300 );
		await r( 'mode' ).selectOption( 'long', { force: true } );
		await r( 'passage' ).selectOption( 'en-long-0', { force: true } );
		const long = await planFor( 'en', 'long' );
		await play();
		await perform( long, long.notes.length );
		await seek( long.duration + 400 );
		assert.equal(
			await page.locator( '.et-rhythm' ).getAttribute( 'data-state' ),
			'done'
		);
		assert.equal( await r( 'score' ).innerText(), '1,000,000' );
		assert.equal( await r( 'finishScore' ).innerText(), '1,000,000' );
		assert.equal( await r( 'finishAward' ).innerText(), '퍼펙트 플레이' );
		assert.equal( await r( 'finishAccuracy' ).innerText(), '100.00%' );
		assert.match(
			await r( 'finishStatus' ).innerText(),
			/공식 순위와 별도/
		);
		const perfects = await r( 'finishTally' )
			.locator( '[data-rank="0"] dd' )
			.innerText();
		const totalJudged = long.notes.reduce(
			( sum, note ) => sum + ( note.hold ? 2 : 1 ),
			0
		);
		assert.equal( Number( perfects ), totalJudged );
		await page.screenshot( {
			path: path.join( output, 'finish-perfect.png' ),
			fullPage: true,
		} );
		await r( 'expand' ).click();
		assert.equal(
			await page.locator( '.eg-focus-dialog[open]' ).count(),
			1
		);
		assert.equal( await r( 'finishScore' ).innerText(), '1,000,000' );
		await r( 'help' ).click();
		assert.equal( await r( 'dialog' ).isVisible(), true );
		await page.keyboard.press( 'Escape' );
		assert.equal( await r( 'finish' ).isVisible(), true );
		await page.screenshot( {
			path: path.join( output, 'finish-focused.png' ),
			fullPage: true,
		} );
		await page
			.locator( '.eg-focus-toolbar' )
			.getByRole( 'button', { name: '집중 화면 나가기' } )
			.click();
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '.et-rhythm' ).dataset.state ===
				'playing'
		);
		assert.equal( await r( 'finish' ).isVisible(), false );
		assert.equal( await r( 'score' ).innerText(), '0' );
		await seek( long.duration + 400 );
		assert.equal(
			await r( 'textProgress' ).innerText(),
			long.notes.length + ' / ' + long.notes.length + ' 타'
		);
		assert.equal(
			rankPosts.length,
			0,
			'Text practice must not submit to the legacy position leaderboard'
		);
		await r( 'alphabet' ).selectOption( 'ko', { force: true } );
		await r( 'mode' ).selectOption( 'words', { force: true } );
		for ( const width of [ 1280, 834, 390 ] ) {
			await page.setViewportSize( {
				width,
				height: { 834: 1112, 390: 844, 1280: 800 }[ width ],
			} );
			await play();
			await seek( korean.notes[ 0 ].tick * unit - 130 );
			const overflow = await page
				.locator( '.et-rhythm' )
				.evaluate( ( el ) => el.scrollWidth > el.clientWidth + 1 );
			assert.equal(
				overflow,
				false,
				'No horizontal overflow at ' + width
			);
			await page.screenshot( {
				path: path.join( output, 'words-' + width + '.png' ),
				fullPage: true,
			} );
			await seek( data.durationMs + 300 );
			assert.equal( await r( 'finishScore' ).innerText(), '0' );
			assert.equal( await r( 'finish' ).isVisible(), true );
			assert.equal(
				await page
					.locator( '.et-r-stage' )
					.evaluate( ( el ) => el.scrollWidth > el.clientWidth + 1 ),
				false
			);
			await page.screenshot( {
				path: path.join( output, 'finish-' + width + '.png' ),
				fullPage: true,
			} );
		}
		await r( 'mode' ).selectOption( 'short', { force: true } );
		assert.equal( await r( 'passage' ).locator( 'option' ).count(), 8 );
		await page.evaluate( () => {
			document.documentElement.dataset.ojpScheme = 'dark';
			document.documentElement.style.colorScheme = 'dark';
		} );
		await page.screenshot( {
			path: path.join( output, 'short-dark.png' ),
			fullPage: true,
		} );
		await r( 'mode' ).selectOption( 'keys', { force: true } );
		assert.equal( await r( 'word' ).isVisible(), false );
		assert.equal( await r( 'mode' ).inputValue(), 'keys' );
		await play();
		await seek( data.durationMs + 300 );
		await r( 'finishSong' ).click();
		assert.equal(
			await page.locator( '[data-song="one-more-stop"]' ).isVisible(),
			true
		);
		assert.equal( await r( 'finish' ).isVisible(), false );
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: ordered Korean/English spelling, repeated keys, holds, complete long text, score isolation and three viewport screenshots.'
		);
	} finally {
		await browser.close();
	}
}
main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
