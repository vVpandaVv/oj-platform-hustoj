'use strict';
const path = require( 'node:path' );
const { spawn } = require( 'node:child_process' );
const product = path.resolve( __dirname, '..' );

function playwright() {
	for ( const candidate of [
		process.env.PLAYWRIGHT_PATH,
		process.env.PLAYWRIGHT_MODULE_PATH,
		'playwright',
	].filter( Boolean ) ) {
		try {
			return require( candidate );
		} catch ( error ) {
			if ( error.code !== 'MODULE_NOT_FOUND' ) {
				throw error;
			}
		}
	}
	throw Error(
		'Playwright is required. Set PLAYWRIGHT_PATH or install the declared development tools.'
	);
}

async function startPreview( { split = true } = {} ) {
	const children = [];
	const close = async () => {
		await Promise.all(
			children.map(
				( child ) =>
					new Promise( ( resolve ) => {
						if (
							! child.pid ||
							child.exitCode !== null ||
							child.signalCode !== null
						) {
							return resolve();
						}
						child.once( 'exit', resolve );
						child.kill();
					} )
			)
		);
	};
	const start = ( file, environment, prefix ) =>
		new Promise( ( resolve, reject ) => {
			const child = spawn( process.execPath, [ file ], {
				cwd: product,
				env: { ...process.env, ...environment },
				stdio: [ 'ignore', 'pipe', 'pipe' ],
			} );
			children.push( child );
			let log = '',
				settled = false;
			const timer = setTimeout(
				() =>
					finish(
						Error(
							'Preview did not become ready: ' + file + '\n' + log
						)
					),
				30000
			);
			function finish( error, url ) {
				if ( settled ) {
					return;
				}
				settled = true;
				clearTimeout( timer );
				if ( error ) {
					child.kill();
					reject( error );
				} else {
					resolve( url );
				}
			}
			child.once( 'error', ( error ) => finish( error ) );
			child.once( 'exit', ( code ) =>
				finish(
					Error(
						'Preview exited before readiness (' + code + '): ' + log
					)
				)
			);
			child.stderr.on( 'data', ( chunk ) => {
				log = ( log + chunk ).slice( -6000 );
			} );
			child.stdout.on( 'data', ( chunk ) => {
				log = ( log + chunk ).slice( -6000 );
				const match = prefix.exec( log );
				if ( match ) {
					finish( null, match[ 1 ] );
				}
			} );
		} );
	try {
		const legacy = await start(
			'tests/browser-play.cjs',
			{
				PLAY_PREVIEW: '1',
				PLAY_PREVIEW_PORT: '0',
				PLAY_TYPING_DEMO: '1',
			},
			/Preview (http:\/\/127\.0\.0\.1:\d+)/
		);
		const url = split
			? await start(
					'tests/split-preview.cjs',
					{ SPLIT_PREVIEW_PORT: '0', SPLIT_LEGACY_URL: legacy },
					/(?:^|\n)(http:\/\/127\.0\.0\.1:\d+)/
				)
			: legacy;
		return { legacy, split: url, close };
	} catch ( error ) {
		await close();
		throw error;
	}
}

module.exports = { playwright, startPreview };
