/* Actual group Controller + platform/game SQLite -> production ranking renderer/browser. */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { spawnSync } = require( 'node:child_process' );
const { createHash } = require( 'node:crypto' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH || 'playwright' );
const root = path.resolve( __dirname, '..' );
const core = path.resolve( root, '../oj-integration-rebuild/oj-platform' );
const php = process.env.PHP_BINARY || 'D:/php/php.exe';
const out = path.resolve(
	process.argv[ 2 ] ||
		path.join(
			root,
			'../_notes/verification/group-member-ranking-20261204/frontend/actual-source-browser'
		)
);
fs.mkdirSync( out, { recursive: true } );
function runPHP( args, input ) {
	const result = spawnSync( php, [ '-d', 'extension=pdo_sqlite', ...args ], {
		cwd: root,
		input,
		encoding: 'utf8',
		maxBuffer: 12e6,
	} );
	assert.equal( result.status, 0, result.stderr + result.stdout );
	return result.stdout;
}
const fixtureLog = runPHP( [
	'tests/group-members-rankings.php',
	'--emit-fixtures',
] );
const marker = 'OJ_GROUP_MEMBER_FIXTURES:';
assert( fixtureLog.includes( marker ) );
const fixtures = JSON.parse(
	fixtureLog.slice( fixtureLog.lastIndexOf( marker ) + marker.length )
);
fs.writeFileSync(
	path.join( out, 'backend-regression.log' ),
	fixtureLog.slice( 0, fixtureLog.lastIndexOf( marker ) )
);
const inputFiles = [
	[ root, 'assets/rankings/page.js' ],
	[ root, 'assets/rankings/page.css' ],
	[ root, 'assets/rankings/pager.js' ],
	[ root, 'src/Blocks/Ranking_Page_Renderer.php' ],
	[ root, 'src/Groups/Group_Ranking_Service.php' ],
	[ core, 'resources/ui/css/oj-ui-system.css' ],
	[ core, 'resources/ui/js/oj-ui.js' ],
];
const hashes = () =>
	Object.fromEntries(
		inputFiles.map( ( [ base, name ] ) => [
			path
				.relative( root, path.join( base, name ) )
				.replaceAll( '\\', '/' ),
			createHash( 'sha256' )
				.update( fs.readFileSync( path.join( base, name ) ) )
				.digest( 'hex' ),
		] )
	);
const before = hashes();
let checks = 0,
	actor = fixtures.config.student;
const responses = [],
	observations = [],
	errors = [];
const responseCache = new Map();
const check = ( value, message ) => {
	assert.ok( value, message );
	checks++;
};
( async () => {
	const browser = await chromium.launch( {
		channel: 'chrome',
		headless: true,
	} );
	try {
		const context = await browser.newContext();
		await context.route( 'https://group-members.test/**', ( route ) => {
			const url = new URL( route.request().url() );
			if ( url.pathname === '/fixture' ) {
				const fragment = runPHP(
					[ 'tests/browser-fixture.php' ],
					JSON.stringify( {
						action: 'html',
						game: 'ranking-page',
						userId: actor,
						admin: actor === fixtures.config.teacher,
					} )
				);
				return route.fulfill( {
					contentType: 'text/html',
					body: `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/core/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/plugins/edu-games/assets/rankings/pager.css"><link rel="stylesheet" href="/plugins/edu-games/assets/rankings/page.css"><script defer src="/core/resources/ui/js/oj-ui.js"></script><script defer src="/plugins/edu-games/assets/rankings/pager.js"></script><script defer src="/plugins/edu-games/assets/rankings/page.js"></script></head><body class="ojp-app"><main>${ fragment }</main></body></html>`,
				} );
			}
			if ( url.pathname.endsWith( '/leaderboards/group-members' ) ) {
				const query = Object.fromEntries( url.searchParams );
				const key = JSON.stringify( { actor, query } );
				if ( ! responseCache.has( key ) ) {
					const output = runPHP( [
						'tests/group-members-rankings.php',
						'--request',
						JSON.stringify( { actor, query } ),
					] );
					const prefix = 'OJ_GROUP_MEMBER_RESPONSE:';
					assert( output.includes( prefix ) );
					responseCache.set(
						key,
						JSON.parse(
							output.slice(
								output.lastIndexOf( prefix ) + prefix.length
							)
						)
					);
				}
				const response = responseCache.get( key );
				responses.push( { actor, query, ...response } );
				return route.fulfill( {
					status: response.status,
					contentType: 'application/json',
					body: JSON.stringify( response.body ),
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
			return route.fulfill( {
				path: file,
				contentType:
					{
						'.css': 'text/css',
						'.js': 'text/javascript',
						'.svg': 'image/svg+xml',
						'.woff2': 'font/woff2',
					}[ path.extname( file ) ] || 'application/octet-stream',
			} );
		} );
		const page = await context.newPage();
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		const ready = () =>
			page.waitForFunction( () => {
				const element = document.querySelector(
					'[data-rankings-page]'
				);
				return (
					element?.__RankingPage?.scope === 'members' &&
					document
						.querySelector( '[data-er-board]' )
						?.getAttribute( 'aria-busy' ) === 'false' &&
					document.querySelector( '[data-er-status]' )
						?.textContent !== '기록 조회 중'
				);
			} );
		const cases = [
			{
				id: 'arcade',
				game: 'binary-conversion',
				records: 'arcade',
				expected: fixtures.arcade,
			},
			{
				id: 'play',
				game: fixtures.config.play.game,
				records: fixtures.config.play.variant,
				level: fixtures.config.play.level,
				expected: fixtures.play,
			},
			{
				id: 'verified',
				game: 'cipher-vault',
				records: 'verified-arcade',
				level: 'standard',
				expected: fixtures.verifiedArcade,
			},
			{
				id: 'typing',
				game: fixtures.config.typing.game,
				records: fixtures.config.typing.variant,
				level: fixtures.config.typing.level,
				expected: fixtures.typing,
			},
		];
		for ( const item of cases ) {
			for ( const width of [ 1440, 390, 320 ] ) {
				for ( const scheme of [ 'light', 'dark' ] ) {
					await page.setViewportSize( { width, height: 1000 } );
					const query = new URLSearchParams( {
						scope: 'members',
						group_id: fixtures.config.group,
						game: item.game,
						records: item.records,
						level: item.level || '',
					} );
					await page.goto(
						'https://group-members.test/fixture?' + query
					);
					await ready();
					await page.evaluate(
						( value ) => window.OJP.theme.setScheme( value ),
						scheme
					);
					check(
						( await page
							.locator( '[data-er-member-group]' )
							.inputValue() ) === fixtures.config.group,
						'actual authorized group selected'
					);
					check(
						( await page
							.locator( '[data-er-member-group] option' )
							.count() ) === item.expected.groups.length,
						'exact SDK membership options; public discovery not used'
					);
					check(
						( await page
							.locator( '[data-er-count]' )
							.textContent() ) ===
							item.expected.pagination.total + '명',
						'completed record count, not full roster'
					);
					check(
						( await page
							.locator( '[data-er-mine]' )
							.textContent() ) ===
							item.expected.mine.rank + '위',
						'own rank remains available off page'
					);
					check(
						/내 최고 0/.test(
							await page
								.locator( '[data-er-mine-note]' )
								.textContent()
						),
						'actual stored own zero is retained'
					);
					check(
						( await page
							.locator( '[data-er-count-label]' )
							.textContent() ) === '기록 보유 학생',
						'denominator is explicit'
					);
					check(
						( await page.locator( '.er-leader' ).count() ) === 3,
						'original source top3'
					);
					check(
						await page
							.locator( '[data-rankings-page]' )
							.evaluate(
								( node ) =>
									node.scrollWidth <= node.clientWidth + 1
							),
						'fits actual theme and viewport'
					);
					check(
						( await page.evaluate(
							() => document.documentElement.dataset.ojpScheme
						) ) === scheme,
						'actual theme state'
					);
					const expectsLevel = await page
						.locator( '[data-rankings-page]' )
						.evaluate(
							( node ) =>
								node.__RankingPage.variant.levels.length >= 2
						);
					check(
						( await page
							.locator( '[data-er-level-label]' )
							.isVisible() ) === expectsLevel,
						'actual hidden filter visibility preserves the selected game options'
					);
					const firstName = await page
						.locator( '[data-rank-row] td:nth-child(2)' )
						.first()
						.textContent();
					const expectedName =
						item.expected.standings[ 0 ].playerName ||
						item.expected.standings[ 0 ].name;
					check(
						firstName.includes( expectedName ),
						'source public-name projection reaches the same row'
					);
					if ( item.id === 'typing' ) {
						check(
							/CPM/.test(
								await page
									.locator( 'th.er-numeric' )
									.textContent()
							),
							'original typing unit retained'
						);
					}
					observations.push( {
						case: item.id,
						width,
						scheme,
						total: item.expected.pagination.total,
						mine: item.expected.mine,
						firstName,
						actualColor: await page
							.locator( '[data-rankings-page]' )
							.evaluate(
								( node ) => getComputedStyle( node ).color
							),
					} );
					if (
						width === 320 ||
						( width === 1440 && scheme === 'light' )
					) {
						await page.screenshot( {
							path: path.join(
								out,
								`${ item.id }-${ width }-${ scheme }.png`
							),
							fullPage: true,
						} );
					}
				}
			}
		}
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await page.goto(
			`https://group-members.test/fixture?scope=members&group_id=${ fixtures.config.group }&game=binary-conversion&records=arcade`
		);
		await ready();
		await page.locator( '[data-rank-page=last]' ).click();
		await ready();
		check(
			( await page.locator( '[data-rank-row]' ).count() ) === 15,
			'actual75 entries page4 is15 rows'
		);
		check(
			( await page
				.locator( '[data-rank-row]' )
				.last()
				.locator( 'b' )
				.textContent() ) === '0',
			'actual own last page zero shown'
		);
		check(
			( await page.locator( '[data-er-mine]' ).textContent() ) === '75위',
			'same group personal rank persists on page4'
		);
		actor = fixtures.config.teacher;
		await page.goto(
			'https://group-members.test/fixture?scope=members&game=binary-conversion&records=arcade'
		);
		await ready();
		check(
			( await page
				.locator( '[data-er-member-group] option' )
				.count() ) === fixtures.teacher.groups.length,
			'teacher only real managed groups'
		);
		await page
			.locator( '[data-er-member-group]' )
			.selectOption( fixtures.config.emptyTeacherGroup );
		await ready();
		check(
			/첫 기록/.test(
				await page.locator( '[data-er-board]' ).textContent()
			),
			'authorized empty group is not access failure'
		);
		check(
			( await page.locator( '[data-rank-row]' ).count() ) === 0,
			'no invented zero records in empty group'
		);
		actor = fixtures.config.student;
		await page.goto(
			`https://group-members.test/fixture?scope=members&group_id=${ fixtures.config.forbiddenStudentGroup }&game=binary-conversion&records=arcade`
		);
		await page.locator( '[data-er-action=member-groups]' ).waitFor();
		check(
			( await page.locator( '[data-rank-row]' ).count() ) === 0,
			'actual forbidden student group remains empty'
		);
		check(
			await page.locator( '[data-er-highlights]' ).isHidden(),
			'forbidden top3 removed'
		);
		check(
			await page.locator( '[data-er-member-group]' ).isDisabled(),
			'forbidden response without group metadata has explicit recovery'
		);
		await page.locator( '[data-er-action=member-groups]' ).click();
		await ready();
		check(
			( await page.locator( '[data-er-member-group]' ).inputValue() ) ===
				fixtures.config.group,
			'explicit recovery re-queries own group only'
		);
		check(
			responses.some( ( response ) => response.status === 403 ),
			'actual Controller403, no client-only imitation'
		);
		assert.deepEqual( errors, [] );
		checks++;
		const after = hashes();
		assert.deepEqual( before, after );
		checks++;
		fs.writeFileSync(
			path.join( out, 'results.json' ),
			JSON.stringify(
				{
					status: 'passed',
					checks,
					observations,
					errors,
					before,
					after,
					sourceStable: true,
					responses,
					limits: 'Actual production Controller, SDK GroupService/CoreGateway and owned group/game SQLite with actual ranking renderer/JS/CSS. Actor/membership boundary uses synthetic fixture; HTTP route fulfills the exact Controller response. No operating WP REST bootstrap, real nonce or external service.',
				},
				null,
				2
			) + '\n'
		);
		console.log(
			`PASS: ${ checks } actual group-member source/browser checks.`
		);
	} finally {
		await browser.close();
	}
} )().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
