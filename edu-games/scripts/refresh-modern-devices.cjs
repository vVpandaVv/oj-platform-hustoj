const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	crypto = require( 'node:crypto' );
const sharp = require( process.env.SHARP_PATH || 'sharp' ),
	root = path.resolve( __dirname, '..' ),
	output = path.join( root, 'assets/device-matching' );
const plan = [
	[ 'cpu', 'File:AMD Ryzen 9 9950X.jpg' ],
	[ 'desktop-computer', 'File:Mac mini 2024 M4.jpg' ],
	[ 'laptop', 'File:MacBook Air (13-inch, M4, Silver).jpg' ],
	[ 'printer', 'File:Canon PIXMA TS 3480 Multifunction ink-jet Printer.jpg' ],
	[ 'graphics-card', 'File:Sapphire Pulse Radeon RX 9070 XT - Lüfter 2.jpg' ],
	[ 'smartphone', 'Samsung Galaxy S25 front' ],
	[ 'monitor', 'File:Apple Studio Display 2024.jpg' ],
	[ 'router', 'TP-Link Archer Wi-Fi 6 router' ],
	[ 'vr-headset', 'File:Meta Quest 3 front View.jpg' ],
	[ 'usb-hub', 'USB C hub HDMI' ],
	[
		'hdmi-cable',
		'File:HDMI CableEnd 02.jpg',
		{
			photoDate: 'Unknown (invalid source EXIF date)',
			sourceDateRaw: '1899-11-30',
		},
	],
	[ 'ethernet-cable', 'File:RJ45top.jpg', { author: 'fr:User:Quark67' } ],
];
const only = process.argv
	.find( ( arg ) => arg.startsWith( '--only=' ) )
	?.slice( 7 )
	.split( ',' );
if ( only?.some( ( id ) => ! plan.some( ( [ key ] ) => key === id ) ) ) {
	throw Error( 'Unknown device in --only' );
}
const clean = ( s ) =>
	String( s || '' )
		.replace( /<[^>]*>/g, '' )
		.replace( /&amp;/g, '&' )
		.trim();
const headers = {
	'User-Agent':
		'EduGames/1.14 classroom device photo review (Wikimedia Commons)',
};
async function get( url ) {
	const r = await fetch( url, {
		headers,
		signal: AbortSignal.timeout( 40000 ),
	} );
	if ( ! r.ok ) {
		throw Error( r.status + ' ' + url );
	}
	return r;
}
( async () => {
	const rows = [];
	for ( const [ id, query, metadata = {} ] of plan ) {
		if ( only && ! only.includes( id ) ) {
			continue;
		}
		const u = new URL( 'https://commons.wikimedia.org/w/api.php' );
		u.search = new URLSearchParams( {
			action: 'query',
			...( query.startsWith( 'File:' )
				? { titles: query }
				: {
						generator: 'search',
						gsrnamespace: '6',
						gsrlimit: '6',
						gsrsearch: query + ' filetype:bitmap',
					} ),
			prop: 'imageinfo',
			iiprop: 'url|extmetadata|mime',
			iiurlwidth: '640',
			format: 'json',
		} );
		const data = await ( await get( u ) ).json(),
			pages = Object.values( data.query?.pages || {} ).sort(
				( a, b ) => ( a.index || 0 ) - ( b.index || 0 )
			);
		const page = pages.find(
			( p ) =>
				p.imageinfo?.[ 0 ] &&
				/^(CC BY|CC0|Public domain)/.test(
					p.imageinfo[ 0 ].extmetadata?.LicenseShortName?.value || ''
				)
		);
		if ( ! page ) {
			console.log( 'NO SOURCE ' + id );
			continue;
		}
		const info = page.imageinfo[ 0 ],
			download = info.thumburl || info.url,
			raw = Buffer.from( await ( await get( download ) ).arrayBuffer() ),
			asset = id + '-modern.webp';
		const bytes = await sharp( raw )
			.rotate()
			.resize( 640, 480, { fit: 'inside', withoutEnlargement: true } )
			.webp( { quality: 84 } )
			.toBuffer();
		fs.writeFileSync( path.join( output, 'images', asset ), bytes );
		rows.push( {
			id,
			asset,
			sourceFile: page.title.slice( 5 ),
			sourceUrl: info.descriptionurl,
			download,
			license: clean( info.extmetadata.LicenseShortName.value ),
			licenseUrl: info.extmetadata.LicenseUrl?.value || '',
			author: clean( info.extmetadata.Artist?.value ),
			photoDate: clean(
				info.extmetadata.DateTimeOriginal?.value ||
					info.extmetadata.DateTime?.value
			),
			sha256: crypto
				.createHash( 'sha256' )
				.update( bytes )
				.digest( 'hex' ),
			changes:
				'Resized to fit 640x480, encoded as WebP; no object edits.',
			reviewedOn: '2026-11-18',
			...metadata,
		} );
		console.log(
			id + ' | ' + page.title + ' | ' + bytes.length + ' bytes'
		);
	}
	const previous = only
			? JSON.parse(
					fs.readFileSync(
						path.join( output, 'modern-sources.json' ),
						'utf8'
					)
				)
			: [],
		updated = new Set( rows.map( ( row ) => row.id ) );
	fs.writeFileSync(
		path.join( output, 'modern-sources.json' ),
		JSON.stringify(
			[
				...previous.filter( ( row ) => ! updated.has( row.id ) ),
				...rows,
			],
			null,
			2
		) + '\n'
	);
	const entries = [];
	for ( const [ i, row ] of rows.entries() ) {
		const pic = await sharp( path.join( output, 'images', row.asset ) )
			.resize( 240, 170, { fit: 'contain', background: 'white' } )
			.flatten( { background: 'white' } )
			.png()
			.toBuffer();
		entries.push( {
			input: pic,
			left: ( i % 4 ) * 250,
			top: Math.floor( i / 4 ) * 205,
		} );
		const label = Buffer.from(
			`<svg width="240" height="30"><rect width="240" height="30" fill="white"/><text x="5" y="20" font-family="sans-serif" font-size="13">${ row.id }</text></svg>`
		);
		entries.push( {
			input: label,
			left: ( i % 4 ) * 250,
			top: Math.floor( i / 4 ) * 205 + 170,
		} );
	}
	const preview = path.resolve( root, '../_notes/tmp/edu-modern-devices' );
	fs.mkdirSync( preview, { recursive: true } );
	await sharp( {
		create: {
			width: 1000,
			height: Math.ceil( rows.length / 4 ) * 205,
			channels: 3,
			background: '#eeeeee',
		},
	} )
		.composite( entries )
		.png()
		.toFile( path.join( preview, 'review.png' ) );
} )().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
