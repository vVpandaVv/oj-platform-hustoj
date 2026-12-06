( () => {
	'use strict';

	const esc = ( value ) =>
		String( value ?? '' ).replace(
			/[&<>"']/g,
			( char ) =>
				( {
					'&': '&amp;',
					'<': '&lt;',
					'>': '&gt;',
					'"': '&quot;',
					"'": '&#39;',
				} )[ char ]
		);
	const languageLabel = ( language ) =>
		( {
			ko: '한국어',
			en: '영어',
			korean: '한국어',
			english: '영어',
			python: 'Python',
			javascript: 'JavaScript',
			java: 'Java',
			cpp: 'C++',
			c: 'C',
		} )[ language ] || language;
	const statusLabel = ( status ) =>
		( {
			draft: '작업본',
			open: '배포됨',
			closed: '보관됨',
			absent: '미응시',
			running: '응시 중',
			finished: '완료',
		} )[ status ] ||
		status ||
		'-';
	const badge = ( status ) => {
		const tone =
			{
				open: 'success',
				finished: 'success',
				running: 'warning',
			}[ status ] || 'neutral';
		return `<span class="ojp-status-badge ojp-status-badge--${ tone }">${ esc( statusLabel( status ) ) }</span>`;
	};
	const metric = ( value, digits = 1 ) =>
		value === null ||
		value === undefined ||
		value === '' ||
		! Number.isFinite( Number( value ) )
			? '-'
			: Number( value ).toLocaleString( 'ko-KR', {
					maximumFractionDigits: digits,
				} );
	const cpm = ( value ) => metric( value, 0 );
	const rubricDefaults = {
		effectiveCpm: {
			label: '유효 CPM',
			unit: 'CPM',
			minima: [ 0, 100, 200 ],
		},
		inputAccuracy: {
			label: '입력 정확도',
			unit: '%',
			minima: [ 0, 90, 95 ],
		},
	};
	const rubricText = ( result ) =>
		result
			? `루브릭 ${ metric( result.total ) } / ${ metric( result.maximum ) }점`
			: '';
	const rubricItems = ( result ) =>
		result
			? result.criteria
					.map(
						( c ) =>
							`<div><dt>${ esc( c.label ) }</dt><dd>${ metric( c.score ) } / ${ metric( c.max_score ) }점</dd></div>`
					)
					.join( '' )
			: '';
	const accuracy = ( value ) =>
		metric( value ) === '-'
			? '-'
			: `${ Number( value ).toLocaleString( 'ko-KR', {
					maximumFractionDigits: 2,
				} ) }%`;
	const qualified = ( row ) => {
		if ( row.verificationIssue ) {
			return '<span class="ojp-status-badge ojp-status-badge--warning">전송 확인</span>';
		}
		if ( ( row.resultStatus || row.status ) !== 'finished' ) {
			return '-';
		}
		if ( row.qualified === true ) {
			return '<span class="ojp-status-badge ojp-status-badge--success">충족</span>';
		}
		if ( row.qualified === false ) {
			return '<span class="ojp-status-badge ojp-status-badge--warning">기준 미달</span>';
		}
		return '-';
	};
	// D-016 report: same four teacher sections and titles in every assessment tool.
	const reviewSections = [
		[ 'feedback', '피드백' ],
		[ 'strengths', '잘한 점' ],
		[ 'nextSteps', '다음에 해볼 것' ],
		[ 'overall', '종합 의견' ],
	];
	const bulkLabels = {
		score: '점수 일괄 승인',
		feedback: '피드백 일괄 승인',
		note: '특기사항 일괄 승인',
		publish: '결과 일괄 공개',
	};
	const singleLabels = {
		score: '점수 승인',
		feedback: '피드백 승인',
		note: '특기사항 승인',
		publish: '결과 공개',
	};
	const outcomeLabels = {
		success: '처리',
		skipped: '건너뜀',
		failed: '실패',
	};
	// D-017 report badges: 점수 · 피드백 · 특기사항 · 공개, the same four states in every assessment tool.
	const scoreBadge = ( r ) => {
		if ( r.scoreApproved ) {
			return [ 'success', '점수 승인' ];
		}
		if ( r.scoreStale ) {
			return [ 'warning', '점수 재승인 필요' ];
		}
		return [ 'neutral', '점수 미승인' ];
	};
	const feedbackBadge = ( r ) =>
		( {
			approved: [ 'success', '피드백 승인' ],
			draft: [ 'warning', '피드백 초안' ],
		} )[ r.feedbackState ] || [ 'neutral', '피드백 없음' ];
	const noteBadge = ( r ) =>
		( {
			approved: [ 'success', '특기사항 승인' ],
			draft: [ 'warning', '특기사항 초안' ],
			recheck: [ 'danger', '특기사항 재확인 필요' ],
		} )[ r.noteState ] || [ 'neutral', '특기사항 없음' ];
	const publishBadge = ( r ) =>
		( {
			published: [ 'info', '공개' ],
			changed: [ 'warning', '공개 후 수정' ],
		} )[ r.publishState ] || [ 'neutral', '미공개' ];
	const reviewBadges = ( r ) => [
		scoreBadge( r ),
		feedbackBadge( r ),
		noteBadge( r ),
		publishBadge( r ),
	];
	const reviewState = ( r ) =>
		reviewBadges( r || {} )
			.map( ( [ , label ] ) => label )
			.join( ' · ' );
	// D-017 특기사항 작성 방법 (ML 실습 기준과 같은 문구).
	const noteGuide = [
		'학생참여형 수업과 수업 연계 수행평가에서 교사가 관찰·평가한 내용만 기록합니다.',
		'성취기준에 따른 성취 특성, 참여 정도, 자기주도적 학습의 변화와 성장을 근거가 있는 범위에서 서술합니다.',
		'실제로 이해·수행한 내용과 학습 특성을 적습니다. 보고서의 자기 진술만으로 참여 태도나 성장을 단정하지 않습니다.',
		'명사형으로 종결합니다. 예: 설명함. 비교하여 분석함. 오류를 찾아 수정함. 문제 해결 과정이 체계적임.',
		'‘하였음’, ‘할 수 있음’을 일괄 금지하지 않습니다. 실제 관찰·평가 근거가 있어야 합니다.',
		'한글 표기를 원칙으로 하고 아라비아 숫자를 사용합니다. 총 500자 안에서 이 활동의 분량만 배정합니다.',
	];
	const versionShort = ( version ) =>
		( /v(\d+)$/.exec( String( version || '' ) ) || [] )[ 0 ] ||
		String( version || '' );
	const contextKey = ( item ) =>
		JSON.stringify( [ item.type, String( item.id ) ] );
	const requireArray = ( value ) => {
		if ( ! Array.isArray( value ) ) {
			throw new Error(
				'응답 형식이 올바르지 않습니다. 다시 불러와 주세요.'
			);
		}
		return value;
	};
	// Quote every cell; protect formulas even when preceded by whitespace.
	const csvCell = ( value ) => {
		let text = String( value ?? '' );
		if ( /^\s*[=+@-]|^[\t\r\n]/.test( text ) ) {
			text = "'" + text;
		}
		return '"' + text.replace( /"/g, '""' ) + '"';
	};
	class TypingEvaluations {
		constructor( root ) {
			this.root = root;
			this.config = JSON.parse( root.dataset.config );
			this.view = 'list';
			this.evaluations = [];
			const requestedShelf = new URL( location.href ).searchParams.get(
				'typingShelf'
			);
			this.listShelf = [ 'draft', 'archive' ].includes( requestedShelf )
				? requestedShelf
				: 'deployed';
			this.listPage = 1;
			this.listCounts = {};
			for ( const link of root.querySelectorAll( 'a[data-shelf]' ) ) {
				const url = new URL( location.href );
				for ( const key of [ 'evaluation', 'stage', 'typingPage' ] ) {
					url.searchParams.delete( key );
				}
				url.searchParams.set( 'typingShelf', link.dataset.shelf );
				link.href = url.href;
			}
			this.contexts = [];
			this.selectedContexts = new Map();
			this.cursor = '';
			this.contextsLoaded = false;
			this.catalogLoaded = false;
			this.contextsLoading = false;
			this.catalogLoading = false;
			this.samples = [];
			this.sampleSelections = new Map();
			this.listRequest = 0;
			this.resultsRequest = 0;
			this.attemptsRequest = 0;
			this.exportRequest = 0;
			this.page = 1;
			this.perPage = 20;
			this.resultFilters = {
				status: 'all',
				quality: 'all',
				group: '',
				search: '',
				sort: 'name',
				direction: 'asc',
			};
			this.saving = false;
			this.statusSaving = false;
			this.comparisonRequest = 0;
			this.comparisons = new Map();
			this.selected = new Set();
			this.bulkBusy = false;
			// D-017: the chosen 배포본 (a group label, '' = all groups) follows the teacher from 제출 현황 to 평가 and 보고서.
			this.deployment =
				new URL( location.href ).searchParams.get( 'deployment' ) || '';
			this.receiptFilters = {
				search: '',
				status: 'all',
			};
			this.reportRows = [];
			this.reportFilter = {
				search: '',
				state: 'all',
			};
			this.reportStudent = null;
			this.reportRequest = 0;
			this.reportDirty = {
				feedback: false,
				note: false,
			};
			this.reportLoading = false;
			this.reportSaving = false;
			root.querySelectorAll( '[data-icon]' ).forEach( ( button ) => {
				button.innerHTML = this.icon( button.dataset.icon );
				button.classList.add( 'ete-icon-button' );
			} );
			root.addEventListener( 'click', async ( event ) => {
				const headerBack = event.target.closest(
					'a[data-header-back]'
				);
				if ( headerBack && root.contains( headerBack ) ) {
					event.preventDefault();
					if ( ! ( await this.confirmReportDiscard() ) ) {
						return;
					}
					this.setView( 'list' );
					this.loadEvaluations();
					return;
				}
				const editorBack = event.target.closest(
					'a[data-editor-back]'
				);
				if ( editorBack && root.contains( editorBack ) ) {
					event.preventDefault();
					if (
						this.saving ||
						// Preserve the original blocking confirmation/error acknowledgement before continuing.
						// eslint-disable-next-line no-alert
						! window.confirm(
							'편집 중인 내용을 저장하지 않고 이동할까요?'
						)
					) {
						return;
					}
					this.editorLoading = false;
					this.editing = null;
					this.editorSource = null;
					this.setView( 'list' );
					this.loadEvaluations();
					return;
				}
				const button = event.target.closest( 'button[data-action]' );
				if ( button && root.contains( button ) && ! button.disabled ) {
					const menu = button.closest( '.ete-tool-menu' );
					if ( menu?.matches( ':popover-open' ) ) {
						menu.hidePopover();
						root.querySelector(
							'[popovertarget="' + menu.id + '"]'
						).focus( {
							preventScroll: true,
						} );
					}
					this.action( button );
				}
			} );
			root.addEventListener( 'change', ( event ) =>
				this.change( event.target )
			);
			root.addEventListener( 'input', ( event ) => {
				if (
					event.target.matches(
						'[data-min],[data-label],[data-points]'
					)
				) {
					event.target.setCustomValidity( '' );
				}
				if ( event.target.matches( '[data-result-search]' ) ) {
					window.clearTimeout( this.searchTimer );
					this.searchTimer = window.setTimeout( () => {
						this.resultFilters.search = event.target.value.trim();
						this.loadResults( 1 );
					}, 250 );
				}
				if ( event.target.matches( '[data-receipt-search]' ) ) {
					window.clearTimeout( this.searchTimer );
					this.searchTimer = window.setTimeout( () => {
						this.receiptFilters.search = event.target.value.trim();
						this.loadReceipts( 1 );
					}, 250 );
				}
				if ( event.target.matches( '[data-report-search]' ) ) {
					this.reportFilter.search = event.target.value.trim();
					this.renderReportList();
				}
				if (
					this.view === 'results' &&
					event.target.matches(
						'[data-review-field],[data-note-field]'
					)
				) {
					const part = event.target.matches( '[data-note-field]' )
						? 'note'
						: 'feedback';
					this.reportDirty[ part ] = true;
					this.message(
						part === 'note' ? 'note-status' : 'review-status',
						'저장 전 변경'
					);
					this.syncReportActions();
				}
				if ( event.target.matches( '[data-note-field=note]' ) ) {
					this.updateNoteCounter();
				}
			} );
			window.addEventListener( 'beforeunload', ( event ) => {
				if ( this.hasReportChanges() ) {
					event.preventDefault();
					event.returnValue = '';
				}
			} );
			this.field( 'comparison-dialog' )?.addEventListener(
				'close',
				() => {
					this.comparisonRequest++;
					this.root
						.querySelector( '[popovertarget="ete-result-tools"]' )
						?.focus( {
							preventScroll: true,
						} );
				}
			);
			this.field( 'attempts-section' ).addEventListener( 'close', () => {
				this.attemptsRequest++;
			} );
			this.field( 'bulk-dialog' ).addEventListener( 'close', () => {
				const done = this.bulkResolve;
				this.bulkResolve = null;
				if ( done ) {
					done( false );
				}
				const opener = this.bulkOpener;
				this.bulkOpener = null;
				if ( opener?.isConnected && ! opener.hidden ) {
					opener.focus( {
						preventScroll: true,
					} );
				}
			} );
			this.field( 'deploy-sheet' ).addEventListener( 'close', () =>
				this.sheetClosed()
			);
			this.field( 'publish-dialog' ).addEventListener( 'close', () => {
				const opener = this.field( 'publish-button' );
				if ( ! opener.hidden ) {
					opener.focus( {
						preventScroll: true,
					} );
				}
			} );
			this.field( 'create-form' ).addEventListener(
				'submit',
				( event ) => {
					event.preventDefault();
					if ( this.field( 'create-submit' ).hidden ) {
						this.action(
							this.root.querySelector(
								'[data-action="editor-next"]'
							)
						);
						return;
					}
					this.createEvaluation();
				}
			);
			const params = new URL( window.location.href ).searchParams,
				linked = params.get( 'evaluation' );
			if ( /^[1-9][0-9]{0,17}$/.test( linked || '' ) ) {
				this.openLinkedEvaluation( linked, params.get( 'stage' ) );
			} else {
				this.loadEvaluations();
			}
		}
		async openLinkedEvaluation( id, stage ) {
			const request = ++this.listRequest;
			try {
				const { evaluation } = await this.api(
					'/typing/evaluations/' + id + '/overview'
				);
				if (
					request !== this.listRequest ||
					String( evaluation.id ) !== id
				) {
					return;
				}
				this.evaluations = [ evaluation ];
				this.listShelf = ( () => {
					if ( evaluation.status === 'closed' ) {
						return 'archive';
					}
					if ( evaluation.status === 'draft' ) {
						return 'draft';
					}
					return 'deployed';
				} )();
				this.listPage =
					Number(
						new URL( location.href ).searchParams.get(
							'typingPage'
						)
					) || 1;
				if ( stage === 'results' || stage === 'evaluate' ) {
					this.openResults( id, stage );
				} else {
					this.openProject(
						id,
						[ 'deploy', 'receipts' ].includes( stage )
							? stage
							: 'overview'
					);
				}
			} catch ( error ) {
				if ( request === this.listRequest ) {
					this.field( 'evaluations' ).innerHTML = this.state(
						error.message,
						'refresh-list'
					);
				}
			}
		}
		field( name ) {
			return this.root.querySelector( `[data-field="${ name }"]` );
		}
		control( name ) {
			return this.field( 'create-form' ).elements.namedItem( name );
		}
		icon( name ) {
			if ( ! this.config.iconsUrl ) {
				return `<span aria-hidden="true">${
					{
						'arrow-left': '&#8592;',
						'arrow-right': '&#8594;',
						x: '&#215;',
						'refresh-cw': '&#8635;',
					}[ name ] || ''
				}</span>`;
			}
			return `<svg class="ete-icon" aria-hidden="true" focusable="false"><use href="${ esc( this.config.iconsUrl ) }#${ esc( name ) }"></use></svg>`;
		}
		iconButton( action, icon, label, extra = '', disabled = false ) {
			return `<button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="${ action }" title="${ esc( label ) }" aria-label="${ esc( label ) }" ${ extra } ${ disabled ? 'disabled' : '' }>${ this.icon( icon ) }</button>`;
		}
		state( text, retry = '' ) {
			return `<div class="ete-state"><p role="status">${ esc( text ) }</p>${ retry ? `<button type="button" class="ojp-button ojp-button--tinted ojp-button--small" data-action="${ retry }">다시 시도</button>` : '' }</div>`;
		}
		message( name, text = '', error = false ) {
			const element = this.field( name );
			element.textContent = text;
			element.classList.toggle( 'is-error', error );
		}
		setView( view ) {
			if ( view === 'list' ) {
				const url = new URL( location.href );
				url.searchParams.delete( 'evaluation' );
				url.searchParams.delete( 'stage' );
				url.searchParams.delete( 'typingPage' );
				url.searchParams.delete( 'deployment' );
				url.searchParams.set( 'typingShelf', this.listShelf );
				window.history.replaceState( null, '', url );
				this.deployment = '';
			} else if (
				[
					'overview',
					'receipts',
					'deploy',
					'evaluate',
					'results',
				].includes( view )
			) {
				const url = new URL( location.href );
				url.searchParams.set( 'evaluation', this.evaluation.id );
				url.searchParams.set( 'stage', view );
				if ( this.deployment ) {
					url.searchParams.set( 'deployment', this.deployment );
				} else {
					url.searchParams.delete( 'deployment' );
				}
				window.history.replaceState( null, '', url );
			}
			if ( view === 'create' ) {
				this.setEditorStage( 'criteria' );
			}
			if ( view !== 'create' ) {
				this.editorRequest = ( this.editorRequest || 0 ) + 1;
			}
			window.clearTimeout( this.searchTimer );
			this.view = view;
			if ( ! [ 'evaluate', 'results' ].includes( view ) ) {
				this.root
					.querySelectorAll( '[data-native-workflow]' )
					.forEach( ( host ) =>
						window.EduTypingWorkflow?.close( host )
					);
			}
			this.root.dataset.currentView = view;
			this.root.querySelector( '[data-assessment-steps]' ).hidden =
				view === 'list';
			this.root
				.querySelectorAll( '[data-view]' )
				.forEach( ( section ) => {
					section.hidden = section.dataset.view !== view;
				} );
			const toolbar = [
				'overview',
				'deploy',
				'receipts',
				'evaluate',
			].includes( view )
				? 'results'
				: view;
			this.root
				.querySelectorAll( '[data-view-toolbar]' )
				.forEach( ( bar ) => {
					bar.hidden = bar.dataset.viewToolbar !== toolbar;
				} );
			this.root.querySelector( '[data-project-controls]' ).hidden =
				view !== 'deploy';
			// One share bar: inline on the deploy step, inside the 결과 공개 dialog on 평가·보고서.
			const sharebar = this.field( 'sharebar' ),
				controls = this.root.querySelector( '[data-project-controls]' );
			if ( [ 'evaluate', 'results' ].includes( view ) ) {
				this.field( 'publish-share' ).append( sharebar );
			} else if ( sharebar.parentElement !== controls ) {
				controls.append( sharebar );
			}
			if ( this.field( 'deploy-sheet' ).open ) {
				this.field( 'deploy-sheet' ).close();
			}
			if ( this.field( 'publish-dialog' ).open ) {
				this.field( 'publish-dialog' ).close();
			}
			if ( this.field( 'bulk-dialog' ).open ) {
				this.field( 'bulk-dialog' ).close();
			}
			this.root.querySelector(
				'[popovertarget="ete-result-tools"]'
			).hidden = ! [ 'evaluate', 'results' ].includes( view );
			this.field( 'status-button' ).hidden = view !== 'deploy';
			this.selected.clear();
			this.reportStudent = null;
			this.reportRequest++;
			this.renderDeploymentOptions();
			this.root.querySelector(
				'[data-action="edit-evaluation"]'
			).hidden = view === 'receipts';
			const headerBack = this.root.querySelector( '[data-header-back]' );
			if ( headerBack ) {
				headerBack.hidden = toolbar !== 'results';
			}
			this.updateSteps( view === 'create' ? 'criteria' : view );
			this.field( 'receipts' ).replaceChildren();
			this.participationPanels( view );
			this.message( 'message' );
			this.resultsRequest++;
			this.exportRequest++;
			this.closeAttempts();
			const heading = this.root.querySelector(
				`[data-view-toolbar="${ toolbar }"] h2`
			);
			heading.focus( {
				preventScroll: true,
			} );
		}
		participationPanels( view ) {
			for ( const host of this.root.querySelectorAll(
				'[data-typing-participation]'
			) ) {
				host.__ojpParticipationSettings?.destroy();
				host.__ojpParticipationMonitor?.destroy();
				delete host.dataset.participationKey;
				host.hidden = true;
			}
			const evaluation = this.evaluation;
			if (
				! evaluation ||
				evaluation.participationPolicyVersion !== 1 ||
				! [ 'deploy', 'receipts' ].includes( view )
			) {
				return;
			}
			const pane = this.root.querySelector( `[data-view="${ view }"]` );
			if ( ! pane ) {
				return;
			}
			let host = pane.querySelector( '[data-typing-participation]' );
			if ( ! host ) {
				host = document.createElement( 'section' );
				host.className = 'ojp-workspace__section';
				host.dataset.typingParticipation = '';
				pane.append( host );
			}
			host.hidden = false;
			const key = `${ evaluation.id }:${ view }`;
			if ( host.dataset.participationKey === key ) {
				return;
			}
			host.replaceChildren();
			const assets = this.config.participationAssets;
			if ( ! assets || ! window.OJP?.participation ) {
				host.textContent =
					'평가 참여 규칙을 불러오지 못했습니다. 페이지를 새로 고쳐 확인하세요.';
				return;
			}
			const options = {
				scope: {
					source: 'edu-games',
					assignment: `typing:${ evaluation.id }`,
					deployment: `typing:${ evaluation.id }`,
				},
				api: assets.api,
				nonce: assets.nonce,
			};
			if ( view === 'deploy' ) {
				window.OJP.participation.mountSettings( host, options );
			} else {
				window.OJP.participation.mountMonitor( host, options );
			}
			host.dataset.participationKey = key;
		}
		updateSteps( stage ) {
			for ( const tab of this.root.querySelectorAll(
				'[data-assessment-steps] [data-stage]'
			) ) {
				const key = tab.dataset.stage;
				tab.disabled =
					this.view === 'list' ||
					( this.view === 'create' &&
						! this.editorSource &&
						! [ 'criteria', 'design' ].includes( key ) );
				if ( key === stage ) {
					tab.setAttribute( 'aria-current', 'step' );
				} else {
					tab.removeAttribute( 'aria-current' );
				}
			}
		}
		setEditorStage( stage ) {
			const form = this.field( 'create-form' );
			form.querySelectorAll( '[data-editor-pane]' ).forEach( ( pane ) => {
				pane.hidden = pane.dataset.editorPane !== stage;
			} );
			this.updateSteps( stage );
			const label = stage === 'criteria' ? '평가 기준' : '활동 설계';
			this.field( 'editor-legend' ).textContent = label;
			form.querySelector( '[data-action="editor-next"]' ).hidden =
				stage === 'design';
			this.field( 'create-submit' ).hidden = stage !== 'design';
		}
		async api( path, params = {}, body ) {
			const url = new URL( this.config.restUrl, window.location.href );
			// WordPress can supply either pretty REST URLs or ?rest_route= URLs.
			if ( url.searchParams.has( 'rest_route' ) ) {
				url.searchParams.set(
					'rest_route',
					url.searchParams.get( 'rest_route' ).replace( /\/$/, '' ) +
						path
				);
			} else {
				url.pathname = url.pathname.replace( /\/$/, '' ) + path;
			}
			Object.entries( params ).forEach( ( [ key, value ] ) =>
				url.searchParams.set( key, String( value ) )
			);
			if ( url.origin !== window.location.origin ) {
				throw new Error(
					'API 주소가 현재 사이트와 일치하지 않습니다.'
				);
			}
			const controller = new AbortController();
			// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- Finally clears the timeout after successful and rejected responses.
			const timeout = window.setTimeout(
				() => controller.abort(),
				30000
			);
			try {
				const response = await fetch( url.href, {
					method: body === undefined ? 'GET' : 'POST',
					credentials: 'same-origin',
					cache: 'no-store',
					signal: controller.signal,
					headers: {
						'X-WP-Nonce': this.config.nonce,
						Accept: 'application/json',
						...( body === undefined
							? {}
							: {
									'Content-Type': 'application/json',
								} ),
					},
					...( body === undefined
						? {}
						: {
								body: JSON.stringify( body ),
							} ),
				} );
				let data;
				try {
					data = await response.json();
				} catch {
					throw new Error(
						'서버 응답을 읽지 못했습니다. 다시 시도해 주세요.'
					);
				}
				if ( ! response.ok ) {
					throw new Error(
						typeof data?.message === 'string'
							? data.message
							: '요청을 처리하지 못했습니다. 다시 시도해 주세요.'
					);
				}
				if ( ! data || typeof data !== 'object' ) {
					throw new Error( '응답 형식이 올바르지 않습니다.' );
				}
				return data;
			} catch ( error ) {
				if ( error.name === 'AbortError' ) {
					throw new Error(
						'응답 시간이 초과되었습니다. 다시 불러와 주세요.'
					);
				}
				if ( error instanceof TypeError ) {
					throw new Error(
						'서버에 연결하지 못했습니다. 연결 상태를 확인해 주세요.'
					);
				}
				throw error;
			} finally {
				window.clearTimeout( timeout );
			}
		}
		async action( button ) {
			const action = button.dataset.action;
			if (
				Array.from(
					this.root.querySelectorAll( '[data-typing-participation]' )
				).some( ( host ) => host.__ojpParticipationSettings?.isDirty() )
			) {
				this.message(
					'message',
					'참여 규칙을 먼저 저장한 뒤 다른 단계나 배포 작업을 선택하세요.'
				);
				return;
			}
			if (
				this.view === 'results' &&
				[
					'stage',
					'back',
					'edit-evaluation',
					'copy-evaluation',
					'refresh-results',
					'retry-results',
					'retry-report',
				].includes( action ) &&
				! ( await this.confirmReportDiscard() )
			) {
				return;
			}
			if (
				action === 'stage' &&
				( this.view !== 'create' ||
					! [ 'criteria', 'design' ].includes(
						button.dataset.stage
					) )
			) {
				const stage = button.dataset.stage;
				if ( this.view === 'create' ) {
					if (
						this.saving ||
						// Preserve the original blocking confirmation/error acknowledgement before continuing.
						// eslint-disable-next-line no-alert
						! window.confirm(
							'편집 중인 내용을 저장하지 않고 이동할까요?'
						)
					) {
						return;
					}
					this.editorLoading = false;
					this.editing = null;
					this.editorSource = null;
				}
				if ( [ 'criteria', 'design' ].includes( stage ) ) {
					this.openEditor( false, stage );
				} else if ( stage === 'results' || stage === 'evaluate' ) {
					this.openResults( this.evaluation.id, stage );
				} else {
					this.openProject( this.evaluation.id, stage );
				}
				return;
			}
			if ( action === 'refresh-deployments' ) {
				return this.loadDeployments();
			}
			if ( action === 'new-deployment' ) {
				if ( this.evaluation && ! this.statusSaving ) {
					this.openDeploySheet();
				}
				return;
			}
			if ( action === 'close-deployment' ) {
				return this.closeDeployment( button );
			}
			if ( action === 'open-deployment' ) {
				this.deployment = button.dataset.group || '';
				this.openResults( this.evaluation.id, 'evaluate' );
				return;
			}
			if ( action === 'bulk-note' ) {
				return this.runBulk( 'note', button );
			}
			if ( action === 'note-save' ) {
				return this.saveNote( button );
			}
			if (
				[
					'approve-score',
					'approve-feedback',
					'approve-note',
					'publish-one',
				].includes( action )
			) {
				return this.runSingle(
					action === 'publish-one' ? 'publish' : action.slice( 8 ),
					button
				);
			}
			if ( action === 'student-prev' || action === 'student-next' ) {
				return this.stepStudent( action === 'student-next' ? 1 : -1 );
			}
			if ( action === 'report-student' ) {
				return this.selectReportStudent(
					Number( button.dataset.userId ),
					true
				);
			}
			if ( action === 'report-prev' || action === 'report-next' ) {
				return this.stepReportStudent(
					action === 'report-next' ? 1 : -1
				);
			}
			if ( action === 'retry-report' ) {
				return this.loadReport();
			}
			if ( action === 'receipt-page' ) {
				return this.loadReceipts( Number( button.dataset.page ) );
			}
			if ( action === 'refresh-receipts' ) {
				return this.loadReceipts( this.receiptPage || 1 );
			}
			if ( action === 'original' ) {
				return this.toggleOriginal( button );
			}
			if ( action === 'editor-next' || action === 'stage' ) {
				const stage =
					action === 'editor-next' ? 'design' : button.dataset.stage;
				if (
					stage === 'design' &&
					( ! this.validateRubric() ||
						! this.field( 'create-form' ).reportValidity() )
				) {
					return;
				}
				this.setEditorStage( stage );
				if ( action === 'editor-next' ) {
					this.root.querySelector( '[data-stage="design"]' ).focus( {
						preventScroll: true,
					} );
				}
				return;
			}
			if ( action === 'new' ) {
				this.editing = null;
				this.editorSource = null;
				this.editorLoading = false;
				this.contexts = this.contexts.filter(
					( item ) => item.type === 'group'
				);
				this.field( 'create-form' ).reset();
				this.setRubric( [] );
				this.selectedContexts.clear();
				this.sampleSelections.clear();
				this.setView( 'create' );
				if ( ! this.contextsLoaded ) {
					this.loadContexts();
				}
				if ( ! this.catalogLoaded ) {
					this.loadCatalog();
				}
				this.renderContexts();
				this.renderSamples();
				this.configureEditor();
				this.updateCreateButton();
			}
			if ( action === 'cancel-create' ) {
				const id = this.editorSource;
				this.editing = null;
				this.editorSource = null;
				this.editorLoading = false;
				if ( id ) {
					const view = this.editorReturnView || 'overview';
					if (
						[ 'overview', 'receipts', 'deploy' ].includes( view )
					) {
						this.openProject( id, view );
					} else {
						this.openResults(
							id,
							view === 'evaluate' ? 'evaluate' : 'results'
						);
					}
				} else {
					this.setView( 'list' );
					this.loadEvaluations();
				}
			}
			if ( action === 'back' ) {
				this.setView( 'list' );
				this.loadEvaluations();
			}
			if (
				action === 'edit-evaluation' ||
				action === 'copy-evaluation'
			) {
				this.openEditor( action === 'copy-evaluation' );
			}
			if ( action === 'refresh-list' ) {
				this.loadEvaluations();
			}
			if ( action === 'list-page' ) {
				this.loadEvaluations( Number( button.dataset.page ) );
			}
			if ( action === 'retry-contexts' || action === 'more-contexts' ) {
				this.loadContexts();
			}
			if ( action === 'retry-catalog' ) {
				this.loadCatalog();
			}
			if ( action === 'refresh-results' || action === 'retry-results' ) {
				if ( this.view === 'results' ) {
					this.loadReport();
				} else {
					this.loadResults( this.page );
				}
			}
			if ( action === 'page' ) {
				this.loadResults( Number( button.dataset.page ) );
			}
			if ( action === 'change-status' ) {
				if ( this.evaluation?.status === 'open' ) {
					this.changeStatus();
				} else if ( this.evaluation && ! this.statusSaving ) {
					this.openDeploySheet();
				}
			}
			if (
				action === 'change-targets' &&
				this.evaluation &&
				! this.statusSaving
			) {
				this.openDeploySheet();
			}
			if ( action === 'open-targets' ) {
				this.openTargetSheet();
			}
			if (
				action === 'cancel-deploy' &&
				this.field( 'deploy-sheet' ).open
			) {
				this.field( 'deploy-sheet' ).close();
			}
			if (
				action === 'confirm-deploy' &&
				this.field( 'deploy-sheet' ).open
			) {
				this.confirmSheet();
			}
			if ( action === 'publish-results' ) {
				this.openPublish();
			}
			if (
				action === 'bulk-score' ||
				action === 'bulk-feedback' ||
				action === 'bulk-publish'
			) {
				this.runBulk( action.slice( 5 ), button );
			}
			if ( action === 'print-reports' ) {
				this.printReports( button );
			}
			if ( action === 'clear-selection' ) {
				this.selected.clear();
				this.root
					.querySelectorAll(
						'[data-select-user],[data-select-page],[data-select-report],[data-select-report-all]'
					)
					.forEach( ( input ) => {
						input.checked = false;
						input.indeterminate = false;
					} );
				this.updateBulkCount();
				( this.view === 'results'
					? this.root.querySelector( '[data-action=print-reports]' )
					: this.root.querySelector( '[data-action=bulk-score]' )
				).focus( {
					preventScroll: true,
				} );
			}
			if ( action === 'bulk-confirm' && this.bulkResolve ) {
				const done = this.bulkResolve;
				this.bulkResolve = null;
				done( true );
			}
			if ( action === 'bulk-cancel' ) {
				this.field( 'bulk-dialog' ).close();
			}
			if ( action === 'review-save' ) {
				this.saveReview( button );
			}
			if ( action === 'close-publish' ) {
				this.field( 'publish-dialog' ).close();
			}
			if ( action === 'export' ) {
				this.exportCsv();
			}
			if ( action === 'copy-student-link' ) {
				this.copyStudentLink();
			}
			if ( action === 'result-status' ) {
				this.resultFilters.status = button.dataset.status;
				this.loadResults( 1 );
			}
			if ( action === 'result-sort' ) {
				const key = button.dataset.sort;
				this.resultFilters.direction = ( () => {
					if ( this.resultFilters.sort === key ) {
						if ( this.resultFilters.direction === 'asc' ) {
							return 'desc';
						}
						return 'asc';
					}
					if ( [ 'cpm', 'accuracy' ].includes( key ) ) {
						return 'desc';
					}
					return 'asc';
				} )();
				this.resultFilters.sort = key;
				this.loadResults( 1 );
			}
			if ( action === 'reset-filters' ) {
				window.clearTimeout( this.searchTimer );
				this.resultFilters = {
					status: 'all',
					quality: 'all',
					group: this.deployment,
					search: '',
					sort: 'name',
					direction: 'asc',
				};
				this.root.querySelector( '[data-result-search]' ).value = '';
				this.loadResults( 1 );
			}
			if (
				action === 'sample-up' ||
				action === 'sample-down' ||
				action === 'remove-sample'
			) {
				this.moveSample( button.dataset.id, action );
			}
			if ( action === 'rubric-add' || action === 'rubric-remove' ) {
				const field = button.closest( '[data-rubric-metric]' );
				if ( ! field || this.editing?.started ) {
					return;
				}
				const levels = field.querySelector( '[data-levels]' );
				if ( action === 'rubric-add' ) {
					levels.insertAdjacentHTML(
						'beforeend',
						this.levelInputs(
							field.dataset.rubricMetric,
							'',
							'',
							false
						)
					);
					levels.lastElementChild.querySelector( 'input' ).focus( {
						preventScroll: true,
					} );
				} else {
					button.closest( '[data-level]' ).remove();
					field.querySelector( '[data-action=rubric-add]' ).focus( {
						preventScroll: true,
					} );
				}
				field.querySelector( '[data-action=rubric-add]' ).disabled =
					levels.childElementCount >= 100;
			}
			if ( action === 'attempts' ) {
				this.loadAttempts( button.dataset.userId, button.dataset.name );
			}
			if ( action === 'retry-attempts' && this.student ) {
				this.loadAttempts( this.student.id, this.student.name );
			}
			if ( action === 'close-attempts' ) {
				this.closeAttempts();
			}
			if ( action === 'compare' ) {
				this.openComparison();
			}
			if ( action === 'close-comparison' ) {
				this.field( 'comparison-dialog' ).close();
			}
			if ( action === 'export-comparison' ) {
				this.exportComparison();
			}
		}
		change( input ) {
			if ( input.matches( '[data-rubric-enable]' ) ) {
				const field = input.closest( '[data-rubric-metric]' ),
					editor = field.querySelector( 'fieldset' ),
					key = field.dataset.rubricMetric;
				if ( input.checked && ! editor.childElementCount ) {
					this.fillCriterion( editor, key, {
						label: rubricDefaults[ key ].label,
						levels: rubricDefaults[ key ].minima.map(
							( min, i ) => ( {
								min,
								points: [ 0, 3, 5 ][ i ],
							} )
						),
					} );
				}
				editor.disabled = editor.hidden = ! input.checked;
			}
			if ( input.matches( '[data-select-user]' ) ) {
				const id = Number( input.dataset.selectUser );
				if ( input.checked ) {
					this.selected.add( id );
				} else {
					this.selected.delete( id );
				}
				this.updateBulkCount();
			}
			if ( input.matches( '[data-select-page]' ) ) {
				this.root
					.querySelectorAll( '[data-select-user]' )
					.forEach( ( box ) => {
						box.checked = input.checked;
						const id = Number( box.dataset.selectUser );
						if ( input.checked ) {
							this.selected.add( id );
						} else {
							this.selected.delete( id );
						}
					} );
				this.updateBulkCount();
			}
			if ( input.matches( '[data-select-report]' ) ) {
				const id = Number( input.dataset.selectReport );
				if ( input.checked ) {
					this.selected.add( id );
				} else {
					this.selected.delete( id );
				}
				this.updateBulkCount();
			}
			if ( input.matches( '[data-select-report-all]' ) ) {
				for ( const row of this.visibleReportRows() ) {
					if ( input.checked ) {
						this.selected.add( Number( row.userId ) );
					} else {
						this.selected.delete( Number( row.userId ) );
					}
				}
				this.renderReportList();
				this.updateBulkCount();
			}
			if (
				input.matches( '[data-publish-option]' ) &&
				this.publishPreview
			) {
				this.publishPreview();
			}
			if ( input.matches( '[data-deployment-select]' ) ) {
				this.setDeployment( input.value );
			}
			if ( input.matches( '[data-receipt-status]' ) ) {
				this.receiptFilters.status = input.value;
				this.loadReceipts( 1 );
			}
			if ( input.matches( '[data-report-filter]' ) ) {
				this.reportFilter.state = input.value;
				this.renderReportList();
			}
			if ( input.matches( '[data-result-quality]' ) ) {
				this.resultFilters.quality = input.value;
				this.loadResults( 1 );
			}
			if ( input.matches( '[data-result-order]' ) ) {
				[ this.resultFilters.sort, this.resultFilters.direction ] =
					input.value.split( ':' );
				this.loadResults( 1 );
			}
			if ( input.matches( '[data-per-page]' ) ) {
				this.perPage = Number( input.value );
				this.loadResults( 1 );
			}
			if ( input.name === 'language' ) {
				this.renderSamples();
				this.updateCreateButton();
			}
			if ( input.name === 'opensLocal' || input.name === 'closesLocal' ) {
				this.updateSheetDetails();
			}
			if ( input.matches( '[data-context-index]' ) ) {
				const item =
					this.contexts[ Number( input.dataset.contextIndex ) ];
				if ( item ) {
					if ( input.checked ) {
						this.selectedContexts.set( contextKey( item ), item );
					} else {
						this.selectedContexts.delete( contextKey( item ) );
					}
					this.field( 'context-count' ).textContent =
						`${ this.selectedContexts.size }개 선택`;
					this.updateSheetDetails();
					this.updateCreateButton();
				}
			}
			if ( input.matches( '[data-sample-id]' ) ) {
				const ids = this.selectedSamples();
				const id = input.dataset.sampleId;
				this.sampleSelections.set(
					this.control( 'language' ).value,
					input.checked
						? [ ...ids.filter( ( value ) => value !== id ), id ]
						: ids.filter( ( value ) => value !== id )
				);
				this.renderSamples( id );
				this.updateCreateButton();
			}
			if ( input.matches( '[data-page-input]' ) ) {
				const pages =
					Number( this.resultsData?.pagination.totalPages ) || 1;
				if (
					input.checkValidity() &&
					Number( input.value ) >= 1 &&
					Number( input.value ) <= pages
				) {
					this.loadResults( Number( input.value ) );
				} else {
					input.reportValidity();
					input.value = String( this.page );
				}
			}
		}
		async loadEvaluations( page = this.listPage ) {
			const request = ++this.listRequest;
			const container = this.field( 'evaluations' );
			const button = this.root.querySelector(
				'[data-action="refresh-list"]'
			);
			container.setAttribute( 'aria-busy', 'true' );
			container.innerHTML =
				this.state( '평가 목록을 불러오는 중입니다.' );
			button.disabled = true;
			try {
				const data = await this.api( '/typing/evaluations', {
					shelf: this.listShelf,
					page,
					perPage: 20,
				} );
				if ( request !== this.listRequest ) {
					return;
				}
				this.evaluations = requireArray( data.evaluations );
				this.listCounts = data.shelfCounts;
				this.listPagination = data.pagination;
				this.listPage = data.pagination?.page || 1;
				this.renderEvaluations();
			} catch ( error ) {
				if ( request === this.listRequest ) {
					container.innerHTML = this.state(
						error.message,
						'refresh-list'
					);
				}
			} finally {
				if ( request === this.listRequest ) {
					container.setAttribute( 'aria-busy', 'false' );
					button.disabled = false;
				}
			}
		}
		renderEvaluations() {
			this.root.querySelectorAll( 'a[data-shelf]' ).forEach( ( link ) => {
				const on = link.dataset.shelf === this.listShelf;
				if ( on ) {
					link.setAttribute( 'aria-current', 'page' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
				link.classList.toggle( 'is-active', on );
				link.querySelector( 'b' ).textContent = String(
					this.listCounts[ link.dataset.shelf ]
				);
			} );
			const pager = this.field( 'list-pagination' ),
				p = this.listPagination;
			pager.hidden = ! p || p.totalPages <= 1;
			pager.innerHTML =
				p && p.totalPages > 1
					? `<button type="button" data-action="list-page" data-page="${ p.page - 1 }" ${ p.page <= 1 ? 'disabled' : '' } aria-label="평가 목록 이전 페이지">${ this.icon( 'arrow-left' ) }</button><span>${ p.page } / ${ p.totalPages } · ${ p.total }개</span><button type="button" data-action="list-page" data-page="${ p.page + 1 }" ${ p.page >= p.totalPages ? 'disabled' : '' } aria-label="평가 목록 다음 페이지">${ this.icon( 'arrow-right' ) }</button>`
					: '';
			const labels = [
				'평가명',
				'대상 그룹',
				'새 응시 기간',
				'제출 현황',
				'바로가기',
			];
			this.field( 'evaluations' ).innerHTML = this.evaluations.length
				? this.labeledList(
						labels,
						this.evaluations.map( ( item ) => {
							const share = window.OJAssessmentShare
								? `<button type="button" class="ojp-button ojp-button--plain" data-oj-share-kind="edu-games-typing" data-oj-share-ref="${ esc( item.id ) }">평가 다운로드</button>`
								: '';
							const report =
								item.status === 'draft'
									? ''
									: this.projectLink(
											item,
											'results',
											'보고서'
										);
							return {
								values: [
									this.projectLink(
										item,
										'overview',
										item.title
									),
									`${ esc( ( item.contextLabels || [] ).join( ', ' ) || '미배정' ) } · ${ metric( item.targetCount ) }명`,
									esc( this.windowText( item ) ),
									this.projectLink(
										item,
										'receipts',
										`제출 ${ metric( item.submittedCount ) }명`
									),
									`<div class="ete-project-links">${ this.projectLink( item, 'deploy', '배포' ) }${ report }${ share }</div>`,
								],
							};
						} ),
						'평가 목록',
						'ete-project-list'
					)
				: this.state( '이 보관함에 평가가 없습니다.' );
		}
		windowText( item ) {
			if (
				( item.opensAt ?? null ) === null &&
				( item.closesAt ?? null ) === null
			) {
				return '수동 배포 · 수동 마감';
			}
			const stamp = ( n ) =>
				this.siteTime( new Date( n * 1000 ).toISOString() );
			return (
				( ( item.opensAt ?? null ) !== null
					? stamp( item.opensAt )
					: '배포 시' ) +
				' ~ ' +
				( ( item.closesAt ?? null ) !== null
					? stamp( item.closesAt )
					: '수동 마감' )
			);
		}
		labeledList( labels, rows, name, kind = 'ete-receipts' ) {
			const head = `<div class="ete-receipt-columns" aria-hidden="true">${ labels.map( ( label ) => `<span>${ label }</span>` ).join( '' ) }</div>`;
			return (
				head +
				`<ul class="ete-records ${ kind }" role="list" aria-label="${ name }">${ rows
					.map( ( { values, detail = '' } ) => {
						const cells = values
							.map(
								( v, i ) =>
									`<div><dt>${ labels[ i ] }</dt><dd>${ v }</dd></div>`
							)
							.join( '' );
						return `<li><dl class="ete-receipt-line">${ cells }</dl>${ detail }</li>`;
					} )
					.join( '' ) }</ul>`
			);
		}
		async loadContexts() {
			if ( this.contextsLoading ) {
				return this.contextsTask;
			}
			if ( this.contextsLoaded && ! this.cursor ) {
				return;
			}
			this.contextsLoading = true;
			const container = this.field( 'contexts' );
			const more = this.root.querySelector(
				'[data-action="more-contexts"]'
			);
			container.setAttribute( 'aria-busy', 'true' );
			more.disabled = true;
			if ( ! this.contexts.length ) {
				container.innerHTML =
					this.state( '담당 그룹을 불러오는 중입니다.' );
			}
			this.message( 'contexts-message' );
			try {
				this.contextsTask = this.api( '/reports/contexts', {
					cursor: this.cursor,
					type: 'group',
				} );
				const data = await this.contextsTask;
				const items = requireArray( data.items ).filter(
					( item ) => item.type === 'group'
				);
				const seen = new Set( this.contexts.map( contextKey ) );
				items.forEach( ( item ) => {
					if ( ! seen.has( contextKey( item ) ) ) {
						this.contexts.push( item );
						seen.add( contextKey( item ) );
					}
				} );
				const next = String( data.nextCursor ?? '' );
				if ( next !== '' && String( next ) === String( this.cursor ) ) {
					throw new Error(
						'다음 그룹을 불러오지 못했습니다. 다시 시도해 주세요.'
					);
				}
				this.cursor = next;
				this.contextsLoaded = true;
				this.renderContexts();
				more.hidden = this.cursor === '';
			} catch ( error ) {
				if ( ! this.contexts.length ) {
					container.innerHTML = this.state(
						error.message,
						'retry-contexts'
					);
				} else {
					this.message( 'contexts-message', error.message, true );
				}
				more.hidden = ! this.contexts.length;
			} finally {
				this.contextsLoading = false;
				container.setAttribute( 'aria-busy', 'false' );
				more.disabled = false;
				this.updateCreateButton();
			}
		}
		renderContexts() {
			const source =
				this.sheet?.mode === 'deploy' ? this.sheet.data : this.editing;
			const previous = source?.evaluation.contexts || [];
			const fixed = new Set(
				source?.started ||
					previous.some( ( item ) => item.type === 'class' )
					? previous.map( contextKey )
					: []
			);
			// D-017: groups this open evaluation is already deployed to are marked 배포 중.
			const live = new Set(
				this.sheet?.mode === 'deploy' &&
					source?.evaluation.status === 'open'
					? previous.map( contextKey )
					: []
			);
			this.field( 'contexts' ).innerHTML = this.contexts.length
				? this.contexts
						.map(
							( item, index ) =>
								`<label class="ete-check-row"><input type="checkbox" data-context-index="${ index }" ${ this.selectedContexts.has( contextKey( item ) ) ? 'checked' : '' } ${ fixed.has( contextKey( item ) ) ? 'disabled' : '' }><span>${ esc( item.label ) }${ ( () => {
									if ( live.has( contextKey( item ) ) ) {
										return ' · 배포 중';
									}
									if ( fixed.has( contextKey( item ) ) ) {
										return ' · 기존 대상';
									}
									return '';
								} )() }${ item.type === 'class' ? ' <span class="ojp-badge ojp-badge--warning">이전 수업 대상</span>' : '' }</span></label>`
						)
						.join( '' )
				: this.state( '담당 그룹이 없습니다.' );
			this.field( 'context-count' ).textContent =
				`${ this.selectedContexts.size }개 선택`;
			this.updateTargetSummary();
			this.updateSheetDetails();
		}
		selectionText() {
			const labels = [ ...this.selectedContexts.values() ].map(
				( item ) => item.label
			);
			return labels.length > 2
				? `${ labels.slice( 0, 2 ).join( ', ' ) } 외 ${ labels.length - 2 }개`
				: labels.join( ', ' );
		}
		periodText() {
			const opens = this.control( 'opensLocal' ).value,
				closes = this.control( 'closesLocal' ).value,
				show = ( value ) => value.replace( 'T', ' ' );
			if ( ! opens && ! closes ) {
				return '직접 열고 마감';
			}
			return (
				( opens ? show( opens ) : '배포 시' ) +
				' ~ ' +
				( closes ? show( closes ) : '직접 마감' )
			);
		}
		updateTargetSummary() {
			const summary = this.field( 'target-summary' );
			if ( ! summary || this.sheet?.mode === 'deploy' ) {
				return;
			}
			const button = this.field( 'targets-button' );
			const text = this.selectionText();
			summary.textContent = text
				? `그룹 ${ this.selectedContexts.size }개: ${ text } · 기간: ${ this.periodText() }`
				: '그룹을 고르지 않았습니다.';
			button.textContent = text ? '배포 대상 바꾸기' : '배포 대상 고르기';
		}
		updateSheetDetails() {
			if ( ! this.sheet ) {
				return;
			}
			const text = this.selectionText();
			const lines = [
				text
					? `그룹 ${ this.selectedContexts.size }개: ${ text }`
					: '그룹을 하나 이상 고르세요.',
				`기간: ${ this.periodText() }`,
			];
			if ( this.sheet.mode === 'deploy' ) {
				const status =
					this.sheet.data?.evaluation.status ||
					this.evaluation?.status;
				lines.push(
					( () => {
						if ( status === 'draft' ) {
							return '배포하면 고른 그룹 학생에게 평가가 보입니다. 학생 결과는 응시가 끝나면 자동 채점되어 본인에게 바로 보입니다.';
						}
						if ( status === 'closed' ) {
							return '다시 열면 고른 그룹 학생이 남은 횟수 안에서 새로 응시할 수 있습니다.';
						}
						return '저장하면 추가한 그룹 학생에게도 평가가 보입니다. 기존 응시 기록은 그대로입니다.';
					} )()
				);
			} else {
				lines.push( '편집 화면의 저장을 눌러야 작업본에 반영됩니다.' );
			}
			this.field( 'deploy-details' ).textContent = lines.join( ' · ' );
			this.field( 'deploy-confirm' ).disabled =
				!! this.sheet.loading ||
				!! this.sheet.saving ||
				! this.selectedContexts.size;
		}
		sheetSnapshot() {
			return {
				selected: new Map( this.selectedContexts ),
				opens: this.control( 'opensLocal' ).value,
				closes: this.control( 'closesLocal' ).value,
			};
		}
		openTargetSheet() {
			if ( this.view !== 'create' || this.field( 'deploy-sheet' ).open ) {
				return;
			}
			this.sheet = {
				mode: 'editor',
				snapshot: this.sheetSnapshot(),
			};
			this.field( 'deploy-sheet-title' ).textContent = '배포 대상과 기간';
			this.field( 'deploy-confirm' ).textContent = '확인';
			this.message( 'deploy-message' );
			this.renderContexts();
			this.field( 'deploy-sheet' ).showModal();
			if ( ! this.contextsLoaded ) {
				this.loadContexts();
			}
		}
		async openDeploySheet() {
			const item = this.evaluation;
			if ( ! item || this.field( 'deploy-sheet' ).open ) {
				return;
			}
			const request = ( this.sheetRequest || 0 ) + 1;
			this.sheetRequest = request;
			this.sheet = {
				mode: 'deploy',
				loading: true,
				id: item.id,
			};
			this.selectedContexts.clear();
			this.contexts = [];
			this.contextsLoaded = false;
			this.cursor = '';
			for ( const name of [ 'opensLocal', 'closesLocal' ] ) {
				this.control( name ).value = '';
			}
			this.field( 'deploy-sheet-title' ).textContent =
				`${ item.title } 배포`;
			this.field( 'deploy-confirm' ).textContent = ( () => {
				if ( item.status === 'open' ) {
					return '저장';
				}
				if ( item.status === 'closed' ) {
					return '다시 열기';
				}
				return '배포';
			} )();
			this.message( 'deploy-message', '배포 설정을 불러오는 중입니다.' );
			this.renderContexts();
			this.field( 'deploy-sheet' ).showModal();
			try {
				const [ data ] = await Promise.all( [
					this.api( '/typing/evaluations/' + item.id + '/edit' ),
					this.loadContexts(),
				] );
				if (
					request !== this.sheetRequest ||
					! this.field( 'deploy-sheet' ).open
				) {
					return;
				}
				if ( ! data.evaluation || ! data.revision ) {
					throw Error( '배포 설정을 읽지 못했습니다.' );
				}
				this.sheet.data = data;
				for ( const ref of data.evaluation.contexts || [] ) {
					const current = this.contexts.find(
						( c ) => contextKey( c ) === contextKey( ref )
					);
					if ( ! current ) {
						this.contexts.push( ref );
					}
					this.selectedContexts.set(
						contextKey( ref ),
						current || ref
					);
				}
				this.control( 'opensLocal' ).value =
					data.evaluation.opensLocal || '';
				this.control( 'closesLocal' ).value =
					data.evaluation.closesLocal || '';
				this.message( 'deploy-message' );
			} catch ( error ) {
				if ( request === this.sheetRequest ) {
					this.message( 'deploy-message', error.message, true );
				}
			} finally {
				if ( request === this.sheetRequest && this.sheet ) {
					this.sheet.loading = false;
					this.renderContexts();
				}
			}
		}
		sheetClosed() {
			const sheet = this.sheet;
			this.sheetRequest = ( this.sheetRequest || 0 ) + 1;
			if ( ! sheet ) {
				return;
			}
			if (
				sheet.mode === 'editor' &&
				! sheet.confirmed &&
				sheet.snapshot
			) {
				this.selectedContexts = sheet.snapshot.selected;
				this.control( 'opensLocal' ).value = sheet.snapshot.opens;
				this.control( 'closesLocal' ).value = sheet.snapshot.closes;
			}
			this.sheet = null;
			if ( sheet.mode === 'editor' ) {
				this.renderContexts();
				this.updateCreateButton();
			} else {
				this.selectedContexts.clear();
				for ( const name of [ 'opensLocal', 'closesLocal' ] ) {
					this.control( name ).value = '';
				}
				this.contexts = [];
				this.contextsLoaded = false;
				this.cursor = '';
			}
		}
		async confirmSheet() {
			const sheet = this.sheet;
			if ( ! sheet || sheet.loading || sheet.saving ) {
				return;
			}
			if ( ! this.selectedContexts.size ) {
				this.message(
					'deploy-message',
					'그룹을 하나 이상 고르세요.',
					true
				);
				return;
			}
			const opens = this.control( 'opensLocal' ),
				closes = this.control( 'closesLocal' );
			if ( ! opens.reportValidity() || ! closes.reportValidity() ) {
				return;
			}
			if ( sheet.mode === 'editor' ) {
				sheet.confirmed = true;
				this.field( 'deploy-sheet' ).close();
				this.field( 'targets-button' ).focus( {
					preventScroll: true,
				} );
				return;
			}
			const data = sheet.data;
			if ( ! data ) {
				return;
			}
			const item = data.evaluation,
				keys = ( list ) => list.map( contextKey ).sort().join( '|' );
			const changed =
				keys( [ ...this.selectedContexts.values() ] ) !==
					keys( item.contexts || [] ) ||
				opens.value !== ( item.opensLocal || '' ) ||
				closes.value !== ( item.closesLocal || '' );
			sheet.saving = true;
			this.updateSheetDetails();
			this.message(
				'deploy-message',
				changed
					? '배포 대상을 저장하는 중입니다.'
					: '배포하는 중입니다.'
			);
			try {
				if ( changed ) {
					// Same edit contract as the editor; only groups and period differ from the saved evaluation.
					const body = {
						title: item.title,
						language: item.language,
						durationSeconds: Number( item.durationSeconds ),
						minAccuracy: Number( item.minAccuracy ),
						maxAttempts: Number( item.maxAttempts ),
						lineEnding: item.lineEnding || 'enter',
						version: item.version,
						sampleIds: item.sampleIds,
						opensLocal: opens.value,
						closesLocal: closes.value,
						revision: data.revision,
						contexts: [ ...this.selectedContexts.values() ].map(
							( { type, id, label, revision } ) => ( {
								type,
								id,
								label,
								revision,
							} )
						),
					};
					const saved = await this.api(
						'/typing/evaluations/' + item.id + '/edit',
						{},
						body
					);
					if ( saved.evaluation?.id === undefined ) {
						throw new Error(
							'저장 결과를 확인하지 못했습니다. 다시 열어 주세요.'
						);
					}
					this.upsertEvaluation( saved.evaluation );
					if ( String( this.evaluation?.id ) === String( item.id ) ) {
						this.evaluation = {
							...this.evaluation,
							...saved.evaluation,
						};
						this.renderEvaluation();
					}
				}
				sheet.saving = false;
				const reopen =
					String( this.evaluation?.id ) === String( item.id ) &&
					this.evaluation.status !== 'open';
				this.field( 'deploy-sheet' ).close();
				if ( reopen ) {
					await this.changeStatus();
				} else {
					this.message( 'message', '배포 대상을 저장했습니다.' );
					if ( this.view === 'deploy' ) {
						this.loadDeployments();
					}
				}
			} catch ( error ) {
				sheet.saving = false;
				this.message( 'deploy-message', error.message, true );
				this.updateSheetDetails();
			}
		}
		openPublish() {
			const item = this.evaluation;
			if ( ! item || item.status === 'draft' ) {
				return;
			}
			const rule =
				' 선생님 피드백(피드백·잘한 점·다음에 해볼 것·종합 의견)은 점수 승인과 피드백 승인을 마친 뒤 결과 일괄 공개한 학생에게만 보입니다.';
			this.field( 'publish-state' ).textContent =
				( item.status === 'closed'
					? '마감된 평가입니다. 응시를 마친 학생은 보관함에서 자동 채점된 자기 결과(유효 CPM·입력 정확도·판정)를 계속 봅니다.'
					: '공개 중: 응시를 마친 학생은 자동 채점된 자기 결과(유효 CPM·입력 정확도·판정)를 바로 봅니다. 다른 학생의 기록은 보이지 않습니다. 참여 링크로 학생에게 평가와 내 결과 위치를 안내하세요.' ) +
				rule;
			this.field( 'publish-dialog' ).showModal();
			this.root.querySelector( '#ete-publish-title' ).focus( {
				preventScroll: true,
			} );
		}
		async loadCatalog() {
			if ( this.catalogLoading ) {
				return this.catalogTask;
			}
			this.catalogLoading = true;
			const container = this.field( 'samples' );
			container.setAttribute( 'aria-busy', 'true' );
			container.innerHTML =
				this.state( '평가 지문을 불러오는 중입니다.' );
			this.message( 'samples-message' );
			try {
				this.catalogTask = this.api( '/typing/catalog' );
				const data = await this.catalogTask;
				this.samples = requireArray( data.samples );
				const languages = [
					...new Set(
						this.samples.map( ( sample ) => sample.language )
					),
				];
				this.control( 'language' ).innerHTML = languages.length
					? languages
							.map(
								( language ) =>
									`<option value="${ esc( language ) }">${ esc( languageLabel( language ) ) }</option>`
							)
							.join( '' )
					: '<option value="">사용 가능한 언어 없음</option>';
				this.control( 'language' ).disabled = ! languages.length;
				if ( languages.includes( 'ko' ) ) {
					this.control( 'language' ).value = 'ko';
				}
				this.catalogLoaded = true;
				this.renderSamples();
			} catch ( error ) {
				container.innerHTML = this.state(
					error.message,
					'retry-catalog'
				);
			} finally {
				this.catalogLoading = false;
				container.setAttribute( 'aria-busy', 'false' );
				this.updateCreateButton();
			}
		}
		selectedSamples() {
			return (
				this.sampleSelections.get( this.control( 'language' ).value ) ||
				[]
			);
		}
		renderSamples( focusId ) {
			const language = this.control( 'language' ).value;
			const samples = this.samples.filter(
				( sample ) => sample.language === language
			);
			const ids = this.selectedSamples();
			if ( this.editing?.started ) {
				this.field( 'samples' ).innerHTML = ids
					.map(
						( id, index ) =>
							`<div class="ete-check-row"><span>${ index + 1 }. ${ esc( samples.find( ( s ) => s.id === id )?.title || id ) }</span></div>`
					)
					.join( '' );
				this.field( 'sample-count' ).textContent =
					`${ ids.length }개 고정`;
				this.field( 'sample-order' ).replaceChildren();
				return;
			}
			this.field( 'samples' ).innerHTML = samples.length
				? samples
						.map(
							( sample ) =>
								`<label class="ete-check-row"><input type="checkbox" data-sample-id="${ esc( sample.id ) }" ${ ids.includes( String( sample.id ) ) ? 'checked' : '' }><span>${ esc( sample.title ) }</span></label>`
						)
						.join( '' )
				: this.state( '이 언어의 평가 지문이 없습니다.' );
			this.field( 'sample-count' ).textContent = `${ ids.length }개 선택`;
			this.field( 'sample-order' ).innerHTML = ids.length
				? `<h3>출제 순서</h3><ol>${ ids
						.map( ( id, index ) => {
							const sample = samples.find(
								( item ) => String( item.id ) === id
							);
							const title = sample?.title || id;
							return `<li><span class="ete-order-title">${ esc( title ) }</span><span class="ete-actions">${ this.iconButton( 'sample-up', 'arrow-left', `${ title } 위로`, `data-id="${ esc( id ) }"`, index === 0 ) }${ this.iconButton( 'sample-down', 'arrow-right', `${ title } 아래로`, `data-id="${ esc( id ) }"`, index === ids.length - 1 ) }${ this.iconButton( 'remove-sample', 'x', `${ title } 선택 해제`, `data-id="${ esc( id ) }"` ) }</span></li>`;
						} )
						.join( '' ) }</ol>`
				: '';
			if ( focusId !== undefined ) {
				[ ...this.field( 'samples' ).querySelectorAll( 'input' ) ]
					.find( ( input ) => input.dataset.sampleId === focusId )
					?.focus( {
						preventScroll: true,
					} );
			}
		}
		moveSample( id, action ) {
			const ids = [ ...this.selectedSamples() ];
			const index = ids.indexOf( id );
			if ( index < 0 ) {
				return;
			}
			if ( action === 'remove-sample' ) {
				ids.splice( index, 1 );
			} else {
				const next = index + ( action === 'sample-up' ? -1 : 1 );
				if ( next < 0 || next >= ids.length ) {
					return;
				}
				[ ids[ index ], ids[ next ] ] = [ ids[ next ], ids[ index ] ];
			}
			this.sampleSelections.set( this.control( 'language' ).value, ids );
			this.renderSamples();
			this.updateCreateButton();
			const button = [
				...this.field( 'sample-order' ).querySelectorAll( 'button' ),
			].find(
				( item ) =>
					item.dataset.id === id &&
					item.dataset.action === action &&
					! item.disabled
			);
			(
				button || this.field( 'samples' ).querySelector( 'input' )
			)?.focus( {
				preventScroll: true,
			} );
		}
		levelInputs( key, min, points, first ) {
			return `<div class="ete-rubric-level" data-level><label>최솟값 (${ rubricDefaults[ key ].unit })<input class="ojp-input" data-min type="number" required step="any" min="0" ${ key === 'inputAccuracy' ? 'max="100"' : '' } value="${ esc( min ) }" ${ first && min === 0 ? 'readonly' : '' }></label><label>배점<input class="ojp-input" data-points type="number" min="0" max="4503599627370495" step="1" required value="${ esc( points ) }"></label>${ first ? '' : this.iconButton( 'rubric-remove', 'x', '이 구간 삭제' ) }</div>`;
		}
		fillCriterion( editor, key, criterion ) {
			editor.innerHTML = `<label>기준 이름<input class="ojp-input" data-label required maxlength="191" value="${ esc( criterion.label ) }"></label><div data-levels>${ criterion.levels.map( ( level, i ) => this.levelInputs( key, level.min, level.points, i === 0 ) ).join( '' ) }</div><button type="button" class="ojp-button ojp-button--tinted ojp-button--small" data-action="rubric-add" ${ criterion.levels.length >= 100 ? 'disabled' : '' }>구간 추가</button>`;
		}
		setRubric( criteria ) {
			const ordered = [
				...new Set( [
					...criteria.map( ( c ) => c.metric ),
					...Object.keys( rubricDefaults ),
				] ),
			].filter( ( key ) => Object.hasOwn( rubricDefaults, key ) );
			const host = this.field( 'rubric-criteria' );
			host.innerHTML = ordered
				.map(
					( key ) =>
						`<div data-rubric-metric="${ key }"><label><input type="checkbox" data-rubric-enable> ${ rubricDefaults[ key ].label }</label><fieldset aria-label="${ rubricDefaults[ key ].label } 구간" disabled hidden></fieldset></div>`
				)
				.join( '' );
			for ( const c of criteria ) {
				if ( ! ordered.includes( c.metric ) ) {
					continue;
				}
				const field = host.querySelector(
						`[data-rubric-metric="${ c.metric }"]`
					),
					editor = field.querySelector( 'fieldset' );
				field.querySelector( 'input' ).checked = true;
				editor.disabled = editor.hidden = false;
				this.fillCriterion( editor, c.metric, c );
			}
		}
		rubricFields() {
			return [ ...this.field( 'rubric-criteria' ).children ].filter(
				( f ) => f.querySelector( '[data-rubric-enable]' ).checked
			);
		}
		validateRubric() {
			if ( this.editing?.started ) {
				return true;
			}
			for ( const f of this.rubricFields() ) {
				const label = f.querySelector( '[data-label]' );
				label.setCustomValidity(
					label.value.trim() ? '' : '기준 이름을 입력하세요.'
				);
				let previous = -1,
					lastPoints = 0;
				for ( const [ i, row ] of [
					...f.querySelectorAll( '[data-level]' ),
				].entries() ) {
					const input = row.querySelector( '[data-min]' ),
						points = row.querySelector( '[data-points]' );
					input.setCustomValidity(
						( () => {
							if ( i === 0 && input.valueAsNumber !== 0 ) {
								return '첫 최솟값은 0이어야 합니다.';
							}
							if (
								input.value &&
								input.valueAsNumber <= previous
							) {
								return '최솟값은 앞 구간보다 커야 합니다.';
							}
							return '';
						} )()
					);
					points.setCustomValidity(
						points.valueAsNumber < lastPoints
							? '배점은 앞 구간보다 작을 수 없습니다.'
							: ''
					);
					previous = input.valueAsNumber;
					lastPoints = points.valueAsNumber;
				}
				const invalid = f.querySelector( 'input:invalid' );
				if ( invalid ) {
					this.setEditorStage( 'criteria' );
					invalid.reportValidity();
					return false;
				}
			}
			return true;
		}
		editorRubric() {
			if ( this.editing?.started ) {
				return this.editing.evaluation.rubric || [];
			}
			return this.rubricFields().map( ( f ) => ( {
				metric: f.dataset.rubricMetric,
				label: f.querySelector( '[data-label]' ).value.trim(),
				levels: [ ...f.querySelectorAll( '[data-level]' ) ].map(
					( row ) => ( {
						min: row.querySelector( '[data-min]' ).valueAsNumber,
						points: row.querySelector( '[data-points]' )
							.valueAsNumber,
					} )
				),
			} ) );
		}
		updateCreateButton() {
			this.field( 'create-submit' ).disabled =
				this.saving ||
				this.editorLoading ||
				! this.catalogLoaded ||
				! this.selectedContexts.size ||
				! this.selectedSamples().length;
			this.configureEditor();
		}
		configureEditor() {
			const locked = !! this.editing?.started;
			this.field( 'create-title' ).textContent = ( () => {
				if ( this.editorLoading ) {
					return '평가 설정 불러오는 중';
				}
				if ( this.editing ) {
					return '평가 수정';
				}
				if ( this.editorSource ) {
					return '새 평가로 복사';
				}
				return '새 평가';
			} )();
			this.field( 'create-submit' ).textContent = this.saving
				? '저장 중'
				: '저장';
			const note = this.field( 'edit-policy' );
			note.hidden =
				this.editorLoading || ( ! this.editing && ! this.editorSource );
			note.textContent = ( () => {
				if ( locked ) {
					return '응시 기록 보호 · 제목·새 응시 기간 변경, 응시 횟수 증가, 그룹 추가 가능. 지문·제한시간·채점 기준은 유지됩니다.';
				}
				if (
					this.editing?.evaluation.contexts?.some(
						( item ) => item.type === 'class'
					)
				) {
					return '기존 수업 배부 명단은 유지됩니다. 새 대상은 그룹만 추가할 수 있습니다.';
				}
				if ( this.editing ) {
					return '첫 응시 전 · 코드·시간·대상을 수정할 수 있습니다. 저장 시 선택한 그룹의 현재 명단을 반영합니다.';
				}
				if ( this.editorSource ) {
					return '기존 응시 기록은 원래 평가에 보존하고 새 그룹 평가로 복사합니다.';
				}
				return '';
			} )();
			this.field( 'create-controls' ).disabled =
				!! this.saving || !! this.editorLoading;
			for ( const key of [
				'language',
				'durationSeconds',
				'minAccuracy',
				'lineEnding',
				'version',
			] ) {
				this.control( key ).disabled =
					locked || ( key === 'language' && ! this.catalogLoaded );
			}
			this.field( 'samples-picker' ).disabled = locked;
			this.field( 'rubric' ).disabled = locked;
			for ( const option of this.control( 'maxAttempts' ).options ) {
				option.disabled =
					locked &&
					Number( option.value ) <
						Number( this.editing.evaluation.maxAttempts );
			}
		}
		async openEditor( copy = false, stage = 'criteria' ) {
			if ( ! this.evaluation || this.editorLoading ) {
				return;
			}
			const id = this.evaluation.id,
				request = ( this.editorRequest || 0 ) + 1;
			this.editorReturnView = this.view;
			this.editorRequest = request;
			this.editorSource = id;
			this.editing = null;
			this.editorLoading = true;
			this.selectedContexts.clear();
			this.sampleSelections.clear();
			this.field( 'create-form' ).reset();
			this.setRubric( [] );
			this.message( 'create-message' );
			this.setView( 'create' );
			this.configureEditor();
			this.setEditorStage( stage );
			this.contexts = [];
			this.contextsLoaded = false;
			this.cursor = '';
			try {
				const [ data ] = await Promise.all( [
					this.api( '/typing/evaluations/' + id + '/edit' ),
					this.loadContexts(),
					this.loadCatalog(),
				] );
				if (
					request !== this.editorRequest ||
					this.view !== 'create'
				) {
					return;
				}
				if ( ! data.evaluation || ! data.revision ) {
					throw Error( '수정할 평가를 읽지 못했습니다.' );
				}
				const item = data.evaluation;
				this.editing = copy ? null : data;
				this.setRubric( item.rubric || [] );
				const known = new Set( this.samples.map( ( s ) => s.id ) );
				for ( const sample of data.samples || [] ) {
					if ( ! known.has( sample.id ) ) {
						this.samples.push( sample );
					}
				}
				for ( const ref of item.contexts || [] ) {
					if ( copy && ref.type !== 'group' ) {
						continue;
					}
					const current = this.contexts.find(
						( c ) => contextKey( c ) === contextKey( ref )
					);
					if ( ! current ) {
						this.contexts.push( ref );
					}
					this.selectedContexts.set(
						contextKey( ref ),
						current || ref
					);
				}
				for ( const key of [
					'title',
					'language',
					'durationSeconds',
					'minAccuracy',
					'maxAttempts',
					'lineEnding',
				] ) {
					this.control( key ).value =
						key === 'title' && copy
							? Array.from( item.title )
									.slice( 0, 186 )
									.join( '' ) + ' (복사)'
							: String( item[ key ] ?? 'enter' );
				}
				for ( const key of [ 'opensLocal', 'closesLocal' ] ) {
					this.control( key ).value = copy ? '' : item[ key ] || '';
				}
				this.control( 'version' ).value = copy
					? 'typing-verified-v5'
					: item.version;
				this.sampleSelections.set(
					item.language,
					( item.sampleIds || [] ).map( String )
				);
				this.renderContexts();
				this.renderSamples();
			} catch ( error ) {
				if ( request === this.editorRequest ) {
					this.message( 'create-message', error.message, true );
				}
			} finally {
				if ( request === this.editorRequest ) {
					this.editorLoading = false;
					this.updateCreateButton();
				}
			}
		}
		async createEvaluation() {
			if (
				this.saving ||
				this.editorLoading ||
				! this.validateRubric() ||
				! this.field( 'create-form' ).reportValidity()
			) {
				return;
			}
			const language = this.control( 'language' ).value;
			const ids = this.selectedSamples();
			const body = {
				opensLocal: this.control( 'opensLocal' ).value,
				closesLocal: this.control( 'closesLocal' ).value,
				title: this.control( 'title' ).value.trim(),
				language,
				durationSeconds: Number(
					this.control( 'durationSeconds' ).value
				),
				minAccuracy: Number( this.control( 'minAccuracy' ).value ),
				maxAttempts: Number( this.control( 'maxAttempts' ).value ),
				lineEnding: this.control( 'lineEnding' ).value,
				version: this.control( 'version' ).value,
				contexts: [ ...this.selectedContexts.values() ].map(
					( { type, id, label, revision } ) => ( {
						type,
						id,
						label,
						revision,
					} )
				),
				sampleIds: ids.map(
					( id ) =>
						this.samples.find(
							( sample ) =>
								String( sample.id ) === id &&
								sample.language === language
						)?.id
				),
			};
			const editing = this.editing;
			if ( editing ) {
				body.revision = editing.revision;
			}
			const rubric = this.editorRubric();
			if ( rubric.length || editing?.evaluation.rubric?.length ) {
				body.rubric = rubric;
			}
			if (
				! body.title ||
				! body.contexts.length ||
				! ids.length ||
				body.sampleIds.some( ( id ) => id === undefined ) ||
				! [ 60, 180, 300, 600 ].includes( body.durationSeconds ) ||
				! [ 1, 2, 3 ].includes( body.maxAttempts ) ||
				! Number.isInteger( body.minAccuracy ) ||
				body.minAccuracy < 70 ||
				body.minAccuracy > 100
			) {
				this.message(
					'create-message',
					'평가명, 배포 대상 그룹, 지문 및 평가 조건을 확인해 주세요.',
					true
				);
				return;
			}
			this.saving = true;
			this.field( 'create-controls' ).disabled = true;
			this.message(
				'create-message',
				editing
					? '수정 내용을 저장하는 중입니다.'
					: '작업본을 저장하는 중입니다.'
			);
			try {
				const data = await this.api(
					editing
						? '/typing/evaluations/' +
								editing.evaluation.id +
								'/edit'
						: '/typing/evaluations',
					{},
					body
				);
				if ( data.evaluation?.id === undefined ) {
					throw new Error(
						'저장 결과를 확인하지 못했습니다. 평가 목록을 확인해 주세요.'
					);
				}
				this.upsertEvaluation( data.evaluation );
				this.field( 'create-form' ).reset();
				this.selectedContexts.clear();
				this.sampleSelections.clear();
				this.editing = null;
				this.editorSource = null;
				this.renderContexts();
				this.renderSamples();
				this.message( 'create-message' );
				this.openResults( data.evaluation.id );
				this.message(
					'message',
					editing
						? '평가 수정을 저장했습니다.'
						: '작업본을 저장했습니다.'
				);
			} catch ( error ) {
				this.message( 'create-message', error.message, true );
			} finally {
				this.saving = false;
				this.field( 'create-controls' ).disabled = false;
				this.updateCreateButton();
			}
		}
		upsertEvaluation( evaluation ) {
			const index = this.evaluations.findIndex(
				( item ) => String( item.id ) === String( evaluation.id )
			);
			if ( index < 0 ) {
				this.evaluations.unshift( evaluation );
			} else {
				this.evaluations[ index ] = {
					...this.evaluations[ index ],
					...evaluation,
				};
			}
		}
		projectLink( item, stage, label ) {
			const url = new URL( location.href );
			url.searchParams.set( 'evaluation', item.id );
			url.searchParams.set( 'stage', stage );
			if ( this.listPage > 1 ) {
				url.searchParams.set( 'typingPage', this.listPage );
			} else {
				url.searchParams.delete( 'typingPage' );
			}
			return `<a class="${ stage === 'overview' ? 'ojp-table-title' : 'ojp-action-link' } ete-project-link" data-project="${ stage }" data-id="${ esc( item.id ) }" href="${ esc( url.href ) }">${ esc( label ) }</a>`;
		}
		openProject( id, stage ) {
			const item = this.evaluations.find(
				( e ) => String( e.id ) === String( id )
			);
			if (
				! item ||
				! [ 'overview', 'receipts', 'deploy' ].includes( stage )
			) {
				return;
			}
			this.evaluation = item;
			this.setView( stage );
			this.renderEvaluation();
			if ( stage === 'receipts' ) {
				this.receiptFilters = {
					search: '',
					status: 'all',
				};
				this.root.querySelector( '[data-receipt-search]' ).value = '';
				this.root.querySelector( '[data-receipt-status]' ).value =
					'all';
				this.loadReceipts( 1 );
				return;
			}
			if ( stage === 'deploy' ) {
				this.loadDeployments();
				return;
			}
			if ( stage === 'overview' ) {
				const details = [
					[
						'대상',
						[
							( item.contextLabels || [] ).join( ', ' ),
							metric( item.targetCount ) + '명',
						]
							.filter( Boolean )
							.join( ' · ' ),
					],
					[
						'타이핑 조건',
						languageLabel( item.language ) +
							' · ' +
							metric( item.durationSeconds / 60 ) +
							'분 · 최대 ' +
							metric( item.maxAttempts ) +
							'회',
					],
					[
						'입력 기준',
						`최소 정확도 ${ accuracy( item.minAccuracy ) } · ${ item.lineEnding === 'space-enter' ? 'Enter·Space 동일' : 'Enter만' } · ${ item.version }`,
					],
					[ '새 응시 기간', this.windowText( item ) ],
					[ '평가 지문', ( item.sampleTitles || [] ).join( ' → ' ) ],
					[
						'루브릭',
						( item.rubric || [] )
							.map( ( r ) => r.label )
							.join( ', ' ) || '사용하지 않음',
					],
				];
				this.field( 'overview' ).innerHTML = details
					.map(
						( [ k, v ] ) =>
							`<div><dt>${ esc( k ) }</dt><dd>${ esc( v ) }</dd></div>`
					)
					.join( '' );
			}
		}
		async loadReceipts( page ) {
			const request = ++this.resultsRequest,
				host = this.field( 'receipts' ),
				pager = this.field( 'receipt-pages' );
			this.field( 'receipt-count' ).textContent = '';
			host.setAttribute( 'aria-busy', 'true' );
			host.replaceChildren();
			pager.hidden = true;
			try {
				const params = {
					page,
					status: this.receiptFilters.status,
				};
				if ( this.deployment ) {
					params.group = this.deployment;
				}
				if ( this.receiptFilters.search ) {
					params.search = this.receiptFilters.search;
				}
				const {
					rows,
					pagination: p,
					summary,
				} = await this.api(
					'/typing/evaluations/' + this.evaluation.id + '/receipts',
					params
				);
				if ( request !== this.resultsRequest ) {
					return;
				}
				const s = summary || {};
				this.receiptPage = p.page;
				this.field( 'receipt-count' ).textContent =
					`전체 ${ metric( s.total ) }명 · 제출 ${ metric( s.submitted ) }명 · 진행 중 ${ metric( s.running ) }명 · 미제출 ${ metric( s.absent ) }명 · 표시 ${ metric( s.shown ) }명`;
				host.innerHTML = rows.length
					? this.receiptList( rows )
					: this.state(
							Number( s.total )
								? '조회 조건에 맞는 학생이 없습니다.'
								: '배정된 학생이 없습니다.'
						);
				pager.innerHTML =
					this.iconButton(
						'receipt-page',
						'arrow-left',
						'이전 제출 페이지',
						`data-page="${ p.page - 1 }"`,
						p.page <= 1
					) +
					`<span>${ p.page } / ${ Math.max( 1, p.totalPages ) }</span>` +
					this.iconButton(
						'receipt-page',
						'arrow-right',
						'다음 제출 페이지',
						`data-page="${ p.page + 1 }"`,
						p.page >= p.totalPages
					);
				pager.hidden = p.totalPages <= 1;
			} catch ( error ) {
				if ( request === this.resultsRequest ) {
					host.innerHTML = this.state( error.message );
				}
			} finally {
				if ( request === this.resultsRequest ) {
					host.setAttribute( 'aria-busy', 'false' );
				}
			}
		}
		receiptList( rows ) {
			const labels = [ '학생', '제출 여부', '제출 시각', '원문' ];
			return this.labeledList(
				labels,
				rows.map( ( r ) => {
					const id = Number( r.userId ),
						attempts = Number( r.attempts ),
						state =
							r.state || ( attempts ? 'submitted' : 'absent' );
					const original = `<button type="button" class="ojp-button" data-action="original" data-user="${ id }" aria-label="${ esc( r.name ) } 원문 열기" aria-expanded="false" aria-controls="ete-original-${ id }">원문 열기</button>`;
					const [ tone, label ] = {
						submitted: [ 'success', '제출' ],
						running: [ 'warning', '진행 중' ],
					}[ state ] || [ 'neutral', '미제출' ];
					const fields = [
						`<strong>${ esc( r.name ) }</strong>${ ( r.groups || [] ).length ? `<small class="ete-meta">${ esc( r.groups.join( ' · ' ) ) }</small>` : '' }`,
						`<span class="ojp-status-badge ojp-status-badge--${ tone }">${ label }</span>${ attempts ? ` <small>완료 ${ attempts }회</small>` : '' }`,
						( () => {
							if ( r.submittedAt ) {
								return `<time datetime="${ esc( r.submittedAt.replace( ' ', 'T' ) ) }Z">${ esc( this.siteTime( r.submittedAt ) ) }</time>`;
							}
							if ( attempts ) {
								return '기록 없음';
							}
							return '-';
						} )(),
						attempts ? original : '없음',
					];
					return {
						values: fields,
						detail: attempts
							? `<div class="ete-receipt-original" id="ete-original-${ id }" aria-live="polite" hidden></div>`
							: '',
					};
				} ),
				'학생별 제출 현황'
			);
		}
		async toggleOriginal( button ) {
			const panel = button.closest( 'li' ).querySelector( '[aria-live]' ),
				open = panel.hidden;
			button.setAttribute( 'aria-expanded', String( open ) );
			button.textContent = open ? '원문 닫기' : '원문 열기';
			button.setAttribute(
				'aria-label',
				button.closest( 'li' ).querySelector( 'strong' ).textContent +
					' ' +
					button.textContent
			);
			panel.hidden = ! open;
			if (
				! open ||
				panel.dataset.loaded ||
				panel.getAttribute( 'aria-busy' ) === 'true'
			) {
				return;
			}
			panel.setAttribute( 'aria-busy', 'true' );
			panel.textContent = '제출 원문을 읽는 중입니다.';
			try {
				const { attempts } = await this.api(
					'/typing/evaluations/' +
						this.evaluation.id +
						'/receipts/' +
						button.dataset.user +
						'/original'
				);
				if ( ! panel.isConnected ) {
					return;
				}
				panel.innerHTML = attempts
					.map(
						( a ) =>
							`<section><h4>${ Number( a.attemptNo ) }회차</h4>${ a.texts === null ? '<p>저장된 기록으로 원문을 복원할 수 없습니다.</p>' : a.texts.map( ( t ) => ( t ? `<pre>${ esc( t ) }</pre>` : '<p>입력한 내용이 없습니다.</p>' ) ).join( '' ) }</section>`
					)
					.join( '' );
				panel.dataset.loaded = '1';
			} catch ( error ) {
				panel.textContent = error.message;
			} finally {
				panel.setAttribute( 'aria-busy', 'false' );
			}
		}
		openResults( id, view = 'results' ) {
			this.evaluation = this.evaluations.find(
				( item ) => String( item.id ) === String( id )
			);
			if ( ! this.evaluation ) {
				return;
			}
			this.listShelf = ( () => {
				if ( this.evaluation.status === 'draft' ) {
					return 'draft';
				}
				if ( this.evaluation.status === 'closed' ) {
					return 'archive';
				}
				return 'deployed';
			} )();
			this.setView( view );
			this.page = 1;
			this.resultsData = null;
			this.resultFilters = {
				status: 'all',
				quality: 'all',
				group: this.deployment,
				search: '',
				sort: 'name',
				direction: 'asc',
			};
			this.root.querySelector( '[data-result-search]' ).value = '';
			this.selected.clear();
			this.renderEvaluation();
			if ( view === 'results' ) {
				this.reportFilter = {
					search: '',
					state: 'all',
				};
				this.root.querySelector( '[data-report-search]' ).value = '';
				this.root.querySelector( '[data-report-filter]' ).value = 'all';
				this.loadReport();
				return;
			}
			this.renderSummary();
			this.loadResults( 1 );
		}

		/* ---------- D-017 배포본 선택 (shared by 제출 현황 · 평가 · 보고서) ---------- */
		deploymentGroups() {
			const item = this.evaluation || {};
			return [
				...new Set(
					[
						...( item.contextLabels || [] ),
						...( this.resultsData?.groups || [] ),
					].map( String )
				),
			];
		}
		renderDeploymentOptions() {
			if ( ! this.evaluation ) {
				return;
			}
			const item = this.evaluation,
				suffix = `${ item.title } (${ versionShort( item.version ) })`,
				groups = this.deploymentGroups();
			if ( this.deployment && ! groups.includes( this.deployment ) ) {
				groups.push( this.deployment );
			}
			const html =
				`<option value="">전체 그룹 · ${ esc( suffix ) }</option>` +
				groups
					.map(
						( label ) =>
							`<option value="${ esc( label ) }">${ esc( label ) } · ${ esc( suffix ) }</option>`
					)
					.join( '' );
			this.root
				.querySelectorAll( '[data-deployment-select]' )
				.forEach( ( select ) => {
					if ( select.innerHTML !== html ) {
						select.innerHTML = html;
					}
					select.value = this.deployment;
				} );
		}
		async setDeployment( value ) {
			if (
				this.view === 'results' &&
				! ( await this.confirmReportDiscard() )
			) {
				this.renderDeploymentOptions();
				return;
			}
			this.deployment = value || '';
			this.selected.clear();
			const url = new URL( location.href );
			if ( this.deployment ) {
				url.searchParams.set( 'deployment', this.deployment );
			} else {
				url.searchParams.delete( 'deployment' );
			}
			window.history.replaceState( null, '', url );
			this.renderDeploymentOptions();
			if ( this.view === 'receipts' ) {
				this.loadReceipts( 1 );
			} else if ( this.view === 'evaluate' ) {
				this.resultFilters.group = this.deployment;
				this.loadResults( 1 );
			} else if ( this.view === 'results' ) {
				this.reportStudent = null;
				this.loadReport();
			}
		}

		/* ---------- D-017 배포: one row per deployed group ---------- */
		deploymentState( item ) {
			if ( item.status === 'draft' ) {
				return [ 'neutral', '배포 전' ];
			}
			if ( item.status === 'closed' ) {
				return [ 'neutral', '종료' ];
			}
			const now = Date.now() / 1000;
			if (
				( item.opensAt ?? null ) !== null &&
				Number( item.opensAt ) > now
			) {
				return [ 'info', '예약' ];
			}
			if (
				( item.closesAt ?? null ) !== null &&
				Number( item.closesAt ) < now
			) {
				return [ 'neutral', '종료' ];
			}
			return [ 'success', '진행' ];
		}
		async loadDeployments() {
			if ( this.view !== 'deploy' || ! this.evaluation ) {
				return;
			}
			const request = ++this.resultsRequest,
				host = this.field( 'deployments' ),
				item = this.evaluation;
			host.setAttribute( 'aria-busy', 'true' );
			host.innerHTML = this.state( '배포 목록을 불러오는 중입니다.' );
			try {
				const [ overview, roster ] = await Promise.all( [
					this.api( '/typing/evaluations/' + item.id + '/overview' ),
					this.api( '/typing/evaluations/' + item.id + '/receipts', {
						page: 1,
						perPage: 1,
					} ),
				] );
				if ( request !== this.resultsRequest ) {
					return;
				}
				if ( overview.evaluation ) {
					this.evaluation = {
						...this.evaluation,
						...overview.evaluation,
					};
					this.upsertEvaluation( this.evaluation );
					this.renderEvaluation();
				}
				this.renderDeployments( roster.groupStats || [] );
			} catch ( error ) {
				if ( request === this.resultsRequest ) {
					host.innerHTML = this.state(
						error.message,
						'refresh-deployments'
					);
				}
			} finally {
				if ( request === this.resultsRequest ) {
					host.setAttribute( 'aria-busy', 'false' );
				}
			}
		}
		renderDeployments( stats ) {
			const item = this.evaluation,
				byGroup = new Map(
					stats.map( ( s ) => [ String( s.group ), s ] )
				);
			const contexts =
				item.contexts && item.contexts.length
					? item.contexts
					: ( item.contextLabels || [] ).map( ( label ) => ( {
							type: 'group',
							label,
						} ) );
			const deployed = item.status !== 'draft';
			this.field( 'deploy-count' ).textContent =
				`조회된 배포 ${ deployed ? contexts.length : 0 }건`;
			if ( ! contexts.length ) {
				this.field( 'deployments' ).innerHTML = this.state(
					'아직 배포 대상 그룹이 없습니다. 새 배포로 그룹을 고르세요.'
				);
				return;
			}
			const [ tone, state ] = this.deploymentState( item );
			const labels = [
				'활동 (버전)',
				'배포 그룹',
				'상태',
				'대상',
				'제출',
				'일정',
				'작업',
			];
			this.field( 'deployments' ).innerHTML = this.labeledList(
				labels,
				contexts.map( ( ctx ) => {
					const s = byGroup.get( String( ctx.label ) ) || {
						targets: 0,
						submitted: 0,
					};
					const legacy = ctx.type === 'class';
					const actions = [
						deployed
							? `<button type="button" class="ojp-button ojp-button--small" data-action="open-deployment" data-group="${ esc( ctx.label ) }">평가</button>`
							: '',
						item.status === 'open'
							? `<button type="button" class="ojp-button ojp-button--small" data-action="close-deployment">배포 종료</button>`
							: '',
						legacy
							? `<button type="button" class="ojp-button ojp-button--small" data-action="change-targets" aria-haspopup="dialog" aria-controls="ete-deploy-sheet">배포 대상 바꾸기</button>`
							: '',
					].join( '' );
					return {
						values: [
							`<strong>${ esc( item.title ) }</strong> <small>(${ esc( versionShort( item.version ) ) })</small>`,
							`${ esc( ctx.label ) }${ legacy ? ' <span class="ojp-badge ojp-badge--warning">이전 수업 대상</span>' : '' }`,
							`<span class="ojp-status-badge ojp-status-badge--${ tone }">${ state }</span>`,
							`${ metric( s.targets ) }명`,
							`${ metric( s.submitted ) } / ${ metric( s.targets ) }`,
							esc( this.windowText( item ) ),
							`<div class="ete-project-links">${ actions || '-' }</div>`,
						],
					};
				} ),
				'이 평가의 배포 목록',
				'ete-deploy-list'
			);
		}
		async closeDeployment( button ) {
			if (
				! this.evaluation ||
				this.evaluation.status !== 'open' ||
				this.statusSaving
			) {
				return;
			}
			const message =
				'이 평가는 모든 그룹이 같은 기간을 씁니다. 배포를 종료하면 모든 그룹의 새 응시가 마감되고 평가는 보관함으로 이동합니다. 진행 중인 응시는 남은 시간까지 계속됩니다.';
			const ok =
				window.OJP && typeof window.OJP.confirm === 'function'
					? await window.OJP.confirm( {
							title: '배포를 종료할까요?',
							message,
							confirmLabel: '배포 종료',
						} )
					: // Preserve the original blocking confirmation/error acknowledgement before continuing.
						// eslint-disable-next-line no-alert
						window.confirm( message );
			if ( ! ok ) {
				button?.focus( {
					preventScroll: true,
				} );
				return;
			}
			await this.changeStatus();
			if ( this.view === 'deploy' ) {
				this.loadDeployments();
			}
		}
		renderEvaluation() {
			const item = this.evaluation;
			this.syncWorkflow();
			this.field( 'results-title' ).textContent =
				item.title || '평가 결과';
			this.field( 'result-tool-title' ).textContent =
				this.field( 'results-title' ).textContent;
			this.field( 'evaluation-status' ).innerHTML = badge( item.status );
			this.field( 'evaluation-meta' ).textContent = [
				( item.contextLabels || [] ).join( ', ' ),
				this.windowText( item ),
				languageLabel( item.language ),
				( () => {
					if ( item.version === 'typing-verified-v5' ) {
						return '검정 v5 · 줄별 공백 반영·수정 후 정확도';
					}
					if ( item.version === 'typing-verified-v4' ) {
						return '검정 v4 · 공백 포함·수정 후 정확도';
					}
					if ( item.version === 'typing-verified-v2' ) {
						return '검정 v2 · 이전 연속 일치';
					}
					return '검정 v3 · 공백 제외·수정 전 정확도';
				} )(),
				`${ metric( Number( item.durationSeconds ) / 60 ) }분`,
				`최소 정확도 ${ accuracy( item.minAccuracy ) }`,
				`최대 ${ metric( item.maxAttempts ) }회`,
				`줄 끝 ${ item.lineEnding === 'space-enter' ? 'Space·Enter' : 'Enter만' }`,
				item.rubric?.length
					? `루브릭 ${ item.rubric.length }개 기준 · 대표: 검증 완료 최고 총점`
					: '',
			]
				.filter( Boolean )
				.join( ' · ' );
			const button = this.field( 'status-button' );
			button.textContent = ( () => {
				if ( this.statusSaving ) {
					return '변경 중';
				}
				if ( item.status === 'open' ) {
					return '마감하고 보관';
				}
				if ( item.status === 'closed' ) {
					return '다시 열기';
				}
				return '배포';
			} )();
			this.field( 'publish-button' ).disabled =
				item.status === 'draft' || this.bulkBusy;
			this.field( 'publish-button' ).title =
				item.status === 'draft'
					? '배포한 뒤 학생 결과가 생깁니다.'
					: '점수 승인된 학생의 결과를 공개합니다. 피드백은 승인된 경우에만 보입니다.';
			this.root
				.querySelectorAll( '[data-bulk-button]' )
				.forEach( ( buttonLocal ) => {
					buttonLocal.disabled =
						item.status === 'draft' || !! this.bulkBusy;
				} );
			if ( this.view === 'results' ) {
				this.syncReportActions();
			}
			button.disabled =
				this.statusSaving ||
				! [ 'draft', 'open', 'closed' ].includes( item.status );
			button.title =
				item.status === 'open'
					? '새 응시를 마감하고 보관함으로 이동합니다. 진행 중인 응시는 남은 시간까지 계속됩니다.'
					: '';
			this.field( 'archive-banner' ).hidden = item.status !== 'closed';
			const back = this.field( 'back-label' );
			if ( back ) {
				back.textContent =
					item.status === 'closed' ? '평가 보관함' : '평가 목록';
			}
			const url = new URL(
				this.config.studentUrl ||
					'/oj-addons/edu-games/games/code-typing',
				location.href
			);
			url.searchParams.set( 'evaluation', String( item.id ) );
			const open =
				item.status === 'open' && url.origin === location.origin;
			this.field( 'share-button' ).disabled = ! open;
			this.field( 'student-link' ).hidden = ! open;
			this.field( 'student-link' ).href = url.href;
			this.field( 'share-url' ).value = url.href;
			this.field( 'share-url' ).hidden = true;
			this.field( 'share-status' ).textContent = ( () => {
				if ( item.status === 'draft' ) {
					return '배포 전';
				}
				if ( item.status === 'closed' ) {
					return '응시 마감';
				}
				return '';
			} )();
		}
		syncWorkflow() {
			if (
				! this.config.workflowAvailable ||
				! window.EduTypingWorkflow
			) {
				return;
			}
			for ( const stage of [ 'evaluate', 'results' ] ) {
				const pane = this.root.querySelector(
					'[data-view="' + stage + '"]'
				);
				let host = pane.querySelector( '[data-native-workflow]' );
				if ( ! host ) {
					host = document.createElement( 'section' );
					host.dataset.nativeWorkflow = '';
					host.setAttribute( 'aria-label', '학습 루브릭·문서·공개' );
					const legacy = document.createElement( 'details' ),
						summary = document.createElement( 'summary' );
					legacy.dataset.typingOriginalResults = '';
					summary.textContent =
						stage === 'evaluate'
							? '원래 타이핑 측정·회차·점수 승인 도구'
							: '기존 피드백·공개 이력과 출력';
					legacy.append( summary );
					while ( pane.firstChild ) {
						legacy.append( pane.firstChild );
					}
					pane.append( host, legacy );
				}
				if ( this.view !== stage ) {
					window.EduTypingWorkflow.close( host );
					continue;
				}
				const id = String( this.evaluation.id );
				window.EduTypingWorkflow.open( host, {
					context: {
						source: 'edu-games',
						evaluation: id,
						assignment: id,
					},
					step: stage === 'results' ? 'report' : 'grading',
					resultUrl: this.config.workflowResultUrl,
					transport: ( command ) =>
						this.api(
							'/typing/workflow/' + encodeURIComponent( id ),
							{},
							{
								command,
							}
						),
				} );
			}
		}
		async copyStudentLink() {
			if ( ! this.evaluation || this.evaluation.status !== 'open' ) {
				return;
			}
			const url = this.field( 'share-url' ).value;
			try {
				await navigator.clipboard.writeText( url );
				this.field( 'share-status' ).textContent = '참여 링크 복사됨';
			} catch {
				const input = this.field( 'share-url' );
				input.hidden = false;
				input.focus();
				input.select();
				this.field( 'share-status' ).textContent = '참여 주소';
			}
		}
		renderSummary( summary = {}, comparison = {} ) {
			this.field( 'summary' ).innerHTML =
				[
					[ 'assigned', '전체 대상', 'all' ],
					[ 'completed', '완료', 'finished' ],
					[ 'running', '응시 중', 'running' ],
					[ 'absent', '미응시', 'absent' ],
				]
					.map(
						( [ key, label, status ] ) =>
							`<button type="button" class="ete-summary-filter" data-action="result-status" data-status="${ status }" aria-pressed="${ this.resultFilters.status === status }" title="${ label } 학생 보기"><span>${ label }</span><strong>${ esc( metric( summary[ key ] ) ) }</strong></button>`
					)
					.join( '' ) +
				`<div class="ete-summary-stat"><span>평균 유효 CPM</span><strong>${ esc( cpm( comparison.averageCpm ) ) }</strong><small>전체 확정 ${ comparison.finalCount || 0 }명</small></div><div class="ete-summary-stat"><span>평균 입력 정확도</span><strong>${ ( comparison.averageInputAccuracy ?? null ) === null ? '-' : esc( accuracy( comparison.averageInputAccuracy ) ) }</strong><small>전체 확정 ${ comparison.finalCount || 0 }명</small></div>`;
		}
		async changeStatus() {
			if ( ! this.evaluation || this.statusSaving ) {
				return;
			}
			const id = this.evaluation.id;
			const status =
				this.evaluation.status === 'open' ? 'closed' : 'open';
			this.statusSaving = true;
			this.renderEvaluation();
			this.message( 'message', '평가 상태를 변경하는 중입니다.' );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( id ) }/status`,
					{},
					{
						status,
					}
				);
				if ( data.evaluation?.id === undefined ) {
					throw new Error(
						'평가 상태를 확인하지 못했습니다. 다시 불러와 주세요.'
					);
				}
				this.upsertEvaluation( data.evaluation );
				this.listShelf = status === 'closed' ? 'archive' : 'deployed';
				this.listPage = 1;
				if ( String( this.evaluation.id ) === String( id ) ) {
					this.evaluation = {
						...this.evaluation,
						...data.evaluation,
					};
					this.renderEvaluation();
					if (
						[ 'deploy', 'evaluate', 'results' ].includes(
							this.view
						)
					) {
						this.message(
							'message',
							status === 'open'
								? '평가를 열었습니다.'
								: '평가를 마감하고 보관함으로 이동했습니다.'
						);
						if ( this.view === 'evaluate' ) {
							this.loadResults( this.page );
						}
						if ( this.view === 'deploy' ) {
							this.loadDeployments();
						}
					}
				}
			} catch ( error ) {
				if (
					String( this.evaluation.id ) === String( id ) &&
					[ 'evaluate', 'results', 'deploy' ].includes( this.view )
				) {
					this.message( 'message', error.message, true );
				}
			} finally {
				this.statusSaving = false;
				this.renderEvaluation();
			}
		}
		async loadResults( page ) {
			if ( this.view !== 'evaluate' || ! this.evaluation ) {
				return;
			}
			const focused =
					document.documentElement.ownerDocument.activeElement,
				sortFocus = focused?.matches( '[data-action=result-sort]' )
					? focused.dataset.sort
					: null,
				statusFocus = focused?.matches( '[data-action=result-status]' )
					? focused.dataset.status
					: null;
			const id = this.evaluation.id;
			const request = ++this.resultsRequest;
			this.page = Math.max( 1, Math.floor( page ) || 1 );
			this.resultsData = null;
			this.closeAttempts();
			this.field( 'results' ).setAttribute( 'aria-busy', 'true' );
			this.field( 'results' ).innerHTML =
				this.state( '참여자 결과를 불러오는 중입니다.' );
			this.field( 'pagination' ).hidden = true;
			this.field( 'export-button' ).disabled = true;
			this.root
				.querySelectorAll( '[data-action="compare"]' )
				.forEach( ( button ) => ( button.disabled = true ) );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( id ) }/results`,
					{
						page: this.page,
						perPage: this.perPage,
						...this.resultFilters,
					}
				);
				if ( request !== this.resultsRequest ) {
					return;
				}
				requireArray( data.rows );
				if (
					! data.pagination ||
					! Number.isInteger( data.pagination.page ) ||
					! Number.isInteger( data.pagination.totalPages ) ||
					data.pagination.page < 1 ||
					data.pagination.totalPages < 0 ||
					! Number.isInteger( data.pagination.total ) ||
					data.pagination.total < 0 ||
					! Number.isInteger( data.pagination.perPage ) ||
					data.pagination.perPage < 1
				) {
					throw new Error(
						'페이지 정보를 읽지 못했습니다. 다시 불러와 주세요.'
					);
				}
				this.resultsData = data;
				this.page = data.pagination.page;
				this.evaluation = {
					...this.evaluation,
					...data.evaluation,
				};
				this.upsertEvaluation( this.evaluation );
				this.renderEvaluation();
				this.renderSummary( data.summary, data.comparison );
				this.renderDeploymentOptions();
				const s = data.summary || {};
				this.field( 'evaluate-meta' ).textContent =
					`${ this.deployment || '전체 그룹' } · 전체 ${ metric( s.assigned ) }명 · 제출 ${ metric( s.completed ) }명`;
				this.root.querySelector( '[data-result-quality]' ).value =
					this.resultFilters.quality;
				this.root.querySelector( '[data-result-order]' ).value =
					this.resultFilters.sort +
					':' +
					this.resultFilters.direction;
				this.renderResults( data.rows );
				this.renderPagination( data.pagination );
				this.updateBulkCount();
				const restoreFocus =
					document.documentElement.ownerDocument.activeElement ===
						focused ||
					document.documentElement.ownerDocument.activeElement ===
						document.body;
				if ( sortFocus && restoreFocus ) {
					this.root
						.querySelector(
							`[data-action=result-sort][data-sort="${ CSS.escape( sortFocus ) }"]`
						)
						?.focus( {
							preventScroll: true,
						} );
				}
				if ( statusFocus && restoreFocus ) {
					this.root
						.querySelector(
							`[data-action=result-status][data-status="${ CSS.escape( statusFocus ) }"]`
						)
						?.focus( {
							preventScroll: true,
						} );
				}
				this.field( 'result-stamp' ).textContent =
					new Intl.DateTimeFormat( 'ko-KR', {
						hour: '2-digit',
						minute: '2-digit',
						hourCycle: 'h23',
					} ).format( new Date() ) + ' 갱신';
				this.field( 'export-button' ).disabled = !! this.exporting;
				this.root
					.querySelectorAll( '[data-action="compare"]' )
					.forEach( ( button ) => ( button.disabled = false ) );
			} catch ( error ) {
				if ( request === this.resultsRequest ) {
					this.renderSummary();
					this.field( 'results' ).innerHTML = this.state(
						error.message,
						'retry-results'
					);
				}
			} finally {
				if ( request === this.resultsRequest ) {
					this.field( 'results' ).setAttribute(
						'aria-busy',
						'false'
					);
				}
			}
		}
		renderResults( rows ) {
			const th = ( key, label ) =>
				`<th scope="col" aria-sort="${ ( () => {
					if ( this.resultFilters.sort === key ) {
						if ( this.resultFilters.direction === 'asc' ) {
							return 'ascending';
						}
						return 'descending';
					}
					return 'none';
				} )() }"><button type="button" class="ete-sort-button" data-action="result-sort" data-sort="${ key }" title="${ label } 정렬">${ label }<span data-direction="${ this.resultFilters.sort === key ? this.resultFilters.direction : 'none' }">${ this.icon( 'arrow-right' ) }</span></button>${ key === 'accuracy' ? `<small class="ete-threshold">기준 ${ Number( this.evaluation.minAccuracy ) }%</small>` : '' }</th>`;
			this.field( 'results' ).innerHTML = rows.length
				? `<div class="ete-comparison-wrap"><table class="ete-comparison-table"><caption class="ete-sr-only">학생별 유효 CPM, 입력 정확도와 응시 상태</caption><colgroup><col class="ete-col-person"><col class="ete-col-state"><col class="ete-col-metric"><col class="ete-col-metric"><col class="ete-col-review"><col class="ete-col-detail"></colgroup><thead><tr>${ th( 'name', '학생' ).replace( '<button', '<input type="checkbox" class="ete-select" data-select-page aria-label="이 페이지 학생 모두 선택"><button' ) }${ th( 'status', '응시 상태' ) }${ th( 'cpm', '유효 CPM' ) }${ th( 'accuracy', '입력 정확도' ) }<th scope="col">점수 상태</th><th scope="col"><span class="ete-sr-only">기록 보기</span></th></tr></thead><tbody>${ rows
						.map( ( row ) => {
							const absent = row.status === 'absent',
								note = ( () => {
									if ( row.quality === 'review' ) {
										return '전송 확인';
									}
									if ( row.quality === 'below' ) {
										if ( row.validCharacters ) {
											return '정확도 미달';
										}
										return '유효 입력 없음';
									}
									return '';
								} )();
							return `<tr data-participant-row data-user-id="${ Number( row.userId ) }" data-result-state="${ row.status }"><th scope="row" class="ete-person"><input type="checkbox" class="ete-select" data-select-user="${ Number( row.userId ) }" aria-label="${ esc( row.name ) } 선택" ${ this.selected.has( Number( row.userId ) ) ? 'checked' : '' }><strong>${ absent ? esc( row.name ) : `<button type="button" class="ete-person-button" data-action="attempts" data-user-id="${ Number( row.userId ) }" data-name="${ esc( row.name ) }">${ esc( row.name ) }</button>` }</strong><small title="${ esc( ( row.groups || [] ).join( ' · ' ) ) }">${ esc( ( row.groups || [] ).join( ' · ' ) ) } · ID ${ Number( row.userId ) }</small></th><td class="ete-state-cell">${ badge( row.status ) }<small>${ row.activeAttemptNo && row.resultStatus === 'finished' ? `${ row.activeAttemptNo }회 재응시 중` : `${ Number( row.attempts ) }/${ Number( this.evaluation.maxAttempts ) }회` }</small>${ note ? `<span class="ete-review-note">${ note }</span>` : '' }${ row.rubricResult ? `<small data-rubric-total>${ rubricText( row.rubricResult ) }</small>` : '' }</td><td class="ete-result-metric"><span class="ete-mobile-label" aria-hidden="true">유효 CPM</span>${ this.metricBar( row, 'cpm' ) }</td><td class="ete-result-metric"><span class="ete-mobile-label" aria-hidden="true">입력 정확도</span>${ this.metricBar( row, 'accuracy' ) }</td><td class="ete-review-cell"><span class="ete-mobile-label" aria-hidden="true">점수 상태</span>${ this.reviewCell( row ) }</td><td class="ete-detail-cell">${ this.iconButton( 'attempts', 'arrow-right', row.name + ' 응시 기록·점수', `data-user-id="${ Number( row.userId ) }" data-name="${ esc( row.name ) }"` ) }</td></tr>`;
						} )
						.join( '' ) }</tbody></table></div>`
				: this.state(
						'조회 조건에 맞는 학생이 없습니다.',
						'reset-filters'
					);
		}
		/**
		 * D-017 평가 badge: 평가 전 / 자동 채점 / 점수 승인 (or 재승인 필요).
		 * @param {Object} row Student result and approval state.
		 */
		scoreState( row ) {
			const r = row.review || {};
			if ( r.scoreApproved ) {
				return [ 'success', '점수 승인' ];
			}
			if ( r.scoreStale ) {
				return [ 'warning', '점수 재승인 필요' ];
			}
			return row.resultStatus === 'finished' && ! row.verificationIssue
				? [ 'neutral', '자동 채점' ]
				: [ 'neutral', '평가 전' ];
		}
		reviewCell( row ) {
			const [ tone, label ] = this.scoreState( row );
			return `<span class="ete-review-chips"><span class="ojp-status-badge ojp-status-badge--${ tone }">${ label }</span></span>`;
		}
		hasReportChanges() {
			return !! ( this.reportDirty.feedback || this.reportDirty.note );
		}
		async confirmReportDiscard() {
			if ( this.reportSaving || this.bulkBusy ) {
				return false;
			}
			if ( ! this.hasReportChanges() ) {
				return true;
			}
			const options = {
				title: '저장하지 않은 보고서',
				message: '변경한 내용을 저장하지 않고 이동할까요?',
				confirmLabel: '변경 버리고 이동',
			};
			const ok =
				window.OJP && typeof window.OJP.confirm === 'function'
					? await window.OJP.confirm( options )
					: // Preserve the original blocking confirmation/error acknowledgement before continuing.
						// eslint-disable-next-line no-alert
						window.confirm( options.message );
			if ( ok ) {
				this.reportDirty = {
					feedback: false,
					note: false,
				};
			}
			return ok;
		}
		async loadReport( studentId = this.reportStudent?.id ) {
			if ( this.view !== 'results' || ! this.evaluation ) {
				return;
			}
			const request = ++this.reportRequest,
				id = this.evaluation.id,
				deployment = this.deployment,
				host = this.field( 'report-students' );
			this.reportLoading = true;
			this.reportRows = [];
			this.reportStudent = null;
			this.reportDirty = {
				feedback: false,
				note: false,
			};
			host.setAttribute( 'aria-busy', 'true' );
			host.innerHTML = this.state( '보고서를 불러오는 중입니다.' );
			this.field( 'report-meta' ).textContent = '불러오는 중';
			this.field( 'report-panel' ).replaceChildren();
			this.renderEvaluation();
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( id ) }/results`,
					{
						export: 1,
						...( deployment
							? {
									group: deployment,
								}
							: {} ),
					}
				);
				if (
					request !== this.reportRequest ||
					this.view !== 'results' ||
					id !== this.evaluation.id ||
					deployment !== this.deployment
				) {
					return;
				}
				const rows = requireArray( data.rows );
				if (
					rows.length > 2000 ||
					rows.length !== Number( data.pagination?.total )
				) {
					throw new Error(
						'전체 학생 보고서를 확인하지 못했습니다. 다시 불러와 주세요.'
					);
				}
				this.reportRows = rows;
				this.evaluation = {
					...this.evaluation,
					...data.evaluation,
				};
				this.upsertEvaluation( this.evaluation );
				this.renderDeploymentOptions();
				const allowed = new Set(
					rows.map( ( row ) => Number( row.userId ) )
				);
				this.selected = new Set(
					[ ...this.selected ].filter( ( uid ) => allowed.has( uid ) )
				);
				this.renderReportList();
				const first =
					rows.find(
						( row ) => Number( row.userId ) === Number( studentId )
					) || this.visibleReportRows()[ 0 ];
				if ( first ) {
					await this.selectReportStudent(
						Number( first.userId ),
						false,
						true
					);
				} else {
					this.field( 'report-panel' ).innerHTML =
						this.state( '조회된 학생이 없습니다.' );
				}
			} catch ( error ) {
				if ( request === this.reportRequest ) {
					this.selected.clear();
					host.innerHTML = this.state(
						error.message,
						'retry-report'
					);
					this.field( 'report-panel' ).replaceChildren();
					this.field( 'report-meta' ).textContent = '조회 실패';
				}
			} finally {
				if ( request === this.reportRequest ) {
					this.reportLoading = false;
					host.setAttribute( 'aria-busy', 'false' );
					this.renderEvaluation();
					this.updateBulkCount();
				}
			}
		}
		visibleReportRows() {
			const search = this.reportFilter.search.toLocaleLowerCase(),
				state = this.reportFilter.state;
			return this.reportRows.filter( ( row ) => {
				const r = row.review || {},
					matches =
						state === 'all' ||
						( state === 'score' && ! r.scoreApproved ) ||
						( state === 'feedback' && ! r.feedbackApproved ) ||
						( state === 'note' && ! r.noteApproved ) ||
						( state === 'publish' &&
							r.publishState !== 'published' );
				return (
					matches &&
					( ! search ||
						( row.name + ' ' + row.userId )
							.toLocaleLowerCase()
							.includes( search ) )
				);
			} );
		}
		renderReportList() {
			const host = this.field( 'report-students' ),
				rows = this.visibleReportRows(),
				focused = document.documentElement.ownerDocument.activeElement;
			const focusId = focused?.matches( '[data-select-report]' )
				? focused.dataset.selectReport
				: null;
			host.innerHTML = rows.length
				? rows
						.map(
							( row ) =>
								`<li data-report-row="${ Number( row.userId ) }"><label class="ete-report-pick"><input type="checkbox" data-select-report="${ Number( row.userId ) }" aria-label="${ esc( row.name ) } 선택" ${ this.selected.has( Number( row.userId ) ) ? 'checked' : '' }></label><button type="button" class="ete-report-person" data-action="report-student" data-user-id="${ Number( row.userId ) }" ${ Number( this.reportStudent?.id ) === Number( row.userId ) ? 'aria-current="true"' : '' }><strong>${ esc( row.name ) }</strong><small>${ esc( ( row.groups || [] ).join( ' · ' ) ) } · ID ${ Number( row.userId ) }</small><span class="ete-review-chips">${ reviewBadges(
									row.review || {}
								)
									.map(
										( [ tone, label ] ) =>
											`<span class="ojp-status-badge ojp-status-badge--${ tone }">${ label }</span>`
									)
									.join( '' ) }</span></button></li>`
						)
						.join( '' )
				: this.state( '조회 조건에 맞는 학생이 없습니다.' );
			this.field( 'report-meta' ).textContent =
				`${ this.deployment || '전체 그룹' } · 조회 ${ rows.length }명 / 전체 ${ this.reportRows.length }명`;
			this.updateBulkCount();
			this.syncReportNavigation();
			if ( focusId ) {
				this.root
					.querySelector(
						`[data-select-report="${ CSS.escape( focusId ) }"]`
					)
					?.focus( {
						preventScroll: true,
					} );
			}
		}
		async selectReportStudent( id, focus = false, loaded = false ) {
			const row = this.reportRows.find(
				( item ) => Number( item.userId ) === id
			);
			if (
				! row ||
				( this.reportStudent?.id === id &&
					this.field( 'report-panel' ).childElementCount )
			) {
				return;
			}
			if ( ! loaded && ! ( await this.confirmReportDiscard() ) ) {
				return;
			}
			this.reportStudent = {
				id,
				name: row.name,
			};
			this.reportDirty = {
				feedback: false,
				note: false,
			};
			const r = row.review || {},
				score = r.scoreApproved && r.score ? r.score : row;
			this.field( 'report-panel' ).innerHTML =
				`<header class="ete-report-head"><div><h4 data-field="report-student-title" tabindex="-1">${ esc( row.name ) }</h4><p class="ete-meta">${ esc( ( row.groups || [] ).join( ' · ' ) ) } · ID ${ id }</p></div><nav class="ete-actions" aria-label="보고서 학생 이동">${ this.iconButton( 'report-prev', 'arrow-left', '이전 학생' ) }${ this.iconButton( 'report-next', 'arrow-right', '다음 학생' ) }</nav></header>
                <div class="ete-review-chips" data-field="report-badges"></div><dl class="ete-student-overview"><div><dt>유효 CPM</dt><dd>${ row.resultStatus === 'finished' ? esc( cpm( score.effectiveCpm ) ) : '-' }</dd></div><div><dt>입력 정확도</dt><dd>${ row.resultStatus === 'finished' ? esc( accuracy( score.inputAccuracy ) ) : '-' }</dd></div><div><dt>대표 회차</dt><dd>${ row.resultStatus === 'finished' ? Number( score.attemptNo ) + '회' : '완료 기록 없음' }</dd></div>${ score.rubricResult ? `<div><dt>루브릭 총점</dt><dd>${ esc( metric( score.rubricResult.total ) ) } / ${ esc( metric( score.rubricResult.maximum ) ) }</dd></div>` : '' }</dl>
                ${ this.reviewEditor( r, row.resultStatus !== 'finished' ) }<section class="ete-note-editor"><h4>특기사항</h4><label class="ojp-field"><span>교사 관찰·평가 근거</span><textarea class="ojp-input" data-note-field="noteBasis" rows="4" maxlength="2000">${ esc( r.noteBasis || '' ) }</textarea></label><label class="ojp-field"><span>특기사항 문장</span><textarea class="ojp-input" data-note-field="note" rows="4" maxlength="500">${ esc( r.note || '' ) }</textarea></label><span class="ete-meta" data-field="note-counter" aria-live="polite"></span><div class="ete-actions"><span class="ete-message" data-field="note-status" role="status"></span><button type="button" class="ojp-button ojp-button--tinted" data-action="note-save" data-revision="${ Number( r.revision ) || 0 }">특기사항 저장</button><button type="button" class="ojp-button" data-action="approve-note">특기사항 승인</button></div><details><summary>기록 기준</summary><ul>${ noteGuide.map( ( text ) => `<li>${ esc( text ) }</li>` ).join( '' ) }</ul></details></section><div class="ete-actions ete-report-publish"><button type="button" class="ojp-button ojp-button--primary" data-action="publish-one">결과 공개</button></div>`;
			const actions = this.field( 'report-panel' ).querySelector(
				'.ete-review-editor .ete-actions'
			);
			actions.insertAdjacentHTML(
				'beforeend',
				'<button type="button" class="ojp-button" data-action="approve-feedback">피드백 승인</button>'
			);
			this.updateReportReview( r );
			this.renderReportList();
			this.updateNoteCounter();
			if ( focus ) {
				this.field( 'report-student-title' ).focus( {
					preventScroll: true,
				} );
			}
		}
		syncReportNavigation() {
			const rows = this.visibleReportRows(),
				index = rows.findIndex(
					( row ) => Number( row.userId ) === this.reportStudent?.id
				);
			for ( const [ action, disabled ] of [
				[ 'report-prev', index <= 0 ],
				[ 'report-next', index < 0 || index >= rows.length - 1 ],
			] ) {
				const button = this.root.querySelector(
					`[data-action="${ action }"]`
				);
				if ( button ) {
					button.disabled =
						this.reportSaving ||
						this.bulkBusy ||
						this.reportLoading ||
						disabled;
				}
			}
		}
		stepReportStudent( direction ) {
			const rows = this.visibleReportRows(),
				index = rows.findIndex(
					( row ) => Number( row.userId ) === this.reportStudent?.id
				),
				next = rows[ index + direction ];
			if ( next ) {
				this.selectReportStudent( Number( next.userId ), true );
			}
		}
		updateReportReview( review ) {
			const row = this.reportRows.find(
				( item ) => Number( item.userId ) === this.reportStudent?.id
			);
			if ( ! row ) {
				return;
			}
			row.review = review;
			this.field( 'report-badges' ).innerHTML = reviewBadges( review )
				.map(
					( [ tone, label ] ) =>
						`<span class="ojp-status-badge ojp-status-badge--${ tone }">${ label }</span>`
				)
				.join( '' );
			this.field( 'review-state' ).textContent = reviewState( review );
			for ( const action of [ 'review-save', 'note-save' ] ) {
				this.field( 'report-panel' ).querySelector(
					`[data-action="${ action }"]`
				).dataset.revision = String( Number( review.revision ) || 0 );
			}
			this.syncReportActions();
		}
		syncReportActions() {
			const dirty = this.hasReportChanges(),
				blocked =
					this.bulkBusy ||
					this.reportLoading ||
					this.reportSaving ||
					! this.reportRows.length ||
					this.evaluation?.status === 'draft';
			this.root
				.querySelectorAll( '[data-view=results] [data-bulk-button]' )
				.forEach( ( button ) => {
					button.disabled = !! blocked || dirty;
				} );
			this.root
				.querySelectorAll(
					'[data-action=report-student],[data-select-report],[data-select-report-all]'
				)
				.forEach( ( control ) => {
					control.disabled = !! (
						this.bulkBusy ||
						this.reportLoading ||
						this.reportSaving
					);
				} );
			const r =
				this.reportRows.find(
					( row ) => Number( row.userId ) === this.reportStudent?.id
				)?.review || {};
			for ( const [ action, disabled ] of [
				[
					'approve-feedback',
					! r.scoreApproved || ! r.hasFeedback || r.feedbackApproved,
				],
				[
					'approve-note',
					! r.scoreApproved ||
						! r.hasNote ||
						( r.noteApproved && ! r.noteRecheck ),
				],
				[ 'publish-one', ! r.scoreApproved ],
			] ) {
				const button = this.field( 'report-panel' ).querySelector(
					`[data-action="${ action }"]`
				);
				if ( button ) {
					button.disabled = !! blocked || dirty || disabled;
				}
			}
			this.field( 'report-panel' )
				.querySelectorAll(
					'[data-action=review-save],[data-action=note-save]'
				)
				.forEach( ( button ) => {
					button.disabled = !! blocked;
				} );
			this.field( 'report-panel' )
				.querySelectorAll( 'textarea' )
				.forEach( ( input ) => {
					input.disabled = !! blocked;
				} );
			this.syncReportNavigation();
		}
		updateNoteCounter() {
			const input = this.field( 'report-panel' ).querySelector(
					'[data-note-field=note]'
				),
				counter = this.field( 'note-counter' );
			if ( input && counter ) {
				counter.textContent = `${ Array.from( input.value ).length } / 500자`;
			}
		}
		async saveReportPart( part, button ) {
			if (
				! this.reportStudent ||
				this.reportSaving ||
				button.disabled
			) {
				return;
			}
			const student = this.reportStudent,
				evaluation = this.evaluation,
				body = {
					revision: Number( button.dataset.revision ) || 0,
				},
				status = part === 'note' ? 'note-status' : 'review-status';
			const fields =
					part === 'note'
						? [ 'noteBasis', 'note' ]
						: reviewSections.map( ( [ key ] ) => key ),
				attribute =
					part === 'note' ? 'data-note-field' : 'data-review-field';
			for ( const key of fields ) {
				body[ key ] = this.field( 'report-panel' ).querySelector(
					`[${ attribute }="${ key }"]`
				).value;
			}
			this.reportSaving = true;
			this.syncReportActions();
			this.message( status, '저장하는 중입니다.' );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( evaluation.id ) }/reviews/${ student.id }${ part === 'note' ? '/note' : '' }`,
					{},
					body
				);
				if (
					this.reportStudent !== student ||
					this.evaluation !== evaluation ||
					this.view !== 'results'
				) {
					return;
				}
				for ( const key of fields ) {
					this.field( 'report-panel' ).querySelector(
						`[${ attribute }="${ key }"]`
					).value = data.review[ key ] || '';
				}
				this.reportDirty[ part ] = false;
				this.updateReportReview( data.review );
				this.renderReportList();
				this.updateNoteCounter();
				this.message(
					status,
					data.changed ? '저장했습니다.' : '바뀐 내용이 없습니다.'
				);
			} catch ( error ) {
				if ( this.reportStudent === student ) {
					this.message( status, error.message, true );
				}
			} finally {
				this.reportSaving = false;
				if ( this.view === 'results' ) {
					this.syncReportActions();
				}
			}
		}
		saveNote( button ) {
			return this.saveReportPart( 'note', button );
		}
		updateBulkCount() {
			const report = this.view === 'results',
				total = report
					? this.reportRows.length
					: Number( this.resultsData?.summary?.assigned ) || 0;
			this.field( report ? 'report-count' : 'bulk-count' ).textContent =
				`선택 ${ this.selected.size }명 / 전체 ${ total }명`;
			this.root
				.querySelectorAll( '[data-action=clear-selection]' )
				.forEach( ( button ) => {
					button.hidden = ! this.selected.size;
				} );
			const boxes = [
					...this.root.querySelectorAll(
						'[data-view=evaluate] [data-select-user]'
					),
				],
				page = this.root.querySelector( '[data-select-page]' );
			if ( page ) {
				const on = boxes.filter( ( box ) => box.checked ).length;
				page.checked = !! boxes.length && on === boxes.length;
				page.indeterminate = on > 0 && on < boxes.length;
			}
			const all = this.root.querySelector( '[data-select-report-all]' );
			if ( all ) {
				const rows = this.visibleReportRows(),
					on = rows.filter( ( row ) =>
						this.selected.has( Number( row.userId ) )
					).length;
				all.checked = !! rows.length && on === rows.length;
				all.indeterminate = on > 0 && on < rows.length;
			}
		}
		/** Checked learners, otherwise every learner with a record in the chosen 배포본. Read from the server so other pages are included. */
		async bulkTargets() {
			const all = await this.api(
				`/typing/evaluations/${ encodeURIComponent( this.evaluation.id ) }/results`,
				{
					export: 1,
					...( this.deployment
						? {
								group: this.deployment,
							}
						: {} ),
				}
			);
			const rows = requireArray( all.rows );
			const picked = this.selected.size
				? rows.filter( ( row ) =>
						this.selected.has( Number( row.userId ) )
					)
				: rows.filter( ( row ) => row.status !== 'absent' );
			return {
				rows: picked,
				evaluation: {
					...this.evaluation,
					...all.evaluation,
				},
			};
		}
		// Server bulk endpoint, at most 100 learners per request, sent in order.
		async bulkRequest( action, ids, dryRun, options = {} ) {
			const merged = {
				results: [],
				counts: {
					success: 0,
					skipped: 0,
					failed: 0,
				},
				scoreOnly: 0,
				withNotes: 0,
			};
			for ( let i = 0; i < ids.length; i += 100 ) {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( this.evaluation.id ) }/reviews/bulk`,
					{},
					{
						action,
						userIds: ids.slice( i, i + 100 ),
						dryRun,
						...( action === 'publish' ? options : {} ),
					}
				);
				merged.results.push( ...requireArray( data.results ) );
				for ( const key of Object.keys( merged.counts ) ) {
					merged.counts[ key ] += Number( data.counts?.[ key ] ) || 0;
				}
				merged.scoreOnly += Number( data.scoreOnly ) || 0;
				merged.withNotes += Number( data.withNotes ) || 0;
			}
			return merged;
		}
		reasonSummary( results, outcome ) {
			const counts = new Map();
			for ( const r of results ) {
				if ( r.outcome === outcome && r.reason ) {
					counts.set( r.reason, ( counts.get( r.reason ) || 0 ) + 1 );
				}
			}
			return [ ...counts ]
				.map( ( [ reason, n ] ) => `${ reason } ${ n }명` )
				.join( ', ' );
		}
		bulkDialog( title, html, confirmLabel ) {
			const dialog = this.field( 'bulk-dialog' );
			this.field( 'bulk-title' ).textContent = title;
			this.field( 'bulk-body' ).innerHTML = html;
			this.field( 'bulk-confirm' ).hidden = ! confirmLabel;
			this.field( 'bulk-confirm' ).textContent = confirmLabel || '확인';
			this.field( 'bulk-cancel' ).textContent = confirmLabel
				? '취소'
				: '닫기';
			if ( ! dialog.open ) {
				dialog.showModal();
			}
			( confirmLabel
				? this.field( 'bulk-confirm' )
				: this.field( 'bulk-cancel' )
			).focus( {
				preventScroll: true,
			} );
		}
		confirmBulk( action, preview ) {
			const { success, skipped, failed } = preview.counts;
			const lines = [
				`대상 ${ success }명, 건너뜀 ${ skipped }명${ skipped ? `(${ this.reasonSummary( preview.results, 'skipped' ) })` : '' }${ failed ? `, 실패 ${ failed }명(${ this.reasonSummary( preview.results, 'failed' ) })` : '' }`,
			];
			if ( action === 'score' ) {
				lines.push(
					'현재 자동 채점 결과(대표 회차)를 확정 점수로 저장합니다. 채점 기준과 점수는 바뀌지 않고, 피드백·특기사항·공개 상태도 그대로입니다.'
				);
			}
			if ( action === 'feedback' ) {
				lines.push(
					'피드백·잘한 점·다음에 해볼 것·종합 의견을 확정합니다. 점수·특기사항·공개 상태는 바뀌지 않습니다. 이미 공개한 학생은 다시 공개해야 학생 화면에 반영됩니다.'
				);
			}
			if ( action === 'note' ) {
				lines.push(
					'교사 관찰·평가 근거와 문장을 검토한 특기사항을 확정합니다. 점수·피드백·공개 상태는 바뀌지 않고, 결과 공개 때 특기사항도 공개를 켠 경우에만 학생에게 보입니다.'
				);
			}
			const title =
				bulkLabels[ action ] +
				( this.selected.size
					? ` · 선택 ${ this.selected.size }명`
					: ' · 전체' );
			if ( window.OJP && typeof window.OJP.confirm === 'function' ) {
				return window.OJP.confirm( {
					title,
					message: lines.join( ' ' ),
					confirmLabel: bulkLabels[ action ],
				} );
			}
			return new Promise( ( resolve ) => {
				this.bulkResolve = resolve;
				this.bulkDialog(
					title,
					lines
						.map( ( line ) => `<p>${ esc( line ) }</p>` )
						.join( '' ),
					bulkLabels[ action ]
				);
			} );
		}
		bulkReport( action, result, none = false ) {
			const { success, skipped, failed } = result.counts;
			const items = result.results
				.map(
					( r ) =>
						`<li data-outcome="${ esc( r.outcome ) }"><strong>${ esc( r.name ) }</strong><span class="ojp-status-badge ojp-status-badge--${ ( () => {
							if ( r.outcome === 'success' ) {
								return 'success';
							}
							if ( r.outcome === 'failed' ) {
								return 'danger';
							}
							return 'neutral';
						} )() }">${ esc( outcomeLabels[ r.outcome ] || r.outcome ) }</span>${ r.reason ? `<small>${ esc( r.reason ) }</small>` : '' }</li>`
				)
				.join( '' );
			this.bulkDialog(
				bulkLabels[ action ] +
					( none ? ' · 처리할 학생 없음' : ' · 결과' ),
				`<p class="ojp-notice" role="status" data-field="bulk-summary">${ none ? '처리할 수 있는 학생이 없습니다.' : `처리 ${ success }명` } · 건너뜀 ${ skipped }명${ failed ? ` · 실패 ${ failed }명` : '' }</p><ul class="ete-bulk-results" aria-label="학생별 처리 결과">${ items }</ul>`
			);
		}
		async runBulk( action, button, only = null ) {
			if (
				this.bulkBusy ||
				! this.evaluation ||
				this.evaluation.status === 'draft' ||
				! [ 'evaluate', 'results' ].includes( this.view )
			) {
				return;
			}
			this.bulkBusy = true;
			this.renderEvaluation();
			this.message(
				'message',
				bulkLabels[ action ] + ' 대상을 확인하는 중입니다.'
			);
			let opened = false;
			try {
				const ids =
					only ||
					( await this.bulkTargets() ).rows.map( ( row ) =>
						Number( row.userId )
					);
				if ( ! ids.length ) {
					this.message(
						'message',
						'처리할 학생이 없습니다. 응시 기록이 있는 학생을 선택하세요.',
						true
					);
					return;
				}
				if ( action === 'publish' ) {
					opened = await this.runPublish( ids, button );
					return;
				}
				const preview = await this.bulkRequest( action, ids, true );
				this.message( 'message' );
				this.bulkOpener = button;
				opened = true;
				if ( ! preview.counts.success ) {
					this.bulkReport( action, preview, true );
					return;
				}
				const ok = await this.confirmBulk( action, preview );
				if ( ! ok ) {
					this.message( 'message', '일괄 처리를 취소했습니다.' );
					return;
				}
				this.message(
					'message',
					bulkLabels[ action ] + ' 처리 중입니다.'
				);
				const result = await this.bulkRequest( action, ids, false );
				this.selected.clear();
				this.bulkOpener = button;
				this.bulkReport( action, result );
				this.message(
					'message',
					`${ bulkLabels[ action ] }: 처리 ${ result.counts.success }명 · 건너뜀 ${ result.counts.skipped }명${ result.counts.failed ? ` · 실패 ${ result.counts.failed }명` : '' }`
				);
				await this.reloadReview();
			} catch ( error ) {
				this.message( 'message', error.message, true );
			} finally {
				this.bulkBusy = false;
				this.renderEvaluation();
				if (
					( ! opened || ! this.field( 'bulk-dialog' ).open ) &&
					button?.isConnected
				) {
					button.focus( {
						preventScroll: true,
					} );
				}
			}
		}
		reloadReview() {
			return this.view === 'results'
				? this.loadReport()
				: this.loadResults( this.page );
		}
		/**
		 * D-017 결과 공개 확인 창: 대상·건너뜀(이유), 점수 공개 범위 안내, 피드백 공개, 특기사항도 공개(기본 꺼짐).
		 * Options change the preview; the publish stores what was included.
		 * @param {number[]}    ids    Explicitly selected student identifiers.
		 * @param {HTMLElement} button Invoking control for focus restoration.
		 */
		async runPublish( ids, button ) {
			const options = {
				includeFeedback: true,
				includeNotes: false,
			};
			const render = ( preview ) => {
				const { success, skipped, failed } = preview.counts;
				const lines = [
					`대상 ${ success }명, 건너뜀 ${ skipped }명${ skipped ? `(${ this.reasonSummary( preview.results, 'skipped' ) })` : '' }${ failed ? `, 실패 ${ failed }명(${ this.reasonSummary( preview.results, 'failed' ) })` : '' }`,
				];
				if ( ! options.includeFeedback ) {
					lines.push( '피드백은 공개하지 않습니다.' );
				} else {
					lines.push(
						preview.scoreOnly
							? `이 중 ${ preview.scoreOnly }명은 피드백이 승인되지 않아 점수만 공개되고 피드백은 보이지 않습니다.`
							: '대상 학생에게 승인된 피드백이 함께 보입니다.'
					);
				}
				if ( options.includeNotes ) {
					lines.push(
						`승인된 특기사항 ${ preview.withNotes || 0 }명분을 함께 공개합니다. 승인되지 않은 특기사항은 보이지 않습니다.`
					);
				}
				return lines
					.map( ( line ) => `<p>${ esc( line ) }</p>` )
					.join( '' );
			};
			let preview = await this.bulkRequest(
				'publish',
				ids,
				true,
				options
			);
			this.message( 'message' );
			this.bulkOpener = button;
			const title =
				bulkLabels.publish +
				( () => {
					if (
						ids.length === 1 &&
						this.view === 'results' &&
						this.reportStudent
					) {
						return ` · ${ this.reportStudent.name }`;
					}
					if ( this.selected.size ) {
						return ` · 선택 ${ this.selected.size }명`;
					}
					return ' · 전체';
				} )();
			const body = `<div data-field="publish-summary" role="status" aria-live="polite">${ render( preview ) }</div>
                <fieldset class="ete-publish-options"><legend>공개 범위</legend>
                <p class="ete-meta">점수: 자동 채점 결과(유효 CPM · 입력 정확도 · 루브릭 총점과 기준별 점수)는 응시를 마치면 학생 본인에게 보입니다. 점수 공개 범위는 바뀌지 않습니다.</p>
                <label class="ete-check-row"><input type="checkbox" data-publish-option="includeFeedback" checked> <span>피드백 공개 (승인된 학생만)</span></label>
                <label class="ete-check-row"><input type="checkbox" data-publish-option="includeNotes"> <span>특기사항도 공개 (승인된 학생만)</span></label>
                <p class="ete-meta">이미 공개한 학생도 고친 피드백·특기사항은 다시 공개해야 학생 화면에 반영됩니다. 점수 미승인 학생은 건너뜁니다.</p></fieldset>`;
			this.publishPreview = async () => {
				for ( const box of this.field( 'bulk-body' ).querySelectorAll(
					'[data-publish-option]'
				) ) {
					options[ box.dataset.publishOption ] = box.checked;
				}
				const summary = this.field( 'bulk-body' ).querySelector(
					'[data-field=publish-summary]'
				);
				if ( ! summary ) {
					return;
				}
				this.field( 'bulk-confirm' ).disabled = true;
				summary.textContent = '공개 대상을 다시 확인하는 중입니다.';
				try {
					preview = await this.bulkRequest(
						'publish',
						ids,
						true,
						options
					);
					summary.innerHTML = render( preview );
					this.field( 'bulk-confirm' ).disabled =
						! preview.counts.success;
				} catch ( error ) {
					summary.textContent = error.message;
				}
			};
			const ok = await new Promise( ( resolve ) => {
				this.bulkResolve = resolve;
				this.bulkDialog( title, body, bulkLabels.publish );
				this.field( 'bulk-confirm' ).disabled =
					! preview.counts.success;
			} );
			this.publishPreview = null;
			this.field( 'bulk-confirm' ).disabled = false;
			if ( ! ok ) {
				this.message( 'message', '결과 공개를 취소했습니다.' );
				return false;
			}
			this.message( 'message', '결과 공개 처리 중입니다.' );
			const result = await this.bulkRequest(
				'publish',
				ids,
				false,
				options
			);
			this.selected.clear();
			this.bulkOpener = button;
			this.bulkReport( 'publish', result );
			this.message(
				'message',
				`${ bulkLabels.publish }: 처리 ${ result.counts.success }명 · 건너뜀 ${ result.counts.skipped }명${ result.counts.failed ? ` · 실패 ${ result.counts.failed }명` : '' }${ options.includeNotes ? ` · 특기사항 포함 ${ result.withNotes || 0 }명` : '' }`
			);
			await this.reloadReview();
			return true;
		}
		/**
		 * One learner: 점수 승인 (평가), 피드백 승인 · 특기사항 승인 · 결과 공개 (보고서).
		 * Same server rules as the bulk actions.
		 * @param {string}      action Explicit approval or publication command.
		 * @param {HTMLElement} button Invoking control for focus restoration.
		 */
		async runSingle( action, button ) {
			const student =
				this.view === 'results' ? this.reportStudent : this.student;
			if (
				! student ||
				this.bulkBusy ||
				! this.evaluation ||
				this.evaluation.status === 'draft'
			) {
				return;
			}
			const id = Number( student.id );
			if ( action === 'publish' ) {
				return this.runBulk( 'publish', button, [ id ] );
			}
			const status = ( () => {
				if ( this.view === 'results' ) {
					if ( action === 'note' ) {
						return 'note-status';
					}
					return 'review-status';
				}
				return 'score-status';
			} )();
			this.bulkBusy = true;
			button.disabled = true;
			this.message( status, singleLabels[ action ] + ' 중입니다.' );
			try {
				const result = await this.bulkRequest( action, [ id ], false );
				const r = result.results[ 0 ] || {};
				const text =
					r.outcome === 'success'
						? singleLabels[ action ] + '했습니다.'
						: `${ singleLabels[ action ] }하지 않았습니다: ${ r.reason || '확인 필요' }`;
				if ( this.view === 'results' ) {
					await this.loadReport( id );
					this.message( status, text, r.outcome !== 'success' );
				} else {
					await this.loadResults( this.page );
					await this.loadAttempts( student.id, student.name );
					this.message( status, text, r.outcome !== 'success' );
				}
			} catch ( error ) {
				if ( this.field( status ) ) {
					this.message( status, error.message, true );
				}
			} finally {
				this.bulkBusy = false;
				this.renderEvaluation();
				if ( button.isConnected ) {
					button.disabled = false;
				}
			}
		}
		reportSheet( row, evaluation ) {
			const r = row.review || {},
				snapshot = r.scoreApproved && r.score ? r.score : row,
				rubric = snapshot.rubricResult || null,
				criteria = evaluation.rubric || [];
			const finished =
				row.resultStatus === 'finished' ||
				!! ( r.scoreApproved && r.score );
			const section = ( key, label ) =>
				`<section class="ojp-report-sheet__section"><h3>${ label }</h3>${ r[ key ] ? `<p>${ esc( r[ key ] ) }</p>` : '<p class="ojp-report-sheet__empty">작성하지 않음</p>' }</section>`;
			const level = ( i ) => {
				if ( criteria[ i ]?.metric === 'inputAccuracy' ) {
					return accuracy( snapshot.inputAccuracy );
				}
				if ( criteria[ i ] ) {
					return cpm( snapshot.effectiveCpm ) + ' CPM';
				}
				return '-';
			};
			const score = rubric
				? `<div class="ojp-report-sheet__score"><span>점수</span><strong>${ esc( metric( rubric.total ) ) } / ${ esc( metric( rubric.maximum ) ) }</strong></div>`
				: `<div class="ojp-report-sheet__score"><span>결과</span><strong>${ finished ? `${ esc( cpm( snapshot.effectiveCpm ) ) } CPM · ${ esc( accuracy( snapshot.inputAccuracy ) ) }` : '완료 기록 없음' }</strong></div>`;
			const body = rubric
				? rubric.criteria
						.map(
							( c, i ) =>
								`<tr><td>${ esc( c.label ) }</td><td>${ esc( level( i ) ) }</td><td>${ esc( metric( c.score ) ) } / ${ esc( metric( c.max_score ) ) }</td></tr>`
						)
						.join( '' )
				: `<tr><td>유효 CPM</td><td>${ finished ? esc( cpm( snapshot.effectiveCpm ) ) : '-' }</td><td>-</td></tr><tr><td>입력 정확도 (기준 ${ esc( accuracy( evaluation.minAccuracy ) ) })</td><td>${ finished ? esc( accuracy( snapshot.inputAccuracy ) ) : '-' }</td><td>${ ( () => {
						if ( finished ) {
							if ( snapshot.qualified ) {
								return '충족';
							}
							return '미달';
						}
						return '-';
					} )() }</td></tr>`;
			const today = new Intl.DateTimeFormat( 'sv-SE', {
				year: 'numeric',
				month: '2-digit',
				day: '2-digit',
			} ).format( new Date() );
			return `<article class="ojp-report-sheet"><header class="ojp-report-sheet__head"><div><p class="ojp-report-sheet__meta">코드 타이핑 평가 · ${ esc( ( row.groups || [] ).join( ', ' ) || ( evaluation.contextLabels || [] ).join( ', ' ) ) }</p><h2>${ esc( evaluation.title ) }</h2></div><div class="ojp-report-sheet__student">${ esc( row.name ) }</div></header>${ score }<table><thead><tr><th>평가 기준</th><th>수준</th><th>점수</th></tr></thead><tbody>${ body }</tbody></table>${ reviewSections.map( ( [ key, label ] ) => section( key, label ) ).join( '' ) }<footer class="ojp-report-sheet__foot"><span>작성일 ${ esc( today ) }</span><span>${ esc( reviewState( r ) ) }</span></footer></article>`;
		}
		studentWorkSheet( data ) {
			if (
				window.OJP &&
				typeof window.OJP.reportStudentWork === 'function'
			) {
				return window.OJP.reportStudentWork( data );
			}
			const node = ( tag, text, cls ) => {
				const el = document.createElement( tag );
				if ( cls ) {
					el.className = cls;
				}
				if ( text !== undefined ) {
					el.textContent = text;
				}
				return el;
			};
			const sheet = node(
				'article',
				undefined,
				'ojp-report-sheet ojp-report-sheet--student-work'
			);
			sheet.style.cssText =
				'break-inside:auto;page-break-inside:auto;height:auto;max-height:none;overflow:visible';
			sheet.append(
				node( 'h2', data.activity + ' · 학생 작성 내용' ),
				node( 'p', data.student, 'ojp-report-sheet__student' )
			);
			for ( const entry of data.sections ) {
				const section = node(
						'section',
						undefined,
						'ojp-report-sheet__section'
					),
					text = node( 'pre', entry.text );
				section.style.cssText =
					'break-inside:auto;page-break-inside:auto';
				text.style.cssText =
					'white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;max-width:100%;overflow:visible;break-inside:auto;page-break-inside:auto';
				section.append( node( 'h3', entry.label ), text );
				sheet.append( section );
			}
			return sheet;
		}
		async printReports() {
			if ( this.bulkBusy || ! this.evaluation ) {
				return;
			}
			const currentEvaluation = this.evaluation,
				currentDeployment = this.deployment,
				currentView = this.view,
				withWork = !! this.root.querySelector(
					'[data-include-student-work]'
				)?.checked;
			const assertPrintScope = () => {
				if (
					this.evaluation !== currentEvaluation ||
					this.deployment !== currentDeployment ||
					this.view !== currentView
				) {
					throw new Error(
						'평가가 변경되었습니다. 보고서를 다시 출력하세요.'
					);
				}
			};
			this.bulkBusy = true;
			this.renderEvaluation();
			this.message( 'message', '학생별 보고서를 준비하는 중입니다.' );
			try {
				const { rows, evaluation } = await this.bulkTargets();
				assertPrintScope();
				const students = rows.filter(
						( row ) =>
							row.status !== 'absent' || row.review?.hasFeedback
					),
					sheets = [];
				for ( const row of students ) {
					sheets.push( this.reportSheet( row, evaluation ) );
					if ( withWork ) {
						const sections = [];
						if ( row.resultStatus === 'finished' ) {
							const original = await this.api(
								`/typing/evaluations/${ encodeURIComponent( currentEvaluation.id ) }/receipts/${ encodeURIComponent( row.userId ) }/original`
							);
							assertPrintScope();
							const snapshot =
								row.review?.scoreApproved && row.review.score
									? row.review.score
									: row;
							const attempt = requireArray(
								original.attempts
							).find(
								( item ) =>
									item.runId ===
										( snapshot.runId ?? snapshot.id ) &&
									item.attemptNo === snapshot.attemptNo
							);
							if (
								original.evaluationId !==
									currentEvaluation.id ||
								original.userId !== row.userId ||
								! attempt
							) {
								throw new Error(
									'보고서와 저장 원문 회차가 다릅니다. 다시 불러온 뒤 출력하세요.'
								);
							}
							if ( ! Array.isArray( attempt.texts ) ) {
								sections.push( {
									label: `${ Number( attempt.attemptNo ) }회차`,
									text: '학생이 작성한 내용이 기록되지 않았거나 저장된 입력 이력으로 복원할 수 없습니다.',
								} );
							} else {
								attempt.texts.forEach( ( text, index ) => {
									if ( typeof text === 'string' ) {
										sections.push( {
											label: `${ Number( attempt.attemptNo ) }회차 · 입력 ${ index + 1 }`,
											text:
												text ||
												'입력한 내용이 없습니다.',
										} );
									}
								} );
							}
						}
						if ( ! sections.length ) {
							sections.push( {
								label: '저장 원문',
								text:
									row.resultStatus === 'running'
										? '완료된 응시 원문이 없습니다.'
										: '학생이 작성한 내용이 기록되지 않았습니다.',
							} );
						}
						sheets.push(
							this.studentWorkSheet( {
								student: row.name,
								activity: evaluation.title,
								sections,
							} )
						);
					}
				}
				if ( ! students.length ) {
					this.message(
						'message',
						'출력할 학생 보고서가 없습니다. 응시 기록이 있는 학생을 선택하세요.',
						true
					);
					return;
				}
				const title = evaluation.title + ' 학생별 보고서';
				if (
					window.OJP &&
					typeof window.OJP.printReports === 'function'
				) {
					window.OJP.printReports( sheets, {
						title,
					} );
				} else {
					// Older platform without OJP.printReports: a print window with the same sheet classes and minimal print CSS.
					const win = window.open( '', '_blank' );
					if ( ! win ) {
						throw new Error(
							'인쇄 창을 열지 못했습니다. 팝업 차단을 해제한 뒤 다시 시도하세요.'
						);
					}
					const css =
						'@page{size:A4;margin:14mm}body{margin:0;font-family:system-ui,sans-serif;color:black;background:white}.ojp-report-sheet{break-after:page;page-break-after:always;overflow-wrap:anywhere}.ojp-report-sheet:last-child{break-after:auto;page-break-after:auto}.ojp-report-sheet__head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;padding-bottom:12px;border-bottom:2px solid black}.ojp-report-sheet__head h2{margin:0;font-size:20px}.ojp-report-sheet__meta{margin:0;color:dimgray;font-size:13px}.ojp-report-sheet__student{font-weight:700;font-size:17px}.ojp-report-sheet__score{display:flex;align-items:baseline;gap:8px;margin:16px 0 8px}.ojp-report-sheet__score strong{font-size:28px}.ojp-report-sheet table{width:100%;border-collapse:collapse;margin:8px 0;font-size:14px}.ojp-report-sheet th,.ojp-report-sheet td{padding:6px 8px;border:1px solid gray;text-align:start;vertical-align:top}.ojp-report-sheet thead th{background:gainsboro}.ojp-report-sheet__section{margin-top:16px}.ojp-report-sheet__section h3{margin:0 0 4px;font-size:15px}.ojp-report-sheet__section p{margin:0;white-space:pre-wrap}.ojp-report-sheet__empty{color:dimgray}.ojp-report-sheet__foot{display:flex;justify-content:space-between;gap:12px;margin-top:20px;padding-top:8px;border-top:1px solid gray;color:dimgray;font-size:13px}';
					const workCss =
						'.ojp-report-sheet--student-work,.ojp-report-sheet--student-work .ojp-report-sheet__section{break-inside:auto;page-break-inside:auto;height:auto;max-height:none;overflow:visible}.ojp-report-sheet--student-work pre{white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;max-width:100%;overflow:visible;break-inside:auto;page-break-inside:auto}';
					win.document.open();
					win.document.write(
						`<!doctype html><html lang="ko"><head><meta charset="utf-8"><title>${ esc( title ) }</title><style>${ css }${ workCss }</style></head><body></body></html>`
					);
					win.document.close();
					for ( const sheet of sheets ) {
						if ( typeof sheet === 'string' ) {
							const template =
								win.document.createElement( 'template' );
							template.innerHTML = sheet;
							win.document.body.append( template.content );
						} else {
							win.document.body.append(
								win.document.importNode( sheet, true )
							);
						}
					}
					win.focus();
					win.print();
				}
				this.message(
					'message',
					`학생 ${ students.length }명의 보고서를 출력합니다.`
				);
			} catch ( error ) {
				this.message( 'message', error.message, true );
			} finally {
				this.bulkBusy = false;
				this.renderEvaluation();
			}
		}
		reviewEditor( review, unfinished ) {
			const r = review || {};
			return `<section class="ete-review-editor" aria-labelledby="ete-review-title"><h4 id="ete-review-title">교사 피드백</h4><p class="ete-meta" data-field="review-state">${ esc( reviewState( r ) ) }${ r.scoreStale ? ' · 승인 뒤 대표 기록이 바뀜' : '' }</p>${ unfinished ? '<p class="ete-meta">완료한 응시가 없어 점수를 승인할 수 없습니다.</p>' : '' }
                <div class="ete-review-fields">${ reviewSections.map( ( [ key, label ] ) => `<label class="ojp-field"><span>${ label }</span><textarea class="ojp-input" data-review-field="${ key }" rows="3" maxlength="2000">${ esc( r[ key ] || '' ) }</textarea></label>` ).join( '' ) }</div>
                <div class="ete-actions"><span class="ete-message" data-field="review-status" role="status" aria-live="polite"></span><button type="button" class="ojp-button ojp-button--tinted" data-action="review-save" data-revision="${ Number( r.revision ) || 0 }">피드백 저장</button></div>
                <p class="ete-meta">저장한 내용을 고치면 피드백 승인이 해제됩니다. 승인과 공개는 보고서의 일괄 처리 막대에서 합니다(학생을 체크하면 그 학생만).</p></section>`;
		}
		async saveReview( button ) {
			if ( this.view === 'results' ) {
				return this.saveReportPart( 'feedback', button );
			}
			if ( ! this.student || button.disabled ) {
				return;
			}
			const student = this.student,
				body = {
					revision: Number( button.dataset.revision ) || 0,
				};
			for ( const [ key ] of reviewSections ) {
				body[ key ] =
					this.root.querySelector( `[data-review-field="${ key }"]` )
						?.value || '';
			}
			button.disabled = true;
			this.message( 'review-status', '저장하는 중입니다.' );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( this.evaluation.id ) }/reviews/${ encodeURIComponent( student.id ) }`,
					{},
					body
				);
				if ( this.student !== student || ! button.isConnected ) {
					return;
				}
				const r = data.review || {};
				button.dataset.revision = String( Number( r.revision ) || 0 );
				for ( const [ key ] of reviewSections ) {
					const box = this.root.querySelector(
						`[data-review-field="${ key }"]`
					);
					if ( box ) {
						box.value = r[ key ] || '';
					}
				}
				const row = this.resultsData?.rows.find(
					( item ) => String( item.userId ) === String( student.id )
				);
				if ( row ) {
					row.review = r;
					const cell = this.root.querySelector(
						`[data-participant-row][data-user-id="${ Number( student.id ) }"] .ete-review-cell`
					);
					if ( cell ) {
						cell.innerHTML =
							'<span class="ete-mobile-label" aria-hidden="true">점수 상태</span>' +
							this.reviewCell( row );
					}
				}
				this.field( 'review-state' ).textContent =
					reviewState( r ) +
					( r.scoreStale ? ' · 승인 뒤 대표 기록이 바뀜' : '' );
				this.message(
					'review-status',
					data.changed
						? '저장했습니다. 피드백 일괄 승인으로 확정하세요.'
						: '바뀐 내용이 없습니다.'
				);
			} catch ( error ) {
				if ( this.student === student && button.isConnected ) {
					this.message( 'review-status', error.message, true );
				}
			} finally {
				button.disabled = false;
			}
		}
		metricBar( row, kind ) {
			if ( row.status === 'absent' ) {
				return '<span class="ete-unmeasured">-</span>';
			}
			const value = Number(
					kind === 'cpm' ? row.effectiveCpm : row.inputAccuracy
				),
				max =
					kind === 'cpm'
						? Number( this.resultsData.comparison?.cpmMax || 1 )
						: 100,
				percent = Math.max( 0, Math.min( 100, ( 100 * value ) / max ) );
			const provisional = row.resultStatus === 'running',
				tone = ( () => {
					if ( kind === 'cpm' ) {
						return 'primary';
					}
					if ( row.inputAccuracy >= this.evaluation.minAccuracy ) {
						return 'success';
					}
					return 'warning';
				} )();
			return `<div class="ete-metric-value" data-tone="${ tone }" ${ provisional ? 'data-provisional' : '' }><strong>${ esc( kind === 'cpm' ? cpm( value ) : accuracy( value ) ) }</strong>${ ( () => {
				if ( provisional ) {
					return '<small>잠정</small>';
				}
				if ( row.attempts > 1 ) {
					return `<small>대표 ${ Number( row.attemptNo ) }회</small>`;
				}
				return '';
			} )() }</div><div class="ete-metric-track" data-tone="${ tone }" aria-hidden="true"><i style="width:${ percent.toFixed( 2 ) }%"></i>${ kind === 'accuracy' ? `<b style="left:${ Number( this.evaluation.minAccuracy ) }%"></b>` : '' }</div>`;
		}
		renderPagination( pagination ) {
			const { page, perPage, total, totalPages } = pagination;
			const first = total ? ( page - 1 ) * perPage + 1 : 0;
			const last = Math.min( page * perPage, total );
			this.field( 'pagination' ).hidden = false;
			this.field( 'pagination' ).innerHTML =
				`<span class="ete-page-count">조회 ${ esc( metric( total ) ) }명 / 전체 ${ Number( this.resultsData.summary.assigned ) }명 · ${ first }–${ last }</span><div class="ete-actions"><label class="ete-page-label">표시 <select class="ojp-select" data-per-page>${ [ 20, 50, 100 ].map( ( size ) => `<option value="${ size }" ${ size === perPage ? 'selected' : '' }>${ size }명</option>` ).join( '' ) }</select></label>${ this.iconButton( 'page', 'arrow-left', '이전 페이지', `data-page="${ page - 1 }"`, page <= 1 ) }<label class="ete-page-label">페이지 <input class="ojp-input ete-page-input" data-page-input type="number" min="1" max="${ Math.max( 1, totalPages ) }" step="1" value="${ page }" required></label><span>/ ${ Math.max( 1, totalPages ) }</span>${ this.iconButton( 'page', 'arrow-right', '다음 페이지', `data-page="${ page + 1 }"`, page >= totalPages ) }</div>`;
		}
		siteTime( value ) {
			if ( ! value ) {
				return '-';
			}
			let text = String( value ).trim().replace( ' ', 'T' );
			if ( ! /(?:Z|[+-]\d{2}:?\d{2})$/i.test( text ) ) {
				text += 'Z';
			}
			let date = new Date( text );
			if ( Number.isNaN( date.getTime() ) ) {
				return String( value );
			}
			let zone = this.config.timezone || 'UTC';
			const offset = /^([+-])(\d{2}):(\d{2})$/.exec( zone );
			if ( offset ) {
				date = new Date(
					date.getTime() +
						( offset[ 1 ] === '-' ? -1 : 1 ) *
							( Number( offset[ 2 ] ) * 60 +
								Number( offset[ 3 ] ) ) *
							60000
				);
				zone = 'UTC';
			}
			try {
				return new Intl.DateTimeFormat( 'ko-KR', {
					timeZone: zone,
					year: 'numeric',
					month: '2-digit',
					day: '2-digit',
					hour: '2-digit',
					minute: '2-digit',
					hourCycle: 'h23',
				} ).format( date );
			} catch {
				return (
					date.toISOString().slice( 0, 16 ).replace( 'T', ' ' ) +
					' UTC'
				);
			}
		}
		closeAttempts() {
			this.attemptsRequest++;
			if ( this.field( 'attempts-section' ).open ) {
				this.field( 'attempts-section' ).close();
			}
			this.field( 'attempts' ).innerHTML = '';
			this.field( 'attempts' ).setAttribute( 'aria-busy', 'false' );
		}
		async comparisonFor( user, id ) {
			const key = id + ':' + user;
			if ( ! this.comparisons.has( key ) ) {
				this.comparisons.set(
					key,
					await this.api(
						`/typing/evaluations/${ encodeURIComponent( id ) }/comparison`,
						{
							userId: user,
						}
					)
				);
			}
			return this.comparisons.get( key );
		}
		async openComparison() {
			if ( ! this.evaluation || ! this.resultsData ) {
				return;
			}
			const id = this.evaluation.id,
				request = ++this.comparisonRequest;
			this.comparisons.clear();
			this.comparisonRows = this.resultsData.rows.map( ( row ) => ( {
				...row,
			} ) );
			this.field( 'comparison-title' ).textContent =
				this.evaluation.title + ' · 새 기준 비교';
			this.field( 'comparison-dialog' ).showModal();
			this.field( 'comparison-title' ).focus( {
				preventScroll: true,
			} );
			this.renderComparison();
			this.field( 'comparison-progress' ).textContent = '비교 준비';
			let done = 0;
			for ( const row of this.comparisonRows ) {
				if ( request !== this.comparisonRequest ) {
					return;
				}
				try {
					row.comparison = await this.comparisonFor( row.userId, id );
				} catch ( error ) {
					row.comparisonError = error.message;
				}
				if ( request !== this.comparisonRequest ) {
					return;
				}
				this.field( 'comparison-progress' ).textContent =
					`${ ++done } / ${ this.comparisonRows.length }명 비교`;
				this.renderComparison();
			}
		}
		renderComparison() {
			const rows = this.comparisonRows || [];
			const metricPair = ( record, formatted ) =>
				record ? formatted( record ) : '-';
			this.field( 'comparison-results' ).innerHTML =
				`<table class="ojp-table ete-comparison-values"><thead><tr><th>학생</th><th>기존 CPM</th><th>새 CPM</th><th>기존 정확도</th><th>새 정확도</th><th>차이·회차</th></tr></thead><tbody>${ rows
					.map( ( row ) => {
						const data = row.comparison,
							old = data?.recorded,
							next = data?.recalculated;
						const note =
							row.comparisonError ||
							( () => {
								if ( ! data ) {
									return '계산 중';
								}
								if ( ! data.attempts.length ) {
									return '완료 기록 없음';
								}
								if ( ! next ) {
									return '이력 부족';
								}
								if ( data.incomplete ) {
									return '일부 이력 부족';
								}
								if ( next.verificationIssue ) {
									return '전송 확인 필요';
								}
								if ( ! next.validCharacters ) {
									return '유효 입력 없음';
								}
								return '';
							} )();
						const details = data?.attempts.length
							? `<details><summary>회차별 비교</summary>${ data.attempts.map( ( a ) => `<div class="ete-comparison-attempt">${ Number( a.attemptNo ) }회 · ${ cpm( a.recorded.effectiveCpm ) } → ${ a.comparison.available ? cpm( a.comparison.metrics.effectiveCpm ) : '-' } CPM · ${ accuracy( a.recorded.inputAccuracy ) } → ${ a.comparison.available ? accuracy( a.comparison.metrics.inputAccuracy ) : '-' }${ ! a.comparison.available ? `<small>${ esc( a.comparison.reason ) }</small>` : '' }</div>` ).join( '' ) }</details>`
							: '';
						return `<tr data-comparison-user="${ Number( row.userId ) }"><th scope="row">${ esc( row.name ) }${ details }</th><td data-label="기존 CPM">${ metricPair( old, ( r ) => cpm( r.effectiveCpm ) ) }</td><td data-label="새 CPM" class="ete-new-metric">${ metricPair( next, ( r ) => cpm( r.effectiveCpm ) ) }</td><td data-label="기존 정확도">${ metricPair( old, ( r ) => accuracy( r.inputAccuracy ) ) }</td><td data-label="새 정확도" class="ete-new-metric">${ metricPair( next, ( r ) => accuracy( r.inputAccuracy ) ) }</td><td class="ete-comparison-difference">${ old && next ? `${ next.effectiveCpm - old.effectiveCpm >= 0 ? '+' : '' }${ metric( next.effectiveCpm - old.effectiveCpm ) } CPM<small>대표 ${ Number( old.attemptNo ) }회 → ${ Number( next.attemptNo ) }회</small>` : '' }${ note ? `<small>${ esc( note ) }</small>` : '' }</td></tr>`;
					} )
					.join( '' ) }</tbody></table>`;
		}
		async exportComparison() {
			if ( ! this.evaluation || this.comparisonExporting ) {
				return;
			}
			this.comparisonExporting = true;
			const button = this.root.querySelector(
				'[data-action=export-comparison]'
			);
			button.disabled = true;
			const request = ++this.comparisonRequest,
				evaluation = this.evaluation;
			this.comparisons.clear();
			try {
				const all = await this.api(
					`/typing/evaluations/${ encodeURIComponent( evaluation.id ) }/results`,
					{
						export: 1,
					}
				);
				if ( request !== this.comparisonRequest ) {
					return;
				}
				const rows = requireArray( all.rows );
				if (
					rows.length !== Number( all.pagination?.total ) ||
					rows.length > 2000
				) {
					throw Error( '전체 대상자 목록을 확인하지 못했습니다.' );
				}
				const records = [];
				let done = 0;
				for ( const row of rows ) {
					if ( request !== this.comparisonRequest ) {
						return;
					}
					const data = await this.comparisonFor(
							row.userId,
							evaluation.id
						),
						old = data.recorded,
						next = data.recalculated;
					records.push( [
						row.userId,
						row.name,
						( row.groups || [] ).join( ', ' ),
						old?.attemptNo ?? '',
						old?.effectiveCpm ?? '',
						old?.inputAccuracy ?? '',
						next?.attemptNo ?? '',
						next?.effectiveCpm ?? '',
						next?.inputAccuracy ?? '',
						old && next
							? Math.round(
									( next.effectiveCpm - old.effectiveCpm ) *
										10
								) / 10
							: '',
						( () => {
							if ( ! data.attempts.length ) {
								return '완료 기록 없음';
							}
							if ( ! next ) {
								return '원본 이력 부족';
							}
							if ( data.incomplete ) {
								return '일부 이력 부족';
							}
							if ( next.verificationIssue ) {
								return '전송 확인 필요';
							}
							return '비교 완료';
						} )(),
						evaluation.title,
						evaluation.version,
						data.version,
					] );
					this.field( 'comparison-progress' ).textContent =
						`CSV ${ ++done } / ${ rows.length }명`;
				}
				const header = [
					'학생 ID',
					'학생',
					'그룹',
					'기존 대표 회차',
					'기존 CPM',
					'기존 정확도 (%)',
					'새 기준 대표 회차',
					'새 CPM',
					'새 정확도 (%)',
					'CPM 차이',
					'비교 상태',
					'평가명',
					'기존 채점 기준',
					'비교 채점 기준',
				];
				const csv = [ header, ...records ]
						.map( ( row ) => row.map( csvCell ).join( ',' ) )
						.join( '\r\n' ),
					url = URL.createObjectURL(
						new Blob( [ csv ], {
							type: 'text/csv;charset=utf-8',
						} )
					);
				const link = document.createElement( 'a' );
				link.href = url;
				link.download =
					'typing-comparison-' + String( evaluation.id ) + '.csv';
				document.body.append( link );
				link.click();
				link.remove();
				setTimeout( () => URL.revokeObjectURL( url ), 1000 );
			} catch ( error ) {
				if ( request === this.comparisonRequest ) {
					this.field( 'comparison-progress' ).textContent =
						error.message;
				}
			} finally {
				this.comparisonExporting = false;
				button.disabled = false;
			}
		}
		async loadAttempts( userId, name ) {
			const request = ++this.attemptsRequest;
			this.student = {
				id: userId,
				name,
			};
			if ( ! this.field( 'attempts-section' ).open ) {
				this.field( 'attempts-section' ).showModal();
			}
			this.field( 'attempts-title' ).textContent =
				`${ name } · 응시 기록`;
			this.field( 'attempts-title' ).focus( {
				preventScroll: true,
			} );
			this.field( 'attempts' ).setAttribute( 'aria-busy', 'true' );
			this.field( 'attempts' ).innerHTML =
				this.state( '응시 기록을 불러오는 중입니다.' );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( this.evaluation.id ) }/attempts`,
					{
						userId,
					}
				);
				if ( request !== this.attemptsRequest ) {
					return;
				}
				const attempts = requireArray( data.attempts );
				const selected = this.resultsData?.rows.find(
					( row ) => String( row.userId ) === String( userId )
				);
				const facts = ( row ) =>
					`<dl class="ete-attempt-facts">${ [ [ '유효 글자', metric( row.validCharacters ) ], [ [ 'typing-verified-v4', 'typing-verified-v5' ].includes( row.version ) ? '남은 오타' : '누적 오타', metric( row.mistakes ) ], ...( [ 'typing-verified-v4', 'typing-verified-v5' ].includes( row.version ) ? [ [ '누적 오타 (수정 전)', metric( row.historicalMistakes ) ] ] : [] ), [ '작성 일치율', accuracy( row.finalAccuracy ) ], [ '완성 코드', metric( row.samplesCompleted ) ], [ '검정 시간', metric( row.durationSeconds ) + '초' ], [ '완료 시각', this.siteTime( row.completedAt ) ] ].map( ( [ label, value ] ) => `<div><dt>${ label }</dt><dd>${ esc( value ) }</dd></div>` ).join( '' ) }${ row.rubricResult ? `<div><dt>루브릭 총점</dt><dd>${ metric( row.rubricResult.total ) } / ${ metric( row.rubricResult.maximum ) }점</dd></div>${ rubricItems( row.rubricResult ) }` : '' }</dl>`;
				const overview = selected
					? `<p class="ete-meta">${ esc( ( selected.groups || [] ).join( ' · ' ) ) } · ID ${ Number( userId ) }</p><dl class="ete-student-overview"><div><dt>유효 CPM</dt><dd>${ esc( cpm( selected.effectiveCpm ) ) }</dd></div><div><dt>입력 정확도</dt><dd>${ esc( accuracy( selected.inputAccuracy ) ) }</dd></div><div><dt>${ selected.resultStatus === 'running' ? '잠정 기록' : '대표 기록' }</dt><dd>${ Number( selected.attemptNo ) }회</dd></div></dl>`
					: '';
				this.field( 'attempts-title' ).textContent =
					`${ name } · 응시 기록·피드백`;
				this.field( 'attempts' ).innerHTML =
					this.reviewEditor(
						data.review,
						! attempts.some( ( a ) => a.status === 'finished' )
					) +
					( attempts.length
						? overview +
							`<table class="ete-attempt-table"><thead><tr><th scope="col">회차</th><th scope="col">응시 상태</th><th scope="col">유효 CPM</th><th scope="col">입력 정확도</th></tr></thead><tbody>${ attempts.map( ( row ) => `<tr><th scope="row">${ Number( row.attemptNo ) }회${ row.id === selected?.id ? '<small>대표</small>' : '' }</th><td>${ badge( row.status ) }${ qualified( row ) }</td><td><strong>${ esc( cpm( row.effectiveCpm ) ) }</strong>${ row.status === 'running' ? '<small>잠정</small>' : '' }</td><td><strong>${ esc( accuracy( row.inputAccuracy ) ) }</strong></td></tr><tr><td colspan="4"><details class="ete-attempt-details" ${ attempts.length === 1 ? 'open' : '' }><summary>${ Number( row.attemptNo ) }회 입력 내역</summary>${ facts( row ) }</details></td></tr>` ).join( '' ) }</tbody></table>`
						: this.state( '응시 기록이 없습니다.' ) );
			} catch ( error ) {
				if ( request === this.attemptsRequest ) {
					this.field( 'attempts' ).innerHTML = this.state(
						error.message,
						'retry-attempts'
					);
				}
			} finally {
				if ( request === this.attemptsRequest ) {
					this.field( 'attempts' ).setAttribute(
						'aria-busy',
						'false'
					);
				}
			}
		}
		async exportCsv() {
			if ( ! this.resultsData || this.exporting ) {
				return;
			}
			this.exporting = true;
			const request = ++this.exportRequest;
			const evaluation = {
				...this.evaluation,
			};
			const expected = this.resultsData.pagination.total;
			this.field( 'export-button' ).disabled = true;
			this.message( 'message', '전체 결과를 내보내는 중입니다.' );
			try {
				const data = await this.api(
					`/typing/evaluations/${ encodeURIComponent( evaluation.id ) }/results`,
					{
						export: 1,
						...( this.deployment
							? {
									group: this.deployment,
								}
							: {} ),
					}
				);
				if ( request !== this.exportRequest ) {
					return;
				}
				const rows = requireArray( data.rows );
				const total =
					data.pagination?.total ??
					data.summary?.assigned ??
					expected;
				if ( rows.length > 2000 || total > 2000 ) {
					throw new Error(
						'CSV 내보내기는 대상자 2,000명까지 가능합니다.'
					);
				}
				if ( rows.length !== Number( total ) ) {
					throw new Error(
						'전체 대상자 결과를 받지 못해 내보내기를 중단했습니다. 결과를 새로고침해 주세요.'
					);
				}
				const current = [
					'typing-verified-v4',
					'typing-verified-v5',
				].includes( evaluation.version );
				const header = [
					'학생 ID',
					'학생',
					'그룹',
					'참여 상태',
					'응시 횟수',
					'표시 기록',
					'대표 회차',
					'유효 CPM',
					current ? '수정 후 정확도 (%)' : '입력 정확도 (%)',
					'작성 일치율 (%)',
					'유효 글자',
					current ? '남은 오타' : '오타',
					'정확도 기준',
					'완료 시각',
					'평가명',
					'채점 버전',
					'제한시간 (초)',
					'줄 끝 입력',
					...( current ? [ '누적 오타 (수정 전)' ] : [] ),
				];
				const criteria =
					data.evaluation?.rubric ?? evaluation.rubric ?? [];
				if ( criteria.length ) {
					header.push(
						'루브릭 총점',
						'루브릭 만점',
						...criteria.flatMap( ( c ) => [
							c.label + ' 점수',
							c.label + ' 만점',
						] )
					);
				}
				const records = rows.map( ( row ) => {
					const absent = row.status === 'absent';
					return [
						row.userId,
						row.name,
						( row.groups || [] ).join( ', ' ),
						statusLabel( row.status ),
						row.attempts,
						( () => {
							if ( absent ) {
								return '';
							}
							if ( row.resultStatus === 'running' ) {
								return '잠정';
							}
							return '확정';
						} )(),
						absent ? '' : row.attemptNo,
						...[
							'effectiveCpm',
							'inputAccuracy',
							'finalAccuracy',
							'validCharacters',
							'mistakes',
						].map( ( key ) => ( absent ? '' : row[ key ] ) ),
						( () => {
							if ( row.verificationIssue ) {
								return '입력 이력 확인 필요';
							}
							if (
								( row.resultStatus || row.status ) ===
									'finished' &&
								typeof row.qualified === 'boolean'
							) {
								if ( row.qualified ) {
									return '충족';
								}
								return '기준 미달';
							}
							return '';
						} )(),
						row.completedAt ? this.siteTime( row.completedAt ) : '',
						evaluation.title,
						evaluation.version,
						evaluation.durationSeconds,
						evaluation.lineEnding === 'space-enter'
							? 'Space·Enter'
							: 'Enter만',
						...( current
							? [
									absent
										? ''
										: ( row.historicalMistakes ??
											row.mistakes ),
								]
							: [] ),
						...( criteria.length
							? [
									row.rubricResult?.total ?? '',
									row.rubricResult?.maximum ?? '',
									...criteria.flatMap( ( _, i ) => [
										row.rubricResult?.criteria[ i ]
											?.score ?? '',
										row.rubricResult?.criteria[ i ]
											?.max_score ?? '',
									] ),
								]
							: [] ),
					];
				} );
				const csv = [ header, ...records ]
					.map( ( row ) => row.map( csvCell ).join( ',' ) )
					.join( '\r\n' );
				const url = URL.createObjectURL(
					new Blob( [ csv ], {
						type: 'text/csv;charset=utf-8',
					} )
				);
				const link = document.createElement( 'a' );
				link.href = url;
				link.download = `typing-evaluation-${ String( evaluation.id ).replace( /[^a-zA-Z0-9_-]/g, '_' ) }.csv`;
				this.root.appendChild( link );
				link.click();
				link.remove();
				window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
				this.message(
					'message',
					`전체 ${ rows.length }명의 CSV를 내보냈습니다.`
				);
			} catch ( error ) {
				if ( request === this.exportRequest ) {
					this.message( 'message', error.message, true );
				}
			} finally {
				this.exporting = false;
				this.field( 'export-button' ).disabled = ! this.resultsData;
			}
		}
	}
	const init = () =>
		document
			.querySelectorAll( '[data-typing-evaluations]' )
			.forEach( ( root ) => {
				if ( root.__eduTypingEvaluations ) {
					return;
				}
				try {
					root.__eduTypingEvaluations = new TypingEvaluations( root );
				} catch {
					root.querySelector( '[data-field="message"]' ).textContent =
						'평가 화면을 준비하지 못했습니다. 페이지를 새로고침해 주세요.';
				}
			} );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
