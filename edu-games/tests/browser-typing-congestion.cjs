'use strict';

const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	http = require( 'node:http' ),
	assert = require( 'node:assert/strict' ),
	{ spawnSync } = require( 'node:child_process' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH );
const root = path.resolve( __dirname, '..' ),
	out = path.resolve( root, '../_notes/tmp/congestion-browser' );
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
			actor: 7,
			...p,
		} )
	);
let delayed = false,
	updates = 0,
	releaseUpdate;
const server = http.createServer( async ( req, res ) => {
	const reply = ( body, type = 'application/json', status = 200 ) => {
		res.writeHead( status, {
			'Content-Type': type,
		} );
		res.end(
			type.startsWith( 'application/json' )
				? JSON.stringify( body )
				: body
		);
	};
	try {
		const u = new URL( req.url, 'http://localhost' );
		if ( u.pathname.startsWith( '/plugins/edu-games/' ) ) {
			const file = path.resolve(
				root,
				decodeURIComponent( u.pathname.slice( 19 ) )
			);
			if ( ! file.startsWith( root + path.sep ) ) {
				return reply( {}, 'application/json', 404 );
			}
			return reply(
				fs.readFileSync( file ),
				path.extname( file ) === '.css'
					? 'text/css'
					: 'application/javascript'
			);
		}
		if ( u.pathname.startsWith( '/api/edu-games/v1/' ) ) {
			const endpoint = u.pathname.slice( '/api/edu-games/v1'.length );
			let raw = '';
			for await ( const chunk of req ) {
				raw += chunk;
			}
			const body = raw ? JSON.parse( raw ) : {};
			if ( ! endpoint.startsWith( '/typing/' ) ) {
				return reply( {
					records: {},
					bestScore: 0,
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
				path: endpoint,
				method: req.method,
				body,
				query: Object.fromEntries( u.searchParams ),
			} );
			if ( endpoint === '/typing/runs/start' ) {
				await new Promise( ( r ) => setTimeout( r, 1000 ) );
			}
			if ( endpoint === '/typing/runs/update' ) {
				updates++;
				if ( delayed ) {
					delayed = false;
					await new Promise( ( r ) => ( releaseUpdate = r ) );
				}
			}
			return result.error
				? reply(
						{
							message: result.error,
						},
						'application/json',
						result.status
					)
				: reply( result.data );
		}
		const html = php( 'tests/browser-fixture.php', {
			game: 'code-typing',
			action: 'html',
			restPrefix: '/api',
			userId: 7,
		} );
		const css = [
			'blocks/code-typing/style.css',
			'assets/typing/entry.css',
			'assets/typing/verified.css',
			'assets/rankings/pager.css',
			'assets/shell/shell.css',
			'assets/shell/layouts.css',
		];
		const js = [
			'assets/rankings/pager.js',
			'assets/learning/progress.js',
			'assets/typing/entry.js',
			'assets/typing/verified.js',
			'blocks/code-typing/view.js',
			'assets/shell/shell.js',
		];
		const platform = fs.readFileSync(
			path.resolve(
				root,
				'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'
			),
			'utf8'
		);
		reply(
			'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>검정 긴급 패치 점검</title><style>' +
				platform +
				' body{margin:0;padding:16px;font-family:system-ui}main{max-width:1120px;margin:auto}</style>' +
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
			'text/html; charset=utf-8'
		);
	} catch ( e ) {
		console.error( e );
		reply(
			{
				message: e.message,
			},
			'application/json',
			500
		);
	}
} );
( async () => {
	await new Promise( ( r ) => server.listen( 0, '127.0.0.1', r ) );
	const browser = await chromium.launch( {
		executablePath: process.env.CHROME_PATH,
		headless: true,
	} );
	try {
		const page = await browser.newPage( {
				viewport: {
					width: 1280,
					height: 900,
				},
			} ),
			errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto( 'http://127.0.0.1:' + server.address().port );
		await page.locator( '[data-mode=assessment]' ).click();
		const input = page.locator( '[data-field=input]' );
		await input.focus();
		await input.pressSequentially( 'x' );
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified.beginning
		);
		assert( await input.isDisabled() );
		assert.equal(
			await page.evaluate(
				() =>
					document
						.querySelector( '[data-code-typing]' )
						.__CodeTyping.metrics().cpm
			),
			0
		);
		await page.waitForFunction( () => {
			const v =
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified;
			return v.remote && ! v.beginning && ! v.inflight;
		} );
		assert.equal( await input.isDisabled(), false );
		const target = await page.evaluate(
			() =>
				document
					.querySelector( '[data-code-typing]' )
					.__CodeTyping.currentSample().content
		);
		await input.fill( 'x' + target.slice( 1, 25 ) );
		for ( let p = 25; p < target.length; p += 24 ) {
			await input.pressSequentially( target.slice( p, p + 24 ), {
				delay: 20,
			} );
		}
		const before = await page.evaluate( () => {
			const v =
				document.querySelector( '[data-code-typing]' ).__CodeTyping
					.verified;
			return {
				index: v.s.sampleIndex,
				mistakes: v.s.mistakes,
			};
		} );
		await input.press( 'End' );
		await input.press( 'ControlOrMeta+End' );
		await input.press( 'Enter' );
		assert.equal(
			await page.evaluate(
				() =>
					document.querySelector( '[data-code-typing]' ).__CodeTyping
						.verified.s.sampleIndex
			),
			before.index + 1
		);
		assert.equal(
			await page.evaluate(
				() =>
					document.querySelector( '[data-code-typing]' ).__CodeTyping
						.verified.s.mistakes
			),
			before.mistakes
		);
		await page.evaluate( () =>
			document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush()
		);
		await input.pressSequentially( 'a' );
		delayed = true;
		await page.evaluate( () => {
			window.pendingSave = document
				.querySelector( '[data-code-typing]' )
				.__CodeTyping.verified.flush();
		} );
		while ( ! releaseUpdate ) {
			await page.waitForTimeout( 20 );
		}
		await input.pressSequentially( 'bc' );
		await input.press( 'ArrowLeft' );
		const expected = await input.evaluate( ( el ) => ( {
			value: el.value,
			caret: el.selectionStart,
		} ) );
		releaseUpdate();
		await page.evaluate( () => window.pendingSave );
		assert.deepEqual(
			await input.evaluate( ( el ) => ( {
				value: el.value,
				caret: el.selectionStart,
			} ) ),
			expected
		);
		assert(
			await input.evaluate(
				( el ) =>
					document.documentElement.ownerDocument.activeElement === el
			)
		);
		await page.screenshot( {
			path: path.join( out, 'desktop.png' ),
		} );
		for ( const width of [ 390, 834 ] ) {
			await page.setViewportSize( {
				width,
				height: width === 390 ? 844 : 1112,
			} );
			await page.waitForTimeout( 100 );
			assert(
				await page.evaluate(
					() => document.documentElement.scrollWidth <= innerWidth + 1
				)
			);
			await page.screenshot( {
				path: path.join( out, 'width-' + width + '.png' ),
			} );
		}
		assert.deepEqual( errors, [] );
		console.log(
			'Browser congestion regression passed: delayed start, typo advance, stale ACK/caret, 3 viewports; updates=' +
				updates
		);
	} finally {
		releaseUpdate?.();
		await browser.close();
		await new Promise( ( r ) => server.close( r ) );
	}
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
