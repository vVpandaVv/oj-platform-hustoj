const fs = require( 'node:fs' ),
	vm = require( 'node:vm' ),
	assert = require( 'node:assert/strict' ),
	{ spawnSync } = require( 'node:child_process' );
const context = { window: {} };
vm.runInNewContext(
	fs.readFileSync( 'assets/typing/verified.js', 'utf8' ),
	context
);
const rules = context.window.EduTypingVerified;
const samples = [
		{
			id: 'tiny',
			title: 'tiny',
			language: 'python',
			content: 'ab = 1\n    한글',
		},
	],
	cases = [];
const event = ( start, del, text, at, kind = 'type' ) => ( {
	start,
	delete: del,
	text,
	at,
	kind,
} );
cases.push( { samples, events: [ event( 0, 0, ' '.repeat( 20 ), 0 ) ] } );
cases.push( {
	samples,
	events: [
		event( 0, 0, 'x', 0 ),
		event( 0, 1, '', 50, 'delete' ),
		event( 0, 0, 'a', 100 ),
	],
} );
cases.push( {
	samples,
	events: [
		event( 0, 0, 'a', 0 ),
		...Array.from( { length: 20 }, ( _, i ) =>
			event( 0, 1, 'a', 100 + i )
		),
	],
} );
cases.push( { samples, events: [ event( 0, 0, 'xb = 1', 0 ) ] } );
cases.push( {
	samples,
	version: rules.LEGACY_VERSION,
	events: [ event( 0, 0, 'xb = 1', 0 ) ],
} );
cases.push( {
	samples,
	events: [
		event( 0, 0, ' '.repeat( 20 ), 0 ),
		event( 0, 1, 'a', 100 ),
		event( 3, 1, '=', 200 ),
		event( 3, 1, '=', 300 ),
	],
} );
cases.push( {
	samples,
	events: [ event( 0, 0, 'xb = 1', 0 ), event( 1, 1, '', 100, 'delete' ) ],
} );
let pos = 0,
	at = 0;
const full = Array.from( samples[ 0 ].content ).map( ( char ) =>
	event( pos++, 0, char, ( at += 70 ) )
);
cases.push( { samples, events: full } );
cases.push( {
	samples,
	events: [
		event( 0, 0, 'ab = 1\n', 0 ),
		event( 7, 0, '    ', 100, 'tab' ),
		event( 11, 0, '한글', 200 ),
	],
} );
cases.push( {
	samples,
	lineEnding: 'space-enter',
	events: [
		event( 0, 0, 'ab = 1', 0 ),
		event( 6, 0, '\n', 100, 'linebreak' ),
		event( 7, 0, '    ', 200, 'tab' ),
		event( 11, 0, '한글', 300 ),
	],
} );
for ( const [ content, typed, want ] of [
	[ '    print(x)', '    ', 0 ],
	[ '    print(x)', '    prin', 6 ],
	[ '    print(x)', '    print(x)', 12 ],
	[ 'a\n    print(x)', 'a\n    ', 2 ],
	[ '\n    \nx', '\n    \n', 0 ],
	[ 'a\nb', ' \n', 0 ],
	[ '    print(x)', '    priz', 4 ],
	[ '    😀한', '    😀', 3 ],
] ) {
	cases.push( {
		samples: [ { content } ],
		events: [ event( 0, 0, typed, 0 ) ],
		want,
	} );
}
cases.push( {
	samples: [ { content: '    print(x)' } ],
	events: [ event( 0, 0, '    prin', 0 ), event( 4, 4, '', 100, 'delete' ) ],
	want: 0,
} );
for ( const version of [
	rules.VERSION,
	rules.SPACE_VERSION,
	rules.PREVIOUS_VERSION,
	rules.LEGACY_VERSION,
] ) {
	const tiny = [
		{ id: 'one', content: 'ab = 1' },
		{ id: 'two', content: 'xy' },
	];
	cases.push( {
		samples: tiny,
		version,
		events: [
			event( 0, 0, 'xb = 1', 0 ),
			event( 6, 0, '', 100, 'advance' ),
			event( 0, 0, 'x', 200 ),
		],
	} );
	cases.push( {
		samples: tiny,
		version,
		events: [
			event( 0, 0, '      ', 0 ),
			event( 6, 0, '', 100, 'advance' ),
		],
	} );
	cases.push( {
		samples: tiny,
		version,
		events: [
			event( 0, 0, 'xb = 1xx', 0 ),
			event( 8, 0, '', 100, 'advance' ),
		],
	} );
	cases.push( {
		samples: tiny,
		version,
		events: [
			event( 0, 0, 'axb = 1', 0 ),
			event( 1, 1, '', 100, 'delete' ),
			event( 0, 0, 'x', 200 ),
			event( 1, 0, 'z', 250 ),
			event( 1, 1, 'y', 300 ),
			event( 0, 0, 'x', 350 ),
			event( 0, 1, '', 400, 'delete' ),
		],
	} );
}
const p = spawnSync(
	process.env.PHP_BINARY || 'D:/php/php.exe',
	[ 'tests/typing-rules-fixture.php' ],
	{ input: JSON.stringify( cases ), encoding: 'utf8' }
);
if ( p.status !== 0 ) {
	throw Error( p.stderr );
}
const server = JSON.parse( p.stdout );
cases.forEach( ( c, i ) => {
	let s = rules.fresh( c.samples, 60, 95, c.version, c.lineEnding );
	c.events.forEach( ( e ) => ( s = rules.apply( s, e ) ) );
	const m = rules.metrics( s, 5 );
	if ( c.want !== undefined ) {
		assert.equal(
			m.validCharacters,
			c.want,
			`line-weighted example ${ i }`
		);
	}
	for ( const key of [
		'validCharacters',
		'mistakes',
		'historicalMistakes',
		'attempted',
		'correctAttempts',
		'samplesCompleted',
		'qualified',
		'effectiveCpm',
	] ) {
		assert.equal( m[ key ], server[ i ][ key ], `${ i } ${ key }` );
	}
	assert(
		Math.abs( m.inputAccuracy - server[ i ].inputAccuracy ) < 0.01,
		'accuracy parity'
	);
	assert(
		Math.abs( m.finalAccuracy - server[ i ].finalAccuracy ) < 0.01,
		'final accuracy parity'
	);
} );
console.log(
	cases.length + ' client/server typing replay parity cases passed'
);
