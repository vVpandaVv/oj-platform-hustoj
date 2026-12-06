/* Dedicated ranking page, real PHP renderer and browser runtime; example data only. */
const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const { chromium } = require(
	process.env.PLAYWRIGHT_PATH ||
		'../../_archived/readcontents-library/node_modules/playwright'
);
const root = path.resolve( __dirname, '..' ),
	out = path.resolve(
		process.env.RANKING_TEST_OUTPUT ||
			path.join( root, '../_notes/tmp/edu-rankings-active' )
	);
fs.mkdirSync( out, {
	recursive: true,
} );
const names = [
	'김하늘',
	'이도윤',
	'박지우',
	'최서연',
	'정시우',
	'한유진',
	'윤다은',
	'강지호',
	'신예린',
	'임서준',
	'조수아',
	'송민재',
];
const stores = new Map();
let reads = 0;
let membersMode = 'normal';
const memberReads = [],
	memberDelays = new Map();
const core = path.resolve( root, '../oj-integration-rebuild/oj-platform' );
function rowsFor( key ) {
	if ( ! stores.has( key ) ) {
		stores.set(
			key,
			Array.from(
				{
					length: 180,
				},
				( _, i ) => ( {
					id: i + 1,
					userId: i + 1,
					playerName:
						i < names.length ? names[ i ] : `도전자 ${ i + 1 }`,
					score: i === 179 ? 0 : 198450 - i * 925,
					accuracy: Math.round( ( 99.8 - i * 0.12 ) * 10 ) / 10,
					durationSeconds: 45 + i,
					rank: i + 1,
				} )
			)
		);
	}
	return stores.get( key );
}
const server = http.createServer( async ( req, res ) => {
	const url = new URL( req.url, 'http://127.0.0.1' ),
		admin = req.headers[ 'x-preview-admin' ] === '1';
	const json = ( data, status = 200 ) => {
		res.writeHead( status, {
			'Content-Type': 'application/json; charset=utf-8',
			'Cache-Control': 'no-store',
		} );
		res.end( JSON.stringify( data ) );
	};
	try {
		if ( url.pathname.startsWith( '/core/' ) ) {
			const file = path.resolve( core, url.pathname.slice( 6 ) );
			if (
				! file.startsWith( core + path.sep ) ||
				! fs.existsSync( file )
			) {
				res.writeHead( 404 );
				return res.end();
			}
			res.setHeader(
				'Content-Type',
				{
					'.js': 'text/javascript',
					'.css': 'text/css',
					'.woff2': 'font/woff2',
					'.svg': 'image/svg+xml',
				}[ path.extname( file ) ] || 'application/octet-stream'
			);
			return res.end( fs.readFileSync( file ) );
		}
		const asset = url.pathname.replace( /^\/plugins\/edu-games/, '' );
		if ( asset.startsWith( '/assets/' ) ) {
			const file = path.resolve( root, '.' + asset );
			if (
				! file.startsWith( root + path.sep ) ||
				! fs.existsSync( file )
			) {
				res.writeHead( 404 );
				return res.end();
			}
			res.setHeader(
				'Content-Type',
				( () => {
					if ( file.endsWith( '.js' ) ) {
						return 'application/javascript';
					}
					if ( file.endsWith( '.svg' ) ) {
						return 'image/svg+xml';
					}
					return 'text/css';
				} )()
			);
			return res.end( fs.readFileSync( file ) );
		}
		if ( url.pathname === '/' ) {
			const isAdmin = url.searchParams.get( 'admin' ) === '1';
			const php = spawnSync(
				process.env.PHP_BINARY || 'D:/php/php.exe',
				[ 'tests/browser-fixture.php' ],
				{
					cwd: root,
					input: JSON.stringify( {
						action: 'html',
						game: url.searchParams.get( 'embed' ) || 'ranking-page',
						admin: isAdmin,
					} ),
					encoding: 'utf8',
					maxBuffer: 8e6,
				}
			);
			if ( php.status !== 0 ) {
				throw Error( php.stderr );
			}
			const identity = `<script>const originalFetch=fetch.bind(window);window.fetch=(url,options={})=>originalFetch(url,{...options,headers:{...options.headers,'X-Preview-Admin':'${ isAdmin ? '1' : '0' }'},...( ${ url.searchParams.get( 'ignore_abort' ) === '1' } ? {signal:undefined} : {} )});</script>`;
			res.setHeader( 'Content-Type', 'text/html; charset=utf-8' );
			return res.end(
				`<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>게임 순위 디자인 미리보기</title><style>body{margin:0;background:var(--ojp-color-surface,#fff);color:var(--ojp-color-ink,#1d1d1f);font-family:var(--ojp-font-sans)}main{max-width:1160px;margin:0 auto;padding:0 20px 40px}.preview-note{display:flex;align-items:center;justify-content:space-between;max-width:1120px;margin:0 auto 20px;padding:12px 0;border-bottom:1px solid var(--ojp-color-line,#e4e4e8);font-size:11px;color:var(--ojp-color-muted,#6e6e73)}.preview-note a{color:inherit;text-decoration:none}</style><link rel="stylesheet" href="/core/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/assets/rankings/pager.css"><link rel="stylesheet" href="/assets/rankings/page.css">${ identity }</head><body class="ojp-app"><main><div class="preview-note"><span>디자인 미리보기 · 예시 데이터${ isAdmin ? ' · 관리자' : '' }</span><a href="?admin=${ isAdmin ? '0' : '1' }">${ isAdmin ? '학생 화면' : '관리자 화면' }</a></div>${ php.stdout }</main><script src="/core/resources/ui/js/oj-ui.js"></script><script src="/assets/rankings/pager.js"></script><script src="/assets/rankings/page.js"></script></body></html>`
			);
		}
		if ( ! url.pathname.startsWith( '/edu-games/v1/' ) ) {
			res.writeHead( 404 );
			return res.end( 'Preview only' );
		}
		let raw = '';
		for await ( const c of req ) {
			raw += c;
		}
		const body = raw ? JSON.parse( raw ) : {};
		reads++;
		const game =
			url.pathname.match( /leaderboards\/game\/([^/]+)/ )?.[ 1 ] ||
			url.pathname.match(
				/\/(?:play|strategy|learning)\/([^/]+)/
			)?.[ 1 ] ||
			url.searchParams.get( 'game' ) ||
			'data-structure-lab';
		const modern = ! url.pathname.includes( '/leaderboards/' ),
			variant = modern ? url.pathname.split( '/' )[ 3 ] : 'arcade',
			key = game + ':' + variant;
		if ( url.pathname.endsWith( '/leaderboards/group-members' ) ) {
			const groups =
				membersMode === 'none'
					? []
					: [
							{ id: 'group:21', name: '알고리즘 탐험반' },
							{ id: 'group:22', name: '연결고리 심화반' },
							{
								id: 'group:23',
								name: '긴 그룹 이름 '.repeat( 20 ),
							},
						];
			if ( admin && groups.length ) {
				groups.push( { id: 'group:24', name: '교사 담당 그룹' } );
			}
			const selectedId =
				url.searchParams.get( 'group_id' ) || groups[ 0 ]?.id || '';
			memberReads.push( {
				game,
				variant: url.searchParams.get( 'variant' ),
				level: url.searchParams.get( 'level' ),
				groupId: selectedId,
				page: Number( url.searchParams.get( 'page' ) ),
				perPage: Number( url.searchParams.get( 'perPage' ) ),
			} );
			if ( membersMode === 'error' ) {
				return json(
					{ message: '잠시 순위를 조회할 수 없습니다.' },
					503
				);
			}
			const selectedGroup =
				groups.find( ( g ) => g.id === selectedId ) || null;
			if ( selectedId && ! selectedGroup ) {
				return json(
					{ message: '이 그룹의 순위를 볼 권한이 없습니다.' },
					403
				);
			}
			let total = 0;
			if ( selectedId === 'group:21' ) {
				total = 31;
			} else if ( selectedId === 'group:22' ) {
				total = 47;
			} else if ( selectedId === 'group:24' ) {
				total = 9;
			}
			const entries = Array.from( { length: total }, ( _, i ) => {
				const me = selectedId === 'group:22' ? i === 46 : i === 6;
				return {
					userId: me ? 7 : 100 + i,
					playerName: me
						? '나'
						: `${ selectedId === 'group:22' ? '연결고리' : '탐험반' } 학생 ${ i + 1 }`,
					isMe: me,
					rank: i + 1,
					score: i === total - 1 ? 0 : 1000 - i * 5,
					accuracy: 99.5,
					durationSeconds: 45 + i,
				};
			} );
			const mine = entries.find( ( row ) => row.isMe ) || null;
			const perPage = Number( url.searchParams.get( 'perPage' ) || 20 );
			const totalPages = Math.max( 1, Math.ceil( total / perPage ) );
			const pageNumber = Math.min(
				totalPages,
				Number( url.searchParams.get( 'page' ) || 1 )
			);
			const delay = memberDelays.get( selectedId ) || 0;
			if ( delay ) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, delay )
				);
			}
			if ( res.destroyed ) {
				return;
			}
			return json( {
				groups,
				selectedGroup,
				standings: entries.slice(
					( pageNumber - 1 ) * perPage,
					pageNumber * perPage
				),
				pagination: { page: pageNumber, perPage, total, totalPages },
				mine,
				overview: {
					top: entries.slice( 0, 3 ),
					topScore: entries[ 0 ]?.score ?? null,
					personal: mine,
					participants: total,
				},
			} );
		}
		if ( req.method === 'DELETE' ) {
			if ( ! admin ) {
				return json(
					{
						message: '권한 없음',
					},
					403
				);
			}
			const id = Number( url.pathname.split( '/' ).at( -1 ) );
			stores.set(
				game + ':arcade',
				rowsFor( game + ':arcade' ).filter( ( r ) => r.id !== id )
			);
			return json( {
				deleted: true,
			} );
		}
		if ( url.pathname.endsWith( '/archive' ) ) {
			return json( {
				records: [
					{
						version: '2026-09',
						level: 'board-01',
						score: 950,
						attempts: 3,
					},
				],
			} );
		}
		const teams = url.pathname.endsWith( '/leaderboards/groups' );
		let rows;
		if ( teams ) {
			rows = Array.from(
				{
					length: 60,
				},
				( _, i ) => ( {
					rank: i + 1,
					groupId: i + 1,
					groupName:
						[ '알고리즘 탐험대', '연결고리', '데이터 나침반' ][
							i
						] || `정보 ${ i + 1 }팀`,
					memberCount: 5,
					averageScore: 98320 - i * 670,
				} )
			);
		} else {
			rows = rowsFor( key ).map( ( r, i ) => ( {
				...r,
				rank: i + 1,
				score: ( () => {
					if ( modern ) {
						if ( i === 179 ) {
							return 0;
						}
						return 5740 - i * 25;
					}
					return r.score;
				} )(),
			} ) );
			if ( url.pathname.includes( '/leaderboards/team/' ) ) {
				rows = rows.slice( 0, 60 );
			}
			if ( modern ) {
				rows = rows.map( ( r ) => ( {
					...r,
					name: ( () => {
						if ( admin ) {
							return r.playerName;
						}
						if ( r.userId === 7 ) {
							return '나';
						}
						return '도전자';
					} )(),
					isMe: r.userId === 7,
					playerName: undefined,
				} ) );
			}
			if ( admin ) {
				rows = rows.map( ( r ) => ( {
					...r,
					deleteUrl: `/edu-games/v1/leaderboards/game/${ game }/records/${ modern ? 'run' : 'score' }/${ r.id }`,
				} ) );
			}
		}
		const perPage = Number(
				body.perPage || url.searchParams.get( 'perPage' ) || 20
			),
			totalPages = Math.max( 1, Math.ceil( rows.length / perPage ) ),
			page = Math.min(
				totalPages,
				Math.max(
					1,
					Number( body.page || url.searchParams.get( 'page' ) || 1 )
				)
			);
		const mine = rows.find( ( r ) => r.userId === 7 ),
			data = {
				pagination: {
					page,
					perPage,
					total: rows.length,
					totalPages,
				},
				overview: {
					topScore: rows[ 0 ]?.score ?? null,
					personal: mine
						? {
								rank: mine.rank,
								score: mine.score,
							}
						: null,
				},
				myRank: mine?.rank ?? null,
			};
		data[ teams ? 'standings' : 'leaderboard' ] = rows.slice(
			( page - 1 ) * perPage,
			page * perPage
		);
		if ( modern ) {
			data.level = body.level;
			data.levels = {
				[ body.level ]: {
					score: mine?.score || 0,
				},
			};
			if ( variant === 'learning' ) {
				data.history = [
					{
						started_at: '2026-11-03 03:00:00',
						completed_at: '2026-11-03 03:02:00',
						mode: 'assessment',
					},
				];
			}
		}
		return json( data );
	} catch ( e ) {
		console.error( e );
		json(
			{
				message: e.message,
			},
			500
		);
	}
} );
async function run() {
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	const base = `http://127.0.0.1:${ server.address().port }`;
	console.log( 'Ranking preview ' + base );
	if ( process.env.RANKING_PREVIEW ) {
		return;
	}
	const browser = await chromium.launch( {
			executablePath:
				process.env.BROWSER_EXECUTABLE ||
				'C:/Program Files/Google/Chrome/Application/chrome.exe',
			headless: true,
		} ),
		page = await browser.newPage( {
			viewport: {
				width: 1440,
				height: 1000,
			},
		} ),
		errors = [];
	let checks = 0;
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	page.setDefaultTimeout( 20000 );
	const wait = async ( text ) =>
		page.waitForFunction(
			( value ) =>
				document.querySelector(
					'[data-er-board] .edu-rank-pagination output'
				)?.textContent === value,
			text
		);
	try {
		await page.goto( base );
		await wait( '1 / 9' );
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 20 );
		assert.equal(
			await page.locator( '[data-er-member-label]' ).isVisible(),
			false
		);
		checks++;
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'7위'
		);
		checks += 2;
		assert.equal(
			reads,
			1,
			'only selected ranking fetched on initial page'
		);
		checks++;
		await page.screenshot( {
			path: path.join( out, 'desktop-view.png' ),
		} );
		await page.screenshot( {
			path: path.join( out, 'desktop.png' ),
			fullPage: true,
		} );
		await page.locator( '[data-rank-page=last]' ).click();
		await wait( '9 / 9' );
		assert.equal(
			await page
				.locator( '[data-rank-row]' )
				.last()
				.locator( 'b' )
				.textContent(),
			'0'
		);
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'7위'
		);
		checks += 2;
		await page.locator( '[data-rank-size]' ).selectOption( '50' );
		await wait( '1 / 4' );
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 50 );
		checks++;
		await page.locator( '[data-er-scope=groups]' ).click();
		await wait( '1 / 2' );
		assert.match(
			await page.locator( '[data-er-status]' ).textContent(),
			/60그룹/
		);
		checks++;
		assert.equal(
			await page
				.locator( '[data-er-game=missing-values],[data-er-team]' )
				.count(),
			0
		);
		await page.locator( '[data-er-game=typing-rhythm]' ).click();
		await wait( '1 / 4' );
		assert.match(
			await page.locator( '[data-er-play]' ).getAttribute( 'href' ),
			/games\/typing-rhythm$/
		);
		await page.locator( '[data-er-game=code-typing]' ).click();
		await page.locator( '[data-er-scope=groups]' ).click();
		await wait( '1 / 2' );
		assert.match(
			await page.locator( 'th.er-numeric' ).textContent(),
			/CPM/
		);
		checks += 3;
		await page.locator( '[data-er-game=binary-conversion]' ).click();
		await wait( '1 / 4' );
		await page.locator( '[data-rank-size]' ).selectOption( '20' );
		await wait( '1 / 9' );
		await page.locator( '[data-er-search]' ).fill( '장치' );
		assert.equal( await page.locator( '[data-er-game]' ).count(), 1 );
		checks++;
		await page.locator( '[data-er-search]' ).fill( '' );
		for ( const width of [ 1280, 834, 390, 320 ] ) {
			await page.setViewportSize( {
				width,
				height: width < 700 ? 844 : 1000,
			} );
			const geometry = await page
				.locator( '[data-rankings-page]' )
				.evaluate( ( r ) => ( {
					x: r.scrollWidth - r.clientWidth,
				} ) );
			assert(
				geometry.x <= 1,
				'fits ' + width + JSON.stringify( geometry )
			);
			checks++;
			if ( width === 390 ) {
				await page.screenshot( {
					path: path.join( out, 'mobile.png' ),
					fullPage: true,
				} );
			}
		}
		await page.setViewportSize( {
			width: 1440,
			height: 1000,
		} );
		await page.evaluate(
			() => ( document.documentElement.dataset.ojpScheme = 'dark' )
		);
		await page.screenshot( {
			path: path.join( out, 'dark.png' ),
			fullPage: true,
		} );
		checks++;
		await page.goto( base + '/?admin=1' );
		await wait( '1 / 9' );
		assert.equal( await page.locator( '.edu-rank-delete' ).count(), 20 );
		checks++;
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		assert( await page.locator( '.edu-rank-delete' ).first().isVisible() );
		assert(
			await page
				.locator( '[data-rank-row]' )
				.first()
				.evaluate( ( r ) => r.scrollWidth <= r.clientWidth + 1 )
		);
		checks += 2;
		await page.locator( '.edu-rank-delete' ).first().click();
		await page.locator( '.edu-rank-dialog [data-confirm]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-er-status]' )?.textContent ===
				'전체 179명'
		);
		assert.equal(
			await page.locator( '[data-er-top]' ).textContent(),
			'197,525'
		);
		checks++;
		for ( const [ embed, scope, total ] of [
			[ 'game-leaderboard', 'overall', '1 / 9' ],
			[ 'group-leaderboard', 'groups', '1 / 3' ],
		] ) {
			await page.goto( base + '?embed=' + embed );
			await wait( total );
			assert.equal(
				await page
					.locator( '[data-er-scope="' + scope + '"]' )
					.getAttribute( 'aria-selected' ),
				'true'
			);
			assert.equal(
				await page
					.locator(
						'[data-er-team],[data-er-game=outlier-detection]'
					)
					.count(),
				0
			);
			checks += 2;
		}
		await page.setViewportSize( { width: 1440, height: 1000 } );
		const memberWait = async ( groupId ) =>
			page.waitForFunction( ( id ) => {
				const r = document.querySelector(
					'[data-rankings-page]'
				)?.__RankingPage;
				return (
					r?.scope === 'members' &&
					r?.selectedGroup?.id === id &&
					document
						.querySelector( '[data-er-board]' )
						?.getAttribute( 'aria-busy' ) === 'false'
				);
			}, groupId );
		await page.goto( base + '?scope=members' );
		await memberWait( 'group:21' );
		await wait( '1 / 2' );
		assert.equal(
			new URL( page.url() ).searchParams.get( 'group_id' ),
			'group:21'
		);
		assert.equal(
			await page.locator( '[data-er-count-label]' ).textContent(),
			'기록 보유 학생'
		);
		assert.equal(
			await page.locator( '[data-er-count]' ).textContent(),
			'31명'
		);
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'7위'
		);
		checks += 4;
		await page.locator( '[data-rank-page=next]' ).click();
		await wait( '2 / 2' );
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 11 );
		assert.equal(
			await page
				.locator( '[data-rank-row]' )
				.last()
				.locator( 'b' )
				.textContent(),
			'0'
		);
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'7위'
		);
		assert.equal( await page.locator( '.er-leader' ).count(), 3 );
		checks += 4;
		await page
			.locator( '[data-er-member-group]' )
			.selectOption( 'group:22' );
		await memberWait( 'group:22' );
		await wait( '1 / 3' );
		assert.equal(
			await page.locator( '[data-er-count]' ).textContent(),
			'47명'
		);
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'47위'
		);
		assert.match(
			await page.locator( '[data-er-mine-note]' ).textContent(),
			/0점/
		);
		assert.match(
			await page.locator( '.er-leader' ).first().textContent(),
			/연결고리/
		);
		checks += 4;
		await page.locator( '[data-rank-size]' ).selectOption( '50' );
		await wait( '1 / 1' );
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 47 );
		checks++;
		await page.reload();
		await memberWait( 'group:22' );
		await wait( '1 / 3' );
		assert.equal(
			await page
				.locator( '[data-er-scope=members]' )
				.getAttribute( 'aria-selected' ),
			'true'
		);
		assert.equal(
			await page.locator( '[data-er-member-group]' ).inputValue(),
			'group:22'
		);
		checks += 2;
		await page.locator( '[data-er-game=code-typing]' ).click();
		await memberWait( 'group:22' );
		await wait( '1 / 3' );
		assert.match(
			await page.locator( 'th.er-numeric' ).textContent(),
			/CPM/
		);
		assert.match(
			await page.locator( '[data-er-mine-note]' ).textContent(),
			/0 유효 CPM/
		);
		checks += 2;
		await page.locator( '[data-er-variant]' ).selectOption( 'typing-v4' );
		await memberWait( 'group:22' );
		const secondLevel = await page
			.locator( '[data-er-level] option' )
			.nth( 1 )
			.getAttribute( 'value' );
		await page.locator( '[data-er-level]' ).selectOption( secondLevel );
		await memberWait( 'group:22' );
		assert.equal( memberReads.at( -1 ).groupId, 'group:22' );
		assert.equal( memberReads.at( -1 ).variant, 'typing-v4' );
		assert.equal( memberReads.at( -1 ).level, secondLevel );
		checks += 3;
		const themeColors = {};
		for ( const width of [ 1440, 390, 320 ] ) {
			for ( const scheme of [ 'light', 'dark' ] ) {
				await page.setViewportSize( { width, height: 1000 } );
				await page.evaluate(
					( value ) => window.OJP.theme.setScheme( value ),
					scheme
				);
				assert.equal(
					await page.evaluate(
						() => document.documentElement.dataset.ojpScheme
					),
					scheme
				);
				themeColors[ scheme ] = await page
					.locator( '[data-rankings-page]' )
					.evaluate( ( node ) => getComputedStyle( node ).color );
				assert.equal(
					await page.locator( '[data-er-scope]' ).count(),
					3
				);
				assert(
					await page
						.locator( '[data-rankings-page]' )
						.evaluate(
							( node ) => node.scrollWidth <= node.clientWidth + 1
						)
				);
				assert(
					await page
						.locator( '[data-er-member-group]' )
						.evaluate( ( node ) => {
							const r = node.getBoundingClientRect();
							return r.left >= 0 && r.right <= innerWidth;
						} )
				);
				await page.locator( '[data-er-scope=members]' ).focus();
				await page.keyboard.press( 'Home' );
				await wait( '1 / 9' );
				assert.equal(
					await page.locator( '[data-er-member-label]' ).isVisible(),
					false
				);
				checks++;
				assert.equal(
					await page
						.locator( '[data-er-scope=overall]' )
						.evaluate(
							( node ) =>
								node === node.ownerDocument.activeElement
						),
					true
				);
				await page.keyboard.press( 'End' );
				await memberWait( 'group:22' );
				assert.equal(
					await page
						.locator( '[data-er-scope=members]' )
						.evaluate(
							( node ) =>
								node === node.ownerDocument.activeElement
						),
					true
				);
				assert.equal(
					await page
						.locator( '[data-er-scope][tabindex="0"]' )
						.count(),
					1
				);
				checks += 7;
				await page.screenshot( {
					path: path.join(
						out,
						`members-${ width }-${ scheme }.png`
					),
					fullPage: true,
				} );
			}
		}
		assert.notEqual( themeColors.light, themeColors.dark );
		checks++;
		await page
			.locator( '[data-er-member-group]' )
			.selectOption( 'group:23' );
		await memberWait( 'group:23' );
		assert.match(
			await page.locator( '[data-er-board]' ).textContent(),
			/첫 기록/
		);
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 0 );
		assert.equal(
			await page.locator( '[data-er-highlights]' ).isVisible(),
			false
		);
		checks += 3;
		await page.goto( base + '?scope=members&group_id=group:999' );
		await page.locator( '[data-er-action=member-groups]' ).waitFor();
		assert.match(
			await page.locator( '[data-er-status]' ).textContent(),
			/권한/
		);
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 0 );
		assert.equal(
			await page.locator( '[data-er-member-group]' ).isDisabled(),
			true
		);
		assert.equal(
			new URL( page.url() ).searchParams.has( 'group_id' ),
			false
		);
		checks += 4;
		await page.locator( '[data-er-action=member-groups]' ).click();
		await memberWait( 'group:21' );
		membersMode = 'error';
		await page.locator( '[data-er-action=refresh]' ).click();
		await page.locator( '[data-er-action=member-groups]' ).waitFor();
		assert.equal( await page.locator( '[data-rank-row]' ).count(), 0 );
		assert.equal(
			await page.locator( '[data-er-count]' ).textContent(),
			'-'
		);
		checks += 2;
		membersMode = 'normal';
		await page.locator( '[data-er-action=member-groups]' ).click();
		await memberWait( 'group:21' );
		membersMode = 'none';
		await page.goto( base + '?scope=members' );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-er-status]' )?.textContent ===
				'기록 보유 학생 0명'
		);
		assert.match(
			await page.locator( '[data-er-board]' ).textContent(),
			/소속·담당 그룹이 없습니다/
		);
		assert.equal(
			await page.locator( '[data-er-member-group]' ).isDisabled(),
			true
		);
		checks += 2;
		membersMode = 'normal';
		await page.goto(
			base + '?scope=members&group_id=group:21&ignore_abort=1'
		);
		await memberWait( 'group:21' );
		memberDelays.set( 'group:21', 300 );
		memberDelays.set( 'group:22', 20 );
		const readsBeforeRace = memberReads.length;
		await page.locator( '[data-er-action=refresh]' ).click();
		const raceDeadline = Date.now() + 2000;
		while (
			memberReads.length === readsBeforeRace &&
			Date.now() < raceDeadline
		) {
			await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
		}
		assert( memberReads.length > readsBeforeRace );
		checks++;
		await page
			.locator( '[data-er-member-group]' )
			.selectOption( 'group:22' );
		await memberWait( 'group:22' );
		await page.waitForTimeout( 400 );
		assert.equal(
			await page.locator( '[data-er-member-group]' ).inputValue(),
			'group:22'
		);
		assert.match(
			await page.locator( '[data-rank-row]' ).first().textContent(),
			/연결고리/
		);
		assert.equal(
			await page.locator( '[data-er-mine]' ).textContent(),
			'47위'
		);
		assert.equal(
			new URL( page.url() ).searchParams.get( 'group_id' ),
			'group:22'
		);
		checks += 4;
		memberDelays.clear();
		await page.goto( base + '?admin=1&scope=members&group_id=group:24' );
		await memberWait( 'group:24' );
		assert.equal(
			await page.locator( '[data-er-member-group] option' ).count(),
			4
		);
		assert.equal(
			await page.locator( '[data-er-count]' ).textContent(),
			'9명'
		);
		checks += 2;
		assert.deepEqual( errors, [] );
		checks++;
		fs.writeFileSync(
			path.join( out, 'results.json' ),
			JSON.stringify(
				{
					status: 'passed',
					checks,
					errors,
					memberRequests: memberReads,
					themeColors,
					limits: 'Actual PHP ranking renderer and canonical frontend assets; contract-only HTTP data. Backend permissions/SQL are verified separately.',
				},
				null,
				2
			) + '\n'
		);
		console.log(
			`PASS: ${ checks } ranking page, engines, pagination, privacy, moderation, responsive and dark-mode browser checks.`
		);
	} finally {
		await browser.close();
		await new Promise( ( resolve ) => server.close( resolve ) );
	}
}
run().catch( ( e ) => {
	console.error( e );
	server.close();
	process.exitCode = 1;
} );
