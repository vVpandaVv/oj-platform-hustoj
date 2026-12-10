/* Focus cabinet: presentation only; the rhythm engine owns options and scoring. */
( () => {
	'use strict';
	window.EduKeybeatFocus = {
		mount( { root, panel, ui, icons, pause } ) {
			panel.classList.add( 'et-k-focus' );
			panel.querySelector( '.et-r-actions' ).classList.add( 'eg-tools' );
			const symbol = ( name ) =>
				`<svg aria-hidden="true"><use href="${ icons }#${ name }"></use></svg>`;
			panel.querySelector( ':scope > header h3' ).innerHTML =
				symbol( 'chart-no-axes-column' ) + '<span>KEYBEAT</span>';
			const tool = ( element, name, title ) => {
				element.setAttribute( 'aria-label', title );
				element.title = title;
				element.innerHTML = symbol( name );
			};
			tool( ui.help, 'info', '판정 가이드' );
			tool(
				panel.querySelector( '.et-r-actions a' ),
				'trophy',
				'게임 순위'
			);
			const stage = panel.querySelector( '.et-r-stage' ),
				settings = panel.querySelector( '.et-r-settings' ),
				strip = panel.querySelector( '.et-r-strip' ),
				meter = panel.querySelector( '.et-r-meter' ),
				footer = panel.querySelector( 'footer' ),
				main = document.createElement( 'div' ),
				side = document.createElement( 'aside' ),
				hud = document.createElement( 'div' ),
				song = document.createElement( 'div' ),
				config = document.createElement( 'button' ),
				liveHeading = document.createElement( 'div' ),
				peak = document.createElement( 'div' ),
				lock = document.createElement( 'small' );
			main.className = 'et-k-main';
			side.className = 'et-k-side';
			side.setAttribute( 'aria-label', '연주 설정과 판정' );
			hud.className = 'et-k-hud';
			song.className = 'et-k-song';
			config.type = 'button';
			config.className = 'et-k-config';
			tool( config, 'settings', '연주 설정' );
			config.setAttribute( 'aria-expanded', 'false' );
			config.title = '일시정지하고 연주 설정 확인';
			lock.className = 'et-k-lock';
			lock.textContent = '연주 조건은 곡 선택에서 변경';
			lock.hidden = true;
			hud.append(
				ui.score.parentElement,
				panel.querySelector( '.et-r-cue' )
			);
			const combo = ui.combo.parentElement;
			combo.className = 'et-k-combo';
			combo.querySelector( 'small' ).textContent = 'COMBO';
			ui.score.parentElement.querySelector( 'small' ).textContent =
				'SCORE';
			ui.board.append( combo );
			const ready = document.createElement( 'strong' );
			ready.className = 'et-k-ready';
			ready.textContent = 'READY';
			ready.setAttribute( 'aria-hidden', 'true' );
			ui.board.append( ready, panel.querySelector( '.et-r-text' ) );
			for ( const button of [ ui.passageView, ui.padShift ] ) {
				for ( const type of [ 'keydown', 'keyup' ] ) {
					button.addEventListener( type, ( event ) => {
						if ( event.key !== 'Escape' ) {
							event.stopPropagation();
						}
					} );
				}
			}
			ui.flashGrade.after( ui.delta );
			main.append(
				hud,
				panel.querySelector( '.et-r-console' ),
				panel.querySelector( '.et-r-progress' ),
				ui.finish
			);
			const iconButton = ( name, title ) => {
				const button = document.createElement( 'button' );
				button.type = 'button';
				button.title = title;
				button.setAttribute( 'aria-label', title );
				button.innerHTML = `<svg aria-hidden="true" class="${ name === 'chevron-up' ? 'et-k-up' : '' }"><use href="${ icons }#${ name === 'chevron-up' ? 'chevron-down' : name }"></use></svg>`;
				return button;
			};
			const previous = iconButton( 'chevron-up', '이전 곡' ),
				next = iconButton( 'chevron-down', '다음 곡' );
			song.append( previous, strip, next );
			liveHeading.className = 'et-k-live-heading';
			liveHeading.innerHTML = '<h4>연주 현황</h4>';
			liveHeading.append( config );
			peak.className = 'et-k-peak';
			peak.innerHTML =
				'<span>최대 콤보</span><strong data-r="livePeak">0</strong>';
			meter.prepend( peak );
			side.append(
				song,
				ui.setupBrief,
				lock,
				settings,
				liveHeading,
				meter,
				footer
			);
			stage.append( main, side );
			const controls = [];
			const animate = ( element, axis, direction ) => {
				if (
					window.matchMedia( '(prefers-reduced-motion: reduce)' )
						.matches
				) {
					return;
				}
				element.getAnimations().forEach( ( item ) => item.cancel() );
				element.animate(
					[
						{
							transform: `translate${ axis }(${ direction * 12 }px)`,
							opacity: 0.25,
						},
						{ transform: `translate${ axis }(0)`, opacity: 1 },
					],
					{ duration: 180, easing: 'ease-out' }
				);
			};
			for ( const [ id, title, spinner ] of [
				[ 'mode', '연습', false ],
				[ 'alphabet', '자판 표기', false ],
				[ 'layout', '연습 줄', true ],
				[ 'passage', '연습 글', true ],
				[ 'level', '채보', false ],
				[ 'pattern', '노트', false ],
				[ 'rate', '연습 템포', false ],
			] ) {
				const select = ui[ id ],
					label = select.closest( 'label' ),
					caption = document.createElement( 'span' ),
					group = document.createElement( 'div' );
				label.firstChild.textContent = '';
				caption.textContent = title;
				caption.className = 'et-k-label';
				select.hidden = true;
				select.tabIndex = -1;
				select.setAttribute( 'aria-hidden', 'true' );
				group.className = spinner ? 'et-k-spinner' : 'et-k-segments';
				group.dataset.control = id;
				group.setAttribute( 'role', 'group' );
				group.setAttribute( 'aria-label', title );
				label.prepend( caption );
				label.append( group );
				if ( id === 'alphabet' || id === 'rate' ) {
					label.classList.add( 'et-k-half' );
				}
				const change = ( value, direction = 1 ) => {
					if ( select.disabled || select.value === value ) {
						return;
					}
					select.value = value;
					select.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
					animate( group, spinner ? 'Y' : 'X', direction );
				};
				let signature = '';
				const update = () => {
					const options = [ ...select.options ];
					if ( spinner ) {
						if ( ! group.firstChild ) {
							const up = iconButton(
									'chevron-up',
									'이전 ' + title
								),
								down = iconButton(
									'chevron-down',
									'다음 ' + title
								),
								value = document.createElement( 'strong' );
							value.setAttribute( 'aria-live', 'polite' );
							group.append( up, value, down );
							for ( const [ button, direction ] of [
								[ up, -1 ],
								[ down, 1 ],
							] ) {
								button.onclick = () => {
									const index =
										( select.selectedIndex +
											direction +
											select.options.length ) %
										select.options.length;
									change(
										select.options[ index ].value,
										direction
									);
								};
							}
						}
						group.querySelector( 'strong' ).textContent =
							select.selectedOptions[ 0 ]?.textContent ||
							'선택 없음';
						for ( const button of group.querySelectorAll(
							'button'
						) ) {
							button.disabled =
								select.disabled || options.length < 2;
						}
						return;
					}
					const key = JSON.stringify(
						options.map( ( option ) => [
							option.value,
							option.textContent,
						] )
					);
					if ( key !== signature ) {
						signature = key;
						group.replaceChildren();
						group.style.setProperty( '--choices', options.length );
						for ( const option of options ) {
							const button = document.createElement( 'button' );
							button.type = 'button';
							button.dataset.value = option.value;
							button.textContent =
								{
									keys: '자판',
									words: '단어',
									short: '짧은 글',
									long: '긴 글',
									en: 'ABC',
									ko: '한글',
									mixed: '긴 음·연타',
									layered: '겹침',
									1: '원곡',
								}[ option.value ] || option.textContent;
							button.onclick = () =>
								change(
									option.value,
									options.indexOf( option ) <
										select.selectedIndex
										? -1
										: 1
								);
							group.append( button );
						}
					}
					for ( const button of group.children ) {
						button.disabled = select.disabled;
						button.setAttribute(
							'aria-pressed',
							String( button.dataset.value === select.value )
						);
					}
				};
				controls.push( update );
			}
			ui.rate.closest( 'label' ).classList.remove( 'et-k-half' );
			ui.level.closest( 'label' ).classList.add( 'et-k-half' );
			settings.append(
				...[
					'mode',
					'layout',
					'passage',
					'rows',
					'alphabet',
					'level',
					'pattern',
					'rate',
				].map( ( id ) =>
					id === 'rows' ? ui.rows : ui[ id ].closest( 'label' )
				)
			);
			panel.querySelector( '.et-r-text-options' ).remove();
			let currentSong = '',
				songDirection = 1,
				frame = 0;
			const cycleSong = ( direction ) => {
				if ( ui.mode.disabled ) {
					return;
				}
				const songs = [
					...ui.library.querySelectorAll( '[data-song]' ),
				];
				const index = songs.findIndex(
					( item ) => item.dataset.song === currentSong
				);
				songDirection = direction;
				songs[
					( index + direction + songs.length ) % songs.length
				]?.click();
			};
			previous.onclick = () => cycleSong( -1 );
			next.onclick = () => cycleSong( 1 );
			config.onclick = () => {
				pause();
				panel.dataset.configure =
					panel.dataset.configure === 'true' ? 'false' : 'true';
				sync();
			};
			// Measure below real site chrome; never resize or cover the platform shell.
			const fit = () => {
				frame = 0;
				if ( ! root.isConnected || panel.dataset.screen !== 'stage' ) {
					return;
				}
				const viewport = window.visualViewport,
					focus = root.closest( '.eg-focus-area' ),
					rect = stage.getBoundingClientRect();
				let bottom =
					( viewport?.height || window.innerHeight ) +
					( viewport?.offsetTop || 0 );
				if ( focus ) {
					bottom = Math.min(
						bottom,
						focus.getBoundingClientRect().bottom
					);
				} else {
					for ( const bar of document.querySelectorAll(
						'[data-ojp-bottom-bar],.ojp-mobile-nav,.ojp-bottom-nav'
					) ) {
						const box = bar.getBoundingClientRect();
						if (
							box.height &&
							getComputedStyle( bar ).position === 'fixed'
						) {
							bottom = Math.min( bottom, box.top );
						}
					}
				}
				const height = Math.max(
					280,
					Math.floor( bottom - Math.max( rect.top, 0 ) - 12 )
				);
				const outerHeight = ( element ) => {
					const style = getComputedStyle( element );
					return (
						element.getBoundingClientRect().height +
						parseFloat( style.marginTop ) +
						parseFloat( style.marginBottom )
					);
				};
				const mainStyle = getComputedStyle( main );
				const overhead =
					outerHeight( hud ) +
					outerHeight( ui.progress ) +
					ui.keyboard.getBoundingClientRect().height +
					parseFloat( mainStyle.paddingTop ) +
					parseFloat( mainStyle.paddingBottom );
				const strikeFraction =
					parseFloat( ui.deck.style.getPropertyValue( '--strike' ) ) /
					100;
				const stacked =
					getComputedStyle( stage )
						.getPropertyValue( '--keybeat-stacked' )
						.trim() === '1';
				const running =
					panel.dataset.state === 'playing' ||
					panel.dataset.state === 'paused';
				panel.dataset.tight = String( ! stacked && height < 700 );
				panel.dataset.tiny = String( ! stacked && height < 500 );
				stage.style.setProperty(
					'--keybeat-tail-space',
					( ui.deck.clientHeight *
						parseFloat(
							ui.deck.style.getPropertyValue( '--strike' )
						) ) /
						100 +
						'px'
				);
				const below =
					stacked && running
						? side.getBoundingClientRect().height + 12
						: 0;
				const rail = Math.max(
					140,
					Math.min(
						1100,
						Math.floor(
							( height - overhead - below - 4 ) /
								( 1 - strikeFraction )
						)
					)
				);
				for ( const [ name, value ] of [
					[ '--keybeat-stage-height', height + 'px' ],
					[ '--keybeat-rail-height', rail + 'px' ],
				] ) {
					if ( stage.style.getPropertyValue( name ) !== value ) {
						stage.style.setProperty( name, value );
					}
				}
			};
			const schedule = () => {
				if ( ! frame ) {
					frame = requestAnimationFrame( fit );
				}
			};
			const observer = new ResizeObserver( schedule );
			for ( const element of [
				root,
				main,
				side,
				panel.querySelector( ':scope > header' ),
			] ) {
				observer.observe( element );
			}
			window.addEventListener( 'resize', schedule );
			window.addEventListener( 'scroll', schedule, { passive: true } );
			window.visualViewport?.addEventListener( 'resize', schedule );
			window.visualViewport?.addEventListener( 'scroll', schedule );
			function sync() {
				const state = panel.dataset.state,
					running = state === 'playing' || state === 'paused',
					editing =
						state === 'paused' &&
						panel.dataset.configure === 'true';
				if ( state !== 'paused' ) {
					panel.dataset.configure = 'false';
				}
				settings.hidden = running && ! editing;
				meter.hidden = ! running || editing;
				lock.hidden = ! editing;
				config.hidden = ! running;
				liveHeading.hidden = ! running;
				config.setAttribute( 'aria-expanded', String( editing ) );
				previous.disabled = next.disabled = ui.mode.disabled;
				ui.tempo.textContent = ui.tempo.textContent.replace(
					'전용 채보 · ',
					''
				);
				const shortStatus = {
					'공식 순위 · 자판으로 완주': '공식 순위',
					'연습 기록 · 공식 순위는 기본 채보·원곡·한 줄 자판':
						'연습 기록',
					'글 연습 · 자판 위치 순위와 별도 기록': '글 연습 기록',
				}[ ui.result.textContent ];
				if ( shortStatus ) {
					ui.result.title = ui.result.textContent;
					ui.result.textContent = shortStatus;
				}
				tool(
					ui.back,
					'arrow-left',
					ui.back.textContent.replace( '← ', '' ) ||
						ui.back.getAttribute( 'aria-label' )
				);
				const soundLabel =
					ui.sound.getAttribute( 'aria-pressed' ) === 'true'
						? '소리 켜짐'
						: '소리 꺼짐';
				ui.sound.setAttribute( 'aria-label', soundLabel );
				ui.sound.title = soundLabel;
				ui.sound.innerHTML = '<span aria-hidden="true">♪</span>';
				if ( ! ui.sleeve.querySelector( '.et-k-cover' ) ) {
					const cover = document.createElement( 'span' );
					cover.className = 'et-k-cover';
					const seed = [ ...ui.title.textContent ].reduce(
						( sum, letter ) => sum + letter.codePointAt( 0 ),
						0
					);
					for ( let i = 0; i < 14; i++ ) {
						const bar = document.createElement( 'i' );
						bar.style.height =
							16 + ( ( i * 13 + seed ) % 63 ) + '%';
						cover.append( bar );
					}
					ui.sleeve.replaceChildren( cover );
				}
				controls.forEach( ( update ) => update() );
				schedule();
			}
			return {
				sync,
				layout: schedule,
				score( maximum ) {
					peak.querySelector( 'strong' ).textContent =
						maximum.toLocaleString( 'ko-KR' );
				},
				song( id ) {
					currentSong = id;
					settings.scrollTop = 0;
					animate( strip, 'X', songDirection );
				},
				destroy() {
					observer.disconnect();
					cancelAnimationFrame( frame );
					window.removeEventListener( 'resize', schedule );
					window.removeEventListener( 'scroll', schedule );
					window.visualViewport?.removeEventListener(
						'resize',
						schedule
					);
					window.visualViewport?.removeEventListener(
						'scroll',
						schedule
					);
				},
			};
		},
	};
} )();
