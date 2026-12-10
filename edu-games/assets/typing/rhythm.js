( () => {
	'use strict';

	const rows = {
		home: 'ASDFGHJKL',
		upper: 'QWERTYUIOP',
		lower: 'ZXCVBNM',
		digits: '1234567890',
	};
	const rowNames = {
		home: '기본줄',
		upper: '윗줄',
		lower: '아랫줄',
		digits: '숫자줄',
	};
	const leftKeys = '12345QWERTASDFGZXCVB';
	const jamo = Object.fromEntries(
		[ ...'QWERTYUIOPASDFGHJKLZXCVBNM' ].map( ( key, i ) => [
			key,
			'ㅂㅈㄷㄱㅅㅛㅕㅑㅐㅔㅁㄴㅇㄹㅎㅗㅓㅏㅣㅋㅌㅊㅍㅠㅜㅡ'[ i ],
		] )
	);
	const shiftedJamo = {
		Q: 'ㅃ',
		W: 'ㅉ',
		E: 'ㄸ',
		R: 'ㄲ',
		T: 'ㅆ',
		O: 'ㅒ',
		P: 'ㅖ',
	};
	function legend( key, korean, shift = false ) {
		return korean
			? ( shift && shiftedJamo[ key ] ) || jamo[ key ] || key
			: key;
	}
	const windowMs = 145;
	const tracks = [
		[ 'one-more-stop', '한 정거장 더', 105.3, '2:33' ],
		[ 'gym-funk-groove', 'Gym-Funk Groove', 130.4, '3:01' ],
		[ 'tap-tap-motif', 'Tap-Tap Motif', 189.5, '1:57' ],
		[ 'morning-question-answer', 'Morning Question Answer', 105.3, '2:38' ],
		[ 'another-way', '다른 결로', 103.4, '2:47' ],
		[ 'on-the-next-beat', '다음 박에서', 137.9, '2:48' ],
		[ 'keep-moving', '우린 멈추지 않아', 103.4, '2:23' ],
	].map( ( [ id, title, bpm, time ] ) => ( {
		id,
		title,
		bpm,
		genre: '수록곡 · ' + time,
	} ) );
	const coverShapes = {
		'keep-moving':
			'<path d="M-6 52l28-39h9L5 52zm19 0 28-39h8L21 52zm19 0 28-39h8L40 52z" fill="currentColor" stroke="none"/><path d="M4 58h56"/>',
		'one-more-stop':
			'<path d="M-2 51h15l28-35h26"/><circle cx="25" cy="36" r="6" fill="currentColor"/><circle cx="44" cy="16" r="5"/>',
		'gym-funk-groove':
			'<path d="M4 37h9l5-15 8 29 10-40 7 28 4-9h13" stroke-width="5"/>',
		'tap-tap-motif':
			'<circle cx="16" cy="30" r="6"/><circle cx="31" cy="30" r="6"/><circle cx="49" cy="30" r="9" fill="currentColor"/>',
		'morning-question-answer':
			'<path d="M6 34h52M12 30a20 20 0 0140 0M12 42h40M20 51h24"/>',
		'another-way':
			'<path d="M14 54V36q0-12 12-12h23m-8-9 9 9-9 9M14 46h22l12 8"/>',
		'on-the-next-beat':
			'<path d="M7 48V32h10v16zm19 0V20h10v28zm19 0V9h10v39z" fill="currentColor"/>',
		file: '<path d="M23 45V19l25-5v24 M23 26l25-5"/><circle cx="17" cy="46" r="6"/><circle cx="42" cy="39" r="6"/>',
	};
	function sleeve( item ) {
		const art = item.buffer && ! item.chart ? 'file' : item.id;
		return (
			'<span class="et-r-cover" data-art="' +
			art +
			'" aria-hidden="true"><svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5">' +
			coverShapes[ art ] +
			'</svg></span>'
		);
	}
	function songChart( track, level, unit ) {
		if ( track.chart ) {
			return track.chart.levels[ level ].map(
				( [ ms, seed, hold ] ) => ( {
					tick: ms / unit,
					seed,
					hold: hold / unit,
				} )
			);
		}
		const notes = [],
			gap = {
				easy: 480,
				normal: 280,
				expert: 155,
			}[ level ];
		const times = [];
		for ( const p of track.points ) {
			if (
				( level === 'easy' && ! p.beat ) ||
				p.ms > ( track.duration - 0.18 ) * 1000
			) {
				continue;
			}
			if ( ! times.length || p.ms - times.at( -1 ).ms >= gap ) {
				times.push( p );
			}
		}
		for ( const [ i, p ] of times.entries() ) {
			const room = ( times[ i + 1 ]?.ms ?? track.duration * 1000 ) - p.ms;
			const hold =
				level !== 'easy' && room >= 650 && i % 4 === 0
					? Math.min( room - 150, unit * 5 ) / unit
					: 0;
			const seed = Math.floor( p.ms / 43 ) + i * 3;
			const n = {
				tick: p.ms / unit,
				hold,
				seed,
			};
			notes.push( n );
			if ( level === 'expert' && p.beat && i % 11 === 5 ) {
				notes.push( {
					...n,
					hold: 0,
					seed: seed + 1,
				} );
			}
		}
		return notes;
	}
	function rowChart( events, selected, unit, level, korean = false ) {
		const notes = [],
			sections = [
				{
					row: selected[ 0 ],
					at: -Infinity,
				},
			],
			busy = new Map(),
			uses = new Map();
		let lastEnd = -Infinity,
			lastHead = -Infinity,
			phrase = 0;
		for ( const e of events ) {
			const at = e.tick * unit;
			if ( level === 'easy' && at - lastHead < 430 ) {
				continue;
			}
			const nextPhrase = Math.floor( e.tick / 32 );
			if ( ! notes.length ) {
				phrase = nextPhrase;
			}
			if ( selected.length > 1 && nextPhrase > phrase ) {
				// Never hide a playable tail. Leave a readable gap before the first new key.
				const switchAt = lastEnd + windowMs + 1;
				if ( at - switchAt < 1200 ) {
					continue;
				}
				const next = selected[ sections.length % selected.length ];
				sections.push( {
					row: next,
					at: Math.max( switchAt, at - 3200 ),
				} );
				phrase = nextPhrase;
			}
			const section = sections.length - 1,
				row = sections[ section ].row,
				keys = rows[ row ];
			// The motif breaks ties; it must never restrict which physical lanes can appear.
			const start =
				( e.seed + 3 * Math.floor( notes.length / keys.length ) ) %
				keys.length;
			let lane = -1,
				least = Infinity;
			for ( let i = 0; i < keys.length; i++ ) {
				const index =
					( start + ( e.seed % 2 ? i : keys.length - i ) ) %
					keys.length;
				const candidate = keys[ index ],
					count = uses.get( candidate ) || 0;
				if (
					count < least &&
					( busy.get( candidate ) ?? -Infinity ) < e.tick
				) {
					lane = index;
					least = count;
				}
			}
			if ( lane < 0 ) {
				continue;
			}
			const key = keys[ lane ];
			uses.set( key, least + 1 );
			busy.set( key, e.tick + e.hold );
			notes.push( {
				...e,
				section,
				key,
				lane,
			} );
			lastHead = at;
			lastEnd = Math.max( lastEnd, ( e.tick + e.hold ) * unit );
		}
		if ( korean ) {
			assignShift( notes );
		}
		return {
			notes,
			sections,
		};
	}
	function assignShift( notes ) {
		const balance = new Map();
		for ( let i = 0; i < notes.length; ) {
			let end = i + 1;
			while (
				end < notes.length &&
				notes[ end ].tick === notes[ i ].tick
			) {
				end++;
			}
			const variants = notes
				.slice( i, end )
				.filter( ( n ) => shiftedJamo[ n.key ] );
			// One chord has one modifier state, even if two of its keys have shifted forms.
			const shift =
				variants.reduce(
					( sum, n ) => sum + ( balance.get( n.key ) || 0 ),
					0
				) > 0;
			for ( const n of variants ) {
				n.shift = shift;
				balance.set(
					n.key,
					( balance.get( n.key ) || 0 ) + ( shift ? -1 : 1 )
				);
			}
			i = end;
		}
	}
	async function importTrack( file, workerUrl, signal ) {
		if ( file.size > 24 * 1024 * 1024 ) {
			throw Error( '24MB 이하의 음악을 선택하세요.' );
		}
		const interrupted = () => {
			if ( signal.aborted ) {
				throw new DOMException( '취소', 'AbortError' );
			}
		};
		const url = URL.createObjectURL( file ),
			audio = new Audio();
		try {
			const duration = await new Promise( ( resolve, reject ) => {
				const fail = () =>
					reject(
						Error(
							'음악 길이를 확인할 수 없습니다. MP3 또는 WAV 파일을 선택하세요.'
						)
					);
				const timer = setTimeout( fail, 8000 );
				const cleanup = () => {
					clearTimeout( timer );
					signal.removeEventListener( 'abort', cancel );
				};
				const cancel = () => {
					cleanup();
					reject( new DOMException( '취소', 'AbortError' ) );
				};
				signal.addEventListener( 'abort', cancel, {
					once: true,
				} );
				audio.onloadedmetadata = () => {
					cleanup();
					resolve( audio.duration );
				};
				audio.onerror = () => {
					cleanup();
					fail();
				};
				audio.preload = 'metadata';
				audio.src = url;
			} );
			if (
				! Number.isFinite( duration ) ||
				duration < 5 ||
				duration > 300
			) {
				throw Error( '5초 이상 5분 이하의 음악을 선택하세요.' );
			}
		} finally {
			audio.onloadedmetadata = audio.onerror = null;
			audio.removeAttribute( 'src' );
			audio.load();
			URL.revokeObjectURL( url );
		}
		const Offline =
			window.OfflineAudioContext || window.webkitOfflineAudioContext;
		const bytes = await file.arrayBuffer();
		interrupted();
		const buffer = await new Offline( 2, 1, 32000 ).decodeAudioData(
			bytes
		);
		interrupted();
		if ( buffer.duration > 300 || buffer.duration < 5 ) {
			throw Error( '5초 이상 5분 이하의 음악을 선택하세요.' );
		}
		const mix = new Offline(
				1,
				Math.ceil( buffer.duration * 12000 ),
				12000
			),
			source = mix.createBufferSource();
		source.buffer = buffer;
		source.connect( mix.destination );
		source.start();
		const mono = ( await mix.startRendering() ).getChannelData( 0 ).slice();
		interrupted();
		const analysis = await new Promise( ( resolve, reject ) => {
			const worker = new Worker( workerUrl );
			const finish = ( callback, value ) => {
				clearTimeout( timer );
				signal.removeEventListener( 'abort', cancel );
				worker.terminate();
				callback( value );
			};
			const cancel = () =>
				finish( reject, new DOMException( '취소', 'AbortError' ) );
			const timer = setTimeout(
				() =>
					finish(
						reject,
						Error(
							'분석 시간이 길어졌습니다. 더 짧은 파일로 시도하세요.'
						)
					),
				60000
			);
			signal.addEventListener( 'abort', cancel, {
				once: true,
			} );
			worker.onerror = () =>
				finish( reject, Error( '박자 분석기를 불러올 수 없습니다.' ) );
			worker.onmessage = ( { data } ) =>
				data.error
					? finish( reject, Error( data.error ) )
					: finish( resolve, data );
			worker.postMessage( mono, [ mono.buffer ] );
		} );
		let hash = 2166136261;
		for ( const p of analysis.points ) {
			hash = Math.imul(
				// Preserve the original unsigned 32-bit chart fingerprint / bounded binary-search arithmetic; rhythm regressions cover these values.
				// eslint-disable-next-line no-bitwise
				hash ^ ( p.ms * 2 + Number( p.beat ) ),
				16777619
			);
		}
		return {
			...analysis,
			buffer,
			duration: buffer.duration,
			title: file.name.replace( /\.[^.]+$/, '' ),
			// Preserve the original unsigned 32-bit chart fingerprint / bounded binary-search arithmetic; rhythm regressions cover these values.
			// eslint-disable-next-line no-bitwise
			id: 'file-' + ( hash >>> 0 ) + '-' + buffer.length,
		};
	}
	const grades = [
		{
			name: 'PERFECT',
			limit: 25,
			weight: 100,
		},
		{
			name: 'GREAT',
			limit: 55,
			weight: 90,
		},
		{
			name: 'GOOD',
			limit: 90,
			weight: 70,
		},
		{
			name: 'OK',
			limit: windowMs,
			weight: 40,
		},
		{
			name: 'MISS',
			limit: Infinity,
			weight: 0,
		},
	];
	class Round {
		constructor( notes, unit, onJudge ) {
			this.notes = notes.map( ( n ) => ( {
				...n,
				at: n.tick * unit,
				end: ( n.tick + n.hold ) * unit,
				state: 'waiting',
			} ) );
			this.max = this.notes.reduce(
				( sum, n ) => sum + ( n.hold ? 2 : 1 ),
				0
			);
			this.score = this.combo = this.peak = this.count = this.breaks = 0;
			this.first = 0;
			this.tally = grades.map( () => 0 );
			this.onJudge = onJudge;
		}
		mark( offset, n, why, units = 1 ) {
			const rank =
				offset === null
					? grades.length - 1
					: grades.findIndex(
							( g ) => Math.abs( offset ) <= g.limit
						);
			const grade = grades[ rank ],
				points = grade.weight,
				previous = this.total;
			this.tally[ rank ] += units;
			this.score += points;
			this.count += units;
			this.combo = points ? this.combo + 1 : 0;
			this.peak = Math.max( this.peak, this.combo );
			if ( ! points ) {
				this.breaks += units;
			}
			this.onJudge( grade, n, why, offset, this.total - previous, rank );
		}
		get total() {
			return Math.round( ( this.score * 10000 ) / this.max );
		}
		advance( ms ) {
			for (
				let i = this.first;
				i < this.notes.length && this.notes[ i ].at <= ms + windowMs;
				i++
			) {
				const n = this.notes[ i ];
				if ( n.state === 'waiting' && ms > n.at + windowMs ) {
					n.state = 'done';
					this.mark( null, n, '놓침', n.hold ? 2 : 1 );
				} else if ( n.state === 'held' && ms > n.end + windowMs ) {
					n.state = 'done';
					this.mark( null, n, '끝 놓침' );
				}
			}
			while ( this.notes[ this.first ]?.state === 'done' ) {
				this.first++;
			}
		}
		down( key, ms, shift = false ) {
			this.advance( ms );
			const ordered =
				this.notes[ this.first ]?.token &&
				this.notes
					.slice( this.first )
					.find( ( note ) => note.state === 'waiting' );
			let n;
			for (
				let i = this.first;
				i < this.notes.length && this.notes[ i ].at <= ms + windowMs;
				i++
			) {
				const x = this.notes[ i ];
				if (
					x.key === key &&
					( ! x.token || x === ordered ) &&
					Boolean( x.shift ) === shift &&
					x.state === 'waiting' &&
					Math.abs( x.at - ms ) <= windowMs &&
					( ! n || Math.abs( x.at - ms ) < Math.abs( n.at - ms ) )
				) {
					n = x;
				}
			}
			if ( n ) {
				n.state = n.hold ? 'held' : 'done';
				this.mark( ms - n.at, n, n.hold ? '누름' : '' );
				return n;
			}
			return null;
		}
		up( key, ms, cancelled = false ) {
			this.advance( ms );
			const n = this.notes.find(
				( nLocal ) => nLocal.key === key && nLocal.state === 'held'
			);
			if ( n ) {
				n.state = 'done';
				this.mark(
					cancelled ? null : ms - n.end,
					n,
					cancelled ? '입력 취소' : '뗌'
				);
			}
		}
	}
	class Music {
		constructor() {
			this.on = true;
		}
		arm() {
			if ( ! this.on ) {
				return;
			}
			try {
				const AC = window.AudioContext || window.webkitAudioContext;
				this.ctx ||= new AC();
				if ( ! this.bus ) {
					this.bus = this.ctx.createGain();
					this.bus.gain.value = 0.5;
					this.bus.connect( this.ctx.destination );
				}
				if ( this.ctx.state === 'suspended' ) {
					this.ctx.resume().catch( () => {} );
				}
			} catch {
				this.on = false;
			}
		}
		silence() {
			if ( this.bus ) {
				this.bus.disconnect();
				this.bus = null;
			}
		}
		stopTrack() {
			if ( this.source ) {
				this.source.stop();
				this.source.disconnect();
				this.fileGain.disconnect();
				this.source = this.fileGain = null;
			}
		}
		async startTrack( buffer, offset, rate = 1 ) {
			const AC = window.AudioContext || window.webkitAudioContext;
			const ctx = ( this.ctx ||= new AC() );
			if ( ctx.state !== 'running' ) {
				await ctx.resume();
			}
			if ( this.ctx !== ctx ) {
				return;
			}
			this.stopTrack();
			const source = ( this.source = ctx.createBufferSource() );
			this.fileGain = ctx.createGain();
			this.fileGain.gain.value = this.on ? 0.85 : 0;
			source.buffer = buffer;
			source.playbackRate.value = rate;
			source.connect( this.fileGain );
			this.fileGain.connect( ctx.destination );
			this.anchor = ctx.currentTime - offset / 1000;
			source.start(
				Math.max( ctx.currentTime, this.anchor ),
				Math.min(
					buffer.duration,
					Math.max( 0, ( offset * rate ) / 1000 )
				)
			);
		}
		dispose() {
			this.stopTrack();
			this.silence();
			if ( this.ctx ) {
				this.ctx.close().catch( () => {} );
				this.ctx = null;
			}
		}
		tone( at, pitch, end, duration, level, wave ) {
			const osc = this.ctx.createOscillator(),
				vol = this.ctx.createGain();
			osc.type = wave;
			osc.frequency.setValueAtTime( pitch, at );
			osc.frequency.exponentialRampToValueAtTime( end, at + duration );
			vol.gain.setValueAtTime( 0.0001, at );
			vol.gain.exponentialRampToValueAtTime( level, at + 0.006 );
			vol.gain.exponentialRampToValueAtTime( 0.0001, at + duration );
			osc.connect( vol );
			vol.connect( this.bus );
			osc.start( at );
			osc.stop( at + duration + 0.01 );
			osc.onended = () => {
				osc.disconnect();
				vol.disconnect();
			};
		}
		countIn( ms, unit ) {
			if (
				! this.on ||
				! this.bus ||
				this.ctx.state !== 'running' ||
				ms >= 0
			) {
				return;
			}
			this.next = Math.max( this.next, Math.ceil( ( ms - 30 ) / unit ) );
			for (
				;
				this.next < 0 && this.next * unit <= ms + 120;
				this.next++
			) {
				if ( this.next % 4 === 0 ) {
					this.tone(
						this.ctx.currentTime +
							Math.max( 0, this.next * unit - ms ) / 1000,
						this.next === -4 ? 1050 : 780,
						550,
						0.07,
						0.22,
						'sine'
					);
				}
			}
		}
	}
	function mount( root ) {
		if ( root.hasAttribute( 'data-rhythm-active' ) ) {
			return;
		}
		const storageKey =
			'edu-games-code-typing-best-code-typing:' + root.dataset.user;
		const api = async ( endpoint, body ) => {
			const response = await fetch(
				root.dataset.api.replace( /\/$/, '' ) + '/' + endpoint,
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': root.dataset.nonce,
					},
					body: JSON.stringify( body ),
				}
			);
			const result = await response.json();
			if ( ! response.ok ) {
				throw Error(
					result.message || '순위 서버에 연결하지 못했습니다.'
				);
			}
			return result;
		};
		const panel = document.createElement( 'section' );
		panel.className = 'et-rhythm';
		panel.setAttribute( 'aria-label', '키비트(keybeat)' );
		panel.innerHTML =
			'<header><button type="button" class="ojp-action-link" data-r="back">← 게임 허브</button><h3>키비트(keybeat)</h3><div class="et-r-actions"><button type="button" class="ojp-button ojp-button--plain" data-r="help" aria-haspopup="dialog">판정 가이드</button><button type="button" class="ojp-button ojp-button--plain" data-r="sound"></button><button type="button" class="ojp-icon-button ojp-button--plain" data-r="expand" aria-label="집중 화면" title="집중 화면"></button></div></header>' +
			'<section class="et-r-picker" data-r="picker"><div class="et-r-library-head"><h4>곡 선택</h4><button type="button" class="ojp-button ojp-button--plain" data-r="add">＋ 내 음악 추가</button><input data-r="file" type="file" accept="audio/*,.mp3,.wav,.m4a,.ogg" hidden></div><div class="et-r-library" data-r="library"></div></section>' +
			'<div class="et-r-settings"><label>자판 표기 <select class="ojp-select" data-r="alphabet"><option value="en">영문</option><option value="ko">한글 두벌식</option></select></label><label>연습 줄 <select class="ojp-select" data-r="layout"><option value="home">기본줄 ASDF</option><option value="upper">윗줄 QWER</option><option value="lower">아랫줄 ZXCV</option><option value="digits">숫자줄 1234</option><option value="letters">영문 세 줄</option><option value="mixed">영문 + 숫자</option><option value="custom">직접 조합</option></select></label><fieldset data-r="rows" hidden><legend>연습할 줄</legend></fieldset><label>채보 <select class="ojp-select" data-r="level"><option value="easy">입문</option><option value="normal" selected>기본</option><option value="expert">도전</option></select></label><label>연습 템포 <select class="ojp-select" data-r="rate"><option value="0.7">70%</option><option value="0.85">85%</option><option value="1" selected>원곡 100%</option></select></label></div>' +
			'<dialog class="et-r-help" data-r="dialog" aria-label="판정 가이드"><header><h3>판정 가이드</h3><form method="dialog"><button class="ojp-button ojp-button--plain" aria-label="닫기" autofocus>닫기</button></form></header><p>노트의 <strong>아래쪽 끝</strong>이 흰 판정선에 닿는 순간 누르세요. 긴 음은 꼬리가 닿을 때 놓습니다.</p><img data-r="diagram" width="480" height="342" alt="판정선 위는 빠름, 아래는 늦음. 선에서 양쪽으로 25ms 이내 PERFECT, 55ms 이내 GREAT, 90ms 이내 GOOD, 145ms 이내 OK. 그 뒤까지 입력하지 않으면 MISS입니다."><small>한글 윗줄의 ⇧ 노트는 Shift와 함께 누릅니다. T는 ㅅ, Shift + T는 ㅆ입니다. 터치 연주는 판정선 아래 ⇧ Shift로 전환하세요.<br>시간 차이를 확대한 그림입니다. 노트 속도를 바꿔도 판정 시간은 같습니다.</small></dialog>' +
			'<div class="et-r-import" role="status" data-r="notice"></div><div class="et-r-stage"><div class="et-r-strip"><span data-r="sleeve"></span><div><small data-r="tempo"></small><strong data-r="title"></strong></div><div><small>점수</small><b data-r="score"></b></div><div><small>콤보</small><b data-r="combo"></b></div></div>' +
			'<div class="et-r-progress" data-r="progress" aria-hidden="true"></div>' +
			'<div class="et-r-cue"><span data-r="cue"></span><span data-r="feedback"></span></div><div class="et-r-console"><div class="et-r-board" data-r="board" tabindex="0" aria-label="자판 노트 연주판"><div class="et-r-deck" data-r="deck" aria-hidden="true"></div><div class="et-r-hitstrip"><button type="button" data-r="padShift" aria-pressed="false" title="클릭·터치용 Shift 전환" hidden>⇧ Shift</button><span aria-hidden="true" data-r="flash" hidden><b data-r="flashGrade"></b><small data-r="flashOffset"></small></span></div><div class="et-r-guide" data-r="keyboard" aria-label="연주 건반"></div></div>' +
			'<aside class="et-r-meter" aria-label="입력 판정"><div class="et-r-readout" data-r="readout"><small>입력 판정</small><strong data-r="grade">READY</strong><b data-r="delta"></b></div><div class="et-r-timing"><div class="et-r-scale"><i data-r="marker" hidden></i></div><small><span>빠름</span><span>정박</span><span>늦음</span></small><b data-r="offset"></b></div><dl data-r="tally"></dl></aside></div></div>' +
			'<footer><button type="button" data-r="play"></button><label class="et-r-speed" title="노트 속도 · 연주 중 좌우 방향키"><span>노트 속도</span><input data-r="scroll" aria-label="노트 속도" type="range" min="0.5" max="2" step="0.1" value="1"><b aria-hidden="true" data-r="speedLabel">1.0×</b></label><span data-r="result" role="status"></span><span class="et-r-best"><span data-r="bestLabel"></span> <b data-r="best"></b></span></footer>';
		const textTools = window.EduKeybeatText;
		const textOptions = document.createElement( 'div' );
		textOptions.className = 'et-r-text-options';
		textOptions.innerHTML =
			'<label>연습 <select class="ojp-select" data-r="mode"><option value="keys">자판 위치</option><option value="words">단어</option><option value="short">짧은 글</option><option value="long">긴 글</option></select></label><label data-r="passageWrap" hidden>연습 글 <select class="ojp-select" data-r="passage"></select></label><label data-r="patternWrap" hidden>노트 <select class="ojp-select" data-r="pattern"><option value="tap">단타</option><option value="mixed" selected>긴 음·연타</option><option value="layered">겹침 도전</option></select></label>';
		panel.querySelector( '.et-r-settings' ).prepend( textOptions );
		const textReadout = document.createElement( 'section' );
		textReadout.className = 'et-r-text';
		textReadout.hidden = true;
		textReadout.innerHTML =
			'<div class="et-r-text-heading"><span data-r="textTitle"></span><button type="button" data-r="passageView" aria-haspopup="dialog">본문</button><b data-r="textProgress"></b></div><div class="et-r-text-target"><strong data-r="word" aria-live="polite"></strong><small data-r="nextWords"></small></div><div class="et-r-text-units" data-r="units" aria-label="입력 순서"></div>';
		panel.querySelector( '.et-r-cue' ).before( textReadout );
		const brief = document.createElement( 'div' );
		brief.className = 'et-r-runsetup';
		brief.dataset.r = 'setupBrief';
		brief.hidden = true;
		panel.querySelector( '.et-r-settings' ).after( brief );
		const passageDialog = document.createElement( 'dialog' );
		passageDialog.className = 'et-r-help';
		passageDialog.dataset.r = 'passageDialog';
		passageDialog.setAttribute( 'aria-label', '연습 본문' );
		passageDialog.innerHTML =
			'<header><h3>연습 본문</h3><form method="dialog"><button autofocus>닫기</button></form></header><p data-r="fullText"></p>';
		panel.append( passageDialog );
		const stage = panel.querySelector( '.et-r-stage' );
		const settings = panel.querySelector( '.et-r-settings' );
		panel.querySelector( '.et-r-progress' ).after( settings );
		settings.after( brief );
		const footer = panel.querySelector( 'footer' );
		stage.append( footer );
		const finishView = document.createElement( 'section' );
		finishView.className = 'et-r-finish';
		finishView.dataset.r = 'finish';
		finishView.hidden = true;
		finishView.tabIndex = -1;
		finishView.setAttribute( 'aria-label', '연주 완료 결과' );
		finishView.innerHTML =
			'<div class="et-r-finish-title"><span data-r="finishIcon" aria-hidden="true"></span><h4>연주 완료</h4></div><p class="et-r-finish-award" data-r="finishAward"></p><div class="et-r-finish-score"><span>최종 점수</span><strong data-r="finishScore"></strong><span>점</span></div><p class="et-r-finish-record" data-r="finishRecord"></p><dl class="et-r-finish-metrics"><div><dt>판정 점수율</dt><dd data-r="finishAccuracy"></dd></div><div><dt>최대 콤보</dt><dd data-r="finishCombo"></dd></div></dl><dl class="et-r-finish-tally" data-r="finishTally" aria-label="최종 판정별 횟수"></dl><p class="et-r-finish-status" data-r="finishStatus" role="status"></p><div class="et-r-finish-actions" data-r="finishActions"><button type="button" data-r="finishSong">곡 선택</button></div>';
		footer.before( finishView );
		const ui = Object.fromEntries(
			[ ...panel.querySelectorAll( '[data-r]' ) ].map( ( el ) => [
				el.dataset.r,
				el,
			] )
		);
		const icons = new URL(
			'../shell/icons.svg',
			new URL( root.dataset.rhythmWorker, document.baseURI )
		);
		ui.finishIcon.innerHTML = `<svg><use href="${ icons }#check"></use></svg>`;
		const playHome = document.createComment( 'keybeat-play-origin' );
		ui.play.before( playHome );
		ui.expand.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#monitor"></use></svg>`;
		ui.expand.onclick = () => {
			pause();
			if ( ! root.__GameViewport ) {
				window.EduGamesShell.viewport(
					root,
					panel.querySelector( ':scope > header' ),
					ui.expand
				);
			}
			root.__GameViewport.open();
		};
		const music = new Music(),
			pressed = new Map(),
			qualifiedHolds = new Set(),
			pointers = new Map();
		const ranking = document.createElement( 'a' );
		ranking.textContent = '게임 순위';
		ranking.href = root.dataset.ranking;
		ranking.className = 'ojp-action-link';
		panel.querySelector( '.et-r-actions' ).prepend( ranking );
		let flashUntil = 0;
		const counts = grades.map( ( { name, weight, limit }, i ) => {
			const entry = document.createElement( 'div' ),
				term = document.createElement( 'dt' ),
				count = document.createElement( 'dd' );
			term.textContent = name;
			entry.dataset.rank = i;
			entry.title = weight
				? '오차 ' + limit + 'ms 이내 · 배점 ' + weight + '%'
				: '판정 범위 밖 · 0점';
			entry.append( term, count );
			ui.tally.append( entry );
			return count;
		} );
		const rowChecks = [];
		const recentWords = new Map();
		const isKorean = () => ui.alphabet.value === 'ko';
		const isText = () => ui.mode.value !== 'keys';
		let phraseIndex = -1,
			phrasePlan = [],
			headJudged = 0,
			chartError = false;
		let planLanguage = '',
			wordPlan = false;
		let phraseChars = [],
			phraseUnits = [];
		function updateSamples() {
			ui.passage.replaceChildren();
			for ( const sample of textTools.samples(
				ui.alphabet.value,
				ui.mode.value
			) ) {
				const option = new Option( sample.title, sample.id );
				option.dataset.text = sample.text;
				ui.passage.append( option );
			}
			if ( ui.mode.value === 'words' ) {
				ui.passage.value = ui.alphabet.value + '-words-all';
			}
		}
		let layoutChosen = false,
			padShift = false;
		function setPadShift( on ) {
			padShift = on;
			ui.padShift.setAttribute( 'aria-pressed', String( on ) );
		}
		for ( const [ id, name ] of [
			[ 'upper', '윗줄' ],
			[ 'home', '기본줄' ],
			[ 'lower', '아랫줄' ],
			[ 'digits', '숫자줄' ],
		] ) {
			const label = document.createElement( 'label' ),
				box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.value = id;
			box.checked = id === 'home';
			rowChecks.push( box );
			label.append( box, name );
			ui.rows.append( label );
			box.onchange = () => {
				if ( ! rowChecks.some( ( c ) => c.checked ) ) {
					box.checked = true;
				}
				reset();
			};
		}
		const selectedRows = () => {
			const v = ui.layout.value;
			if ( v === 'custom' ) {
				return Object.keys( rows ).filter( ( id ) =>
					rowChecks.some( ( c ) => c.value === id && c.checked )
				);
			}
			if ( v === 'letters' || v === 'mixed' ) {
				return Object.keys( rows ).filter(
					( id ) => v === 'mixed' || id !== 'digits'
				);
			}
			return [ v ];
		};
		const reduce = window.matchMedia( '(prefers-reduced-motion: reduce)' );
		let frame = 0,
			state = 'ready',
			round,
			unit,
			frozen,
			best,
			lastBar,
			track = null,
			job = null,
			starting = false,
			duration;
		let uploaded = null,
			recording = null,
			preview = null,
			previewTimer = 0,
			previewButton = null;
		const tiles = new Map(),
			keycaps = new Map();
		let sections = [],
			activeSection = -1,
			beatTimes = [],
			rate = 1,
			padUsed = false;
		const grid = document.createElement( 'div' ),
			lines = new Map();
		grid.className = 'et-r-beat-grid';
		const speedKey = storageKey + ':rhythm-scroll';
		try {
			const saved = Number( localStorage.getItem( speedKey ) );
			if ( saved >= 0.5 && saved <= 2 ) {
				ui.scroll.value = String( saved );
			}
		} catch {}
		function readSpeed() {
			const speed = Number( ui.scroll.value ).toFixed( 1 );
			const lead = 2400 / Number( speed );
			ui.deck.style.setProperty(
				'--strike',
				( 100 * windowMs ) / ( windowMs + lead ) + '%'
			);
			ui.speedLabel.textContent = speed + '×';
			ui.scroll.setAttribute( 'aria-valuetext', speed + '배' );
		}
		function saveSpeed() {
			try {
				localStorage.setItem( speedKey, ui.scroll.value );
			} catch {}
		}
		readSpeed();
		function showRow( section ) {
			activeSection = section;
			const row = sections[ section ].row,
				keys = rows[ row ] || [];
			ui.deck.replaceChildren();
			ui.keyboard.replaceChildren();
			tiles.clear();
			keycaps.clear();
			ui.board.dataset.row = row;
			setPadShift( false );
			if ( row === 'text' ) {
				ui.padShift.hidden = false;
				ui.board.style.setProperty(
					'--lanes',
					textTools.columns.length
				);
				ui.keyboard.setAttribute(
					'aria-label',
					'다음 글자의 물리 자판 위치'
				);
				for ( const i of textTools.columns.keys() ) {
					const lane = document.createElement( 'div' ),
						cap = document.createElement( 'kbd' );
					lane.className = 'et-r-lane';
					lane.dataset.hand = cap.dataset.hand =
						i < 5 ? 'left' : 'right';
					cap.innerHTML = '<b></b><small></small>';
					cap.title = i === 10 ? '공백' : columnLabel( i );
					ui.deck.append( lane );
					ui.keyboard.append( cap );
					keycaps.set( i, cap );
				}
				ui.deck.append( grid );
				return;
			}
			ui.padShift.hidden = ! isKorean() || row !== 'upper';
			ui.board.style.setProperty( '--lanes', keys.length );
			ui.keyboard.setAttribute(
				'aria-label',
				rowNames[ row ] +
					' ' +
					[ ...keys ]
						.map( ( k ) => legend( k, isKorean() ) )
						.join( ' ' )
			);
			for ( const key of keys ) {
				const lane = document.createElement( 'div' ),
					cap = document.createElement( 'kbd' );
				lane.className = 'et-r-lane';
				lane.dataset.key = cap.dataset.key = key;
				lane.dataset.hand = cap.dataset.hand = leftKeys.includes( key )
					? 'left'
					: 'right';
				if ( isKorean() && jamo[ key ] ) {
					const glyph = document.createElement( 'b' ),
						hint = document.createElement( 'small' );
					glyph.textContent = jamo[ key ];
					hint.textContent = key;
					cap.append( glyph, hint );
					cap.title =
						key +
						': ' +
						jamo[ key ] +
						( shiftedJamo[ key ]
							? ' / Shift + ' + key + ': ' + shiftedJamo[ key ]
							: '' );
				} else {
					cap.textContent = key;
				}
				ui.deck.append( lane );
				ui.keyboard.append( cap );
				keycaps.set( key, cap );
			}
			ui.deck.append( grid );
		}
		const clock = () => ( music.ctx.currentTime - music.anchor ) * 1000;
		const bestKey = () =>
			[
				storageKey,
				isText()
					? ( ui.mode.value === 'words'
							? 'rhythm-text2:'
							: 'rhythm-text1:' ) +
						ui.mode.value +
						':' +
						ui.passage.value +
						':' +
						ui.pattern.value
					: 'rhythm7:balanced',
				ui.alphabet.value,
				track?.id,
				isText() ? 'text' : selectedRows().join( '+' ),
				ui.level.value,
				padUsed ? 'pad' : 'keys',
			].join( ':' ) +
			( rate === 1 ? '' : ':rate-' + Math.round( rate * 100 ) );
		function readBest() {
			try {
				best = Number( localStorage.getItem( bestKey() ) ) || 0;
			} catch {
				best = 0;
			}
			ui.bestLabel.textContent = ( padUsed ? '패드' : '자판' ) + ' 최고';
			ui.best.textContent = best.toLocaleString( 'ko-KR' );
		}
		for ( let i = 0; i < 8; i++ ) {
			ui.progress.append( document.createElement( 'i' ) );
		}
		function sync() {
			panel.dataset.state = state;
			panel.dataset.practice = ui.mode.value;
			const done = state === 'done';
			ui.finish.hidden = ! done;
			footer.hidden = done;
			if ( done ) {
				ui.finishActions.prepend( ui.play );
			} else if ( ui.play.parentElement !== footer ) {
				playHome.after( ui.play );
			}
			const inRound = [ 'playing', 'paused' ].includes( state );
			settings.hidden = inRound;
			ui.setupBrief.hidden = ! inRound;
			ui.setupBrief.textContent = [
				ui.mode.selectedOptions[ 0 ].textContent,
				ui.alphabet.selectedOptions[ 0 ].textContent,
				isText()
					? ui.passage.selectedOptions[ 0 ]?.textContent
					: ui.layout.selectedOptions[ 0 ].textContent,
				ui.level.selectedOptions[ 0 ].textContent,
			].join( ' · ' );
			ui.play.textContent = {
				ready: '연주 시작',
				playing: '일시정지',
				paused: '이어 하기',
				done: '다시 연주',
			}[ state ];
			const locked =
				!! job || starting || [ 'playing', 'paused' ].includes( state );
			ui.rate.disabled =
				ui.level.disabled =
				ui.mode.disabled =
				ui.passage.disabled =
				ui.pattern.disabled =
				ui.alphabet.disabled =
				ui.layout.disabled =
				ui.add.disabled =
					locked;
			ui.rows.disabled = locked;
			ui.padShift.disabled = state !== 'playing';
			ui.rows.hidden = isText() || ui.layout.value !== 'custom';
			ui.layout.closest( 'label' ).hidden = isText();
			ui.passageWrap.hidden = ui.patternWrap.hidden = ! isText();
			textReadout.hidden = ! isText() || done;
			ui.play.disabled = !! job || starting || chartError;
			ui.help.disabled = ui.back.disabled = starting;
			for ( const btn of ui.library.querySelectorAll( 'button' ) ) {
				btn.disabled =
					!! job ||
					( btn.hasAttribute( 'data-preview' ) && ! music.on );
			}
			ui.sound.textContent = music.on ? '소리 켜짐' : '소리 꺼짐';
			ui.sound.setAttribute( 'aria-pressed', String( music.on ) );
			focusUI?.sync();
		}
		function stopPreview() {
			clearTimeout( previewTimer );
			preview?.dispose();
			preview = null;
			if ( previewButton ) {
				previewButton.setAttribute( 'aria-pressed', 'false' );
				previewButton.textContent = '미리 듣기';
				previewButton = null;
			}
		}
		async function loadRecording( item ) {
			if ( recording?.id === item.id ) {
				return recording;
			}
			recording = null;
			const controller = ( job = new AbortController() ),
				signal = controller.signal;
			sync();
			ui.notice.textContent = '음원과 채보 불러오는 중…';
			try {
				const base = new URL(
					'tracks/',
					new URL( root.dataset.rhythmWorker, document.baseURI )
				);
				const get = async ( ext ) => {
					const response = await fetch(
						new URL( item.id + '.' + ext, base ),
						{
							signal,
						}
					);
					if ( ! response.ok ) {
						throw Error();
					}
					return ext === 'json'
						? response.json()
						: response.arrayBuffer();
				};
				const [ chart, bytes ] = await Promise.all( [
					get( 'json' ),
					get( 'mp3' ),
				] );
				if (
					chart.version !== 1 ||
					! chart.levels?.easy?.length ||
					! chart.beats?.length
				) {
					throw Error();
				}
				const Offline =
					window.OfflineAudioContext ||
					window.webkitOfflineAudioContext;
				const buffer = await new Offline( 2, 1, 32000 ).decodeAudioData(
					bytes
				);
				if ( signal.aborted ) {
					return null;
				}
				if (
					Math.abs( buffer.duration - chart.durationMs / 1000 ) > 0.5
				) {
					throw Error();
				}
				ui.notice.textContent = '';
				return ( recording = {
					...item,
					bpm: chart.bpm,
					buffer,
					chart,
					duration: buffer.duration,
				} );
			} catch {
				if ( ! signal.aborted ) {
					ui.notice.textContent =
						'수록곡을 불러오지 못했습니다. 곡을 다시 선택하세요.';
				}
				controller.abort();
				return null;
			} finally {
				if ( job === controller ) {
					job = null;
					sync();
				}
			}
		}
		async function listen( item, button ) {
			const same = button === previewButton;
			stopPreview();
			if ( same || ! music.on ) {
				return;
			}
			const player = ( preview = new Music() );
			previewButton = button;
			button.setAttribute( 'aria-pressed', 'true' );
			button.textContent = '정지';
			try {
				if ( ! item.buffer ) {
					player.arm();
					item = await loadRecording( item );
					if ( preview !== player ) {
						return;
					}
					if ( ! item ) {
						stopPreview();
						return;
					}
				}
				await player.startTrack(
					item.buffer,
					item.chart?.previewMs ??
						Math.min( item.duration * 500, item.points[ 0 ].ms )
				);
				if ( preview === player ) {
					previewTimer = setTimeout(
						stopPreview,
						item.chart ? 8000 : 5000
					);
				}
			} catch {
				if ( preview === player ) {
					stopPreview();
					ui.notice.textContent = '미리 듣기를 재생할 수 없습니다.';
				}
			}
		}
		function choose( item ) {
			stopPreview();
			track = item;
			panel.dataset.screen = 'stage';
			ui.back.textContent = '← 곡 선택';
			ui.notice.textContent = '';
			reset();
			focusUI?.song( item.id );
			ui.play.focus( {
				preventScroll: true,
			} );
		}
		function library( focusId ) {
			ticket = null;
			stopPreview();
			cancelAnimationFrame( frame );
			music.stopTrack();
			music.silence();
			clearPressed();
			state = 'ready';
			panel.dataset.screen = 'select';
			ui.back.textContent = '← 게임 허브';
			ui.notice.textContent = '';
			ui.library.replaceChildren();
			track = null;
			for ( const item of uploaded ? [ ...tracks, uploaded ] : tracks ) {
				const row = document.createElement( 'div' ),
					pick = document.createElement( 'button' ),
					sample = document.createElement( 'button' );
				row.className = 'et-r-song';
				pick.type = sample.type = 'button';
				pick.dataset.song = item.id;
				pick.innerHTML =
					sleeve( item ) +
					'<span class="et-r-song-info"><strong></strong><small></small></span><b class="et-r-song-tempo"></b>';
				pick.querySelector( 'strong' ).textContent = item.title;
				pick.querySelector( 'small' ).textContent =
					item.genre || '내 음악';
				pick.querySelector( 'b' ).textContent = item.bpm + ' BPM';
				pick.onclick = async () => {
					stopPreview();
					const selected = item.buffer
						? item
						: await loadRecording( item );
					if ( selected && panel.isConnected ) {
						choose( selected );
					}
				};
				sample.dataset.preview = item.id;
				sample.textContent = '미리 듣기';
				sample.setAttribute( 'aria-label', item.title + ' 미리 듣기' );
				sample.setAttribute( 'aria-pressed', 'false' );
				sample.onclick = () => listen( item, sample );
				row.append( pick, sample );
				ui.library.append( row );
			}
			sync();
			const picks = [ ...ui.library.querySelectorAll( '[data-song]' ) ];
			(
				picks.find( ( b ) => b.dataset.song === focusId ) || picks[ 0 ]
			).focus( {
				preventScroll: true,
			} );
		}
		ui.library.onkeydown = ( e ) => {
			if (
				! e.target.hasAttribute( 'data-song' ) ||
				! [ 'ArrowDown', 'ArrowUp' ].includes( e.key )
			) {
				return;
			}
			const picks = [ ...ui.library.querySelectorAll( '[data-song]' ) ],
				i = picks.indexOf( e.target );
			e.preventDefault();
			picks[
				( i + ( e.key === 'ArrowDown' ? 1 : -1 ) + picks.length ) %
					picks.length
			].focus();
		};
		function judge( grade, n, why, offset, gain, rank ) {
			if ( n.token && n.headRank === undefined ) {
				n.headRank = rank;
				headJudged++;
			}
			ui.grade.textContent = grade.name;
			ui.readout.dataset.rank = rank;
			ui.flashGrade.textContent = grade.name;
			ui.flash.dataset.rank = rank;
			ui.flash.hidden = false;
			flashUntil = clock() + 720;
			ui.delta.textContent = '+' + gain.toLocaleString( 'ko-KR' ) + '점';
			const error = Math.round( Math.abs( offset || 0 ) );
			ui.offset.textContent = ( () => {
				if ( offset === null ) {
					if ( why === '입력 취소' ) {
						return why;
					}
					return '판정 시간 초과';
				}
				if ( error === 0 ) {
					return '정박 · 0ms';
				}
				return error + 'ms ' + ( offset < 0 ? '빠름' : '늦음' );
			} )();
			ui.flashOffset.textContent =
				offset === null ? '' : ui.offset.textContent;
			ui.marker.hidden = offset === null;
			if ( offset !== null ) {
				ui.marker.style.left =
					50 +
					Math.max( -1, Math.min( 1, offset / windowMs ) ) * 50 +
					'%';
			}
			counts[ rank ].textContent = String( round.tally[ rank ] );
			ui.feedback.textContent =
				( n.shift ? '⇧ ' : '' ) +
				( n.glyph || legend( n.key, isKorean(), n.shift ) ) +
				( why ? ' · ' + why : '' );
			ui.feedback.dataset.tone = grade.weight ? 'hit' : 'miss';
			ui.score.textContent = round.total.toLocaleString( 'ko-KR' );
			ui.combo.textContent = String( round.combo );
			focusUI.score( round.peak );
		}
		let ticket = null;
		const eligible = () =>
			! isText() &&
			!! track?.chart &&
			rate === 1 &&
			ui.level.value === 'normal' &&
			selectedRows().length === 1;
		function reset() {
			ticket = null;
			chartError = false;
			if ( wordPlan && phrasePlan.length && phraseIndex >= 0 ) {
				recentWords.set(
					planLanguage,
					[
						...( recentWords.get( planLanguage ) || [] ),
						...phrasePlan
							.slice( 0, phraseIndex + 1 )
							.map( ( phrase ) => phrase.word ),
					].slice( -12 )
				);
			}
			phraseIndex = -1;
			headJudged = 0;
			state = 'ready';
			const bpm = track.bpm,
				originalUnit = 15000 / bpm;
			rate = Number( ui.rate.value );
			unit = originalUnit / rate;
			frozen = -16 * unit;
			lastBar = -1;
			duration = ( track.duration * 1000 ) / rate;
			ui.tempo.textContent =
				( track.chart ? '전용 채보 · ' : '분석 ' ) +
				bpm +
				' BPM' +
				( rate === 1
					? ''
					: ' → ' + Number( ( bpm * rate ).toFixed( 1 ) ) + ' BPM' );
			ui.title.textContent = track.title;
			ui.sleeve.innerHTML = sleeve( track );
			const raw = songChart( track, ui.level.value, originalUnit );
			let plan;
			try {
				const source =
					ui.passage.selectedOptions[ 0 ]?.dataset.text || '';
				ui.fullText.textContent =
					ui.mode.value === 'words'
						? textTools.shuffleWords(
								source,
								Math.random,
								recentWords.get( ui.alphabet.value )
							)
						: source;
				plan = isText()
					? textTools.chart(
							track,
							ui.level.value,
							originalUnit,
							ui.fullText.textContent,
							ui.pattern.value,
							ui.mode.value !== 'long'
						)
					: rowChart(
							raw,
							selectedRows(),
							originalUnit,
							ui.level.value,
							isKorean()
						);
			} catch ( error ) {
				chartError = true;
				ui.notice.textContent = error.message;
				sync();
				return;
			}
			ui.notice.textContent = '';
			phrasePlan = plan.phrases || [];
			planLanguage = ui.alphabet.value;
			wordPlan = ui.mode.value === 'words';
			if ( isText() ) {
				duration = plan.duration / rate;
				ui.textTitle.textContent =
					ui.passage.selectedOptions[ 0 ].textContent;
			}
			sections = plan.sections.map( ( s ) => ( {
				...s,
				at: s.at / rate,
			} ) );
			round = new Round( plan.notes, unit, judge );
			showRow( 0 );
			const countIn = [ -4, -3, -2, -1 ].map( ( i ) => i * 4 * unit );
			beatTimes = countIn.concat(
				(
					track.chart?.beats ||
					track.points.filter( ( p ) => p.beat ).map( ( p ) => p.ms )
				).map( ( ms ) => ms / rate )
			);
			grid.replaceChildren();
			lines.clear();
			padUsed = false;
			readBest();
			ui.flash.hidden = true;
			flashUntil = 0;
			ui.score.textContent = ui.combo.textContent = '0';
			focusUI.score( 0 );
			counts.forEach( ( c ) => ( c.textContent = '0' ) );
			ui.grade.textContent = 'READY';
			delete ui.readout.dataset.rank;
			ui.delta.textContent = ui.offset.textContent = '';
			ui.marker.hidden = true;
			ui.feedback.textContent = '판정선에서 자판 입력 또는 레일 터치';
			delete ui.feedback.dataset.tone;
			if ( isText() ) {
				ui.result.textContent = '글 연습 · 자판 위치 순위와 별도 기록';
			} else {
				ui.result.textContent = eligible()
					? '공식 순위 · 자판으로 완주'
					: '연습 기록 · 공식 순위는 기본 채보·원곡·한 줄 자판';
			}
			sync();
			paint( -unit * 4 );
		}
		function paint( ms ) {
			const lead = 2400 / Number( ui.scroll.value ),
				bar = Math.max(
					0,
					Math.min( 7, Math.floor( ( ms / duration ) * 8 ) )
				);
			const span = lead + windowMs;
			if ( ! ui.flash.hidden && ms > flashUntil ) {
				ui.flash.hidden = true;
			}
			let section = activeSection;
			while ( sections[ section + 1 ]?.at <= ms ) {
				section++;
			}
			if ( section !== activeSection ) {
				showRow( section );
			}
			if ( lastBar !== bar ) {
				lastBar = bar;
				[ ...ui.progress.children ].forEach(
					( el, i ) => ( el.dataset.lit = String( i <= bar ) )
				);
			}
			const cue = ( () => {
				if ( state === 'done' ) {
					return '연주 완료';
				}
				if ( state === 'paused' ) {
					return '일시정지';
				}
				if ( state === 'playing' && ms < 0 ) {
					return '준비  ' + Math.ceil( -ms / ( 4 * unit ) );
				}
				return (
					Math.floor( Math.max( 0, ms ) / 1000 ) +
					' / ' +
					Math.ceil( duration / 1000 ) +
					'초'
				);
			} )();
			const rowCue =
				( isText()
					? '순서 입력'
					: rowNames[ sections[ section ].row ] ) +
				' · ' +
				cue;
			if ( ui.cue.textContent !== rowCue ) {
				ui.cue.textContent = rowCue;
			}
			// Only the handful of beats currently on screen need DOM nodes, even for a long file.
			for ( const [ i, line ] of lines ) {
				if ( beatTimes[ i ] < ms || beatTimes[ i ] >= ms + lead ) {
					line.remove();
					lines.delete( i );
				}
			}
			let lo = 0,
				hi = beatTimes.length;
			while ( lo < hi ) {
				// Preserve the original unsigned 32-bit chart fingerprint / bounded binary-search arithmetic; rhythm regressions cover these values.
				// eslint-disable-next-line no-bitwise
				const mid = ( lo + hi ) >>> 1;
				if ( beatTimes[ mid ] < ms ) {
					lo = mid + 1;
				} else {
					hi = mid;
				}
			}
			const position = ( delta ) => {
				const d =
					reduce.matches && delta > windowMs
						? Math.ceil( delta / 60 ) * 60
						: delta;
				return Math.max( 0, ( d + windowMs ) / span ) * 100 + '%';
			};
			for (
				let i = lo;
				i < beatTimes.length && beatTimes[ i ] < ms + lead;
				i++
			) {
				let line = lines.get( i );
				if ( ! line ) {
					line = document.createElement( 'i' );
					line.className = 'et-r-beat';
					if ( ! track && i % 4 === 0 ) {
						line.dataset.bar = '';
					}
					grid.append( line );
					lines.set( i, line );
				}
				line.style.bottom = position( beatTimes[ i ] - ms );
			}
			for ( const [ n, tile ] of tiles ) {
				if ( n.state === 'done' || n.at - ms >= lead ) {
					tile.remove();
					tiles.delete( n );
				}
			}
			let nextAt = null;
			const next = new Map(),
				held = new Map(),
				columnNotes = new Map();
			for ( let i = round.first; i < round.notes.length; i++ ) {
				const n = round.notes[ i ],
					delta = n.at - ms;
				if ( delta >= lead || n.section > section ) {
					break;
				}
				if ( n.state === 'done' || n.section !== section ) {
					continue;
				}
				if ( ! columnNotes.has( n.lane ) || n.state === 'held' ) {
					columnNotes.set( n.lane, n );
				}
				if ( n.state === 'held' ) {
					held.set( n.key, !! n.shift );
				} else {
					nextAt ??= n.at;
					if ( n.at === nextAt ) {
						next.set( n.key, !! n.shift );
					}
				}
				let tile = tiles.get( n );
				if ( ! tile ) {
					tile = document.createElement( 'i' );
					tile.className = 'et-r-note';
					tile.dataset.key = n.key;
					tile.dataset.hold = String( !! n.hold );
					const label = document.createElement( 'b' );
					label.textContent =
						n.glyph || legend( n.key, isKorean(), n.shift );
					if ( n.shift ) {
						const mark = document.createElement( 'small' );
						mark.className = 'et-r-shift-mark';
						mark.textContent = '⇧';
						label.prepend( mark );
						tile.dataset.shift = 'true';
					}
					tile.append( label );
					if ( n.token ) {
						tile.dataset.order = round.notes.indexOf( n );
						tile.title = phrasePlan[ n.group ].word;
					}
					ui.deck.children[ n.lane ].append( tile );
					tiles.set( n, tile );
				}
				tile.style.bottom = position( n.state === 'held' ? 0 : delta );
				if ( n.hold ) {
					tile.style.height =
						Math.max(
							0,
							( ( n.end - Math.max( ms, n.at ) ) / span ) * 100
						) + '%';
				}
				tile.dataset.due = String(
					Math.abs( delta ) <= windowMs || n.state === 'held'
				);
				tile.dataset.held = String( n.state === 'held' );
			}
			if ( isText() ) {
				paintText( columnNotes, ms );
				return;
			}
			for ( const [ k, cap ] of keycaps ) {
				if ( isKorean() && shiftedJamo[ k ] ) {
					const shift = held.get( k ) ?? next.get( k ) ?? padShift;
					if ( cap.dataset.shift !== String( shift ) ) {
						cap.dataset.shift = String( shift );
						cap.firstElementChild.textContent = legend(
							k,
							true,
							shift
						);
						cap.lastElementChild.textContent =
							( shift ? '⇧ ' : '' ) + k;
					}
				}
				const guide = ( () => {
					if ( held.has( k ) ) {
						return 'hold';
					}
					if ( next.has( k ) ) {
						return 'next';
					}
					if ( pressed.has( k ) ) {
						return 'down';
					}
					return '';
				} )();
				if ( ( cap.dataset.guide || '' ) !== guide ) {
					cap.dataset.guide = guide;
				}
			}
		}
		function columnLabel( lane ) {
			if ( lane === 10 ) {
				return '␣';
			}
			const glyphs = [
				...textTools.columns[ lane ].replace( /[0-9]/g, '' ),
			].map( ( key ) => legend( key, isKorean() ) );
			return (
				glyphs.length > 3
					? [
							glyphs[ 0 ],
							glyphs.slice( 1, 3 ).join( ' ' ),
							glyphs.slice( 3 ).join( ' ' ),
						]
					: glyphs
			).join( '\n' );
		}
		function paintText( columnNotes, ms ) {
			for ( const [ lane, cap ] of keycaps ) {
				const note = columnNotes.get( lane );
				const glyph = note?.glyph || columnLabel( lane );
				cap.dataset.idle = String( ! note );
				const hint = note
					? ( note.shift ? '⇧ ' : '' ) +
						( note.key === ' ' ? 'Space' : note.key )
					: '';
				let guide = '';
				if ( note?.state === 'held' ) {
					guide = 'hold';
				} else if ( note && Math.abs( note.at - ms ) <= windowMs ) {
					guide = 'next';
				}
				if ( cap.firstElementChild.textContent !== glyph ) {
					cap.firstElementChild.textContent = glyph;
				}
				if ( cap.lastElementChild.textContent !== hint ) {
					cap.lastElementChild.textContent = hint;
				}
				if ( cap.dataset.key !== ( note?.key || '' ) ) {
					cap.dataset.key = ui.deck.children[ lane ].dataset.key =
						note?.key || '';
				}
				if ( cap.dataset.guide !== guide ) {
					cap.dataset.guide = guide;
				}
			}
			const current =
				round.notes
					.slice( round.first )
					.find( ( n ) => n.state === 'waiting' ) ||
				round.notes.at( -1 );
			if ( ! current ) {
				return;
			}
			const group = phrasePlan[ current.group ];
			if ( phraseIndex !== current.group ) {
				phraseIndex = current.group;
				ui.word.replaceChildren();
				ui.units.replaceChildren();
				phraseChars = [ ...group.word ].map( ( ch ) => {
					const span = document.createElement( 'span' );
					span.textContent = ch;
					ui.word.append( span );
					return span;
				} );
				phraseUnits = round.notes
					.slice( group.start, group.start + group.length )
					.map( ( n ) => {
						const span = document.createElement( 'span' );
						span.textContent = ( n.shift ? '⇧' : '' ) + n.glyph;
						ui.units.append( span );
						return span;
					} );
				ui.nextWords.textContent =
					'다음 · ' +
					phrasePlan
						.slice( current.group + 1, current.group + 4 )
						.map( ( g ) => g.word )
						.join( ' ' );
			}
			const part = round.notes.slice(
				group.start,
				group.start + group.length
			);
			const outcome = ( units ) => {
				if ( units.some( ( n ) => n.headRank === 4 ) ) {
					return 'miss';
				}
				if ( units.every( ( n ) => n.headRank !== undefined ) ) {
					return 'hit';
				}
				return units.some( ( n ) => n === current )
					? 'next'
					: 'waiting';
			};
			for ( const [ i, n ] of part.entries() ) {
				const value = outcome( [ n ] );
				if ( phraseUnits[ i ].dataset.state !== value ) {
					phraseUnits[ i ].dataset.state = value;
				}
			}
			for ( const [ i, ch ] of phraseChars.entries() ) {
				const units = part.filter( ( n ) => n.charIndex === i );
				const value = outcome( units );
				if ( ch.dataset.state !== value ) {
					ch.dataset.state = value;
				}
			}
			const progress = headJudged + ' / ' + round.notes.length + ' 타';
			if ( ui.textProgress.textContent !== progress ) {
				ui.textProgress.textContent = progress;
			}
		}
		function finish() {
			state = 'done';
			frozen = duration;
			music.stopTrack();
			clearPressed();
			cancelAnimationFrame( frame );
			const previousBest = best;
			const record = round.total > best;
			if ( record ) {
				best = round.total;
				try {
					localStorage.setItem( bestKey(), String( best ) );
				} catch {}
			}
			ui.best.textContent = best.toLocaleString( 'ko-KR' );
			const award = ( () => {
				if ( round.total === 1000000 ) {
					return '퍼펙트 플레이';
				}
				if ( round.breaks === 0 ) {
					return '풀 콤보';
				}
				if ( record ) {
					return '새 최고점';
				}
				return '연주 결과';
			} )();
			ui.finishAward.textContent = award;
			ui.finishScore.textContent = round.total.toLocaleString( 'ko-KR' );
			ui.finishRecord.textContent = record
				? '새 최고점 · 이전 최고점보다 +' +
					( round.total - previousBest ).toLocaleString( 'ko-KR' ) +
					'점'
				: '최고 기록 ' + best.toLocaleString( 'ko-KR' ) + '점';
			ui.finish.dataset.record = String( record );
			ui.finishAccuracy.textContent =
				( round.score / round.max ).toFixed( 2 ) + '%';
			ui.finishCombo.textContent = round.peak.toLocaleString( 'ko-KR' );
			ui.finishTally.replaceChildren(
				...[ ...ui.tally.children ].map( ( item ) =>
					item.cloneNode( true )
				)
			);
			ui.result.textContent =
				award +
				' · 정확도 ' +
				( round.score / round.max ).toFixed( 2 ) +
				'% · 최대 ' +
				round.peak +
				'콤보 · 놓침 ' +
				round.breaks;
			if ( ticket && ! padUsed && round.total > 0 ) {
				ui.finishStatus.textContent = '공식 기록 저장 중…';
				ui.finishStatus.dataset.tone = 'pending';
				const run = round,
					current = ticket;
				const payload = {
					score: run.total,
					durationSeconds: Math.round( duration / 1000 ),
					roundsPlayed: run.max,
					correctCount: run.max - run.breaks,
					accuracy: run.score / run.max,
					meta: {
						song: track.id,
						level: ui.level.value,
						row: selectedRows()[ 0 ],
						alphabet: ui.alphabet.value,
						tally: [ ...run.tally ],
					},
				};
				current
					.then( async ( token ) => {
						if ( ! token ) {
							throw Error( '순위 서버에 연결하지 못했습니다.' );
						}
						const result = await api( 'scores', {
							...payload,
							sessionToken: token,
						} );
						if ( ticket === current && round === run ) {
							ui.result.textContent += result.rank
								? ' · 공식 순위 ' + result.rank + '위'
								: ' · 공식 기록 저장';
							ui.finishStatus.textContent = result.rank
								? '공식 기록 저장 완료 · ' + result.rank + '위'
								: '공식 기록 저장 완료';
							ui.finishStatus.dataset.tone = 'saved';
						}
					} )
					.catch( ( error ) => {
						if ( ticket === current && round === run ) {
							ui.result.textContent +=
								' · 순위 미저장: ' + error.message;
							ui.finishStatus.textContent =
								'연주 완료 · 공식 순위 미저장: ' +
								error.message;
							ui.finishStatus.dataset.tone = 'error';
						}
					} );
			} else {
				ui.result.textContent += ' · 공식 순위 미등록';
				ui.finishStatus.textContent = isText()
					? '글 연습 결과 · 공식 순위와 별도 기록'
					: '연습 결과 · 공식 순위 미등록';
				ui.finishStatus.dataset.tone = 'practice';
			}
			sync();
			ui.finish.focus( { preventScroll: true } );
		}
		function loop() {
			if ( state !== 'playing' ) {
				return;
			}
			if ( ! panel.isConnected ) {
				exit();
				return;
			}
			const ms = clock();
			round.advance( ms );
			music.countIn( ms, unit );
			if ( ms >= duration && round.count === round.max ) {
				finish();
			}
			paint( ms );
			if ( state === 'playing' ) {
				frame = requestAnimationFrame( loop );
			}
		}
		function down( key, source = 'keys', modifier = false ) {
			if ( state !== 'playing' || pressed.has( key ) ) {
				return false;
			}
			const shift = !! (
				( ( isKorean() && shiftedJamo[ key ] ) ||
					( isText() && ! /^[A-Z ]$/.test( key ) ) ) &&
				modifier
			);
			const ms = clock(),
				n =
					round.down( key, ms, shift ) ||
					round.notes.find(
						( note ) =>
							note.key === key &&
							note.state === 'held' &&
							!! note.shift === shift
					);
			pressed.set( key, source );
			if ( n?.state === 'held' ) {
				qualifiedHolds.add( key );
			}
			if ( n && source !== 'keys' && ! padUsed ) {
				padUsed = true;
				readBest();
			}
			const lane = isText()
				? textTools.laneOf( key )
				: rows[ sections[ activeSection ].row ].indexOf( key );
			if ( lane >= 0 ) {
				ui.deck.children[ lane ].dataset.down = '';
			}
			paint( ms );
			return true;
		}
		function up( key, source = 'keys', cancelled = false ) {
			if ( state !== 'playing' || pressed.get( key ) !== source ) {
				return;
			}
			pressed.delete( key );
			const lane = isText()
				? textTools.laneOf( key )
				: rows[ sections[ activeSection ].row ].indexOf( key );
			if ( lane >= 0 ) {
				delete ui.deck.children[ lane ].dataset.down;
			}
			const ms = clock();
			if ( qualifiedHolds.delete( key ) ) {
				round.up( key, ms, cancelled );
			}
			paint( ms );
		}
		function clearPressed() {
			pressed.clear();
			qualifiedHolds.clear();
			setPadShift( false );
			const ids = [ ...pointers.keys() ];
			pointers.clear();
			for ( const id of ids ) {
				if ( ui.board.hasPointerCapture( id ) ) {
					ui.board.releasePointerCapture( id );
				}
			}
			for ( const lane of ui.deck.children ) {
				delete lane.dataset.down;
			}
		}
		function pause() {
			if ( state !== 'playing' ) {
				return;
			}
			frozen = clock();
			state = 'paused';
			clearPressed();
			cancelAnimationFrame( frame );
			music.stopTrack();
			music.silence();
			if ( round.notes.some( ( n ) => n.state === 'held' ) ) {
				ui.feedback.textContent = '이어 할 때 긴 키를 다시 누르세요';
			}
			sync();
			paint( frozen );
		}
		async function play() {
			if ( job || starting || chartError ) {
				return;
			}
			if ( state === 'playing' ) {
				pause();
				return;
			}
			if ( state === 'done' ) {
				reset();
			}
			if (
				state === 'ready' &&
				eligible() &&
				Number( root.dataset.user )
			) {
				ticket = api( 'session', {} ).then(
					( r ) => r.sessionToken,
					() => null
				);
			}
			music.next = Math.ceil( frozen / unit );
			music.arm();
			if ( track ) {
				starting = true;
				sync();
				try {
					await music.startTrack( track.buffer, frozen, rate );
				} catch {
					ui.notice.textContent =
						'음악을 재생할 수 없습니다. 다시 시도하거나 기본곡을 선택하세요.';
					return;
				} finally {
					starting = false;
					sync();
				}
				if ( ! panel.isConnected || document.hidden ) {
					music.stopTrack();
					return;
				}
			}
			state = 'playing';
			sync();
			ui.board.focus( {
				preventScroll: true,
			} );
			loop();
		}
		const keyOf = ( e ) => {
			if ( isText() ) {
				if ( e.code === 'Space' || e.key === ' ' ) {
					return ' ';
				}
				const punctuation = {
					Period: '.',
					Comma: ',',
					Slash: '/',
					Semicolon: ';',
					Quote: "'",
					Minus: '-',
				};
				if ( punctuation[ e.code ] ) {
					return punctuation[ e.code ];
				}
			}
			// Physical codes stay stable for Korean IME Process events and Shift key-up order.
			if ( /^Key[A-Z]$/.test( e.code ) ) {
				return e.code.slice( 3 );
			}
			if ( /^Digit[0-9]$/.test( e.code ) ) {
				return e.code.slice( 5 );
			}
			if ( /^[a-z0-9]$/i.test( e.key ) ) {
				return e.key.toUpperCase();
			}
			return isKorean()
				? Object.keys( jamo ).find(
						( k ) =>
							jamo[ k ] === e.key || shiftedJamo[ k ] === e.key
					) || ''
				: '';
		};
		ui.padShift.onclick = () => {
			if ( state !== 'playing' ) {
				return;
			}
			setPadShift( ! padShift );
			ui.board.focus( { preventScroll: true } );
			paint( clock() );
		};
		ui.board.onpointerdown = ( e ) => {
			const key = e.target.closest( '.et-r-lane,kbd' )?.dataset.key;
			if ( ! key || e.button !== 0 || state !== 'playing' ) {
				return;
			}
			e.preventDefault();
			ui.board.focus( {
				preventScroll: true,
			} );
			if ( down( key, e.pointerId, e.shiftKey || padShift ) ) {
				pointers.set( e.pointerId, key );
				ui.board.setPointerCapture( e.pointerId );
			}
		};
		ui.board.onpointerup =
			ui.board.onpointercancel =
			ui.board.onlostpointercapture =
				( e ) => {
					const key = pointers.get( e.pointerId );
					if ( ! key ) {
						return;
					}
					pointers.delete( e.pointerId );
					up( key, e.pointerId, e.type !== 'pointerup' );
				};
		ui.board.onkeydown = ui.scroll.onkeydown = ( e ) => {
			if ( state !== 'playing' || e.ctrlKey || e.altKey || e.metaKey ) {
				return;
			}
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				pause();
				ui.play.focus( {
					preventScroll: true,
				} );
				return;
			}
			if (
				e.currentTarget === ui.board &&
				( e.key === 'ArrowLeft' || e.key === 'ArrowRight' )
			) {
				e.preventDefault();
				if ( e.key === 'ArrowRight' ) {
					ui.scroll.stepUp();
				} else {
					ui.scroll.stepDown();
				}
				changeSpeed();
				return;
			}
			const key = keyOf( e );
			if ( ! key ) {
				return;
			}
			e.preventDefault();
			if ( ! e.repeat ) {
				down( key, 'keys', e.shiftKey );
			}
		};
		ui.board.onkeyup = ui.scroll.onkeyup = ( e ) => {
			if (
				e.currentTarget === ui.board &&
				[ 'ArrowLeft', 'ArrowRight' ].includes( e.key )
			) {
				saveSpeed();
			}
			const key = keyOf( e );
			if ( key ) {
				up( key );
			}
		};
		ui.board.onfocusout = ui.scroll.onfocusout = ( e ) => {
			if (
				! ui.board.contains( e.relatedTarget ) &&
				! [ ui.scroll, ui.play, ui.sound ].includes( e.relatedTarget )
			) {
				pause();
			}
		};
		panel.onfocusout = ( e ) => {
			if ( ! panel.contains( e.relatedTarget ) ) {
				pause();
			}
		};
		function loseFocus() {
			stopPreview();
			pause();
		}
		function visibility() {
			if ( document.hidden ) {
				loseFocus();
			}
		}
		function exit( navigate = false ) {
			root.__GameViewport?.close();
			focusUI?.destroy();
			state = 'ready';
			job?.abort();
			job = null;
			recording = track = uploaded = null;
			stopPreview();
			cancelAnimationFrame( frame );
			music.dispose();
			document.removeEventListener( 'visibilitychange', visibility );
			window.removeEventListener( 'blur', loseFocus );
			panel.remove();
			delete root.dataset.rhythmActive;
			if ( navigate ) {
				window.location.assign( root.dataset.hub );
			}
		}
		ui.help.onclick = () => {
			if ( starting ) {
				return;
			}
			stopPreview();
			pause();
			if ( ! ui.diagram.hasAttribute( 'src' ) ) {
				ui.diagram.src = new URL(
					'rhythm-timing-guide.svg',
					new URL( root.dataset.rhythmWorker, document.baseURI )
				).href;
			}
			ui.dialog.showModal();
		};
		ui.dialog.onclose = () => {
			( state === 'paused' ? ui.play : ui.help ).focus( {
				preventScroll: true,
			} );
		};
		ui.sound.onclick = () => {
			stopPreview();
			music.on = ! music.on;
			if ( ! music.on ) {
				music.silence();
			} else if ( state === 'playing' ) {
				music.next = Math.ceil( clock() / unit );
				music.arm();
			}
			if ( music.fileGain ) {
				music.fileGain.gain.value = music.on ? 0.85 : 0;
			}
			sync();
			if ( state === 'playing' ) {
				ui.board.focus( {
					preventScroll: true,
				} );
			}
		};
		ui.add.onclick = () => {
			stopPreview();
			ui.file.click();
		};
		ui.file.onchange = async () => {
			const file = ui.file.files[ 0 ];
			ui.file.value = '';
			if (
				! file ||
				state === 'playing' ||
				state === 'paused' ||
				job ||
				starting
			) {
				return;
			}
			stopPreview();
			const controller = ( job = new AbortController() );
			sync();
			ui.notice.textContent = '이 기기에서 음악 박자 분석 중…';
			try {
				const selected = await importTrack(
					file,
					root.dataset.rhythmWorker,
					controller.signal
				);
				if ( controller.signal.aborted ) {
					return;
				}
				if (
					! songChart( selected, 'easy', 60000 / selected.bpm / 4 )
						.length
				) {
					throw Error( '연주 가능한 박자를 찾지 못했습니다.' );
				}
				uploaded = selected;
				job = null;
				choose( selected );
			} catch ( error ) {
				if ( ! controller.signal.aborted ) {
					ui.notice.textContent =
						error.name === 'Error'
							? error.message
							: '음악을 읽을 수 없습니다. MP3 또는 WAV 파일을 선택하세요.';
				}
			} finally {
				if ( job === controller ) {
					job = null;
					sync();
				}
			}
		};
		ui.back.onclick = () =>
			panel.dataset.screen === 'select'
				? exit( true )
				: library( track?.id );
		ui.play.onclick = play;
		ui.finishSong.onclick = () => library( track?.id );
		ui.passageView.onclick = () => {
			pause();
			ui.passageDialog.showModal();
		};
		ui.passageDialog.onclose = () => {
			( state === 'paused' ? ui.play : ui.passageView ).focus( {
				preventScroll: true,
			} );
		};
		ui.mode.onchange = () => {
			updateSamples();
			reset();
		};
		ui.passage.onchange = ui.pattern.onchange = reset;
		ui.layout.onchange = () => {
			layoutChosen = true;
			reset();
		};
		ui.alphabet.onchange = () => {
			updateSamples();
			if ( ! layoutChosen ) {
				ui.layout.value = isKorean() ? 'upper' : 'home';
			}
			for ( const option of ui.layout.options ) {
				const row = option.value;
				if ( row === 'letters' || row === 'mixed' ) {
					option.textContent =
						( isKorean() ? '한글' : '영문' ) +
						( row === 'letters' ? ' 세 줄' : ' + 숫자' );
				}
				if ( ! rows[ row ] || row === 'digits' ) {
					continue;
				}
				const sample = [ ...rows[ row ].slice( 0, 4 ) ]
					.map( ( k ) => legend( k, isKorean() ) )
					.join( '' );
				option.textContent =
					rowNames[ row ] +
					' ' +
					sample +
					( isKorean() && row === 'upper' ? ' · Shift' : '' );
			}
			reset();
		};
		ui.level.onchange = ui.rate.onchange = reset;
		function changeSpeed() {
			readSpeed();
			focusUI.layout();
			paint(
				( () => {
					if ( state === 'playing' ) {
						return clock();
					}
					if ( state === 'ready' ) {
						return -unit * 4;
					}
					return frozen;
				} )()
			);
		}
		ui.scroll.oninput = changeSpeed;
		ui.scroll.onchange = saveSpeed;
		const focusUI = window.EduKeybeatFocus.mount( {
			root,
			panel,
			ui,
			icons,
			pause,
		} );
		root.append( panel );
		root.dataset.rhythmActive = '';
		document.addEventListener( 'visibilitychange', visibility );
		window.addEventListener( 'blur', loseFocus );
		library();
	}
	const init = () =>
		document.querySelectorAll( '[data-typing-rhythm]' ).forEach( mount );
	if ( typeof document !== 'undefined' ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', init );
		} else {
			init();
		}
	}
	window.EduTypingRhythm = {
		mount,
	};
} )();
