const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	{ spawnSync } = require( 'node:child_process' ),
	assert = require( 'node:assert/strict' );
const { chromium } = require( process.argv[ 2 ] || 'playwright' ),
	root = path.resolve( __dirname, '..' ),
	out = path.resolve( root, '../_notes/tmp/game-help' );
fs.mkdirSync( out, {
	recursive: true,
} );
const data = require( '../resources/data/game-help.json' ),
	cache = new Map();
function render( game, team ) {
	const key = game + team;
	if ( cache.has( key ) ) {
		return cache.get( key );
	}
	const arcade = [ 'cipher-vault', 'dance-bot' ].includes( game ),
		fixture = ( () => {
			if ( team ) {
				return 'binary-team-fixture.php';
			}
			if ( arcade ) {
				return 'arcade-fixture.php';
			}
			return 'browser-fixture.php';
		} )();
	const input = {
		action: 'html',
		game: game === 'binary-conversion' ? 'binary-arcade' : game,
		play: game === 'ai-model-lab',
		uid: 7,
		screen: 'student',
		kind: 'game',
		database: path.join( out, 'preview.sqlite' ),
	};
	if ( team ) {
		input.game = game;
	}
	const result = spawnSync(
		'D:/php/php.exe',
		[ '-d', 'extension=pdo_sqlite', path.join( __dirname, fixture ) ],
		{
			input: JSON.stringify( input ),
			encoding: 'utf8',
			maxBuffer: 5e6,
		}
	);
	assert.equal( result.status, 0, result.stderr || result.stdout );
	cache.set( key, result.stdout );
	return result.stdout;
}
const mime = {
	'.js': 'text/javascript',
	'.css': 'text/css',
	'.svg': 'image/svg+xml',
};
const server = http.createServer( ( req, res ) => {
	try {
		const url = new URL( req.url, 'http://localhost' );
		if ( url.pathname.startsWith( '/plugins/edu-games/' ) ) {
			const file = path.resolve(
				root,
				url.pathname.slice( '/plugins/edu-games/'.length )
			);
			if (
				! file.startsWith( root + path.sep ) ||
				! mime[ path.extname( file ) ]
			) {
				res.writeHead( 404 );
				return res.end();
			}
			res.writeHead( 200, {
				'content-type': mime[ path.extname( file ) ],
			} );
			return res.end( fs.readFileSync( file ) );
		}
		const html = render(
				url.searchParams.get( 'game' ),
				url.searchParams.get( 'team' ) === '1'
			),
			dark = url.searchParams.get( 'theme' ) === 'dark';
		res.writeHead( 200, {
			'content-type': 'text/html; charset=utf-8',
		} );
		res.end(
			`<!doctype html><html lang="ko" data-ojp-scheme="${ dark ? 'dark' : 'light' }"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>게임 도움말</title><style>html{color-scheme:${ dark ? 'dark' : 'light' }}body{margin:0;padding:16px;background:${ dark ? '#1d1d1f' : '#fff' }}.edu-game{max-width:1120px;margin:auto;font:15px/1.5 system-ui;--eg-ink:${ dark ? '#f5f5f7' : '#1d1d1f' };--eg-muted:${ dark ? '#acacb3' : '#626269' };--eg-surface:${ dark ? '#1d1d1f' : '#fff' };--eg-fill:${ dark ? '#2c2c30' : '#f5f5f7' };--eg-line:${ dark ? '#45454a' : '#d2d2d7' };--eg-accent:${ dark ? '#5aa5ff' : '#0071e3' };--eg-tint:${ dark ? '#183652' : '#eaf3ff' };color:var(--eg-ink)}.edu-game [hidden]{display:none}.edu-game .eg-game-header{display:flex;gap:8px;align-items:center;flex-wrap:wrap}</style><link rel="stylesheet" href="/plugins/edu-games/assets/shell/shell.css">${ html }<script src="/plugins/edu-games/assets/shell/shell.js"></script></html>`
		);
	} catch ( e ) {
		res.writeHead( 500 );
		res.end( e.stack );
	}
} );
( async () => {
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	const base = 'http://127.0.0.1:' + server.address().port;
	const browser = await chromium.launch( {
		headless: true,
		...( process.argv[ 3 ]
			? {
					executablePath: process.argv[ 3 ],
				}
			: {} ),
	} );
	let checks = 0;
	try {
		const page = await browser.newPage(),
			errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		for ( const viewport of [
			{
				width: 1280,
				height: 850,
			},
			{
				width: 390,
				height: 844,
			},
		] ) {
			for ( const dark of [ false, true ] ) {
				for ( const [ team, ids ] of [
					[ false, Object.keys( data.games ) ],
					[ true, Object.keys( data.teams ) ],
				] ) {
					for ( const game of ids ) {
						await page.setViewportSize( viewport );
						await page.goto(
							`${ base }/?game=${ game }&team=${ team ? 1 : 0 }&theme=${ dark ? 'dark' : 'light' }`
						);
						await page.evaluate( ( darkLocal ) => {
							const colors = {
								ink: darkLocal ? '#f5f5f7' : '#1d1d1f',
								muted: darkLocal ? '#acacb3' : '#626269',
								surface: darkLocal ? '#1d1d1f' : '#fff',
								subtle: darkLocal ? '#2c2c30' : '#f5f5f7',
								line: darkLocal ? '#45454a' : '#d2d2d7',
								primary: darkLocal ? '#5aa5ff' : '#0071e3',
								'accent-bg': darkLocal ? '#183652' : '#eaf3ff',
							};
							for ( const [ key, color ] of Object.entries(
								colors
							) ) {
								document.documentElement.style.setProperty(
									'--ojp-color-' + key,
									color
								);
							}
						}, dark );
						const typingMenu =
							game === 'code-typing' && ! team
								? page.getByRole( 'button', {
										name: '타이핑 도구',
									} )
								: null;
						if ( typingMenu ) {
							await typingMenu.click();
						}
						const button = page.getByRole( 'button', {
							name: '게임 도움말',
							exact: true,
						} );
						assert.equal(
							await button.count(),
							1,
							'one direct help entry ' + game
						);
						assert( await button.isVisible() );
						checks++;
						assert.equal(
							await page
								.locator( '[data-ojp-chat-context]' )
								.count(),
							1,
							'one safe context marker per game embed'
						);
						const selection = await page
							.locator( '[data-ojp-chat-context]' )
							.evaluate( ( el ) =>
								JSON.parse( el.dataset.ojpChatContext )
							);
						assert.equal( selection.resource_id, game );
						assert.equal(
							selection.page_key,
							team
								? {
										'binary-conversion':
											'addon.edu_games.binary_team',
										'device-matching':
											'addon.edu_games.device_team',
										'cipher-vault':
											'addon.edu_games.cipher_team',
									}[ game ]
								: 'addon.edu_games.games.' + game
						);
						checks++;
						await page.evaluate( () => {
							document
								.querySelector( '.edu-game' )
								.addEventListener(
									'keydown',
									() =>
										( window.gameKeys =
											( window.gameKeys || 0 ) + 1 )
								);
						} );
						await button.click();
						const dialog = page.getByRole( 'dialog', {
							name: '게임 도움말',
							exact: true,
						} );
						assert( await dialog.isVisible() );
						assert.equal(
							await dialog.locator( 'h3' ).textContent(),
							( team ? data.teams[ game ] : data.games[ game ] )
								.title
						);
						checks++;
						assert.equal(
							await dialog.evaluate(
								( el ) => getComputedStyle( el ).backgroundColor
							),
							dark ? 'rgb(29, 29, 31)' : 'rgb(255, 255, 255)',
							'platform theme tokens'
						);
						checks++;
						assert.equal(
							await dialog.getByRole( 'tab' ).count(),
							4
						);
						await dialog
							.getByRole( 'tab', {
								name: '진행',
								exact: true,
							} )
							.focus();
						await page.keyboard.press( 'ArrowRight' );
						assert.equal(
							await dialog
								.getByRole( 'tab', {
									selected: true,
								} )
								.textContent(),
							'조작'
						);
						assert.equal(
							await dialog
								.locator( '.eg-help-controls dt' )
								.count(),
							( team ? data.teams[ game ] : data.games[ game ] )
								.controls.length
						);
						checks++;
						await dialog
							.getByRole( 'tab', {
								name: '점수·종료',
							} )
							.click();
						assert(
							(
								await dialog
									.getByRole( 'tabpanel' )
									.filter( {
										visible: true,
									} )
									.innerText()
							).includes( '종료 조건' )
						);
						await dialog
							.getByRole( 'tab', {
								name: '자주 묻는 질문',
							} )
							.click();
						await dialog
							.locator( '[role=tabpanel]:not([hidden]) summary' )
							.first()
							.click();
						assert(
							await dialog
								.locator(
									'[role=tabpanel]:not([hidden]) details[open]'
								)
								.count()
						);
						checks++;
						assert(
							await dialog.evaluate(
								( el ) => el.scrollWidth <= el.clientWidth + 1
							),
							'dialog overflow ' + game
						);
						assert(
							await page.evaluate(
								() =>
									document.documentElement.scrollWidth <=
									innerWidth + 1
							),
							'page overflow ' + game
						);
						checks++;
						if (
							( game === 'cipher-vault' && team ) ||
							( game === 'code-typing' && ! team )
						) {
							await dialog
								.getByRole( 'tab', {
									name: '조작',
									exact: true,
								} )
								.click();
							await page.screenshot( {
								path: path.join(
									out,
									game +
										( team ? '-team' : '' ) +
										'-' +
										viewport.width +
										( dark ? '-dark' : '' ) +
										'.png'
								),
								fullPage: true,
							} );
						}
						await page.keyboard.press( 'Escape' );
						assert( ! ( await dialog.isVisible() ) );
						assert(
							await ( typingMenu || button ).evaluate(
								( el ) =>
									el ===
									document.documentElement.ownerDocument
										.activeElement
							)
						);
						assert.equal(
							await page.evaluate( () => window.gameKeys || 0 ),
							0,
							'help keyboard isolated from gameplay'
						);
						checks++;
					}
				}
			}
		}
		assert.deepEqual( errors, [] );
		console.log(
			`PASS: ${ checks } actual-renderer help dialog, tabs, keyboard, solo/team, small-screen and theme checks.`
		);
		console.log( 'Screenshots: ' + out );
	} finally {
		await browser.close();
		await new Promise( ( resolve ) => server.close( resolve ) );
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
