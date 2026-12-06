// Rebuild the authored chart from the packaged recording. Never runs on a player's device.
const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	assert = require( 'node:assert/strict' );
const { chromium } = require( process.env.PLAYWRIGHT_PATH || 'playwright' );
const assets = path.resolve( __dirname, '../assets' ),
	dir = path.join( assets, 'typing/tracks' );
// Key motifs, held accents and offbeat pickups vary by recording.
const profiles = {
	'keep-moving': [ [ 3, 6, 3, 5, 3, 6, 4, 5 ], 14, 6 ],
	'one-more-stop': [ [ 3, 5, 3, 6, 2, 4, 2, 5 ], 6, 10 ],
	'gym-funk-groove': [ [ 2, 5, 4, 6, 2, 6, 3, 5 ], 10, 2 ],
	'tap-tap-motif': [ [ 3, 3, 5, 6, 5, 5, 3, 2 ], 6, 4 ],
	'morning-question-answer': [ [ 2, 3, 4, 3, 6, 5, 4, 5 ], 14, 8 ],
	'another-way': [ [ 5, 2, 3, 5, 6, 3, 4, 2 ], 10, 4 ],
	'on-the-next-beat': [ [ 3, 6, 4, 2, 5, 2, 4, 6 ], 14, 10 ],
};
async function build( id ) {
	const [ motif, heldBeat, pickup ] = profiles[ id ];
	const bytes = fs.readFileSync( path.join( dir, id + '.mp3' ) );
	const worker =
		fs.readFileSync(
			path.join( assets, 'vendor/music-tempo/music-tempo.min.js' ),
			'utf8'
		) +
		'\n' +
		fs
			.readFileSync(
				path.join( assets, 'typing/rhythm-analysis.js' ),
				'utf8'
			)
			.replace( /importScripts\([^;]+;/, '' );
	const b = await chromium.launch( {
		executablePath:
			process.env.CHROME_PATH ||
			'C:/Program Files/Google/Chrome/Application/chrome.exe',
	} );
	let a;
	try {
		const page = await b.newPage();
		a = await page.evaluate(
			async ( { file, worker: workerLocal } ) => {
				const ctx = new window.OfflineAudioContext( 1, 1, 12000 ),
					buf = await ctx.decodeAudioData(
						Uint8Array.from( atob( file ), ( c ) =>
							c.charCodeAt( 0 )
						).buffer
					);
				let mono = buf.getChannelData( 0 );
				if ( buf.numberOfChannels > 1 ) {
					const r = buf.getChannelData( 1 );
					mono = mono.map( ( v, i ) => ( v + r[ i ] ) / 2 );
				}
				const energy = [];
				for ( let i = 0; i < mono.length; i += 1200 ) {
					let sum = 0;
					for (
						let j = i;
						j < Math.min( i + 1200, mono.length );
						j++
					) {
						sum += mono[ j ] * mono[ j ];
					}
					energy.push( sum / 1200 );
				}
				const url = URL.createObjectURL(
						new Blob( [ workerLocal ], {
							type: 'text/javascript',
						} )
					),
					w = new window.Worker( url );
				try {
					return {
						...( await new Promise( ( res, rej ) => {
							w.onmessage = ( e ) => res( e.data );
							w.onerror = ( e ) => rej( Error( e.message ) );
							w.postMessage( mono );
						} ) ),
						energy,
						durationMs: Math.round( buf.duration * 1000 ),
					};
				} finally {
					w.terminate();
					URL.revokeObjectURL( url );
				}
			},
			{
				file: bytes.toString( 'base64' ),
				worker,
			}
		);
	} finally {
		await b.close();
	}
	if ( a.error ) {
		throw Error( a.error );
	}
	const beatMs = a.points.filter( ( p ) => p.beat ).map( ( p ) => p.ms ),
		off = a.points.filter( ( p ) => ! p.beat ).map( ( p ) => p.ms );
	// Fill a missing beat only when two detected beats bracket a plausible short gap.
	const beats = [];
	for ( const t of beatMs ) {
		const prev = beats.at( -1 ),
			gap = t - prev,
			n = Math.round( ( gap * a.bpm ) / 60000 );
		if ( n >= 2 && n <= 4 && Math.abs( gap / n - 60000 / a.bpm ) < 65 ) {
			for ( let i = 1; i < n; i++ ) {
				beats.push( Math.round( prev + ( gap * i ) / n ) );
			}
		}
		beats.push( t );
	}
	const energy = ( lo, hi ) => {
		const v = a.energy.slice(
			Math.floor( lo / 100 ),
			Math.ceil( hi / 100 )
		);
		return v.reduce( ( s, x ) => s + x, 0 ) / ( v.length || 1 );
	};
	const phrases = [];
	for ( let i = 0; i < beats.length; i += 16 ) {
		phrases.push( energy( beats[ i ], beats[ i + 16 ] ?? a.durationMs ) );
	}
	const sorted = phrases
			.slice()
			.sort( ( aLocal, bLocal ) => aLocal - bLocal ),
		threshold = sorted[ Math.floor( sorted.length * 0.55 ) ];
	const previewMs =
		beats[
			phrases.reduce(
				( best, v, i ) =>
					i >= 2 &&
					i < phrases.length - 2 &&
					( best === 0 || v > phrases[ best ] )
						? i
						: best,
				0
			) * 16
		];
	const levels = {},
		motifs =
			id === 'keep-moving'
				? [
						motif,
						[ 2, 3, 5, 6, 5, 3, 2, 4 ],
						[ 6, 5, 3, 2, 3, 5, 6, 4 ],
						[ 3, 4, 5, 6, 5, 4, 2, 3 ],
					]
				: [
						motif,
						motif.slice( 4 ).concat( motif.slice( 0, 4 ) ),
						motif.slice().reverse(),
						motif,
					];
	for ( const level of [ 'easy', 'normal', 'expert' ] ) {
		const notes = [];
		let step = 0;
		for ( let i = 0; i < beats.length; i++ ) {
			const t = beats[ i ],
				end = beats[ i + 1 ] ?? a.durationMs,
				phrase = Math.floor( i / 16 ),
				pos = i % 16;
			if (
				t > a.durationMs - 220 ||
				a.energy[ Math.floor( t / 100 ) ] < 0.00008
			) {
				continue;
			}
			const full = phrase > 0 && phrases[ phrase ] >= threshold,
				motifLocal = motifs[ phrase % motifs.length ];
			if (
				pos === heldBeat + 1 ||
				( level === 'easy' && i % 2 && ! ( full && pos === 9 ) ) ||
				( level === 'normal' && ! full && pos % 4 === 3 )
			) {
				continue;
			}
			if (
				level === 'easy' &&
				t - ( notes.at( -1 )?.[ 0 ] ?? -Infinity ) < 430
			) {
				continue;
			}
			const key = motifLocal[ step++ % motifLocal.length ],
				hold = pos === heldBeat && beats[ i + 2 ] ? end - t : 0;
			notes.push( [ t, key, hold ] );
			if ( ! full || hold || level === 'easy' || end - t > 750 ) {
				continue;
			}
			if ( level === 'expert' && pos === 0 ) {
				notes.push( [ t, ( key + 3 ) % 7, 0 ] );
			}
			if ( level === 'expert' ? pos % 2 === 1 : pos === pickup ) {
				const target = ( t + end ) / 2;
				const sync = off.find(
					( x ) => x > target - 55 && x < target + 55
				);
				if ( sync ) {
					notes.push( [
						sync,
						motifLocal[ step++ % motifLocal.length ],
						0,
					] );
				}
			}
		}
		assert(
			notes.length > 80 &&
				notes.every(
					( [ t, , h ], i ) =>
						t >= 0 &&
						t + h < a.durationMs &&
						( ! i || t >= notes[ i - 1 ][ 0 ] )
				)
		);
		levels[ level ] = notes;
	}
	assert(
		levels.easy.length < levels.normal.length &&
			levels.normal.length < levels.expert.length
	);
	const chart = {
		version: 1,
		bpm: a.bpm,
		durationMs: a.durationMs,
		previewMs,
		beats,
		levels,
	};
	fs.writeFileSync(
		path.join( dir, id + '.json' ),
		JSON.stringify( chart ) + '\n'
	);
	console.log(
		JSON.stringify( {
			id,
			bpm: a.bpm,
			durationMs: a.durationMs,
			previewMs,
			beats: beats.length,
			notes: Object.fromEntries(
				Object.entries( levels ).map( ( [ k, v ] ) => [ k, v.length ] )
			),
		} )
	);
}
async function main() {
	for ( const id of process.argv.slice( 2 ) ) {
		assert( Object.hasOwn( profiles, id ), 'unknown recording: ' + id );
		await build( id );
	}
}
main().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
