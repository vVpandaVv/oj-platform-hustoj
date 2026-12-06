const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const context = { window: {} };
vm.runInNewContext(
	fs.readFileSync(
		path.join( __dirname, '../assets/typing/rhythm-text.js' ),
		'utf8'
	),
	context
);
const { tokenize, samples, chart, shuffleWords } =
	context.window.EduKeybeatText;
const glyphs = ( text ) =>
	Array.from( tokenize( text ), ( n ) => n.glyph ).join( '' );
assert.equal( glyphs( '한글' ), 'ㅎㅏㄴㄱㅡㄹ' );
assert.equal( glyphs( 'apple' ), 'apple' );
assert.equal(
	glyphs( '과 의자 닭 값' ),
	'ㄱㅗㅏ␣ㅇㅡㅣㅈㅏ␣ㄷㅏㄹㄱ␣ㄱㅏㅂㅅ'
);
assert.equal( glyphs( '한글' ), 'ㅎㅏㄴㄱㅡㄹ' );
assert.equal( tokenize( '까' )[ 0 ].shift, true );
assert.equal( tokenize( 'ㅒ' )[ 0 ].shift, true );
assert.equal( tokenize( '!' )[ 0 ].key, '1' );
assert.equal( tokenize( '!' )[ 0 ].shift, true );
assert.throws( () => tokenize( '😀' ) );
for ( const language of [ 'ko', 'en' ] ) {
	const all = samples( language, 'words' ).find( ( sample ) =>
		sample.id.endsWith( '-all' )
	);
	const pool = all.text.split( ' ' );
	assert( pool.length >= 330, language + ' needs a substantial word pool' );
	assert.equal( new Set( pool ).size, pool.length );
	let seed = 42;
	const random = () =>
		( seed = ( seed * 1664525 + 1013904223 ) % 4294967296 ) / 4294967296;
	const first = shuffleWords( all.text, random ).split( ' ' );
	const next = shuffleWords( all.text, random, first.slice( -12 ) ).split(
		' '
	);
	assert.equal( new Set( first ).size, pool.length );
	assert.notDeepEqual( first, next );
	assert( ! first.slice( -12 ).includes( next[ 0 ] ) );
	assert.equal(
		tokenize( all.text ).some( ( token ) => token.lane < 0 ),
		false
	);
}
let checks = 9,
	holds = 0,
	overlaps = 0;
for ( const file of fs
	.readdirSync( path.join( __dirname, '../assets/typing/tracks' ) )
	.filter( ( f ) => f.endsWith( '.json' ) ) ) {
	const data = JSON.parse(
		fs.readFileSync(
			path.join( __dirname, '../assets/typing/tracks', file ),
			'utf8'
		)
	);
	const unit = 15000 / data.bpm,
		track = { chart: data, duration: data.durationMs / 1000 };
	for ( const language of [ 'ko', 'en' ] ) {
		for ( const mode of [ 'words', 'short', 'long' ] ) {
			const texts = samples( language, mode );
			assert( texts.length >= 4 );
			for ( const sample of texts ) {
				for ( const level of [ 'easy', 'normal', 'expert' ] ) {
					const plan = chart(
						track,
						level,
						unit,
						sample.text,
						'layered',
						mode !== 'long'
					);
					const source = Array.from(
						tokenize( sample.text ),
						( n ) => n.glyph
					).join( '' );
					const played = Array.from(
						plan.notes,
						( n ) => n.glyph
					).join( '' );
					assert(
						( source + '␣' )
							.repeat(
								Math.ceil( played.length / source.length ) + 1
							)
							.startsWith( played ),
						sample.id +
							' preserves the source order in ' +
							file +
							' ' +
							level
					);
					if ( mode === 'long' ) {
						assert.equal( played, source );
					}
					for ( let i = 0; i < plan.notes.length; i++ ) {
						const n = plan.notes[ i ];
						assert( n.lane >= 0 && n.lane < 11 );
						if ( i ) {
							assert(
								n.tick > plan.notes[ i - 1 ].tick,
								'Head notes must preserve text order'
							);
						}
						if ( n.hold ) {
							holds++;
							const later = plan.notes
								.slice( i + 1 )
								.find(
									( x ) =>
										x.lane === n.lane || x.key === n.key
								);
							if ( later ) {
								assert(
									( later.tick - n.tick - n.hold ) * unit >=
										319,
									'Release before the next key on that rail'
								);
							}
							if ( plan.notes[ i + 1 ]?.tick < n.tick + n.hold ) {
								overlaps++;
							}
						}
					}
					checks++;
				}
			}
		}
	}
}
assert(
	holds > 1000 && overlaps > 500,
	'Practice needs real long notes and overlapping holds'
);
const engine = fs.readFileSync(
	path.join( __dirname, '../assets/typing/rhythm.js' ),
	'utf8'
);
vm.runInNewContext(
	engine.replace(
		/window\.EduTypingRhythm\s*=\s*\{\s*mount,?\s*\}/,
		'window.EduTypingRhythm={Round}'
	),
	context
);
const { Round } = context.window.EduTypingRhythm;
const round = new Round(
	[
		{ token: true, key: 'A', tick: 10, hold: 4 },
		{ token: true, key: 'P', tick: 11, hold: 0 },
		{ token: true, key: 'P', tick: 12, hold: 0 },
	],
	100,
	() => {}
);
assert.equal(
	round.down( 'P', 1000 ),
	null,
	'Do not accept the next letter out of order'
);
assert( round.down( 'A', 1000 ) );
assert( round.down( 'P', 1100 ) );
assert( round.down( 'P', 1200 ) );
round.up( 'A', 1400 );
assert.equal( round.total, 1000000, 'Hold + ordered taps can all be PERFECT' );
console.log(
	`PASS: ${ checks } text charts, Hangul decomposition, spelling order, ${ holds } holds and ${ overlaps } overlaps.`
);
