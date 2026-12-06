'use strict';

// The real addon is hosted by OJ Platform. Legacy HTTP fixtures must load the
// same current platform stylesheet instead of accidentally testing unstyled
// markup with undefined --ojp-* tokens. Each fixture retains control of its JS
// load order and deliberate no-OJP-helper fallback cases.
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const root = path.resolve(
	__dirname,
	'../../oj-integration-rebuild/oj-platform'
);
const prefix = '/plugins/oj-integration-rebuild/oj-platform/';
const mime = {
	'.css': 'text/css',
	'.js': 'text/javascript',
	'.svg': 'image/svg+xml',
	'.woff': 'font/woff',
	'.woff2': 'font/woff2',
};

function decorate( html ) {
	const assets =
		'<link rel="stylesheet" href="' +
		prefix +
		'resources/ui/css/oj-ui-system.css">';
	if ( html.includes( '<body' ) ) {
		html = html.replace( /<body([^>]*)>/i, ( match, attributes ) => {
			if ( /\bclass=/.test( attributes ) ) {
				return match.replace( /class="([^"]*)"/, 'class="$1 ojp-app"' );
			}
			return '<body class="ojp-app"' + attributes + '>';
		} );
	} else {
		html = html.replace(
			/<(?:main|nav|section|div|h[1-6])\b/i,
			( match ) => '<body class="ojp-app">' + match
		);
	}
	return html.replace(
		/<style\b|<main\b|<body\b/i,
		( match ) => assets + match
	);
}

function instrument( request, response ) {
	const url = new URL( request.url, 'http://127.0.0.1' );
	const requestedPrefix = [ prefix, '/plugins/oj-platform/' ].find(
		( candidate ) => url.pathname.startsWith( candidate )
	);
	if ( requestedPrefix ) {
		const file = path.resolve(
			root,
			decodeURIComponent( url.pathname.slice( requestedPrefix.length ) )
		);
		if (
			! file.startsWith( root + path.sep ) ||
			! mime[ path.extname( file ) ] ||
			! fs.existsSync( file )
		) {
			response.writeHead( 404 );
			response.end();
			return true;
		}
		response.writeHead( 200, {
			'Content-Type': mime[ path.extname( file ) ],
		} );
		response.end( fs.readFileSync( file ) );
		return true;
	}
	const end = response.end.bind( response );
	response.end = ( chunk, ...args ) =>
		end(
			typeof chunk === 'string' && /^<!doctype html/i.test( chunk )
				? decorate( chunk )
				: chunk,
			...args
		);
	return false;
}

module.exports = { instrument };
