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
	const icons = new URL( '../shell/icons.svg', document.currentScript.src )
		.href;
	const items = {
		shuffle: [ '순서 교란', 3 ],
		erase: [ '숫자 지우개', 4 ],
		key: [ '만능열쇠', 5 ],
		shield: [ '방어막', 2 ],
		wrench: [ '복구 렌치', 2 ],
	};
	const itemIds = Object.keys( items );
	window.EduVaultTeamBoard = class {
		constructor( team ) {
			this.t = team;
			this.target = '';
			this.shop = 'shuffle';
			this.host = null;
			this.board = null;
			team.root.addEventListener( 'click', ( e ) => {
				const b = e.target.closest( '[data-vt-item],[data-vt-buy]' );
				if ( ! b || b.disabled ) {
					return;
				}
				this.act(
					b.hasAttribute( 'data-vt-buy' )
						? this.shop
						: b.dataset.vtItem,
					b.hasAttribute( 'data-vt-buy' )
				);
			} );
			team.root.addEventListener( 'change', ( e ) => {
				if ( e.target.matches( '[data-vt-target]' ) ) {
					this.target = e.target.value;
				}
				if ( e.target.matches( '[data-vt-shop]' ) ) {
					this.shop = e.target.value;
					this.syncItems();
				}
			} );
			team.root.addEventListener( 'keydown', ( e ) => this.keydown( e ) );
			this.timer = setInterval( () => {
				if ( ! team.root.isConnected ) {
					clearInterval( this.timer );
					return;
				}
				const r = team.room;
				if (
					r?.status === 'playing' &&
					r.board?.active !== null &&
					r.board?.active !== undefined &&
					! team.pending
				) {
					team.command( {
						type: 'touch',
						vault: r.board.active,
					} );
				}
			}, 8000 );
		}
		template() {
			return '<section class="vt-workspace"><div data-bt-board></div><details class="vt-inventory" open><summary>동전·아이템 <span data-vt-coins></span></summary><div class="vt-items" data-vt-items></div><div class="ea-key-hints"><span><kbd>Alt+1~5</kbd> 사용</span><span><kbd>Alt+Shift+1~5</kbd> 구매</span></div><div class="vt-targets"><label>공격 대상 <kbd>Alt+T</kbd><select data-vt-target aria-keyshortcuts="Alt+t Alt+Shift+t" title="다음 대상 Alt+T · 이전 대상 Alt+Shift+T"></select></label><details class="vt-shop"><summary>아이템 상점</summary><div><select data-vt-shop aria-label="구매 아이템"></select><button type="button" data-vt-buy>구매</button></div></details></div></details></section><p class="bt-board-status" data-bt-board-status role="status" aria-live="polite"></p>';
		}
		configure() {
			const form = this.t.app.querySelector( '[data-bt-form=create]' );
			if ( ! form || form.querySelector( '[name=vaultFormat]' ) ) {
				return;
			}
			form.querySelector( '.bt-options' ).insertAdjacentHTML(
				'afterbegin',
				'<label>게임판<select name="vaultFormat"><option value="shared">팀 공유 판</option><option value="race">개인 판 레이스</option></select></label><label>대결 규칙<select name="itemMode"><option value="items">아이템전 · 공격과 방어</option><option value="speed">스피드전 · 아이템 없음</option></select></label>'
			);
			const capacity = form.querySelector( '[name=capacity]' ),
				one = new Option( '1', 1 );
			one.disabled = true;
			capacity.prepend( one );
			form.querySelector( '[name=vaultFormat]' ).addEventListener(
				'change',
				( e ) => {
					const race = e.target.value === 'race';
					one.disabled = ! race;
					if ( race ) {
						capacity.value = '1';
					} else if ( capacity.value === '1' ) {
						capacity.value = '2';
					}
					const assignment =
						form.querySelector( '[name=assignment]' );
					if ( race && assignment ) {
						assignment.value = 'auto';
					}
				}
			);
		}
		sync() {
			const t = this.t,
				r = t.room,
				b = r?.board,
				host = t.app.querySelector( '[data-bt-board]' );
			if ( ! host || ! b ) {
				return;
			}
			this.inventory =
				t.app.querySelector( '.vt-inventory' ) || this.inventory;
			if ( this.inventory ) {
				this.inventory.hidden = r.config.itemMode === 'speed';
			}
			if ( host !== this.host ) {
				this.board?.destroy();
				this.host = host;
				this.board = new window.EduVaultBoard( host, {
					team: true,
					me: r.me,
					icons,
					codebook: r.codebook,
					keyboardRoot: t.root,
					busy: () => t.pending > 0,
					command: ( move ) =>
						t.command(
							move.type === 'close'
								? {
										...move,
										type: 'release-vault',
									}
								: move
						),
					offset: () => t.offset,
					readOnly: () => ! this.playable(),
					afterRender: ( node ) => {
						if ( this.inventory ) {
							node.querySelector( '.ea-codebook' ).append(
								this.inventory
							);
						}
						this.syncItems();
					},
				} );
			}
			const focused = t.root.contains(
					document.documentElement.ownerDocument.activeElement
				)
					? document.documentElement.ownerDocument.activeElement
					: null,
				inventoryFocus = focused?.closest( '.vt-inventory,.vt-shop' );
			this.board.update( {
				...b,
				status: r.status,
			} );
			if ( this.inventory && ! this.inventory.isConnected ) {
				host.querySelector( '.ea-codebook' ).append( this.inventory );
			}
			this.syncItems();
			if ( inventoryFocus ) {
				if ( focused.isConnected && ! focused.disabled ) {
					focused.focus( {
						preventScroll: true,
					} );
				} else if ( this.playable() ) {
					if ( ( b.active ?? null ) !== null ) {
						this.board.focusProblem();
					} else {
						this.board.focusSafe();
					}
				}
			}
			const level = t.app.querySelector( '[data-bt-level]' );
			if ( level ) {
				level.textContent = `${ b.stageCorrect }/${ b.pairs }`;
				level.previousElementSibling.textContent = '금고';
			}
			const combo = t.app.querySelector( '[data-bt-combo]' );
			if ( combo ) {
				combo.textContent = b.coins;
				combo.previousElementSibling.textContent = '동전';
			}
			this.paintStatus();
		}
		syncItems() {
			const t = this.t,
				r = t.room,
				b = r?.board,
				area = t.app.querySelector( '[data-vt-items]' );
			if ( ! area || ! b ) {
				return;
			}
			const readonly = ! this.playable() || r.config.itemMode === 'speed';
			t.app.querySelector( '[data-vt-coins]' ).textContent =
				`동전 ${ b.coins }${ b.shield ? ' · 방어막 ON' : '' }`;
			const target = t.app.querySelector( '[data-vt-target]' ),
				targets = r.targets || [];
			if (
				! targets.some(
					( x ) => `${ x.team }:${ x.vault }` === this.target
				)
			) {
				this.target = targets[ 0 ]
					? `${ targets[ 0 ].team }:${ targets[ 0 ].vault }`
					: '';
			}
			const signature = JSON.stringify( targets );
			if ( target.dataset.targets !== signature ) {
				target.innerHTML = targets
					.map(
						( x ) =>
							`<option value="${ x.team }:${ x.vault }">${ h( r.teams.find( ( tLocal ) => tLocal.team === x.team )?.name || x.team + '팀' ) } · ${ x.vault + 1 }번 금고</option>`
					)
					.join( '' );
				target.dataset.targets = signature;
			}
			target.value = this.target;
			target.disabled = readonly || ! targets.length;
			if ( ! area.children.length ) {
				area.innerHTML = Object.entries( items )
					.map(
						( [ id, [ label ] ], i ) =>
							`<button type="button" data-vt-item="${ id }" aria-keyshortcuts="Alt+${ i + 1 }" title="${ ( () => {
								if ( id === 'key' ) {
									return '기본 금고 즉시 열기 · 50점';
								}
								if ( id === 'wrench' ) {
									return '우리 금고의 공격만 해제';
								}
								if ( id === 'shield' ) {
									return '다음 공격 1회 차단';
								}
								if ( id === 'shuffle' ) {
									return '상대 미작업 금고의 패킷 순서 교란';
								}
								return '상대 미작업 금고의 숫자 가리기';
							} )() } · 사용 Alt+${ i + 1 } · 구매 Alt+Shift+${ i + 1 }"><span>${ h( label ) }</span><b></b><kbd>${ i + 1 }</kbd></button>`
					)
					.join( '' );
			}
			area.querySelectorAll( '[data-vt-item]' ).forEach( ( button ) => {
				const id = button.dataset.vtItem;
				button.disabled =
					readonly ||
					! b.items[ id ] ||
					( [ 'shuffle', 'erase' ].includes( id ) && ! this.target );
				button.querySelector( 'b' ).textContent = b.items[ id ];
			} );
			const shop = t.app.querySelector( '[data-vt-shop]' );
			shop.closest( '.vt-shop' ).hidden = r.config.itemMode === 'speed';
			if ( ! shop.children.length ) {
				shop.innerHTML = Object.entries( items )
					.map(
						( [ id, [ label, cost ] ], i ) =>
							`<option value="${ id }">${ label } · ${ cost }동전 · Alt+Shift+${ i + 1 }</option>`
					)
					.join( '' );
			}
			shop.value = this.shop;
			shop.disabled = readonly;
			t.app.querySelector( '[data-vt-buy]' ).disabled =
				readonly || b.coins < items[ this.shop ][ 1 ];
			this.paintRace();
		}
		paintRace() {
			const t = this.t,
				r = t.room;
			if ( ! r?.board ) {
				return;
			}
			const speed = r.config.itemMode === 'speed',
				race = r.config.vaultFormat === 'race',
				b = r.board;
			if ( speed ) {
				const field = t.app.querySelector( '[data-bt-combo]' );
				if ( field ) {
					field.previousElementSibling.textContent = '완성률';
					field.textContent =
						Math.round( ( b.stageCorrect / b.pairs ) * 100 ) + '%';
				}
			}
			if ( ! race ) {
				return;
			}
			const label =
				r.teams.find( ( x ) => x.team === r.watchTeam )?.name || '내';
			t.app.querySelector( '[data-bt-room-label]' ).textContent =
				`${ label }의 개인 판 · ${ speed ? '스피드전' : '아이템전' } · ${ r.code }`;
			t.app.querySelector( '[data-bt-board-title]' ).textContent =
				label + '의 개인 금고';
			const mine = r.teams.find( ( x ) => x.team === r.myTeam );
			t.app.querySelector( '[data-bt-team-rank]' ).textContent = mine
				? `${ 1 + r.teams.filter( ( x ) => x.opened > mine.opened ).length }위 / ${ r.teams.length }명`
				: '';
			t.app.querySelector( '[data-bt-scores]' ).innerHTML = r.teams
				.map(
					( x ) =>
						`<div class="${ x.team === r.myTeam ? 'is-mine' : '' }"><strong>${ h( x.name ) }</strong><b>${ x.opened } / ${ x.pairs }</b><span>${ x.score }점</span></div>`
				)
				.join( '' );
			t.app
				.querySelectorAll( '[data-bt-watch] option' )
				.forEach( ( option ) => {
					option.textContent =
						r.teams.find(
							( x ) => x.team === Number( option.value )
						)?.name || option.textContent;
				} );
		}
		playable() {
			const r = this.t.room;
			return (
				r?.status === 'playing' &&
				!! r.myTeam &&
				r.myTeam === r.watchTeam &&
				r.serverNow >= r.startedAt
			);
		}
		act( item, buy = false ) {
			if ( ! this.playable() || this.t.pending || ! items[ item ] ) {
				return;
			}
			if ( this.t.room.config.itemMode === 'speed' ) {
				this.t.say(
					'스피드전 · 아이템 없이 완주 시간으로 대결합니다.'
				);
				return;
			}
			const b = this.t.room.board,
				[ label, cost ] = items[ item ];
			if ( buy ) {
				if ( b.coins < cost ) {
					this.t.say(
						`${ label } 구매에 ${ cost }동전이 필요합니다.`,
						true
					);
					return;
				}
				return this.t.command( {
					type: 'buy',
					item,
				} );
			}
			if ( ! b.items[ item ] ) {
				this.t.say(
					`${ label } 없음 · Alt+Shift+${ itemIds.indexOf( item ) + 1 }로 구매`,
					true
				);
				return;
			}
			if ( [ 'shuffle', 'erase' ].includes( item ) && ! this.target ) {
				this.t.say( '공격할 수 있는 상대 금고가 없습니다.', true );
				return;
			}
			const [ targetTeam, targetVault ] = this.target
				.split( ':' )
				.map( Number );
			return this.t.command( {
				type: 'item',
				item,
				targetTeam,
				targetVault,
			} );
		}
		keydown( e ) {
			if (
				e.defaultPrevented ||
				e.isComposing ||
				e.keyCode === 229 ||
				! e.altKey ||
				e.ctrlKey ||
				e.metaKey ||
				e.getModifierState?.( 'AltGraph' ) ||
				e.target.closest( 'dialog:not(.eg-focus-dialog),[popover]' ) ||
				! this.playable()
			) {
				return;
			}
			const digit = /^(?:Digit|Numpad)([1-5])$/.exec( e.code ),
				target = e.code === 'KeyT';
			if ( ! digit && ! target ) {
				return;
			}
			e.preventDefault();
			e.stopPropagation();
			if ( e.repeat || this.t.pending ) {
				return;
			}
			if ( digit ) {
				this.act( itemIds[ Number( digit[ 1 ] ) - 1 ], e.shiftKey );
				return;
			}
			const targets = this.t.room.targets || [];
			if ( ! targets.length ) {
				this.t.say( '공격할 수 있는 상대 금고가 없습니다.', true );
				return;
			}
			const current = targets.findIndex(
					( x ) => `${ x.team }:${ x.vault }` === this.target
				),
				next =
					targets[
						( current + ( e.shiftKey ? -1 : 1 ) + targets.length ) %
							targets.length
					];
			this.target = `${ next.team }:${ next.vault }`;
			this.syncItems();
			this.t.say(
				`공격 대상 · ${ next.team }팀 ${ next.vault + 1 }번 금고`
			);
		}
		paintStatus() {
			this.paintRace();
			const t = this.t,
				field = t.app.querySelector( '[data-bt-board-status]' );
			if ( ! field ) {
				return;
			}
			field.textContent =
				t.notice?.text || t.room?.board?.event?.text || '';
			field.classList.toggle( 'bt-error', !! t.notice?.error );
		}
	};
} )();
