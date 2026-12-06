const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	vm = require( 'node:vm' ),
	assert = require( 'node:assert/strict' );
const root = path.resolve( __dirname, '..' ),
	context = {
		window: {},
		document: { readyState: 'loading', addEventListener() {} },
		performance: { now: () => 10000 },
		URL,
		location: { href: 'http://localhost/' },
	};
const load = ( file, from, to ) =>
	vm.runInNewContext(
		fs.readFileSync( path.join( root, file ), 'utf8' ).replace( from, to ),
		context
	);
load( 'assets/typing/entry.js', '', '' );
load(
	'assets/typing/verified.js',
	/window\.EduTypingVerified\s*=\s*\{/,
	'window.TestVerified=Verified;window.EduTypingVerified={'
);
load(
	'blocks/code-typing/view.js',
	'const init = () => {',
	'globalThis.TestTyping=CodeTypingGame;const init = () => {'
);
load(
	'resources/js/typing-evaluations.js',
	/const init\s*=/,
	'globalThis.TestTeacher=TypingEvaluations;const init ='
);
load(
	'assets/rankings/page.js',
	/const init\s*=/,
	'globalThis.TestRanking=RankingPage;const init ='
);
let checks = 0;
const check = ( ok, label ) => {
	assert( ok, label );
	checks++;
};
for ( const value of [ 0, 0.4, 0.5, 123.4, 123.5, 1234.6 ] ) {
	const shown = value.toLocaleString( 'ko-KR', { maximumFractionDigits: 0 } );
	for ( const mode of [ 'short', 'assessment' ] ) {
		const g = Object.create( context.TestTyping.prototype ),
			metrics = Object.freeze( {
				cpm: value,
				accuracy: 98.76,
				progress: 10,
				mistakes: 2,
				score: 3,
				validCharacters: 6,
				elapsedSeconds: 5,
			} );
		g.state = { mode, status: 'finished' };
		g.metrics = () => metrics;
		g.renderChallenge = g.renderLineEndingControl = () => {};
		g.isAssessment = () => mode === 'assessment';
		g.sessionTimeLimit = () => 60;
		g.fields = Object.fromEntries(
			[
				'progress',
				'accuracy',
				'speed',
				'mistakes',
				'score',
				'rank',
				'time',
			].map( ( key ) => [
				key,
				{ textContent: '', classList: { remove() {}, toggle() {} } },
			] )
		);
		g.renderStats();
		check(
			g.fields.speed.textContent === shown + ' CPM',
			mode + ' HUD rounds ' + value
		);
		check(
			metrics.cpm === value && g.fields.accuracy.textContent === '98.8%',
			'HUD preserves underlying speed and accuracy'
		);
	}
	const result = Object.freeze( {
		id: 1,
		attemptNo: 1,
		status: 'finished',
		effectiveCpm: value,
		inputAccuracy: 98.76,
		validCharacters: 6,
		qualified: true,
	} );
	const e = {
		id: 1,
		title: '평가',
		status: 'open',
		language: 'python',
		durationSeconds: 60,
		minAccuracy: 95,
		maxAttempts: 2,
		result,
		attempts: [ result ],
	};
	const html = context.window.EduTypingEntry.render( [ e ] );
	check(
		html.includes( 'data-student-cpm>' + shown + '</strong>' ) &&
			html.includes( '98.76' ),
		'student dashboard rounds CPM only'
	);
	const hub = context.window.EduTypingEntry.render( [ e ], {
		hub: true,
		gameUrl: '/typing',
	} );
	check(
		hub.includes( '유효 CPM <b>' + shown + '</b>' ),
		'hub uses same integer CPM'
	);
	const teacher = Object.create( context.TestTeacher.prototype );
	teacher.resultsData = { comparison: { cpmMax: 2000 } };
	teacher.evaluation = { minAccuracy: 95 };
	check(
		teacher
			.metricBar( { ...result, resultStatus: 'finished' }, 'cpm' )
			.includes( '<strong>' + shown + '</strong>' ),
		'teacher comparison rounds CPM'
	);
	check(
		teacher
			.metricBar( { ...result, resultStatus: 'finished' }, 'accuracy' )
			.includes( '<strong>98.76%</strong>' ),
		'teacher accuracy precision unchanged'
	);
	const ranking = Object.create( context.TestRanking.prototype );
	ranking.variant = { id: 'typing-v3' };
	check( ranking.score( value ) === shown, 'rankings round CPM' );
	ranking.variant = { id: 'arcade' };
	check(
		ranking.score( value ) ===
			value.toLocaleString( 'ko-KR', { maximumFractionDigits: 1 } ),
		'other game averages keep precision'
	);
}
const engine = context.window.EduTypingVerified,
	s = engine.fresh( [ { content: 'abc' } ], 60, 95 );
engine.apply( s, { start: 0, delete: 0, text: 'a', kind: 'type', at: 0 } );
check(
	engine.metrics( s, 7 ).effectiveCpm === 8.6,
	'measurement still retains fractional CPM'
);
{
	const labels = [ '정확도 <기준>', '속도' ];
	const attempt = ( n, cpm, total ) => ( {
		id: n,
		attemptNo: n,
		status: 'finished',
		effectiveCpm: cpm,
		inputAccuracy: 98.75,
		qualified: true,
		rubricResult:
			total === null
				? null
				: {
						total,
						maximum: 10,
						criteria: labels.map( ( label, i ) => ( {
							label,
							score: i ? 0 : total,
							max_score: i ? 0 : 10,
						} ) ),
					},
	} );
	const attempts = [
		attempt( 1, 250, 0 ),
		attempt( 2, 101.5, 10 ),
		attempt( 3, 300, null ),
	];
	const e = {
		id: 3,
		title: '한글 평가',
		language: 'python',
		status: 'open',
		version: 'typing-verified-v4',
		maxAttempts: 3,
		minAccuracy: 95,
		durationSeconds: 60,
		result: attempts[ 1 ],
		attempts,
	};
	const html = context.window.EduTypingEntry.render( [ e ] );
	check(
		html.includes( '대표 2회 · 검증 완료 최고 총점' ) &&
			html.includes( 'data-student-cpm>102<' ),
		'official slower verified representative is used without client-side ranking'
	);
	check(
		html.includes( '정확도 &lt;기준&gt;' ) &&
			! html.includes( '정확도 <기준>' ),
		'Korean rubric labels are escaped'
	);
	const v = Object.create( context.window.TestVerified.prototype );
	Object.assign( v, {
		portal: {},
		config: {},
		g: {
			state: { status: 'finished' },
			root: { querySelector: () => null },
		},
		assigned: [ e ],
		evaluation: { ...e, attempts: [] },
		controls() {},
	} );
	for ( const a of [ attempts[ 0 ], attempts[ 2 ] ] ) {
		v.remote = {
			status: 'finished',
			attemptNo: a.attemptNo,
			metrics: {
				effectiveCpm: a.effectiveCpm,
				inputAccuracy: a.inputAccuracy,
				qualified: true,
			},
		};
		v.renderAssignments();
		check(
			a.rubricResult
				? v.portal.innerHTML.includes( '루브릭 0 / 10점' )
				: ! v.portal.innerHTML.includes( 'data-rubric-result' ),
			'receipt uses current attempt, never substitutes representative for zero or missing score'
		);
	}
}
( async () => {
	const row = Object.freeze( {
			rank: 1,
			name: '학생',
			accuracy: 98.76,
			effectiveCpm: 1234.6,
		} ),
		v = Object.create( context.window.TestVerified.prototype );
	context.window.EduGamesRankPager = {
		request: () => ( { page: 1, perPage: 20, ticket: 1 } ),
		accept: () => true,
		mount() {},
		fail() {
			throw Error( 'leaderboard failed' );
		},
	};
	v.g = {
		fields: { leaderboard: {} },
		state: { language: 'python', sampleId: 'sample' },
		lineEndingMode: () => 'enter',
		renderStats() {},
		setFeedback( message ) {
			throw Error( message );
		},
	};
	v.api = async () => ( { leaderboard: [ row ], myRank: 1 } );
	await v.loadLeaderboard();
	check(
		v.g.fields.leaderboard.innerHTML.includes( '<b>1,235</b>' ),
		'inline leaderboard rounds CPM'
	);
	check(
		row.effectiveCpm === 1234.6,
		'server result is not modified for presentation'
	);
	console.log(
		'PASS: ' +
			checks +
			' integer CPM display and preserved calculation/accuracy checks.'
	);
} )().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
