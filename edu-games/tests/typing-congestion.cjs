'use strict';

const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	vm = require( 'node:vm' ),
	assert = require( 'node:assert/strict' ),
	test = require( 'node:test' );
const source = fs.readFileSync(
	path.join( __dirname, '../assets/typing/verified.js' ),
	'utf8'
);
const samples = [
	{
		id: 'one',
		language: 'python',
		title: 'One',
		content: 'ab',
	},
	{
		id: 'two',
		language: 'python',
		title: 'Two',
		content: 'cd',
	},
];
const settle = async () => {
	for ( let i = 0; i < 30; i++ ) {
		await Promise.resolve();
	}
};
function runtime( user = 7 ) {
	let now = 0,
		renders = 0,
		feedback = '';
	const storage = new Map(),
		listeners = {};
	const input = {
		value: '',
		selectionStart: 0,
		selectionEnd: 0,
		disabled: false,
		addEventListener( type, fn ) {
			listeners[ type ] = fn;
		},
		focus() {},
	};
	const root = {
		querySelector() {
			return null;
		},
		querySelectorAll() {
			return [];
		},
		toggleAttribute() {},
		addEventListener() {},
		removeAttribute() {},
	};
	const game = {
		root,
		config: {
			currentUserId: user,
			isLoggedIn: true,
			restUrl: '/api',
		},
		state: {
			status: 'idle',
			language: 'python',
			sampleId: 'one',
			mode: 'assessment',
			input: '',
		},
		fields: {
			input,
			language: {},
			sample: {},
		},
		filteredSamples: () => samples,
		isAssessment: () => true,
		lineEnding: 'enter',
		lineEndingMode: () => 'enter',
		clearTimer() {},
		updateShellState() {},
		renderLineEndingControl() {},
		renderAssessmentLevel() {},
		renderAll() {
			renders++;
			input.value = this.state.input;
		},
		renderStats() {},
		resetAssessmentSession() {
			this.state.input = '';
		},
		setFeedback( value ) {
			feedback = value;
		},
	};
	const context = {
		window: {},
		URL,
		location: {
			href: 'https://typing.test/?x=1',
			origin: 'https://typing.test',
		},
		performance: {
			now: () => now,
		},
		localStorage: {
			setItem: ( k, v ) => storage.set( k, v ),
			getItem: ( k ) => storage.get( k ) || null,
			removeItem: ( k ) => storage.delete( k ),
		},
		setInterval: () => 1,
		clearInterval() {},
		setTimeout: () => 1,
		clearTimeout() {},
		crypto: require( 'node:crypto' ).webcrypto,
	};
	vm.runInNewContext( source, context );
	const rules = context.window.EduTypingVerified,
		client = rules.mount( game );
	function view( s, revision = 0, remaining = 60 ) {
		return {
			...s,
			metrics: {
				...rules.metrics( s, 60 - remaining ),
				samplesCompleted: s.completed,
				durationSeconds: 60,
				remaining,
			},
			revision,
			token: 'a'.repeat( 48 ),
			lastRequest: '',
			attemptNo: 1,
		};
	}
	function ready() {
		game.state.status = 'running';
		client.accept( view( rules.fresh( samples, 60, 95 ) ) );
		return client;
	}
	function key( name, repeat = false ) {
		let prevented = false;
		input.selectionStart = input.selectionEnd = client.s.input.length;
		client.keydown( {
			key: name,
			repeat,
			preventDefault() {
				prevented = true;
			},
		} );
		return prevented;
	}
	return {
		rules,
		client,
		game,
		input,
		ready,
		view,
		key,
		storage,
		setNow: ( value ) => ( now = value ),
		renders: () => renders,
		feedback: () => feedback,
	};
}
test( 'a delayed start is a preparation state, not a falling-CPM input test', async () => {
	const r = runtime();
	let resolve;
	r.client.api = () => new Promise( ( done ) => ( resolve = done ) );
	const starting = r.client.begin( 'a' );
	await settle();
	r.setNow( 9000 );
	assert.equal( r.client.beginning, true );
	assert.equal( r.client.remaining(), 300 );
	assert.equal( r.client.metric().elapsedSeconds, 0 );
	assert.equal( r.client.metric().cpm, 0 );
	const state = r.rules.fresh( samples, 60, 95 );
	r.client.api = async () => r.view( state, 1, 60 );
	resolve( r.view( state ) );
	await starting;
	assert.equal( r.client.beginning, false );
	assert.equal( r.input.disabled, false );
	assert.equal( r.client.s.input, 'a' );
} );
test( 'a failed initial save after a successful start cannot freeze the editor', async () => {
	const r = runtime();
	r.client.api = async ( pathLocal ) => {
		if ( pathLocal === 'runs/start' ) {
			return r.view( r.rules.fresh( samples, 60, 95 ) );
		}
		throw Error( '503' );
	};
	await r.client.begin( 'a' );
	assert.equal( r.input.disabled, false );
	assert.equal( r.client.frozen, false );
	assert( r.client.pending );
	assert( r.feedback().includes( '입력은 계속' ) );
	r.client.input( 'xb' );
	assert.equal( r.client.s.input, 'xb' );
} );
test( 'Enter/Space advances a full-length code with a typo without erasing mistakes or crediting wrong characters', () => {
	for ( const key of [ 'Enter', ' ' ] ) {
		const r = runtime();
		r.ready();
		r.client.input( 'xb' );
		assert.equal( r.client.s.sampleIndex, 0 );
		const attempted = r.client.s.attempted;
		assert.equal( r.key( key ), true );
		assert.equal( r.client.s.sampleIndex, 1 );
		assert.equal( r.client.s.input, '' );
		assert.equal( r.client.s.mistakes, 1 );
		assert.equal( r.client.s.attempted, attempted );
		assert.equal( r.rules.metrics( r.client.s, 10 ).validCharacters, 1 );
		assert.equal( r.rules.metrics( r.client.s, 10 ).finalAccuracy, 50 );
		for ( let i = 0; i < 10; i++ ) {
			assert.equal( r.key( key, true ), true );
		}
		assert.equal( r.client.s.attempted, attempted );
		assert.equal( r.client.events.at( -1 ).kind, 'advance' );
	}
} );
test( 'an incomplete code cannot be skipped with an advance command', () => {
	const r = runtime();
	r.ready();
	r.client.input( 'a' );
	assert.equal( r.key( 'Enter' ), false );
	assert.throws( () =>
		r.rules.apply( r.client.s, {
			kind: 'advance',
			start: 1,
			delete: 0,
			text: '',
			at: 0,
		} )
	);
	assert.equal( r.client.s.sampleIndex, 0 );
} );
test( 'thirty independent sessions keep input, caret and next code while slow acknowledgements arrive', async () => {
	const sessions = [];
	for ( let id = 7; id < 37; id++ ) {
		const r = runtime( id );
		r.ready();
		r.client.input( 'a' );
		let resolve;
		const server = r.rules.fresh( samples, 60, 95 );
		r.rules.apply( server, r.client.events[ 0 ] );
		r.client.api = () => new Promise( ( done ) => ( resolve = done ) );
		const saving = r.client.flush();
		r.setNow( 4000 );
		r.client.input( 'xb' );
		r.key( 'Enter' );
		r.client.input( 'c' );
		r.input.selectionStart = r.input.selectionEnd = 0;
		const renders = r.renders(),
			deadline = r.client.deadline;
		const response = r.view( server, 1, 55 );
		delete response.samples;
		r.setNow( 8000 );
		resolve( response );
		sessions.push( {
			r,
			saving,
			renders,
			deadline,
		} );
	}
	await Promise.all( sessions.map( ( x ) => x.saving ) );
	for ( const { r, renders, deadline } of sessions ) {
		assert.equal( r.client.s.input, 'c' );
		assert.equal( r.client.s.sampleIndex, 1 );
		assert.equal( r.input.value, 'c' );
		assert.equal( r.input.selectionStart, 0 );
		assert.equal( r.renders(), renders );
		assert.ok( r.client.deadline <= deadline );
		assert.equal( r.input.disabled, false );
		assert.equal( r.client.remote.samples.length, 2 );
		assert.equal( r.client.s.mistakes, 1 );
	}
} );
test( 'slow in-flight updates share one request and cannot create recursive polling storms', async () => {
	const r = runtime();
	r.ready();
	r.client.input( 'a' );
	let calls = 0,
		resolve;
	r.client.api = () => {
		calls++;
		return new Promise( ( done ) => ( resolve = done ) );
	};
	const first = r.client.flush();
	for ( let i = 0; i < 100; i++ ) {
		r.client.flush();
	}
	assert.equal( calls, 1 );
	resolve( r.view( r.rules.fresh( samples, 60, 95 ), 1, 60 ) );
	await first;
	await settle();
	assert.equal( calls, 1 );
} );
test( 'outgoing batches are bounded below the server limit and all queued edits remain ordered', async () => {
	const r = runtime();
	r.ready();
	const sizes = [];
	r.client.events = Array.from(
		{
			length: 550,
		},
		( _, i ) => ( {
			kind: 'type',
			start: i,
			delete: 0,
			text: 'x',
			at: i,
		} )
	);
	r.client.api = async ( _path, body ) => {
		sizes.push( body.events.length );
		assert.equal( body.compact, true );
		return r.view( r.rules.fresh( samples, 60, 95 ), body.revision + 1 );
	};
	while ( r.client.events.length ) {
		await r.client.flush();
	}
	assert.deepEqual( sizes, [ 200, 200, 150 ] );
	assert.equal( r.client.pending, null );
} );
test( 'a failed update retains its exact idempotency key and backs off without blocking typing', async () => {
	const r = runtime();
	r.ready();
	r.client.input( 'a' );
	let calls = 0;
	r.client.api = async () => {
		calls++;
		throw Error( '503' );
	};
	await r.client.flush().catch( () => {} );
	const pending = r.client.pending;
	r.client.input( 'xb' );
	r.key( 'Enter' );
	r.client.input( 'c' );
	await r.client.flush();
	assert.equal( calls, 1 );
	assert.equal( r.client.pending, pending );
	assert.equal( r.client.s.input, 'c' );
	r.setNow( 5001 );
	r.client.api = async ( _path, body ) => {
		assert.equal( body.requestId, pending.requestId );
		return r.view( r.rules.fresh( samples, 60, 95 ), 1, 54 );
	};
	await r.client.flush();
	assert.equal( r.client.s.input, 'c' );
	assert.equal( r.client.retryAt, 0 );
} );
test( 'resume replays both unacknowledged pending edits and later buffered edits exactly once', () => {
	const r = runtime();
	r.ready();
	r.client.pending = {
		revision: 0,
		requestId: 'pending-001',
		events: [
			{
				kind: 'type',
				start: 0,
				delete: 0,
				text: 'a',
				at: 0,
			},
		],
	};
	r.client.events = [
		{
			kind: 'type',
			start: 1,
			delete: 0,
			text: 'b',
			at: 100,
		},
	];
	r.client.accept( r.view( r.rules.fresh( samples, 60, 95 ), 0 ) );
	assert.equal( r.client.s.sampleIndex, 1 );
	const committed = r.rules.fresh( samples, 60, 95 );
	r.rules.apply( committed, r.client.pending.events[ 0 ] );
	const view = {
		...r.view( committed, 1 ),
		lastRequest: 'pending-001',
	};
	r.client.accept( view );
	assert.equal( r.client.s.sampleIndex, 1 );
	assert.equal( r.client.s.attempted, 2 );
} );
