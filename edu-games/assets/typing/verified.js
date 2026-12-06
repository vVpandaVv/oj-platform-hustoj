( () => {
	'use strict';

	const VERSION = 'typing-verified-v5',
		SPACE_VERSION = 'typing-verified-v4',
		PREVIOUS_VERSION = 'typing-verified-v3',
		LEGACY_VERSION = 'typing-verified-v2';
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
	const cpm = ( value ) =>
		Number( value || 0 ).toLocaleString( 'ko-KR', {
			maximumFractionDigits: 0,
		} );
	const chars = ( t ) => Array.from( String( t ).replace( /\r\n?/g, '\n' ) );
	const code = ( t ) =>
		chars( t ).filter( ( c ) => ! /\s/u.test( c ) ).length;
	const corrected = ( version ) =>
		version === VERSION || version === SPACE_VERSION;
	const valid = ( text, version ) =>
		corrected( version ) ? chars( text ).length : code( text );
	const fresh = (
		samples,
		duration,
		minAccuracy,
		version = VERSION,
		lineEnding = 'enter'
	) => ( {
		version,
		lineEnding,
		samples: samples.map( ( s ) => ( {
			...s,
			content: chars( s.content ).join( '' ),
		} ) ),
		durationSeconds: duration,
		minAccuracy,
		sampleIndex: 0,
		input: '',
		credited: {},
		attempted: 0,
		correctAttempts: 0,
		mistakes: 0,
		completed: 0,
		completedCode: 0,
		completedCharacters: 0,
		lastAt: -1,
		status: 'running',
	} );
	function edit( s, e ) {
		const target = chars(
				s.samples[ s.sampleIndex % s.samples.length ].content
			),
			input = chars( s.input ),
			text = chars( e.text );
		if (
			e.kind === 'linebreak' &&
			( ( s.lineEnding || 'enter' ) !== 'space-enter' ||
				e.text !== '\n' ||
				e.delete !== 0 ||
				target[ e.start ] !== '\n' )
		) {
			throw Error( '줄 끝 입력 설정을 확인하세요.' );
		}
		text.forEach( ( c, i ) => {
			const pos = e.start + i;
			if ( target[ pos ] === c ) {
				if ( ! s.credited[ pos ] ) {
					s.credited[ pos ] = true;
					s.attempted++;
					s.correctAttempts++;
				}
			} else {
				s.attempted++;
				s.mistakes++;
			}
		} );
		input.splice( e.start, e.delete, ...text );
		s.input = input.join( '' );
		s.lastAt = e.at;
		return s;
	}
	function weighted( target, input ) {
		let total = 0,
			codeCharacters = 0,
			spaces = 0,
			hits = 0,
			blanks = 0;
		const credit = () =>
			codeCharacters
				? hits +
					Math.min(
						blanks,
						Math.floor( ( hits * spaces ) / codeCharacters )
					)
				: 0;
		for ( let i = 0; i < target.length; i++ ) {
			const c = target[ i ],
				same = c === input[ i ];
			if ( c === '\n' ) {
				total += credit() + ( same && hits > 0 ? 1 : 0 );
				if ( i >= input.length ) {
					return total;
				}
				codeCharacters = spaces = hits = blanks = 0;
			} else if ( /[\p{Z}\u0009-\u000D\u0085\uFEFF]/u.test( c ) ) {
				spaces++;
				if ( same ) {
					blanks++;
				}
			} else {
				codeCharacters++;
				if ( same ) {
					hits++;
				}
			}
		}
		return total + credit();
	}
	function complete( s ) {
		const target = chars(
				s.samples[ s.sampleIndex % s.samples.length ].content
			),
			input = chars( s.input );
		let matching = 0,
			validCharacters = 0,
			prefix = true;
		input.forEach( ( c, i ) => {
			const same = c === target[ i ];
			if ( same ) {
				matching++;
			} else {
				prefix = false;
			}
			if (
				same &&
				s.version !== VERSION &&
				( s.version !== LEGACY_VERSION || prefix )
			) {
				validCharacters += corrected( s.version ) ? 1 : code( c );
			}
		} );
		s.completedMatchingCharacters =
			( s.completedMatchingCharacters ?? s.completedCharacters ) +
			matching;
		s.completed++;
		s.completedCode +=
			s.version === VERSION ? weighted( target, input ) : validCharacters;
		s.completedCharacters += input.length;
		s.sampleIndex++;
		s.input = '';
		s.credited = {};
	}
	function apply( s, e ) {
		if ( e.kind === 'advance' ) {
			if (
				e.start !== chars( s.input ).length ||
				e.delete !== 0 ||
				e.text !== '' ||
				e.start <
					chars(
						s.samples[ s.sampleIndex % s.samples.length ].content
					).length
			) {
				throw Error( '코드 끝까지 입력한 뒤 다음 코드로 이동하세요.' );
			}
			s.lastAt = e.at;
			complete( s );
			return s;
		}
		edit( s, e );
		if (
			s.input === s.samples[ s.sampleIndex % s.samples.length ].content
		) {
			complete( s );
		}
		return s;
	}
	function metrics( s, elapsed ) {
		const target = chars(
				s.samples[ s.sampleIndex % s.samples.length ].content
			),
			input = chars( s.input );
		let prefix = '',
			same = 0,
			matchedCode = 0,
			continuous = true;
		input.forEach( ( c, i ) => {
			const ok = c === target[ i ];
			if ( ok ) {
				same++;
				if ( s.version !== VERSION ) {
					matchedCode += valid( c, s.version );
				}
			}
			if ( ! ok ) {
				continuous = false;
			}
			if ( continuous ) {
				prefix += c;
			}
		} );
		const length = s.completedCharacters + input.length,
			totalMatching =
				( s.completedMatchingCharacters ?? s.completedCharacters ) +
				same;
		let currentCode = matchedCode;
		if ( s.version === VERSION ) {
			currentCode = weighted( target, input );
		} else if ( s.version === LEGACY_VERSION ) {
			currentCode = code( prefix );
		}
		const validChars = s.completedCode + currentCode,
			finalAccuracy = length ? ( 100 * totalMatching ) / length : 0;
		let accuracy;
		if ( corrected( s.version ) ) {
			accuracy = length ? finalAccuracy : 100;
		} else {
			accuracy = s.attempted
				? ( 100 * s.correctAttempts ) / s.attempted
				: 0;
		}
		const cpmLocal =
				( validChars * 60 ) /
				Math.max(
					1,
					s.status === 'finished' ? s.durationSeconds : elapsed
				),
			qualified =
				validChars > 0 &&
				accuracy >= s.minAccuracy &&
				! s.verificationIssue;
		return {
			effectiveCpm: Math.round( cpmLocal * 10 ) / 10,
			inputAccuracy: accuracy,
			finalAccuracy,
			validCharacters: validChars,
			mistakes: corrected( s.version )
				? length - totalMatching
				: s.mistakes,
			historicalMistakes: s.mistakes,
			attempted: s.attempted,
			correctAttempts: s.correctAttempts,
			samplesCompleted: s.completed,
			qualified,
			score: qualified ? Math.round( cpmLocal * 10 ) : 0,
		};
	}
	class Verified {
		constructor( game ) {
			this.g = game;
			this.config = game.config;
			this.events = [];
			this.remote = null;
			this.pending = null;
			this.evaluation = null;
			this.inflight = null;
			this.s = null;
			this.composing = false;
			this.frozen = false;
			this.epoch = 0;
			this.beginning = false;
			this.retryAt = 0;
			this.failures = 0;
			this.lastFlush = 0;
			this.key = 'edu-typing-v2:' + this.config.currentUserId;
			this.portal = game.root.querySelector(
				'[data-typing-assignments]'
			);
			this.panel = game.root.querySelector(
				'[data-typing-assignment-panel]'
			);
			this.requestedEvaluation = new URL(
				location.href
			).searchParams.get( 'evaluation' );
			this.assignmentShelf =
				new URL( location.href ).searchParams.get(
					'evaluationShelf'
				) === 'archive'
					? 'archive'
					: 'active';
			this.assignmentPage = 1;
			this.assignmentCounts = {
				active: 0,
				archive: 0,
			};
			this.assignmentRequest = 0;
			this.revealAssignments = this.assignmentShelf === 'archive';
			if ( this.assignmentShelf === 'archive' && this.panel ) {
				this.panel.open = true;
			}
			const input = game.fields.input;
			input.addEventListener( 'beforeinput', ( e ) => {
				if (
					game.isAssessment() &&
					[ 'insertFromPaste', 'insertFromDrop' ].includes(
						e.inputType
					)
				) {
					e.preventDefault();
					game.setFeedback(
						'검정에는 붙여넣기와 끌어 넣기를 사용할 수 없습니다.'
					);
				}
			} );
			for ( const type of [ 'paste', 'drop' ] ) {
				input.addEventListener( type, ( e ) => {
					if ( game.isAssessment() ) {
						e.preventDefault();
					}
				} );
			}
			input.addEventListener( 'compositionstart', () => {
				this.composing = true;
			} );
			input.addEventListener( 'compositionend', () => {
				this.composing = false;
				if ( game.isAssessment() ) {
					this.input( input.value );
				}
			} );
			input.addEventListener( 'keyup', ( e ) => {
				if (
					game.isAssessment() &&
					this.s &&
					[
						'ArrowLeft',
						'ArrowRight',
						'ArrowUp',
						'ArrowDown',
						'Home',
						'End',
					].includes( e.key )
				) {
					this.renderStream();
				}
			} );
			input.addEventListener( 'keyup', ( e ) => {
				if ( e.key === this.blockedEndKey ) {
					this.blockedEndKey = null;
				}
			} );
			game.root.addEventListener( 'click', ( e ) => {
				if ( e.target.closest( '[data-typing-refresh]' ) ) {
					this.refreshAssignments();
					return;
				}
				const shelf = e.target.closest( '[data-typing-shelf]' );
				if ( shelf ) {
					this.assignmentShelf =
						shelf.dataset.typingShelf === 'archive'
							? 'archive'
							: 'active';
					this.assignmentPage = 1;
					this.assignmentFilter = 'all';
					this.refreshAssignments();
					return;
				}
				const page = e.target.closest( '[data-typing-list-page]' );
				if ( page && ! page.disabled ) {
					this.assignmentPage = Number( page.dataset.typingListPage );
					this.assignmentFilter = 'all';
					this.refreshAssignments();
					return;
				}
				const download = e.target.closest( '[data-typing-download]' );
				if ( download ) {
					this.downloadEvaluation(
						Number( download.dataset.typingDownload ),
						download
					);
					return;
				}
				const personal = e.target.closest(
					'[data-typing-personal-download]'
				);
				if ( personal ) {
					this.downloadPersonal( personal );
					return;
				}
				const filter = e.target.closest( '[data-typing-filter]' );
				if ( filter ) {
					this.assignmentFilter = filter.dataset.typingFilter;
					this.renderAssignments();
					this.portal
						.querySelector(
							`[data-typing-filter="${ this.assignmentFilter }"]`
						)
						?.focus();
					return;
				}
				const review = e.target.closest( '[data-typing-review]' );
				if ( review ) {
					const open = game.root.toggleAttribute(
						'data-typing-review-open'
					);
					review.setAttribute( 'aria-expanded', String( open ) );
					review.lastElementChild.textContent = open
						? '작성 코드 접기'
						: '작성 코드 보기';
					return;
				}
				if ( e.target.closest( '[data-typing-error-location]' ) ) {
					if (
						this.firstError !== null &&
						this.firstError !== undefined
					) {
						input.focus( {
							preventScroll: true,
						} );
						input.selectionStart = input.selectionEnd =
							this.firstError;
						this.renderStream();
					}
					return;
				}
				const b = e.target.closest(
					'[data-typing-evaluation],[data-typing-resume],[data-typing-retry],[data-typing-leave]'
				);
				if ( ! b ) {
					return;
				}
				if ( b.hasAttribute( 'data-typing-retry' ) ) {
					if ( ! this.remote ) {
						this.begin( game.state.input );
					} else if ( this.remaining() <= 0 ) {
						this.finish();
					} else {
						this.flush().catch( ( error ) =>
							game.setFeedback( error.message )
						);
					}
					return;
				}
				if ( b.hasAttribute( 'data-typing-leave' ) ) {
					if ( game.state.status === 'running' ) {
						return;
					}
					this.evaluation = null;
					game.state.mode = 'keyword';
					game.renderControls();
					game.resetSession( false );
					const url = new URL( location.href );
					url.searchParams.delete( 'evaluation' );
					history.replaceState( null, '', url );
					game.root.__GameViewport?.close();
					this.renderAssignments();
					this.refreshAssignments().then( () => {
						this.g.root.__GamePanels?.open( 'classroom' );
						this.portal.querySelector( 'h2' )?.focus( {
							preventScroll: true,
						} );
					} );
					return;
				}
				if ( b.dataset.typingEvaluation ) {
					this.selectEvaluation(
						Number( b.dataset.typingEvaluation )
					).catch( ( error ) => game.setFeedback( error.message ) );
				}
				if ( b.dataset.typingResume ) {
					this.resume( b.dataset.typingResume ).catch( ( error ) =>
						game.setFeedback( error.message )
					);
				}
			} );
			this.refreshAssignments();
			this.controls();
		}
		async api( path, body, query = {} ) {
			const url = new URL( this.config.restUrl, location.href ),
				suffix = '/typing/' + path;
			if ( url.searchParams.has( 'rest_route' ) ) {
				url.searchParams.set(
					'rest_route',
					url.searchParams.get( 'rest_route' ).replace( /\/$/, '' ) +
						suffix
				);
			} else {
				url.pathname = url.pathname.replace( /\/$/, '' ) + suffix;
			}
			Object.entries( query ).forEach( ( [ key, value ] ) =>
				url.searchParams.set( key, String( value ) )
			);
			if ( url.origin !== location.origin ) {
				throw Error( '검정 서버 주소를 확인하세요.' );
			}
			const controller = new AbortController();
			// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- Finally clears this timer on every successful or rejected response.
			const timeout = setTimeout( () => controller.abort(), 30000 );
			try {
				const response = await fetch( url.href, {
					method: body === undefined ? 'GET' : 'POST',
					credentials: 'same-origin',
					cache: 'no-store',
					signal: controller.signal,
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': this.config.nonce || '',
					},
					...( body !== undefined
						? {
								body: JSON.stringify( body ),
							}
						: {} ),
				} );
				const data = await response.json();
				if ( ! response.ok ) {
					throw Object.assign(
						Error( data.message || '검정 요청에 실패했습니다.' ),
						{
							status: response.status,
						}
					);
				}
				return data;
			} catch ( error ) {
				if ( error.name === 'AbortError' ) {
					throw Error( '서버 연결 시간이 초과되었습니다.' );
				}
				throw error;
			} finally {
				clearTimeout( timeout );
			}
		}
		remember() {
			try {
				if ( this.remote ) {
					localStorage.setItem(
						this.key,
						JSON.stringify( {
							token: this.remote.token,
							pending: this.pending,
							events: this.events,
							evaluation: this.evaluation,
						} )
					);
				}
			} catch {}
		}
		clear() {
			this.epoch++;
			this.s = null;
			this.remote = null;
			this.events = [];
			this.pending = null;
			this.inflight = null;
			this.frozen = false;
			this.finishing = false;
			this.beginning = false;
			this.retryAt = 0;
			this.failures = 0;
			this.lastFlush = 0;
			this.blockedEndKey = null;
		}
		label() {
			const v = this.s?.version || this.evaluation?.version || VERSION;
			if ( v === LEGACY_VERSION ) {
				return '검정 v2 · 이전 연속 일치';
			}
			if ( v === PREVIOUS_VERSION ) {
				return '검정 v3 · 공백 제외·수정 전';
			}
			return v === SPACE_VERSION
				? '검정 v4 · 공백 포함·수정 후'
				: '검정 v5 · 줄별 공백 반영';
		}
		prepare() {
			if ( this.g.state.status === 'running' ) {
				return;
			}
			this.clear();
			this.g.prepareNextRound();
			this.g.fields.input.focus( {
				preventScroll: true,
			} );
		}
		async selectEvaluation( id ) {
			if ( this.g.state.status === 'running' ) {
				return;
			}
			const g = this.g;
			g.fields.input.disabled = true;
			if ( this.panel ) {
				this.panel.open = true;
			}
			this.portal?.setAttribute( 'aria-busy', 'true' );
			try {
				const preview = await this.api(
					'evaluations/' + id + '/preview'
				);
				this.evaluation = {
					...preview.evaluation,
					samples: preview.samples,
					nextAttempt:
						( this.assigned?.find( ( e ) => e.id === id )?.attempts
							.length || 0 ) + 1,
					teacherReview:
						this.assigned?.find( ( e ) => e.id === id )
							?.teacherReview || null,
				};
				g.state.language = this.evaluation.language;
				g.state.mode = 'assessment';
				g.state.sampleId = this.evaluation.sampleIds[ 0 ];
				g.renderControls();
				g.resetSession( false );
				g.activeSample = {
					...preview.samples[ 0 ],
					mode: 'assessment',
				};
				g.renderAll();
				this.renderAssignments();
				g.setFeedback( '입력 대기' );
				g.root.__GameViewport?.open();
			} finally {
				this.portal?.setAttribute( 'aria-busy', 'false' );
				g.fields.input.disabled = false;
				g.fields.input.focus( {
					preventScroll: true,
				} );
			}
		}
		seed() {
			const g = this.g,
				all = g.filteredSamples( 'assessment' ),
				first = all.findIndex( ( s ) => s.id === g.state.sampleId );
			const samples = this.evaluation
				? this.evaluation.samples ||
					this.evaluation.sampleIds
						.map( ( id ) => all.find( ( s ) => s.id === id ) )
						.filter( Boolean )
				: [
						...all.slice( Math.max( 0, first ) ),
						...all.slice( 0, Math.max( 0, first ) ),
					];
			return fresh(
				samples,
				this.evaluation?.durationSeconds || 300,
				this.evaluation?.minAccuracy || 95,
				this.evaluation?.version || VERSION,
				this.evaluation?.lineEnding || g.lineEnding
			);
		}
		async begin( value ) {
			const g = this.g;
			if ( ! this.config.isLoggedIn ) {
				g.fields.input.value = '';
				g.setFeedback( '검정 기록은 로그인 후 시작할 수 있습니다.' );
				return;
			}
			if ( this.preparing ) {
				return;
			}
			let participationOptions = {
				fullscreenSupported: Boolean( document.fullscreenEnabled ),
				fullscreenReady: Boolean( document.fullscreenElement ),
			};
			if (
				this.evaluation?.participationPolicyVersion === 1 &&
				this.evaluation.participation?.status !== 'running'
			) {
				this.preparing = true;
				const preparationEpoch = this.epoch;
				g.fields.input.disabled = true;
				try {
					if ( ! window.OJP?.participation?.preflight ) {
						throw new Error(
							'평가 참여 규칙을 불러오지 못했습니다. 페이지를 새로 고치세요.'
						);
					}
					participationOptions =
						await window.OJP.participation.preflight( {
							source: 'edu-games',
							assignment: `typing:${ this.evaluation.id }`,
							deployment: `typing:${ this.evaluation.id }`,
						} );
					if ( preparationEpoch !== this.epoch ) {
						return;
					}
				} catch ( error ) {
					g.setFeedback( error.message );
					return;
				} finally {
					this.preparing = false;
					if ( preparationEpoch === this.epoch ) {
						g.fields.input.disabled = false;
					}
				}
			}
			this.clear();
			const epoch = this.epoch;
			this.s = this.seed();
			this.started = performance.now();
			this.deadline = this.started + this.s.durationSeconds * 1000;
			g.resetAssessmentSession();
			g.state.status = 'running';
			g.state.startedAt = this.started;
			g.state.timeLimitSeconds = this.s.durationSeconds;
			g.clearTimer();
			g.updateShellState();
			this.input( value );
			this.beginning = true;
			this.g.renderStats();
			this.controls();
			g.fields.input.disabled = true;
			const retry = g.root.querySelector( '[data-verified-retry]' );
			if ( retry ) {
				retry.hidden = true;
			}
			g.setFeedback( '검정 시작 · 서버 연결 중' );
			try {
				const view = await this.api( 'runs/start', {
					clientVersion: VERSION,
					participation: participationOptions,
					...( this.evaluation
						? {
								evaluationId: this.evaluation.id,
								settingsRevision:
									this.evaluation.settingsRevision,
							}
						: {
								language: g.state.language,
								sampleId: g.state.sampleId,
								lineEnding: g.lineEnding,
								difficulty: g.assessmentLevel || 'custom',
							} ),
				} );
				if ( epoch !== this.epoch ) {
					return;
				}
				this.remote = view;
				if ( view.metrics.attempted || view.sampleIndex ) {
					this.events = [];
					this.pending = null;
					g.lineLog = [];
					g.loggedLineCount = 0;
				}
				this.beginning = false;
				this.accept( view );
				this.remember();
				this.render();
				g.fields.input.disabled = false;
				g.fields.input.focus( {
					preventScroll: true,
				} );
				g.timer = setInterval( () => this.tick(), 250 );
				g.setFeedback(
					view.status === 'finished'
						? '저장된 검정 결과입니다.'
						: this.label()
				);
				await this.flush().catch( ( error ) =>
					g.setFeedback(
						error.message +
							' · 입력은 계속할 수 있으며 저장을 재시도합니다.'
					)
				);
			} catch ( error ) {
				if (
					error.status === 409 &&
					this.evaluation &&
					! this.remote
				) {
					const id = this.evaluation.id;
					g.resetSession( false );
					try {
						await this.selectEvaluation( id );
						g.setFeedback(
							'평가 조건이 변경되었습니다. 새 코드의 첫 글자부터 입력하세요.'
						);
						return;
					} catch ( refresh ) {
						error = refresh;
					}
				}
				if (
					[ 403, 404 ].includes( error.status ) &&
					this.evaluation &&
					! this.remote
				) {
					g.resetSession( false );
					g.setFeedback( error.message );
					return;
				}
				this.frozen = true;
				g.fields.input.disabled = true;
				g.setFeedback(
					error.message + ' · 연결·저장 재시도로 이어 하세요.'
				);
				if ( retry ) {
					retry.hidden = false;
				}
			}
		}
		input( value, kind = 'type' ) {
			const g = this.g;
			if ( this.composing ) {
				return;
			}
			if ( g.state.status === 'idle' ) {
				this.begin( value );
				return;
			}
			if (
				! this.s ||
				this.frozen ||
				this.finishing ||
				g.state.status !== 'running'
			) {
				g.fields.input.value = g.state.input;
				return;
			}
			const before = chars( this.s.input ),
				after = chars( value );
			let start = 0,
				end = 0;
			while (
				start < before.length &&
				start < after.length &&
				before[ start ] === after[ start ]
			) {
				start++;
			}
			while (
				end < before.length - start &&
				end < after.length - start &&
				before[ before.length - 1 - end ] ===
					after[ after.length - 1 - end ]
			) {
				end++;
			}
			const text = after.slice( start, after.length - end ).join( '' ),
				del = before.length - start - end;
			if ( ! text && ! del ) {
				return;
			}
			if (
				after.length >
				chars(
					this.s.samples[ this.s.sampleIndex % this.s.samples.length ]
						.content
				).length +
					4096
			) {
				g.fields.input.value = this.s.input;
				g.setFeedback( '입력 길이를 초과했습니다. 오타를 수정하세요.' );
				return;
			}
			if ( chars( text ).length > 32 ) {
				g.fields.input.value = this.s.input;
				g.setFeedback(
					'한 번에 입력된 내용이 너무 많습니다. 직접 입력하세요.'
				);
				return;
			}
			// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- Freeze the input instant before checking the deadline; replay uses this timestamp.
			const at = Math.min(
				this.s.durationSeconds * 1000,
				Math.max(
					this.s.lastAt || 0,
					0,
					Math.floor( performance.now() - this.started )
				)
			);
			if ( this.remaining() <= 0 ) {
				g.fields.input.value = this.s.input;
				this.finish();
				return;
			}
			let eventKind = 'delete';
			if ( text ) {
				eventKind = [ 'tab', 'linebreak' ].includes( kind )
					? kind
					: 'type';
			}
			const event = {
				start,
				delete: del,
				text,
				kind: eventKind,
				at,
			};
			g.state.input = after.join( '' );
			const index = this.s.sampleIndex;
			apply( this.s, event );
			this.events.push( event );
			if ( this.s.sampleIndex !== index ) {
				g.loggedLineCount = 0;
				if ( text === '\n' ) {
					this.blockedEndKey = 'Enter';
				}
			}
			this.remember();
			this.render();
			if (
				this.s.sampleIndex === index &&
				chars( this.s.input ).length >=
					chars(
						this.s.samples[
							this.s.sampleIndex % this.s.samples.length
						].content
					).length
			) {
				g.setFeedback( '작성 끝 · Enter 또는 Space로 다음 코드' );
			}
			if ( this.events.length >= 100 ) {
				this.flush().catch( ( error ) =>
					g.setFeedback( error.message )
				);
			}
		}
		keydown( e ) {
			if ( this.g.state.status === 'finished' ) {
				return false;
			}
			if ( e.repeat && this.blockedEndKey === e.key ) {
				e.preventDefault();
				return true;
			}
			const input = this.g.fields.input;
			if (
				this.s &&
				! e.isComposing &&
				! e.ctrlKey &&
				! e.metaKey &&
				! e.altKey &&
				[ 'Enter', ' ', 'Spacebar' ].includes( e.key ) &&
				input.selectionStart === input.selectionEnd &&
				input.selectionEnd === this.s.input.length &&
				chars( this.s.input ).length >=
					chars(
						this.s.samples[
							this.s.sampleIndex % this.s.samples.length
						].content
					).length
			) {
				e.preventDefault();
				this.blockedEndKey = e.key;
				if (
					this.frozen ||
					this.finishing ||
					this.beginning ||
					this.remaining() <= 0
				) {
					return true;
				}
				const event = {
					kind: 'advance',
					start: chars( this.s.input ).length,
					delete: 0,
					text: '',
					at: Math.max(
						this.s.lastAt,
						Math.min(
							this.s.durationSeconds * 1000,
							Math.floor( performance.now() - this.started )
						)
					),
				};
				apply( this.s, event );
				this.events.push( event );
				this.g.loggedLineCount = 0;
				this.remember();
				this.render();
				this.g.setFeedback(
					'다음 코드 · 이전 코드에 남긴 오타는 정확도에 반영됩니다.'
				);
				return true;
			}
			if ( e.key === 'Tab' ) {
				e.preventDefault();
				const el = this.g.fields.input,
					a = el.selectionStart,
					b = el.selectionEnd,
					value =
						el.value.slice( 0, a ) + '    ' + el.value.slice( b );
				this.input( value, 'tab' );
				el.selectionStart = el.selectionEnd = a + 4;
			}
			return true;
		}
		accept( view, preserveLocal = false ) {
			view = {
				...this.remote,
				...view,
				samples:
					view.samples || this.remote?.samples || this.s?.samples,
			};
			this.remote = view;
			const participation = view.assessmentParticipation?.participation;
			if ( participation ) {
				const key = `${ participation.id }:${ participation.status }`;
				if ( this.participationKey !== key ) {
					this.participationKey = key;
					document.dispatchEvent(
						new Event( 'ojp:participation:changed' )
					);
				}
			}
			if ( preserveLocal && this.s && view.status === 'running' ) {
				this.deadline = Math.min(
					this.deadline,
					performance.now() + view.metrics.remaining * 1000
				);
				return;
			}
			this.deadline = performance.now() + view.metrics.remaining * 1000;
			this.started = this.deadline - view.metrics.durationSeconds * 1000;
			this.s = {
				...view,
				...view.metrics,
				completed: view.metrics.samplesCompleted,
				status: view.status,
				attempted: view.metrics.attempted,
				correctAttempts: view.metrics.correctAttempts,
				mistakes:
					view.metrics.historicalMistakes ?? view.metrics.mistakes,
				credited: {
					...view.credited,
				},
				durationSeconds: view.metrics.durationSeconds,
			};
			if (
				view.status === 'running' &&
				this.pending &&
				this.pending.requestId !== view.lastRequest
			) {
				for ( const event of this.pending.events ) {
					apply( this.s, event );
				}
			}
			if ( view.status === 'running' ) {
				for ( const event of this.events ) {
					apply( this.s, event );
				}
			}
		}
		remaining() {
			if ( this.beginning ) {
				return this.s?.durationSeconds || 300;
			}
			if ( ! this.s ) {
				return this.evaluation?.durationSeconds || 300;
			}
			return Math.max(
				0,
				Math.ceil( ( this.deadline - performance.now() ) / 1000 )
			);
		}
		metric() {
			const g = this.g,
				s = this.s || this.seed(),
				elapsed = s.durationSeconds - this.remaining(),
				m = metrics( s, elapsed );
			if ( this.beginning ) {
				m.effectiveCpm = 0;
			}
			return {
				...m,
				progress:
					g.state.status === 'finished'
						? 100
						: Math.max( 0, ( elapsed / s.durationSeconds ) * 100 ),
				accuracy: m.inputAccuracy,
				cpm: m.effectiveCpm,
				wpm: m.effectiveCpm / 5,
				correct: m.validCharacters,
				typedLength: m.attempted,
				elapsedSeconds:
					g.state.status === 'finished' ? s.durationSeconds : elapsed,
				completed: g.state.status === 'finished',
			};
		}
		render() {
			const g = this.g;
			if ( this.s ) {
				g.activeSample = {
					...this.s.samples[
						this.s.sampleIndex % this.s.samples.length
					],
					mode: 'assessment',
				};
				g.state.sampleId = g.activeSample.id;
				g.state.input = this.s.input;
				g.fields.input.value = this.s.input;
				g.state.timeLimitSeconds = this.s.durationSeconds;
			}
			g.renderAll();
			this.controls();
		}
		renderStream() {
			const g = this.g,
				lines = g.currentSampleLines(),
				value = g.state.input,
				target = g.currentSample().content;
			let prefix = 0;
			while (
				prefix < value.length &&
				value[ prefix ] === target[ prefix ]
			) {
				prefix++;
			}
			this.firstError = prefix < value.length ? prefix : null;
			const errorButton = g.root.querySelector(
				'[data-typing-error-location]'
			);
			if ( errorButton ) {
				errorButton.hidden =
					this.firstError === null || g.state.status === 'finished';
			}
			const caret = Math.min(
				g.fields.input.selectionStart ?? value.length,
				value.length
			);
			let current = lines.findIndex(
				( line, i ) => caret < line.end || i === lines.length - 1
			);
			current = Math.max( 0, current );
			const start = Math.max( 0, current - 5 ),
				stop = Math.min( lines.length, current + 5 );
			g.fields.stream.innerHTML = lines
				.slice( start, stop )
				.map( ( line, j ) => {
					const index = start + j;
					let typed = value.slice(
						line.start,
						Math.min( value.length, line.end )
					);
					if ( typed.endsWith( '\n' ) && line.end <= value.length ) {
						typed = typed.slice( 0, -1 );
					}
					let state = 'is-upcoming';
					if ( index === current ) {
						state = 'is-current';
					} else if ( value.length > line.start ) {
						state = 'is-done';
					}
					return `<div data-verified-line="${ index }">${ g.renderLineSlot( line.text, typed, state ) }</div>`;
				} )
				.join( '' );
			g.fields.stream
				.querySelectorAll( '.oj-typing-char.is-current' )
				.forEach( ( el ) => el.classList.remove( 'is-current' ) );
			const row = g.fields.stream.querySelector(
				`[data-verified-line="${ current }"]`
			);
			row?.querySelectorAll( '.oj-typing-line-target .oj-typing-char' )[
				caret - lines[ current ].start
			]?.classList.add( 'is-current' );
			const currentEl = row?.firstElementChild;
			if ( currentEl ) {
				g.fields.stream.scrollTop = Math.max(
					0,
					currentEl.offsetTop -
						g.fields.stream.offsetTop -
						g.fields.stream.clientHeight / 2 +
						currentEl.clientHeight / 2
				);
			}
			g.highlightNextKey();
		}
		controls() {
			const g = this.g,
				active = g.isAssessment() && g.state.status === 'running',
				exhausted =
					g.isAssessment() &&
					g.state.status === 'finished' &&
					this.evaluation &&
					this.remote?.attemptNo >= this.evaluation.maxAttempts;
			g.root.toggleAttribute( 'data-typing-verified-running', active );
			g.root
				.querySelectorAll(
					'[data-mode],[data-field=language],[data-action=start],[data-action=reset]'
				)
				.forEach(
					( el ) => ( el.disabled = !! ( active || exhausted ) )
				);
			if ( this.evaluation && ! active ) {
				g.fields.language.disabled = true;
				g.root
					.querySelectorAll( '[data-mode]' )
					.forEach( ( el ) => ( el.disabled = true ) );
			}
			const sample = g.fields.sample;
			if ( g.isAssessment() ) {
				sample.disabled = active || !! this.evaluation;
			}
			const speed = g.fields.speed?.previousElementSibling,
				accuracy = g.fields.accuracy?.previousElementSibling,
				current = corrected(
					this.s?.version || this.evaluation?.version || VERSION
				);
			if ( speed ) {
				speed.textContent = active ? '유효 CPM · 잠정' : '유효 CPM';
			}
			if ( accuracy ) {
				accuracy.textContent = current
					? '수정 후 정확도'
					: '입력 정확도';
			}
			if ( g.fields.mistakes?.previousElementSibling ) {
				g.fields.mistakes.previousElementSibling.textContent = current
					? '남은 오타'
					: '누적 오타';
			}
			if ( g.fields.score?.previousElementSibling ) {
				g.fields.score.previousElementSibling.textContent =
					g.isAssessment() ? '유효 글자' : '점수';
			}
			if ( g.fields.progress?.previousElementSibling ) {
				g.fields.progress.previousElementSibling.textContent =
					g.isAssessment() ? '검정 경과' : '진행률';
			}
			g.renderLineEndingControl();
			g.renderAssessmentLevel();
			const personal = g.root.querySelector(
				'[data-typing-personal-download]'
			);
			if ( personal ) {
				personal.hidden = ! (
					g.isAssessment() &&
					! this.evaluation &&
					g.state.status === 'finished' &&
					this.remote?.status === 'finished'
				);
			}
			this.portal?.toggleAttribute( 'hidden', active );
			this.panel?.toggleAttribute( 'hidden', active );
			g.root.toggleAttribute(
				'data-typing-evaluation-selected',
				!! this.evaluation
			);
			g.root.toggleAttribute(
				'data-typing-evaluation-ready',
				!! this.evaluation && g.state.status === 'idle'
			);
			const confirmed =
				!! this.evaluation &&
				g.state.status === 'finished' &&
				this.remote?.status === 'finished';
			g.root.toggleAttribute( 'data-typing-result-confirmed', confirmed );
			if ( ! confirmed ) {
				g.root.removeAttribute( 'data-typing-review-open' );
			}
			const leave = this.portal?.querySelector( '[data-typing-leave]' );
			if ( leave ) {
				leave.hidden = ! this.evaluation;
			}
		}
		tick() {
			if ( this.g.state.status !== 'running' || this.beginning ) {
				return;
			}
			if ( this.remaining() <= 0 ) {
				this.finish();
				return;
			}
			const interval =
				5000 + ( Number( this.config.currentUserId || 0 ) % 7 ) * 100;
			if (
				this.remote &&
				! this.inflight &&
				performance.now() >= ( this.retryAt || 0 ) &&
				( ! this.lastFlush ||
					performance.now() - this.lastFlush >= interval )
			) {
				this.lastFlush = performance.now();
				this.flush().catch( ( error ) =>
					this.g.setFeedback(
						error.message +
							' · 입력은 계속할 수 있으며 저장을 재시도합니다.'
					)
				);
			}
			this.g.renderStats();
		}
		async flush( finish = false ) {
			if ( ! this.remote ) {
				return;
			}
			if ( this.remote.status === 'finished' && ! this.pending ) {
				this.events = [];
				return;
			}
			if ( this.inflight ) {
				if ( ! finish ) {
					return this.inflight;
				}
				await this.inflight;
				return this.flush( true );
			}
			if ( ! finish && performance.now() < ( this.retryAt || 0 ) ) {
				return;
			}
			if ( ! this.pending && ! this.events.length && ! finish ) {
				return;
			}
			if ( ! this.pending ) {
				const events = this.events.splice( 0, 200 );
				this.pending = {
					token: this.remote.token,
					revision: this.remote.revision,
					requestId:
						globalThis.crypto?.randomUUID?.() ||
						'typing-' +
							Date.now() +
							'-' +
							Math.random().toString( 16 ).slice( 2 ),
					events,
					compact: true,
					...( finish && ! this.events.length
						? {
								finish: true,
							}
						: {} ),
				};
				this.remember();
			}
			const epoch = this.epoch;
			this.inflight = this.api( 'runs/update', this.pending )
				.catch( async ( error ) => {
					if ( error.status !== 409 ) {
						throw error;
					}
					const view = await this.api( 'runs/resume', {
						token: this.remote.token,
					} );
					if ( view.status !== 'finished' ) {
						throw error;
					}
					view.lateBatch = true;
					this.events = [];
					return view;
				} )
				.then( ( view ) => {
					if ( epoch !== this.epoch ) {
						return;
					}
					this.pending = null;
					this.failures = 0;
					this.retryAt = 0;
					this.accept( view, true );
					this.remember();
					if ( view.status === 'finished' ) {
						this.render();
						if ( ! this.finishing ) {
							setTimeout( () => this.finish(), 0 );
						}
					} else {
						this.g.renderStats();
					}
					if ( this.frozen && ! this.finishing ) {
						this.frozen = false;
						this.g.fields.input.disabled = false;
						this.g.fields.input.focus( {
							preventScroll: true,
						} );
						const retry = this.g.root.querySelector(
							'[data-verified-retry]'
						);
						if ( retry ) {
							retry.hidden = true;
						}
					}
				} )
				.catch( ( error ) => {
					if ( epoch === this.epoch ) {
						this.failures++;
						this.retryAt =
							performance.now() +
							Math.min(
								30000,
								5000 * 2 ** Math.min( 3, this.failures - 1 )
							);
						this.remember();
					}
					throw error;
				} )
				.finally( () => {
					if ( epoch === this.epoch ) {
						this.inflight = null;
					}
				} );
			await this.inflight;
			if ( finish && this.remote.status !== 'finished' ) {
				return this.flush( true );
			}
		}
		async finish() {
			if ( this.finishing || ! this.s ) {
				return;
			}
			this.finishing = true;
			this.g.clearTimer();
			this.g.fields.input.disabled = true;
			try {
				if ( ! this.remote ) {
					throw Error( '서버 연결이 완료되지 않았습니다.' );
				}
				await this.flush( true );
				this.s.status = 'finished';
				const g = this.g;
				g.state.status = 'finished';
				g.state.durationSeconds = this.s.durationSeconds;
				g.state.score = this.remote.metrics.score;
				g.state.finishReason = 'expired';
				g.fields.input.disabled = false;
				g.updateShellState();
				this.render();
				this.renderAssignments();
				g.root.dispatchEvent(
					new CustomEvent( 'edu-games:action', {
						detail: {
							text:
								cpm( this.remote.metrics.effectiveCpm ) +
								' 유효 CPM · 입력 정확도 ' +
								this.remote.metrics.inputAccuracy +
								'%',
							tone: this.remote.metrics.qualified
								? 'success'
								: 'miss',
						},
					} )
				);
				let qualificationSuffix = '';
				if ( ! this.evaluation ) {
					if ( this.remote.metrics.verificationIssue ) {
						qualificationSuffix =
							' · 입력 전송 이력 확인 필요, 결과는 보존됩니다.';
					} else if ( ! this.remote.metrics.qualified ) {
						qualificationSuffix =
							' · 정확도 기준 미달, 기록은 보존됩니다.';
					}
				}
				g.setFeedback(
					this.evaluation
						? '결과 저장 완료.'
						: `서버 재계산 완료 · ${ cpm( this.remote.metrics.effectiveCpm ) } 유효 CPM · 입력 정확도 ${ this.remote.metrics.inputAccuracy }% · 작성 부분 일치율 ${ this.remote.metrics.finalAccuracy }%${ qualificationSuffix }${ this.remote.lateBatch ? ' · 늦게 도착한 입력은 제외하고 마지막 저장 지점까지 확정했습니다.' : '' }`
				);
				const retry = g.root.querySelector( '[data-verified-retry]' );
				if ( retry ) {
					retry.hidden = true;
				}
				try {
					localStorage.removeItem( this.key );
				} catch {}
				this.loadLeaderboard();
				await this.refreshAssignments();
				if ( this.evaluation ) {
					this.portal
						?.querySelector( '[data-student-final-result]' )
						?.focus();
				}
			} catch ( error ) {
				if ( error.message.includes( '제한시간이 끝나면' ) ) {
					setTimeout( () => this.finish(), 150 );
				} else {
					this.g.setFeedback(
						error.message + ' · 저장 재시도로 기록을 확정하세요.'
					);
					const b = this.g.root.querySelector(
						'[data-verified-retry]'
					);
					if ( b ) {
						b.hidden = false;
					}
				}
			} finally {
				this.finishing = false;
			}
		}
		async resume( token ) {
			if ( this.g.state.status === 'running' ) {
				return;
			}
			this.clear();
			const view = await this.api( 'runs/resume', {
				token,
			} );
			let cached = null;
			try {
				cached = JSON.parse(
					localStorage.getItem( this.key ) || 'null'
				);
			} catch {}
			this.evaluation =
				this.assigned?.find( ( e ) => e.id === view.evaluationId ) ||
				cached?.evaluation ||
				null;
			if ( this.evaluation ) {
				this.evaluation.samples = view.samples;
			}
			this.g.assessmentLevel =
				/^tier-(?:python|c)-(beginner|intermediate|advanced)(?::space-enter)?$/.exec(
					view.challenge
				)?.[ 1 ] || 'custom';
			this.g.state.language = view.samples[ 0 ].language;
			this.g.state.mode = 'assessment';
			this.g.renderControls();
			this.g.resetAssessmentSession();
			this.g.state.status =
				view.status === 'finished' ? 'finished' : 'running';
			if (
				cached?.token === token &&
				( ! cached.pending ||
					cached.pending.revision >= view.revision ||
					cached.pending.requestId === view.lastRequest )
			) {
				this.pending = cached.pending || null;
				this.events = cached.events || [];
			}
			this.accept( view );
			this.g.updateShellState();
			this.render();
			this.g.fields.input.disabled = false;
			this.g.fields.input.focus( {
				preventScroll: true,
			} );
			this.renderAssignments();
			if ( view.status === 'running' ) {
				this.g.clearTimer();
				this.g.timer = setInterval( () => this.tick(), 250 );
				await this.flush();
			}
			this.g.setFeedback(
				view.status === 'finished'
					? '서버에 저장된 검정 결과입니다.'
					: '진행 중인 검정을 이어갑니다.'
			);
		}
		renderAssignments() {
			if ( ! this.portal || ! window.EduTypingEntry ) {
				return;
			}
			const assigned = this.assigned || [],
				count = this.g.root.querySelector(
					'[data-typing-assignment-count]'
				),
				status = this.g.root.querySelector(
					'[data-typing-entry-status]'
				);
			if ( count ) {
				count.textContent = String( this.assignmentCounts.active || 0 );
			}
			if ( status ) {
				const running = assigned.filter( ( e ) =>
						window.EduTypingEntry.active( e )
					).length,
					absent = assigned.filter(
						( e ) =>
							! e.result && ! window.EduTypingEntry.active( e )
					).length;
				if ( this.evaluation ) {
					status.textContent = this.evaluation.title;
				} else if ( this.assignmentShelf === 'archive' ) {
					status.textContent =
						'보관함 ' + ( this.assignmentCounts.archive || 0 );
				} else if ( running ) {
					status.textContent = '응시 중 ' + running;
				} else if ( absent ) {
					status.textContent = '미응시 ' + absent;
				} else if ( assigned.length ) {
					status.textContent = '내 결과 보기';
				} else if ( this.assignmentCounts.archive ) {
					status.textContent =
						'보관함 ' + this.assignmentCounts.archive;
				} else {
					status.textContent = '배정 없음';
				}
			}
			if ( this.evaluation && this.panel ) {
				this.panel.open = true;
			}
			const title = this.g.root.querySelector( '.oj-typing-topbar h2' );
			if ( title ) {
				title.textContent = this.evaluation?.title || '코드 타이핑';
			}
			const own =
				assigned.find( ( e ) => e.id === this.evaluation?.id ) ||
				this.evaluation;
			const finishedAttempt = own?.attempts?.find(
				( a ) =>
					a.status === 'finished' &&
					a.attemptNo === this.remote?.attemptNo
			);
			const entry = window.EduTypingEntry,
				options = {
					iconsUrl: this.config.iconsUrl || '',
					shelf: this.assignmentShelf,
					counts: this.assignmentCounts,
					pagination: this.assignmentPagination,
					filter: this.assignmentFilter,
					finished: this.g.state.status === 'finished',
					attemptNo:
						this.remote?.attemptNo ||
						this.evaluation?.nextAttempt ||
						1,
					result:
						this.remote?.status === 'finished'
							? {
									...this.remote.metrics,
									rubricResult:
										this.remote.rubricResult ??
										this.remote.metrics.rubricResult ??
										finishedAttempt?.rubricResult,
									status: 'finished',
									lateBatch: this.remote.lateBatch,
								}
							: null,
				};
			this.portal.innerHTML = this.evaluation
				? entry.selected( this.evaluation, options )
				: entry.render( this.assigned || [], options );
			let cached = null;
			try {
				cached = JSON.parse(
					localStorage.getItem( this.key ) || 'null'
				);
			} catch {}
			const shown = ( this.assigned || [] ).some( ( e ) =>
				( e.attempts || [] ).some( ( a ) => a.token === cached?.token )
			);
			if ( cached && ! shown && ! this.evaluation ) {
				this.portal.insertAdjacentHTML(
					'beforeend',
					`<button type="button" class="ete-student-secondary" data-typing-resume="${ h( cached.token ) }">${ entry.icon( 'refresh-cw', options.iconsUrl ) }진행 중 검정 이어 하기</button>`
				);
			}
			this.controls();
		}
		async refreshAssignments() {
			if ( ! this.portal ) {
				return;
			}
			if ( ! this.config.isLoggedIn ) {
				this.portal.hidden = true;
				if ( this.panel ) {
					this.panel.hidden = true;
				}
				return;
			}
			this.portal.setAttribute( 'aria-busy', 'true' );
			const request = ++this.assignmentRequest;
			try {
				const data = await this.api( 'assigned', undefined, {
					shelf: this.assignmentShelf,
					page: this.assignmentPage,
					perPage: 20,
				} );
				if ( request !== this.assignmentRequest ) {
					return;
				}
				this.assigned = data.evaluations || [];
				this.assignmentCounts = data.counts || {
					active: this.assigned.length,
					archive: 0,
				};
				this.assignmentPagination = data.pagination;
				this.assignmentPage = data.pagination?.page || 1;
				if (
					this.evaluation &&
					this.remote?.status === 'finished' &&
					! this.assigned.some( ( e ) => e.id === this.evaluation.id )
				) {
					const own = await this.api(
						'evaluations/' + this.evaluation.id + '/self'
					);
					if ( request !== this.assignmentRequest ) {
						return;
					}
					this.evaluation = {
						...this.evaluation,
						...own.evaluation,
						samples: this.evaluation.samples,
					};
					if ( own.evaluation.status === 'closed' ) {
						this.assignmentShelf = 'archive';
					}
				}
				this.renderAssignments();
				if ( this.revealAssignments && ! this.evaluation ) {
					this.revealAssignments = false;
					this.g.root.__GamePanels?.open( 'classroom' );
				}
				if (
					this.requestedEvaluation &&
					/^\d+$/.test( this.requestedEvaluation )
				) {
					const id = Number( this.requestedEvaluation );
					this.requestedEvaluation = null;
					if ( ! this.assigned.some( ( e ) => e.id === id ) ) {
						const own = await this.api(
							'evaluations/' + id + '/self'
						);
						if ( request !== this.assignmentRequest ) {
							return;
						}
						if ( own.evaluation.status === 'closed' ) {
							this.assignmentShelf = 'archive';
							this.assignmentFilter = 'all';
							this.assigned = [ own.evaluation ];
							this.assignmentPagination = null;
							if ( this.panel ) {
								this.panel.open = true;
							}
							this.renderAssignments();
							this.g.root.__GamePanels?.open( 'classroom' );
							this.portal
								.querySelector(
									`[data-typing-assignment-card="${ id }"] h3`
								)
								?.focus( {
									preventScroll: true,
								} );
							return;
						}
						this.assigned.unshift( own.evaluation );
					}
					const running = window.EduTypingEntry.active(
						this.assigned.find( ( e ) => e.id === id ) || {}
					);
					const evaluation = this.assigned.find(
						( e ) => e.id === id
					);
					if ( running ) {
						await this.resume( running.token );
					} else if (
						evaluation &&
						! window.EduTypingEntry.available( evaluation )
					) {
						if ( this.panel ) {
							this.panel.open = true;
						}
						this.g.root.__GamePanels?.open( 'classroom' );
						this.portal
							.querySelector(
								`[data-typing-assignment-card="${ id }"] h3`
							)
							?.focus( {
								preventScroll: true,
							} );
					} else {
						await this.selectEvaluation( id );
					}
				}
			} catch ( error ) {
				if ( request !== this.assignmentRequest ) {
					return;
				}
				if ( this.evaluation && this.remote?.status === 'finished' ) {
					this.renderAssignments();
					this.g.setFeedback( error.message );
				} else {
					this.portal.innerHTML = `<p role="status">${ h( error.message ) }</p><button type="button" class="ete-student-secondary" data-typing-refresh>다시 시도</button>`;
				}
			} finally {
				if ( request === this.assignmentRequest ) {
					this.portal.setAttribute( 'aria-busy', 'false' );
				}
			}
		}
		async downloadEvaluation( id, button ) {
			if ( this.downloading ) {
				return;
			}
			this.downloading = true;
			button.disabled = true;
			const status = button.parentElement.querySelector(
				'[data-typing-download-status]'
			);
			if ( status ) {
				status.textContent = '결과 조회 중';
			}
			try {
				const data = await this.api( 'evaluations/' + id + '/self' );
				window.EduTypingEntry.downloadResult(
					data.evaluation,
					data.attempts,
					data.name
				);
				if ( status ) {
					status.textContent = 'CSV 다운로드 시작';
				}
				this.g.setFeedback( '저장된 평가 결과를 다운로드했습니다.' );
			} catch ( error ) {
				if ( status ) {
					status.textContent = error.message;
				}
				this.g.setFeedback( error.message );
			} finally {
				this.downloading = false;
				button.disabled = false;
			}
		}
		async downloadPersonal( button ) {
			if ( this.downloading || ! this.remote?.token ) {
				return;
			}
			this.downloading = true;
			button.disabled = true;
			try {
				const view = await this.api( 'runs/resume', {
					token: this.remote.token,
				} );
				if ( view.status !== 'finished' ) {
					throw Error( '검정 결과 저장을 먼저 완료하세요.' );
				}
				window.EduTypingEntry.downloadResult(
					{
						id: 'personal',
						title: '개인 검정 · ' + view.samples[ 0 ].title,
						version: view.version,
						lineEnding: view.lineEnding,
						durationSeconds: view.metrics.durationSeconds,
						minAccuracy: view.minAccuracy,
					},
					[
						{
							...view.metrics,
							version: view.version,
							status: 'finished',
							attemptNo: view.attemptNo,
							completedAt: view.completedAt,
						},
					]
				);
				this.g.setFeedback(
					'서버에 저장된 개인 검정 결과를 다운로드했습니다.'
				);
			} catch ( error ) {
				this.g.setFeedback( error.message );
			} finally {
				this.downloading = false;
				button.disabled = false;
			}
		}
		async loadLeaderboard() {
			if ( ! this.g.fields.leaderboard ) {
				return;
			}
			if ( this.evaluation ) {
				this.g.fields.leaderboard.innerHTML =
					'<p>수행평가 결과는 본인과 담당 교사만 조회합니다.</p>';
				return;
			}
			const version = this.remote?.version || VERSION,
				lineEnding = this.g.lineEndingMode(),
				sampleId =
					this.g.assessmentLevel &&
					this.g.assessmentLevel !== 'custom'
						? `tier-${ this.g.state.language }-${ this.g.assessmentLevel }`
						: this.remote?.samples?.[ 0 ]?.id ||
							this.g.state.sampleId,
				field = this.g.fields.leaderboard,
				key = version + ':' + sampleId + ':' + lineEnding,
				pager = window.EduGamesRankPager.request( field, key, () =>
					this.loadLeaderboard()
				);
			try {
				const data = await this.api( 'leaderboard', {
					version,
					level: sampleId,
					lineEnding,
					page: pager.page,
					perPage: pager.perPage,
				} );
				if (
					! window.EduGamesRankPager.accept(
						field,
						key,
						data,
						pager.ticket
					)
				) {
					return;
				}
				this.g.state.myRank = data.myRank;
				field.innerHTML =
					'<div class="oj-typing-rank-row"><span>순위</span><span>참여자 · 입력 정확도</span><span>유효 CPM</span></div>' +
					( data.leaderboard || [] )
						.map(
							( r ) =>
								`<div data-rank-row class="oj-typing-rank-row"><strong>${ r.rank }</strong><span>${ h( r.name ) } · ${ r.accuracy }%</span><b>${ cpm( r.effectiveCpm ) }</b></div>`
						)
						.join( '' );
				window.EduGamesRankPager.mount( field, key );
				this.g.renderStats();
			} catch ( error ) {
				window.EduGamesRankPager.fail( field, pager.ticket );
				this.g.setFeedback( error.message );
			}
		}
	}
	window.EduTypingVerified = {
		VERSION,
		SPACE_VERSION,
		PREVIOUS_VERSION,
		LEGACY_VERSION,
		mount: ( game ) => new Verified( game ),
		edit,
		apply,
		metrics,
		fresh,
		code,
		valid,
	};
} )();
