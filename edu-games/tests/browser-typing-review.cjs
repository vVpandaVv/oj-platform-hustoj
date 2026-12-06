const platformAssets = require( './platform-assets.cjs' );
// D-017: real evaluation/report navigation, saved feedback/notes, separate approvals, publication and print.
const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const { chromium } = require(
	process.env.PLAYWRIGHT_PATH ||
		'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'
);
const root = path.resolve( __dirname, '..' ),
	out = path.resolve( root, '../_notes/tmp/typing-review' );
fs.mkdirSync( out, {
	recursive: true,
} );
const db = path.join( out, 'typing-' + Date.now() + '.sqlite' );
const php = ( file, input ) => {
	const p = spawnSync(
		process.env.PHP_BINARY || 'D:/php/php.exe',
		[ '-d', 'extension=pdo_sqlite', file ],
		{
			cwd: root,
			input: JSON.stringify( input ),
			encoding: 'utf8',
			maxBuffer: 20e6,
		}
	);
	if ( p.status !== 0 ) {
		throw Error( p.stderr || p.stdout );
	}
	return p.stdout;
};
const fixture = ( p ) =>
	JSON.parse(
		php( 'tests/typing-fixture.php', {
			db,
			...p,
		} )
	);
const platform = path.resolve(
	root,
	'../oj-integration-rebuild/oj-platform/resources/ui'
);
let withPlatformJs = true,
	failReport = false;
const requests = [];
const server = http.createServer( async ( req, res ) => {
	const reply = ( body, status = 200, type = 'application/json' ) => {
		res.writeHead( status, {
			'Content-Type': type,
		} );
		res.end( type === 'application/json' ? JSON.stringify( body ) : body );
	};
	try {
		if ( platformAssets.instrument( req, res ) ) {
			return;
		}
		const u = new URL( req.url, 'http://localhost' );
		if ( u.pathname.startsWith( '/plugins/edu-games/' ) ) {
			const file = path.resolve(
				root,
				decodeURIComponent(
					u.pathname.slice( '/plugins/edu-games/'.length )
				)
			);
			if (
				! file.startsWith( root + path.sep ) ||
				! [ '.css', '.js', '.svg' ].includes( path.extname( file ) )
			) {
				return reply( {}, 404 );
			}
			return reply(
				fs.readFileSync( file ),
				200,
				{
					'.css': 'text/css',
					'.js': 'application/javascript',
					'.svg': 'image/svg+xml',
				}[ path.extname( file ) ]
			);
		}
		const api = /^\/api\/(\d+)\/edu-games\/v1(\/.*)$/.exec( u.pathname );
		if ( api ) {
			let body = {};
			if ( req.method === 'POST' ) {
				let raw = '';
				for await ( const chunk of req ) {
					raw += chunk;
				}
				body = JSON.parse( raw || '{}' );
			}
			requests.push( {
				path: api[ 2 ],
				method: req.method,
				body,
				query: Object.fromEntries( u.searchParams ),
			} );
			if (
				failReport &&
				api[ 2 ].endsWith( '/results' ) &&
				u.searchParams.get( 'export' ) === '1'
			) {
				return reply( {
					rows: [],
					pagination: {
						total: 1,
					},
				} );
			}
			if ( api[ 2 ].startsWith( '/progress/' ) ) {
				return reply( {
					records: {},
					bestScore: 0,
				} );
			}
			if ( api[ 2 ].startsWith( '/leaderboards/' ) ) {
				return reply( {
					leaderboard: [],
					pagination: {
						page: 1,
						perPage: 20,
						total: 0,
						totalPages: 1,
					},
				} );
			}
			const result = fixture( {
				actor: Number( api[ 1 ] ),
				method: req.method,
				path: api[ 2 ],
				query: Object.fromEntries( u.searchParams ),
				body,
			} );
			return result.error
				? reply(
						{
							message: result.error,
						},
						result.status
					)
				: reply( result.data );
		}
		const teacher = u.pathname === '/teacher',
			actor = teacher ? 1 : Number( u.searchParams.get( 'as' ) || 8 );
		const html = php( 'tests/browser-fixture.php', {
			game: teacher ? 'typing-evaluations' : 'code-typing',
			action: 'html',
			restPrefix: '/api/' + actor,
			userId: actor,
			withWorkbench: teacher,
		} );
		const css = teacher
			? [ 'resources/css/typing-evaluations.css' ]
			: [
					'blocks/code-typing/style.css',
					'assets/typing/entry.css',
					'assets/typing/verified.css',
					'assets/rankings/pager.css',
					'assets/shell/shell.css',
					'assets/shell/layouts.css',
				];
		const js = teacher
			? [ 'resources/js/typing-evaluations.js' ]
			: [
					'assets/rankings/pager.js',
					'assets/learning/progress.js',
					'assets/typing/entry.js',
					'assets/typing/verified.js',
					'blocks/code-typing/view.js',
					'assets/shell/shell.js',
				];
		const ui =
			teacher && withPlatformJs
				? '<script>' +
					fs.readFileSync(
						path.join( platform, 'js/oj-ui.js' ),
						'utf8'
					) +
					'</script>'
				: '';
		reply(
			'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>타이핑 보고서</title><style>' +
				fs.readFileSync(
					path.join( platform, 'css/oj-ui-system.css' ),
					'utf8'
				) +
				' body{margin:0;padding:20px;font-family:system-ui;background:var(--ojp-color-canvas,Canvas);color:var(--ojp-color-ink,CanvasText)}main{max-width:1120px;margin:auto}</style>' +
				css
					.map(
						( f ) =>
							'<link rel="stylesheet" href="/plugins/edu-games/' +
							f +
							'">'
					)
					.join( '' ) +
				'<main>' +
				html +
				'</main>' +
				ui +
				js
					.map(
						( f ) =>
							'<script src="/plugins/edu-games/' +
							f +
							'"></script>'
					)
					.join( '' ) +
				'</html>',
			200,
			'text/html; charset=utf-8'
		);
	} catch ( error ) {
		console.error( error );
		reply(
			{
				message: error.message,
			},
			500
		);
	}
} );
async function main() {
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	const url = 'http://127.0.0.1:' + server.address().port;
	const browser = await chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
		headless: true,
	} );
	let checks = 0;
	const check = ( ok, m ) => {
		assert( ok, m );
		checks++;
	};
	try {
		const contexts = fixture( {
			actor: 1,
			path: '/reports/contexts',
		} )
			.data.items.filter( ( i ) => i.type === 'group' )
			.slice( 0, 1 )
			.map( ( { type, id, label, revision } ) => ( {
				type,
				id,
				label,
				revision,
			} ) );
		const sample = fixture( {
			actor: 1,
			path: '/typing/catalog',
		} ).data.samples.find( ( s ) => s.language === 'python' );
		const rubric = [
			{
				metric: 'effectiveCpm',
				label: '속도',
				levels: [
					{
						min: 0,
						points: 0,
					},
					{
						min: 100,
						points: 5,
					},
				],
			},
			{
				metric: 'inputAccuracy',
				label: '정확도',
				levels: [
					{
						min: 0,
						points: 0,
					},
					{
						min: 90,
						points: 5,
					},
				],
			},
		];
		const created = fixture( {
			actor: 1,
			method: 'POST',
			path: '/typing/evaluations',
			body: {
				title: '보고서 점검 평가',
				language: 'python',
				durationSeconds: 60,
				minAccuracy: 95,
				maxAttempts: 2,
				sampleIds: [ sample.id ],
				contexts,
				rubric,
			},
		} );
		assert( ! created.error, created.error );
		const id = created.data.evaluation.id;
		fixture( {
			actor: 1,
			method: 'POST',
			path: '/typing/evaluations/' + id + '/status',
			body: {
				status: 'open',
			},
		} );
		fixture( {
			actor: 1,
			action: 'seed-report',
			evaluationId: id,
		} );
		const page = await browser.newPage( {
			viewport: {
				width: 1366,
				height: 900,
			},
			colorScheme: 'light',
		} );
		const errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		page.on( 'console', ( m ) => {
			if ( m.type() === 'error' ) {
				errors.push( m.text() );
			}
		} );
		await page.goto( url + '/teacher' );
		await page
			.locator( `[data-project=overview][data-id="${ id }"]` )
			.click();
		await page
			.locator( '[data-assessment-steps] [data-stage=evaluate]' )
			.click();
		await page.locator( '[data-participant-row]' ).first().waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-count]' ).innerText()
			).includes( '선택 0명 / 전체 30명' ),
			'count shows selection and total'
		);
		const rows = page.locator(
			'[data-participant-row][data-result-state=finished]'
		);
		const ids = await rows.evaluateAll( ( list ) =>
			list
				.filter( ( el ) => ! el.innerText.includes( '전송 확인' ) )
				.slice( 0, 3 )
				.map( ( el ) => Number( el.dataset.userId ) )
		);
		for ( const uid of ids.slice( 0, 2 ) ) {
			await page.locator( `[data-select-user="${ uid }"]` ).check();
		}
		check(
			(
				await page.locator( '[data-field=bulk-count]' ).innerText()
			).includes( '선택 2명' ),
			'checked learners counted'
		);
		// Score approval for two checked learners (OJP.confirm from the platform)
		await page.locator( '[data-action=bulk-score]' ).click();
		const sheet = page.locator( '.ojp-sheet' );
		await sheet.waitFor();
		check(
			( await sheet.innerText() ).includes( '대상 2명, 건너뜀 0명' ),
			'confirmation states targets and skips'
		);
		await sheet
			.getByRole( 'button', {
				name: '점수 일괄 승인',
			} )
			.click();
		await page
			.locator(
				'[data-field=bulk-dialog][open] [data-field=bulk-summary]'
			)
			.waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-summary]' ).innerText()
			).includes( '처리 2명' ),
			'per-learner result after score approval'
		);
		await page
			.locator( '[data-field=bulk-dialog] [data-field=bulk-cancel]' )
			.click();
		await page.waitForFunction(
			() =>
				document.querySelectorAll(
					'.ete-review-cell .ojp-status-badge--success'
				).length === 2
		);
		const writes = requests.filter( ( r ) => r.method === 'POST' ).length;
		await page
			.locator( '[data-assessment-steps] [data-stage=results]' )
			.click();
		await page.locator( '[data-report-row]' ).first().waitFor();
		await page.waitForFunction(
			() =>
				document
					.querySelector( '[data-field=report-students]' )
					.getAttribute( 'aria-busy' ) === 'false'
		);
		check(
			( await page.locator( '[data-report-row]' ).count() ) === 30 &&
				requests.filter( ( r ) => r.method === 'POST' ).length ===
					writes,
			'actual report step loads full authorized roster without writes'
		);
		check(
			! requests.some( ( r ) => r.path.endsWith( '/original' ) ),
			'report entry does not preload student originals'
		);
		check(
			await page
				.locator( '[data-field=publish-button]' )
				.evaluate( ( el ) => ! el.disabled ),
			'publish reachable from report'
		);
		await page.locator( `[data-select-report="${ ids[ 0 ] }"]` ).check();
		await page.locator( '[data-action=bulk-feedback]' ).click();
		await page.locator( '[data-field=bulk-dialog][open]' ).waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-dialog]' ).innerText()
			).includes( '작성한 피드백 없음' ),
			'feedback approval skips learners without feedback'
		);
		await page.keyboard.press( 'Escape' );
		check(
			await page
				.locator( '[data-action=bulk-feedback]' )
				.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
			'closing the result returns focus to its button'
		);
		// Write feedback in the learner detail
		await page
			.locator(
				`[data-action=report-student][data-user-id="${ ids[ 0 ] }"]`
			)
			.click();
		await page.locator( '[data-review-field=feedback]' ).waitFor();
		await page
			.locator( '[data-review-field=feedback]' )
			.fill( '<b>정확</b>하게 입력했어요.' );
		await page
			.locator( '[data-review-field=strengths]' )
			.fill( '오타를 바로 고침' );
		await page
			.locator( '[data-review-field=nextSteps]' )
			.fill( '속도 올리기' );
		await page
			.locator( '[data-review-field=overall]' )
			.fill( '잘했습니다.' );
		await page.locator( '[data-action=review-save]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=review-status]' )
				.textContent.includes( '저장했습니다' )
		);
		await page.screenshot( {
			path: path.join( out, 'review-editor-1366.png' ),
		} );
		await page
			.locator( '[data-note-field=noteBasis]' )
			.fill( '오류를 찾아 수정하는 과정을 교사가 확인함.' );
		await page
			.locator( '[data-note-field=note]' )
			.fill( '입력 오류를 찾아 수정하고 정확성을 높임.' );
		await page.locator( '[data-action=note-save]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=note-status]' )
				.textContent.includes( '저장했습니다' )
		);
		check(
			(
				await page.locator( '[data-field=note-counter]' ).innerText()
			).includes( '/ 500자' ),
			'note length counter'
		);
		await page.locator( '[data-action=bulk-feedback]' ).click();
		await page.locator( '.ojp-sheet' ).waitFor();
		await page
			.locator( '.ojp-sheet' )
			.getByRole( 'button', {
				name: '피드백 일괄 승인',
			} )
			.click();
		await page
			.locator(
				'[data-field=bulk-dialog][open] [data-field=bulk-summary]'
			)
			.waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-summary]' ).innerText()
			).includes( '처리 1명' ),
			'feedback approved for the written learner'
		);
		await page
			.locator( '[data-field=bulk-dialog] [data-field=bulk-cancel]' )
			.click();
		await page.locator( '[data-action=approve-note]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=note-status]' )
				?.textContent.includes( '특기사항 승인했습니다' )
		);
		const detail = () =>
			fixture( {
				actor: 1,
				path: `/typing/evaluations/${ id }/attempts`,
				query: {
					userId: String( ids[ 0 ] ),
				},
			} ).data;
		check(
			detail().review.noteApproved &&
				detail().review.feedbackApproved &&
				detail().review.scoreApproved &&
				! detail().review.published,
			'note approval independent from score, feedback and publication'
		);
		if (
			await page
				.locator( '[data-action=clear-selection]:visible' )
				.count()
		) {
			await page
				.locator( '[data-action=clear-selection]:visible' )
				.click();
		}
		// Publish everyone with a record: unapproved learners are skipped, score-only is announced
		await page.locator( '[data-field=publish-button]' ).click();
		await page.locator( '[data-field=bulk-dialog][open]' ).waitFor();
		const publishText = await page
			.locator( '[data-field=bulk-body]' )
			.innerText();
		check(
			publishText.includes( '대상 2명' ) &&
				publishText.includes( '점수 미승인' ) &&
				publishText.includes(
					'1명은 피드백이 승인되지 않아 점수만 공개'
				),
			'publish confirmation explains skips and score-only learners'
		);
		check(
			! ( await page
				.locator( '[data-publish-option=includeNotes]' )
				.isChecked() ),
			'approved notes remain default hidden'
		);
		await page.locator( '[data-field=bulk-confirm]' ).click();
		await page
			.locator(
				'[data-field=bulk-dialog][open] [data-field=bulk-summary]'
			)
			.waitFor();
		await page
			.locator( '[data-field=bulk-dialog] [data-field=bulk-cancel]' )
			.click();
		const learner = fixture( {
				actor: ids[ 0 ],
				path: '/typing/evaluations/' + id + '/self',
			} ).data.evaluation,
			other = fixture( {
				actor: ids[ 1 ],
				path: '/typing/evaluations/' + id + '/self',
			} ).data.evaluation;
		check(
			learner.teacherReview?.feedback === '정확하게 입력했어요.' &&
				! learner.teacherReview.note &&
				other.teacherReview === null &&
				other.result,
			'only approved selected fields reach learner; automatic result unchanged'
		);
		await page
			.locator( '[data-review-field=feedback]' )
			.fill( '수정한 피드백' );
		await page.locator( '[data-action=review-save]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=review-status]' )
				.textContent.includes( '저장했습니다' )
		);
		check(
			! detail().review.feedbackApproved &&
				detail().review.publishState === 'changed' &&
				detail().review.noteApproved,
			'edit invalidates only feedback approval'
		);
		check(
			fixture( {
				actor: ids[ 0 ],
				path: `/typing/evaluations/${ id }/self`,
			} ).data.evaluation.teacherReview.feedback ===
				'정확하게 입력했어요.',
			'unpublished edits cannot replace released snapshot'
		);
		await page.locator( '[data-action=approve-feedback]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=review-status]' )
				?.textContent.includes( '피드백 승인했습니다' )
		);
		check(
			fixture( {
				actor: ids[ 0 ],
				path: `/typing/evaluations/${ id }/self`,
			} ).data.evaluation.teacherReview.feedback ===
				'정확하게 입력했어요.',
			'approval alone does not publish'
		);
		await page.locator( '[data-action=publish-one]' ).click();
		await page.locator( '[data-publish-option=includeNotes]' ).check();
		await page.waitForFunction(
			() =>
				! document.querySelector( '[data-field=bulk-confirm]' ).disabled
		);
		await page.locator( '[data-field=bulk-confirm]' ).click();
		await page.locator( '[data-field=bulk-summary]' ).waitFor();
		await page.locator( '[data-field=bulk-cancel]' ).click();
		const republished = fixture( {
			actor: ids[ 0 ],
			path: `/typing/evaluations/${ id }/self`,
		} ).data.evaluation;
		check(
			republished.teacherReview.feedback === '수정한 피드백' &&
				republished.teacherReview.note ===
					'입력 오류를 찾아 수정하고 정확성을 높임.' &&
				JSON.stringify( republished.result ) ===
					JSON.stringify( learner.result ),
			'explicit republish includes approved note and never changes automatic score'
		);
		await page
			.locator( '[data-note-field=noteBasis]' )
			.fill( '추가 관찰 근거' );
		await page.locator( '[data-action=note-save]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=note-status]' )
				.textContent.includes( '저장했습니다' )
		);
		check(
			detail().review.noteRecheck &&
				! detail().review.noteApproved &&
				detail().review.feedbackApproved,
			'basis edit requires note recheck without touching feedback'
		);
		await page
			.locator( '[data-review-field=feedback]' )
			.fill( '저장하지 않은 문구' );
		await page.locator( '[data-action=report-next]' ).click();
		await page.locator( '.ojp-sheet' ).waitFor();
		await page
			.locator( '.ojp-sheet' )
			.getByRole( 'button', {
				name: '취소',
				exact: true,
			} )
			.click();
		check(
			( await page
				.locator( '[data-review-field=feedback]' )
				.inputValue() ) === '저장하지 않은 문구',
			'cancel navigation preserves unsaved text'
		);
		await page.locator( '[data-action=report-next]' ).click();
		await page
			.locator( '.ojp-sheet' )
			.getByRole( 'button', {
				name: '변경 버리고 이동',
			} )
			.click();
		await page.waitForFunction(
			( idLocal ) =>
				document.querySelector( '[data-field=report-student-title]' )
					.textContent !== idLocal,
			await page
				.locator(
					`[data-action=report-student][data-user-id="${ ids[ 0 ] }"] strong`
				)
				.innerText()
		);
		await page.locator( '[data-report-search]' ).fill( String( ids[ 0 ] ) );
		check(
			( await page.locator( '[data-report-row]' ).count() ) === 1,
			'name/ID search filters the actual report list'
		);
		await page.locator( '[data-report-filter]' ).selectOption( 'feedback' );
		check(
			( await page.locator( '[data-report-row]' ).count() ) === 0,
			'approval-state filter uses saved state'
		);
		await page.locator( '[data-report-filter]' ).selectOption( 'all' );
		await page.locator( '[data-select-report-all]' ).check();
		check(
			(
				await page.locator( '[data-field=report-count]' ).innerText()
			).includes( '선택 1명' ),
			'select visible report students'
		);
		await page.locator( '[data-report-search]' ).fill( '' );
		await page.locator( '[data-action=clear-selection]:visible' ).click();
		check(
			( await page.locator( '[data-select-report]:checked' ).count() ) ===
				0,
			'clear selection keeps native report checkboxes and bulk target state synchronized'
		);
		// Print: one A4 page per learner
		for ( const uid of ids ) {
			await page.locator( `[data-select-report="${ uid }"]` ).check();
		}
		await page.evaluate( () => {
			window.print = () => {};
		} );
		await page.locator( '[data-action=print-reports]' ).click();
		await page
			.locator( '[data-ojp-print-root] .ojp-report-sheet' )
			.first()
			.waitFor( {
				state: 'attached',
			} );
		const sheets = await page
			.locator( '[data-ojp-print-root] .ojp-report-sheet' )
			.count();
		const first = await page
			.locator( '[data-ojp-print-root] .ojp-report-sheet' )
			.first()
			.evaluate( ( el ) =>
				[ ...el.querySelectorAll( 'h3' ) ]
					.map( ( h ) => h.textContent )
					.join( '|' )
			);
		check(
			sheets === 3 && first === '피드백|잘한 점|다음에 해볼 것|종합 의견',
			'three standard sheets in the standard section order'
		);
		check(
			(
				await page.locator( '[data-ojp-print-root]' ).innerText()
			).includes( '<b>정확</b>' ) === false,
			'sheet text escaped and sanitized'
		);
		await page.emulateMedia( {
			media: 'print',
		} );
		const pdf = await page.pdf( {
			format: 'A4',
			path: path.join( out, 'reports.pdf' ),
		} );
		await page.emulateMedia( {
			media: 'screen',
		} );
		const pages = (
			pdf.toString( 'latin1' ).match( /\/Type\s*\/Page[^s]/g ) || []
		).length;
		check( pages === 3, 'printed pages equal learner count: ' + pages );
		await page.evaluate( () =>
			window.dispatchEvent( new Event( 'afterprint' ) )
		);
		check(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			),
			'1366 light: no horizontal overflow'
		);
		await page.screenshot( {
			path: path.join( out, 'report-1366-light.png' ),
			fullPage: true,
		} );
		// 390 dark
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.emulateMedia( {
			colorScheme: 'dark',
		} );
		await page.reload();
		await page.locator( '[data-report-row]' ).first().waitFor();
		check(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			),
			'390 dark: no horizontal overflow'
		);
		const bar = await page
			.locator( '[data-field=report-bar]' )
			.evaluate( ( el ) =>
				[ ...el.querySelectorAll( 'button:not([hidden])' ) ].every(
					( b ) => {
						const r = b.getBoundingClientRect();
						return r.left >= 0 && r.right <= innerWidth;
					}
				)
			);
		check( bar, '390 dark: bulk buttons are not clipped' );
		await page.screenshot( {
			path: path.join( out, 'report-390-dark.png' ),
			fullPage: true,
		} );
		await page
			.locator(
				`[data-action=report-student][data-user-id="${ ids[ 0 ] }"]`
			)
			.click();
		await page.locator( '[data-review-field=feedback]' ).waitFor();
		check(
			await page
				.locator( '[data-field=report-panel]' )
				.evaluate(
					( el ) =>
						el.getBoundingClientRect().right <= innerWidth + 1 &&
						el.scrollWidth <= el.clientWidth + 1
				),
			'390 dark: report editor fits'
		);
		await page.screenshot( {
			path: path.join( out, 'review-editor-390-dark.png' ),
		} );
		failReport = true;
		await page.locator( '[data-action=refresh-results]:visible' ).click();
		await page.locator( '[data-action=retry-report]' ).waitFor();
		check(
			( await page
				.locator( '[data-action=print-reports]' )
				.isDisabled() ) &&
				( await page.locator( '[data-report-row]' ).count() ) === 0,
			'incomplete response clears stale roster and blocks print'
		);
		failReport = false;
		await page.locator( '[data-action=retry-report]' ).click();
		await page.locator( '[data-report-row]' ).first().waitFor();
		// Older platform: no OJP helpers, add-on dialog confirms
		withPlatformJs = false;
		await page.setViewportSize( {
			width: 1366,
			height: 900,
		} );
		await page.emulateMedia( {
			colorScheme: 'light',
		} );
		await page.goto(
			url + '/teacher?evaluation=' + id + '&stage=evaluate'
		);
		await page.locator( '[data-participant-row]' ).first().waitFor();
		await page.locator( `[data-select-user="${ ids[ 2 ] }"]` ).check();
		await page.locator( '[data-action=bulk-score]' ).click();
		await page
			.locator(
				'[data-field=bulk-dialog][open] [data-field=bulk-confirm]:visible'
			)
			.waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-body]' ).innerText()
			).includes( '대상 1명' ),
			'fallback dialog confirmation'
		);
		await page.locator( '[data-field=bulk-confirm]' ).click();
		await page.locator( '[data-field=bulk-summary]' ).waitFor();
		check(
			(
				await page.locator( '[data-field=bulk-summary]' ).innerText()
			).includes( '처리 1명' ),
			'fallback dialog completes'
		);
		await page
			.locator( '[data-field=bulk-dialog] [data-field=bulk-cancel]' )
			.click();
		// Learner screen shows the four sections with the same titles
		const student = await browser.newPage( {
			viewport: {
				width: 390,
				height: 844,
			},
			colorScheme: 'dark',
		} );
		student.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await student.goto( url + '/?as=' + ids[ 0 ] + '&evaluation=' + id );
		await student.locator( '[data-teacher-review]' ).first().waitFor();
		check(
			(
				await student
					.locator( '[data-teacher-review]' )
					.first()
					.innerText()
			).includes( '다음에 해볼 것' ) &&
				( await student.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				) ),
			'learner sees published feedback without overflow'
		);
		await student.screenshot( {
			path: path.join( out, 'student-feedback-390-dark.png' ),
			fullPage: true,
		} );
		check( ! errors.length, 'no console errors: ' + errors.join( ' | ' ) );
	} finally {
		await browser.close();
		server.close();
		if ( fs.existsSync( db ) ) {
			fs.unlinkSync( db );
		}
	}
	console.log(
		checks +
			' typing D-017 real-entry browser checks passed; previews ' +
			out
	);
}
main().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
