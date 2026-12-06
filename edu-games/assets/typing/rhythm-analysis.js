/* global MusicTempo, importScripts */
'use strict';
importScripts( '../vendor/music-tempo/music-tempo.min.js' );

self.onmessage = ( { data: samples } ) => {
	const rate = 12000,
		duration = samples.length / rate,
		points = [],
		intervals = [];
	// Overlap analysis windows for context, but emit events only from their own window.
	for ( let start = 0; start < duration; start += 24 ) {
		const from = Math.max( 0, start - 3 ),
			to = Math.min( duration, start + 27 );
		let result;
		try {
			result = new MusicTempo(
				samples.subarray( from * rate, Math.ceil( to * rate ) ),
				{ bufferSize: 512, hopSize: 120, timeStep: 0.01 }
			);
		} catch {
			continue;
		}
		const events = result.events,
			beats = result.beats;
		if ( ! Array.isArray( beats ) || beats.length < 4 ) {
			continue;
		}
		let e = 0;
		const aligned = beats.filter( ( t ) => {
			while (
				e + 1 < events.length &&
				Math.abs( events[ e + 1 ] - t ) < Math.abs( events[ e ] - t )
			) {
				e++;
			}
			return Math.abs( events[ e ] - t ) < 0.08;
		} );
		if ( aligned.length < 4 || aligned.length < beats.length * 0.4 ) {
			continue;
		}
		const keep = ( t ) =>
			t + from >= start && t + from < Math.min( duration, start + 24 );
		for ( let i = 1; i < beats.length; i++ ) {
			const gap = beats[ i ] - beats[ i - 1 ];
			if ( keep( beats[ i ] ) && gap >= 0.27 && gap <= 1.3 ) {
				intervals.push( gap );
			}
		}
		for ( const t of aligned ) {
			if ( keep( t ) ) {
				points.push( {
					ms: Math.round( ( from + t ) * 1000 ),
					beat: true,
				} );
			}
		}
		for ( const [ i, t ] of events.entries() ) {
			if ( keep( t ) && result.spectralFlux[ result.peaks[ i ] ] > 0.5 ) {
				points.push( {
					ms: Math.round( ( from + t ) * 1000 ),
					beat: false,
				} );
			}
		}
	}
	if ( intervals.length < 3 || points.length < 4 ) {
		self.postMessage( {
			error: '박자를 찾지 못했습니다. 드럼이나 박자가 뚜렷한 음악을 선택하세요.',
		} );
		return;
	}
	intervals.sort( ( a, b ) => a - b );
	points.sort( ( a, b ) => a.ms - b.ms );
	const merged = [];
	for ( const p of points ) {
		const last = merged.at( -1 );
		if ( last && p.ms - last.ms < 85 ) {
			if ( p.beat && ! last.beat ) {
				Object.assign( last, p );
			}
		} else {
			merged.push( p );
		}
	}
	self.postMessage( {
		bpm:
			Math.round(
				( 60 / intervals[ Math.floor( intervals.length / 2 ) ] ) * 10
			) / 10,
		points: merged,
	} );
};
