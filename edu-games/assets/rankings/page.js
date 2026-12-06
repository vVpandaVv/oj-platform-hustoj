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
	const number = ( v, digits = 1 ) =>
		Number( v ).toLocaleString( 'ko-KR', {
			maximumFractionDigits: digits,
		} );
	const scopes = {
		overall: '전체 순위',
		groups: '그룹 평균 순위',
		members: '그룹 내 순위',
	};
	class RankingPage {
		constructor( root ) {
			this.root = root;
			this.config = JSON.parse( root.dataset.config || '{}' );
			this.app = root.querySelector( '[data-er-app]' );
			this.games = this.config.games || [];
			this.request = 0;
			this.leaders = [];
			if ( ! this.config.isLoggedIn || ! this.config.canView ) {
				this.app.innerHTML = `<div class="er-empty"><strong>${ this.config.isLoggedIn ? '순위를 볼 수 있는 권한이 없습니다.' : '로그인 후 순위를 확인할 수 있습니다.' }</strong></div>`;
				return;
			}
			if ( ! this.games.length ) {
				this.app.innerHTML =
					'<div class="er-empty"><strong>공개된 게임이 없습니다.</strong></div>';
				return;
			}
			const query = new URL( location.href ).searchParams;
			this.game =
				this.games.find( ( g ) => g.id === query.get( 'game' ) ) ||
				this.games.find( ( g ) => g.id === 'binary-conversion' ) ||
				this.games[ 0 ];
			this.variant =
				this.game.variants.find(
					( v ) => v.id === query.get( 'records' )
				) || this.game.variants[ 0 ];
			this.level =
				this.variant.levels.find(
					( l ) => l.id === query.get( 'level' )
				)?.id ||
				this.variant.levels[ 0 ]?.id ||
				'';
			const requestedScope = query.get( 'scope' );
			this.scope = 'overall';
			if ( Object.hasOwn( scopes, this.config.scope ) ) {
				this.scope = this.config.scope;
			}
			if ( Object.hasOwn( scopes, requestedScope ) ) {
				this.scope = requestedScope;
			}
			this.groupId = query.get( 'group_id' ) || '';
			this.memberGroups = [];
			this.selectedGroup = null;
			this.memberLoading = false;
			this.memberError = false;
			this.app.innerHTML = `<div class="ojp-workspace__body er-layout"><aside class="ojp-workspace__sidebar er-sidebar"><div class="er-library-title"><strong>게임 목록</strong><span>${ this.games.length }</span></div><label class="er-search">${ this.icon( 'search' ) }<input class="ojp-input" type="search" data-er-search aria-label="게임 검색" placeholder="게임 검색"></label><nav class="er-games" aria-label="순위를 볼 게임" data-er-games></nav></aside>
                <div class="ojp-workspace__main er-main"><label class="er-mobile-game">게임<select class="ojp-select" data-er-game-select aria-label="순위를 볼 게임">${ this.games.map( ( g ) => `<option value="${ h( g.id ) }">${ h( g.title ) }</option>` ).join( '' ) }</select></label>
                <header class="er-game-heading"><div class="er-game-mark" data-er-mark></div><div class="er-game-title"><p data-er-category></p><h2 data-er-title></h2></div><a class="ojp-button ojp-button--tinted er-play" data-er-play title="게임 열기" aria-label="게임 열기">게임 열기 ${ this.icon( 'arrow-right' ) }</a><button type="button" class="ojp-icon-button er-icon-button" data-er-action="refresh" title="순위 새로고침" aria-label="순위 새로고침">${ this.icon( 'refresh-cw' ) }</button></header>
                <div class="ojp-workspace__toolbar er-filters"><div class="ojp-tabs er-scopes" role="tablist" aria-label="순위 범위">${ Object.entries(
					scopes
				)
					.map(
						( [ key, label ] ) =>
							`<button type="button" role="tab" data-er-scope="${ key }">${ label }</button>`
					)
					.join(
						''
					) }</div><div class="er-record-filters"><label class="er-member-filter" data-er-member-label hidden>그룹<select class="ojp-select" data-er-member-group aria-label="순위를 볼 내 그룹"></select><small data-er-group-note></small></label><label>기록<select class="ojp-select" data-er-variant aria-label="기록 종류"></select></label><label data-er-level-label>도전<select class="ojp-select" data-er-level aria-label="도전 선택"></select></label></div></div>
                <div class="er-metrics" aria-label="순위 요약"><div><span data-er-count-label>참여자</span><strong data-er-count>-</strong><small data-er-count-note>전체 참여자</small></div><div><span data-er-top-label>최고 점수</span><strong data-er-top>-</strong><small data-er-top-note>개인 최고 기록</small></div><div class="er-personal"><span data-er-mine-label>내 순위</span><strong data-er-mine>-</strong><small data-er-mine-note>기록 조회 중</small></div></div>
                <section class="er-highlights" data-er-highlights hidden aria-label="상위 기록"><div class="er-section-heading"><h3>${ this.icon( 'trophy' ) }상위 기록</h3></div><div class="er-leaders" data-er-leaders></div></section>
                <section class="er-ranking"><div class="er-section-heading"><h3 data-er-table-title>전체 순위</h3><span data-er-status role="status" aria-live="polite"></span></div><div data-er-board></div></section>
                <section class="er-history" data-er-history hidden></section><button type="button" class="ojp-button ojp-button--plain er-archive" data-er-action="archive" data-er-archive-button hidden>이전 시즌 내 기록 ${ this.icon( 'arrow-right' ) }</button><div class="er-archive-results" data-er-archive-results></div></div></div>`;
			this.board = this.field( 'board' );
			this.renderGames();
			this.renderFilters();
			root.addEventListener( 'click', ( e ) => this.click( e ) );
			root.addEventListener( 'change', ( e ) => this.change( e ) );
			this.field( 'search' ).addEventListener( 'input', () =>
				this.renderGames()
			);
			root.addEventListener( 'keydown', ( e ) => {
				const tab = e.target.closest( '[data-er-scope]' );
				if (
					! tab ||
					! [ 'ArrowLeft', 'ArrowRight', 'Home', 'End' ].includes(
						e.key
					)
				) {
					return;
				}
				e.preventDefault();
				const tabs = [
						...root.querySelectorAll(
							'[data-er-scope]:not(:disabled)'
						),
					],
					i = tabs.indexOf( tab ),
					next = ( () => {
						if ( e.key === 'Home' ) {
							return 0;
						}
						if ( e.key === 'End' ) {
							return tabs.length - 1;
						}
						return (
							( i +
								( e.key === 'ArrowRight' ? 1 : -1 ) +
								tabs.length ) %
							tabs.length
						);
					} )();
				tabs[ next ].click();
				tabs[ next ].focus();
			} );
			window.addEventListener( 'edu-games-record-deleted', () => {
				this.leaders = [];
			} );
			this.load();
			root.__RankingPage = this;
		}
		field( name ) {
			return this.root.querySelector( `[data-er-${ name }]` );
		}
		score( value ) {
			return number(
				value,
				[ 'typing-v2', 'typing-v3', 'typing-v3-space' ].includes(
					this.variant.id
				)
					? 0
					: 1
			);
		}
		icon( name ) {
			return `<svg aria-hidden="true"><use href="${ h( this.config.icons ) }#${ name }"></use></svg>`;
		}
		async api( path, payload, signal ) {
			const response = await fetch( this.config.restUrl + path, {
				method: payload === undefined ? 'GET' : 'POST',
				credentials: 'same-origin',
				signal,
				cache: 'no-store',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': this.config.nonce,
				},
				body:
					payload === undefined
						? undefined
						: JSON.stringify( payload ),
			} );
			const data = await response.json().catch( () => null );
			if ( ! response.ok || ! data ) {
				const error = Error(
					data?.message || '순위를 불러오지 못했습니다.'
				);
				error.status = response.status;
				throw error;
			}
			return data;
		}
		renderGames() {
			const query = ( this.field( 'search' )?.value || '' )
				.trim()
				.toLocaleLowerCase( 'ko-KR' );
			let last = '';
			const groups = new Map();
			this.games.forEach( ( g ) => {
				if ( ! groups.has( g.category ) ) {
					groups.set( g.category, [] );
				}
				groups.get( g.category ).push( g );
			} );
			this.field( 'games' ).innerHTML =
				[ ...groups.values() ]
					.flat()
					.filter( ( g ) =>
						( g.title + ' ' + g.category )
							.toLocaleLowerCase( 'ko-KR' )
							.includes( query )
					)
					.map( ( g ) => {
						const label =
							last === g.category
								? ''
								: `<p class="er-category-label">${ h( g.category ) }</p>`;
						last = g.category;
						return `${ label }<button type="button" data-er-game="${ h( g.id ) }" ${ g.id === this.game.id ? 'aria-current="page"' : '' }><span class="er-game-icon" data-tone="${ h( g.tone ) }">${ this.icon( g.icon ) }</span><span>${ h( g.title ) }</span></button>`;
					} )
					.join( '' ) ||
				'<p class="er-muted">검색한 게임이 없습니다.</p>';
		}
		renderFilters() {
			this.field( 'title' ).textContent = this.game.title;
			this.field( 'category' ).textContent = this.game.category;
			this.field( 'mark' ).innerHTML = this.icon( this.game.icon );
			this.field( 'mark' ).dataset.tone = this.game.tone;
			this.field( 'play' ).href = this.game.url;
			this.field( 'game-select' ).value = this.game.id;
			this.field( 'variant' ).innerHTML = this.game.variants
				.map(
					( v ) =>
						`<option value="${ h( v.id ) }">${ h( v.title ) }</option>`
				)
				.join( '' );
			this.field( 'variant' ).value = this.variant.id;
			this.field( 'level' ).innerHTML = this.variant.levels
				.map(
					( l ) =>
						`<option value="${ h( l.id ) }">${ h( l.title ) }</option>`
				)
				.join( '' );
			this.field( 'level' ).value = this.level;
			this.field( 'level-label' ).hidden = this.variant.levels.length < 2;
			this.root.querySelectorAll( '[data-er-scope]' ).forEach( ( b ) => {
				const selected = b.dataset.erScope === this.scope;
				b.disabled = false;
				b.setAttribute( 'aria-selected', String( selected ) );
				b.tabIndex = selected ? 0 : -1;
				b.title = b.disabled ? '이 기록은 개인 순위로 집계합니다.' : '';
			} );
			this.field( 'archive-button' ).hidden =
				this.scope !== 'overall' || ! this.variant.archive;
			this.field( 'history' ).hidden = true;
			this.field( 'archive-button' ).disabled = false;
			this.field( 'archive-button' ).setAttribute(
				'aria-expanded',
				'false'
			);
			this.field( 'archive-button' ).dataset.loaded = '';
			this.field( 'archive-results' ).replaceChildren();
			this.renderMemberFilter();
			this.syncLocation();
		}
		rankingKey() {
			return `${ this.game.id }:${ this.variant.id }:${ this.level }:${ this.scope }:${ this.scope === 'members' ? this.groupId : '' }`;
		}
		renderMemberFilter() {
			this.field( 'member-label' ).hidden = this.scope !== 'members';
			const select = this.field( 'member-group' );
			let placeholder = '소속·담당 그룹 없음';
			if ( this.memberLoading ) {
				placeholder = '내 그룹 조회 중';
			} else if ( this.memberError ) {
				placeholder = '그룹 목록을 다시 조회하세요';
			}
			select.innerHTML = this.memberGroups.length
				? this.memberGroups
						.map(
							( group ) =>
								`<option value="${ h( group.id ) }">${ h( group.name ) }</option>`
						)
						.join( '' )
				: `<option value="">${ placeholder }</option>`;
			select.value = this.groupId;
			select.disabled = ! this.memberGroups.length;
			select.setAttribute( 'aria-busy', String( this.memberLoading ) );
			this.field( 'group-note' ).textContent =
				'참여 중이거나 관리하는 그룹의 기록만 표시합니다.';
		}
		adoptMembers( data ) {
			const groups = ( Array.isArray( data.groups ) ? data.groups : [] )
				.filter( ( group ) => /^group:[1-9][0-9]*$/.test( group.id ) )
				.map( ( group ) => ( {
					id: group.id,
					name: String( group.name || '이름 없는 그룹' ),
				} ) );
			const selected = groups.find(
				( group ) => group.id === data.selectedGroup?.id
			);
			if (
				( this.groupId && selected?.id !== this.groupId ) ||
				( groups.length && ! selected ) ||
				( data.selectedGroup && ! selected )
			) {
				throw Error(
					'선택 그룹이 변경되었습니다. 내 그룹을 다시 조회해 주세요.'
				);
			}
			this.memberGroups = groups;
			this.selectedGroup = selected || null;
			this.groupId = selected?.id || '';
			this.memberError = false;
			this.renderMemberFilter();
			this.syncLocation();
		}
		syncLocation() {
			try {
				const url = new URL( location.href );
				url.searchParams.set( 'game', this.game.id );
				url.searchParams.set( 'records', this.variant.id );
				url.searchParams.set( 'scope', this.scope );
				if ( this.level ) {
					url.searchParams.set( 'level', this.level );
				} else {
					url.searchParams.delete( 'level' );
				}
				if ( this.scope === 'members' && this.groupId ) {
					url.searchParams.set( 'group_id', this.groupId );
				} else {
					url.searchParams.delete( 'group_id' );
				}
				history.replaceState( null, '', url );
			} catch {}
		}
		chooseGame( id ) {
			const game = this.games.find( ( g ) => g.id === id );
			if ( ! game || game === this.game ) {
				return;
			}
			this.game = game;
			this.variant = game.variants[ 0 ];
			this.level = this.variant.levels[ 0 ]?.id || '';
			if ( this.scope !== 'members' ) {
				this.scope = 'overall';
			}
			this.renderGames();
			this.renderFilters();
			this.load();
		}
		change( e ) {
			if ( e.target.matches( '[data-er-member-group]' ) ) {
				if (
					! this.memberGroups.some(
						( group ) => group.id === e.target.value
					)
				) {
					return;
				}
				this.groupId = e.target.value;
				this.selectedGroup = null;
				this.syncLocation();
				this.load();
				return;
			}
			if ( e.target.matches( '[data-er-game-select]' ) ) {
				this.chooseGame( e.target.value );
			}
			if ( e.target.matches( '[data-er-variant]' ) ) {
				this.variant = this.game.variants.find(
					( v ) => v.id === e.target.value
				);
				this.level = this.variant.levels[ 0 ]?.id || '';
				if ( this.scope !== 'members' ) {
					this.scope = 'overall';
				}
				this.renderFilters();
				this.load();
			}
			if ( e.target.matches( '[data-er-level]' ) ) {
				this.level = e.target.value;
				this.renderFilters();
				this.load();
			}
		}
		async click( e ) {
			const game = e.target.closest( '[data-er-game]' );
			if ( game ) {
				this.chooseGame( game.dataset.erGame );
				return;
			}
			const scope = e.target.closest( '[data-er-scope]' );
			if ( scope && ! scope.disabled ) {
				this.scope = scope.dataset.erScope;
				this.renderFilters();
				this.load();
				return;
			}
			const action = e.target.closest( '[data-er-action]' );
			if ( ! action || action.disabled ) {
				return;
			}
			if ( action.dataset.erAction === 'member-groups' ) {
				this.groupId = '';
				this.selectedGroup = null;
				return this.load();
			}
			if ( action.dataset.erAction === 'refresh' ) {
				return this.load();
			}
			if ( action.dataset.erAction === 'archive' ) {
				return this.archive( action );
			}
		}
		async load() {
			const ticket = ++this.request;
			let key = this.rankingKey();
			this.abort?.abort();
			this.abort = new AbortController();
			this.field( 'status' ).textContent = '기록 조회 중';
			this.memberLoading = this.scope === 'members';
			this.memberError = false;
			this.renderMemberFilter();
			this.root.querySelector( '[data-er-action=refresh]' ).disabled =
				true;
			this.field( 'table-title' ).textContent = scopes[ this.scope ];
			if ( this.key !== key || this.scope === 'members' ) {
				this.key = key;
				this.leaders = [];
				this.paintMetrics( null );
				this.field( 'highlights' ).hidden = true;
			}
			let pager = window.EduGamesRankPager.request( this.board, key, () =>
				this.load()
			);
			if ( this.scope === 'members' ) {
				this.board
					.querySelector( 'table' )
					?.setAttribute( 'hidden', '' );
			}
			try {
				let data;
				if ( this.scope === 'members' ) {
					const query = new URLSearchParams( {
						game: this.game.id,
						variant: this.variant.id,
						level: this.level,
						group_id: this.groupId,
						page: pager.page,
						perPage: pager.perPage,
					} );
					data = await this.api(
						( this.config.groupMembersPath ||
							'/leaderboards/group-members' ) +
							'?' +
							query,
						undefined,
						this.abort.signal
					);
				} else if (
					this.scope === 'groups' ||
					this.variant.id === 'arcade'
				) {
					const query = new URLSearchParams( {
						game: this.game.id,
						variant: this.variant.id,
						level: this.level,
						page: pager.page,
						perPage: pager.perPage,
						overview: 1,
					} );
					const path =
						this.scope === 'groups'
							? '/leaderboards/groups'
							: '/leaderboards/game/' + this.game.id;
					data = await this.api(
						path + '?' + query,
						undefined,
						this.abort.signal
					);
				} else {
					data = await this.api(
						this.variant.api,
						{
							level: this.level,
							...( this.variant.id === 'verified-arcade'
								? {
										difficulty: this.level,
									}
								: {} ),
							page: pager.page,
							perPage: pager.perPage,
							overview: true,
							...( this.variant.version
								? {
										version: this.variant.version,
									}
								: {} ),
							...( this.variant.lineEnding
								? {
										lineEnding: this.variant.lineEnding,
									}
								: {} ),
						},
						this.abort.signal
					);
				}
				if ( ticket !== this.request ) {
					return;
				}
				if ( this.scope === 'members' ) {
					this.adoptMembers( data );
					const canonicalKey = this.rankingKey();
					if ( key !== canonicalKey ) {
						key = canonicalKey;
						pager = window.EduGamesRankPager.request(
							this.board,
							key,
							() => this.load()
						);
						this.key = key;
					}
					data = { ...data, leaderboard: data.standings || [] };
				}
				if (
					! window.EduGamesRankPager.accept(
						this.board,
						key,
						data,
						pager.ticket
					)
				) {
					return;
				}
				const teams = this.scope === 'groups',
					rows = teams
						? data.standings || []
						: data.leaderboard || [];
				if (
					this.scope === 'members' &&
					Array.isArray( data.overview?.top )
				) {
					this.leaders = data.overview.top.slice( 0, 3 );
				} else if ( pager.page === 1 || data.pagination?.page === 1 ) {
					this.leaders = rows.slice( 0, 3 );
				}
				this.paintMetrics( data );
				this.paintLeaders( teams );
				this.paintTable( rows, teams );
				this.paintTypingLabels( data );
				window.EduGamesRankPager.mount(
					this.board,
					key,
					'[data-rank-row]',
					teams ? '그룹' : '명'
				);
				this.field( 'status' ).textContent =
					`전체 ${ number( data.pagination?.total ?? rows.length ) }${ teams ? '그룹' : '명' }`;
				if ( this.scope === 'members' ) {
					this.field( 'status' ).textContent =
						`기록 보유 학생 ${ number( data.pagination?.total ?? rows.length ) }명`;
				}
				this.paintHistory( data.history );
			} catch ( error ) {
				if ( ticket !== this.request || error.name === 'AbortError' ) {
					return;
				}
				if ( this.scope === 'members' ) {
					this.leaders = [];
					this.paintMetrics( null );
					this.field( 'highlights' ).hidden = true;
					this.memberError = true;
					if ( [ 400, 403 ].includes( error.status ) ) {
						this.memberGroups = [];
						this.selectedGroup = null;
						this.groupId = '';
						this.syncLocation();
					}
					window.EduGamesRankPager.accept(
						this.board,
						key,
						{
							leaderboard: [],
							pagination: {
								page: 1,
								perPage: pager.perPage,
								total: 0,
								totalPages: 1,
							},
						},
						pager.ticket
					);
					this.board.innerHTML = `<div class="er-empty"><strong>${ h( error.message ) }</strong><button type="button" class="ojp-button ojp-button--plain" data-er-action="member-groups">내 그룹 다시 조회</button></div>`;
				}
				window.EduGamesRankPager.fail( this.board, pager.ticket );
				this.field( 'status' ).textContent = error.message;
			} finally {
				if ( ticket === this.request ) {
					this.memberLoading = false;
					this.renderMemberFilter();
					this.root.querySelector(
						'[data-er-action=refresh]'
					).disabled = false;
				}
			}
		}
		paintMetrics( data ) {
			const teams = this.scope === 'groups',
				overview = data?.overview,
				rows = teams ? data?.standings : data?.leaderboard;
			const mine =
				overview?.personal ||
				( this.scope === 'members' ? data?.mine : null ) ||
				( rows || [] ).find(
					( r ) =>
						r.isMe ||
						( Number( r.userId ) > 0 &&
							Number( r.userId ) ===
								Number( this.config.userId ) )
				);
			const top =
				overview?.topScore ??
				( () => {
					if ( this.leaders[ 0 ] ) {
						if ( teams ) {
							return this.leaders[ 0 ].averageScore;
						}
						return this.leaders[ 0 ].score;
					}
					return null;
				} )();
			this.field( 'count-label' ).textContent = teams
				? '참여 그룹'
				: '참여자';
			if ( this.scope === 'members' ) {
				this.field( 'count-label' ).textContent = '기록 보유 학생';
			}
			this.field( 'count' ).textContent = data
				? number( data.pagination?.total ?? rows?.length ?? 0 ) +
					( teams ? '그룹' : '명' )
				: '-';
			this.field( 'count-note' ).textContent = ( () => {
				if ( teams ) {
					return '전체 그룹';
				}
				return this.scope === 'members'
					? '선택 그룹의 완료 기록 기준'
					: '전체 참여자';
			} )();
			this.field( 'top-label' ).textContent = teams
				? '최고 평균'
				: '최고 점수';
			this.field( 'top' ).textContent =
				top === null ? '-' : this.score( top );
			this.field( 'top-note' ).textContent = ( () => {
				if ( teams ) {
					return '참여 학생 최고점의 평균';
				}
				if ( this.variant.id === 'play' ) {
					return '오늘의 도전';
				}
				return this.variant.title;
			} )();
			this.field( 'mine-label' ).textContent = teams
				? '내 그룹'
				: '내 순위';
			this.field( 'mine' ).textContent = ( () => {
				if ( teams ) {
					return data?.mine?.groupName || '–';
				}
				if ( mine?.rank ) {
					return number( mine.rank ) + '위';
				}
				return '-';
			} )();
			this.field( 'mine-note' ).textContent = ( () => {
				if ( teams ) {
					return data?.mine
						? number( data.mine.rank ) + '위'
						: '순위에 오른 내 그룹 없음';
				}
				if ( mine ) {
					return `내 최고 ${ number( mine.score ) }점`;
				}
				if ( data ) {
					return '아직 기록 없음';
				}
				return '기록 조회 중';
			} )();
		}
		paintTypingLabels( data ) {
			if ( ! this.variant.id.startsWith( 'typing-v' ) ) {
				return;
			}
			this.field( 'top-label' ).textContent = '최고 유효 CPM';
			if ( this.scope === 'groups' ) {
				this.field( 'top-label' ).textContent = '최고 평균 CPM';
				this.board
					.querySelector( 'th.er-numeric' )
					?.replaceChildren( '평균 유효 CPM' );
				this.root
					.querySelectorAll(
						'.er-leader div>span>small,td.er-numeric>small'
					)
					.forEach( ( el ) => ( el.textContent = 'CPM' ) );
				return;
			}
			const mine =
				data.overview?.personal ||
				( this.scope === 'members' ? data.mine : null );
			this.field( 'mine-note' ).textContent = mine
				? `내 최고 ${ this.score( mine.score ) } 유효 CPM`
				: '기준을 충족한 기록 없음';
			this.field( 'leaders' )
				.querySelectorAll( '.er-leader div>span>small' )
				.forEach( ( el ) => ( el.textContent = '유효 CPM' ) );
			const header = this.board.querySelector( 'th.er-numeric' );
			if ( header ) {
				header.textContent = '유효 코드 CPM';
			}
			this.board
				.querySelectorAll( 'td.er-numeric>small' )
				.forEach( ( el ) => ( el.textContent = 'CPM' ) );
		}
		identity( row, teams = false ) {
			let name = teams
				? row.groupName
				: row.playerName || row.name || '도전자';
			const me = teams
				? row.isMine
				: Boolean(
						row.isMe ||
						( Number( row.userId ) > 0 &&
							Number( row.userId ) ===
								Number( this.config.userId ) )
					);
			if ( me && name === '나' ) {
				name = this.config.userName || name;
			}
			return {
				name,
				me,
				groupAlias:
					teams && row.nameVisibility === 'private'
						? String( row.groupAlias || '' )
						: '',
			};
		}
		groupLabel( name, alias ) {
			return (
				h( name ) +
				( alias
					? `<small class="er-group-alias">비교 식별자 ${ h( alias ) }</small>`
					: '' )
			);
		}
		avatar( name, tone ) {
			return `<span class="er-avatar" data-tone="${ tone }" aria-hidden="true">${ h(
				Array.from( name || '도전자' )
					.slice( 0, 1 )
					.join( '' )
			) }</span>`;
		}
		paintLeaders( teams ) {
			this.field( 'highlights' ).hidden = ! this.leaders.length;
			this.field( 'leaders' ).innerHTML = this.leaders
				.map( ( r, i ) => {
					const { name, me, groupAlias } = this.identity( r, teams );
					return `<article class="er-leader" data-place="${ Number( r.rank ) || i + 1 }"><span class="er-place">${ Number( r.rank ) || i + 1 }</span>${ this.avatar( name, [ 'amber', 'blue', 'mint' ][ i ] ) }<div><strong>${ this.groupLabel( name, groupAlias ) }${ me ? '<small class="er-me">나</small>' : '' }</strong><span>${ this.score( teams ? r.averageScore : r.score ) }<small>점</small></span></div></article>`;
				} )
				.join( '' );
		}
		paintTable( rows, teams ) {
			if ( ! rows.length ) {
				if ( this.scope === 'members' ) {
					this.board.innerHTML = this.selectedGroup
						? `<div class="er-empty"><strong>${ h( this.selectedGroup.name ) }의 첫 기록을 기다리고 있어요.</strong><a class="ojp-action-link" href="${ h( this.game.url ) }">게임 도전하기</a></div>`
						: '<div class="er-empty"><strong>소속·담당 그룹이 없습니다.</strong><p>그룹에 참여한 뒤 다시 확인하세요.</p></div>';
					return;
				}
				this.board.innerHTML =
					'<div class="er-empty">' +
					this.icon( 'trophy' ) +
					'<strong>첫 번째 기록을 기다리고 있어요.</strong><a href="' +
					h( this.game.url ) +
					'">게임 도전하기 ' +
					this.icon( 'arrow-right' ) +
					'</a></div>';
				return;
			}
			const details =
					[
						'arcade',
						'typing-v2',
						'typing-v3',
						'typing-v3-space',
						'verified-arcade',
					].includes( this.variant.id ) && ! teams,
				moderated = rows.some( ( r ) => r.deleteUrl );
			this.board.innerHTML = `<table class="er-table ${ details ? 'has-details' : '' }"><caption>${ h( this.game.title ) } · ${ h( scopes[ this.scope ] ) }</caption><thead><tr><th scope="col">순위</th><th scope="col">${ teams ? '그룹' : '플레이어' }</th><th scope="col" class="er-numeric">${ teams ? '평균 점수' : '최고 점수' }</th>${ ( () => {
				if ( teams ) {
					return '<th scope="col" class="er-detail">참여 인원</th>';
				}
				if ( details ) {
					return '<th scope="col" class="er-detail">정확도</th><th scope="col" class="er-duration">플레이 시간</th>';
				}
				return '';
			} )() }${ moderated ? '<th scope="col" class="er-moderation-cell"><span class="er-sr">기록 관리</span></th>' : '' }</tr></thead><tbody>${ rows
				.map( ( r ) => {
					const { name, me, groupAlias } = this.identity( r, teams ),
						rank = Number( r.rank ) || 0,
						score = teams ? r.averageScore : r.score;
					return `<tr data-rank-row class="${ me ? 'is-me' : '' }"><td><strong class="er-rank ${ rank <= 3 ? 'er-rank-top' : '' }">${ rank || '-' }</strong></td><td><div class="er-player">${ this.avatar(
						name,
						( () => {
							if ( me ) {
								return 'blue';
							}
							if ( rank % 3 === 0 ) {
								return 'coral';
							}
							if ( rank % 2 ) {
								return 'mint';
							}
							return 'blue';
						} )()
					) }<span>${ this.groupLabel( name, groupAlias ) }${ me ? '<small class="er-me">나</small>' : '' }</span></div></td><td class="er-numeric"><b>${ this.score( score || 0 ) }</b><small>점</small></td>${ ( () => {
						if ( teams ) {
							return `<td class="er-detail">${ number( r.memberCount || 0 ) }명</td>`;
						}
						if ( details ) {
							return `<td class="er-detail">${ Number.isFinite( Number( r.accuracy ) ) ? number( r.accuracy ) + '%' : '-' }</td><td class="er-duration">${ r.durationSeconds === undefined ? '-' : number( r.durationSeconds ) + '초' }</td>`;
						}
						return '';
					} )() }${ moderated ? '<td class="er-moderation-cell"></td>' : '' }</tr>`;
				} )
				.join( '' ) }</tbody></table>`;
		}
		paintHistory( rows ) {
			const field = this.field( 'history' );
			field.hidden = ! rows?.length;
			if ( ! rows?.length ) {
				return;
			}
			field.innerHTML = `<details><summary>내 평가 기록 · ${ rows.length }회</summary><div class="er-history-list">${ rows
				.map(
					( r ) =>
						`<div><span>${ h( r.started_at || '' ) }</span><span>${ h(
							{
								assessment: '평가',
								practice: '연습',
								guided: '안내 연습',
							}[ r.mode ] || r.mode
						) }</span><strong>${ r.completed_at ? '완료' : '진행 중' }</strong></div>`
				)
				.join( '' ) }</div></details>`;
		}
		async archive( button ) {
			const field = this.field( 'archive-results' ),
				key = this.key;
			if ( button.dataset.loaded === key ) {
				field.hidden = ! field.hidden;
				button.setAttribute(
					'aria-expanded',
					String( ! field.hidden )
				);
				return;
			}
			button.disabled = true;
			try {
				const data = await this.api( this.variant.archive, {} );
				if ( key !== this.key ) {
					return;
				}
				field.hidden = false;
				field.innerHTML =
					( data.records || [] )
						.map(
							( r ) =>
								`<div><span>${ h( r.version ) }</span><span>${ h( r.level ) }</span><strong>${ number( r.score ) }점</strong></div>`
						)
						.join( '' ) || '<p>이전 시즌 기록이 없습니다.</p>';
				button.dataset.loaded = key;
				button.setAttribute( 'aria-expanded', 'true' );
			} catch ( error ) {
				this.field( 'status' ).textContent = error.message;
			} finally {
				button.disabled = false;
			}
		}
	}
	const init = () =>
		document
			.querySelectorAll( '[data-rankings-page]' )
			.forEach( ( root ) => {
				if ( ! root.__RankingPage ) {
					new RankingPage( root );
				}
			} );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
