const {
	measureWorkbar,
	resultTool,
	studentChecks,
} = require( './typing-workbar.cjs' );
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
	out = path.resolve( root, '../_notes/tmp/typing-verified' );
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
let fault = false;
const fixture = ( p ) =>
	JSON.parse(
		php( 'tests/typing-fixture.php', {
			db,
			...p,
		} )
	);
const server = http.createServer( async ( req, res ) => {
	const reply = ( body, status = 200, type = 'application/json' ) => {
		res.writeHead( status, {
			'Content-Type': type,
		} );
		res.end( type === 'application/json' ? JSON.stringify( body ) : body );
	};
	try {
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
			if ( fault && api[ 2 ] === '/typing/runs/update' ) {
				fault = false;
				return reply(
					{
						message: '응답 연결 오류',
					},
					503
				);
			}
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
			hub = u.pathname === '/hub',
			actor = teacher ? 1 : 7;
		const html = php( 'tests/browser-fixture.php', {
			game: ( () => {
				if ( teacher ) {
					return 'typing-evaluations';
				}
				if ( hub ) {
					return 'public-game-hub';
				}
				return 'code-typing';
			} )(),
			action: 'html',
			restPrefix: '/api/' + actor,
			userId: actor,
			withWorkbench: teacher,
		} );
		const css = ( () => {
			if ( teacher ) {
				return [ 'resources/css/typing-evaluations.css' ];
			}
			if ( hub ) {
				return [
					'resources/css/public-hub.css',
					'assets/typing/entry.css',
				];
			}
			return [
				'blocks/code-typing/style.css',
				'assets/typing/entry.css',
				'assets/typing/verified.css',
				'assets/rankings/pager.css',
				'assets/shell/shell.css',
				'assets/shell/layouts.css',
			];
		} )();
		const js = ( () => {
			if ( teacher ) {
				return [ 'resources/js/typing-evaluations.js' ];
			}
			if ( hub ) {
				return [ 'assets/typing/entry.js' ];
			}
			return [
				'assets/rankings/pager.js',
				'assets/learning/progress.js',
				'assets/typing/entry.js',
				'assets/typing/verified.js',
				'blocks/code-typing/view.js',
				'assets/shell/shell.js',
			];
		} )();
		const platform = path.resolve(
			root,
			'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'
		);
		reply(
			'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>코드 타이핑 검정 미리보기</title><style>' +
				fs.readFileSync( platform, 'utf8' ) +
				' body{margin:0;padding:20px;font-family:system-ui}main{max-width:1120px;margin:auto}</style>' +
				css
					.map(
						( f ) =>
							'<link rel="stylesheet" href="/plugins/edu-games/' +
							f +
							'">'
					)
					.join( '' ) +
				'<body class="ojp-app"><nav><a href="/hub">게임 허브</a> · <a href="/">학생 검정</a> · <a href="/teacher">교사 평가 운영</a></nav><main>' +
				html +
				'</main>' +
				js
					.map(
						( f ) =>
							'<script src="/plugins/edu-games/' +
							f +
							'"></script>'
					)
					.join( '' ) +
				'</body></html>',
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
	console.log( 'Typing preview ' + url );
	if ( process.env.TYPING_PREVIEW ) {
		console.log( 'Preview DB ' + db );
		return;
	}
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
		const page = await browser.newPage( {
			viewport: {
				width: 1280,
				height: 900,
			},
			acceptDownloads: true,
		} );
		const errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto( url + '/teacher' );
		await measureWorkbar( page, 'teacher-list' );
		await page.locator( '[data-action=new]' ).click();
		await measureWorkbar( page, 'teacher-edit' );
		await page
			.locator( '[name=version]' )
			.selectOption( 'typing-verified-v3' );
		const examTitle =
			'두 반 공통 타이핑 평가 ' +
			'코드 정확도와 입력 속도 '.repeat( 7 ).trim();
		await page.locator( '[name=title]' ).fill( examTitle );
		await page.locator( '[name=durationSeconds]' ).selectOption( '60' );
		const speed = page.locator( '[data-rubric-metric=effectiveCpm]' ),
			acc = page.locator( '[data-rubric-metric=inputAccuracy]' );
		check(
			( await page.locator( '[data-rubric-enable]:checked' ).count() ) ===
				0 && ! ( await page.locator( '[data-level]' ).count() ),
			'legacy/new rubric is opt-in without implicit defaults'
		);
		await speed.locator( '[data-rubric-enable]' ).check();
		await acc.locator( '[data-rubric-enable]' ).check();
		await speed.locator( '[data-label]' ).fill( '한글 속도' );
		await acc.locator( '[data-label]' ).fill( '정확도, "상"' );
		await speed.locator( '[data-min]' ).nth( 1 ).fill( '0' );
		await page.locator( '[data-action=editor-next]' ).click();
		check(
			( await speed.isVisible() ) &&
				! ( await speed
					.locator( '[data-min]' )
					.nth( 1 )
					.evaluate( ( el ) => el.checkValidity() ) ),
			'duplicate lower bounds block progression'
		);
		await speed.locator( '[data-min]' ).nth( 1 ).fill( '101.5' );
		await acc.locator( '[data-action=rubric-add]' ).click();
		await acc.locator( '[data-min]' ).last().fill( '99.5' );
		await acc.locator( '[data-points]' ).last().fill( '8' );
		await acc.locator( '[data-action=rubric-remove]' ).last().click();
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.screenshot( {
			path: path.join( out, 'rubric-editor-mobile.png' ),
			fullPage: true,
		} );
		check(
			await speed.locator( '[data-rubric-enable]' ).evaluate( ( el ) => {
				const range = document.createRange();
				range.selectNodeContents( el.parentElement.lastChild );
				const text = range.getBoundingClientRect(),
					box = el.getBoundingClientRect();
				return (
					box.width <= 24 &&
					box.right <= text.right &&
					box.top < text.bottom &&
					text.top < box.bottom
				);
			} ),
			'checkbox stays beside its Korean metric label'
		);
		check(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			),
			'rubric editor fits mobile'
		);
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.locator( '[data-action=editor-next]' ).click();
		check(
			await page
				.locator( '[data-stage=design]' )
				.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
			'next moves keyboard focus to the visible design step'
		);
		const sheet = page.locator( '#ete-deploy-sheet' ),
			targets = page.locator( '[data-action=open-targets]' );
		check(
			! ( await page
				.locator( '[data-view=create] [data-context-index]' )
				.count() ),
			'group checklist is not inline in the editor'
		);
		await targets.click();
		await sheet.waitFor( {
			state: 'visible',
		} );
		await page.locator( '[data-context-index="0"]' ).waitFor();
		await page.locator( '[data-context-index="0"]' ).check();
		await page.keyboard.press( 'Escape' );
		check(
			! ( await sheet.evaluate( ( el ) => el.open ) ) &&
				( await targets.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				) ),
			'Esc closes the deploy sheet and returns focus to its opener'
		);
		check(
			(
				await page.locator( '[data-field=target-summary]' ).innerText()
			).includes( '고르지 않았' ),
			'cancelled sheet does not change the selected groups'
		);
		await targets.click();
		await page.locator( '[data-context-index="0"]' ).check();
		await page.locator( '[data-context-index="1"]' ).check();
		check(
			(
				await sheet.evaluate( ( el ) =>
					[ ...el.querySelectorAll( 'fieldset legend,h3' ) ].map(
						( n ) => n.textContent.trim().split( ' ' )[ 0 ]
					)
				)
			).join( '>' ) === '그룹>기간>확인',
			'sheet order is group, period, confirm'
		);
		await page.locator( '[data-action=confirm-deploy]' ).click();
		check(
			! ( await sheet.evaluate( ( el ) => el.open ) ),
			'sheet confirm applies the selection'
		);
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=target-summary]' )
				?.textContent.includes( '그룹 2개' )
		);
		check(
			(
				await page.locator( '[data-field=target-summary]' ).innerText()
			).includes( '그룹 2개' ),
			'editor shows the chosen groups'
		);
		await page.locator( '[data-sample-id]' ).first().check();
		const steps = page.getByRole( 'navigation', {
			name: '평가 단계',
			exact: true,
		} );
		check(
			( await page.locator( '[data-ojp-workbar]:visible' ).count() ) ===
				1 &&
				( await steps
					.locator( '[aria-current=step]' )
					.textContent() ) === '활동 설계',
			'one workbar and one current stage'
		);
		await steps.locator( '[data-stage=criteria]' ).press( 'Enter' );
		await page.locator( '[data-action=editor-next]' ).click();
		check(
			( await page.locator( '[data-context-index="0"]' ).isChecked() ) &&
				( await page
					.locator( '[data-sample-id]' )
					.first()
					.isChecked() ),
			'stage navigation preserves draft selections'
		);
		check(
			await page.locator( '[data-context-index="0"]' ).isChecked(),
			'group selection survives a return to criteria'
		);
		await page.locator( '[data-field=create-submit]' ).click();
		await page.locator( '[data-field=results-title]' ).waitFor( {
			state: 'visible',
		} );
		check(
			await page.locator( '[data-action=change-status]' ).isHidden(),
			'Deployment action stays in its deployment stage after saving the draft'
		);
		const savedRubric = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/edit',
		} ).data.evaluation.rubric;
		check(
			savedRubric[ 0 ].label === '한글 속도' &&
				savedRubric[ 1 ].label === '정확도, "상"' &&
				savedRubric[ 0 ].levels[ 1 ].min === 101.5 &&
				savedRubric[ 0 ].levels[ 1 ].points === 3,
			'Korean labels and numeric (not string) thresholds/points persisted'
		);
		check(
			await page.locator( '[data-field=share-button]' ).isDisabled(),
			'draft evaluation cannot share a misleading active participation link'
		);
		await steps.locator( '[data-stage=overview]' ).click();
		await steps.locator( '[data-stage=deploy]' ).click();
		await page.locator( '[data-action=change-status]' ).click();
		await page.locator( '[data-field=deploy-confirm]:enabled' ).waitFor();
		check(
			( await page.locator( '[data-context-index="0"]' ).isChecked() ) &&
				( await page
					.locator( '[data-context-index="1"]' )
					.isChecked() ),
			'deploy sheet starts from the saved groups'
		);
		await page
			.locator( '.ojp-side-sheet__foot [data-action=cancel-deploy]' )
			.click();
		check(
			fixture( {
				actor: 1,
				path: '/typing/evaluations/1/overview',
			} ).data.evaluation.status === 'draft',
			'review and cancel in deployment do not open the assessment'
		);
		await page.locator( '[data-action=change-status]' ).click();
		await page.locator( '[data-action=confirm-deploy]:enabled' ).click();
		await page.waitForFunction(
			() =>
				document
					.querySelector( '[data-field=evaluation-status]' )
					.textContent.includes( '응시 가능' ) ||
				document
					.querySelector( '[data-field=status-button]' )
					.textContent.includes( '마감' )
		);
		await steps.locator( '[data-stage=results]' ).click();
		await page
			.locator(
				'[data-field=report-students] [data-action=report-student]'
			)
			.first()
			.waitFor();
		check(
			( await page
				.locator(
					'[data-field=report-bar] .ojp-button--primary:visible'
				)
				.count() ) === 1 &&
				( await page
					.locator( '[data-field=publish-button]' )
					.isVisible() ),
			'report has one primary action: 결과 일괄 공개'
		);
		check(
			(
				await page.locator( '[data-field=publish-button]' ).innerText()
			).trim() === '결과 일괄 공개' &&
				( await page
					.locator(
						'[data-field=report-bar] [data-action=print-reports]'
					)
					.isVisible() ),
			'D-017 report bar preserves printing and primary 결과 일괄 공개'
		);
		await steps.locator( '[data-stage=evaluate]' ).click();
		await page.locator( '[data-participant-row]' ).first().waitFor();
		check(
			( await page
				.locator( '[data-field=bulk-bar] [data-action=bulk-score]' )
				.isVisible() ) &&
				( await page.locator( '[data-field=report-bar]' ).isHidden() ),
			'D-017 score approval stays in evaluation; report approval and publication stay in reports'
		);
		check(
			! ( await page
				.locator( '[data-field=export-button]' )
				.evaluate( ( el ) =>
					el.classList.contains( 'ojp-button--primary' )
				) ) &&
				! ( await page
					.locator( '[data-field=share-button]' )
					.evaluate( ( el ) =>
						el.classList.contains( 'ojp-button--primary' )
					) ),
			'export and link copy are secondary'
		);
		check(
			( await steps.locator( 'button' ).count() ) === 7 &&
				! ( await steps.locator( '[data-stage=list]' ).count() ),
			'list is not a phase'
		);
		check(
			(
				await page.locator( '[data-field=summary]' ).innerText()
			).includes( '60' ),
			'teacher sees all assigned participants'
		);
		await measureWorkbar( page, 'teacher-results' );
		check(
			( await page
				.locator( '[data-field=result-tool-title]' )
				.textContent() ) === examTitle,
			'unabridged long title remains available in result tools'
		);
		await resultTool( page, 'publish-results' );
		await page.locator( '[data-field=publish-dialog][open]' ).waitFor();
		check(
			(
				await page.locator( '[data-field=publish-state]' ).innerText()
			).includes( '자동 채점' ),
			'결과 공개 explains the existing automatic disclosure rule'
		);
		const studentLink = await page
			.locator( '[data-field=student-link]' )
			.getAttribute( 'href' );
		check(
			new URL( studentLink ).searchParams.get( 'evaluation' ) === '1',
			'teacher receives a direct link to this evaluation'
		);
		await page
			.context()
			.grantPermissions( [ 'clipboard-read', 'clipboard-write' ], {
				origin: url,
			} );
		await page.locator( '[data-action=copy-student-link]' ).click();
		check(
			( await page.evaluate( () => navigator.clipboard.readText() ) ) ===
				studentLink,
			'teacher copies a working participation link'
		);
		await page.keyboard.press( 'Escape' );
		check(
			! ( await page
				.locator( '[data-field=publish-dialog]' )
				.evaluate( ( el ) => el.open ) ),
			'closing 공개 상태·참여 링크'
		);
		await page.screenshot( {
			path: path.join( out, 'teacher-desktop.png' ),
			fullPage: true,
		} );
		await page.goto( url + '/hub' );
		await page
			.locator( '[data-typing-entry-hub] [data-typing-assignment-card]' )
			.waitFor( {
				state: 'visible',
			} );
		const hubEntry = page.locator(
			'[data-typing-entry-hub] a.ete-student-action'
		);
		check(
			( await hubEntry.isVisible() ) &&
				( await hubEntry.boundingBox() ).y < 700,
			'hub shows a visible participation action before the games'
		);
		await page.screenshot( {
			path: path.join( out, 'hub-desktop.png' ),
			fullPage: true,
		} );
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.screenshot( {
			path: path.join( out, 'hub-mobile.png' ),
		} );
		check(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			),
			'hub evaluation entry fits mobile'
		);
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await hubEntry.click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' )?.__CodeTyping
					?.verified?.evaluation?.id === 1
		);
		await page.locator( '.ete-student-rubric-plan summary' ).click();
		check(
			(
				await page.locator( '.ete-student-rubric-plan' ).innerText()
			).includes( '101.5 이상: 3점' ),
			'student can inspect thresholds before the first input'
		);
		await page.locator( '.ete-student-rubric-plan summary' ).click();
		check(
			! ( await page.locator( '[data-rubric-result]' ).count() ),
			'no trial has no rubric score'
		);
		check(
			await page.evaluate( () => {
				const g =
					document.querySelector( '[data-code-typing]' ).__CodeTyping;
				return g.state.status === 'idle' && ! g.verified.remote;
			} ),
			'hub link opens the chosen frozen code without consuming an attempt or starting the clock'
		);
		await page.screenshot( {
			path: path.join( out, 'student-ready.png' ),
		} );
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.waitForTimeout( 150 );
		await page.screenshot( {
			path: path.join( out, 'student-ready-mobile.png' ),
		} );
		check(
			await page
				.locator( '.eg-focus-area' )
				.evaluate( ( el ) => el.scrollHeight <= el.clientHeight + 1 ),
			'mobile ready screen keeps the selected exam and typing area within the viewport ' +
				JSON.stringify(
					await page
						.locator( '.eg-focus-area' )
						.evaluate( ( area ) => ( {
							area: [ area.clientHeight, area.scrollHeight ],
							children: [
								...area.querySelectorAll(
									'.edu-game,.oj-typing-stream,.oj-typing-keyboard-dock,[data-field=keyboard]'
								),
							].map( ( node ) => ( {
								cls: node.className,
								rect: node.getBoundingClientRect().toJSON(),
								available: getComputedStyle(
									node
								).getPropertyValue( '--eg-typing-available' ),
							} ) ),
						} ) )
				)
		);
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.locator( '[data-typing-leave]' ).click();
		await page.locator( '[data-typing-evaluation]' ).first().waitFor( {
			state: 'visible',
		} );
		check(
			await page
				.locator( '[data-typing-evaluation]' )
				.first()
				.isVisible(),
			'student evaluation actions are visible without expanding text'
		);
		await page.screenshot( {
			path: path.join( out, 'student-entry.png' ),
			fullPage: true,
		} );
		await page.goto( studentLink );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' )?.__CodeTyping
					?.verified?.evaluation?.id === 1
		);
		check(
			await page.locator( '[data-field=language]' ).isHidden(),
			'direct link selects evaluation and removes unrelated practice settings'
		);
		check(
			fixture( {
				actor: 7,
				path: '/typing/assigned',
			} ).data.evaluations[ 0 ].attempts.length === 0,
			'opening and leaving evaluation previews does not consume attempts'
		);
		await page.locator( '[data-typing-leave]' ).click();
		await page.locator( '[data-typing-evaluation]' ).first().click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified.evaluation?.samples?.length > 0
		);
		check(
			await page.locator( '[data-typing-leave]' ).isVisible(),
			'student can leave a selected assessment before starting'
		);
		const input = page.locator( '[data-field=input]' );
		await input.focus();
		await input.fill( ' '.repeat( 20 ) );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified?.remote
		);
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		const values = () =>
			page.evaluate( () => {
				const g =
					document.querySelector( '[data-code-typing]' ).__CodeTyping;
				return {
					metrics: g.metrics(),
					remote: g.verified.remote,
					state: g.state,
				};
			} );
		let data = await values();
		check(
			data.metrics.cpm === 0 && data.metrics.samplesCompleted === 0,
			'space spam earns neither code speed nor completion'
		);
		await input.press( 'ControlOrMeta+a' );
		await input.press( 'Backspace' );
		const first = await page.evaluate( () =>
			Array.from(
				document
					.querySelector( '[data-code-typing]' )
					.__CodeTyping.currentSample().content
			)
				.slice( 0, 4 )
				.join( '' )
		);
		await input.pressSequentially( first, {
			delay: 70,
		} );
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		data = await values();
		check(
			data.remote.metrics.mistakes > 0 &&
				data.remote.metrics.inputAccuracy < 100,
			'correcting wrong input retains original mistakes on server'
		);
		fault = true;
		await input.pressSequentially( 'x' );
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
				.catch( () => {} )
		);
		const pending = await page.evaluate(
			() =>
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified.pending
		);
		check( !! pending, 'failed response keeps exact retry request' );
		check(
			await page.evaluate( () => {
				const v =
					document.querySelector( '[data-code-typing]' ).__CodeTyping
						.verified;
				return v.retryAt > performance.now();
			} ),
			'failed save backs off before retrying'
		);
		const retried = await page.evaluate( async () => {
			const v =
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified;
			const id = v.pending.requestId;
			v.retryAt = 0;
			await v.flush();
			return id;
		} );
		check(
			retried === pending.requestId,
			'retry resends the same request id'
		);
		data = await values();
		check(
			data.remote.revision === pending.revision + 1,
			'retry does not count an event twice'
		);
		const saved = {
			input: data.remote.input,
			mistakes: data.remote.metrics.mistakes,
			revision: data.remote.revision,
		};
		await page.reload();
		await page.locator( '[data-typing-assignment-toggle]' ).click();
		await page.locator( '[data-typing-resume]' ).first().waitFor( {
			state: 'visible',
		} );
		await page.locator( '[data-typing-resume]' ).first().click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified.remote?.status === 'running'
		);
		data = await values();
		check(
			data.remote.input === saved.input &&
				data.remote.metrics.mistakes === saved.mistakes &&
				data.remote.revision === saved.revision,
			'reload restores verified progress without erasing mistakes or adding an attempt'
		);
		await page.locator( '[data-typing-error-location]' ).click();
		check(
			await input.evaluate( ( el ) => el.selectionStart === 4 ),
			'first error action positions the editor at the mismatch'
		);
		await input.press( 'Delete' );
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		data = await values();
		check(
			data.remote.input === first &&
				data.remote.metrics.mistakes === saved.mistakes,
			'correcting an earlier position updates progress but retains mistakes'
		);
		check(
			await page.locator( '[data-typing-error-location]' ).isHidden(),
			'corrected stream no longer marks a remaining error'
		);
		await input.fill( 'x' + first.slice( 1 ) );
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		data = await values();
		check(
			data.remote.version === 'typing-verified-v3' &&
				data.remote.metrics.validCharacters === 2 &&
				data.metrics.validCharacters === 2 &&
				data.metrics.cpm > 0,
			'later correct code earns server and client CPM despite an earlier typo and prior space spam'
		);
		await page.screenshot( {
			path: path.join( out, 'student-desktop.png' ),
		} );
		for ( const width of [ 390, 834 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 390 ? 844 : 1112,
			} );
			await page.waitForTimeout( 120 );
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'no horizontal overflow ' + width
			);
			await page.screenshot( {
				path: path.join( out, 'student-' + width + '.png' ),
			} );
		}
		await input.fill( first );
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		await input.pressSequentially( 'x' );
		fixture( {
			action: 'expire',
			actor: 7,
			token: data.remote.token,
			settle: true,
		} );
		await page.evaluate( () => {
			const g =
				document.querySelector( '[data-code-typing]' ).__CodeTyping;
			g.verified.deadline = performance.now() - 1;
			return g.verified.finish();
		} );
		data = await values();
		check(
			data.state.status === 'finished' &&
				data.remote.status === 'finished',
			'server confirms finished evaluation'
		);
		check(
			data.remote.lateBatch && data.remote.input === first,
			'server-finalized result recovers without adding an unconfirmed late edit'
		);
		check(
			! data.remote.metrics.qualified,
			'low accuracy result is preserved as unqualified'
		);
		await page.locator( '[data-student-final-result]' ).waitFor();
		const ownResult = fixture( {
			actor: 7,
			path: '/typing/evaluations/1/self',
		} ).data;
		check(
			ownResult.evaluation.result.rubricResult?.total === 0,
			'verified low results are scored zero, not null'
		);
		await page
			.locator( '[data-student-final-result] [data-rubric-result]' )
			.waitFor();
		check(
			(
				await page
					.locator(
						'[data-student-final-result] [data-rubric-result]'
					)
					.innerText()
			).includes( '루브릭 0 / 10점' ),
			'student sees true zero on completion'
		);
		const personalDownload = page.waitForEvent( 'download' );
		await page
			.locator( '[data-student-final-result] [data-typing-download]' )
			.click();
		const ownCsv = fs.readFileSync(
			await ( await personalDownload ).path(),
			'utf8'
		);
		check(
			ownCsv.includes( '"정확도, ""상"" 점수"' ) &&
				ownCsv.includes( '"김하늘"' ) &&
				ownCsv.trimEnd().endsWith( '"0","10","0","5","0","5"' ),
			'student CSV exports Korean names/quoted criteria and numeric zero'
		);
		check(
			( await page
				.locator( '[data-student-final-result] [data-student-cpm]' )
				.innerText() ) ===
				data.remote.metrics.effectiveCpm.toLocaleString( 'ko-KR', {
					maximumFractionDigits: 0,
				} ),
			'finished student panel shows rounded server-confirmed CPM immediately'
		);
		check(
			(
				await page.locator( '[data-student-final-result]' ).innerText()
			).includes( '정확도 미달' ),
			'completion and accuracy criterion remain distinct in student result'
		);
		check(
			( await page.locator( '.oj-typing-stats' ).isHidden() ) &&
				( await page.locator( '.oj-typing-stream-panel' ).isHidden() ),
			'saved result removes duplicate seven-item stats and code clutter'
		);
		await page.locator( '[data-student-final-result]' ).press( 'Space' );
		check(
			await page.locator( '[data-student-final-result]' ).isVisible(),
			'space does not clear or restart a formal result'
		);
		for ( const width of [ 834, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 834 ? 1112 : 844,
			} );
			await page.waitForTimeout( 80 );
			check(
				await page
					.locator( '.eg-focus-area' )
					.evaluate(
						( el ) => el.scrollHeight <= el.clientHeight + 1
					),
				'student final result fits focused viewport ' + width
			);
			if ( width === 390 ) {
				await page.screenshot( {
					path: path.join( out, 'student-result-mobile.png' ),
				} );
			}
		}
		await page.locator( '[data-typing-review]' ).click();
		check(
			await page.locator( '.oj-typing-stream-panel' ).isVisible(),
			'student can inspect saved code without restarting the assessment'
		);
		await page.locator( '[data-typing-review]' ).click();
		await page.locator( '[data-typing-leave]' ).click();
		check(
			await page
				.locator(
					'[data-typing-assignment-card="1"] [data-student-cpm]'
				)
				.isVisible(),
			'finished assessment metrics are visible without expanding history'
		);
		await page.reload();
		await page.locator( '[data-typing-assignment-toggle]' ).click();
		await page
			.locator(
				'[data-typing-assignment-card="1"][data-participation=finished]'
			)
			.waitFor();
		check(
			( await page
				.locator(
					'[data-typing-assignment-card="1"] [data-student-cpm]'
				)
				.innerText() ) ===
				data.remote.metrics.effectiveCpm.toLocaleString( 'ko-KR', {
					maximumFractionDigits: 0,
				} ),
			'student results persist after reload'
		);
		await page.goto( url + '/hub' );
		await page
			.locator( '[data-typing-entry-hub] .ete-hub-result' )
			.waitFor();
		check(
			(
				await page
					.locator(
						'[data-typing-assignment-card="1"] .ete-hub-result'
					)
					.innerText()
			).includes( '입력 정확도' ),
			'hub continues to show own results when no attempts remain'
		);
		const teacherReads = [],
			capture = ( req ) =>
				teacherReads.push( new URL( req.url() ).pathname );
		page.on( 'request', capture );
		await page.goto( url + '/teacher' );
		await page.locator( 'a[data-project=overview]' ).first().click();
		await page.locator( '[data-field=overview] dd' ).first().waitFor();
		const passages = page
			.locator( '[data-field=overview] dt' )
			.filter( {
				hasText: '평가 지문',
			} )
			.locator( '..' )
			.locator( 'dd' );
		check(
			(
				await page.locator( '[data-field=overview]' ).innerText()
			).includes( '최대 1회' ) &&
				( await passages.innerText() ).length > 0,
			'title opens the saved conditions and ordered passages'
		);
		for ( const width of [ 1366, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: 900,
			} );
			const tops = await steps
				.locator( 'button' )
				.evaluateAll( ( items ) =>
					items.map( ( b ) => b.getBoundingClientRect().top )
				);
			check(
				tops.length === 7 && new Set( tops ).size === 1,
				'visible single-row phase rail at ' + width
			);
			check(
				await steps.evaluate( ( nav ) => {
					const r = nav.getBoundingClientRect(),
						cur = nav
							.querySelector( '[aria-current=step]' )
							.getBoundingClientRect();
					return (
						r.right <= innerWidth + 1 &&
						document.documentElement.scrollWidth <=
							innerWidth + 1 &&
						[ ...nav.children ].every(
							( b ) => b.offsetHeight > 0
						) &&
						cur.left >= r.left - 1 &&
						cur.right <= r.right + 1
					);
				} ),
				'phase rail scrolls inside the page and keeps the current phase visible at ' +
					width
			);
		}
		await page.goBack();
		const countLink = page.locator( 'a[data-project=receipts]' ).first();
		check(
			( await countLink.innerText() ) === '제출 1명',
			'count link is separate and scoped'
		);
		const rosterResponse = page.waitForResponse(
			( r ) =>
				new URL( r.url() ).pathname.endsWith( '/1/receipts' ) && r.ok()
		);
		await countLink.click();
		const { rows: receiptRows } = await ( await rosterResponse ).json();
		const receipt = page.locator( '.ete-receipts li' ).first(),
			original = receipt.getByRole( 'button', {
				name: '김하늘 원문 열기',
			} );
		await original.press( 'Enter' );
		await receipt.locator( 'pre' ).waitFor();
		check(
			( await receipt.locator( 'pre' ).textContent() ) === first &&
				( await page
					.locator( '.ete-receipts [aria-expanded=true]' )
					.count() ) === 1,
			'same row opens the server-accepted text, without the late edit'
		);
		check(
			( await page
				.locator( '.ete-receipts li' )
				.nth( 1 )
				.getByRole( 'button' )
				.count() ) === 0,
			'unsubmitted learner has no original'
		);
		check(
			( await receipt.locator( 'time' ).getAttribute( 'datetime' ) ) ===
				receiptRows[ 0 ].submittedAt.replace( ' ', 'T' ) + 'Z' &&
				( await receipt.locator( 'time' ).innerText() ).trim() !== '',
			'visible date is backed by this receipt'
		);
		const labels = [ '학생', '제출 여부', '제출 시각', '원문' ];
		for ( const width of [ 1366, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: 900,
			} );
			const layout = await receipt.evaluate( ( row ) => {
				const next = row.nextElementSibling,
					head = row.closest( 'ul' ).previousElementSibling,
					dl = row.querySelector( 'dl' );
				const rect = ( e ) => e.getBoundingClientRect(),
					lefts = ( e ) =>
						Array.from( e.children, ( el ) =>
							Math.round( rect( el ).left )
						);
				const button = row.querySelector( 'button' ),
					panel = document.getElementById(
						button.getAttribute( 'aria-controls' )
					);
				return {
					header: getComputedStyle( head ).display,
					headerFields: Array.from(
						head.children,
						( el ) => el.textContent
					),
					headerX: lefts( head ),
					rowDisplay: getComputedStyle( dl ).display,
					columns:
						getComputedStyle( dl ).gridTemplateColumns.split( ' ' )
							.length,
					x: lefts( dl ),
					nextX: lefts( next.querySelector( 'dl' ) ),
					labels: Array.from(
						dl.querySelectorAll( 'dt' ),
						( el ) => el.textContent
					),
					visibleLabels: Array.from(
						dl.querySelectorAll( 'dt' )
					).every(
						( el ) =>
							rect( el ).height > 10 &&
							getComputedStyle( el ).clipPath === 'none' &&
							rect( el ).bottom <=
								rect( el.nextElementSibling ).top + 1
					),
					border: parseFloat(
						getComputedStyle( row ).borderInlineStartWidth
					),
					gap: rect( next ).top - rect( row ).bottom,
					inside:
						panel.closest( 'li' ) === row &&
						rect( panel ).height > 0 &&
						rect( panel ).top >= rect( dl ).bottom - 1 &&
						rect( panel ).bottom <= rect( next ).top,
					fits:
						[ ...row.querySelectorAll( 'dd,button,pre' ) ].every(
							( el ) =>
								rect( el ).left >= 0 &&
								rect( el ).right <= innerWidth + 1 &&
								el.scrollWidth <= el.clientWidth + 1
						) &&
						document.documentElement.scrollWidth <= innerWidth + 1,
					firstStatus: dl
						.querySelectorAll( 'dd' )[ 1 ]
						.querySelector( '.ojp-status-badge' ).textContent,
					secondStatus:
						next.querySelectorAll( 'dd' )[ 1 ].textContent,
					attempts: dl
						.querySelectorAll( 'dd' )[ 1 ]
						.querySelector( 'small' ).textContent,
					absentTime: next.querySelector( 'time' ) !== null,
				};
			} );
			assert.deepEqual( layout.labels, labels );
			check(
				layout.rowDisplay === 'grid' && layout.fits && layout.inside,
				'bounded rendered fields and inline evidence ' + width
			);
			check(
				layout.firstStatus === '제출' &&
					layout.secondStatus === '미제출' &&
					layout.attempts === '완료 1회' &&
					! layout.absentTime,
				'real receipt and absent student have distinct labeled values ' +
					width
			);
			if ( width === 1366 ) {
				assert.deepEqual( layout.headerFields, labels );
				assert.deepEqual( layout.headerX, layout.x );
				assert.deepEqual( layout.x, layout.nextX );
				check(
					layout.header === 'grid' &&
						layout.columns === 4 &&
						new Set( layout.x ).size === 4,
					'desktop fields align with four visible headings; completion count stays beside submission state'
				);
			} else {
				check(
					layout.header === 'none' &&
						layout.columns === 2 &&
						layout.visibleLabels &&
						layout.border >= 1 &&
						layout.gap >= 6,
					'mobile cards have visible labels above values and separated borders ' +
						width
				);
			}
			console.log(
				'Receipts ' +
					width +
					'px: ' +
					layout.columns +
					' columns; first/next row x ' +
					layout.x.join( ',' ) +
					' / ' +
					layout.nextX.join( ',' ) +
					'; gap ' +
					layout.gap +
					'px'
			);
			await page
				.locator( '[data-view=receipts] h3' )
				.scrollIntoViewIfNeeded();
			await page.screenshot( {
				path: path.join( out, 'receipts-' + width + '.png' ),
			} );
		}
		await receipt
			.getByRole( 'button', {
				name: '김하늘 원문 닫기',
			} )
			.press( 'Enter' );
		check(
			await receipt.locator( 'pre' ).isHidden(),
			'row original closes with keyboard'
		);
		check(
			teacherReads.filter( ( p ) => p.endsWith( '/original' ) ).length ===
				1 &&
				! teacherReads.some( ( p ) =>
					/\/(results|comparison|attempts)$/.test( p )
				),
			'overview and receipts never request grades or other originals'
		);
		page.off( 'request', capture );
		await steps.locator( '[data-stage=evaluate]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=summary]' )
				.textContent.includes( '59' )
		);
		check(
			(
				await page.locator( '[data-field=summary]' ).innerText()
			).includes( '59' ),
			'teacher sees one finish and remaining nonparticipants'
		);
		await page
			.getByRole( 'button', {
				name: '다음 페이지',
				exact: true,
			} )
			.click();
		await page.waitForTimeout( 100 );
		await page.locator( '[data-per-page]' ).selectOption( '50' );
		await page.waitForFunction(
			() =>
				document.querySelectorAll( '[data-participant-row]' ).length ===
				50
		);
		check(
			( await page.locator( '[data-page-input]' ).inputValue() ) === '1',
			'teacher can resize result pages without omitting participants'
		);
		const download = page.waitForEvent( 'download' );
		await resultTool( page, 'export' );
		const file = await download;
		const contents = fs.readFileSync( await file.path(), 'utf8' );
		check(
			contents.split( '\r\n' ).length === 61,
			'CSV includes all 60 participants'
		);
		const records = contents.split( '\r\n' );
		check(
			records[ 0 ].includes(
				'"루브릭 총점","루브릭 만점","한글 속도 점수"'
			) &&
				records
					.find( ( s ) => s.startsWith( '"7",' ) )
					.endsWith( '"0","10","0","5","0","5"' ),
			'teacher CSV records zero with the original measurements'
		);
		check(
			records
				.find( ( s ) => s.startsWith( '"8",' ) )
				.endsWith( '"","","","","",""' ) &&
				( await page
					.locator( '[data-result-state=absent] [data-rubric-total]' )
					.count() ) === 0,
			'unattempted students have no rubric result in report or CSV'
		);
		await page.locator( '[data-action=edit-evaluation]' ).click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=edit-policy]' )
				.textContent.includes( '응시 기록 보호' )
		);
		check(
			( await speed.locator( '[data-label]' ).isDisabled() ) &&
				( await acc.locator( '[data-rubric-enable]' ).isDisabled() ),
			'started rubric controls are locked'
		);
		await page.locator( '[data-action=cancel-create]' ).click();
		await resultTool( page, 'copy-evaluation' );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-field=create-title]' )
					.textContent === '새 평가로 복사'
		);
		check(
			( await speed.locator( '[data-label]' ).isEditable() ) &&
				( await speed
					.locator( '[data-min]' )
					.nth( 1 )
					.inputValue() ) === '101.5',
			'copied rubric retains custom values and is editable'
		);
		await page.locator( '[data-action=cancel-create]' ).click();
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.screenshot( {
			path: path.join( out, 'teacher-mobile.png' ),
			fullPage: true,
		} );
		check(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= innerWidth + 1
			),
			'teacher page contains its wide results table'
		);
		await page.goto( url + '/' );
		await page.locator( '[data-code-typing]' ).waitFor();
		await studentChecks( page );
		const practice = await page.evaluate(
			() =>
				document
					.querySelector( '[data-code-typing]' )
					.__CodeTyping.currentSample().content
		);
		await page.locator( '[data-field=input]' ).fill( practice );
		await page.locator( '[data-field=input]' ).press( 'Enter' );
		check(
			await page.evaluate( () => {
				const g =
					document.querySelector( '[data-code-typing]' ).__CodeTyping;
				return (
					g.state.status === 'finished' &&
					g.state.input === g.currentSample().content
				);
			} ),
			'practice completion and retained result remain unchanged'
		);
		fixture( {
			actor: 1,
			action: 'seed-report',
			evaluationId: 1,
		} );
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.goto( url + '/teacher' );
		await page.locator( 'a[data-project=overview]' ).first().click();
		await page.locator( '[data-stage=evaluate]' ).click();
		await page.locator( '.ete-comparison-table' ).waitFor();
		const report = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/results',
			query: {
				sort: 'cpm',
				direction: 'desc',
			},
		} ).data;
		await page
			.locator( '[data-action=result-sort][data-sort=cpm]' )
			.click();
		await page.waitForFunction(
			( id ) =>
				document.querySelector( '[data-participant-row]' )?.dataset
					.userId === String( id ),
			report.rows[ 0 ].userId
		);
		check(
			(
				await page.locator( '.ete-comparison-table' ).innerText()
			).includes( '유효 CPM' ),
			'teacher sees the primary comparison metrics without a wide auxiliary table'
		);
		check(
			( await page
				.locator( '[data-participant-row]' )
				.first()
				.getAttribute( 'data-user-id' ) ) ===
				String( report.rows[ 0 ].userId ),
			'CPM header sorts the full assessment before pagination'
		);
		await page.screenshot( {
			path: path.join( out, 'comparison-desktop.png' ),
		} );
		await page
			.locator( '[data-action=result-status][data-status=running]' )
			.click();
		await page.waitForFunction(
			() =>
				document.querySelectorAll( '[data-participant-row]' ).length ===
				8
		);
		check(
			( await page
				.locator( '[data-participant-row][data-result-state=running]' )
				.count() ) === 8,
			'live attendance filter works across every page'
		);
		check(
			(
				await page.locator( '.ete-comparison-table' ).innerText()
			).includes( '잠정' ),
			'live speed and accuracy are labeled provisional'
		);
		await page.locator( '[data-action=reset-filters]' ).click();
		await page.locator( '[data-result-group]' ).selectOption( '2반' );
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=pagination]' )
				.textContent.includes( '조회 30명' )
		);
		check(
			( await page.locator( '[data-participant-row]' ).count() ) === 20,
			'group filter keeps pagination over the whole class'
		);
		const resetScope = page.waitForResponse( ( response ) => {
			const target = new URL( response.url() );
			return (
				target.pathname.endsWith( '/1/results' ) &&
				target.searchParams.get( 'group' ) === '2반' &&
				! target.searchParams.get( 'search' ) &&
				response.ok()
			);
		} );
		await page.locator( '[data-action=reset-filters]' ).click();
		await resetScope;
		check(
			( await page.locator( '[data-result-group]' ).inputValue() ) ===
				'2반',
			'resetting comparison filters preserves the selected deployment'
		);
		await page.locator( '[data-result-search]' ).fill( '66' );
		await page.waitForFunction(
			() =>
				document.querySelectorAll( '[data-participant-row]' ).length ===
				1
		);
		check(
			( await page
				.locator( '[data-participant-row]' )
				.getAttribute( 'data-user-id' ) ) === '66',
			'student search reaches a participant originally beyond the first page'
		);
		await page.locator( '[data-action=reset-filters]' ).click();
		await page.locator( '[data-result-quality]' ).selectOption( 'below' );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-result-quality]' ).value ===
					'below' &&
				document.querySelectorAll( '[data-participant-row]' ).length <
					20
		);
		check(
			(
				await page.locator( '.ete-comparison-table' ).innerText()
			).includes( '정확도 미달' ),
			'accuracy criterion is visible separately from completion'
		);
		const reviewScope = page.waitForResponse( ( response ) => {
			const target = new URL( response.url() );
			return (
				target.pathname.endsWith( '/1/results' ) &&
				target.searchParams.get( 'group' ) === '2반' &&
				target.searchParams.get( 'quality' ) === 'review' &&
				response.ok()
			);
		} );
		await page.locator( '[data-result-quality]' ).selectOption( 'review' );
		await reviewScope;
		await page.waitForFunction(
			() =>
				document
					.querySelector( '[data-field=results]' )
					.getAttribute( 'aria-busy' ) === 'false' &&
				document.querySelectorAll( '[data-participant-row]' ).length ===
					0
		);
		check(
			(
				await page.locator( '[data-field=results]' ).innerText()
			).includes( '조회 조건에 맞는 학생이 없습니다' ),
			'selected deployment never exposes another group’s transmission-review student'
		);
		const groupDownload = page.waitForEvent( 'download' );
		await resultTool( page, 'export' );
		const groupCsv = fs.readFileSync(
			await ( await groupDownload ).path(),
			'utf8'
		);
		const groupRows = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/results',
			query: { export: '1', group: '2반' },
		} ).data.rows;
		check(
			groupRows.length === 30,
			'selected deployment has all 30 assigned students'
		);
		assert.deepEqual(
			groupCsv
				.split( '\r\n' )
				.slice( 1 )
				.map( ( row ) =>
					Number( row.split( ',' )[ 0 ].replaceAll( '"', '' ) )
				)
				.sort( ( a, b ) => a - b ),
			groupRows.map( ( row ) => row.userId ).sort( ( a, b ) => a - b ),
			'CSV honors the selected deployment while ignoring comparison quality filters'
		);
		const allGroups = page.waitForResponse( ( response ) => {
			const target = new URL( response.url() );
			return (
				target.pathname.endsWith( '/1/results' ) &&
				! target.searchParams.get( 'group' ) &&
				! target.searchParams.has( 'export' ) &&
				response.ok()
			);
		} );
		await page.locator( '[data-result-group]' ).selectOption( '' );
		await allGroups;
		await page.locator( '[data-field=results][aria-busy=false]' ).waitFor();
		check(
			( await page.locator( '[data-participant-row]' ).count() ) === 1 &&
				(
					await page.locator( '.ete-comparison-table' ).innerText()
				).includes( '전송 확인' ),
			'transmission review is visible in the authorized all-group scope and is not an accuracy failure'
		);
		const fullDownload = page.waitForEvent( 'download' );
		await resultTool( page, 'export' );
		const allCsv = await fullDownload;
		const allContents = fs.readFileSync( await allCsv.path(), 'utf8' );
		check(
			allContents.split( '\r\n' ).length === 61,
			'full export retains all students even when the comparison is filtered'
		);
		const allRows = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/results',
			query: { export: '1' },
		} ).data.rows;
		assert.deepEqual(
			allContents
				.split( '\r\n' )
				.slice( 1 )
				.map( ( row ) =>
					Number( row.split( ',' )[ 0 ].replaceAll( '"', '' ) )
				)
				.sort( ( a, b ) => a - b ),
			allRows.map( ( row ) => row.userId ).sort( ( a, b ) => a - b ),
			'all-group CSV includes exactly the 60 authorized students'
		);
		await page.locator( '[data-action=reset-filters]' ).click();
		await page
			.locator( '[data-action=result-sort][data-sort=cpm]' )
			.click();
		await page.waitForFunction(
			( id ) =>
				document.querySelector( '[data-participant-row]' )?.dataset
					.userId === String( id ),
			report.rows[ 0 ].userId
		);
		await page
			.locator( '[data-participant-row] [data-action=attempts]' )
			.first()
			.click();
		await page.locator( 'dialog[open] .ete-attempt-table' ).waitFor();
		check(
			( await page
				.locator( 'dialog[open] .ete-attempt-details' )
				.count() ) > 0,
			'student drilldown opens a focused dialog with complete attempt detail'
		);
		await page.screenshot( {
			path: path.join( out, 'comparison-detail.png' ),
		} );
		await page.locator( '[data-action=close-attempts]' ).click();
		for ( const width of [ 834, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: width < 700 ? 844 : 1112,
			} );
			await page.waitForTimeout( 100 );
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'comparison has no horizontal page overflow ' + width
			);
			check(
				await page
					.locator( '.ete-comparison-table' )
					.evaluate( ( el ) => el.scrollWidth <= el.clientWidth + 1 ),
				'primary comparison metrics fit their table ' + width
			);
			if ( width < 700 ) {
				check(
					await page
						.locator( '.ete-comparison-table' )
						.evaluate(
							( el ) =>
								el
									.querySelector( 'tbody' )
									.getBoundingClientRect().width >=
								el.getBoundingClientRect().width - 1
						),
					'mobile rows use the full comparison width ' + width
				);
			}
			if ( width === 390 ) {
				await page.screenshot( {
					path: path.join( out, 'comparison-mobile.png' ),
				} );
				await page.screenshot( {
					path: path.join( out, 'comparison-mobile-full.png' ),
					fullPage: true,
				} );
			}
		}
		const base = fixture( {
			actor: 7,
			path: '/typing/assigned',
		} ).data.evaluations[ 0 ];
		const make = ( title, maxAttempts = 1 ) => {
			const created = fixture( {
				actor: 1,
				method: 'POST',
				path: '/typing/evaluations',
				body: {
					title,
					language: base.language,
					durationSeconds: 300,
					minAccuracy: 95,
					maxAttempts,
					sampleIds: base.sampleIds,
					contexts: base.contexts,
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
			return id;
		};
		const waitingId = make( '다음 주 Python 수행평가' ),
			retakeId = make( 'Python 코드 재응시 평가', 2 ),
			closedId = make( '지난 학기 코드 평가' );
		fixture( {
			actor: 1,
			method: 'POST',
			path: '/typing/evaluations/' + closedId + '/status',
			body: {
				status: 'closed',
			},
		} );
		await page.goto( url + '/teacher' );
		await page
			.locator( '[data-action=list-shelf][data-shelf=archive]' )
			.click();
		const archivedLink = page.locator(
			`a[data-project=receipts][data-id="${ closedId }"]`
		);
		await archivedLink.click();
		await page.locator( '.ete-receipts li' ).first().waitFor();
		await page.locator( '[data-header-back]' ).click();
		await archivedLink.waitFor();
		check(
			( await page
				.locator( '[data-shelf=archive]' )
				.getAttribute( 'aria-current' ) ) === 'page',
			'back from archived receipts restores the archive'
		);
		let current = fixture( {
			actor: 7,
			method: 'POST',
			path: '/typing/runs/start',
			body: {
				evaluationId: retakeId,
				clientVersion: 'typing-verified-v5',
			},
		} ).data;
		fixture( {
			actor: 7,
			method: 'POST',
			path: '/typing/runs/update',
			body: {
				token: current.token,
				revision: 0,
				requestId: 'student-dashboard-first',
				events: [
					{
						start: 0,
						delete: 0,
						text: Array.from( current.samples[ 0 ].content )
							.slice( 0, 12 )
							.join( '' ),
						kind: 'type',
						at: 0,
					},
				],
			},
		} );
		fixture( {
			actor: 7,
			action: 'expire',
			token: current.token,
			settle: true,
		} );
		current = fixture( {
			actor: 7,
			method: 'POST',
			path: '/typing/runs/start',
			body: {
				evaluationId: retakeId,
				clientVersion: 'typing-verified-v5',
			},
		} ).data;
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.goto( url + '/' );
		check(
			(
				await page
					.locator( '[data-typing-assignment-toggle]' )
					.boundingBox()
			).height <= 54,
			'classroom opens from a compact toolbar button'
		);
		await page.locator( '[data-typing-assignment-toggle]' ).click();
		await page.locator( '[data-typing-assignment-card]' ).first().waitFor();
		check(
			await page.evaluate( () => scrollY < 5 ),
			'opening typing keeps the student assessment overview at the top instead of scrolling to the code'
		);
		check(
			( await page
				.locator( '[data-typing-assignment-card]' )
				.count() ) === 3,
			'student sees completed, live, and available evaluations while closed work stays in the archive'
		);
		check(
			( await page
				.locator( '[data-typing-assignment-card]' )
				.first()
				.getAttribute( 'data-typing-assignment-card' ) ) ===
				String( retakeId ),
			'active assessment is prioritized above waiting and past work'
		);
		const self = fixture( {
			actor: 7,
			path: '/typing/assigned',
		} ).data.evaluations.find( ( e ) => e.id === retakeId );
		check(
			( await page
				.locator(
					`[data-typing-assignment-card="${ retakeId }"] [data-student-cpm]`
				)
				.innerText() ) ===
				self.result.effectiveCpm.toLocaleString( 'ko-KR', {
					maximumFractionDigits: 0,
				} ),
			'student card keeps the finalized representative while a retake is active'
		);
		check(
			(
				await page
					.locator( `[data-typing-assignment-card="${ retakeId }"]` )
					.innerText()
			).includes( '2회 재응시 중' ),
			'live retake status is visible separately from representative score'
		);
		check(
			( await page
				.locator(
					`[data-typing-assignment-card="${ waitingId }"] [data-student-cpm]`
				)
				.innerText() ) === '-',
			'unattempted evaluation does not masquerade as a zero score'
		);
		check(
			! ( await page
				.locator( `[data-typing-assignment-card="${ closedId }"]` )
				.count() ),
			'closed evaluation excluded from active student list'
		);
		await page.locator( '[data-typing-shelf=archive]' ).click();
		await page
			.locator( `[data-typing-assignment-card="${ closedId }"]` )
			.waitFor();
		check(
			(
				await page
					.locator( `[data-typing-assignment-card="${ closedId }"]` )
					.innerText()
			).includes( '미응시' ) &&
				! ( await page
					.locator(
						`[data-typing-assignment-card="${ closedId }"] .ete-student-action`
					)
					.count() ),
			'closed nonparticipation is only shown in archive with no new attempt action'
		);
		await page.locator( '[data-typing-shelf=active]' ).click();
		await page
			.locator( `[data-typing-assignment-card="${ retakeId }"]` )
			.waitFor();
		check(
			( await page
				.locator( '.ojp-task-filter [data-typing-filter]' )
				.evaluateAll( ( b ) =>
					b
						.map( ( x ) => x.firstChild.textContent.trim() )
						.join( ',' )
				) ) === '할 일,제출함,결과,전체',
			'student list uses the shared 할 일·제출함·결과·전체 filter'
		);
		check(
			( await page
				.locator(
					'ul.ojp-task-cards > li.ojp-task-card[data-ojp-task-state]'
				)
				.count() ) === 3,
			'student evaluations are shared task cards'
		);
		await page.locator( '[data-typing-filter=result]' ).click();
		check(
			( await page
				.locator( '[data-typing-assignment-card]' )
				.count() ) === 1,
			'student result filter is based on attendance, not whether another attempt is allowed'
		);
		await page.locator( '[data-typing-filter=todo]' ).click();
		check(
			( await page
				.locator( '[data-typing-assignment-card]' )
				.count() ) === 2,
			'running retake and waiting evaluation are to-do items'
		);
		await page.locator( '[data-typing-filter=all]' ).click();
		await page.screenshot( {
			path: path.join( out, 'student-dashboard-desktop.png' ),
		} );
		await page
			.locator( `[data-typing-assignment-card="${ retakeId }"] summary` )
			.click();
		check(
			await page
				.locator(
					`[data-typing-assignment-card="${ retakeId }"] [data-student-attempt="1"]`
				)
				.isVisible(),
			'student can expand per-attempt records without losing the main metrics'
		);
		for ( const width of [ 834, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 834 ? 1112 : 844,
			} );
			await page.waitForTimeout( 80 );
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'student result dashboard has no horizontal overflow ' + width
			);
			check(
				await page
					.locator( '[data-typing-assignment-card]' )
					.evaluateAll( ( cards ) =>
						cards.every(
							( el ) => el.scrollWidth <= el.clientWidth + 1
						)
					),
				'student metrics and attempt histories fit their cards ' + width
			);
			if ( width === 390 ) {
				await page.screenshot( {
					path: path.join( out, 'student-dashboard-mobile.png' ),
				} );
			}
		}
		await page.goto( url + '/?evaluation=' + closedId );
		await page
			.locator( `[data-typing-assignment-card="${ closedId }"]` )
			.waitFor();
		check(
			! ( await page.locator( '[data-typing-leave]' ).count() ),
			'closed evaluation link opens own visible record without consuming or preparing a new attempt'
		);
		{
			const editable = fixture( {
				actor: 1,
				method: 'POST',
				path: '/typing/evaluations',
				body: {
					title: '공개 평가 편집',
					language: 'python',
					durationSeconds: 60,
					minAccuracy: 95,
					maxAttempts: 1,
					sampleIds: base.sampleIds,
					contexts: [ base.contexts[ 0 ] ],
				},
			} ).data.evaluation;
			fixture( {
				actor: 1,
				method: 'POST',
				path: '/typing/evaluations/' + editable.id + '/status',
				body: {
					status: 'open',
				},
			} );
			const learner = await browser.newPage( {
				viewport: {
					width: 1280,
					height: 900,
				},
			} );
			learner.on( 'pageerror', ( e ) => errors.push( e.message ) );
			await learner.goto( url + '/?evaluation=' + editable.id );
			await learner.waitForFunction(
				() =>
					!! document.querySelector( '[data-code-typing]' )
						?.__CodeTyping?.verified?.evaluation?.settingsRevision
			);
			const oldPreview = await learner
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => ( {
					revision:
						r.__CodeTyping.verified.evaluation.settingsRevision,
					first: r.__CodeTyping.currentSample().content[ 0 ],
				} ) );
			await page.setViewportSize( {
				width: 1280,
				height: 900,
			} );
			await page.goto( url + '/teacher' );
			await page
				.locator(
					`[data-project=overview][data-id="${ editable.id }"]`
				)
				.click();
			await page.locator( '[data-action=edit-evaluation]' ).click();
			await page.waitForFunction(
				() =>
					document.querySelector( '[data-field=create-title]' )
						.textContent === '평가 수정'
			);
			check(
				( await page.locator( '[name=title]' ).inputValue() ) ===
					'공개 평가 편집' &&
					( await page
						.locator( '[name=durationSeconds]' )
						.isEnabled() ),
				'public evaluation settings are prefilled and editable before any attempt'
			);
			await page.locator( '[name=title]' ).fill( '수정한 공개 C 평가' );
			await page.locator( '[name=language]' ).selectOption( 'c' );
			await page
				.locator( '[name=durationSeconds]' )
				.selectOption( '180' );
			await page.locator( '[name=minAccuracy]' ).fill( '90' );
			await page
				.locator( '[name=lineEnding]' )
				.selectOption( 'space-enter' );
			await page.locator( '[data-action=editor-next]' ).click();
			await page.locator( '[data-sample-id]' ).first().check();
			await page.screenshot( {
				path: path.join( out, 'evaluation-edit-open.png' ),
			} );
			await page.locator( '[data-field=create-submit]' ).click();
			await page.waitForSelector( '[data-view=results]:visible' );
			const edited = fixture( {
				actor: 1,
				path: '/typing/evaluations/' + editable.id + '/edit',
			} ).data;
			check(
				edited.evaluation.id === editable.id &&
					edited.evaluation.status === 'open' &&
					edited.evaluation.language === 'c' &&
					edited.evaluation.durationSeconds === 180,
				'saving a public edit preserves the same evaluation and open participation link'
			);
			await learner
				.locator( '[data-field=input]' )
				.fill( oldPreview.first );
			await learner.waitForFunction( ( revision ) => {
				const g =
					document.querySelector(
						'[data-code-typing]'
					)?.__CodeTyping;
				return (
					g?.state.status === 'idle' &&
					g.state.language === 'c' &&
					g.verified.evaluation.settingsRevision !== revision
				);
			}, oldPreview.revision );
			check(
				fixture( {
					actor: 7,
					path: '/typing/assigned',
				} ).data.evaluations.find( ( e ) => e.id === editable.id )
					.attempts.length === 0,
				'stale preview refreshes without spending an attempt'
			);
			const firstC = await learner
				.locator( '[data-code-typing]' )
				.evaluate(
					( r ) => r.__CodeTyping.currentSample().content[ 0 ]
				);
			await learner.locator( '[data-field=input]' ).fill( firstC );
			await learner.waitForFunction(
				() =>
					!! document.querySelector( '[data-code-typing]' )
						?.__CodeTyping?.verified?.remote
			);
			const currentLocal = await learner
				.locator( '[data-code-typing]' )
				.evaluate( ( r ) => r.__CodeTyping.verified.remote );
			check(
				currentLocal.metrics.durationSeconds === 180 &&
					currentLocal.minAccuracy === 90 &&
					currentLocal.lineEnding === 'space-enter',
				'new attempt starts with edited frozen exam conditions'
			);
			await page.locator( '[data-action=edit-evaluation]' ).click();
			await page.waitForFunction( () =>
				document
					.querySelector( '[data-field=edit-policy]' )
					.textContent.includes( '응시 기록 보호' )
			);
			for ( const name of [
				'language',
				'durationSeconds',
				'minAccuracy',
				'lineEnding',
			] ) {
				check(
					await page.locator( `[name=${ name }]` ).isDisabled(),
					'started evaluation protects ' + name
				);
			}
			check(
				( await page
					.locator( '[data-context-index="0"]' )
					.isDisabled() ) &&
					( await page.locator( '[name=title]' ).isEnabled() ),
				'existing target group stays fixed while metadata can be edited'
			);
			await page.locator( '[name=title]' ).fill( '응시 중 제목 수정' );
			await page.locator( '[name=maxAttempts]' ).selectOption( '2' );
			await page.locator( '[data-action=editor-next]' ).click();
			await page.locator( '[data-action=open-targets]' ).click();
			await page.locator( '[data-context-index="1"]' ).check();
			await page.setViewportSize( {
				width: 390,
				height: 844,
			} );
			check(
				await page.locator( '#ete-deploy-sheet' ).evaluate( ( el ) => {
					const r = el.getBoundingClientRect();
					return (
						r.left >= -1 &&
						r.right <= innerWidth + 1 &&
						r.bottom <= innerHeight + 1
					);
				} ),
				'deploy sheet fits a phone viewport'
			);
			await page.locator( '[data-action=confirm-deploy]' ).click();
			await page.setViewportSize( {
				width: 390,
				height: 844,
			} );
			await page.screenshot( {
				path: path.join( out, 'evaluation-edit-locked-mobile.png' ),
				fullPage: true,
			} );
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'edit form fits a mobile viewport'
			);
			await page.evaluate( () => {
				document.documentElement.dataset.ojpScheme = 'dark';
				document.body.style.background = 'var(--ojp-color-surface)';
			} );
			await page.screenshot( {
				path: path.join( out, 'evaluation-edit-locked-dark.png' ),
				fullPage: true,
			} );
			check(
				await page
					.locator( '[data-field=edit-policy]' )
					.evaluate(
						( el ) =>
							getComputedStyle( el ).backgroundColor !==
								'rgb(245, 245, 247)' &&
							getComputedStyle( el ).color !==
								getComputedStyle( el ).backgroundColor
					),
				'edit policy follows the platform dark tokens'
			);
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'dark edit controls stay within viewport'
			);
			await page.evaluate( () => {
				document.documentElement.dataset.ojpScheme = 'light';
				document.body.style.removeProperty( 'background' );
			} );
			await page.locator( '[data-field=create-submit]' ).click();
			await page.waitForSelector( '[data-view=results]:visible' );
			const retained = fixture( {
				actor: 7,
				method: 'POST',
				path: '/typing/runs/resume',
				body: {
					token: currentLocal.token,
				},
			} ).data;
			check(
				retained.metrics.durationSeconds === 180 &&
					retained.minAccuracy === 90 &&
					retained.samples[ 0 ].id === currentLocal.samples[ 0 ].id,
				'metadata edit keeps in-progress code, time and grading condition'
			);
			check(
				fixture( {
					actor: 1,
					path: '/typing/evaluations/' + editable.id + '/edit',
				} ).data.evaluation.targetCount === 60,
				'additional class is assigned without losing original participants'
			);
			await resultTool( page, 'copy-evaluation' );
			await page.waitForFunction(
				() =>
					document.querySelector( '[data-field=create-title]' )
						.textContent === '새 평가로 복사'
			);
			check(
				await page.locator( '[name=durationSeconds]' ).isEnabled(),
				'copy allows different exam conditions without editing old records'
			);
			await page.locator( '[name=title]' ).fill( '다른 조건의 새 평가' );
			await page.locator( '[name=durationSeconds]' ).selectOption( '60' );
			await page.locator( '[data-action=editor-next]' ).click();
			await page.locator( '[data-action=open-targets]' ).click();
			await page
				.locator( '[name=opensLocal]' )
				.fill( '2099-06-01T10:00' );
			await page
				.locator( '[name=closesLocal]' )
				.fill( '2099-06-01T11:00' );
			await page.locator( '[data-action=confirm-deploy]' ).click();
			await page.locator( '[data-field=create-submit]' ).click();
			await page.waitForSelector( '[data-view=results]:visible' );
			const copies = fixture( {
				actor: 1,
				path: '/typing/evaluations',
			} ).data.evaluations;
			check(
				copies.some(
					( e ) =>
						e.title === '다른 조건의 새 평가' &&
						e.status === 'draft' &&
						e.id !== editable.id
				) &&
					copies.find( ( e ) => e.id === editable.id )
						.durationSeconds === 180,
				'copied draft is separate from the original open evaluation'
			);
			const scheduled = copies.find(
				( e ) => e.title === '다른 조건의 새 평가'
			);
			await page.locator( '[data-header-back]' ).click();
			await page
				.locator( 'a[data-shelf=draft][aria-current=page]' )
				.waitFor();
			const draftRow = page.locator( '.ete-project-list li' ).filter( {
				has: page.locator(
					`[data-project=overview][data-id="${ scheduled.id }"]`
				),
			} );
			check(
				( await draftRow.innerText() ).includes( '2099' ) &&
					( await draftRow.innerText() ).includes( '1반' ) &&
					! ( await draftRow
						.locator( '[data-project=results]' )
						.count() ),
				'draft has its own group and window, without a deployed report action'
			);
			for ( const width of [ 1366, 390, 320 ] ) {
				await page.setViewportSize( {
					width,
					height: 900,
				} );
				const size = await draftRow.evaluate( ( el ) => ( {
					page: document.documentElement.scrollWidth,
					width: innerWidth,
					row: el.scrollWidth,
					client: el.clientWidth,
					tracks: getComputedStyle(
						el.querySelector( 'dl' )
					).gridTemplateColumns.split( ' ' ).length,
				} ) );
				check(
					size.row <= size.client + 1 &&
						size.page <= size.width + 1 &&
						size.tracks === ( width === 1366 ? 5 : 2 ),
					'project list fits available width ' + width
				);
			}
			await draftRow.locator( '[data-project=deploy]' ).click();
			await page.locator( '[data-action=change-status]' ).click();
			await page
				.locator( '[data-field=deploy-confirm]:enabled' )
				.waitFor();
			check(
				(
					await page
						.locator( '[data-field=deploy-details]' )
						.innerText()
				).includes( '2099' ),
				'deploy confirmation presents the saved window'
			);
			await page.locator( '[data-action=confirm-deploy]' ).click();
			await page.waitForFunction( () =>
				document
					.querySelector( '[data-field=status-button]' )
					.textContent.includes( '마감' )
			);
			await learner.goto( url + '/?evaluation=' + scheduled.id );
			const upcoming = learner.locator(
				`[data-typing-assignment-card="${ scheduled.id }"]`
			);
			check(
				( await upcoming.innerText() ).includes( '응시 시작 전' ) &&
					! ( await upcoming
						.locator( '.ete-student-action' )
						.count() ),
				'assigned student sees scheduled assessment but cannot start early'
			);
			await page.locator( '[data-header-back]' ).click();
			await page
				.locator( 'a[data-shelf=deployed][aria-current=page]' )
				.waitFor();
			const activeRow = page.locator( '.ete-project-list li' ).filter( {
				has: page.locator(
					`[data-project=overview][data-id="${ editable.id }"]`
				),
			} );
			check(
				( await activeRow.innerText() ).includes( '수동 마감' ) &&
					! ( await activeRow.innerText() ).includes( '2099' ),
				'unrelated assessment did not inherit the scheduled dates'
			);
			await activeRow.locator( '[data-project=receipts]' ).click();
			const count = page.locator( '[data-field=receipt-count]' );
			await count
				.filter( {
					hasText: '전체 60명 · 제출 0명',
				} )
				.waitFor();
			fixture( {
				actor: 7,
				action: 'expire',
				token: currentLocal.token,
				settle: true,
			} );
			await page
				.getByRole( 'button', {
					name: '제출 현황 새로고침',
				} )
				.click();
			await count
				.filter( {
					hasText: '전체 60명 · 제출 1명',
				} )
				.waitFor();
			check(
				await page
					.getByRole( 'button', {
						name: '김하늘 원문 열기',
					} )
					.isVisible(),
				'manual refresh shows a newly finalized real receipt under the same evaluation'
			);
			await page.locator( '[data-header-back]' ).click();
			await activeRow
				.locator( '[data-project=receipts]' )
				.filter( {
					hasText: '제출 1명',
				} )
				.waitFor();
			const preview = fixture( {
				actor: 8,
				path: '/typing/evaluations/' + editable.id + '/preview',
			} ).data.evaluation;
			const another = fixture( {
				actor: 8,
				path: '/typing/runs/start',
				method: 'POST',
				body: {
					evaluationId: editable.id,
					clientVersion: preview.version,
					settingsRevision: preview.settingsRevision,
				},
			} ).data;
			fixture( {
				actor: 8,
				action: 'expire',
				token: another.token,
				settle: true,
			} );
			check(
				( await activeRow
					.locator( '[data-project=receipts]' )
					.innerText() ) === '제출 1명',
				'list keeps its snapshot until requested'
			);
			await page
				.getByRole( 'button', {
					name: '평가 목록 새로고침',
				} )
				.click();
			await activeRow
				.locator( '[data-project=receipts]' )
				.filter( {
					hasText: '제출 2명',
				} )
				.waitFor();
			check(
				( await page
					.locator(
						`[data-project=receipts][data-id="${ scheduled.id }"]`
					)
					.innerText() ) === '제출 0명',
				'manual list refresh updates only this evaluation count'
			);
			await learner.close();
		}
		assert.deepEqual( errors, [] );
		checks++;
		console.log(
			checks + ' typing browser checks passed; previews ' + out
		);
	} finally {
		await browser.close();
		server.close();
		for ( const ext of [ '', '-wal', '-shm' ] ) {
			try {
				fs.unlinkSync( db + ext );
			} catch {}
		}
	}
}
main().catch( ( error ) => {
	console.error( error );
	server.close();
	process.exitCode = 1;
} );
