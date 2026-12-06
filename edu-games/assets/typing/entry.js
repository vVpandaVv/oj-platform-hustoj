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
	const icon = ( name, url ) =>
		`<svg class="ete-student-icon" aria-hidden="true" focusable="false"><use href="${ h( url ) }#${ name }"></use></svg>`;
	const duration = ( n ) =>
		Number( n ) % 60 === 0
			? `${ Number( n ) / 60 }분`
			: `${ Number( n ) }초`;
	const number = ( n, digits = 0 ) =>
		n === null ||
		n === undefined ||
		n === '' ||
		! Number.isFinite( Number( n ) )
			? '미측정'
			: Number( n ).toLocaleString( 'ko-KR', {
					maximumFractionDigits: digits,
				} );
	const versionLabel = ( v ) => {
		if ( v === 'typing-verified-v5' ) {
			return '검정 v5';
		}
		if ( v === 'typing-verified-v4' ) {
			return '검정 v4';
		}
		return v === 'typing-verified-v2' ? '검정 v2' : '검정 v3';
	};
	const active = ( e ) =>
		( e.attempts || [] ).find( ( a ) => a.status === 'running' && a.token );
	const available = ( e ) =>
		!! active( e ) ||
		( e.status === 'open' &&
			( e.participation?.canStart ??
				( e.attempts || [] ).length < e.maxAttempts ) );
	const status = ( e ) => {
		if ( e.participation?.status ) {
			return e.participation.status;
		}
		if ( active( e ) ) {
			return 'running';
		}
		return e.result ? 'finished' : 'absent';
	};
	const states = { absent: '미응시', running: '응시 중', finished: '완료' };
	const tone = ( s ) => {
		if ( s === 'running' ) {
			return 'warning';
		}
		return s === 'finished' ? 'success' : 'neutral';
	};
	const taskState = ( e ) => {
		if ( status( e ) !== 'finished' ) {
			return 'todo';
		}
		return e.result?.verificationIssue ? 'submitted' : 'result';
	};
	const taskLabels = {
		todo: '할 일',
		submitted: '제출함',
		result: '결과',
		all: '전체',
	};
	const badgeTone = ( e ) => {
		const s = status( e );
		if ( s === 'finished' ) {
			return e.result?.verificationIssue ? 'warning' : 'success';
		}
		if ( s === 'running' ) {
			return 'warning';
		}
		if ( available( e ) ) {
			return 'info';
		}
		return e.status === 'closed' || e.participation?.window === 'ended'
			? 'danger'
			: 'info';
	};
	const deadline = ( e ) => {
		const at = Number( e.closesAt );
		if ( ! Number.isFinite( at ) || ! e.closesAt ) {
			return e.status === 'closed' ? '마감됨' : '마감 직접 안내';
		}
		try {
			return (
				new Intl.DateTimeFormat( 'ko-KR', {
					month: 'numeric',
					day: 'numeric',
					hour: '2-digit',
					minute: '2-digit',
					hourCycle: 'h23',
				} ).format( new Date( at * 1000 ) ) + ' 마감'
			);
		} catch {
			return '마감 일시 있음';
		}
	};
	const csvCell = ( value ) => {
		let text = String( value ?? '' );
		if ( /^\s*[=+@-]|^[\t\r\n]/.test( text ) ) {
			text = "'" + text;
		}
		return '"' + text.replace( /"/g, '""' ) + '"';
	};
	function downloadResult( e, attempts, name = '' ) {
		const done = attempts.filter( ( a ) => a.status === 'finished' );
		if ( ! done.length ) {
			throw Error( '저장된 완료 결과가 없습니다.' );
		}
		const current = [ 'typing-verified-v4', 'typing-verified-v5' ].includes(
			e.version
		);
		const header = [
			'평가명',
			'이름',
			'회차',
			'채점 버전',
			'제한시간 (초)',
			'줄 끝 입력',
			'유효 CPM',
			current ? '수정 후 정확도 (%)' : '입력 정확도 (%)',
			'작성 일치율 (%)',
			'유효 글자',
			current ? '남은 오타' : '수정 전 포함 오타',
			'정확도 기준 (%)',
			'판정',
			'완료 시각 (UTC)',
			...( current ? [ '누적 오타 (수정 전)' ] : [] ),
		];
		const criteria = e.rubric || [];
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
		const rows = done.map( ( a ) => [
			e.title,
			name,
			a.attemptNo || 1,
			a.version || e.version,
			e.durationSeconds,
			e.lineEnding === 'space-enter' ? 'Space·Enter' : 'Enter만',
			a.effectiveCpm,
			a.inputAccuracy,
			a.finalAccuracy,
			a.validCharacters,
			a.mistakes,
			e.minAccuracy,
			criterion( a ),
			a.completedAt || '',
			...( current ? [ a.historicalMistakes ?? a.mistakes ] : [] ),
			...( criteria.length
				? [
						a.rubricResult?.total ?? '',
						a.rubricResult?.maximum ?? '',
						...criteria.flatMap( ( _, i ) => [
							a.rubricResult?.criteria[ i ]?.score ?? '',
							a.rubricResult?.criteria[ i ]?.max_score ?? '',
						] ),
					]
				: [] ),
		] );
		const csv = [ header, ...rows ]
			.map( ( row ) => row.map( csvCell ).join( ',' ) )
			.join( '\r\n' );
		const url = URL.createObjectURL(
				new Blob( [ csv ], { type: 'text/csv;charset=utf-8' } )
			),
			downloadLink = document.createElement( 'a' );
		downloadLink.href = url;
		downloadLink.download =
			'typing-result-' +
			String( e.id || 'personal' ).replace( /[^A-Za-z0-9_-]/g, '_' ) +
			'.csv';
		document.body.append( downloadLink );
		downloadLink.click();
		downloadLink.remove();
		setTimeout( () => URL.revokeObjectURL( url ), 1000 );
		return done.length;
	}
	const meta = ( e ) =>
		`${ h( e.language === 'python' ? 'Python' : 'C' ) } · ${ duration( e.durationSeconds ) } · 정확도 기준 ${ h( e.minAccuracy ) }% · 줄 끝 ${ e.lineEnding === 'space-enter' ? 'Space·Enter' : 'Enter' }`;
	const criterion = ( r ) => {
		if ( r.verificationIssue ) {
			return '전송 확인 필요';
		}
		if ( r.qualified ) {
			return '기준 충족';
		}
		return r.validCharacters > 0 ? '정확도 미달' : '유효 코드 없음';
	};
	const resultTone = ( r ) =>
		r.verificationIssue || ! r.qualified ? 'warning' : 'success';
	function rubricScore( result ) {
		if ( ! result ) {
			return '';
		}
		return `<div class="ete-student-rubric" data-rubric-result><strong>루브릭 ${ number( result.total ) } / ${ number( result.maximum ) }점</strong>${ result.criteria.map( ( c ) => `<span>${ h( c.label ) } <b>${ number( c.score ) } / ${ number( c.max_score ) }점</b></span>` ).join( '' ) }</div>`;
	}
	// D-016: the teacher's approved feedback, shown only after the teacher publishes it. Automatic results are unchanged.
	function workflowResult( result ) {
		if ( ! result?.managed ) {
			return '';
		}
		if ( ! result.published ) {
			return result.unavailable
				? '<p class="ete-student-notice">교사 결과 공개 상태를 확인하지 못했습니다. 측정 기록은 그대로 보존됩니다.</p>'
				: '';
		}
		return `<p class="ete-student-workflow-result"><a class="ete-student-secondary" href="${ h( result.url ) }">교사가 공개한 평가 결과 보기</a>${ result.score ? `<span>교사 확정 점수 ${ number( result.score.total ) } / ${ number( result.score.maximum ) }</span>` : '' }</p>`;
	}
	function teacherReview( review ) {
		if ( ! review ) {
			return '';
		}
		return `<section class="ete-student-review" data-teacher-review aria-label="선생님 피드백"><strong>선생님 피드백</strong>${ [
			[ 'feedback', '피드백' ],
			[ 'strengths', '잘한 점' ],
			[ 'nextSteps', '다음에 해볼 것' ],
			[ 'overall', '종합 의견' ],
		]
			.map(
				( [ key, label ] ) =>
					`<div><h4>${ label }</h4><p>${ review[ key ] ? h( review[ key ] ) : '<span class="ete-student-review-empty">작성하지 않음</span>' }</p></div>`
			)
			.join( '' ) }</section>`;
	}
	function rubricPlan( criteria ) {
		if ( ! criteria?.length ) {
			return '';
		}
		return `<details class="ete-student-rubric-plan"><summary>루브릭 채점 기준</summary>${ criteria.map( ( c ) => `<p><strong>${ h( c.label ) }</strong> (${ c.metric === 'inputAccuracy' ? '%' : 'CPM' })<br>${ c.levels.map( ( l ) => `${ h( l.min ) } 이상: ${ h( l.points ) }점` ).join( ' · ' ) }</p>` ).join( '' ) }</details>`;
	}
	function metrics( result, minAccuracy ) {
		const provisional = result?.status === 'running',
			accuracyMeasured =
				result?.inputAccuracy !== null &&
				result?.inputAccuracy !== undefined &&
				Number.isFinite( Number( result.inputAccuracy ) ),
			accuracy = accuracyMeasured ? Number( result.inputAccuracy ) : null,
			threshold = Math.max( 0, Math.min( 100, Number( minAccuracy ) ) );
		let measurementLabel = '기록 대기';
		if ( result ) {
			measurementLabel = '공백 제외 정타';
			if ( result.version === 'typing-verified-v5' ) {
				measurementLabel = '코드 정타에 비례해 공백 반영';
			} else if ( result.version === 'typing-verified-v4' ) {
				measurementLabel = '공백·줄바꿈 포함 정타';
			}
		}
		return `<div class="ete-student-metrics" data-typing-result-metrics${ provisional ? ' data-provisional="true"' : '' }>
            <div><span>유효 CPM${ provisional ? ' · 잠정' : '' }</span><strong data-student-cpm>${ result ? number( result.effectiveCpm ) : '-' }</strong><small>${ measurementLabel }</small></div>
            <div data-tone="${ accuracyMeasured && ! provisional && accuracy < threshold ? 'warning' : 'neutral' }"><span>입력 정확도${ provisional ? ' · 잠정' : '' }</span><strong data-student-accuracy>${ accuracyMeasured ? number( accuracy, 2 ) + '<small>%</small>' : '미측정' }</strong><div class="ete-student-accuracy-track" aria-hidden="true"><span style="width:${ Math.max( 0, Math.min( 100, accuracy ?? 0 ) ) }%"></span><i style="left:${ threshold }%"></i></div><small>기준 ${ h( minAccuracy ) }%</small></div>
        </div>`;
	}
	function history( e ) {
		const done = ( e.attempts || [] ).filter(
			( a ) => a.status === 'finished'
		);
		if ( ! done.length ) {
			return '';
		}
		return `<details class="ete-student-results"><summary>회차별 기록 · ${ done.length }회</summary><div class="ete-student-attempt-head" aria-hidden="true"><span>회차</span><span>유효 CPM</span><span>입력 정확도</span><span>판정</span></div>${ done.map( ( a ) => `<div class="ete-student-attempt" data-student-attempt="${ Number( a.attemptNo ) }"><span>${ Number( a.attemptNo ) }회${ a.id === e.result?.id ? '<small>대표</small>' : '' }</span><strong>${ number( a.effectiveCpm ) }</strong><span>${ number( a.inputAccuracy, 2 ) }%</span><small data-tone="${ resultTone( a ) }">${ criterion( a ) }</small></div>${ rubricScore( a.rubricResult ) }` ).join( '' ) }</details>`;
	}
	function card( e, options ) {
		const running = active( e ),
			ready = available( e ),
			attempts = e.attempts || [],
			s = status( e ),
			result = e.result || running;
		let label = '응시하기';
		if ( running ) {
			label = '이어서 응시';
		} else if ( e.result ) {
			label = '다시 응시';
		}
		let attrs;
		if ( options.hub ) {
			attrs = `href="${ h( link( options.gameUrl, e.id ) ) }"`;
		} else if ( running ) {
			attrs = `data-typing-resume="${ h( running.token ) }"`;
		} else {
			attrs = `data-typing-evaluation="${ Number( e.id ) }"`;
		}
		const tag = options.hub ? 'a' : 'button',
			action = ready
				? `<${ tag } ${ options.hub ? '' : 'type="button"' } class="ete-student-action${ options.hub ? '' : ' ojp-button ojp-button--small ojp-button--primary' }" ${ attrs }>${ label }${ icon( 'arrow-right', options.iconsUrl ) }</${ tag }>`
				: '';
		const windowLabel =
			{ upcoming: '응시 시작 전', ended: '새 응시 마감' }[
				e.participation?.window
			] || '';
		if ( options.hub ) {
			return `<article class="ete-student-card ete-hub-card" data-typing-assignment-card="${ Number( e.id ) }" data-participation="${ s }"><div class="ete-hub-info"><h3>${ h( e.title ) }</h3><div class="ete-hub-facts"><span class="ete-student-state" data-tone="${ tone( s ) }">${ states[ s ] }</span><span>${ h( ( e.contextLabels || [] ).join( ' · ' ) ) }</span><span>${ meta( e ) }</span></div></div>${ result ? `<div class="ete-hub-result"><span>유효 CPM <b>${ number( result.effectiveCpm ) }</b></span><span>입력 정확도 <b>${ number( result.inputAccuracy, 2 ) }%</b></span>${ result.rubricResult ? `<span>루브릭 <b>${ number( result.rubricResult.total ) } / ${ number( result.rubricResult.maximum ) }점</b></span>` : '' }${ e.result ? `<small class="ete-student-verdict" data-tone="${ resultTone( e.result ) }">${ criterion( e.result ) }</small>` : '' }</div>` : '' }${ windowLabel && ! running ? `<span>${ windowLabel }</span>` : '' }${ action || ( ! windowLabel || e.result ? `<a class="ete-student-secondary" href="${ h( link( options.gameUrl, e.id ) ) }">결과 보기${ icon( 'arrow-right', options.iconsUrl ) }</a>` : '' ) }</article>`;
		}
		let recordLabel = '아직 응시하지 않았습니다';
		if ( e.result ) {
			recordLabel = `대표 ${ Number( e.result.attemptNo ) }회${ e.result.rubricResult ? ' · 검증 완료 최고 총점' : '' } · ${ versionLabel( e.version ) } · 저장 완료`;
		} else if ( running ) {
			recordLabel = `${ Number( running.attemptNo ) }회 응시 중 · 잠정 기록`;
		}
		let attemptLabel;
		if ( running && e.result ) {
			attemptLabel = `<br>${ Number( running.attemptNo ) }회 재응시 중`;
		} else if ( e.status === 'closed' ) {
			attemptLabel = '<br>마감 · 보관 중';
		} else if ( windowLabel ) {
			attemptLabel = `<br>${ windowLabel }`;
		} else if ( ready ) {
			attemptLabel = `<br>${ Math.max( 0, Number( e.maxAttempts ) - attempts.length ) }회 남음`;
		} else {
			attemptLabel = '<br>응시 횟수 완료';
		}
		return `<li class="ojp-task-card ete-student-card" data-ojp-task-state="${ taskState( e ) }" data-typing-assignment-card="${ Number( e.id ) }" data-participation="${ s }">
            <span class="ojp-badge ojp-badge--${ badgeTone( e ) } ete-student-badge">${ states[ s ] }</span>
            <h3 tabindex="-1">${ h( e.title ) }</h3><p>${ h( ( e.contextLabels || [] ).join( ' · ' ) || '그룹' ) } · ${ h( deadline( e ) ) }</p><p class="ete-student-meta">${ meta( e ) }</p>
            <div class="ojp-task-card__result">${ metrics( result, e.minAccuracy ) }${ rubricScore( result?.rubricResult ) }
            <div class="ete-student-record"><span>${ recordLabel }</span>${ e.result ? `<span class="ete-student-verdict" data-tone="${ resultTone( e.result ) }">${ criterion( e.result ) }</span>` : '' }</div>${ teacherReview( e.teacherReview ) }${ workflowResult( e.workflowResult ) }</div>
            ${ history( e ) }
            <div class="ojp-task-card__foot ete-student-card-foot"><span>${ attempts.length } / ${ Number( e.maxAttempts ) }회 응시${ attemptLabel }</span><div class="ete-student-card-actions">${ e.result ? `<button type="button" class="ojp-button ojp-button--small ete-student-secondary" data-typing-download="${ Number( e.id ) }" title="CSV 파일로 결과 다운로드">${ icon( 'download', options.iconsUrl ) }내 결과 내려받기</button><output class="ete-student-download-status" data-typing-download-status role="status"></output>` : '' }${ action }</div></div>
        </li>`;
	}
	function link( base, id ) {
		const url = new URL( base, location.href );
		url.searchParams.set( 'evaluation', String( id ) );
		return url.href;
	}
	function render( evaluations, options = {} ) {
		const shelf = options.shelf === 'archive' ? 'archive' : 'active',
			shelfCounts = options.counts || {
				active: evaluations.filter( ( e ) => e.status !== 'closed' )
					.length,
				archive: evaluations.filter( ( e ) => e.status === 'closed' )
					.length,
			};
		evaluations = evaluations.filter(
			( e ) => ( e.status === 'closed' ) === ( shelf === 'archive' )
		);
		const counts = {
			all: evaluations.length,
			todo: 0,
			submitted: 0,
			result: 0,
		};
		evaluations.forEach( ( e ) => counts[ taskState( e ) ]++ );
		const filter = [ 'all', 'todo', 'submitted', 'result' ].includes(
			options.filter
		)
			? options.filter
			: 'all';
		const priority = ( e ) => {
			if ( active( e ) ) {
				return 0;
			}
			if ( available( e ) && ! e.result ) {
				return 1;
			}
			return e.result ? 2 : 3;
		};
		const ordered = [ ...evaluations ].sort(
			( a, b ) => priority( a ) - priority( b )
		);
		const rows = options.hub
				? ordered
				: ordered.filter(
						( e ) => filter === 'all' || taskState( e ) === filter
					),
			visible = options.hub ? rows.slice( 0, 2 ) : rows;
		// Shared S1 filter markup; this list is rendered after page load, so edu-games keeps the selection itself.
		const tabs = options.hub
			? ''
			: `<div class="ojp-task-filter ete-student-statuses" role="group" aria-label="활동 구분">${ [ 'todo', 'submitted', 'result', 'all' ].map( ( key ) => `<button type="button" class="ojp-task-filter__chip" data-typing-filter="${ key }" aria-pressed="${ filter === key }">${ taskLabels[ key ] } <span data-ojp-task-count>${ counts[ key ] }</span></button>` ).join( '' ) }</div>`;
		const shelves = options.hub
			? ''
			: `<nav class="ojp-tabs ete-student-shelves" aria-label="내 평가와 보관함"><button type="button" data-typing-shelf="active" aria-current="${ shelf === 'active' ? 'page' : 'false' }" aria-pressed="${ shelf === 'active' }">내 평가 <b>${ shelfCounts.active || 0 }</b></button><button type="button" data-typing-shelf="archive" aria-current="${ shelf === 'archive' ? 'page' : 'false' }" aria-pressed="${ shelf === 'archive' }">보관함 <b>${ shelfCounts.archive || 0 }</b></button></nav>`;
		const p = options.pagination,
			pager =
				! options.hub && p && p.totalPages > 1
					? `<nav class="ete-student-pages" aria-label="평가 목록 페이지"><button type="button" class="ete-student-icon-button" data-typing-list-page="${ p.page - 1 }" ${ p.page <= 1 ? 'disabled' : '' } aria-label="평가 이전 페이지">${ icon( 'arrow-left', options.iconsUrl ) }</button><span>${ p.page } / ${ p.totalPages } · ${ p.total }개</span><button type="button" class="ete-student-icon-button" data-typing-list-page="${ p.page + 1 }" ${ p.page >= p.totalPages ? 'disabled' : '' } aria-label="평가 다음 페이지">${ icon( 'arrow-right', options.iconsUrl ) }</button></nav>`
					: '';
		let emptyMessage = '이 구분에 해당하는 활동이 없습니다.';
		if ( ! evaluations.length ) {
			emptyMessage =
				shelf === 'archive'
					? '보관된 평가가 없습니다.'
					: '배포된 수행평가가 없습니다.';
		}
		return `<header class="ete-student-heading"><div>${ icon( 'list', options.iconsUrl ) }<h2 tabindex="-1">${ shelf === 'archive' ? '수행평가 보관함' : '내 수행평가' }</h2><span class="ete-student-count">${ Number( shelfCounts[ shelf ] ) || 0 }</span></div>${ ! options.hub ? `<button type="button" class="ete-student-icon-button" data-typing-refresh title="평가 새로고침" aria-label="평가 새로고침">${ icon( 'refresh-cw', options.iconsUrl ) }</button>` : `<div class="ete-student-card-actions">${ shelfCounts.archive ? `<a class="ete-student-secondary" href="${ h( options.gameUrl + ( options.gameUrl.includes( '?' ) ? '&' : '?' ) + 'evaluationShelf=archive' ) }">보관함 ${ shelfCounts.archive }</a>` : '' }<a class="ete-student-secondary" href="${ h( options.gameUrl ) }">내 평가 보기${ icon( 'arrow-right', options.iconsUrl ) }</a></div>` }</header>
            ${ shelves }${ p && p.totalPages > 1 ? '<small class="ete-student-page-note">현재 페이지의 응시 상태</small>' : '' }${ tabs }${ options.hub ? `<div class="ete-student-grid">${ visible.map( ( e ) => card( e, options ) ).join( '' ) }</div>` : `<ul class="ojp-task-cards ete-student-grid" aria-label="${ shelf === 'archive' ? '수행평가 보관함' : '내 수행평가' }">${ visible.map( ( e ) => card( e, options ) ).join( '' ) }</ul>` }${ visible.length ? '' : `<p class="ojp-task-empty ete-student-empty">${ emptyMessage }</p>` }${ pager }`;
	}
	function selected( e, options = {} ) {
		const result = options.result;
		let stateLabel = '입력 대기';
		if ( e.status === 'closed' ) {
			stateLabel = '마감 · 보관 중';
		} else if ( options.finished ) {
			stateLabel = '응시 완료';
		}
		return `<header class="ete-student-selected"><div class="ete-student-selected-icon">${ icon( 'list', options.iconsUrl ) }</div><div class="ete-student-selected-title"><span class="ete-student-state" data-tone="${ options.finished ? 'success' : 'neutral' }">${ stateLabel }</span><h2 tabindex="-1">${ h( e.title ) }</h2><p><span>${ duration( e.durationSeconds ) }</span><span>기준 ${ h( e.minAccuracy ) }%</span><span>줄 끝 ${ e.lineEnding === 'space-enter' ? 'Space·Enter' : 'Enter' }</span><span>${ options.attemptNo || 1 }/${ Number( e.maxAttempts ) }회</span></p>${ options.finished ? '' : rubricPlan( e.rubric ) }</div><button type="button" class="ete-student-secondary" data-typing-leave>${ icon( 'arrow-left', options.iconsUrl ) }${ e.status === 'closed' ? '보관함' : '평가 목록' }</button></header>${ teacherReview( e.teacherReview ) }${ workflowResult( e.workflowResult ) }
            ${ options.finished && result ? `<section class="ete-student-finished" data-student-final-result tabindex="-1" aria-label="내 수행평가 결과"><div class="ete-student-receipt"><strong>서버 저장 완료 · ${ Number( options.attemptNo ) }회 결과</strong><span class="ete-student-verdict" data-tone="${ resultTone( result ) }">${ criterion( result ) }</span></div>${ metrics( result, e.minAccuracy ) }${ rubricScore( result?.rubricResult ) }<div class="ete-student-result-facts"><span>유효 코드 <b>${ number( result.validCharacters, 0 ) }자</b></span><span>${ [ 'typing-verified-v4', 'typing-verified-v5' ].includes( e.version ) ? '남은 오타' : '수정 전 포함 오타' } <b>${ number( result.mistakes, 0 ) }회</b></span><span>${ h( versionLabel( e.version ) ) }</span></div>${ result.lateBatch ? '<p class="ete-student-notice">마지막 서버 저장 지점까지 확정했습니다. 늦게 도착한 입력은 제외됩니다.</p>' : '' }<div class="ete-student-card-actions"><button type="button" class="ete-student-action" data-typing-download="${ Number( e.id ) }" title="CSV 파일로 결과 다운로드">${ icon( 'download', options.iconsUrl ) }결과 다운로드</button><button type="button" class="ete-student-secondary" data-typing-review aria-expanded="false">${ icon( 'list', options.iconsUrl ) }<span>작성 코드 보기</span></button><output class="ete-student-download-status" data-typing-download-status role="status"></output></div></section>` : '' }`;
	}
	async function assigned( config ) {
		const url = new URL( config.restUrl, location.href ),
			suffix = '/typing/assigned';
		url.searchParams.set( 'shelf', 'active' );
		url.searchParams.set( 'perPage', '20' );
		if ( url.searchParams.has( 'rest_route' ) ) {
			url.searchParams.set(
				'rest_route',
				url.searchParams.get( 'rest_route' ).replace( /\/$/, '' ) +
					suffix
			);
		} else {
			url.pathname = url.pathname.replace( /\/$/, '' ) + suffix;
		}
		if ( url.origin !== location.origin ) {
			throw Error( '평가 주소를 확인하세요.' );
		}
		const response = await fetch( url.href, {
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { 'X-WP-Nonce': config.nonce || '' },
			} ),
			data = await response.json();
		if ( ! response.ok ) {
			throw Error( data.message || '평가를 불러오지 못했습니다.' );
		}
		return data;
	}
	async function loadHub( root ) {
		try {
			const config = JSON.parse( root.dataset.config ),
				data = await assigned( config ),
				rows = data.evaluations || [],
				total =
					( data.counts?.active || 0 ) +
					( data.counts?.archive || 0 );
			root.hidden = ! rows.length && ! total;
			root.innerHTML =
				rows.length || total
					? render( rows, {
							...config,
							counts: data.counts,
							hub: true,
						} )
					: '';
		} catch ( error ) {
			root.innerHTML = `<p role="status">${ h( error.message ) }</p><button type="button" class="ete-student-secondary" data-entry-retry>다시 시도</button>`;
			root.querySelector( '[data-entry-retry]' ).onclick = () =>
				loadHub( root );
		}
	}
	window.EduTypingEntry = {
		render,
		selected,
		icon,
		available,
		active,
		link,
		downloadResult,
		csvCell,
	};
	const init = () =>
		document
			.querySelectorAll( '[data-typing-entry-hub]' )
			.forEach( ( root ) => {
				if ( ! root.dataset.entryReady ) {
					root.dataset.entryReady = 'true';
					loadHub( root );
				}
			} );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
