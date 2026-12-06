const fs = require( 'node:fs' ),
	vm = require( 'node:vm' ),
	path = require( 'node:path' ),
	assert = require( 'node:assert/strict' );
const source = fs.readFileSync(
		path.join( __dirname, '../assets/arcade/view.js' ),
		'utf8'
	),
	listeners = {},
	nodes = new Map();
let checks = 0,
	renders = 0;
function check( value, label ) {
	assert( value, label );
	checks++;
}
function node() {
	let html = '';
	return {
		get innerHTML() {
			return html;
		},
		set innerHTML( value ) {
			html = value;
			renders++;
		},
		textContent: '',
		dataset: {},
		classList: { toggle() {} },
		focus() {},
		querySelector( selector ) {
			return getNode( selector );
		},
		querySelectorAll() {
			return [];
		},
	};
}
function getNode( selector ) {
	if ( ! nodes.has( selector ) ) {
		nodes.set( selector, node() );
	}
	return nodes.get( selector );
}
const root = {
	dataset: {
		config: JSON.stringify( {
			gameId: 'dance-bot',
			currentUserId: 777,
			icons: '/icons.svg',
		} ),
	},
	isConnected: true,
	addEventListener( name, fn ) {
		listeners[ name ] = fn;
	},
	querySelector: getNode,
};
vm.runInNewContext( source, {
	window: {},
	document: {
		readyState: 'complete',
		querySelectorAll() {
			return [ root ];
		},
	},
	localStorage: {
		getItem() {
			return null;
		},
	},
	setInterval() {
		return 1;
	},
	clearInterval() {},
} );
const game = root.__Arcade,
	board = nodes.get( '[data-ea-board]' );
game.free = true;
const click = ( dataset ) =>
	listeners.click( {
		target: {
			closest() {
				return { dataset, disabled: false };
			},
		},
	} );
check( game.program[ 0 ].repeat === 1, 'first block starts as sequence' );
click( { danceAdd: 'jump' } );
click( { danceAdd: 'right' } );
const before = renders;
listeners.input( { target: { dataset: { danceRepeat: '0' }, value: '3' } } );
check( game.program[ 0 ].repeat === 3, 'repeat updates on input without blur' );
check( renders === before, 'repeat input does not replace the focused editor' );
check(
	getNode( '[data-dance-row="0"]' ).dataset.repeat === '3' &&
		getNode( '[data-dance-summary]' ).textContent.includes( '재생 6박자' ),
	'repeat marker and playback count update immediately'
);
click( { ea: 'add-block' } );
check(
	game.block === 1 && game.program[ 1 ].repeat === 1,
	'one add button selects a new single-play row'
);
click( { danceAdd: 'light' } );
click( { ea: 'add-block' } );
check(
	game.block === 2 && game.program[ 2 ].repeat === 1,
	'every new row starts with one pass'
);
listeners.input( { target: { dataset: { danceRepeat: '2' }, value: '2' } } );
click( { danceAdd: 'left' } );
check(
	game.localExpand().join( ',' ) ===
		'jump,right,jump,right,jump,right,light,left,left',
	'mixed sequence expands in block order'
);
check(
	getNode( '[data-dance-summary]' ).textContent === '명령 6개 · 재생 9박자',
	'cost includes repeat commands'
);
click( { danceSelectBlock: '0' } );
listeners.input( { target: { dataset: { danceRepeat: '0' }, value: '' } } );
check(
	game.program[ 0 ].repeat === 3,
	'clearing input preserves repeat until edit completes'
);
listeners.change( { target: { dataset: { danceRepeat: '0' }, value: '12' } } );
check( game.program[ 0 ].repeat === 8, 'repeat remains within allowed range' );
listeners.change( { target: { dataset: { danceRepeat: '0' }, value: '2.5' } } );
check(
	game.program[ 0 ].repeat === 3,
	'repeat normalizes to server-compatible integer'
);
click( { danceSelectBlock: '1' } );
listeners.input( { target: { dataset: { danceRepeat: '0' }, value: '7' } } );
check(
	game.program[ 0 ].repeat === 7 && game.program[ 1 ].repeat === 1,
	'each inline input edits only its own group'
);
click( { danceRemoveBlock: '0' } );
check(
	game.block === 0 && game.program[ 0 ].commands.join( ',' ) === 'light',
	'deletion preserves selected group identity'
);
for ( let i = 0; i < 15; i++ ) {
	click( { ea: 'add-block' } );
}
check( game.program.length === 12, 'block limit retained' );
check(
	( board.innerHTML.match( /data-ea="add-block"/g ) || [] ).length === 1 &&
		! board.innerHTML.includes( 'add-sequence' ),
	'one add control'
);
check(
	( board.innerHTML.match( /class="ea-dance-row"/g ) || [] ).length === 12,
	'all twelve groups appear in order'
);
game.pending = true;
const length = game.program.length;
click( { danceAdd: 'jump' } );
check(
	game.program.at( -1 ).commands.length === 0 &&
		game.program.length === length,
	'editing is blocked during server request'
);
game.pending = false;
game.free = false;
game.state = { status: 'playing' };
game.pending = true;
game.renderDance();
check(
	! board.innerHTML.includes( 'data-dance-add="left" disabled' ),
	'accepted official state does not leave controls disabled when request resolves'
);
game.pending = false;
game.running = true;
game.animation = 3;
click( { ea: 'practice' } );
check(
	game.animation === 4 && ! game.running && game.playhead === null,
	'practice reset cancels previous playback'
);
check(
	game.program.length === 1 && game.program[ 0 ].commands.length === 0,
	'practice reset leaves one empty sequence'
);
console.log( 'PASS: ' + checks + ' dance composition control checks.' );
