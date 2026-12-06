( () => {
	'use strict';

	const h = ( v ) =>
		String( v ?? '' ).replace(
			/[&<>"']/g,
			( c ) =>
				( {
					'&': '&amp;',
					'<': '&lt;',
					'>': '&gt;',
					'"': '&quot;',
					"'": '&#39;',
				} )[ c ]
		);
	const moves = {
		left: [ 'arrow-left', '왼쪽' ],
		right: [ 'arrow-right', '오른쪽' ],
		jump: [ 'arrow-up', '점프' ],
		light: [ 'lightbulb', '불빛' ],
	};
	const danceKeys = {
		1: 'left',
		2: 'right',
		3: 'jump',
		4: 'light',
	};
	const clock = ( ms ) =>
		`${ Math.floor( Math.max( 0, ms ) / 60000 ) }:${ String( Math.floor( Math.max( 0, ms ) / 1000 ) % 60 ).padStart( 2, '0' ) }`;
	class Arcade {
		constructor( root ) {
			this.root = root;
			this.cfg = JSON.parse( root.dataset.config || '{}' );
			this.vault = this.cfg.gameId === 'cipher-vault';
			this.board = root.querySelector( '[data-ea-board]' );
			this.message = root.querySelector( '[data-ea-message]' );
			this.state = null;
			this.pending = false;
			this.offset = 0;
			this.program = [
				{
					commands: [],
					repeat: 1,
				},
			];
			this.block = 0;
			this.running = false;
			this.free = false;
			this.animation = 0;
			this.recordPage = 1;
			this.playhead = null;
			this.root.addEventListener( 'click', ( e ) => this.click( e ) );
			this.root.addEventListener( 'change', ( e ) => this.change( e ) );
			this.root.addEventListener( 'input', ( e ) => {
				if ( e.target.dataset.danceRepeat !== undefined ) {
					this.updateRepeat( e.target, false );
				}
			} );
			this.root.addEventListener( 'keydown', ( e ) =>
				this.danceKey( e )
			);
			this.root.addEventListener( 'focusin', ( e ) => {
				const repeat = e.target.dataset.danceRepeat;
				if (
					repeat !== undefined &&
					! this.pending &&
					! this.running
				) {
					this.selectDanceRow( Number( repeat ) );
				}
			} );
			this.root.__Arcade = this;
			if ( this.vault ) {
				this.vaultBoard = new window.EduVaultBoard( this.board, {
					codebook: this.cfg.codebook,
					icons: this.cfg.icons,
					me: this.cfg.currentUserId,
					command: ( move ) => this.move( move ),
					offset: () => this.offset,
					keyboardRoot: root,
					busy: () => this.pending,
				} );
			}
			this.render();
			this.timer = setInterval( () => {
				if ( ! root.isConnected ) {
					clearInterval( this.timer );
					return;
				}
				this.tick();
			}, 150 );
			let token;
			try {
				token = localStorage.getItem( this.key() );
			} catch {}
			if ( token ) {
				this.resumeToken = token;
				this.resume( token );
			}
		}
		key() {
			return `edu-games:arcade:${ this.cfg.currentUserId }:${ this.cfg.gameId }`;
		}
		icon( n ) {
			n =
				{
					'arrow-up': 'upload',
					play: 'arrow-right',
					'trash-2': 'trash',
				}[ n ] || n;
			return `<svg aria-hidden="true"><use href="${ h( this.cfg.icons ) }#${ n }"></use></svg>`;
		}
		async request( action, body = {} ) {
			const controller = new AbortController(),
				// The finally block clears this timer even when the request returns early.
				// eslint-disable-next-line @wordpress/no-unused-vars-before-return
				timeout = setTimeout( () => controller.abort(), 12000 );
			try {
				const response = await fetch( this.cfg.restUrl + '/' + action, {
						method: 'POST',
						credentials: 'same-origin',
						cache: 'no-store',
						signal: controller.signal,
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': this.cfg.nonce,
						},
						body: JSON.stringify( body ),
					} ),
					data = await response.json();
				if ( ! response.ok ) {
					throw Object.assign(
						Error( data.message || '요청을 처리하지 못했습니다.' ),
						{
							status: response.status,
						}
					);
				}
				return data;
			} finally {
				clearTimeout( timeout );
			}
		}
		say( text, error = false ) {
			this.message.textContent = text;
			this.message.classList.toggle( 'is-error', error );
			this.root.querySelector( '[data-ea=resume]' ).hidden =
				! error || ! ( this.state?.token || this.resumeToken );
		}
		accept( state ) {
			this.state = state;
			this.resumeToken = state.token;
			this.offset = state.serverNow - Date.now();
			try {
				localStorage.setItem( this.key(), state.token );
			} catch {}
			this.render();
			this.say( state.notice || '' );
			return state;
		}
		async start() {
			if ( this.pending ) {
				return;
			}
			if ( ! this.cfg.isLoggedIn ) {
				this.say( '로그인 후 기록 도전에 참여하세요.', true );
				return;
			}
			if ( ! this.vault ) {
				this.animation++;
				this.running = false;
				this.playhead = null;
			}
			this.pending = true;
			try {
				this.free = false;
				this.program = [
					{
						commands: [],
						repeat: 1,
					},
				];
				this.block = 0;
				const state = this.accept(
					await this.request( 'start', {
						difficulty: this.root.querySelector(
							'[data-ea-difficulty]'
						).value,
					} )
				);
				if (
					! this.vault &&
					! this.danceLocked() &&
					( document.documentElement.ownerDocument.activeElement ===
						document.body ||
						document.documentElement.ownerDocument.activeElement ===
							this.root.querySelector( '[data-ea=start]' ) )
				) {
					this.focusDanceRow();
				}
				return state;
			} catch ( e ) {
				this.say( e.message, true );
			} finally {
				this.pending = false;
			}
		}
		async resume( token = this.state?.token || this.resumeToken ) {
			if ( ! token || this.pending ) {
				return;
			}
			this.pending = true;
			try {
				return this.accept(
					await this.request( 'resume', {
						token,
					} )
				);
			} catch ( e ) {
				this.say( e.message, true );
				if ( e.status === 404 ) {
					try {
						localStorage.removeItem( this.key() );
					} catch {}
				}
			} finally {
				this.pending = false;
			}
		}
		async move( move ) {
			if ( this.pending ) {
				return;
			}
			if ( ! this.state ) {
				await this.start();
				if ( ! this.state ) {
					return;
				}
			}
			if ( this.state.status !== 'playing' ) {
				return;
			}
			this.pending = true;
			const requestId =
					crypto.randomUUID?.() ||
					`${ Date.now() }_${ Math.random().toString( 36 ).slice( 2 ) }`,
				payload = {
					token: this.state.token,
					revision: this.state.revision,
					requestId,
					move,
				};
			try {
				const data = await this.request( 'command', payload );
				return this.accept( data );
			} catch ( e ) {
				this.say( e.message, true );
				if ( e.status === 409 ) {
					this.pending = false;
					await this.resume();
				}
			} finally {
				this.pending = false;
			}
		}
		preview() {
			return {
				status: 'ready',
				active: null,
				problem: null,
				vaults: Array.from(
					{
						length: 24,
					},
					( _, i ) => ( {
						id: i,
						tier: [ 1, 2, 1, 3, 2, 1 ][ i % 6 ],
						mode: ( () => {
							if ( i % 3 === 1 ) {
								return 'encode';
							}
							if ( i % 6 === 3 ) {
								return 'rebuild';
							}
							return 'decode';
						} )(),
						opened: false,
						points: 0,
					} )
				),
			};
		}
		render() {
			const s = this.state,
				playing = s?.status === 'playing' && ! this.free;
			this.root.dataset.phase = playing
				? 'playing'
				: s?.status || 'ready';
			this.root.querySelector( '[data-ea=start]' ).hidden = playing;
			this.root.querySelector( '[data-ea=stop]' ).hidden = ! playing;
			this.root.querySelector( '[data-ea-difficulty]' ).disabled =
				playing;
			const practice = this.root.querySelector( '[data-ea=practice]' );
			if ( practice ) {
				practice.disabled = playing;
			}
			const total = this.vault ? 24 : s?.total || 8;
			this.root.querySelector( '[data-ea-metrics]' ).innerHTML =
				`<span>점수 <b>${ s?.score || 0 }</b></span><span>${ this.vault ? '금고' : '안무' } <b>${ s?.correct || 0 } / ${ total }</b></span><span>진행 시간 <b data-ea-clock>${ clock( s?.elapsedMs || 0 ) }</b></span><span>오답 <b>${ s?.wrong || 0 }</b></span>${ ( () => {
					if ( s?.status === 'finished' ) {
						return '<strong>완주 기록 저장 완료</strong>';
					}
					if ( s?.status === 'stopped' ) {
						return '<strong>중단 기록 보존 · 완주 순위 제외</strong>';
					}
					return '';
				} )() }`;
			if ( this.vault ) {
				this.vaultBoard.update( s || this.preview() );
			} else {
				this.renderDance();
			}
			this.tick();
		}
		beats( steps, results = false ) {
			return steps
				.map(
					( m, i ) =>
						`<span class="ea-beat ${ ( () => {
							if ( results ) {
								if (
									m === this.state?.lastResult?.target[ i ]
								) {
									return 'is-correct';
								}
								return 'is-wrong';
							}
							return '';
						} )() }" data-dance-beat="${ i }" aria-label="${ i + 1 }박 ${ moves[ m ][ 1 ] }">${ this.icon( moves[ m ][ 0 ] ) }<small>${ i + 1 }</small></span>`
				)
				.join( '' );
		}
		danceLocked() {
			return (
				this.running ||
				( ! this.free &&
					( ! this.state ||
						this.state.status !== 'playing' ||
						this.state.awaitingNext ) )
			);
		}
		danceRow( b, i, locked ) {
			const selected = i === this.block,
				off = locked ? 'disabled' : '';
			return `<li class="ea-dance-row" data-dance-row="${ i }" data-repeat="${ b.repeat }" data-selected="${ selected }">
   <button type="button" data-dance-select-block="${ i }" aria-pressed="${ selected }" aria-label="묶음 ${ i + 1 } 선택" ${ this.running ? 'disabled' : '' }>${ i + 1 }</button>
   <div class="ea-dance-chain">${ b.commands.map( ( m, j ) => `<button type="button" data-dance-remove="${ i }:${ j }" ${ off } title="${ moves[ m ][ 1 ] }" aria-label="묶음 ${ i + 1 }, ${ j + 1 }번째 ${ moves[ m ][ 1 ] }">${ this.icon( moves[ m ][ 0 ] ) }<span>${ moves[ m ][ 1 ] }</span></button>` ).join( '' ) || '<small>동작 없음</small>' }</div>
   <label class="ea-dance-count"><span class="ea-loop-mark" aria-hidden="true">${ this.icon( 'refresh-cw' ) }</span><input type="number" min="1" max="8" step="1" inputmode="numeric" value="${ b.repeat }" data-dance-repeat="${ i }" aria-label="묶음 ${ i + 1 } 반복 횟수" ${ off }>회</label>
   <button type="button" data-dance-remove-block="${ i }" title="묶음 삭제" aria-label="묶음 ${ i + 1 } 삭제" ${ locked || this.program.length === 1 ? 'disabled' : '' }>${ this.icon( 'trash' ) }</button></li>`;
		}
		renderDance( focus = null ) {
			const s = this.state,
				locked = this.danceLocked(),
				target = this.free
					? []
					: s?.target || [
							'left',
							'right',
							'jump',
							'left',
							'right',
							'jump',
						];
			this.block = Math.max(
				0,
				Math.min( this.block, this.program.length - 1 )
			);
			const top =
				this.board.querySelector( '.ea-dance-score' )?.scrollTop || 0;
			this.board.innerHTML = `<div class="ea-dance-workspace">
   <div class="ea-dance-stage"><div class="ea-robot" data-dance-robot aria-label="안무 로봇"><div class="ea-robot-head"><i></i><i></i></div><div class="ea-robot-body"></div><div class="ea-arm left"></div><div class="ea-arm right"></div><div class="ea-leg left"></div><div class="ea-leg right"></div></div><section><h3>${ ( () => {
		if ( this.free ) {
			return '자유 안무';
		}
		if ( s?.awaitingNext ) {
			return '완성한 안무';
		}
		return '목표 안무';
   } )() }</h3>${ s?.targetTitle ? `<p class="ea-dance-title">${ h( s.targetTitle ) }</p>` : '' }<div class="ea-beats">${ this.beats( target ) }</div></section></div>
   <header class="ea-score-head"><h3>내 안무</h3><button type="button" data-ea="add-block" ${ locked || this.program.length >= 12 ? 'disabled' : '' }>${ this.icon( 'plus' ) }묶음 추가</button></header>
   <ol class="ea-dance-score" aria-label="내 안무 실행 순서">${ this.program.map( ( b, i ) => this.danceRow( b, i, locked ) ).join( '' ) }</ol>
   <div class="ea-dance-tools"><strong data-dance-destination></strong><div class="ea-dance-moves">${ Object.entries(
		danceKeys
   )
		.map(
			( [ key, id ] ) =>
				`<button type="button" data-dance-add="${ id }" aria-keyshortcuts="${ key }" title="${ moves[ id ][ 1 ] } 추가 (${ key })" ${ locked ? 'disabled' : '' }>${ this.icon( moves[ id ][ 0 ] ) }${ moves[ id ][ 1 ] }<kbd aria-hidden="true">${ key }</kbd></button>`
		)
		.join( '' ) }</div></div>
   <footer class="ea-dance-footer"><div class="ea-dance-run"><button type="button" class="ea-primary" data-ea="run" ${ locked ? 'disabled' : '' }>${ this.icon( 'play' ) }재생</button>${ s?.awaitingNext && s.status === 'playing' ? '<button type="button" class="ea-primary" data-ea="next">다음 안무 →</button>' : '' }${ s?.run && ! this.running ? '<button type="button" data-ea="commit">실행 결과 확인</button>' : '' }<span data-dance-summary></span><output class="ea-dance-playhead" data-dance-playhead></output></div>${ s?.lastResult ? `<section class="ea-dance-result"><strong>${ s.lastResult.correct ? '안무 일치' : '안무 불일치' } · +${ s.lastResult.points }점</strong>${ s.lastResult.correct ? `<small>기본 ${ s.lastResult.base } + 명령 절약 ${ s.lastResult.saved } + 속도 ${ s.lastResult.speed }</small>` : '' }<div class="ea-beats">${ this.beats( s.lastResult.steps, true ) }</div></section>` : '' }</footer></div>`;
			this.board.querySelector( '.ea-dance-score' ).scrollTop = top;
			this.selectDanceRow( this.block, !! focus );
			this.updateDanceSummary();
			this.updateDancePlayback();
			if ( focus ) {
				this.board.querySelector( focus )?.focus( {
					preventScroll: true,
				} );
			}
		}
		selectDanceRow( index, reveal = false ) {
			if ( ! this.program[ index ] ) {
				return;
			}
			this.block = index;
			this.board
				.querySelectorAll( '[data-dance-row]' )
				.forEach( ( row ) => {
					const on = Number( row.dataset.danceRow ) === index;
					row.dataset.selected = String( on );
					row.querySelector(
						'[data-dance-select-block]'
					).setAttribute( 'aria-pressed', String( on ) );
					if ( on && reveal ) {
						this.revealDanceRow( row );
					}
				} );
			this.board.querySelector( '[data-dance-destination]' ).textContent =
				'묶음 ' + ( index + 1 );
		}
		revealDanceRow( row ) {
			const list = row.parentElement,
				r = row.getBoundingClientRect(),
				l = list.getBoundingClientRect();
			if ( r.top < l.top ) {
				list.scrollTop += r.top - l.top;
			} else if ( r.bottom > l.bottom ) {
				list.scrollTop += r.bottom - l.bottom;
			}
		}
		updateDanceSummary() {
			const summary = this.board.querySelector( '[data-dance-summary]' );
			if ( summary ) {
				summary.textContent = `명령 ${ this.program.reduce( ( n, p ) => n + p.commands.length + ( p.repeat > 1 ? 1 : 0 ), 0 ) }개 · 재생 ${ this.program.reduce( ( n, p ) => n + p.commands.length * p.repeat, 0 ) }박자`;
			}
		}
		updateRepeat( input, commit ) {
			const index = Number( input.dataset.danceRepeat ),
				b = this.program[ index ];
			if ( this.pending || this.danceLocked() || ! b ) {
				return;
			}
			const raw = input.value.trim(),
				value = Number( raw );
			if (
				raw &&
				Number.isInteger( value ) &&
				value >= 1 &&
				value <= 8
			) {
				b.repeat = value;
			} else if ( commit ) {
				b.repeat =
					raw && Number.isFinite( value )
						? Math.max( 1, Math.min( 8, Math.round( value ) ) )
						: b.repeat;
			}
			if ( commit ) {
				input.value = String( b.repeat );
			}
			this.board.querySelector(
				`[data-dance-row="${ index }"]`
			).dataset.repeat = String( b.repeat );
			this.updateDanceSummary();
		}
		focusDanceRow() {
			this.board
				.querySelector( `[data-dance-select-block="${ this.block }"]` )
				?.focus( {
					preventScroll: true,
				} );
		}
		appendDanceMove( id, index, focus ) {
			const row = this.program[ index ];
			if ( this.pending || this.danceLocked() || ! row ) {
				return;
			}
			if ( row.commands.length >= 32 ) {
				this.say( '묶음마다 동작은 최대 32개입니다.', true );
				return;
			}
			this.block = index;
			row.commands.push( id );
			this.renderDance( focus );
		}
		danceKey( e ) {
			if (
				this.vault ||
				this.pending ||
				this.running ||
				e.defaultPrevented ||
				e.isComposing ||
				e.altKey ||
				e.ctrlKey ||
				e.metaKey ||
				e.shiftKey
			) {
				return;
			}
			const target = e.target;
			if (
				! this.board.contains( target ) ||
				target.isContentEditable ||
				target.closest( 'input,textarea,select' )
			) {
				return;
			}
			const selector = target.closest( '[data-dance-select-block]' ),
				i = selector
					? Number( selector.dataset.danceSelectBlock )
					: this.block;
			if ( Object.hasOwn( danceKeys, e.key ) ) {
				if ( this.danceLocked() ) {
					return;
				}
				e.preventDefault();
				if ( ! e.repeat ) {
					this.appendDanceMove(
						danceKeys[ e.key ],
						i,
						`[data-dance-select-block="${ i }"]`
					);
				}
				return;
			}
			if ( ! selector ) {
				return;
			}
			const n = this.program.length,
				next = {
					ArrowUp: ( i + n - 1 ) % n,
					ArrowDown: ( i + 1 ) % n,
					Home: 0,
					End: n - 1,
				}[ e.key ];
			if ( next === undefined ) {
				return;
			}
			e.preventDefault();
			this.selectDanceRow( next, true );
			this.focusDanceRow();
		}
		updateDancePlayback() {
			const p = this.playhead,
				field = this.board.querySelector( '[data-dance-playhead]' );
			if ( field ) {
				field.textContent = p
					? `묶음 ${ p.block + 1 } · ${ p.iteration + 1 }/${ this.program[ p.block ].repeat }회 · ${ p.beat + 1 }박`
					: '';
			}
			this.board
				.querySelectorAll( '[data-dance-remove]' )
				.forEach( ( el ) =>
					el.classList.toggle(
						'is-current',
						!! p &&
							el.dataset.danceRemove ===
								`${ p.block }:${ p.command }`
					)
				);
			this.board
				.querySelectorAll( '.ea-dance-stage [data-dance-beat]' )
				.forEach( ( el ) =>
					el.classList.toggle(
						'is-current',
						!! p && Number( el.dataset.danceBeat ) === p.beat
					)
				);
		}
		localExpand() {
			const steps = [];
			for ( const b of this.program ) {
				if ( ! b.commands.length ) {
					throw Error(
						'비어 있는 묶음에 동작을 넣거나 묶음을 지우세요.'
					);
				}
				if (
					! Number.isInteger( b.repeat ) ||
					b.repeat < 1 ||
					b.repeat > 8
				) {
					throw Error( '반복 횟수는 1~8회입니다.' );
				}
				for ( let n = 0; n < b.repeat; n++ ) {
					steps.push( ...b.commands );
				}
				if ( steps.length > 64 ) {
					throw Error( '한 안무는 최대 64박자입니다.' );
				}
			}
			return steps;
		}
		async run() {
			if ( this.running || this.pending ) {
				return;
			}
			let steps;
			try {
				steps = this.localExpand();
			} catch ( e ) {
				this.say( e.message, true );
				return;
			}
			if ( ! this.free ) {
				const s = await this.move( {
					type: 'run',
					program: this.program,
				} );
				if ( ! s?.run ) {
					return;
				}
				steps = s.run.steps;
			}
			const timeline = [];
			this.program.forEach( ( b, block ) => {
				for ( let iteration = 0; iteration < b.repeat; iteration++ ) {
					b.commands.forEach( ( _, command ) =>
						timeline.push( {
							block,
							iteration,
							command,
						} )
					);
				}
			} );
			const ticket = ++this.animation;
			this.running = true;
			this.playhead = null;
			this.renderDance();
			for ( let i = 0; i < steps.length; i++ ) {
				if ( ticket !== this.animation ) {
					return;
				}
				this.playhead = {
					...timeline[ i ],
					beat: i,
				};
				if ( i === 0 || this.block !== this.playhead.block ) {
					this.selectDanceRow( this.playhead.block, true );
				}
				this.updateDancePlayback();
				const robot = this.board.querySelector( '[data-dance-robot]' );
				robot.className = 'ea-robot move-' + steps[ i ];
				robot.setAttribute( 'aria-label', moves[ steps[ i ] ][ 1 ] );
				await new Promise( ( r ) => setTimeout( r, 300 ) );
			}
			if ( ticket !== this.animation ) {
				return;
			}
			this.playhead = null;
			if ( this.free ) {
				this.running = false;
				this.renderDance( '[data-ea=run]' );
				this.say( '자유 안무 재생 완료' );
				return;
			}
			const until = this.state.run?.until || 0,
				wait = Math.max( 0, until - ( Date.now() + this.offset ) );
			if ( wait ) {
				await new Promise( ( r ) => setTimeout( r, wait + 40 ) );
			}
			if ( ticket !== this.animation ) {
				return;
			}
			this.running = false;
			await this.move( {
				type: 'commit',
			} );
			this.board
				.querySelector(
					this.state.awaitingNext ? '[data-ea=next]' : '[data-ea=run]'
				)
				?.focus( {
					preventScroll: true,
				} );
		}
		tick() {
			const s = this.state;
			if ( s ) {
				const now = Date.now() + this.offset,
					elapsed =
						s.elapsedMs +
						( s.status === 'playing'
							? Math.max( 0, now - s.serverNow )
							: 0 );
				const field = this.root.querySelector( '[data-ea-clock]' );
				if ( field ) {
					field.textContent = clock( elapsed );
				}
			}
			this.vaultBoard?.tick();
		}
		async showRecords( ranking, page = 1 ) {
			const pane = this.root.querySelector( '[data-ea-records]' );
			pane.hidden = false;
			pane.innerHTML = '<p role="status">기록을 불러오고 있습니다.</p>';
			if ( ! pane.closest( 'dialog[open]' ) ) {
				this.root.__GameViewport?.close();
			}
			try {
				const data = await this.request(
						ranking ? 'ranking' : 'records',
						{
							difficulty: this.root.querySelector(
								'[data-ea-difficulty]'
							).value,
							page,
							perPage: 20,
						}
					),
					rows = ranking ? data.leaderboard : data.records,
					p = data.pagination;
				this.recordPage = p.page;
				this.recordRanking = ranking;
				pane.innerHTML = `<header class="ea-record-header"><h3>${ ranking ? '오늘의 완주 순위' : '내 도전 기록' }</h3><button type="button" data-ea="close-records" aria-label="기록 닫기">${ this.icon( 'x' ) }</button></header><div class="ea-record-table"><table><thead><tr>${ ranking ? '<th>순위</th><th>이름</th>' : '<th>문제 팩</th><th>상태</th>' }<th>점수</th><th>시간</th>${ ranking ? '' : '<th>열기</th>' }</tr></thead><tbody>${
					rows
						.map( ( r ) =>
							ranking
								? `<tr><td>${ r.rank }</td><td>${ h( r.playerName ) }</td><td>${ r.score }</td><td>${ ( r.elapsedMs / 1000 ).toFixed( 3 ) }초</td></tr>`
								: `<tr><td>${ h( r.pack ) }</td><td>${
										{
											playing: '진행',
											finished: '완주',
											stopped: '중단',
										}[ r.status ]
									}</td><td>${ r.score }</td><td>${ ( Number( r.elapsed_ms ) / 1000 ).toFixed( 3 ) }초</td><td><button type="button" data-ea-token="${ h( r.token ) }">${ r.status === 'playing' ? '이어 하기' : '결과' }</button></td></tr>`
						)
						.join( '' ) ||
					'<tr><td colspan="5">아직 기록이 없습니다.</td></tr>'
				}</tbody></table></div><nav class="ea-pagination"><button type="button" data-ea-page="${ p.page - 1 }" ${ p.page <= 1 ? 'disabled' : '' }>이전</button><span>${ p.page } / ${ p.totalPages } · 전체 ${ p.total }${ ranking ? '명' : '회' }</span><button type="button" data-ea-page="${ p.page + 1 }" ${ p.page >= p.totalPages ? 'disabled' : '' }>다음</button></nav>`;
			} catch ( e ) {
				pane.innerHTML = `<p role="alert">${ h( e.message ) }</p>`;
			}
		}
		async click( e ) {
			const b = e.target.closest( 'button' );
			if ( ! b ) {
				const row = e.target.closest( '[data-dance-row]' );
				if ( row && ! this.pending && ! this.running ) {
					this.selectDanceRow( Number( row.dataset.danceRow ) );
				}
				return;
			}
			if ( b.disabled ) {
				return;
			}
			if ( b.dataset.eaToken ) {
				await this.resume( b.dataset.eaToken );
				this.root.querySelector( '[data-ea-records]' ).hidden = true;
				return;
			}
			if ( b.dataset.eaPage ) {
				this.showRecords(
					this.recordRanking,
					Number( b.dataset.eaPage )
				);
				return;
			}
			if (
				( Object.keys( b.dataset ).some( ( key ) =>
					key.startsWith( 'dance' )
				) ||
					[ 'add-block', 'practice' ].includes( b.dataset.ea ) ) &&
				this.pending
			) {
				return;
			}
			if ( b.dataset.danceSelectBlock !== undefined ) {
				if ( this.running ) {
					return;
				}
				this.selectDanceRow(
					Number( b.dataset.danceSelectBlock ),
					true
				);
				return;
			}
			if ( b.dataset.danceAdd ) {
				this.appendDanceMove(
					b.dataset.danceAdd,
					this.block,
					`[data-dance-add="${ b.dataset.danceAdd }"]`
				);
				return;
			}
			if ( b.dataset.danceRemove ) {
				if ( this.danceLocked() ) {
					return;
				}
				const [ i, j ] = b.dataset.danceRemove
					.split( ':' )
					.map( Number );
				if ( this.block !== i ) {
					this.selectDanceRow( i, true );
					return;
				}
				this.program[ i ].commands.splice( j, 1 );
				this.renderDance( `[data-dance-add="left"]` );
				return;
			}
			if ( b.dataset.danceRemoveBlock !== undefined ) {
				if ( this.danceLocked() || this.program.length === 1 ) {
					return;
				}
				const index = Number( b.dataset.danceRemoveBlock );
				this.program.splice( index, 1 );
				if ( this.block > index ) {
					this.block--;
				}
				this.block = Math.min( this.block, this.program.length - 1 );
				this.renderDance(
					`[data-dance-select-block="${ this.block }"]`
				);
				return;
			}
			const action = b.dataset.ea;
			if ( action === 'start' ) {
				await this.start();
			}
			if ( action === 'stop' ) {
				this.animation++;
				this.running = false;
				this.playhead = null;
				await this.move( {
					type: 'stop',
				} );
			}
			if ( action === 'practice' ) {
				this.animation++;
				this.running = false;
				this.playhead = null;
				this.free = true;
				this.state = null;
				this.program = [
					{
						commands: [],
						repeat: 1,
					},
				];
				this.block = 0;
				this.render();
				this.focusDanceRow();
				this.say( '자유 안무 · 점수와 순위에 포함하지 않습니다.' );
			}
			if ( action === 'run' ) {
				await this.run();
			}
			if ( action === 'add-block' ) {
				if ( this.danceLocked() || this.program.length >= 12 ) {
					return;
				}
				this.program.push( {
					commands: [],
					repeat: 1,
				} );
				this.block = this.program.length - 1;
				this.renderDance(
					`[data-dance-select-block="${ this.block }"]`
				);
				this.say( '' );
			}
			if ( action === 'next' ) {
				await this.move( {
					type: 'next',
				} );
				if ( ! this.state.awaitingNext ) {
					this.program = [
						{
							commands: [],
							repeat: 1,
						},
					];
					this.block = 0;
					this.renderDance( '[data-dance-select-block="0"]' );
				}
			}
			if ( action === 'commit' ) {
				await this.move( {
					type: 'commit',
				} );
			}
			if ( action === 'resume' ) {
				await this.resume();
			}
			if ( action === 'ranking' || action === 'records' ) {
				this.showRecords( action === 'ranking' );
			}
			if ( action === 'close-records' ) {
				this.root.querySelector( '[data-ea-records]' ).hidden = true;
			}
		}
		change( e ) {
			if ( e.target.dataset.danceRepeat !== undefined ) {
				this.updateRepeat( e.target, true );
			}
		}
	}
	const init = () =>
		document.querySelectorAll( '[data-edu-arcade]' ).forEach( ( root ) => {
			if ( ! root.__Arcade ) {
				new Arcade( root );
			}
		} );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
