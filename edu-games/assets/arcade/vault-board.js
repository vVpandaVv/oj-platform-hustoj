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
	window.EduVaultBoard = class {
		constructor( host, options ) {
			this.host = host;
			this.options = options;
			this.selected = 0;
			this.packetSelected = 0;
			this.drafts = new Map();
			this.picked = null;
			this.view = null;
			this.key = '';
			this.wasReadonly = true;
			host.addEventListener( 'click', ( e ) => this.click( e ) );
			host.addEventListener( 'input', ( e ) => {
				const id = this.view?.active;
				if ( id === null || id === undefined ) {
					return;
				}
				const d = this.drafts.get( id ) || {
					answer: '',
					code: '',
				};
				if ( e.target.matches( '[data-vault-answer]' ) ) {
					d.answer = e.target.value;
				}
				if ( e.target.matches( '[data-vault-code]' ) ) {
					d.code = e.target.value;
				}
				this.drafts.set( id, d );
			} );
			host.addEventListener( 'focusin', ( e ) => {
				if ( e.target.matches( '[data-vault-id]' ) ) {
					this.select( Number( e.target.dataset.vaultId ) );
				}
				if ( e.target.matches( '[data-vault-packet]' ) ) {
					this.packetSelected = Number(
						e.target.dataset.vaultPacket
					);
				}
			} );
			this.keyboardRoot = options.keyboardRoot || host;
			this.onKey = ( e ) => {
				if ( host.isConnected ) {
					this.keydown( e );
				}
			};
			this.keyboardRoot.addEventListener( 'keydown', this.onKey );
			this.onResize = () => {
				if ( host.isConnected ) {
					this.update( this.view, true );
				}
			};
			window.addEventListener( 'resize', this.onResize );
			this.mountAvatar();
		}
		icon( n ) {
			return `<svg aria-hidden="true"><use href="${ h( this.options.icons ) }#${ n }"></use></svg>`;
		}
		destroy() {
			this.keyboardRoot.removeEventListener( 'keydown', this.onKey );
			window.removeEventListener( 'resize', this.onResize );
			this.avatarButton?.remove();
			this.avatarMenu?.remove();
		}
		avatarIcon() {
			return `<svg aria-hidden="true" viewBox="0 0 32 40"><use href="${ h( new URL( '../arcade/vault-avatars.svg', new URL( this.options.icons, location.href ) ).href ) }#${ this.avatar }"></use></svg>`;
		}
		mountAvatar() {
			this.avatar = 'lumi';
			this.avatarKey = 'edu-games-vault-avatar:' + this.options.me;
			try {
				const saved = localStorage.getItem( this.avatarKey );
				if ( [ 'lumi', 'leaf', 'sun', 'ruby' ].includes( saved ) ) {
					this.avatar = saved;
				}
			} catch {}
			const tools = this.keyboardRoot.querySelector( '.eg-tools' );
			if ( ! tools ) {
				return;
			}
			const names = {
					lumi: '루미',
					leaf: '리프',
					sun: '써니',
					ruby: '루비',
				},
				menu = document.createElement( 'div' );
			menu.className = 'ea-avatar-menu';
			menu.id = 'vault-avatar-' + Math.random().toString( 36 ).slice( 2 );
			menu.setAttribute( 'popover', 'auto' );
			menu.setAttribute( 'aria-label', '내 캐릭터 선택' );
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'eg-tool-button ea-avatar-button';
			button.title = '내 캐릭터 선택';
			button.setAttribute( 'aria-label', '내 캐릭터 선택' );
			button.setAttribute( 'popovertarget', menu.id );
			button.innerHTML = this.avatarIcon();
			const current = this.avatar;
			menu.innerHTML = Object.entries( names )
				.map( ( [ id, name ] ) => {
					this.avatar = id;
					return `<button type="button" data-avatar="${ id }" title="${ name }" aria-label="${ name }" aria-pressed="${ id === current }">${ this.avatarIcon() }<span>${ name }</span></button>`;
				} )
				.join( '' );
			this.avatar = current;
			menu.addEventListener( 'click', ( e ) => {
				const picked = e.target.closest( '[data-avatar]' );
				if ( ! picked ) {
					return;
				}
				this.avatar = picked.dataset.avatar;
				try {
					localStorage.setItem( this.avatarKey, this.avatar );
				} catch {}
				button.innerHTML = this.avatarIcon();
				menu.querySelectorAll( '[data-avatar]' ).forEach( ( b ) =>
					b.setAttribute(
						'aria-pressed',
						String( b.dataset.avatar === this.avatar )
					)
				);
				this.marker?.remove();
				this.marker = null;
				this.mark();
				menu.hidePopover();
				if ( ( this.view?.active ?? null ) !== null ) {
					this.focusProblem();
				} else {
					this.focusSafe();
				}
			} );
			menu.addEventListener( 'toggle', () => {
				if ( menu.matches( ':popover-open' ) ) {
					const r = button.getBoundingClientRect();
					menu.style.top =
						Math.min( innerHeight - 90, r.bottom + 8 ) + 'px';
					menu.style.left =
						Math.max(
							8,
							Math.min( innerWidth - 250, r.right - 240 )
						) + 'px';
				}
			} );
			tools.prepend( button );
			this.keyboardRoot.append( menu );
			this.avatarButton = button;
			this.avatarMenu = menu;
		}
		mark() {
			const safe = this.host.querySelector(
				`[data-vault-id="${ this.selected }"]`
			);
			if ( ! safe || safe.disabled ) {
				return;
			}
			if ( ! this.marker ) {
				this.marker = document.createElement( 'span' );
				this.marker.className = 'ea-player-marker';
				this.marker.setAttribute(
					'aria-label',
					'내 캐릭터 · 선택한 금고'
				);
				this.marker.innerHTML = this.avatarIcon() + '<small>나</small>';
			}
			safe.append( this.marker );
		}
		cols() {
			if ( matchMedia( '(max-width:640px)' ).matches ) {
				return 4;
			}
			if ( this.view?.vaults.length > 24 ) {
				return 8;
			}
			return 6;
		}
		readonly() {
			return (
				!! this.options.readOnly?.() ||
				! [ 'playing', 'ready' ].includes( this.view?.status )
			);
		}
		update( v, force = false ) {
			if ( ! v ) {
				return;
			}
			const previous = this.view,
				closed =
					( previous?.active ?? null ) !== null &&
					( v.active ?? null ) === null;
			this.view = v;
			const becamePlayable = this.wasReadonly && ! this.readonly();
			this.wasReadonly = this.readonly();
			this.selected = Math.min(
				this.selected,
				Math.max( 0, v.vaults.length - 1 )
			);
			if ( ! this.available( this.selected ) ) {
				const next = v.vaults.findIndex(
					( x, i ) => i >= this.selected && this.available( i )
				);
				this.selected =
					next < 0
						? Math.max(
								0,
								v.vaults.findIndex( ( x, i ) =>
									this.available( i )
								)
							)
						: next;
			}
			if ( closed || previous?.active !== v.active ) {
				this.picked = null;
				this.packetSelected = 0;
			}
			const key = JSON.stringify( {
				vaults: v.vaults,
				active: v.active,
				problem: v.problem && {
					...v.problem,
					bonus: undefined,
				},
				status: v.status,
				readonly: this.readonly(),
			} );
			if (
				key === this.key &&
				! force &&
				this.host.querySelector( '[data-vault-grid]' )
			) {
				this.tick();
				return;
			}
			this.key = key;
			const focused = this.host.contains(
					document.documentElement.ownerDocument.activeElement
				)
					? document.documentElement.ownerDocument.activeElement
					: null,
				field = ( () => {
					if ( focused?.hasAttribute( 'data-vault-answer' ) ) {
						return 'answer';
					}
					if ( focused?.hasAttribute( 'data-vault-code' ) ) {
						return 'code';
					}
					return null;
				} )(),
				caret = focused?.selectionStart,
				packet = focused?.dataset.vaultPacket,
				action = focused?.dataset.vaultAction,
				external =
					document.documentElement.ownerDocument.activeElement !==
						document.body && ! focused;
			const active = v.active !== null && v.active !== undefined,
				p = v.problem,
				draft = this.drafts.get( v.active ) || {
					answer: '',
					code: '',
				},
				page = Math.floor( this.selected / 12 ),
				mobile = this.cols() === 4,
				me = this.options.me;
			this.host.classList.toggle( 'is-solving', active );
			this.host.classList.add( 'ea-vault-workspace' );
			this.host.style.setProperty( '--ea-cols', this.cols() );
			this.host.style.setProperty(
				'--ea-grid-ratio',
				this.cols() /
					Math.ceil(
						( mobile
							? Math.min( 12, v.vaults.length )
							: v.vaults.length ) / this.cols()
					)
			);
			const book = this.options.codebook || {};
			const bookGroup = ( title, symbols ) =>
				`<section class="ea-book-group"><h4>${ title }</h4><div class="ea-book-grid">${ symbols.map( ( c ) => `<span aria-label="${ c === ' ' ? '공백' : c }, 코드 ${ h( book[ c ] ) }"><em>${ c === ' ' ? '공백' : c }</em><b>${ h( book[ c ] ) }</b></span>` ).join( '' ) }</div></section>`;
			const reference = `<aside class="ea-codebook"><details ${ active || ! mobile ? 'open' : '' }><summary>문자 코드표</summary><div class="ea-book-groups">${ bookGroup( '알파벳 A–Z', [ ...'ABCDEFGHIJKLMNOPQRSTUVWXYZ' ] ) }${ bookGroup( '숫자 문자 0–9', [ ...'0123456789' ] ) }${ bookGroup( '공백', [ ' ' ] ) }</div></details></aside>`;
			let consoleHTML = '';
			if ( active && p ) {
				const locked = p.masked || p.shuffled,
					owner = v.vaults.find( ( x ) => x.id === v.active ),
					subtitle = ( () => {
						if ( p.mode === 'encode' ) {
							return '문자 → 코드';
						}
						if ( p.mode === 'rebuild' ) {
							return '코드 복원 → 원문';
						}
						return '코드 → 원문';
					} )();
				consoleHTML = `<section class="ea-vault-console"><header><strong>${ v.active + 1 }번 금고 · ${ subtitle }</strong><button type="button" data-vault-action="close" aria-label="작업 닫기" aria-keyshortcuts="Escape" title="작업 닫기 · Esc">${ this.icon( 'x' ) }</button></header><div class="ea-lock-stage"><span class="ea-console-door"><span class="ea-dial"></span></span><strong>기본 ${ p.baseScore }점 ${ this.options.team ? '· 동전 ' + ( p.tier + 1 ) + '개' : '+ 시간 보너스 <b data-vault-bonus>' + p.bonus + '</b>점' }</strong></div><div class="ea-packets">${ p.packets.map( ( item, i ) => `<${ p.shuffled ? 'button type="button"' : 'span' } class="ea-packet ${ this.picked === i ? 'is-picked' : '' }" ${ p.shuffled ? `data-vault-packet="${ i }" tabindex="${ i === this.packetSelected ? 0 : -1 }" aria-pressed="${ this.picked === i }" aria-label="${ i + 1 }번째 코드 ${ h( item.value ) }, 원래 자리 ${ item.position + 1 }번"` : '' }><small>${ item.position + 1 }번</small><b>${ h( item.value ) }</b></${ p.shuffled ? 'button' : 'span' }>` ).join( '' ) }</div>${ p.shuffled ? '<small>원래 자리 번호로 패킷 순서를 복구</small>' : '' }${ p.masked ? `<div class="ea-repair"><label>백업 문자 <b>${ h( p.backup.symbol ) }</b> → 코드<input data-vault-code inputmode="numeric" maxlength="2" value="${ h( draft.code ) }" aria-label="복구할 숫자 코드"></label><button type="button" data-vault-action="repair">복구</button></div>` : '' }<div class="ea-answer"><input data-vault-answer value="${ h( draft.answer ) }" ${ locked ? 'disabled' : '' } autocomplete="off" spellcheck="false" aria-label="${ p.mode === 'encode' ? '변환한 숫자 코드' : '해독한 원문' }" placeholder="${ p.mode === 'encode' ? '예: 01 00 27' : '원문 입력' }"><button type="button" data-vault-action="answer" class="ea-primary" ${ locked ? 'disabled' : '' }>금고 열기 ${ this.icon( 'arrow-right' ) }</button></div>${ owner?.owner && owner.owner !== me ? '<small>다른 팀원이 작업 중입니다.</small>' : '' }</section>`;
			}
			this.host.innerHTML = `<div class="ea-vault-main"><div class="ea-vault-grid" data-vault-grid aria-label="금고 ${ v.vaults.length }개">${ v.vaults
				.map(
					( x, i ) =>
						`<button type="button" class="ea-safe ${ this.selected === i ? 'is-selected' : '' } ${ x.opened ? 'is-open' : '' }" data-vault-id="${ x.id }" data-tier="${ x.tier }" tabindex="${ this.selected === i ? 0 : -1 }" ${ mobile && Math.floor( i / 12 ) !== page ? 'hidden' : '' } ${ x.opened || ( x.owner && x.owner !== me ) ? 'disabled' : '' } aria-label="${ x.id + 1 }번 ${ ( () => {
							if ( x.tier === 1 ) {
								return '기본';
							}
							if ( x.tier === 2 ) {
								return '강화';
							}
							return '복구';
						} )() } 금고, ${ ( () => {
							if ( x.opened ) {
								return '열림';
							}
							if ( x.owner ) {
								return '작업 중';
							}
							return '잠김';
						} )() }"><span class="ea-safe-loot">+${ x.points || x.tier * 100 }</span><span class="ea-safe-door"><span class="ea-safe-head"><b>${ String( x.id + 1 ).padStart( 2, '0' ) }</b><small>${ ( () => {
							if ( x.tier === 1 ) {
								return '기본';
							}
							if ( x.tier === 2 ) {
								return '강화';
							}
							return '복구';
						} )() }</small></span><span class="ea-dial"></span><small class="ea-safe-caption">${ ( () => {
							if ( x.opened ) {
								return '획득 완료';
							}
							if ( x.owner ) {
								return '담당 중';
							}
							if ( x.effect ) {
								return '복구 필요';
							}
							return x.tier * 100 + '점';
						} )() }</small></span></button>`
				)
				.join(
					''
				) }</div><div class="ea-vault-pages"><button type="button" data-vault-page="-1" ${ page === 0 ? 'disabled' : '' } aria-label="이전 구역">${ this.icon( 'arrow-left' ) }</button><span>${ page * 12 + 1 }–${ Math.min( v.vaults.length, ( page + 1 ) * 12 ) } / ${ v.vaults.length }</span><button type="button" data-vault-page="1" ${ ( page + 1 ) * 12 >= v.vaults.length ? 'disabled' : '' } aria-label="다음 구역">${ this.icon( 'arrow-right' ) }</button></div>${ consoleHTML }<div class="ea-key-hints" aria-label="키보드 조작"><span><kbd>↑↓←→</kbd> ${ p?.shuffled ? '코드 조각' : '금고' } 선택</span><span><kbd>Enter</kbd> ${ ( () => {
				if ( p?.shuffled ) {
					return '두 조각 교환';
				}
				if ( active ) {
					return '제출';
				}
				return '열기';
			} )() }</span><span><kbd>Esc</kbd> ${ this.picked !== null ? '선택 취소' : '돌아가기' }</span><span><kbd>Alt+G</kbd> 게임판</span></div></div>${ reference }`;
			if ( this.readonly() ) {
				this.host
					.querySelectorAll(
						'input,[data-vault-id],[data-vault-action],[data-vault-packet]'
					)
					.forEach( ( input ) => {
						input.disabled = true;
					} );
			}
			this.marker = null;
			this.mark();
			this.options.afterRender?.( this.host );
			for ( const safe of v.vaults ) {
				if (
					safe.opened &&
					previous?.vaults.find( ( x ) => x.id === safe.id )
						?.opened === false
				) {
					this.host
						.querySelector( `[data-vault-id="${ safe.id }"]` )
						?.classList.add( 'just-opened' );
				}
			}
			const keyboardRoot = this.options.keyboardRoot || this.host,
				startFocus =
					becamePlayable &&
					! document.documentElement.ownerDocument.activeElement.closest(
						'dialog:not(.eg-focus-dialog),[popover]'
					) &&
					( keyboardRoot.contains(
						document.documentElement.ownerDocument.activeElement
					) ||
						keyboardRoot
							.closest( '.eg-focus-dialog' )
							?.querySelector( '.eg-focus-toolbar' )
							?.contains(
								document.documentElement.ownerDocument
									.activeElement
							) );
			if ( ( ! external || startFocus ) && ! this.readonly() ) {
				if (
					closed ||
					( ! active && focused?.matches( '[data-vault-id]' ) )
				) {
					this.focusSafe();
				} else if ( field ) {
					const input = this.host.querySelector(
						field === 'answer'
							? '[data-vault-answer]'
							: '[data-vault-code]'
					);
					if ( input && ! input.disabled ) {
						input.focus( {
							preventScroll: true,
						} );
						if ( caret !== null ) {
							input.setSelectionRange( caret, caret );
						}
					} else {
						this.focusProblem();
					}
				} else if ( packet !== undefined && p?.shuffled ) {
					this.host
						.querySelector(
							`[data-vault-packet="${ this.packetSelected }"]`
						)
						?.focus( {
							preventScroll: true,
						} );
				} else if (
					action &&
					! ( previous?.problem?.shuffled && ! p?.shuffled )
				) {
					this.host
						.querySelector( `[data-vault-action="${ action }"]` )
						?.focus( {
							preventScroll: true,
						} );
				} else if ( active ) {
					this.focusProblem();
				} else if (
					! previous ||
					previous.status !== v.status ||
					becamePlayable
				) {
					this.focusSafe();
				}
			}
			this.tick();
		}
		tick() {
			const p = this.view?.problem,
				field = this.host.querySelector( '[data-vault-bonus]' );
			if ( ! p || ! field || this.options.team ) {
				return;
			}
			const now = Date.now() + ( this.options.offset?.() || 0 ),
				ref = {
					1: 20000,
					2: 35000,
					3: 50000,
				}[ p.tier ];
			field.textContent = Math.round(
				( p.baseScore * ref ) /
					( ref + Math.max( 0, now - p.startedAt ) + p.penaltyMs )
			);
		}
		available( i ) {
			const x = this.view?.vaults[ i ];
			return (
				!! x &&
				! x.opened &&
				( ! x.owner || x.owner === this.options.me )
			);
		}
		select( i ) {
			this.selected = i;
			this.host.querySelectorAll( '[data-vault-id]' ).forEach( ( b ) => {
				const selected = Number( b.dataset.vaultId ) === i;
				b.classList.toggle( 'is-selected', selected );
				b.tabIndex = selected ? 0 : -1;
			} );
			this.mark();
		}
		focusSafe() {
			this.host
				.querySelector(
					`[data-vault-id="${ this.selected }"]:not(:disabled)`
				)
				?.focus( {
					preventScroll: true,
				} );
		}
		focusProblem() {
			const p = this.view?.problem;
			this.host
				.querySelector(
					( () => {
						if ( p?.masked ) {
							return '[data-vault-code]';
						}
						if ( p?.shuffled ) {
							return `[data-vault-packet="${ this.packetSelected }"]`;
						}
						return '[data-vault-answer]';
					} )()
				)
				?.focus( {
					preventScroll: true,
				} );
		}
		async send( move ) {
			if ( this.readonly() || this.sending || this.options.busy?.() ) {
				return;
			}
			this.sending = true;
			try {
				await this.options.command( move );
			} finally {
				this.sending = false;
			}
		}
		click( e ) {
			const button = e.target.closest( 'button' );
			if ( ! button || button.disabled ) {
				return;
			}
			if ( button.dataset.vaultId !== undefined ) {
				this.selected = Number( button.dataset.vaultId );
				this.picked = null;
				this.send( {
					type: 'open',
					vault: this.selected,
				} );
				return;
			}
			if ( button.dataset.vaultPage ) {
				this.selected = Math.max(
					0,
					Math.min(
						this.view.vaults.length - 1,
						Math.floor( this.selected / 12 ) * 12 +
							Number( button.dataset.vaultPage ) * 12
					)
				);
				this.update( this.view, true );
				return;
			}
			if ( button.dataset.vaultPacket !== undefined ) {
				const i = Number( button.dataset.vaultPacket );
				this.packetSelected = i;
				if ( this.picked === null ) {
					this.picked = i;
					this.update( this.view, true );
				} else if ( this.picked === i ) {
					this.picked = null;
					this.update( this.view, true );
				} else {
					const first = this.picked;
					this.picked = null;
					this.send( {
						type: 'swap',
						vault: this.view.active,
						first,
						second: i,
					} );
				}
				return;
			}
			const type = button.dataset.vaultAction;
			if ( type ) {
				const draft = this.drafts.get( this.view.active ) || {
					answer: '',
					code: '',
				};
				this.send( {
					type,
					vault: this.view.active,
					...( () => {
						if ( type === 'answer' ) {
							return {
								answer: draft.answer,
							};
						}
						if ( type === 'repair' ) {
							return {
								code: draft.code,
							};
						}
						return {};
					} )(),
				} );
			}
		}
		keydown( e ) {
			if (
				e.defaultPrevented ||
				e.isComposing ||
				e.keyCode === 229 ||
				e.ctrlKey ||
				e.metaKey ||
				! this.view ||
				this.readonly() ||
				e.target.closest( 'dialog:not(.eg-focus-dialog),[popover]' )
			) {
				return;
			}
			if ( e.altKey ) {
				if (
					e.code === 'KeyG' &&
					! e.getModifierState?.( 'AltGraph' )
				) {
					e.preventDefault();
					if ( ( this.view.active ?? null ) !== null ) {
						this.focusProblem();
					} else {
						this.focusSafe();
					}
				}
				return;
			}
			const active = ( this.view.active ?? null ) !== null;
			if ( e.key === 'Escape' && active ) {
				e.preventDefault();
				e.stopPropagation();
				if ( e.repeat ) {
					return;
				}
				if ( this.picked !== null ) {
					this.picked = null;
					this.update( this.view, true );
				} else {
					this.send( {
						type: 'close',
					} );
				}
				return;
			}
			if (
				e.target.matches(
					'input,textarea,select,[contenteditable="true"]'
				)
			) {
				if (
					e.key === 'Enter' &&
					e.target.matches( '[data-vault-answer],[data-vault-code]' )
				) {
					e.preventDefault();
					if ( ! e.repeat ) {
						this.host
							.querySelector(
								e.target.matches( '[data-vault-code]' )
									? '[data-vault-action=repair]'
									: '[data-vault-action=answer]'
							)
							?.click();
					}
				}
				return;
			}
			if ( active ) {
				if ( ! e.target.matches( '[data-vault-packet]' ) ) {
					return;
				}
				const buttons = [
						...this.host.querySelectorAll( '[data-vault-packet]' ),
					],
					current = Number( e.target.dataset.vaultPacket );
				let next = current;
				if ( e.key === 'ArrowLeft' ) {
					next--;
				} else if ( e.key === 'ArrowRight' ) {
					next++;
				} else if ( e.key === 'Home' ) {
					next = 0;
				} else if ( e.key === 'End' ) {
					next = buttons.length - 1;
				} else if ( e.key === 'ArrowUp' || e.key === 'ArrowDown' ) {
					const rect = e.target.getBoundingClientRect(),
						down = e.key === 'ArrowDown';
					const candidates = buttons
						.map( ( b, i ) => ( {
							i,
							r: b.getBoundingClientRect(),
						} ) )
						.filter( ( x ) =>
							down
								? x.r.top > rect.top + 2
								: x.r.top < rect.top - 2
						);
					candidates.sort(
						( a, b ) =>
							Math.abs( a.r.top - rect.top ) -
								Math.abs( b.r.top - rect.top ) ||
							Math.abs( a.r.left - rect.left ) -
								Math.abs( b.r.left - rect.left )
					);
					next = candidates[ 0 ]?.i ?? current;
				} else if ( e.key === 'Enter' || e.key === ' ' ) {
					e.preventDefault();
					if ( ! e.repeat ) {
						e.target.click();
					}
					return;
				} else {
					return;
				}
				e.preventDefault();
				this.packetSelected = Math.max(
					0,
					Math.min( buttons.length - 1, next )
				);
				buttons.forEach(
					( b, i ) =>
						( b.tabIndex = i === this.packetSelected ? 0 : -1 )
				);
				buttons[ this.packetSelected ]?.focus( {
					preventScroll: true,
				} );
				return;
			}
			const moves = {
				ArrowLeft: -1,
				ArrowRight: 1,
				ArrowUp: -this.cols(),
				ArrowDown: this.cols(),
			};
			if ( ! moves[ e.key ] ) {
				if (
					e.repeat &&
					e.key === 'Enter' &&
					e.target.matches( '[data-vault-id]' )
				) {
					e.preventDefault();
				}
				return;
			}
			e.preventDefault();
			let next = this.selected + moves[ e.key ];
			while (
				next >= 0 &&
				next < this.view.vaults.length &&
				! this.available( next )
			) {
				next += moves[ e.key ];
			}
			if ( next < 0 || next >= this.view.vaults.length ) {
				return;
			}
			const page = Math.floor( this.selected / 12 );
			this.selected = next;
			if ( this.cols() === 4 && page !== Math.floor( next / 12 ) ) {
				this.update( this.view, true );
			} else {
				this.select( next );
			}
			this.focusSafe();
		}
	};
} )();
