'use strict';

const { resultTool, studentMenu } = require( './typing-workbar.cjs' );
const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	assert = require( 'node:assert/strict' ),
	{ spawnSync } = require( 'node:child_process' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH ),
	root = path.resolve( __dirname, '..' ),
	out = path.resolve( root, '../_notes/tmp/typing-v4-browser' );
fs.mkdirSync( out, {
	recursive: true,
} );
const db = path.join( out, 'typing-' + Date.now() + '.sqlite' );
function php( file, input ) {
	const p = spawnSync(
		'D:/php/php.exe',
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
}
const fixture = ( p ) =>
	JSON.parse(
		php( 'tests/typing-fixture.php', {
			db,
			...p,
		} )
	);
let comparisons = 0;
const server = http.createServer( async ( req, res ) => {
	const reply = ( data, status = 200, type = 'application/json' ) => {
		res.writeHead( status, {
			'Content-Type': type,
		} );
		res.end( type === 'application/json' ? JSON.stringify( data ) : data );
	};
	try {
		const u = new URL( req.url, 'http://localhost' );
		if ( u.pathname.startsWith( '/platform-ui/' ) ) {
			const cssFile = path.resolve(
				root,
				'../oj-integration-rebuild/oj-platform/resources/ui/css',
				path.basename( u.pathname )
			);
			return reply( fs.readFileSync( cssFile, 'utf8' ), 200, 'text/css' );
		}
		if ( u.pathname.startsWith( '/plugins/edu-games/' ) ) {
			const file = path.resolve(
				root,
				decodeURIComponent( u.pathname.slice( 19 ) )
			);
			if ( ! file.startsWith( root + path.sep ) ) {
				return reply( {}, 404 );
			}
			return reply(
				fs.readFileSync( file ),
				200,
				{
					'.css': 'text/css',
					'.js': 'application/javascript',
					'.svg': 'image/svg+xml',
				}[ path.extname( file ) ] || 'text/plain'
			);
		}
		const api = /^\/api\/(\d+)\/edu-games\/v1(\/.*)$/.exec( u.pathname );
		if ( api ) {
			let raw = '';
			for await ( const chunk of req ) {
				raw += chunk;
			}
			if (
				! api[ 2 ].startsWith( '/typing/' ) &&
				api[ 2 ] !== '/reports/contexts'
			) {
				return reply( {
					records: {},
					leaderboard: [],
					pagination: {
						page: 1,
						perPage: 20,
						total: 0,
						totalPages: 1,
					},
				} );
			}
			if ( api[ 2 ].endsWith( '/comparison' ) ) {
				comparisons++;
			}
			const r = fixture( {
				actor: Number( api[ 1 ] ),
				path: api[ 2 ],
				method: req.method,
				query: Object.fromEntries( u.searchParams ),
				body: raw ? JSON.parse( raw ) : {},
			} );
			return r.error
				? reply(
						{
							message: r.error,
						},
						r.status
					)
				: reply( r.data );
		}
		const teacher = u.pathname === '/teacher',
			actor = teacher ? 1 : 7,
			html = php( 'tests/browser-fixture.php', {
				game: teacher ? 'typing-evaluations' : 'code-typing',
				action: 'html',
				restPrefix: '/api/' + actor,
				userId: actor,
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
		fs.readFileSync(
			path.resolve(
				root,
				'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'
			),
			'utf8'
		);
		reply(
			'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>타이핑 v4 점검</title><link rel="stylesheet" href="/platform-ui/oj-ui-system.css"><style>body{margin:0;padding:16px;font-family:system-ui}main{max-width:1120px;margin:auto}</style>' +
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
	} catch ( e ) {
		console.error( e );
		reply(
			{
				message: e.message,
			},
			500
		);
	}
} );
( async () => {
	await new Promise( ( r ) => server.listen( 0, '127.0.0.1', r ) );
	const url = 'http://127.0.0.1:' + server.address().port,
		browser = await chromium.launch( {
			executablePath: process.env.CHROME_PATH,
			headless: true,
		} );
	let checks = 0;
	const check = ( value, label ) => {
		assert( value, label );
		checks++;
	};
	try {
		const page = await browser.newPage( {
				viewport: {
					width: 1280,
					height: 900,
				},
				acceptDownloads: true,
			} ),
			errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto( url + '/teacher' );
		await page.locator( '[data-action=new]' ).click();
		check(
			( await page.locator( '[name=version]' ).inputValue() ) ===
				'typing-verified-v5',
			'New assessments default to v5'
		);
		await page
			.locator( '[name=version]' )
			.selectOption( 'typing-verified-v3' );
		await page.locator( '[name=title]' ).fill( '기존 기준 성적 비교' );
		await page.locator( '[name=durationSeconds]' ).selectOption( '60' );
		await page.locator( '[data-action=editor-next]' ).click();
		await page.locator( '[data-action=open-targets]' ).click();
		await page.locator( '[data-context-index="0"]' ).check();
		await page.locator( '[data-action=confirm-deploy]' ).click();
		await page.locator( '[data-sample-id]' ).first().check();
		await page.locator( '[data-field=create-submit]' ).click();
		await page.locator( '[data-action=edit-evaluation]' ).waitFor();
		await page.locator( '[data-action=edit-evaluation]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-field=create-title]' )
					.textContent === '평가 수정'
		);
		check(
			await page.locator( '[name=version]' ).isEnabled(),
			'Unused old evaluation permits explicit policy change'
		);
		await page.locator( '[data-action=cancel-create]' ).click();
		await page
			.locator( '[data-action="stage"][data-stage="evaluate"]' )
			.click();
		fixture( {
			action: 'seed-comparison',
			actor: 1,
			evaluationId: 1,
		} );
		await resultTool( page, 'refresh-results' );
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-field=results]' )
				.textContent.includes( '김하늘' )
		);
		await page.locator( '[data-action=edit-evaluation]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-field=create-title]' )
					.textContent === '평가 수정'
		);
		check(
			await page.locator( '[name=version]' ).isDisabled(),
			'Started policy is frozen'
		);
		await page.locator( '[data-action=cancel-create]' ).click();
		const count = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/results',
		} ).data.rows.length;
		await resultTool( page, 'compare' );
		await page
			.waitForFunction(
				( n ) =>
					document.querySelector( '[data-field=comparison-progress]' )
						.textContent ===
					n + ' / ' + n + '명 비교',
				count,
				{
					timeout: 90000,
				}
			)
			.catch( async ( error ) => {
				console.error(
					JSON.stringify( {
						expectedCount: count,
						progress: await page
							.locator( '[data-field=comparison-progress]' )
							.textContent(),
						dialog: await page
							.locator( '[data-field=comparison-dialog]' )
							.innerText(),
					} )
				);
				throw error;
			} );
		const corrected = page.locator( '[data-comparison-user="7"]' );
		check(
			( await corrected.innerText() ).includes( '100%' ),
			'Corrected historical input reaches 100 percent'
		);
		check(
			(
				await page.locator( '[data-comparison-user="8"]' ).innerText()
			).includes( '이력 부족' ),
			'Missing history is not guessed'
		);
		check(
			(
				await page.locator( '[data-comparison-user="9"]' ).innerText()
			).includes( '완료 기록 없음' ),
			'Nonparticipant is distinct'
		);
		const old = fixture( {
				actor: 1,
				path: '/typing/evaluations/1/results',
			} ).data.rows.find( ( r ) => r.userId === 7 ),
			comparison = fixture( {
				actor: 1,
				path: '/typing/evaluations/1/comparison',
				query: {
					userId: 7,
				},
			} ).data;
		check(
			comparison.recalculated.effectiveCpm >
				comparison.recorded.effectiveCpm,
			'Correct spaces increase historical CPM'
		);
		check(
			old.inputAccuracy === comparison.recorded.inputAccuracy &&
				old.inputAccuracy < 100,
			'Official accuracy remains unchanged'
		);
		await corrected.locator( 'summary' ).click();
		check(
			await corrected.locator( '.ete-comparison-attempt' ).isVisible(),
			'Attempt-level comparison expands'
		);
		await page.screenshot( {
			path: path.join( out, 'comparison-desktop.png' ),
		} );
		for ( const width of [ 390, 834 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 390 ? 844 : 1112,
			} );
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'No document overflow ' + width
			);
			const d = await page
				.locator( '[data-field=comparison-dialog]' )
				.boundingBox();
			check(
				d.x >= 0 && d.y >= 0 && d.x + d.width <= width + 1,
				'Dialog remains in viewport'
			);
			await page.screenshot( {
				path: path.join( out, 'comparison-' + width + '.png' ),
			} );
		}
		for ( const width of [ 640, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: 844,
			} );
			check(
				await page
					.locator( '[data-field=comparison-results]' )
					.evaluate( ( el ) => el.scrollWidth <= el.clientWidth + 1 ),
				'Comparison has no forced minimum width at ' + width
			);
		}
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		check(
			await page
				.locator( '[data-field=comparison-dialog]' )
				.evaluate(
					( el ) =>
						el
							.querySelector( '[data-action=close-comparison]' )
							.getBoundingClientRect().top <
						el.querySelector( 'h3' ).getBoundingClientRect().bottom
				),
			'Close stays beside the mobile title'
		);
		await page.evaluate(
			() => ( document.documentElement.dataset.ojpScheme = 'dark' )
		);
		await page.screenshot( {
			path: path.join( out, 'comparison-dark.png' ),
		} );
		check(
			await page
				.locator( '[data-field=comparison-dialog]' )
				.evaluate(
					( el ) =>
						getComputedStyle( el ).color !==
							getComputedStyle( el ).backgroundColor &&
						getComputedStyle( el ).backgroundColor !==
							'rgb(255, 255, 255)'
				),
			'Comparison follows dark mode'
		);
		await page.evaluate(
			() => ( document.documentElement.dataset.ojpScheme = 'light' )
		);
		const download = page
			.waitForEvent( 'download' )
			.catch( async ( error ) => {
				console.error(
					'Comparison export diagnostics:',
					JSON.stringify( {
						progress: await page
							.locator( '[data-field=comparison-progress]' )
							.textContent(),
						message: await page
							.locator( '[data-field=message]' )
							.textContent(),
						busy: await page
							.locator( '[data-action=export-comparison]' )
							.isDisabled(),
					} )
				);
				throw error;
			} );
		await page.locator( '[data-action=export-comparison]' ).click();
		const file = await download,
			text = fs.readFileSync( await file.path(), 'utf8' );
		check(
			text.split( '\r\n' ).length === 31,
			'Comparison CSV exports all 30 targets, not one page'
		);
		check(
			text.includes( '새 정확도' ) &&
				text.includes( '원본 이력 부족' ) &&
				text.includes( '100' ),
			'CSV includes new values and unavailable history'
		);
		await page.keyboard.press( 'Escape' );
		check(
			await page
				.locator( '[popovertarget=ete-result-tools]' )
				.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
			'Escape restores toolbar focus'
		);
		check(
			comparisons >= count + 30,
			'Comparison only requests explicitly viewed/exported students'
		);
		const original = fixture( {
			actor: 1,
			path: '/typing/evaluations/1/edit',
		} ).data.evaluation;
		const ready = fixture( {
			actor: 1,
			path: '/typing/evaluations',
			method: 'POST',
			body: {
				...original,
				title: '집중 화면 참여 확인',
				version: 'typing-verified-v4',
				maxAttempts: 1,
			},
		} ).data.evaluation;
		fixture( {
			actor: 1,
			path: '/typing/evaluations/' + ready.id + '/status',
			method: 'POST',
			body: {
				status: 'open',
			},
		} );
		for ( const [ width, height, scheme ] of [
			[ 1280, 900, 'light' ],
			[ 834, 1112, 'dark' ],
			[ 390, 844, 'light' ],
		] ) {
			await page.setViewportSize( {
				width,
				height,
			} );
			await page.goto( url );
			await page.evaluate(
				( s ) => ( document.documentElement.dataset.ojpScheme = s ),
				scheme
			);
			await page.waitForFunction(
				() =>
					document.querySelector( '[data-typing-assignment-count]' )
						.textContent === '1'
			);
			const toggle = page.locator( '[data-typing-assignment-toggle]' ),
				modal = page.locator( '[data-eg-panel=classroom]' ),
				card = page.locator(
					`[data-typing-assignment-card="${ ready.id }"]`
				);
			await toggle.click();
			check(
				await card.isVisible(),
				'Normal classroom card visible ' + width
			);
			await page.keyboard.press( 'Escape' );
			check(
				await toggle.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
				'Normal modal restores focus ' + width
			);
			await studentMenu( page );
			await page
				.locator( '.eg-focus-button[aria-label="집중 화면"]' )
				.click();
			await toggle.click();
			check(
				( await modal.isVisible() ) && ( await card.isVisible() ),
				'Focused classroom card visible ' + width
			);
			check(
				( await modal
					.locator( '[data-typing-assignment-panel]' )
					.evaluate(
						( el ) => getComputedStyle( el ).display !== 'none'
					) ) &&
					( await modal
						.locator( '[data-typing-assignments]' )
						.evaluate(
							( el ) => getComputedStyle( el ).display !== 'none'
						) ),
				'Both assessment layers remain visible ' + width
			);
			check(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				),
				'Focused classroom fits viewport ' + width
			);
			await page.screenshot( {
				path: path.join( out, 'focus-classroom-' + width + '.png' ),
			} );
			await page.keyboard.press( 'Escape' );
			check(
				( await page.locator( '.eg-focus-dialog' ).isVisible() ) &&
					( await toggle.evaluate(
						( el ) =>
							el ===
							document.documentElement.ownerDocument.activeElement
					) ),
				'Escape closes only classroom and restores focus ' + width
			);
			await toggle.click();
			await card.locator( '[data-typing-evaluation]' ).click();
			await page.waitForFunction( ( id ) => {
				const g =
					document.querySelector( '[data-code-typing]' ).__CodeTyping;
				return (
					g.verified.evaluation?.id === id &&
					g.root.hasAttribute( 'data-typing-evaluation-selected' ) &&
					! document
						.querySelector( '[data-typing-assignment-panel]' )
						.closest( '.eg-panel-dialog' )
				);
			}, ready.id );
			check(
				( await page.locator( '[data-typing-leave]' ).isVisible() ) &&
					( await page.evaluate( () => {
						const g =
							document.querySelector(
								'[data-code-typing]'
							).__CodeTyping;
						return g.state.status === 'idle' && ! g.verified.remote;
					} ) ),
				'Focused assessment ready without starting a run ' + width
			);
			await page.locator( '[data-typing-leave]' ).click();
			await card.waitFor( {
				state: 'visible',
			} );
			check(
				! ( await page.locator( '.eg-focus-dialog' ).count() ),
				'Return to classroom restores normal board ' + width
			);
			await page.keyboard.press( 'Escape' );
		}
		check(
			fixture( {
				actor: 7,
				path: '/typing/assigned',
			} ).data.evaluations.find( ( e ) => e.id === ready.id ).attempts
				.length === 0,
			'Opening and choosing assessments never consumes attempts'
		);
		await page.setViewportSize( {
			width: 1280,
			height: 900,
		} );
		await page.goto( url );
		await page.locator( '[data-mode=short]' ).click();
		const input = page.locator( '[data-field=input]' );
		const target = await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.currentSample().content
			),
			space = target.indexOf( ' ' );
		check( space >= 0, 'Practice has whitespace' );
		await input.fill( target.slice( 0, space ) + 'x' );
		check(
			( await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.metrics().accuracy
			) ) < 100,
			'Wrong space lowers accuracy'
		);
		await input.press( 'Backspace' );
		await input.press( 'Space' );
		let m = await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.metrics()
		);
		check(
			m.accuracy === 100 &&
				m.validCharacters ===
					space +
						Math.min(
							1,
							Math.floor(
								( (
									target.split( '\n' )[ 0 ].match( /\s/g ) ||
									[]
								).length *
									space ) /
									target
										.split( '\n' )[ 0 ]
										.replace( /\s/g, '' ).length
							)
						),
			'Corrected space restores accuracy and earns only line-proportional credit'
		);
		await page.goto( url );
		await page.locator( '[data-mode=long]' ).click();
		const full = await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.currentSample().content
			),
			line = full.indexOf( '\n' );
		check( line >= 0, 'Practice has a linebreak' );
		await studentMenu( page );
		await page
			.locator( '[data-field=line-ending]' )
			.selectOption( 'space-enter' );
		await page.keyboard.press( 'Escape' );
		await input.fill( full.slice( 0, line ) );
		await input.press( 'Space' );
		m = await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.metrics()
		);
		check(
			( await input.inputValue() ) === full.slice( 0, line + 1 ) &&
				m.accuracy === 100 &&
				m.validCharacters === line + 1,
			'Space becomes one accepted linebreak under the option'
		);
		await page.goto( url );
		await page.locator( '[data-mode=long]' ).click();
		await studentMenu( page );
		await page
			.locator( '[data-field=line-ending]' )
			.selectOption( 'enter' );
		await page.keyboard.press( 'Escape' );
		const strict = await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.currentSample().content
			),
			end = strict.indexOf( '\n' );
		await input.fill( strict.slice( 0, end ) );
		await input.press( 'Space' );
		check(
			( await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.metrics().accuracy
			) ) < 100,
			'Strict linebreak rejects Space'
		);
		await input.press( 'Backspace' );
		await input.press( 'Enter' );
		check(
			( await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.metrics().accuracy
			) ) === 100,
			'Enter correction restores accuracy'
		);
		await page.screenshot( {
			path: path.join( out, 'practice-desktop.png' ),
		} );
		check( errors.length === 0, 'No page errors: ' + errors.join( '; ' ) );
		console.log(
			'PASS: ' +
				checks +
				' browser v4 practice, historical comparison, frozen policy, CSV, keyboard and responsive checks.'
		);
	} finally {
		await browser.close();
		await new Promise( ( r ) => server.close( r ) );
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
