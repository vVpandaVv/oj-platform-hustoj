const platformAssets = require( './platform-assets.cjs' );
const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const { chromium } = require(
	process.env.PLAYWRIGHT_PATH ||
		process.env.OJAI_PLAYWRIGHT_MODULE ||
		'playwright'
);
const root = path.resolve( __dirname, '..' ),
	out = path.resolve( root, '../_notes/tmp/typing-student-work' );
fs.mkdirSync( out, { recursive: true } );
const db = path.join( out, 'typing-' + Date.now() + '.sqlite' ),
	calls = [];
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
	assert.equal( p.status, 0, p.stderr || p.stdout );
	return p.stdout;
};
const fixture = ( p ) =>
	JSON.parse( php( 'tests/typing-fixture.php', { db, ...p } ) );
const platform = path.resolve(
	root,
	'../oj-integration-rebuild/oj-platform/resources/ui'
);
const longText =
	'<img src=x onerror="window.workInjected=1">\n' +
	( 'actual-typed-input '.repeat( 8 ) + '\n' ).repeat( 180 ) +
	'TYPED_INPUT_END';
let specialOriginals = false,
	denyOriginals = false,
	missingOriginals = false,
	staleOriginals = false;
const server = http.createServer( async ( req, res ) => {
	const reply = ( body, status = 200, type = 'application/json' ) => {
		res.writeHead( status, { 'Content-Type': type } );
		res.end( type === 'application/json' ? JSON.stringify( body ) : body );
	};
	try {
		if ( platformAssets.instrument( req, res ) ) {
			return;
		}
		const url = new URL( req.url, 'http://localhost' );
		if ( url.pathname.startsWith( '/plugins/edu-games/' ) ) {
			const file = path.resolve(
				root,
				decodeURIComponent(
					url.pathname.slice( '/plugins/edu-games/'.length )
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
		const api = /^\/api\/(\d+)\/edu-games\/v1(\/.*)$/.exec( url.pathname );
		if ( api ) {
			let body = {};
			if ( req.method === 'POST' ) {
				let raw = '';
				for await ( const part of req ) {
					raw += part;
				}
				body = JSON.parse( raw || '{}' );
			}
			calls.push( {
				actor: Number( api[ 1 ] ),
				method: req.method,
				path: api[ 2 ],
				query: Object.fromEntries( url.searchParams ),
			} );
			if ( denyOriginals && api[ 2 ].endsWith( '/original' ) ) {
				return reply( { message: '원문 조회 권한이 없습니다.' }, 403 );
			}
			const result = fixture( {
				actor: Number( api[ 1 ] ),
				method: req.method,
				path: api[ 2 ],
				query: Object.fromEntries( url.searchParams ),
				body,
			} );
			if ( result.error ) {
				return reply( { message: result.error }, result.status );
			}
			if ( specialOriginals && api[ 2 ].endsWith( '/original' ) ) {
				return reply( {
					...result.data,
					attempts: [
						{
							runId: 99999,
							attemptNo: 99,
							texts: [ 'PRIVATE_WRONG_ATTEMPT' ],
						},
						...result.data.attempts.map( ( a ) => ( {
							...a,
							runId: staleOriginals ? a.runId + 100 : a.runId,
							texts: missingOriginals ? null : [ longText, '' ],
						} ) ),
					],
					reference_code: 'PRIVATE_REFERENCE',
					teacher_answer: 'PRIVATE_TEACHER_ANSWER',
					tests: [ { input: 'PRIVATE_TEST' } ],
				} );
			}
			return reply( result.data );
		}
		const html = php( 'tests/browser-fixture.php', {
			game: 'typing-evaluations',
			action: 'html',
			restPrefix: '/api/1',
			userId: 1,
			withWorkbench: true,
		} );
		reply(
			'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Student work test</title><style>' +
				fs.readFileSync(
					path.join( platform, 'css/oj-ui-system.css' ),
					'utf8'
				) +
				'body{margin:0;padding:16px;font-family:system-ui}main{max-width:1120px;margin:auto}</style><link rel="stylesheet" href="/plugins/edu-games/resources/css/typing-evaluations.css"><main>' +
				html +
				'</main><script>' +
				fs.readFileSync(
					path.join( platform, 'js/oj-ui.js' ),
					'utf8'
				) +
				'</script><script src="/plugins/edu-games/resources/js/typing-evaluations.js"></script></html>',
			200,
			'text/html; charset=utf-8'
		);
	} catch ( error ) {
		reply( { message: error.message }, 500 );
	}
} );
( async () => {
	let browser;
	try {
		const contexts = fixture( { actor: 1, path: '/reports/contexts' } )
			.data.items.filter( ( c ) => c.type === 'group' )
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
		const created = fixture( {
			actor: 1,
			method: 'POST',
			path: '/typing/evaluations',
			body: {
				title: '학생 작성 내용 확인',
				language: 'python',
				durationSeconds: 60,
				minAccuracy: 95,
				maxAttempts: 2,
				sampleIds: [ sample.id ],
				contexts,
			},
		} );
		assert( ! created.error, created.error );
		const id = created.data.evaluation.id;
		fixture( {
			actor: 1,
			method: 'POST',
			path: `/typing/evaluations/${ id }/status`,
			body: { status: 'open' },
		} );
		fixture( { actor: 1, action: 'seed-report', evaluationId: id } );
		const started = fixture( {
			actor: 7,
			method: 'POST',
			path: '/typing/runs/start',
			body: {
				evaluationId: id,
				clientVersion: created.data.evaluation.version,
			},
		} );
		assert( ! started.error, started.error );
		const retry = fixture( {
			actor: 8,
			method: 'POST',
			path: '/typing/runs/start',
			body: {
				evaluationId: id,
				clientVersion: created.data.evaluation.version,
			},
		} );
		assert( ! retry.error, retry.error );
		const result = fixture( {
			actor: 1,
			path: `/typing/evaluations/${ id }/results`,
			query: { export: '1' },
		} ).data;
		assert(
			result.rows.some(
				( r ) =>
					r.userId === 8 &&
					r.status === 'running' &&
					r.resultStatus === 'finished'
			),
			'report can refer to a completed attempt while a new retry runs'
		);
		const finished = result.rows.filter( ( r ) =>
				[ 8, 9 ].includes( r.userId )
			),
			ids = finished.map( ( r ) => r.userId ),
			names = finished.map( ( r ) => r.name );
		const recorded = fixture( {
			actor: 1,
			path: `/typing/evaluations/${ id }/receipts/${ ids[ 0 ] }/original`,
		} ).data;
		assert(
			recorded.attempts[ 0 ].texts.some( ( t ) => t !== '' ),
			'fixture has actual recorded input'
		);
		for ( const actor of [ 2, ids[ 0 ] ] ) {
			assert.equal(
				fixture( {
					actor,
					path: `/typing/evaluations/${ id }/receipts/${ ids[ 0 ] }/original`,
				} ).status,
				403,
				'other actor cannot read teacher originals'
			);
		}
		assert.equal(
			fixture( {
				actor: 1,
				path: `/typing/evaluations/${ id }/receipts/9999/original`,
			} ).status,
			404
		);
		await new Promise( ( resolve ) =>
			server.listen( 0, '127.0.0.1', resolve )
		);
		browser = await chromium.launch( {
			executablePath:
				process.env.CHROME_PATH ||
				process.env.OJAI_BROWSER_EXECUTABLE ||
				'C:/Program Files/Google/Chrome/Application/chrome.exe',
			headless: true,
		} );
		const page = await browser.newPage( {
				viewport: { width: 1366, height: 900 },
			} ),
			errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto(
			'http://127.0.0.1:' + server.address().port + '/teacher'
		);
		await page
			.locator( `[data-project=results][data-id="${ id }"]` )
			.click();
		await page.locator( '[data-report-row]' ).first().waitFor();
		await page
			.locator( '[data-view=results] [data-deployment-select]' )
			.selectOption( contexts[ 0 ].label );
		await page.waitForFunction(
			() =>
				document
					.querySelector( '[data-field=report-students]' )
					.getAttribute( 'aria-busy' ) === 'false'
		);
		const pick = async ( selected ) => {
			const checked = await page
				.locator( '[data-select-report]:checked' )
				.evaluateAll( ( nodes ) =>
					nodes.map( ( node ) => node.dataset.selectReport )
				);
			for ( const uid of checked ) {
				await page
					.locator( `[data-select-report="${ uid }"]` )
					.uncheck();
			}
			for ( const uid of selected ) {
				await page.locator( `[data-select-report="${ uid }"]` ).check();
			}
		};
		await pick( ids );
		await page.evaluate( () => {
			window.print = () => {};
			window.workCalls = [];
			const helper = window.OJP.reportStudentWork;
			window.OJP.reportStudentWork = ( data ) => {
				window.workCalls.push( data );
				return helper( data );
			};
		} );
		const option = page.getByRole( 'checkbox', {
				name: '학생 작성 내용 포함',
			} ),
			print = page.locator( '[data-action=print-reports]' ),
			sheets = page.locator( '[data-ojp-print-root] .ojp-report-sheet' );
		const originalCalls = () =>
				calls.filter( ( c ) => c.path.endsWith( '/original' ) ),
			clear = () =>
				page.evaluate( () =>
					window.dispatchEvent( new Event( 'afterprint' ) )
				);
		assert( ! ( await option.isChecked() ) );
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert.equal( await sheets.count(), 2 );
		assert.equal( originalCalls().length, 0 );
		assert.equal( await page.evaluate( () => window.workCalls.length ), 0 );
		await clear();
		await option.check();
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert.equal( await sheets.count(), 4 );
		assert.deepEqual(
			await sheets.evaluateAll( ( nodes ) =>
				nodes.map( ( n ) => [
					n.classList.contains( 'ojp-report-sheet--student-work' ),
					n.querySelector( '.ojp-report-sheet__student' ).textContent,
				] )
			),
			[
				[ false, names[ 0 ] ],
				[ true, names[ 0 ] ],
				[ false, names[ 1 ] ],
				[ true, names[ 1 ] ],
			]
		);
		const data = await page.evaluate( () => window.workCalls[ 0 ] );
		assert.equal(
			data.sections[ 0 ].text,
			recorded.attempts[ 0 ].texts[ 0 ]
		);
		assert.deepEqual(
			originalCalls().map( ( c ) => c.path ),
			ids.map(
				( uid ) =>
					`/typing/evaluations/${ id }/receipts/${ uid }/original`
			)
		);
		await clear();
		assert(
			calls
				.filter( ( c ) => c.path.endsWith( '/results' ) )
				.slice( -2 )
				.every( ( c ) => c.query.group === contexts[ 0 ].label ),
			'print remains scoped to its selected deployment'
		);
		specialOriginals = true;
		await pick( [ ids[ 0 ] ] );
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert.equal( await sheets.count(), 2 );
		const appendix = sheets.nth( 1 );
		assert.equal(
			await appendix.locator( 'pre' ).first().textContent(),
			longText
		);
		assert(
			( await appendix.innerText() ).includes( '입력한 내용이 없습니다.' )
		);
		assert( ! ( await appendix.innerText() ).includes( 'PRIVATE_' ) );
		assert.equal( await appendix.locator( 'img,script' ).count(), 0 );
		await page.emulateMedia( { media: 'print' } );
		const pdf = ( await page.pdf( { format: 'A4' } ) ).toString( 'latin1' );
		await page.emulateMedia( { media: 'screen' } );
		assert(
			( pdf.match( /\/Type\s*\/Page[^s]/g ) || [] ).length > 2,
			'long inputs paginate without truncation'
		);
		await clear();
		await page.evaluate( () => {
			delete window.OJP.reportStudentWork;
		} );
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert.equal(
			await sheets.nth( 1 ).locator( 'pre' ).first().textContent(),
			longText
		);
		assert.equal( await sheets.locator( 'img,script' ).count(), 0 );
		await clear();
		await page.evaluate( () => {
			delete window.OJP.printReports;
			const open = window.open;
			window.open = function () {
				const popup = open.apply( window, arguments );
				popup.print = () => {};
				return popup;
			};
		} );
		const pending = page.waitForEvent( 'popup' );
		await print.click();
		const popup = await pending;
		await popup.waitForSelector( '.ojp-report-sheet--student-work' );
		assert.equal(
			await popup.locator( 'pre' ).first().textContent(),
			longText
		);
		assert.equal( await popup.locator( 'img,script' ).count(), 0 );
		await popup.close();
		await page.addScriptTag( {
			path: path.join( platform, 'js/oj-ui.js' ),
		} );
		await page.evaluate( () => {
			window.print = () => {};
		} );
		denyOriginals = true;
		await print.click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=message]' )
				.textContent.includes( '원문 조회 권한' )
		);
		assert.equal(
			await sheets.count(),
			0,
			'failed authorization cannot print a partial report'
		);
		denyOriginals = false;
		staleOriginals = true;
		await print.click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=message]' )
				.textContent.includes( '저장 원문 회차가 다릅니다' )
		);
		assert.equal(
			await sheets.count(),
			0,
			'no mixing with another attempt'
		);
		staleOriginals = false;
		missingOriginals = true;
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert(
			( await sheets.nth( 1 ).innerText() ).includes(
				'기록되지 않았거나'
			)
		);
		assert(
			! ( await sheets.nth( 1 ).innerText() ).includes( 'PRIVATE_' )
		);
		await clear();
		missingOriginals = false;
		const running = result.rows.find(
			( r ) => r.resultStatus === 'running'
		);
		await pick( [ running.userId ] );
		const before = originalCalls().length;
		await print.click();
		await sheets.first().waitFor( { state: 'attached' } );
		assert(
			( await sheets.nth( 1 ).innerText() ).includes(
				'완료된 응시 원문이 없습니다'
			)
		);
		assert.equal( originalCalls().length, before );
		await clear();
		for ( const width of [ 1366, 390 ] ) {
			await page.setViewportSize( { width, height: 844 } );
			assert( await option.isVisible() );
			assert(
				await option.evaluate(
					( el ) =>
						el.closest( 'label' ).getBoundingClientRect().right <=
						innerWidth
				)
			);
			assert(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				)
			);
			assert(
				await page
					.locator( '.ete-report-list__tools .ete-search' )
					.evaluate( ( label ) => {
						const bounds = label.getBoundingClientRect(),
							icon = label
								.querySelector( 'svg' )
								.getBoundingClientRect();
						return (
							icon.left >= bounds.left &&
							icon.right <= bounds.right
						);
					} ),
				'search icon remains inside its report control'
			);
			await page.screenshot( {
				path: path.join( out, 'student-work-' + width + '.png' ),
				fullPage: true,
			} );
		}
		assert(
			! calls.some( ( c ) => c.method !== 'GET' ),
			'print never writes review or scoring state'
		);
		assert.deepEqual( errors, [] );
		console.log(
			'PASS typing student-work print: default off/no original fetch, selected scope and interleave, real recorded input, teacher permissions, missing/empty history, helper/fallback/popup, long escaped appendix, desktop/mobile, no writes.'
		);
	} finally {
		if ( browser ) {
			await browser.close();
		}
		if ( server.listening ) {
			await new Promise( ( resolve ) => server.close( resolve ) );
		}
		if ( fs.existsSync( db ) ) {
			fs.unlinkSync( db );
		}
	}
} )().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
