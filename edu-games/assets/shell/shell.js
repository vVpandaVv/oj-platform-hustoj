( () => {
	'use strict';

	const icons = new URL( 'icons.svg', document.currentScript.src ).href;
	function gameHelp( help ) {
		const node = document.createElement( 'section' );
		node.className = 'eg-help';
		node.dataset.gameHelpVersion = help.version;
		const title = document.createElement( 'h3' );
		title.textContent = help.title;
		const goal = document.createElement( 'p' );
		goal.className = 'eg-help-goal';
		goal.textContent = help.goal;
		const tabs = document.createElement( 'div' );
		tabs.className = 'eg-help-tabs';
		tabs.setAttribute( 'role', 'tablist' );
		tabs.setAttribute( 'aria-label', '도움말 구획' );
		const panels = document.createElement( 'div' ),
			prefix = 'eg-help-' + ++panelSerial;
		const list = ( items, ordered = false ) => {
			const element = document.createElement( ordered ? 'ol' : 'ul' );
			for ( const text of items ) {
				const li = document.createElement( 'li' );
				li.textContent = text;
				element.append( li );
			}
			return element;
		};
		const section = ( label, element ) => {
			const heading = document.createElement( 'h4' );
			heading.textContent = label;
			const wrapper = document.createElement( 'section' );
			wrapper.append( heading, element );
			return wrapper;
		};
		const views = [
			[
				'진행',
				() => {
					const body = document.createElement( 'div' );
					body.append( list( help.steps, true ) );
					const concept = document.createElement( 'details' ),
						summary = document.createElement( 'summary' ),
						text = document.createElement( 'p' );
					summary.textContent = '학습 개념';
					text.textContent = help.concept;
					concept.append( summary, text );
					body.append( concept );
					return body;
				},
			],
			[
				'조작',
				() => {
					const dl = document.createElement( 'dl' );
					dl.className = 'eg-help-controls';
					for ( const item of help.controls ) {
						const dt = document.createElement( 'dt' ),
							dd = document.createElement( 'dd' ),
							key = document.createElement( 'kbd' );
						key.textContent = item.keys;
						dt.append( key );
						dd.textContent = item.action;
						dl.append( dt, dd );
					}
					return dl;
				},
			],
			[
				'점수·종료',
				() => {
					const body = document.createElement( 'div' );
					body.append(
						section( '득점과 기록', list( help.scoring ) ),
						section( '종료 조건', list( help.ending ) )
					);
					return body;
				},
			],
			[
				'자주 묻는 질문',
				() => {
					const body = document.createElement( 'div' );
					for ( const tip of help.tips ) {
						const detail = document.createElement( 'details' ),
							summary = document.createElement( 'summary' ),
							answer = document.createElement( 'p' );
						summary.textContent = tip.question;
						answer.textContent = tip.answer;
						detail.append( summary, answer );
						body.append( detail );
					}
					return body;
				},
			],
		];
		const buttons = [],
			bodies = [];
		const choose = ( index, focus = false ) => {
			buttons.forEach( ( button, i ) => {
				button.setAttribute( 'aria-selected', String( i === index ) );
				button.tabIndex = i === index ? 0 : -1;
				bodies[ i ].hidden = i !== index;
			} );
			if ( focus ) {
				buttons[ index ].focus( {
					preventScroll: true,
				} );
			}
		};
		views.forEach( ( [ name, build ], index ) => {
			const button = document.createElement( 'button' ),
				body = build();
			button.type = 'button';
			button.id = prefix + '-tab-' + index;
			button.textContent = name;
			button.setAttribute( 'role', 'tab' );
			button.setAttribute( 'aria-controls', prefix + '-body-' + index );
			body.id = prefix + '-body-' + index;
			body.setAttribute( 'role', 'tabpanel' );
			body.setAttribute( 'aria-labelledby', button.id );
			body.tabIndex = 0;
			button.onclick = () => choose( index );
			button.onkeydown = ( event ) => {
				const move = {
					ArrowRight: 1,
					ArrowLeft: -1,
					Home: -index,
					End: views.length - 1 - index,
				}[ event.key ];
				if ( move === undefined ) {
					return;
				}
				event.preventDefault();
				choose( ( index + move + views.length ) % views.length, true );
			};
			buttons.push( button );
			bodies.push( body );
			tabs.append( button );
			panels.append( body );
		} );
		const note = document.createElement( 'p' );
		note.className = 'eg-help-notice';
		note.textContent = help.notice;
		node.append( title, goal, tabs, panels, note );
		choose( 0 );
		return node;
	}
	function themeCharts( root ) {
		const canvases = root.querySelectorAll(
			'[data-rescue-chart],[data-visual-chart],[data-allocation-chart]'
		);
		if ( ! canvases.length ) {
			return;
		}
		const style = getComputedStyle( root ),
			ink = style.getPropertyValue( '--eg-ink' ).trim(),
			line = style.getPropertyValue( '--eg-line' ).trim();
		canvases.forEach( ( canvas ) => {
			const chart = window.Chart?.getChart( canvas ),
				key = ink + line;
			if ( ! chart || chart.__egTheme === key ) {
				return;
			}
			chart.__egTheme = key;
			chart.options.color = ink;
			Object.values( chart.options.scales || {} ).forEach( ( scale ) => {
				scale.ticks.color = ink;
				scale.title.color = ink;
				scale.grid.color = line;
				scale.border.color = line;
			} );
			chart.update( 'none' );
		} );
	}
	function mount( root ) {
		if ( root.dataset.shellReady ) {
			return;
		}
		root.dataset.shellReady = 'true';
		const config = JSON.parse( root.dataset.config || '{}' );
		if ( config.reportOnly ) {
			return;
		}
		if (
			config.help?.chatContext &&
			! root.closest( '[data-ojp-chat-context]' )
		) {
			root.dataset.ojpChatContext = JSON.stringify(
				config.help.chatContext
			);
		}
		const shell = root.querySelector( '[class$="-shell"]' ) || root;
		const header = shell.querySelector( '[class$="-topbar"],.ep-heading' );
		if ( ! header ) {
			return;
		}
		header.classList.add( 'eg-game-header', 'ojp-workspace__header' );
		header.dataset.ojpWorkbar = '';
		const embedded = root.closest( '[data-eg-hub-return]' );
		const destination = embedded?.dataset.egHubReturn || config.hubUrl;
		if ( destination ) {
			const back = document.createElement( 'a' );
			back.className = 'ojp-icon-button ojp-button--plain eg-game-back';
			back.href = destination;
			back.title = '게임 허브로 돌아가기';
			back.setAttribute( 'aria-label', back.title );
			back.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#arrow-left"></use></svg><span>게임 허브</span>`;
			header.prepend( back );
			embedded
				?.querySelector( ':scope > .eg-game-page-header' )
				?.remove();
		}
		const labels = {
			'device-matching': '장치 카드 매칭',
			'image-data': '이미지 데이터',
			'keyword-rain': '키워드 레인',
		};
		if ( labels[ config.gameId ] && ! config.channel ) {
			header.querySelector( 'h2' ).textContent = labels[ config.gameId ];
		}
		const panels = createPanels( root, shell, header );
		// Move existing nodes, never clone: the game retains its fields and event handlers.
		function fold( node, title, kind ) {
			if ( ! node ) {
				return;
			}
			panels.add( node, title, kind );
		}
		const ranks = shell.querySelector(
			'.oj-binary-rank-panel,.oj-code-rank-panel,.oj-typing-rank-panel,.oj-device-side [data-field=leaderboard],.oj-rain-side [data-field=leaderboard]'
		);
		fold(
			ranks?.matches( '[data-field=leaderboard]' )
				? ranks.closest( 'section' )
				: ranks,
			'순위와 기록',
			'records'
		);
		const oldHelp =
			shell.querySelector( '.oj-device-rule-card' ) ||
			shell.querySelector( '.oj-rain-rules' )?.closest( 'section' );
		if ( config.help ) {
			const guide = gameHelp( config.help );
			shell.append( guide );
			panels.add( guide, '게임 도움말', 'game-help', {
				always: true,
			} );
			oldHelp?.remove();
			shell.querySelector( 'details[data-shell-section=help]' )?.remove();
		} else {
			fold( oldHelp, '게임 도움말', 'help' );
		}
		const sidebar = shell.querySelector( '.oj-binary-sidebar' );
		if ( sidebar && ! sidebar.closest( '[data-game-workspace]' ) ) {
			shell.querySelector( '.oj-binary-layout' ).before( sidebar );
		}
		shell
			.querySelectorAll( '.oj-device-side,.oj-rain-side' )
			.forEach( ( side ) => {
				if ( ! side.children.length ) {
					side.remove();
				}
			} );
		const records = shell.querySelector( '[data-role=records]' );
		if ( ! records?.hasAttribute( 'data-eg-main-records' ) ) {
			fold( records, '내 기록과 순위', 'records' );
		}
		arcade( root, shell, header, config, fold );
		shell
			.querySelectorAll(
				'details[data-shell-section],.oj-device-credits,.oj-image-collection,[data-field=expected-output],.ep-settings'
			)
			.forEach( ( node ) => {
				if ( node.closest( 'dialog' ) ) {
					return;
				}
				const title =
					node.querySelector( 'summary' )?.textContent.trim() ||
					'추가 정보';
				fold(
					node,
					title,
					node.dataset.shellSection ||
						( node.matches( '.ep-settings' ) ? 'settings' : 'info' )
				);
			} );
		const classroom = shell.querySelector(
			'[data-typing-assignment-panel]'
		);
		if ( classroom ) {
			panels.classroom( classroom );
		}
		const arcadeRecords = shell.querySelector( '[data-ea-records]' );
		if ( arcadeRecords ) {
			panels.add( arcadeRecords, '순위와 내 기록', 'arcade-records', {
				always: true,
				onOpen: () => root.__Arcade?.showRecords( true ),
			} );
			const links = shell.querySelector( '.ea-record-links' );
			if ( links ) {
				const resume = links.querySelector( '[data-ea=resume]' );
				if ( resume ) {
					header.querySelector( '.eg-tools' ).append( resume );
				}
				panels.menu.append( links );
			}
		}
		viewport( root, header );
		if ( root.matches( '[data-code-typing]' ) ) {
			arrangeTypingTools( header, shell, panels.menu );
		}
	}
	function arrangeTypingTools( header, shell, menu ) {
		const trigger = header.querySelector(
			'[popovertarget="' + menu.id + '"]'
		);
		trigger.title = '타이핑 도구';
		trigger.setAttribute( 'aria-label', trigger.title );
		trigger.setAttribute( 'aria-controls', menu.id );
		menu.setAttribute( 'aria-label', trigger.title );
		const title = document.createElement( 'strong' );
		const current = header.querySelector( 'h2' );
		const syncTitle = () => {
			title.textContent = current.textContent;
		};
		menu.prepend( title );
		syncTitle();
		new MutationObserver( syncTitle ).observe( current, {
			subtree: true,
			childList: true,
			characterData: true,
		} );
		for ( const button of header.querySelectorAll(
			'.eg-tool-icon,[data-action=reset],.eg-focus-button'
		) ) {
			if ( button.closest( '.eg-tool-menu' ) ) {
				continue;
			}
			button.classList.remove( 'eg-tool-icon', 'eg-icon-command' );
			button.classList.add(
				'ojp-button',
				'ojp-button--plain',
				'eg-tool-button'
			);
			if ( ! button.querySelector( 'span' ) ) {
				const label = document.createElement( 'span' );
				label.textContent =
					button.getAttribute( 'aria-label' ) || button.title;
				button.append( label );
			}
			menu.append( button );
		}
		const setting = shell.querySelector( '.oj-typing-line-ending-select' );
		if ( setting ) {
			menu.append( setting );
		}
		menu.addEventListener(
			'click',
			( event ) => {
				if (
					event.target.closest(
						'[data-action=reset],.eg-focus-button'
					) &&
					menu.matches( ':popover-open' )
				) {
					menu.hidePopover();
					trigger.focus( {
						preventScroll: true,
					} );
				}
			},
			true
		);
	}
	let panelSerial = 0;
	function createPanels( root, shell, header ) {
		const tools = document.createElement( 'div' );
		tools.className = 'eg-tools';
		const actions = header.querySelector( '[class$="-actions"],nav' );
		if ( actions ) {
			tools.append( actions );
		}
		const menu = document.createElement( 'nav' );
		menu.className = 'ojp-popover-menu eg-tool-menu';
		menu.id = 'eg-menu-' + ++panelSerial;
		menu.setAttribute( 'popover', 'auto' );
		menu.setAttribute( 'aria-label', '추가 기능' );
		const more = document.createElement( 'button' );
		more.type = 'button';
		more.className = 'ojp-icon-button ojp-button--plain eg-tool-button';
		more.title = '추가 기능';
		more.setAttribute( 'aria-label', more.title );
		more.setAttribute( 'popovertarget', menu.id );
		more.setAttribute( 'aria-expanded', 'false' );
		more.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#ellipsis"></use></svg>`;
		tools.append( more, menu );
		header.append( tools );
		const syncMenu = () => {
			more.hidden = ! Array.from(
				menu.querySelectorAll( 'button,a' )
			).some( ( item ) => ! item.hidden );
		};
		new MutationObserver( syncMenu ).observe( menu, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'hidden' ],
		} );
		syncMenu();
		menu.addEventListener( 'toggle', () => {
			more.setAttribute(
				'aria-expanded',
				String( menu.matches( ':popover-open' ) )
			);
			if ( menu.matches( ':popover-open' ) ) {
				const r = more.getBoundingClientRect();
				menu.style.left =
					Math.max( 8, Math.min( r.right - 240, innerWidth - 248 ) ) +
					'px';
				menu.style.top =
					Math.max(
						8,
						Math.min(
							r.bottom + 8,
							innerHeight - menu.offsetHeight - 8
						)
					) + 'px';
			}
		} );
		const entries = new Map();
		let active = null;
		function close() {
			if ( ! active ) {
				return;
			}
			const item = active;
			active = null;
			item.dialog.close();
			document.documentElement.style.overflow = item.overflow;
			item.button.setAttribute( 'aria-expanded', 'false' );
			if ( item.button.isConnected && ! item.button.hidden ) {
				( root.matches( '[data-code-typing]' ) &&
				menu.contains( item.button )
					? more
					: item.button
				).focus( {
					preventScroll: true,
				} );
			}
		}
		function open( kind, load = true ) {
			const item = entries.get( kind );
			if ( ! item || item.button.hidden ) {
				return;
			}
			close();
			menu.hidePopover?.();
			item.overflow = document.documentElement.style.overflow;
			document.documentElement.style.overflow = 'hidden';
			active = item;
			// The original game loop may close these details after a challenge starts.
			if ( item.node.matches( 'details' ) ) {
				item.node.open = true;
			}
			item.dialog.showModal();
			item.button.setAttribute( 'aria-expanded', 'true' );
			if ( load ) {
				item.onOpen?.();
			}
			item.dialog.querySelector( '[data-eg-panel-close]' ).focus( {
				preventScroll: true,
			} );
		}
		function add( node, title, kind, options = {} ) {
			if ( ! node || node.closest( '.eg-panel-dialog' ) ) {
				return;
			}
			kind = entries.has( kind ) ? kind + '-' + entries.size : kind;
			const marker = document.createComment( 'panel-' + kind );
			node.before( marker );
			const dialog = document.createElement( 'dialog' );
			dialog.className = 'eg-panel-dialog';
			dialog.setAttribute( 'aria-label', title );
			dialog.dataset.egPanel = kind;
			const bar = document.createElement( 'header' );
			bar.className = 'eg-panel-head';
			const label = document.createElement( 'h2' );
			label.textContent = title;
			const exit = document.createElement( 'button' );
			exit.type = 'button';
			exit.className = 'ojp-icon-button ojp-button--plain eg-tool-button';
			exit.dataset.egPanelClose = '';
			exit.title = '닫기';
			exit.setAttribute( 'aria-label', exit.title );
			exit.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#x"></use></svg>`;
			const body = document.createElement( 'div' );
			body.className = 'eg-panel-body';
			node.dataset.egPanelSource = kind;
			if ( node.matches( 'details' ) ) {
				node.open = true;
			}
			body.append( node );
			bar.append( label, exit );
			dialog.append( bar, body );
			( options.container || root ).append( dialog );
			const button = options.button || document.createElement( 'button' );
			button.type = 'button';
			button.classList.add(
				'ojp-button',
				'ojp-button--plain',
				'eg-tool-button'
			);
			button.title = title;
			button.setAttribute( 'aria-label', title );
			button.setAttribute( 'aria-haspopup', 'dialog' );
			button.setAttribute( 'aria-expanded', 'false' );
			button.dataset.egPanelOpen = kind;
			if ( options.button ) {
				button.removeAttribute( 'aria-label' );
			}
			if ( ! options.button ) {
				const symbol =
					{
						records: 'trophy',
						keyboard: 'list',
						stats: 'chart-no-axes-column',
						settings: 'settings',
						help: 'info',
						'game-help': 'info',
						goals: 'trophy',
						'arcade-records': 'trophy',
						'team-status': 'users',
					}[ kind ] || 'book-open';
				button.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#${ symbol }"></use></svg><span>${ title }</span>`;
				if (
					[
						'records',
						'settings',
						'arcade-records',
						'team-status',
						'game-help',
					].includes( kind )
				) {
					button.classList.add( 'eg-tool-icon' );
					tools.insertBefore( button, more );
				} else {
					menu.append( button );
				}
			}
			button.onclick = () => open( kind );
			exit.onclick = close;
			dialog.addEventListener( 'cancel', ( e ) => {
				e.preventDefault();
				close();
			} );
			dialog.addEventListener( 'click', ( e ) => {
				if ( e.target === dialog ) {
					close();
				}
			} );
			if ( kind === 'game-help' ) {
				dialog.addEventListener( 'keydown', ( event ) =>
					event.stopPropagation()
				);
			}
			const item = {
				node,
				dialog,
				button,
				body,
				marker,
				onOpen: options.onOpen,
			};
			entries.set( kind, item );
			const visible = () => {
				if ( ! options.always ) {
					button.hidden = node.hidden;
				}
			};
			visible();
			new MutationObserver( visible ).observe( node, {
				attributes: true,
				attributeFilter: [ 'hidden' ],
			} );
			return item;
		}
		function classroom( node ) {
			const button = root.querySelector(
				'[data-typing-assignment-toggle]'
			);
			if ( ! button ) {
				return;
			}
			const item = add( node, '그룹 검정', 'classroom', {
				button,
				always: true,
			} );
			tools.insertBefore( button, more );
			const sync = () => {
				const selected = root.hasAttribute(
					'data-typing-evaluation-selected'
				);
				if ( selected ) {
					if ( active === item ) {
						close();
					}
					if ( item.node.parentElement === item.body ) {
						item.marker.after( item.node );
					}
				} else if ( item.node.parentElement !== item.body ) {
					item.body.append( item.node );
				}
				button.hidden =
					selected ||
					root.hasAttribute( 'data-typing-verified-running' );
			};
			new MutationObserver( sync ).observe( root, {
				attributes: true,
				attributeFilter: [
					'data-typing-evaluation-selected',
					'data-typing-verified-running',
				],
			} );
			sync();
		}
		root.addEventListener(
			'click',
			( event ) => {
				if (
					event.target.closest(
						'[data-ea=ranking],[data-ea=records]'
					)
				) {
					open( 'arcade-records', false );
				}
				if (
					active &&
					event.target.closest(
						'[data-action=start],[data-command=new],[data-mode],[data-typing-evaluation],[data-typing-resume],[data-ea-token],[data-ea=close-records]'
					)
				) {
					close();
				}
			},
			true
		);
		function syncDynamic() {
			for ( const [ key, item ] of entries ) {
				if ( ! item.dialog.isConnected ) {
					if ( active === item ) {
						close();
					}
					item.button.remove();
					entries.delete( key );
				}
			}
			root.querySelectorAll( '.bt-team-summary,.vt-shop' ).forEach(
				( node ) => {
					if ( node.closest( '.eg-panel-dialog' ) ) {
						return;
					}
					const heading = node.querySelector( '.bt-board-heading' );
					if ( heading ) {
						node.before( heading );
					}
					const item = add(
						node,
						node.matches( '.bt-team-summary' )
							? '팀 현황'
							: '아이템 상점',
						node.matches( '.bt-team-summary' )
							? 'team-status'
							: 'shop',
						{
							container: node.parentElement,
						}
					);
					if ( node.matches( '.bt-team-summary' ) ) {
						const rank = document.createElement( 'b' );
						rank.dataset.egTeamRank = '';
						item.button.append( rank );
					}
				}
			);
			const rank =
					root.querySelector( '[data-bt-team-rank]' )?.textContent ||
					'',
				badge = tools.querySelector( '[data-eg-team-rank]' );
			if ( badge && badge.textContent !== rank ) {
				badge.textContent = rank;
			}
			if ( root.dataset.teamScreen === 'student' ) {
				root.querySelectorAll( '[data-bt-form=create]' ).forEach(
					( form ) => {
						if ( form.closest( '.eg-panel-dialog' ) ) {
							return;
						}
						const trigger = document.createElement( 'button' );
						trigger.type = 'button';
						trigger.className =
							'ojp-button ojp-button--primary bt-primary';
						trigger.textContent = '연습방 만들기';
						form.before( trigger );
						const first = document.createElement( 'fieldset' ),
							second = document.createElement( 'fieldset' );
						first.className = second.className = 'eg-create-step';
						first.innerHTML = '<legend>1 · 기본 정보</legend>';
						second.innerHTML = '<legend>2 · 경기 설정</legend>';
						second.hidden = true;
						for ( const name of [
							'title',
							'vaultFormat',
							'teams',
							'capacity',
							'participate',
						] ) {
							const field = form
								.querySelector( `[name=${ name }]` )
								?.closest( 'label' );
							if ( field ) {
								first.append( field );
							}
						}
						for ( const name of [
							'itemMode',
							'duration',
							'difficulty',
							'botPace',
						] ) {
							const field = form
								.querySelector( `[name=${ name }]` )
								?.closest( 'label' );
							if ( field ) {
								second.append( field );
							}
						}
						const submit = form.querySelector( '[type=submit]' );
						if ( submit ) {
							second.append( submit );
						}
						const next = document.createElement( 'button' ),
							back = document.createElement( 'button' );
						next.type = back.type = 'button';
						next.className =
							'ojp-button ojp-button--primary bt-primary';
						next.textContent = '다음: 경기 설정';
						back.textContent = '기본 정보';
						first.append( next );
						second.append( back );
						next.onclick = () => {
							const valid = Array.from(
								first.querySelectorAll( 'input,select' )
							).every( ( input ) => input.reportValidity() );
							if ( ! valid ) {
								return;
							}
							first.hidden = true;
							second.hidden = false;
							second.querySelector( 'select,input' )?.focus( {
								preventScroll: true,
							} );
						};
						back.onclick = () => {
							second.hidden = true;
							first.hidden = false;
							first.querySelector( 'input' )?.focus( {
								preventScroll: true,
							} );
						};
						form.addEventListener(
							'submit',
							( event ) => {
								if ( ! first.hidden ) {
									event.preventDefault();
									event.stopPropagation();
									next.click();
								}
							},
							true
						);
						form.replaceChildren( first, second );
						add( form, '연습방 만들기', 'team-create', {
							button: trigger,
							always: true,
							container: form.parentElement,
						} );
					}
				);
			}
		}
		const api = {
			add,
			open,
			close,
			classroom,
			menu,
			syncDynamic,
		};
		root.__GamePanels = api;
		return api;
	}
	function arcade( root, shell, header, config, fold ) {
		const games = {
			'binary-conversion': [
				'이진수 ↔ 십진수, 자리값으로 빠르게 변환',
				'정답 + 자리수·레벨·연속 보너스',
			],
			'device-matching': [
				'사진과 설명, 같은 장치의 짝 찾기',
				'짝 맞추기 + 연속 보너스 · 실수 감점',
			],
			'keyword-rain': [
				'바닥에 닿기 전에 단어 입력',
				'정확한 입력 + 길이·단계·콤보 보너스',
			],
			'code-typing': [
				'제시 코드를 정확하고 빠르게 입력',
				'검정: 유효 코드 CPM · 수정 전 오타도 정확도에 반영',
			],
			'image-data': [
				'픽셀과 색상 코드로 그림 완성',
				'복원 성공 → 내 도감에 수집 · 직접 만들기는 자유 작업',
			],
			'outlier-detection': [
				'모여 있는 값에서 멀리 떨어진 값만 검토함으로',
				'정확한 분리로 득점 · 놓침·과잉 선택 감점',
			],
			'missing-values': [
				'관측 근거에 맞는 도구로 빈칸 복원',
				'복원 오차와 근거 선택에 따라 판정',
			],
			'data-visualization': [
				'그래프를 읽고 임무에 맞게 출동·배정',
				'임무 성공 + 연속 보너스 · 실수 감점',
			],
			'data-extraction': [
				'주문에 맞게 관문과 출고 라벨 설정',
				'조건·라벨이 모두 맞는 출고로 득점',
			],
			'data-structure-lab': [
				'스택·큐의 출구를 이용해 주문 순서대로 배송',
				'배송·주문·급행 보너스 · 재배치 비용',
			],
			'ai-classifier-lab': [
				'경계선을 움직여 봉투와 상자 배송길 나누기',
				'새 물건의 분류 결과로 득점 · 오분류 감점',
			],
			'ai-model-lab': [
				'손글씨에 이름을 붙여 로봇의 기억 만들기',
				'확인 인식은 즉시 변화 · 최종 검정은 처음 보는 손글씨',
			],
		};
		const game = config.game || config.gameId,
			info = games[ game ];
		if ( ! info || config.channel ) {
			return;
		}
		root.classList.add( 'eg-arcade' );
		root.dataset.arcadeGame = game;
		const objective = document.createElement( 'div' );
		objective.className = 'eg-objective';
		const goal = document.createElement( 'strong' );
		goal.textContent = info[ 0 ];
		const help = document.createElement( 'details' );
		help.className = 'eg-score-help';
		const summary = document.createElement( 'summary' );
		summary.textContent = '득점 기준';
		const reward = document.createElement( 'p' );
		reward.textContent = info[ 1 ];
		help.append( summary, reward );
		objective.append( goal, help );
		header.after( objective );
		const receipt = document.createElement( 'output' );
		receipt.className = 'eg-action-receipt';
		receipt.dataset.empty = 'true';
		receipt.setAttribute( 'aria-live', 'polite' );
		receipt.setAttribute( 'aria-atomic', 'true' );
		objective.insertBefore( receipt, help );
		if (
			game === 'image-data' &&
			root.classList.contains( 'eg-layout-v2' )
		) {
			shell.querySelector( '.oj-image-stats' )?.append( objective );
		}
		root.addEventListener( 'edu-games:action', ( event ) => {
			const { delta, text, tone = 'success' } = event.detail || {};
			receipt.replaceChildren();
			if ( Number.isFinite( delta ) && delta !== 0 ) {
				const points = document.createElement( 'strong' );
				points.textContent =
					( delta > 0 ? '+' : '−' ) +
					Math.abs( delta ).toLocaleString() +
					'점';
				receipt.append( points );
			}
			const label = document.createElement( 'span' );
			label.textContent = text || '반영 완료';
			receipt.append( label );
			delete receipt.dataset.empty;
			receipt.dataset.tone = tone;
			if ( ! matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
				receipt
					.getAnimations()
					.forEach( ( animation ) => animation.cancel() );
				receipt.animate(
					[
						{
							transform: 'translateY(5px)',
							opacity: 0.3,
						},
						{
							transform: 'translateY(0)',
							opacity: 1,
						},
					],
					{
						duration: 180,
					}
				);
			}
		} );
		root.addEventListener(
			'click',
			( event ) => {
				if (
					event.target.closest(
						'[data-command=new],[data-action=start],[data-action=restart],[data-action=practice],[data-action=start-ranked],[data-mode],[data-begin]'
					)
				) {
					receipt.replaceChildren();
					receipt.dataset.empty = 'true';
				}
			},
			true
		);
		root.addEventListener( 'change', ( event ) => {
			if (
				event.target.matches(
					'[data-role=level],[data-field=language],[data-field=difficulty],[data-field=grid-size],[data-field=sample]'
				)
			) {
				receipt.replaceChildren();
				receipt.dataset.empty = 'true';
			}
		} );
		// Preserve live field references and listeners while removing duplicate pre-game prose.
		const challenge = shell.querySelector( '[data-field=challenge-goal]' );
		if ( challenge ) {
			fold( challenge, '내 도전 목표', 'goals' );
		}
		const secondary = {
			'device-matching': [ 'streak', 'rank' ],
			'keyword-rain': [ 'correct', 'level', 'rank' ],
			'code-typing': [ 'mistakes', 'samples', 'score', 'rank' ],
		}[ game ];
		if ( secondary ) {
			const extra = document.createElement( 'div' );
			extra.className = 'eg-extra-stats';
			secondary.forEach( ( name ) => {
				const stat = shell
					.querySelector( `[data-field="${ name }"]` )
					?.closest( '[class$="-stat"]' );
				if ( stat ) {
					extra.append( stat );
				}
			} );
			if ( extra.children.length ) {
				fold( extra, '세부 기록', 'stats' );
			}
		}
		const iconActions = {
			reset: 'refresh-cw',
			clear: 'trash',
			undo: 'arrow-left',
			redo: 'arrow-right',
			export: 'external-link',
		};
		header
			.querySelectorAll( 'button[data-action]' )
			.forEach( ( button ) => {
				const name = iconActions[ button.dataset.action ];
				if ( ! name || button.querySelector( 'svg' ) ) {
					return;
				}
				const label = button.textContent.trim();
				button.title = label;
				button.setAttribute( 'aria-label', label );
				button.classList.add(
					'ojp-icon-button',
					'ojp-button--plain',
					'eg-icon-command'
				);
				button.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#${ name }"></use></svg>`;
			} );
	}
	function viewport( root, header, trigger = null ) {
		const button = trigger || document.createElement( 'button' );
		button.type = 'button';
		button.className = 'ojp-icon-button ojp-button--plain eg-focus-button';
		button.title = '집중 화면';
		button.setAttribute( 'aria-label', '집중 화면' );
		button.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#monitor"></use></svg>`;
		if ( ! trigger ) {
			( header.querySelector( '.eg-tools' ) || header ).append( button );
		}
		let dialog = null,
			marker = null,
			originalOverflow = '',
			previous = false,
			frame = 0,
			lastFocus = null;
		let binaryStyle = null;
		let configurationWasOpen = null;
		const running = () =>
			root.dataset.phase === 'playing' ||
			root.__BinaryArcade?.state.status === 'practice' ||
			[
				root.__BinaryArcade,
				root.__CharacterCode,
				root.__CodeTyping,
				root.__DeviceMatching,
				root.__KeywordRain,
			].some(
				( game ) =>
					game &&
					[ 'playing', 'running', 'stage-clear' ].includes(
						game.state.status
					)
			);
		function fit() {
			const keyboard = root.querySelector( '.oj-typing-keyboard-dock' );
			if ( keyboard ) {
				root.style.setProperty(
					'--eg-keyboard-height',
					keyboard.getBoundingClientRect().height + 'px'
				);
			}
			if ( ! dialog ) {
				const stream = root.querySelector( '.oj-typing-stream' );
				if ( stream ) {
					const dock = root.querySelector(
							'.oj-typing-keyboard-dock'
						),
						available =
							( window.visualViewport?.height || innerHeight ) -
							Math.max( 0, stream.getBoundingClientRect().top ) -
							86 -
							( dock?.getBoundingClientRect().height || 0 );
					stream.style.setProperty(
						'--eg-typing-available',
						Math.max(
							140,
							Math.min( 480, Math.floor( available ) )
						) + 'px'
					);
				}
				const binary = root.querySelector( '.oj-binary-shell' ),
					board = binary?.querySelector( '.oj-binary-board' );
				if ( board ) {
					const row = Math.max(
						32,
						Math.min(
							60,
							Math.floor(
								( ( window.visualViewport?.height ||
									innerHeight ) -
									Math.max(
										0,
										board.getBoundingClientRect().top
									) -
									80 ) /
									8
							)
						)
					);
					binary.style.setProperty(
						'--binary-row-height',
						row + 'px'
					);
					binary.style.setProperty(
						'--binary-grid-height',
						row * 8 + 'px'
					);
				}
				root.__DeviceMatching?.updateDeckColumns();
				return;
			}
			const area = dialog.querySelector( '.eg-focus-area' );
			dialog.style.setProperty(
				'--eg-tools-width',
				( header.querySelector( '.eg-tools' )?.getBoundingClientRect()
					.width || 0 ) + 'px'
			);
			root.style.setProperty(
				'--eg-view-height',
				area.clientHeight - 16 + 'px'
			);
			const rhythm = root.querySelector( '.et-rhythm' );
			if ( rhythm ) {
				const deck = rhythm.querySelector( '.et-r-deck' );
				if ( rhythm.dataset.screen === 'stage' ) {
					const overhead =
						root.getBoundingClientRect().height -
						deck.getBoundingClientRect().height;
					rhythm.style.setProperty(
						'--keybeat-deck-height',
						Math.max( 150, area.clientHeight - overhead - 40 ) +
							'px'
					);
				}
				return;
			}
			const teamBoard = root.querySelector( '.bt-board' );
			if ( teamBoard ) {
				const style = getComputedStyle( area );
				const padding =
					parseFloat( style.paddingTop ) +
					parseFloat( style.paddingBottom );
				const overhead =
					root.getBoundingClientRect().height -
					teamBoard.getBoundingClientRect().height;
				root.style.setProperty(
					'--eg-team-row-height',
					Math.max(
						38,
						Math.min(
							60,
							Math.floor(
								( area.clientHeight - padding - overhead - 8 ) /
									8
							)
						)
					) + 'px'
				);
			}
			const stream = root.querySelector( '.oj-typing-stream' );
			if ( stream ) {
				const rect = stream.getBoundingClientRect(),
					tail = Math.max(
						0,
						root.getBoundingClientRect().bottom - rect.bottom
					),
					available =
						area.getBoundingClientRect().bottom -
						rect.top -
						tail -
						16;
				stream.style.setProperty(
					'--eg-typing-available',
					Math.max( 120, Math.min( 480, Math.floor( available ) ) ) +
						'px'
				);
			}
			const binary = root.querySelector( '.oj-binary-shell' );
			if ( binary ) {
				if ( ! binaryStyle ) {
					binaryStyle = [
						'--binary-row-height',
						'--binary-grid-height',
					].map( ( key ) => [
						key,
						binary.style.getPropertyValue( key ),
					] );
				}
				// Arcade physics consumes numeric custom properties, not CSS expressions.
				const row = Math.max(
					38,
					Math.min(
						60,
						Math.floor(
							( area.clientHeight -
								( root.classList.contains( 'eg-arcade' )
									? 320
									: 280 ) ) /
								8
						)
					)
				);
				binary.style.setProperty( '--binary-row-height', row + 'px' );
				binary.style.setProperty(
					'--binary-grid-height',
					row * 8 + 'px'
				);
			}
			const cards = root.querySelectorAll( '[data-card-id]' ),
				deck = root.querySelector( '.oj-device-deck' );
			if ( deck && cards.length ) {
				const deckBox = deck.getBoundingClientRect();
				const tail = Math.max(
					0,
					root.getBoundingClientRect().bottom - deckBox.bottom
				);
				root.style.setProperty(
					'--eg-card-available',
					Math.max(
						240,
						area.getBoundingClientRect().bottom -
							deckBox.top -
							tail -
							16
					) + 'px'
				);
				const columns =
					getComputedStyle( deck ).gridTemplateColumns.split(
						' '
					).length;
				const rows = Math.ceil( cards.length / columns );
				root.style.setProperty( '--eg-card-rows', String( rows ) );
				root.dataset.compactCards =
					root.clientWidth < 760 || rows >= 4 ? 'true' : 'false';
				let inspector = root.querySelector( '.eg-card-inspector' );
				if ( ! inspector ) {
					inspector = document.createElement( 'p' );
					inspector.className = 'eg-card-inspector';
					inspector.setAttribute( 'aria-live', 'polite' );
					deck.after( inspector );
				}
				const selected = root.__DeviceMatching?.state.openedIds
					.map( ( id ) =>
						root.__DeviceMatching.state.cards.find(
							( c ) => c.id === id
						)
					)
					.filter( ( c ) => c?.type === 'text' )
					.at( -1 );
				const text = selected
					? deck
							.querySelector(
								`[data-card-id="${ CSS.escape( selected.id ) }"] .oj-device-text-card`
							)
							?.textContent.trim()
							.replace( /\s+/g, ' ' ) || ''
					: '';
				if ( inspector.textContent !== text ) {
					inspector.textContent = text;
				}
			}
			root.dataset.focusDensity =
				area.clientHeight < 650 ? 'tight' : 'normal';
		}
		function close() {
			if ( ! dialog ) {
				return;
			}
			const focused =
				document.documentElement.ownerDocument.activeElement;
			const old = dialog;
			dialog = null;
			marker.replaceWith( root );
			marker = null;
			root.classList.remove( 'eg-focused' );
			delete root.dataset.focusDensity;
			delete root.dataset.compactCards;
			root.style.removeProperty( '--eg-view-height' );
			root.style.removeProperty( '--eg-team-row-height' );
			root.style.removeProperty( '--eg-card-available' );
			root.querySelector( '.et-rhythm' )?.style.removeProperty(
				'--keybeat-deck-height'
			);
			const configuration = root.querySelector(
				'[data-typing-configuration]'
			);
			if ( configuration && configurationWasOpen !== null ) {
				configuration.open = configurationWasOpen;
				configurationWasOpen = null;
			}
			if ( binaryStyle ) {
				const shell = root.querySelector( '.oj-binary-shell' );
				binaryStyle.forEach( ( [ key, value ] ) =>
					value
						? shell.style.setProperty( key, value )
						: shell.style.removeProperty( key )
				);
				binaryStyle = null;
			}
			document.documentElement.style.overflow = originalOverflow;
			old.close();
			old.remove();
			const menu = button.closest( '[popover]' );
			const fallback = menu
				? header.querySelector( '[popovertarget="' + menu.id + '"]' )
				: button;
			( root.contains( focused ) &&
			( ! menu || focused.getClientRects().length )
				? focused
				: fallback
			).focus( {
				preventScroll: true,
			} );
			window.dispatchEvent( new Event( 'resize' ) );
		}
		function open() {
			if (
				dialog ||
				document.querySelector( '.eg-focus-dialog[open]' )
			) {
				return;
			}
			lastFocus = document.documentElement.ownerDocument.activeElement;
			marker = document.createComment( 'game-focus-origin' );
			root.before( marker );
			dialog = document.createElement( 'dialog' );
			dialog.className = 'ojp-app eg-focus-dialog';
			dialog.setAttribute(
				'aria-label',
				header.querySelector( 'h2,h3' ).textContent + ' 집중 화면'
			);
			const bar = document.createElement( 'header' );
			bar.className = 'eg-focus-toolbar';
			const title = document.createElement( 'strong' );
			title.textContent = header.querySelector( 'h2,h3' ).textContent;
			const exit = document.createElement( 'button' );
			exit.type = 'button';
			exit.className =
				'ojp-icon-button ojp-button--plain eg-focus-button';
			exit.title = '집중 화면 나가기';
			exit.setAttribute( 'aria-label', exit.title );
			exit.innerHTML = `<svg aria-hidden="true"><use href="${ icons }#x"></use></svg>`;
			exit.onclick = close;
			bar.append( title, exit );
			const area = document.createElement( 'div' );
			area.className = 'eg-focus-area';
			dialog.append( bar, area );
			document.body.append( dialog );
			area.append( root );
			root.classList.add( 'eg-focused' );
			const configuration = root.querySelector(
				'[data-typing-configuration]'
			);
			if ( configuration ) {
				configurationWasOpen = configuration.open;
				configuration.open = false;
			}
			originalOverflow = document.documentElement.style.overflow;
			document.documentElement.style.overflow = 'hidden';
			dialog.addEventListener( 'cancel', ( event ) => {
				event.preventDefault();
				close();
			} );
			dialog.showModal();
			fit();
			if ( root.contains( lastFocus ) ) {
				lastFocus.focus( {
					preventScroll: true,
				} );
			} else {
				exit.focus( {
					preventScroll: true,
				} );
			}
			window.dispatchEvent( new Event( 'resize' ) );
		}
		button.onclick = open;
		const update = () => {
			frame = 0;
			root.__GamePanels?.syncDynamic();
			const active = running();
			if ( active && ! previous && dialog ) {
				const configuration = root.querySelector(
					'[data-typing-configuration]'
				);
				if ( configuration ) {
					configuration.open = false;
				}
			}
			if (
				active &&
				! previous &&
				! dialog &&
				! root.matches( '[data-device-matching],[data-binary-arcade]' )
			) {
				open();
			}
			previous = active;
			fit();
			themeCharts( root );
		};
		const schedule = () => {
			if ( ! frame ) {
				frame = requestAnimationFrame( update );
			}
		};
		new MutationObserver( schedule ).observe( root, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'data-phase', 'class', 'hidden' ],
		} );
		window.addEventListener( 'resize', schedule );
		window.visualViewport?.addEventListener( 'resize', schedule );
		root.addEventListener(
			'click',
			( event ) => {
				if ( event.target.closest( '[data-command=show-records]' ) ) {
					close();
				}
			},
			true
		);
		root.__GameViewport = {
			open,
			close,
			fit,
		};
	}
	const init = () =>
		document.querySelectorAll( '.edu-game' ).forEach( mount );
	const syncThemes = () =>
		document.querySelectorAll( '.edu-game' ).forEach( themeCharts );
	new MutationObserver( syncThemes ).observe( document.documentElement, {
		attributes: true,
		attributeFilter: [ 'data-ojp-scheme' ],
	} );
	window
		.matchMedia( '(prefers-color-scheme: dark)' )
		.addEventListener( 'change', syncThemes );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
	window.EduGamesShell = {
		mount,
		viewport,
	};
} )();
