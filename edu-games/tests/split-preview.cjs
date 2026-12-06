const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	{ spawnSync } = require( 'node:child_process' );
const workspace = path.resolve( __dirname, '../..' ),
	runtime = path.join( workspace, '_notes/tmp/edu-split-preview' );
fs.mkdirSync( runtime, {
	recursive: true,
} );
const database = path.join( runtime, 'arcade.sqlite' );
let teamDB = {
	rooms: {},
	results: {},
};
const legacyPreview = process.env.SPLIT_LEGACY_URL || 'http://127.0.0.1:60035';
const php = ( fixture, input ) => {
	const p = spawnSync(
		process.env.PHP_BINARY || 'D:/php/php.exe',
		[ '-d', 'extension=pdo_sqlite', path.join( __dirname, fixture ) ],
		{
			input: JSON.stringify( input ),
			encoding: 'utf8',
			maxBuffer: 16e6,
		}
	);
	if ( p.status ) {
		throw Error( p.stderr || p.stdout );
	}
	return p.stdout;
};
const types = {
	'.css': 'text/css',
	'.js': 'application/javascript',
	'.svg': 'image/svg+xml',
	'.png': 'image/png',
	'.jpg': 'image/jpeg',
	'.webp': 'image/webp',
	'.md': 'text/plain',
};
const server = http.createServer( async ( req, res ) => {
	const u = new URL( req.url, 'http://localhost' ),
		// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- Freeze this request identity before awaiting a proxied page or command.
		uid = Number(
			req.headers[ 'x-test-user' ] || u.searchParams.get( 'user' ) || 7
		),
		send = ( data, status = 200 ) => {
			res.writeHead( status, {
				'content-type': 'application/json',
				'cache-control': 'no-store',
			} );
			res.end( JSON.stringify( data ) );
		};
	try {
		if ( u.pathname.startsWith( '/plugins/' ) ) {
			const file = path.resolve(
				workspace,
				decodeURIComponent( u.pathname.slice( 9 ) )
			);
			if (
				! file.startsWith( workspace + path.sep ) ||
				! types[ path.extname( file ) ] ||
				! fs.existsSync( file )
			) {
				return send( {}, 404 );
			}
			res.writeHead( 200, {
				'content-type': types[ path.extname( file ) ],
			} );
			return res.end( fs.readFileSync( file ) );
		}
		if ( u.pathname === '/_state' ) {
			return send( teamDB );
		}
		if (
			/^\/(?:api\/[17]\/)?edu-games\/v1\/(?:typing|reports|progress|leaderboards|sessions|scores|games)(?:\/|$)/.test(
				u.pathname
			) ||
			/\/play\//.test( u.pathname ) ||
			u.pathname.endsWith( '/session' )
		) {
			const response = await fetch(
				legacyPreview + u.pathname + u.search,
				{
					method: req.method,
					headers: {
						'content-type': 'application/json',
					},
					...( req.method === 'GET'
						? {}
						: {
								body: await new Promise(
									( resolve, reject ) => {
										let raw = '';
										req.on( 'data', ( c ) => ( raw += c ) );
										req.on( 'end', () => resolve( raw ) );
										req.on( 'error', reject );
									}
								),
							} ),
				}
			);
			res.writeHead( response.status, {
				'content-type':
					response.headers.get( 'content-type' ) ||
					'application/json',
				'cache-control': 'no-store',
			} );
			return res.end( await response.text() );
		}
		if (
			req.method === 'GET' &&
			! u.pathname.startsWith( '/edu-games/v1/' )
		) {
			const parts = u.pathname.split( '/' ).filter( Boolean ),
				game = u.searchParams.get( 'game' ) || parts.at( -1 ) || 'hub',
				hub =
					u.pathname === '/oj-addons/edu-games/games' ||
					( game === 'hub' && ! u.searchParams.has( 'activity' ) ),
				ranking = u.pathname === '/oj-addons/edu-games/ranking',
				lab =
					u.pathname.includes( 'oj-concept-lab' ) ||
					u.searchParams.has( 'activity' ),
				team = [ 'binary-team', 'device-team', 'cipher-team' ].includes(
					game
				),
				teamGame = ( () => {
					if ( game === 'device-team' ) {
						return 'device-matching';
					}
					if ( game === 'binary-team' ) {
						return 'binary-conversion';
					}
					return 'cipher-vault';
				} )(),
				activity =
					u.searchParams.get( 'activity' ) ||
					( lab && parts.at( -1 ) !== 'activities'
						? parts.at( -1 )
						: '' );
			if (
				! lab &&
				[
					'outlier-detection',
					'missing-values',
					'data-visualization',
					'data-extraction',
					'data-structure-lab',
					'ai-classifier-lab',
				].includes( game )
			) {
				res.writeHead( 302, {
					location: '/oj-addons/oj-concept-lab/activities/' + game,
				} );
				return res.end();
			}
			if (
				[
					'binary-conversion',
					'binary-arcade',
					'character-code',
					'code-typing',
					'device-matching',
					'image-data',
					'keyword-rain',
					'ai-model-lab',
				].includes( game ) ||
				u.pathname.startsWith( '/oj-console/' )
			) {
				const response = await fetch(
					legacyPreview +
						( u.searchParams.get( 'game' ) === 'binary-conversion'
							? '/?game=binary-arcade'
							: u.pathname + u.search )
				);
				res.writeHead( response.status, {
					'content-type': 'text/html; charset=utf-8',
					'cache-control': 'no-store',
				} );
				return res.end( await response.text() );
			}
			if (
				! hub &&
				! ranking &&
				! lab &&
				! team &&
				! [ 'cipher-vault', 'dance-bot' ].includes( game )
			) {
				return send(
					{
						message: '미리보기 페이지를 찾을 수 없습니다.',
					},
					404
				);
			}
			const html = team
				? php( 'binary-team-fixture.php', {
						action: 'html',
						game: teamGame,
						uid,
						screen: u.searchParams.get( 'screen' ) || 'student',
						room: u.searchParams.get( 'room' ) || '',
					} )
				: php( 'arcade-fixture.php', {
						action: 'html',
						kind: ( () => {
							if ( hub ) {
								return 'hub';
							}
							if ( ranking ) {
								return 'ranking';
							}
							if ( lab ) {
								return 'lab';
							}
							return 'game';
						} )(),
						activity,
						game,
						uid,
						database,
					} );
			const assets = ( () => {
				if ( hub ) {
					return [
						'edu-games/resources/css/public-hub.css',
						'edu-games/assets/typing/entry.css',
					];
				}
				if ( lab ) {
					return [ 'oj-concept-lab/resources/css/lab.css' ];
				}
				if ( ranking ) {
					return [
						'edu-games/assets/rankings/pager.css',
						'edu-games/assets/rankings/page.css',
					];
				}
				return [
					'edu-games/assets/shell/shell.css',
					'edu-games/assets/shell/layouts.css',
					'edu-games/assets/rankings/pager.css',
					...( team
						? [
								'edu-games/blocks/binary-arcade/style.css',
								'edu-games/blocks/device-matching/style.css',
								'edu-games/assets/binary-team/style.css',
								'edu-games/assets/device-team/style.css',
								'edu-games/assets/binary-team/operations.css',
							]
						: [] ),
					'edu-games/assets/arcade/style.css',
				];
			} )();
			const scripts = ( () => {
				if ( hub ) {
					return [ 'edu-games/assets/typing/entry.js' ];
				}
				if ( lab ) {
					return [
						'oj-concept-lab/resources/vendor/chartjs/chart.umd.min.js',
						'oj-concept-lab/resources/js/concepts.js',
						'oj-concept-lab/resources/js/lab.js',
					];
				}
				if ( ranking ) {
					return [
						'edu-games/assets/rankings/pager.js',
						'edu-games/assets/rankings/page.js',
					];
				}
				return [
					'edu-games/assets/rankings/pager.js',
					'edu-games/assets/shell/shell.js',
					'edu-games/assets/arcade/vault-board.js',
					...( team
						? [
								'edu-games/assets/arcade/vault-team.js',
								'edu-games/assets/binary-team/socket.js',
								'edu-games/assets/device-team/board.js',
								'edu-games/assets/binary-team/operations.js',
								'edu-games/assets/binary-team/view.js',
							]
						: [ 'edu-games/assets/arcade/view.js' ] ),
				];
			} )();
			if ( hub || ranking ) {
				assets.unshift(
					'oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'
				);
			}
			const dark = u.searchParams.get( 'theme' ) === 'dark';
			res.writeHead( 200, {
				'content-type': 'text/html; charset=utf-8',
				'cache-control': 'no-store',
			} );
			return res.end(
				`<!doctype html><html lang="ko" data-ojp-scheme="${ dark ? 'dark' : 'light' }" data-theme="${ dark ? 'dark' : 'light' }"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>게임·체험 미리보기</title><style>html{color-scheme:light;--ojp-color-ink:#1d1d1f;--ojp-color-muted:#626269;--ojp-color-line:#d2d2d7;--ojp-color-surface:#fff;--ojp-color-subtle:#f5f5f7;--ojp-color-primary:#0071e3;--ojp-color-accent-bg:#eaf3ff}html[data-theme=dark]{color-scheme:dark;--ojp-color-ink:#f5f5f7;--ojp-color-muted:#acacb3;--ojp-color-line:#45454a;--ojp-color-surface:#1d1d1f;--ojp-color-subtle:#2c2c30;--ojp-color-primary:#5aa5ff;--ojp-color-accent-bg:#183652;--ojp-color-success:#72d295;--ojp-color-danger:#ff929e;--ojp-color-success-bg:#193629;--ojp-color-danger-bg:#48232d}body{margin:0;padding:16px;font-family:system-ui;background:var(--ojp-color-surface);color:var(--ojp-color-ink)}body>nav,main{max-width:1120px;margin:0 auto}body>nav{display:flex;gap:18px;flex-wrap:wrap;padding-bottom:20px;font-size:14px}nav a{color:var(--ojp-color-primary)}button,input,select{box-sizing:border-box}</style>${ assets.map( ( f ) => `<link rel="stylesheet" href="/plugins/${ f }">` ).join( '' ) }<nav><a href="/oj-addons/edu-games/games">게임 허브</a><a href="/?game=cipher-vault">암호 금고</a><a href="/?game=cipher-team">금고 팀전</a><a href="/?game=dance-bot">댄스봇</a><a href="/oj-addons/oj-concept-lab/activities">개념 체험</a><a href="${ u.pathname + u.search + ( u.search ? '&' : '?' ) }theme=${ dark ? 'light' : 'dark' }">화면 모드</a></nav><main>${ html }</main><script>const originalFetch=window.fetch.bind(window);window.fetch=(url,options={})=>originalFetch(url,{...options,headers:{...options.headers,'X-Test-User':${ uid }}});</script>${ scripts.map( ( f ) => `<script src="/plugins/${ f }"></script>` ).join( '' ) }</html>`
			);
		}
		let raw = '';
		for await ( const chunk of req ) {
			raw += chunk;
			if ( raw.length > 100000 ) {
				throw Error( 'Request too large' );
			}
		}
		const body = raw ? JSON.parse( raw ) : {},
			match = u.pathname.match(
				/^\/edu-games\/v1\/arcade\/(cipher-vault|dance-bot)\/(start|command|resume|ranking|records)(?:\/(\d+))?$/
			);
		if ( match ) {
			const data = JSON.parse(
				php( 'arcade-fixture.php', {
					action: req.method === 'DELETE' ? 'delete' : match[ 2 ],
					game: match[ 1 ],
					id: Number( match[ 3 ] ),
					body,
					uid,
					database,
				} )
			);
			return send( data.data, data.status );
		}
		const channel =
				/^\/edu-games\/v1\/(binary-team|device-team|cipher-team)(?:\/|$)/.exec(
					u.pathname
				)?.[ 1 ],
			prefix = '/edu-games/v1/' + channel,
			rest = u.pathname.slice( prefix.length ),
			room = rest.match( /^\/rooms\/([A-Z2-9]{6})(?:\/(command))?$/ );
		let input;
		if ( channel ) {
			if ( rest === '/ticket' ) {
				input = {
					action: 'ticket',
					role: u.searchParams.get( 'role' ) || 'play',
					code: u.searchParams.get( 'room' ) || '',
				};
			} else if ( rest === '/rooms' ) {
				input = {
					action: req.method === 'POST' ? 'create' : 'rooms',
					body,
				};
			} else if ( rest === '/rooms/list' ) {
				input = {
					action: 'rooms',
				};
			} else if ( rest === '/records' ) {
				input = {
					action: 'records',
					page: Number( u.searchParams.get( 'page' ) || 1 ),
					mode: u.searchParams.get( 'mode' ) || 'all',
				};
			} else if ( rest.startsWith( '/records/' ) ) {
				input = {
					action: 'result',
					id: rest.split( '/' ).at( -1 ),
				};
			} else if ( room ) {
				input = {
					action: req.method === 'POST' ? 'command' : 'poll',
					code: room[ 1 ],
					body,
					role: u.searchParams.get( 'role' ) || 'play',
					watch: u.searchParams.get( 'watchTeam' ) || 0,
				};
			} else {
				return send(
					{
						message: '미리보기 경로 없음: ' + rest,
					},
					404
				);
			}
			const data = JSON.parse(
				php( 'binary-team-fixture.php', {
					...input,
					game: ( () => {
						if ( channel === 'device-team' ) {
							return 'device-matching';
						}
						if ( channel === 'binary-team' ) {
							return 'binary-conversion';
						}
						return 'cipher-vault';
					} )(),
					uid,
					db: teamDB,
					now: Date.now(),
				} )
			);
			teamDB = data.db;
			return send( data.data, data.status );
		}
		return send(
			{
				message: '미리보기에서는 해당 경로를 지원하지 않습니다.',
			},
			404
		);
	} catch ( e ) {
		res.writeHead( 500, {
			'content-type': 'text/plain; charset=utf-8',
		} );
		res.end( e.stack );
	}
} );
server.listen(
	Number( process.env.SPLIT_PREVIEW_PORT || 0 ),
	'127.0.0.1',
	() => {
		const url = 'http://127.0.0.1:' + server.address().port;
		fs.writeFileSync( path.join( runtime, 'url.txt' ), url );
		console.log( url );
	}
);
