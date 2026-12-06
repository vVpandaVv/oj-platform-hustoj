const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	vm = require( 'node:vm' ),
	assert = require( 'node:assert/strict' );
let checks = 0,
	downloaded = '',
	blob,
	revoked = false;
const context = {
	window: {},
	location: { href: 'http://localhost/' },
	document: {
		readyState: 'loading',
		addEventListener() {},
		body: { append() {} },
		createElement() {
			return {
				click() {
					downloaded = this.download;
				},
				remove() {},
			};
		},
	},
	URL: class extends URL {
		static createObjectURL( value ) {
			blob = value;
			return 'blob:result';
		}
		static revokeObjectURL() {
			revoked = true;
		}
	},
	Blob,
	setTimeout( fn ) {
		fn();
	},
};
vm.runInNewContext(
	fs.readFileSync(
		path.join( __dirname, '../assets/typing/entry.js' ),
		'utf8'
	),
	context
);
const entry = context.window.EduTypingEntry;
const check = ( ok, label ) => {
	assert( ok, label );
	checks++;
};
const result = {
	id: 1,
	attemptNo: 1,
	version: 'typing-verified-v3',
	status: 'finished',
	effectiveCpm: 123.4,
	inputAccuracy: 98.2,
	finalAccuracy: 100,
	validCharacters: 120,
	mistakes: 2,
	qualified: true,
	completedAt: '2026-11-18 01:00:00',
};
const open = {
		id: 1,
		title: '진행 평가',
		status: 'open',
		language: 'python',
		durationSeconds: 60,
		minAccuracy: 95,
		maxAttempts: 2,
		result,
		attempts: [ result ],
	},
	closed = { ...open, id: 2, title: '보관 평가', status: 'closed' };
const active = entry.render( [ open, closed ] );
check(
	active.includes( '진행 평가' ) && ! active.includes( '보관 평가' ),
	'default excludes archived cards'
);
check(
	active.includes( '보관함 <b>1</b>' ),
	'archive is visible as a compact navigation control'
);
const archive = entry.render( [ open, closed ], { shelf: 'archive' } );
check(
	archive.includes( '보관 평가' ) && ! archive.includes( '진행 평가' ),
	'archive excludes current cards'
);
check(
	archive.includes( 'data-typing-download="2"' ) &&
		! archive.includes( 'data-typing-evaluation="2"' ),
	'archived completed result has download, never new attempt'
);
check(
	entry
		.selected( closed, { finished: true, result } )
		.includes( 'data-typing-download="2"' ),
	'completed result has a download action'
);
const paging = entry.render( [ closed ], {
	shelf: 'archive',
	counts: { active: 5, archive: 42 },
	pagination: { page: 2, totalPages: 3, total: 42 },
} );
check(
	paging.includes( '2 / 3 · 42개' ) && paging.includes( '현재 페이지' ),
	'paginated archive labels current page filters honestly'
);
check(
	entry.csvCell( ' =1+1' ).startsWith( '"\'' ),
	'CSV formula protection includes leading whitespace'
);
check( entry.csvCell( 'a"b' ) === '"a""b"', 'CSV quoting' );
assert.throws( () => entry.downloadResult( open, [] ) );
checks++;
entry.downloadResult(
	{ ...closed, title: '=1+1', lineEnding: 'space-enter' },
	[ result, { ...result, status: 'running' } ],
	'@name'
);
check(
	downloaded === 'typing-result-2.csv' && revoked,
	'safe CSV filename and object URL cleanup'
);
( async () => {
	const text = await blob.text();
	check(
		text.includes( '123.4' ) &&
			text.includes( '98.2' ) &&
			text.includes( 'Space·Enter' ),
		'download contains canonical metrics and frozen condition'
	);
	check(
		text.includes( '"\'=1+1"' ) && text.includes( '"\'@name"' ),
		'formula-bearing titles and names escaped'
	);
	check(
		text.split( '\r\n' ).length === 2,
		'unfinished attempt excluded from finalized result'
	);
	check(
		! text.includes( 'token' ) && ! text.includes( 'journal' ),
		'no credentials or code journals exported'
	);
	console.log(
		'PASS: ' + checks + ' archive rendering and safe result CSV checks.'
	);
} )().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
