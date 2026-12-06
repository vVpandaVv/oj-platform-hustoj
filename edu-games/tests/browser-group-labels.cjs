/* Real EDU SQL aggregate -> production ranking renderer/JS. Isolated SDK membership. */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { spawnSync } = require( 'node:child_process' );
const { createHash } = require( 'node:crypto' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH || 'playwright' );
const root = path.resolve( __dirname, '..' );
const core = path.resolve( root, '../oj-integration-rebuild/oj-platform' );
const actualWordPress = process.argv.includes( '--wordpress' );
const out = path.resolve(
	process.argv[ 2 ] ||
		path.join(
			root,
			'../_notes/verification/design-application-audit-20261204/learning/group-labels/official'
		)
);
fs.mkdirSync( out, { recursive: true } );
const php = process.env.PHP_BINARY || 'D:/php/php.exe';
const aggregate = spawnSync(
	php,
	[
		'-d',
		'extension=pdo_sqlite',
		path.join(
			root,
			actualWordPress
				? 'tests/platform-group-labels-wordpress.php'
				: 'tests/platform-group-rankings.php'
		),
		'--emit-label-fixtures',
	],
	{ encoding: 'utf8' }
);
assert.equal( aggregate.status, 0, aggregate.stderr );
const marker = 'OJ_GROUP_LABEL_FIXTURES:';
assert.ok( aggregate.stdout.includes( marker ) );
const fixtures = JSON.parse(
	aggregate.stdout.slice( aggregate.stdout.indexOf( marker ) + marker.length )
);
fs.writeFileSync(
	path.join( out, 'source-response.json' ),
	JSON.stringify( fixtures, null, 2 ) + '\n'
);
fs.writeFileSync(
	path.join( out, 'sql-regression.log' ),
	aggregate.stdout.slice( 0, aggregate.stdout.indexOf( marker ) )
);
const fragment = spawnSync(
	php,
	[ path.join( root, 'tests/browser-fixture.php' ) ],
	{
		input: JSON.stringify( { action: 'html', game: 'group-leaderboard' } ),
		encoding: 'utf8',
	}
);
assert.equal( fragment.status, 0, fragment.stderr );
const sourceFiles = [
	'src/Groups/Group_Ranking_Service.php',
	'assets/rankings/page.js',
	'assets/rankings/page.css',
];
const hashes = () =>
	Object.fromEntries(
		sourceFiles
			.map( ( file ) => [
				file,
				createHash( 'sha256' )
					.update( fs.readFileSync( path.join( root, file ) ) )
					.digest( 'hex' ),
			] )
			.concat(
				[
					'resources/ui/css/oj-ui-system.css',
					'resources/ui/js/oj-ui.js',
					'modules/Groups/Infrastructure/WordPress/WordPressVisibleGroupLabelsHookHandler.php',
					'modules/Groups/Application/GroupService.php',
				].map( ( file ) => [
					'core/' + file,
					createHash( 'sha256' )
						.update( fs.readFileSync( path.join( core, file ) ) )
						.digest( 'hex' ),
				] )
			)
	);
const before = hashes();
const observations = [],
	errors = [];
let checks = 0;
function check( value, message ) {
	assert.ok( value, message );
	checks++;
}

( async () => {
	const browser = await chromium.launch( {
		headless: true,
		channel: 'chrome',
	} );
	try {
		const context = await browser.newContext();
		let role = 'student';
		await context.route( 'https://group-labels.test/**', ( route ) => {
			const url = new URL( route.request().url() );
			if ( url.pathname === '/fixture' ) {
				return route.fulfill( {
					contentType: 'text/html',
					body: `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/core/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/plugins/edu-games/assets/rankings/pager.css"><link rel="stylesheet" href="/plugins/edu-games/assets/rankings/page.css"><script defer src="/core/resources/ui/js/oj-ui.js"></script><script defer src="/plugins/edu-games/assets/rankings/pager.js"></script><script defer src="/plugins/edu-games/assets/rankings/page.js"></script></head><body class="ojp-app"><main>${ fragment.stdout }</main></body></html>`,
				} );
			}
			if ( url.pathname.endsWith( '/leaderboards/groups' ) ) {
				return route.fulfill( {
					contentType: 'application/json',
					body: JSON.stringify( fixtures[ role ] ),
				} );
			}
			const isCore = url.pathname.startsWith( '/core/' );
			const prefix = isCore ? '/core/' : '/plugins/edu-games/';
			if ( ! url.pathname.startsWith( prefix ) ) {
				return route.fulfill( { status: 404, body: '' } );
			}
			const base = isCore ? core : root;
			const file = path.resolve(
				base,
				decodeURIComponent( url.pathname.slice( prefix.length ) )
			);
			if (
				! file.startsWith( base + path.sep ) ||
				! fs.existsSync( file )
			) {
				return route.fulfill( { status: 404, body: '' } );
			}
			const ext = path.extname( file );
			return route.fulfill( {
				path: file,
				contentType:
					{
						'.js': 'text/javascript',
						'.css': 'text/css',
						'.svg': 'image/svg+xml',
						'.woff2': 'font/woff2',
					}[ ext ] || 'application/octet-stream',
			} );
		} );
		const page = await context.newPage();
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		for ( role of [ 'student', 'admin', 'schoolManager' ] ) {
			for ( const width of [ 1440, 390, 320 ] ) {
				for ( const scheme of [ 'light', 'dark' ] ) {
					await page.setViewportSize( { width, height: 1000 } );
					await page.goto(
						'https://group-labels.test/fixture?game=binary-conversion&records=arcade'
					);
					await page.waitForFunction(
						() =>
							document.querySelectorAll(
								'[data-er-board] tbody tr'
							).length > 0
					);
					await page.evaluate(
						( value ) => window.OJP.theme.setScheme( value ),
						scheme
					);
					const labels = await page
						.locator( '[data-er-board] tbody tr td:nth-child(2)' )
						.allTextContents();
					for ( const [ index, row ] of fixtures[
						role
					].standings.entries() ) {
						check(
							labels[ index ].includes( row.groupName ),
							role +
								': response label reaches the same ranking row ' +
								row.groupName
						);
						if ( row.groupAlias ) {
							check(
								labels[ index ].includes(
									'비교 식별자 ' + row.groupAlias
								),
								'private alias is explicitly secondary, not a group name'
							);
						}
					}
					if ( role === 'student' ) {
						check(
							(
								await page
									.locator( '[data-er-mine]' )
									.innerText()
							).includes(
								actualWordPress ? 'A 가입 비공개' : '정보 3반'
							),
							'own-group summary uses the canonical SDK name'
						);
					}
					if ( role === 'admin' ) {
						check(
							labels.every(
								( label ) => ! label.includes( '이름 비공개' )
							),
							'authorized site-manager names never become pseudonymous codes'
						);
					}
					if ( role === 'schoolManager' ) {
						if ( actualWordPress ) {
							for ( const label of [
								'B 다른 학교 공개',
								'B 비공개',
								'관리자 소유 비공개',
							] ) {
								check(
									labels.some( ( value ) =>
										value.includes( label )
									),
									'authorized B-school name preserved'
								);
							}
							check(
								! labels.some( ( value ) =>
									value.includes( 'A 공개 학급' )
								),
								'other-school public name remains hidden'
							);
						} else {
							check(
								labels.filter( ( label ) =>
									/정보 [1-4]반/.test( label )
								).length === 4,
								'school-manager authorized names remain exact'
							);
						}
					}
					check(
						await page
							.locator( 'html' )
							.evaluate(
								( el ) => el.scrollWidth <= innerWidth + 1
							),
						'no document overflow'
					);
					check(
						await page
							.locator( '[data-er-leaders] .er-leader > div' )
							.evaluateAll(
								( nodes ) =>
									nodes.length === 3 &&
									nodes.every( ( node ) => {
										const name = node
											.querySelector( ':scope > strong' )
											.getBoundingClientRect();
										const score = node
											.querySelector( ':scope > span' )
											.getBoundingClientRect();
										return (
											node.getBoundingClientRect()
												.width >= 100 &&
											name.bottom <= score.top + 1
										);
									} )
							),
						'top-three real group names use the text column, never the 32px rank column'
					);
					observations.push( { role, width, scheme, labels } );
					await page.screenshot( {
						path: path.join(
							out,
							`${ role }-${ width }-${ scheme }.png`
						),
						fullPage: false,
					} );
				}
			}
		}
		assert.deepEqual( errors, [] );
		assert.deepEqual( hashes(), before );
		fs.writeFileSync(
			path.join( out, 'browser.json' ),
			JSON.stringify(
				{
					passed: true,
					checks,
					observations,
					errors,
					before,
					after: hashes(),
					actualWordPressFilter: actualWordPress,
					limits: actualWordPress
						? 'Actual WordPress WP_Hook + production platform GroupService/repository/ContextGateway and EDU aggregate/renderer/JS, using disposable SQLite, synthetic current accounts/membership and a deterministic test salt. No operating WordPress bootstrap, live school or remote API. Native group permissions/membership and score arithmetic remain unchanged.'
						: 'Production EDU SQL/REST payload -> production Ranking_Page_Renderer and page.js, with synthetic authorized SDK catalogs and a metadata-filter contract double. No operating WordPress or real school; actual platform WP_Hook/SQL integration is a separately recorded run.',
				},
				null,
				2
			) + '\n'
		);
		console.log(
			`PASS: ${ checks } real-response group label browser checks.`
		);
	} finally {
		await browser.close();
	}
} )().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
