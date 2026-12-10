(function (window, document) {
  'use strict';

  const shell = document.querySelector('[data-oj-ai-assessment-shell]');
  const root = document.querySelector('#oj-ai-submission-review-app');

  function resolveTimeZone(raw) {
    const candidate = raw || 'Asia/Seoul';
    try {
      new Intl.DateTimeFormat('en-US', { timeZone: candidate });
      return candidate;
    } catch (_error) {
      const match = candidate.match(/^([+-])(\d{2}):(\d{2})$/);
      if (match && match[3] === '00') {
        const etc = `Etc/GMT${match[1] === '-' ? '+' : '-'}${Number(match[2])}`;
        try {
          new Intl.DateTimeFormat('en-US', { timeZone: etc });
          return etc;
        } catch (_fallbackError) { /* fall through to default */ }
      }
      return 'Asia/Seoul';
    }
  }
  const TIME_ZONE = resolveTimeZone(root?.dataset.timezone);
  const LOCALE = String(root?.dataset.locale || 'ko-KR').replace(/_/g, '-');
  const STATE_LABELS = Object.freeze({
    not_evaluated: '평가 전',
    requested: '요청됨',
    queued: '대기',
    running: '진행 중',
    review_required: '검토 대기',
    reviewed: '검토 완료',
    failed: '평가 실패',
    cancelled: '취소',
  });
  const RUN_FAILURE_LABELS = Object.freeze({
    image_input_invalid: '문제 또는 제출 이미지의 형식·무결성·접근 상태를 확인해 주세요. 이미지를 제외한 채점은 하지 않았습니다.',
    image_input_too_large: 'AI 이미지는 최대 4개, 원본 개별 4MiB·합계 8MiB, 개별 2천만·합계 3천2백만 픽셀까지입니다. 이미지를 조정한 뒤 다시 평가해 주세요. 원본 업로드 제한과는 별도입니다.',
    image_input_unavailable: '비공개 이미지 저장소 또는 이미지 디코더를 확인할 수 없어 평가를 중단했습니다. 관리자에게 작업 확인 ID를 전달해 주세요.',
    image_unreadable: 'AI가 첨부 이미지를 판독하지 못해 평가를 중단했습니다. 점수는 생성하지 않았습니다. 원본을 확인한 뒤 다시 평가해 주세요.',
    image_output_invalid: 'AI의 이미지 판독 결과가 실제 첨부 목록과 일치하지 않아 평가를 중단했습니다. 점수는 생성하지 않았습니다.',
    routing_stale: 'AI 연결 설정을 찾을 수 없습니다. 설정 → AI 연결에서 프로필을 확인해 주세요.',
    context_denied: '학생이 이 배포 대상에 더 이상 속하지 않아 평가를 진행할 수 없습니다.',
    source_stale: '평가 도중 제출 내용이 바뀌어 다시 시도해야 합니다.',
    external_processing_not_approved: '외부 AI 처리 동의가 필요합니다. 설정에서 동의 여부를 확인해 주세요.',
    queue_deadline_exceeded: '대기 시간이 너무 길어 평가가 취소되었습니다. 다시 시도해 주세요.',
    worker_lost: '평가 작업을 처리하지 못했습니다. 다시 시도해 주세요.',
    worker_exception: '내부 오류로 작업을 중단했습니다. 다시 시도하거나 관리자에게 작업 확인 ID를 전달해 주세요.',
  });
  const RELEASE_LABELS = Object.freeze({
    released: '공개',
    corrected: '정정 공개',
    withdrawn: '공개 취소',
    stale: '갱신 필요',
  });
  const FEEDBACK_LABELS = Object.freeze({
    ai_draft: 'AI 초안',
    teacher_draft: '검토 중',
    rejected: '다시 작성',
    approved: '승인됨',
    stale: '갱신 필요',
  });
  const STUDENT_NOTE_LABELS = Object.freeze({
    ai_draft: 'AI 초안',
    teacher_draft: '검토 중',
    rejected: '다시 작성',
    approved: '승인됨',
    superseded: '갱신 필요',
  });
  const FLAG_LABELS = Object.freeze({
    artifact_quality_issue: '첨부 확인',
    evidence_limited: '근거 부족',
    response_ambiguous: '응답 확인',
    safety_review_required: '안전 확인',
    teacher_review_required: '교사 확인',
  });
  const REASONS = Object.freeze([
    ['evidence_checked', '근거 확인'],
    ['rubric_interpretation', '기준 해석'],
    ['manual_assessment', '직접 평가'],
    ['data_correction', '데이터 정정'],
    ['other', '기타'],
  ]);
  const SCORE_VISIBILITIES = Object.freeze(['total', 'total_and_criteria', 'hidden']);
  const FEEDBACK_VISIBILITIES = Object.freeze(['shown', 'hidden']);
  const RELEASE_REASON_CODES = Object.freeze(['data_correction', 'publication_error', 'privacy_request', 'other']);

  function normalizeDecimal(value, maximum = null) {
    const text = String(value ?? '').trim();
    if (!/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?$/.test(text)) {
      throw new TypeError('점수는 소수 넷째 자리까지 입력해 주세요.');
    }
    const normalized = Number(text).toFixed(4);
    if (maximum !== null && Number(normalized) > Number(maximum)) {
      throw new RangeError('배점을 넘을 수 없습니다.');
    }
    return normalized;
  }

  function reviewCommand(commandId, precondition, decision, itemDecisions = [], reason = null) {
    if (typeof commandId !== 'string' || !commandId || !precondition || typeof precondition !== 'object') {
      throw new TypeError('검토 요청 정보가 없습니다.');
    }
    if (!['accepted', 'adjusted', 'draft', 'rejected', 'withdrawn'].includes(decision)) {
      throw new TypeError('검토 결정을 확인해 주세요.');
    }
    return {
      command_id: commandId,
      expected: {
        expected_result_id: precondition.expected_result_id,
        expected_result_hash: precondition.expected_result_hash,
        expected_official_review_id: precondition.expected_official_review_id,
        expected_official_review_hash: precondition.expected_official_review_hash,
        expected_review_no: precondition.expected_review_no,
      },
      payload: {
        decision,
        item_decisions: itemDecisions,
        reason,
      },
    };
  }

  function officialTotalLabel(values) {
    if (!values.length) return '-';
    try {
      const units = values.map(value => Math.round(Number(normalizeDecimal(value)) * 10000));
      return `${(units.reduce((sum, value) => sum + value, 0) / 10000).toLocaleString(LOCALE, { maximumFractionDigits: 4 })}점`;
    } catch (_error) {
      return '미확정';
    }
  }

  function abstainMessage(item) {
    if (!item.abstain_reason) return null;
    const verificationMessages = {
      evidence_reference_unknown: 'AI가 존재하지 않는 답변 또는 근거를 참조하여 점수를 보류했습니다. AI 재채점 또는 교사 채점이 필요합니다.',
      evidence_scope_mismatch: 'AI가 다른 문항의 답변을 근거로 연결하여 점수를 보류했습니다. AI 재채점 또는 교사 채점이 필요합니다.',
      evidence_quote_mismatch: 'AI의 인용문을 학생 답변 원문에서 확인하지 못해 점수를 보류했습니다. 학생 답변의 내용이 부족하다는 뜻은 아닙니다.',
      evidence_multiple_invalid: 'AI의 근거 연결과 인용 검증에 여러 오류가 있어 점수를 보류했습니다. AI 재채점 또는 교사 채점이 필요합니다.',
    };
    if (verificationMessages[item.abstain_reason]) return verificationMessages[item.abstain_reason];
    if (item.abstain_reason === 'insufficient_evidence' && item.flags?.includes('evidence_limited') && item.flags?.includes('teacher_review_required')) {
      return '채점 근거를 충분히 확인하지 못해 이 항목의 AI 점수를 보류했습니다. 학생 답변과 평가 기준을 확인해 최종 점수를 정해 주세요.';
    }
    return item.abstain_reason === 'safety_review'
      ? '안전 관련 확인이 필요해 AI 점수를 보류했습니다.'
      : 'AI가 점수를 판단하지 못했습니다.';
  }

  function reviewAttentionItems(detail) {
    if (!detail || manualScore(detail) || scoreApproved(detail)) return [];
    return (detail.selected_result?.items || []).filter(item => item.candidate_points == null || item.flags?.length);
  }

  function reviewAttentionReasons(item) {
    const messages = [];
    if (item.candidate_points == null) messages.push(abstainMessage(item) || 'AI 점수가 없어 학생 답변과 평가 기준을 대조한 교사 채점이 필요합니다.');
    const guidance = {
      artifact_quality_issue: '첨부 확인: 첨부파일 원본을 열어 내용이 선명하고 채점 근거로 충분한지 확인해 주세요.',
      evidence_limited: /^evidence_/.test(item.abstain_reason || '')
        ? '근거 검증 실패: AI가 연결한 근거를 원문에서 검증하지 못했습니다. 학생 답변이 부족하다는 뜻은 아닙니다.'
        : '근거 부족: 학생 답변과 첨부자료가 해당 평가 기준의 점수를 뒷받침하는지 확인해 주세요.',
      response_ambiguous: '응답 확인: 답변을 여러 의미로 해석할 수 있어 문항의 요구와 학생 답변의 의미를 대조해 주세요.',
      safety_review_required: '안전 확인: 안전 관련 내용을 직접 확인하고 최종 점수와 확인 사유·메모를 작성해 주세요.',
      teacher_review_required: '교사 확인: 채점 결과에 추가 확인 표시가 있습니다. 학생 답변·인용 근거·평가 기준을 대조해 점수가 적절한지 확인해 주세요.',
    };
    (item.flags || []).forEach(flag => messages.push(guidance[flag] || '추가 확인: 학생 답변과 평가 기준을 대조해 최종 점수를 확인해 주세요.'));
    return [...new Set(messages)];
  }

  function feedbackExpected(precondition, feedbackRevision = null) {
    const officialId = precondition?.expected_official_review_id;
    const officialHash = precondition?.expected_official_review_hash;
    if (typeof officialId !== 'string' || !officialId || !/^[a-f0-9]{64}$/.test(String(officialHash || ''))) {
      throw new TypeError('확정된 점수 정보가 없습니다.');
    }
    if (feedbackRevision === null || feedbackRevision === undefined) {
      return {
        expected_official_review_id: officialId,
        expected_official_review_hash: officialHash,
        expected_feedback_revision_id: null,
        expected_feedback_revision_hash: null,
        expected_feedback_revision_no: 0,
      };
    }
    if (
      typeof feedbackRevision.id !== 'string' || !feedbackRevision.id
      || !/^[a-f0-9]{64}$/.test(String(feedbackRevision.hash || ''))
      || !Number.isInteger(feedbackRevision.revision_no) || feedbackRevision.revision_no < 1
    ) {
      throw new TypeError('피드백 상태를 확인할 수 없습니다.');
    }
    return {
      expected_official_review_id: officialId,
      expected_official_review_hash: officialHash,
      expected_feedback_revision_id: feedbackRevision.id,
      expected_feedback_revision_hash: feedbackRevision.hash,
      expected_feedback_revision_no: feedbackRevision.revision_no,
    };
  }

  function generateFeedbackCommand(commandId, precondition) {
    if (typeof commandId !== 'string' || !commandId) throw new TypeError('피드백 요청 정보가 없습니다.');
    const expected = feedbackExpected(precondition);
    return {
      command_id: commandId,
      expected: {
        expected_official_review_id: expected.expected_official_review_id,
        expected_official_review_hash: expected.expected_official_review_hash,
      },
      payload: {},
    };
  }

  function reviewFeedbackCommand(commandId, precondition, feedbackRevision, decision, sourceMode, feedback, reason = null) {
    if (typeof commandId !== 'string' || !commandId) throw new TypeError('피드백 요청 정보가 없습니다.');
    if (!['teacher_draft', 'rejected'].includes(decision) || !['direct', 'edit'].includes(sourceMode)) {
      throw new TypeError('피드백 결정을 확인해 주세요.');
    }
    const expected = feedbackExpected(precondition, feedbackRevision);
    if (sourceMode === 'edit' && !feedbackRevision) throw new TypeError('수정할 피드백이 없습니다.');
    if (decision === 'teacher_draft') {
      if (!feedback || typeof feedback !== 'object' || Array.isArray(feedback) || reason !== null) {
        throw new TypeError('작성한 피드백을 확인해 주세요.');
      }
    } else if (sourceMode !== 'edit' || feedback !== null || typeof reason !== 'string' || !reason.trim()) {
      throw new TypeError('피드백을 다시 작성할 이유를 입력해 주세요.');
    }
    return {
      command_id: commandId,
      expected,
      payload: { decision, feedback, reason, source_mode: sourceMode },
    };
  }

  function approveFeedbackCommand(commandId, precondition, feedbackRevision) {
    if (typeof commandId !== 'string' || !commandId || !feedbackRevision) {
      throw new TypeError('승인할 피드백이 없습니다.');
    }
    return { command_id: commandId, expected: feedbackExpected(precondition, feedbackRevision), payload: {} };
  }

  function withdrawFeedbackApprovalCommand(commandId, precondition, feedbackRevision) {
    if (typeof commandId !== 'string' || !commandId || !feedbackRevision) {
      throw new TypeError('회수할 피드백이 없습니다.');
    }
    return { command_id: commandId, expected: feedbackExpected(precondition, feedbackRevision), payload: {} };
  }

  // D-017: the approved special note written for the current official score; null when it cannot be released.
  function releasableNoteRevisionId(detail, noteDetail) {
    const latest = studentNoteLatestRevision(noteDetail);
    const expected = detail?.review_precondition;
    if (latest?.state !== 'approved' || noteDetail?.note?.evaluation?.id !== detail?.evaluation?.id
      || noteDetail?.precondition?.latest_revision_id !== latest.id || typeof latest.id !== 'string' || !latest.id
      || latest.source?.official_review_id !== expected?.expected_official_review_id
      || latest.source?.official_review_hash !== expected?.expected_official_review_hash
      || !String(latest.content?.summary?.text || '').trim()) return null;
    return latest.id;
  }

  function releaseResultCommand(commandId, detail, scoreVisibility, feedbackVisibility, reasonCode = null, reasonNote = null, specialNoteRevisionId = null) {
    if (typeof commandId !== 'string' || !commandId) throw new TypeError('공개 요청 정보가 없습니다.');
    const precondition = detail?.review_precondition;
    const officialId = precondition?.expected_official_review_id;
    const officialHash = precondition?.expected_official_review_hash;
    if (typeof officialId !== 'string' || !officialId || !/^[a-f0-9]{64}$/.test(String(officialHash || ''))) {
      throw new TypeError('확정된 점수 정보가 없습니다.');
    }
    if (!SCORE_VISIBILITIES.includes(scoreVisibility) || !FEEDBACK_VISIBILITIES.includes(feedbackVisibility)) {
      throw new TypeError('공개 범위를 확인해 주세요.');
    }
    if (scoreVisibility === 'hidden' && feedbackVisibility === 'hidden') {
      throw new TypeError('점수와 피드백을 모두 비공개로 할 수 없습니다.');
    }
    let feedbackRevisionId = null;
    let feedbackRevisionHash = null;
    if (feedbackVisibility === 'shown') {
      const latest = latestFeedback(detail);
      if (latest?.state !== 'approved' || typeof latest?.id !== 'string' || !latest.id || !/^[a-f0-9]{64}$/.test(String(latest?.hash || ''))) {
        throw new TypeError('승인된 피드백 정보를 확인할 수 없습니다.');
      }
      feedbackRevisionId = latest.id;
      feedbackRevisionHash = latest.hash;
    }
    const currentRelease = detail?.evaluation?.release || {};
    const mode = currentRelease.current_id ? 'correction' : 'release';
    const expectedCurrentReleaseId = mode === 'correction' ? currentRelease.current_id : null;
    const expectedCurrentReleaseHash = mode === 'correction' ? currentRelease.current_hash : null;
    if (mode === 'correction' && (typeof expectedCurrentReleaseId !== 'string' || !expectedCurrentReleaseId || !/^[a-f0-9]{64}$/.test(String(expectedCurrentReleaseHash || '')))) {
      throw new TypeError('현재 공개 상태를 확인할 수 없습니다.');
    }
    const payload = {
      feedback_visibility: feedbackVisibility,
      mode,
      score_visibility: scoreVisibility,
    };
    if (mode === 'correction') {
      if (!RELEASE_REASON_CODES.includes(reasonCode)) throw new TypeError('정정 사유를 선택해 주세요.');
      const note = typeof reasonNote === 'string' ? reasonNote.trim() : '';
      if (reasonCode === 'other' && !note) throw new TypeError('정정 사유를 자세히 입력해 주세요.');
      if (note.length > 2000) throw new TypeError('메모를 조금 줄여 주세요.');
      payload.reason_code = reasonCode;
      payload.reason_note = note || null;
    }
    const expected = {
      expected_current_release_hash: expectedCurrentReleaseHash,
      expected_current_release_id: expectedCurrentReleaseId,
      expected_feedback_revision_hash: feedbackRevisionHash,
      expected_feedback_revision_id: feedbackRevisionId,
      expected_official_review_hash: officialHash,
      expected_official_review_id: officialId,
    };
    if (specialNoteRevisionId !== null) {
      if (typeof specialNoteRevisionId !== 'string' || !specialNoteRevisionId) throw new TypeError('승인된 특기사항 정보를 확인할 수 없습니다.');
      // D-017: the release records that the approved special note was included; omitted means "not included".
      expected.expected_student_note_revision_id = specialNoteRevisionId;
      payload.special_note_visibility = 'shown';
    }
    return {
      command_id: commandId,
      expected,
      payload,
    };
  }

  function withdrawResultCommand(commandId, detail, reasonCode, reasonNote) {
    const release = detail?.evaluation?.release;
    if (!commandId || !['released', 'corrected'].includes(release?.state)
      || !release.current_id || !/^[a-f0-9]{64}$/.test(release.current_hash || '')) throw new TypeError('회수할 공개 결과를 확인해 주세요.');
    if (!RELEASE_REASON_CODES.includes(reasonCode)) throw new TypeError('공개 회수 사유를 선택해 주세요.');
    const note = typeof reasonNote === 'string' ? reasonNote.trim() : '';
    if ((reasonCode === 'other' && !note) || note.length > 2000) throw new TypeError('공개 회수 사유를 확인해 주세요.');
    return { command_id: commandId, expected: { expected_current_release_id: release.current_id, expected_current_release_hash: release.current_hash }, payload: { reason_code: reasonCode, reason_note: note || null } };
  }

  function studentNoteOfficialRef(officialReview) {
    const officialId = officialReview?.id;
    const officialHash = officialReview?.hash;
    if (typeof officialId !== 'string' || !officialId || !/^[a-f0-9]{64}$/.test(String(officialHash || ''))) {
      throw new TypeError('확정된 점수 정보가 없습니다.');
    }
    return { id: officialId, hash: officialHash };
  }

  function generateStudentNoteCommand(commandId, officialReview) {
    if (typeof commandId !== 'string' || !commandId) throw new TypeError('특기사항 요청 정보가 없습니다.');
    const official = studentNoteOfficialRef(officialReview);
    return {
      command_id: commandId,
      expected: { expected_official_review_id: official.id, expected_official_review_hash: official.hash },
      payload: {},
    };
  }

  function reviewStudentNoteCommand(commandId, officialReview, precondition, decision, sourceMode, note = null, reason = null) {
    if (typeof commandId !== 'string' || !commandId) throw new TypeError('특기사항 요청 정보가 없습니다.');
    const official = studentNoteOfficialRef(officialReview);
    if (!['teacher_draft', 'rejected'].includes(decision) || !['direct', 'edit'].includes(sourceMode)) {
      throw new TypeError('특기사항 결정을 확인해 주세요.');
    }
    const hasRevision = Boolean(precondition?.latest_revision_id);
    if (sourceMode === 'edit' && !hasRevision) throw new TypeError('수정할 특기사항이 없습니다.');
    if (decision === 'teacher_draft') {
      if (!note || typeof note !== 'object' || Array.isArray(note) || reason !== null) {
        throw new TypeError('작성한 특기사항을 확인해 주세요.');
      }
    } else if (sourceMode !== 'edit' || note !== null || typeof reason !== 'string' || !reason.trim()) {
      throw new TypeError('특기사항을 다시 작성할 이유를 입력해 주세요.');
    }
    return {
      command_id: commandId,
      expected: {
        expected_include_in_reports: hasRevision ? Boolean(precondition.include_in_reports) : false,
        expected_official_review_hash: official.hash,
        expected_official_review_id: official.id,
        expected_revision_hash: hasRevision ? precondition.latest_revision_hash : null,
        expected_revision_id: hasRevision ? precondition.latest_revision_id : null,
        expected_revision_no: hasRevision ? precondition.latest_revision_no : 0,
        expected_state: hasRevision ? precondition.latest_state : null,
      },
      payload: { decision, note, reason, source_mode: sourceMode },
    };
  }

  function approveStudentNoteCommand(commandId, officialReview, precondition) {
    if (typeof commandId !== 'string' || !commandId || !precondition?.latest_revision_id) {
      throw new TypeError('승인할 특기사항이 없습니다.');
    }
    const official = studentNoteOfficialRef(officialReview);
    return {
      command_id: commandId,
      expected: {
        expected_include_in_reports: false,
        expected_official_review_hash: official.hash,
        expected_official_review_id: official.id,
        expected_revision_hash: precondition.latest_revision_hash,
        expected_revision_id: precondition.latest_revision_id,
        expected_revision_no: precondition.latest_revision_no,
        expected_state: 'teacher_draft',
      },
      payload: {},
    };
  }

  function withdrawStudentNoteApprovalCommand(commandId, officialReview, precondition) {
    if (typeof commandId !== 'string' || !commandId || !precondition?.latest_revision_id) {
      throw new TypeError('회수할 특기사항이 없습니다.');
    }
    const official = studentNoteOfficialRef(officialReview);
    return {
      command_id: commandId,
      expected: {
        expected_official_review_hash: official.hash,
        expected_official_review_id: official.id,
        expected_revision_hash: precondition.latest_revision_hash,
        expected_revision_id: precondition.latest_revision_id,
        expected_revision_no: precondition.latest_revision_no,
      },
      payload: {},
    };
  }

  function changeStudentNoteReportInclusionCommand(commandId, officialReview, precondition, target) {
    if (typeof commandId !== 'string' || !commandId || !precondition?.latest_revision_id) {
      throw new TypeError('특기사항을 확인할 수 없습니다.');
    }
    const official = studentNoteOfficialRef(officialReview);
    if (typeof target !== 'boolean' || Boolean(precondition.include_in_reports) === target) {
      throw new TypeError('보고서 포함 상태를 확인해 주세요.');
    }
    return {
      command_id: commandId,
      expected: {
        expected_include_in_reports: Boolean(precondition.include_in_reports),
        expected_official_review_hash: official.hash,
        expected_official_review_id: official.id,
        expected_revision_hash: precondition.latest_revision_hash,
        expected_revision_id: precondition.latest_revision_id,
        expected_revision_no: precondition.latest_revision_no,
        expected_state: 'approved',
      },
      payload: {},
    };
  }

  function contextQuery(context, extra = {}) {
    if (!context) throw new TypeError('배포 대상 정보가 없습니다.');
    return new URLSearchParams({
      context_type: context.type,
      context_id: context.id,
      context_revision: context.revision,
      ...extra,
    }).toString();
  }

  async function loadAssignedContexts(contexts, worksheetId, request, allPages) {
    const selectable = contexts.filter(context => context.selectable);
    const matches = new Array(selectable.length);
    let next = 0;
    let failure = null;
    // Bound reads across groups; keep source order and never accept a partial page set.
    async function readNext() {
      while (!failure && next < selectable.length) {
        const index = next++;
        const context = selectable[index];
        try {
          const items = await allPages(request, `/assignments?${contextQuery(context, { limit: '100' })}`);
          const assignments = items.filter(item => !worksheetId || item.worksheet_id === worksheetId);
          if (assignments.length) matches[index] = { context, assignments };
        } catch (error) {
          if (error?.status !== 403) failure = error;
        }
      }
    }
    await Promise.all(Array.from({ length: Math.min(4, selectable.length) }, readNext));
    if (failure) throw failure;
    return matches.filter(Boolean);
  }

  async function loadAssignedParticipants(scopes, request, allPages, canAssess = true, preferredId = '') {
    const results = new Array(scopes.length);
    let index = 0;
    let failure = null;
    let active = 0;
    const waiting = [];
    const boundedRequest = async path => {
      if (active >= 4) await new Promise(resolve => waiting.push(resolve));
      else active++;
      try { return await request(path); }
      finally { if (waiting.length) waiting.shift()(); else active--; }
    };
    async function next() {
      while (!failure && index < scopes.length) {
        const slot = index++;
        const { context, assignment } = scopes[slot];
        const query = contextQuery(context, { assignment_id: assignment.id });
        try {
          const [roster, evaluations, candidates] = await Promise.all([
            boundedRequest(`/submission-evaluation-roster?${query}`),
            allPages(boundedRequest, `/submission-evaluations?${query}&limit=100`),
            canAssess ? allPages(boundedRequest, `/submission-evaluation-candidates?${query}&limit=100`) : [],
          ]);
          if (!Array.isArray(roster?.data?.items)) throw new Error('학생 명단 응답을 확인하지 못했습니다.');
          // Retain the assignment and current context for every row, including repeated students.
          results[slot] = buildRosterItems(roster.data.items.filter(row => row.assigned), evaluations, candidates, assignment, preferredId)
            .map(item => ({ ...item, scopeContext: context, scopeAssignment: assignment }));
        } catch (error) { failure = error; }
      }
    }
    await Promise.all(Array.from({ length: Math.min(4, scopes.length) }, next));
    if (failure) throw failure;
    return results.flat();
  }

  function evaluateSubmissionCommand(commandId, submission) {
    const revision = submission?.official_revision;
    if (
      typeof commandId !== 'string' || !commandId
      || typeof submission?.id !== 'string' || !submission.id
      || typeof revision?.id !== 'string' || revision.id !== submission.official_revision_id
      || !/^[a-f0-9]{64}$/.test(String(revision?.content_hash || ''))
    ) {
      throw new TypeError('공식 제출본을 다시 불러와 주세요.');
    }
    return {
      command_id: commandId,
      expected: {
        expected_official_revision_id: revision.id,
        expected_official_revision_hash: revision.content_hash,
      },
      payload: {},
    };
  }

  function responseText(response) {
    const answer = response?.answer || {};
    if (Object.prototype.hasOwnProperty.call(answer, 'value') && answer.value === null) return '응답 없음';
    if (response?.kind === 'short_text' || response?.kind === 'long_text') return answer.text || '응답 없음';
    if (response?.kind === 'single_choice') return answer.option?.label || '응답 없음';
    if (response?.kind === 'multiple_choice') {
      const labels = Array.isArray(answer.options) ? answer.options.map((item) => item?.label).filter(Boolean) : [];
      return labels.length ? labels.join(', ') : '응답 없음';
    }
    if (response?.kind === 'checkbox') return answer.checked ? '예' : '아니요';
    if (response?.kind === 'number') return `${answer.decimal ?? '-'}${answer.constraints?.unit ? ` ${answer.constraints.unit}` : ''}`;
    if (response?.kind === 'image_upload' || response?.kind === 'file_upload') {
      return `첨부 ${Array.isArray(answer.artifacts) ? answer.artifacts.length : 0}개`;
    }
    if (response?.kind === 'drawing') return answer.preview_artifact ? '그림 제출' : '응답 없음';
    if (response?.kind === 'table') return `표 ${Array.isArray(answer.rows) ? answer.rows.length : 0}행`;
    return '응답 확인';
  }

  function rosterSubmissionState(row) {
    if (!row.assigned) return { category: 'not_assigned', label: row.target_state === 'revoked' ? '배포 대상 해제' : '배포 대상 아님' };
    if (row.submission?.official_revision_id) {
      const labels = { auto_submitted: '제출 · 자동', proxy_submitted: '제출 · 대리', reopened: '제출 · 재제출 중' };
      return { category: 'submitted', label: labels[row.status] || '제출' };
    }
    return { category: 'not_submitted', label: row.status === 'draft' ? '미제출 · 작성 중' : row.status === 'conflict' ? '미제출 · 저장 충돌' : '미제출' };
  }

  function buildRosterItems(rows, evaluations, candidates, assignment, preferredId = '') {
    // Match the official answer revision, never an older evaluation or display name.
    const evaluated = new Map();
    [...evaluations].sort((a, b) => Number(b.id === preferredId) - Number(a.id === preferredId)
      || String(b.updated_at_utc || b.requested_at_utc || b.created_at_utc || '').localeCompare(String(a.updated_at_utc || a.requested_at_utc || a.created_at_utc || '')) || String(b.id).localeCompare(String(a.id)))
      .forEach(item => {
        if (item.assignment?.id !== assignment.id) return;
        const key = `${item.learner?.user_id}:${item.submission?.id}:${item.submission?.source_revision_id}`;
        if (!evaluated.has(key) || item.review?.official_scope === 'this_evaluation') evaluated.set(key, item);
      });
    const pending = new Map(candidates.filter(item => item.assignment?.id === assignment.id)
      .map(item => [`${item.learner?.user_id}:${item.submission?.id}:${item.submission?.official_revision_id}`, item]));
    return rows.map(row => {
      const submissionState = rosterSubmissionState(row);
      const key = `${row.learner?.user_id}:${row.submission?.id}:${row.submission?.official_revision_id}`;
      const evaluation = row.assigned && row.submission?.official_revision_id ? evaluated.get(key) : null;
      const candidate = row.assigned && row.submission?.official_revision_id ? pending.get(key) : null;
      const missingState = submissionState.category !== 'not_submitted' ? ''
        : row.non_submission_grade?.status === 'confirmed' ? 'reviewed' : 'not_evaluated';
      return {
        ...(evaluation || candidate || { id: row.id, state: missingState, submission: row.submission }),
        kind: evaluation ? 'evaluation' : candidate ? 'candidate' : 'roster',
        learner: row.learner, assignment,
        roster: row, submissionStatus: submissionState.category, submissionLabel: submissionState.label,
      };
    }).sort((a, b) => Number(b.roster.current_member) - Number(a.roster.current_member)
      || String(a.learner.display_name).localeCompare(String(b.learner.display_name), 'ko')
      || a.learner.user_id - b.learner.user_id);
  }

  function rosterCounts(items) {
    return items.reduce((counts, item) => {
      counts.total += 1;
      counts[item.submissionStatus] += 1;
      return counts;
    }, { total: 0, submitted: 0, not_submitted: 0, not_assigned: 0 });
  }

  function scoreDownloadRow(item, detail, { context, assignment, onlyOfficial, label }) {
    const evaluation = detail?.evaluation;
    if (evaluation?.id !== item.id || evaluation.assignment?.id !== assignment.id
      || evaluation.context?.type !== context.type || evaluation.context?.id !== context.id || evaluation.context?.revision !== context.revision
      || evaluation.learner?.user_id !== item.learner?.user_id || evaluation.submission?.id !== item.submission?.id) {
      throw new Error('점수의 학생·배포 정보를 확인하지 못했습니다. 다시 시도해 주세요.');
    }
    if (!['review_required', 'reviewed'].includes(evaluation.state) || evaluation.submission.is_source_current !== true
      || evaluation.submission.source_revision_id !== item.roster?.submission?.official_revision_id
      || !['submitted', 'auto_submitted', 'proxy_submitted', 'locked'].includes(evaluation.submission.state)) return null;
    const candidate = evaluation.candidate;
    if (!candidate || detail.selected_result?.id !== candidate.id) throw new Error('최신 채점 결과를 확인하지 못했습니다. 다시 시도해 주세요.');
    const official = officialReview(detail);
    const hasOfficial = evaluation.state === 'reviewed' && official?.id === evaluation.review?.official_id
      && ['accepted', 'adjusted'].includes(official?.decision) && official?.official_score != null;
    const hasAi = candidate.score != null && !candidate.abstained && !candidate.safety_flagged
      && !detail.selected_result.abstained && !detail.selected_result.safety_flagged && !selectedScoreRejection(detail);
    if (onlyOfficial ? !hasOfficial : !hasOfficial && !hasAi) return null;
    const maximum = normalizeDecimal(candidate.maximum_score);
    const ai = hasAi ? normalizeDecimal(candidate.score, maximum) : '';
    const confirmed = hasOfficial ? normalizeDecimal(official.official_score, maximum) : '';
    const learner = item.learner;
    const row = [context.label, assignment.title, label(learner), learner.labels?.management_name || '',
      learner.labels?.login || '', learner.labels?.display_name || learner.display_name || '',
      ai, confirmed, maximum, hasOfficial ? '확정' : '검토 대기', evaluation.priority?.review_needed_count ?? 0,
      evaluation.submission.submitted_at_utc || ''];
    row.rubric = scoreDownloadRubric(detail, hasAi, hasOfficial ? official : null);
    return row;
  }

  function scoreDownloadRubric(detail, includeAi, official) {
    const criteria = new Map();
    const bindings = Array.isArray(detail.source?.bindings) ? detail.source.bindings : [];
    const selectedItems = Array.isArray(detail.selected_result?.items) ? detail.selected_result.items : [];
    const decisions = official?.result_id === detail.selected_result?.id ? official.score_decisions?.value?.items : [];
    const add = item => {
      if (typeof item?.binding_key !== 'string' || !item.binding_key) return null;
      if (!criteria.has(item.binding_key)) {
        const label = bindingLabel(detail, item);
        criteria.set(item.binding_key, { key: item.binding_key,
          label: item.response_id ? `${responseLabel(detail, item)} · ${label}` : label,
          position: Number(item.position ?? criteria.size), maximum: item.maximum_points, ai: '', official: '' });
      }
      return criteria.get(item.binding_key);
    };
    // Immutable rubric bindings define columns even when historical scores contain only a total.
    bindings.forEach(add);
    for (const item of selectedItems) {
      if (bindings.length && !criteria.has(item.binding_key)) throw new Error('점수의 루브릭 항목을 확인하지 못했습니다.');
      const column = add(item);
      if (column && includeAi && detail.selected_result.provider_status !== 'not_requested'
        && item.decision !== 'abstain' && item.candidate_points != null && !item.flags?.includes('safety_review_required')) {
        column.ai = normalizeDecimal(item.candidate_points, column.maximum ?? item.maximum_points);
      }
    }
    for (const item of Array.isArray(decisions) ? decisions : []) {
      if (bindings.length && !criteria.has(item.binding_key)) throw new Error('확정 점수의 루브릭 항목을 확인하지 못했습니다.');
      const column = add(item);
      if (column && item.official_points != null) {
        const selected = selectedItems.find(value => value.binding_key === item.binding_key);
        column.official = normalizeDecimal(item.official_points, column.maximum ?? item.maximum_points ?? selected?.maximum_points);
      }
    }
    return [...criteria.values()];
  }

  function scoreDownloadCsv(rows) {
    const headers = ['그룹/수업', '배포', '학생', '관리용 이름', '아이디', '표시이름', 'AI 점수', '교사 확정 점수', '배점', '검토 상태', '확인 필요', '제출 일시(UTC)'];
    const cell = value => {
      let text = String(value ?? '');
      // Quoting alone does not prevent spreadsheet formulas, including full-width prefixes.
      if (/^[\s\p{Cf}]*[=+@\-＝＋－＠]|^[\u0000-\u001f\u007f]/u.test(text)) text = "'" + text;
      return '"' + text.replaceAll('"', '""') + '"';
    };
    if (!rows.length || rows.some(row => row.length !== headers.length)) throw new Error('다운로드할 채점 완료 점수가 없습니다.');
    const columns = new Map();
    for (const row of rows) {
      for (const item of row.rubric || []) {
        if (!columns.has(item.key)) columns.set(item.key, item);
      }
    }
    const rubricColumns = [...columns.values()].sort((a, b) => a.position - b.position || (a.key < b.key ? -1 : a.key > b.key ? 1 : 0));
    rubricColumns.forEach((item, index) => {
      const label = `항목 ${index + 1} · ${item.label}`;
      headers.push(`${label} · AI 제안 점수`, `${label} · 교사 확정 점수`);
    });
    const body = rows.map(row => {
      const byKey = new Map((row.rubric || []).map(item => [item.key, item]));
      return [...row, ...rubricColumns.flatMap(({ key }) => [byKey.get(key)?.ai ?? '', byKey.get(key)?.official ?? ''])];
    });
    return [headers, ...body].map(row => row.map(cell).join(',')).join('\r\n') + '\r\n';
  }

  function nonSubmissionScoreDownloadRow(item, { context, assignment, label }) {
    const grade = item.roster?.non_submission_grade;
    if (!item.roster?.assigned || item.submissionStatus !== 'not_submitted' || grade?.status !== 'confirmed') return null;
    if (grade.target_id !== item.roster.id || grade.assignment_id !== assignment.id
      || grade.publication_hash !== item.roster.grading?.publication_hash) throw new Error('미제출 점수의 배포 정보를 확인하지 못했습니다.');
    const maximum = normalizeDecimal(grade.maximum_score);
    const score = normalizeDecimal(grade.score, maximum);
    const learner = item.learner;
    return [context.label, assignment.title, label(learner), learner.labels?.management_name || '',
      learner.labels?.login || '', learner.labels?.display_name || learner.display_name || '',
      '', score, maximum, '확정 · 미제출', 0, ''];
  }

  function scoreDownloadFilename(context, assignment, date = new Date()) {
    const name = `${context.label || 'AI평가'}_${assignment.title || '점수'}`
      .replace(/[<>:"/\\|?*\u0000-\u001f\u007f]/g, '_').replace(/^[.\s]+|[.\s]+$/g, '').slice(0, 100);
    return `점수_${name}_${date.toISOString().replace(/[-:]/g, '').slice(0, 15)}.csv`;
  }

  async function readScoreDownload({ context, assignment, request, allPages, onlyOfficial = false, label, isCurrent = () => true, onProgress = () => {} }) {
    const scope = contextQuery(context, { assignment_id: assignment.id });
    const [roster, evaluations] = await Promise.all([
      request(`/submission-evaluation-roster?${scope}`),
      allPages(request, `/submission-evaluations?${scope}&limit=100`),
    ]);
    if (!Array.isArray(roster?.data?.items)) throw new Error('학생 명단을 확인하지 못했습니다.');
    const items = buildRosterItems(roster.data.items, evaluations, [], assignment);
    const candidates = items.filter(item => item.kind === 'evaluation' && item.roster.assigned
      && ['submitted', 'auto_submitted', 'proxy_submitted', 'locked'].includes(item.roster.status)
      && ['review_required', 'reviewed'].includes(item.state));
    const rows = new Array(candidates.length);
    let next = 0;
    let completed = 0;
    let failure = null;
    async function readNext() {
      while (next < candidates.length && !failure && isCurrent()) {
        const index = next++;
        try {
          const item = candidates[index];
          const result = await request(`/submission-evaluations/${encodeURIComponent(item.id)}?${contextQuery(context)}`);
          if (!isCurrent()) return;
          rows[index] = scoreDownloadRow(item, result.data, { context, assignment, onlyOfficial, label });
          onProgress(++completed, candidates.length);
        } catch (error) { failure = error; }
      }
    }
    await Promise.all(Array.from({ length: Math.min(4, candidates.length) }, readNext));
    if (!isCurrent()) throw new Error('점수 다운로드가 취소되었습니다.');
    if (failure) throw failure;
    const included = rows.filter(Boolean).concat(items.map(item => nonSubmissionScoreDownloadRow(item, { context, assignment, label })).filter(Boolean));
    return { rows: included, excluded: items.length - included.length };
  }

  function bulkCandidateCount(items) {
    return items.filter(item => (item.kind === 'candidate' || (item.kind === 'evaluation' && (item.state === 'failed'
      || (item.latest_run?.operation === 'manual_prepare' && !item.review?.official_id)))) && item.submissionStatus === 'submitted'
      && item.roster?.assigned && ['submitted', 'auto_submitted', 'proxy_submitted', 'locked'].includes(item.roster.status)).length;
  }

  function assignmentBatchCommand(commandId, assignment, cutoff, cursor = '') {
    const version = Number(assignment?.schedule_version || assignment?.schedule?.version || 0);
    if (!assignment?.id || !['open', 'closed'].includes(assignment.state) || !Number.isInteger(version) || version < 1
      || !commandId || !/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(cutoff || '')) {
      throw new Error('배포 정보를 새로고침한 뒤 다시 시도해 주세요.');
    }
    return {
      command_id: commandId,
      expected: { expected_schedule_version: version, expected_state: assignment.state },
      payload: { source_cutoff_utc: cutoff, item_cursor: cursor, limit: 20 },
    };
  }

  function createAssignmentBatch({ assignment, context, cutoff, send, makeId, onProgress }) {
    const path = `/assignments/${encodeURIComponent(assignment.id)}/commands/evaluate-submissions?${contextQuery(context)}`;
    let cursor = '';
    let pending = null;
    let running = false;
    let stopped = false;
    let done = false;
    const seen = new Set(['']);
    const counts = { created: 0, existing: 0, skipped: 0, failed: 0, total: 0 };
    const failures = [];
    const snapshot = () => ({ running, done, counts: { ...counts }, failures: [...failures] });
    async function run() {
      if (running || done) return;
      running = true;
      stopped = false;
      onProgress(snapshot());
      try {
        // Keep the identical page command after uncertain delivery; C30 replays its durable receipt.
        for (let page = 0; page < 100 && !done && !stopped; page += 1) {
          pending ||= assignmentBatchCommand(makeId(), assignment, cutoff, cursor);
          const envelope = await send(path, { method: 'POST', idempotencyKey: pending.command_id, body: pending });
          const meta = envelope?.meta;
          const items = envelope?.data?.items;
          const next = meta?.next_item_cursor;
          if (envelope?.data?.assignment_id !== assignment.id || !Array.isArray(items) || items.length > 20
            || meta?.source_cutoff_utc !== cutoff || meta?.item_cursor !== cursor
            || typeof next !== 'string' || (next && (next.length > 191 || seen.has(next)))
            || Object.keys(counts).some(key => !Number.isInteger(meta?.counts?.[key]) || meta.counts[key] < 0)
            || meta.counts.total !== items.length
            || ['created', 'existing', 'failed', 'skipped'].some(key => meta.counts[key] !== items.filter(item => item.status === key).length)
            || items.some(item => !['created', 'existing', 'failed', 'skipped'].includes(item.status))) {
            throw new Error('일괄 등록 응답을 확인하지 못했습니다. 같은 요청으로 다시 확인해 주세요.');
          }
          Object.keys(counts).forEach(key => { counts[key] += meta.counts[key]; });
          failures.push(...items.filter(item => item.status === 'failed'));
          cursor = next;
          seen.add(next);
          done = !next;
          pending = null;
          onProgress(snapshot());
        }
      } finally {
        running = false;
        onProgress(snapshot());
      }
    }
    return Object.freeze({ run, snapshot, stop: () => { stopped = true; } });
  }

  function evaluationListScore(item) {
    const review = item.review;
    const maximum = item.candidate?.maximum_score;
    if (review?.official_scope === 'this_evaluation' && review.official_score != null) {
      return { score: review.official_score, maximum, source: '확정 점수' };
    }
    if (review?.latest_decision === 'draft' && review.latest_score != null && review.latest_result_id === item.candidate?.id) {
      return { score: review.latest_score, maximum, source: '저장 점수 · 미확정' };
    }
    if (item.latest_run?.operation === 'manual_prepare' || !item.candidate) return null;
    return { score: item.candidate.score, maximum, source: 'AI 점수' };
  }

  // D-016: score, feedback and release approvals are separate bulk actions with the standard names.
  const WORKFLOW_BULK = Object.freeze({
    score: { label: '점수 일괄 승인', endpoint: 'review', operation: null, approval: true, stage: 'assessment' },
    accept: { label: 'AI 점수 일괄 승인', endpoint: 'review', operation: null, approval: true, stage: 'assessment' },
    teacher: { label: '교사 점수 일괄 승인', endpoint: 'review', operation: null, approval: true, stage: 'assessment' },
    feedback: { label: '피드백 일괄 요청', endpoint: 'generate-feedback', operation: 'feedback_draft', stage: 'report' },
    'approve-feedback': { label: '피드백 일괄 승인', endpoint: 'approve-feedback', operation: null, feedbackApproval: true, stage: 'report' },
    note: { label: '특기사항 일괄 요청', endpoint: 'generate-student-note', operation: 'special_note_draft', stage: 'report' },
    'approve-note': { label: '특기사항 일괄 승인', endpoint: 'approve', operation: null, noteApproval: true, stage: 'report' },
    release: { label: '결과 일괄 공개', endpoint: 'release', release: true, stage: 'release' },
    print: { label: '학생별 보고서 출력', print: true, stage: 'report' },
  });

  // A saved teacher grade for the current result is approved as the teacher grade; otherwise the AI score.
  function scoreBulkMode(detail) {
    const resultId = detail?.selected_result?.id;
    return (detail?.reviews || []).some(review => review.decision === 'draft' && review.result_id === resultId) ? 'teacher' : 'accept';
  }

  function feedbackDraftPayload(detail, feedback) {
    const profile = feedbackProfile(feedback);
    const criteria = Array.isArray(profile?.criterion_feedback) ? profile.criterion_feedback : [];
    const official = officialFeedbackItems(detail);
    if (!profile || !official.length || criteria.length !== official.length) throw new Error('기준별 피드백 확인 필요');
    const byKey = new Map(criteria.map(item => [item?.binding_key, item]));
    const criterionFeedback = official.map(item => {
      const value = byKey.get(item.binding_key);
      const strength = String(value?.strength || '').trim();
      const nextStep = String(value?.next_step || '').trim();
      if (!strength || !nextStep || strength.length + nextStep.length > 600) throw new Error('기준별 피드백 확인 필요');
      return { binding_key: item.binding_key, strength, next_step: nextStep };
    });
    const overall = String(profile.overall_feedback || '').trim();
    if (!overall || overall.length > 2000) throw new Error('종합 의견 확인 필요');
    const nextSteps = (Array.isArray(profile.next_steps) ? profile.next_steps : []).map(item => String(item || '').trim()).filter(Boolean);
    if (nextSteps.length > 3 || nextSteps.some(item => item.length > 300)) throw new Error('다음에 해볼 것 확인 필요');
    return { criterion_feedback: criterionFeedback, next_steps: nextSteps, overall_feedback: overall };
  }

  function bulkFeedbackApprovalReason(detail) {
    if (detail.evaluation.state !== 'reviewed' || !officialReview(detail)) return '점수 미승인';
    if ((detail.runs || []).some(run => run.operation === 'feedback_draft'
      && ['requested', 'queued', 'leased', 'running', 'retry_wait'].includes(run.state))) return '피드백 생성 중';
    const latest = latestFeedback(detail);
    if (!latest) return '피드백 없음';
    if (latest.state === 'approved') return '이미 피드백 승인됨';
    if (latest.state === 'stale') return '점수 변경 · 피드백 다시 작성 필요';
    if (latest.state === 'rejected') return '기각된 피드백';
    if (!['ai_draft', 'teacher_draft'].includes(latest.state)) return '피드백 상태 확인 필요';
    if (latest.state === 'ai_draft' && feedbackProfile(latest)?.safety_flags?.length) return 'AI 초안 직접 확인 필요';
    try {
      feedbackExpected(detail.review_precondition, latest);
      if (latest.state === 'ai_draft') feedbackDraftPayload(detail, latest);
    } catch (error) { return error.message; }
    return '';
  }

  function studentNoteNarrative(item, maximum) {
    const text = String(item?.text || '').trim();
    const keys = Array.isArray(item?.evidence_keys) ? item.evidence_keys.map(String) : [];
    if (!text || text.length > maximum || !keys.length) throw new Error('특기사항 내용 확인 필요');
    return { evidence_keys: keys, text };
  }

  // An AI student-note draft is saved unchanged as the teacher's draft, exactly as "수정 저장" would.
  function studentNoteDraftPayload(noteDetail) {
    const content = studentNoteLatestRevision(noteDetail)?.content;
    const evidence = Array.isArray(content?.evidence) ? content.evidence.map(item => ({
      evidence_key: String(item?.evidence_key || ''), observation: String(item?.observation || '') })) : [];
    if (!evidence.length || evidence.some(item => !item.evidence_key || !item.observation)) throw new Error('특기사항 근거 확인 필요');
    if (!String(content.summary?.text || '').trim()) throw new Error('특기사항 비어 있음');
    const strengths = Array.isArray(content.strengths) ? content.strengths : [];
    const suggestions = Array.isArray(content.support_suggestions) ? content.support_suggestions : [];
    if (strengths.length > 3 || suggestions.length > 3) throw new Error('특기사항 내용 확인 필요');
    return {
      evidence,
      strengths: strengths.map(item => studentNoteNarrative(item, 500)),
      summary: studentNoteNarrative(content.summary, 2000),
      support_suggestions: suggestions.map(item => studentNoteNarrative(item, 500)),
    };
  }

  function bulkNoteApprovalReason(detail, noteDetail) {
    const expected = detail.review_precondition;
    if (detail.evaluation.state !== 'reviewed' || !officialReview(detail) || !expected.expected_official_review_id) return '점수 미승인';
    if ((detail.runs || []).some(run => run.operation === 'special_note_draft'
      && ['requested', 'queued', 'leased', 'running', 'retry_wait'].includes(run.state))) return '특기사항 생성 중';
    const latest = studentNoteLatestRevision(noteDetail);
    if (!latest) return '특기사항 없음';
    if (noteDetail.note?.evaluation?.id !== detail.evaluation.id || noteDetail.precondition?.latest_revision_id !== latest.id
      || noteDetail.precondition?.latest_state !== latest.state) return '특기사항 상태 확인 필요';
    if (latest.state === 'approved') return '이미 특기사항 승인됨';
    if (latest.state === 'superseded') return '점수 변경 · 특기사항 다시 작성 필요';
    if (latest.state === 'rejected') return '기각된 특기사항';
    if (!['ai_draft', 'teacher_draft'].includes(latest.state)) return '특기사항 상태 확인 필요';
    if (latest.source?.official_review_id !== expected.expected_official_review_id
      || latest.source?.official_review_hash !== expected.expected_official_review_hash) return '점수 변경 · 특기사항 다시 작성 필요';
    if (latest.content?.safety_flags?.length) return 'AI 초안 직접 확인 필요';
    if (!String(latest.content?.summary?.text || '').trim()) return '특기사항 비어 있음';
    if (latest.state === 'ai_draft') {
      try { studentNoteDraftPayload(noteDetail); }
      catch (error) { return error.message; }
    }
    return '';
  }

  function bulkReleaseReason(detail, options) {
    const evaluation = detail.evaluation;
    const expected = detail.review_precondition;
    const official = officialReview(detail);
    if (evaluation.state !== 'reviewed' || !official) return '점수 미확정';
    if (!['accepted', 'adjusted'].includes(official.decision) || official.id !== expected.expected_official_review_id
      || !/^[a-f0-9]{64}$/.test(expected.expected_official_review_hash || '') || official.id !== evaluation.review?.official_id
      || official.result_id !== detail.selected_result?.id || official.result_id !== expected.expected_result_id) return '확정 점수 확인 필요';
    try { normalizeDecimal(official.official_score, detail.selected_result.maximum_score); }
    catch (_error) { return '확정 점수 확인 필요'; }
    if (evaluation.release?.current_id || evaluation.release?.count > 0 || detail.releases?.length) return '공개·회수 이력 있음 · 개별 정정 공개';
    try { releaseResultCommand('release-preview', detail, options?.scoreVisibility, options?.feedbackVisibility); }
    catch (error) { return error.message; }
    return '';
  }

  function savedTeacherBulkItems(detail) {
    const result = detail.selected_result;
    const latest = (detail.reviews || []).reduce((previous, review) => !previous || review.review_no > previous.review_no ? review : previous, null);
    if (latest?.decision !== 'draft' || latest.result_id !== result?.id
      || !Number.isInteger(latest.review_no) || latest.review_no < 1
      || latest.review_no !== detail.review_precondition.expected_review_no) throw new Error('현재 채점표에 저장한 교사 점수 없음');
    const saved = latest.score_decisions?.value?.items;
    if (!Array.isArray(saved) || !result?.items?.length || saved.length !== result.items.length) throw new Error('일부 평가 항목 미채점');
    const byKey = new Map(saved.map(item => [item.binding_key, item]));
    if (byKey.size !== saved.length) throw new Error('저장 점수 확인 필요');
    return result.items.map(item => {
      const value = byKey.get(item.binding_key);
      if (!value) throw new Error('현재 평가 항목과 저장 점수 불일치');
      byKey.delete(item.binding_key);
      const maximum = normalizeDecimal(item.maximum_points);
      const points = normalizeDecimal(value.official_points, maximum);
      if (Array.isArray(item.levels) && !item.levels.some(level => normalizeDecimal(level.points, maximum) === points)) throw new Error('루브릭 수준 확인 필요');
      const safety = item.flags?.includes('safety_review_required');
      if (value.source === 'ai_accepted') {
        if (safety || normalizeDecimal(item.candidate_points, maximum) !== points
          || value.reason_code != null || value.reason_note != null) throw new Error('AI 점수 또는 안전 확인 필요');
      } else if (value.source === 'teacher_assigned') {
        if (!REASONS.some(([code]) => code === value.reason_code)) throw new Error('교사 채점 사유 확인 필요');
        if ((safety || value.reason_code === 'other') && !value.reason_note?.trim()) throw new Error('교사 확인 메모 필요');
      } else throw new Error('저장 점수 출처 확인 필요');
      return { binding_key: value.binding_key, source: value.source, official_points: points,
        reason_code: value.reason_code ?? null, reason_note: value.reason_note ?? null };
    });
  }

  function workflowBulkReason(action, detail, hasNote = false, options = null, noteDetail = null) {
    const evaluation = detail?.evaluation;
    const expected = detail?.review_precondition;
    if (!WORKFLOW_BULK[action] || !evaluation || !expected) return '평가 정보 확인 필요';
    if (evaluation.submission?.is_source_current !== true
      || !['submitted', 'auto_submitted', 'proxy_submitted', 'locked'].includes(evaluation.submission?.state)) return '제출 변경 또는 재제출 중';
    if (action === 'release') return bulkReleaseReason(detail, options);
    if (action === 'score') return workflowBulkReason(scoreBulkMode(detail), detail, hasNote, options);
    if (action === 'approve-feedback') return bulkFeedbackApprovalReason(detail);
    if (action === 'approve-note') return bulkNoteApprovalReason(detail, noteDetail);
    if (WORKFLOW_BULK[action].print) return '';
    if (WORKFLOW_BULK[action].approval) {
      if (evaluation.state !== 'review_required') return '검토 대기 아님';
      if (expected.expected_official_review_id || evaluation.review?.official_id) return '기존 확정 점수 있음';
      if (selectedScoreRejection(detail)) return '반려된 점수';
      const result = detail.selected_result;
      if (action === 'teacher') {
        if (!result?.id || result.id !== expected.expected_result_id || result.id !== evaluation.candidate?.id) return '현재 채점표 확인 필요';
        try { savedTeacherBulkItems(detail); }
        catch (error) { return error.message; }
        return '';
      }
      if ((detail.reviews || []).some(review => review.decision === 'draft' && review.result_id === result?.id)) return '교사 채점 저장됨 · 교사 점수 승인 대상';
      if (!result?.items?.length || result.id !== expected.expected_result_id || result.id !== evaluation.candidate?.id) return '현재 AI 결과 확인 필요';
      if (result.abstained || result.safety_flagged || evaluation.priority?.review_needed_count > 0
        || result.items.some(item => item.decision !== 'score' || item.abstain_reason || item.flags?.length)) return '판단 보류 또는 개별 확인 필요';
      try { result.items.forEach(item => normalizeDecimal(item.candidate_points, item.maximum_points)); }
      catch (_error) { return '점수 확인 필요'; }
    } else {
      if (evaluation.state !== 'reviewed' || !officialReview(detail)) return '점수 미확정';
      if ((detail.runs || []).some(run => run.operation === WORKFLOW_BULK[action].operation
        && ['requested', 'queued', 'leased', 'running', 'retry_wait'].includes(run.state))) return '이미 생성 대기 또는 진행 중';
      if (action === 'feedback' && (detail.feedback?.length || evaluation.feedback?.count > 0)) return '기존 피드백 있음';
      if (action === 'note' && hasNote) return '기존 특기사항 있음';
    }
    return '';
  }

  function workflowBulkCommand(action, detail, commandId, options = null, noteDetail = null) {
    if (action === 'release') {
      const noteRevisionId = options?.specialNote ? releasableNoteRevisionId(detail, noteDetail) : null;
      return releaseResultCommand(commandId, detail, options?.scoreVisibility, options?.feedbackVisibility, null, null, noteRevisionId);
    }
    if (action === 'score') return workflowBulkCommand(scoreBulkMode(detail), detail, commandId, options);
    if (action === 'approve-feedback') {
      const latest = latestFeedback(detail);
      // An AI draft is first saved unchanged as the teacher's draft, then approved by the follow-up command.
      return latest?.state === 'ai_draft'
        ? reviewFeedbackCommand(commandId, detail.review_precondition, latest, 'teacher_draft', 'edit', feedbackDraftPayload(detail, latest), null)
        : approveFeedbackCommand(commandId, detail.review_precondition, latest);
    }
    if (action === 'approve-note') {
      const official = { id: detail.review_precondition.expected_official_review_id, hash: detail.review_precondition.expected_official_review_hash };
      // Like the individual flow: an AI draft is first saved unchanged as the teacher's draft, then approved.
      return studentNoteLatestRevision(noteDetail)?.state === 'ai_draft'
        ? reviewStudentNoteCommand(commandId, official, noteDetail.precondition, 'teacher_draft', 'edit', studentNoteDraftPayload(noteDetail), null)
        : approveStudentNoteCommand(commandId, official, noteDetail?.precondition);
    }
    if (action === 'accept') return reviewCommand(commandId, detail.review_precondition, 'accepted');
    if (action === 'teacher') {
      const items = savedTeacherBulkItems(detail);
      return items.some(item => item.source === 'teacher_assigned')
        ? reviewCommand(commandId, detail.review_precondition, 'adjusted', items)
        : reviewCommand(commandId, detail.review_precondition, 'accepted');
    }
    if (action === 'feedback') return generateFeedbackCommand(commandId, detail.review_precondition);
    if (action === 'note') return generateStudentNoteCommand(commandId, {
      id: detail.review_precondition.expected_official_review_id,
      hash: detail.review_precondition.expected_official_review_hash,
    });
    throw new TypeError('일괄 작업 종류를 확인해 주세요.');
  }

  function workflowBulkReceipt(action, id, body, envelope, noteId = null) {
    const data = envelope?.data;
    if (action === 'release') return data?.evaluation_id === id
      && data?.official_review?.id === body.expected.expected_official_review_id
      && data?.official_review?.hash === body.expected.expected_official_review_hash
      && Boolean(data?.release?.id) && /^[a-f0-9]{64}$/.test(data?.release?.hash || '')
      && /^[a-f0-9]{64}$/.test(data?.release?.projection_hash || '')
      && data?.release?.state === 'released' && data?.release?.release_no === 1
      && data?.release?.feedback_revision_id === body.expected.expected_feedback_revision_id;
    if (action === 'approve-feedback') {
      const revision = data?.feedback_revision;
      return data?.evaluation_id === id && data?.official_review?.id === body.expected.expected_official_review_id
        && data?.official_review?.hash === body.expected.expected_official_review_hash
        && typeof revision?.id === 'string' && Boolean(revision.id) && /^[a-f0-9]{64}$/.test(revision?.hash || '')
        && Number.isInteger(revision?.revision_no) && revision.revision_no > body.expected.expected_feedback_revision_no
        && revision.previous_revision_id === body.expected.expected_feedback_revision_id
        && revision.state === (body.payload?.decision === 'teacher_draft' ? 'teacher_draft' : 'approved');
    }
    if (action === 'approve-note') {
      const revision = data?.note_revision;
      return data?.evaluation_id === id && data?.note_id === noteId
        && data?.official_review?.id === body.expected.expected_official_review_id
        && data?.official_review?.hash === body.expected.expected_official_review_hash
        && typeof revision?.id === 'string' && Boolean(revision.id) && /^[a-f0-9]{64}$/.test(revision?.hash || '')
        && revision.revision_no === body.expected.expected_revision_no + 1
        && revision.previous_revision_id === body.expected.expected_revision_id && revision.include_in_reports === false
        && revision.state === (body.payload?.decision === 'teacher_draft' ? 'teacher_draft' : 'approved');
    }
    if (WORKFLOW_BULK[action].approval) {
      return data?.evaluation?.id === id && data?.result?.id === body.expected.expected_result_id
        && data?.result?.hash === body.expected.expected_result_hash && data?.review?.decision === body.payload.decision
        && Boolean(data?.review?.id) && data?.official_review?.id === data.review.id;
    }
    return data?.evaluation_id === id && data?.official_review?.id === body.expected.expected_official_review_id
      && data?.official_review?.hash === body.expected.expected_official_review_hash
      && Boolean(data?.run?.id) && data.run.operation === WORKFLOW_BULK[action].operation
      && ['queued', 'leased', 'running', 'retry_wait', 'succeeded', 'failed', 'cancelled'].includes(data.run.state);
  }

  function createWorkflowBulk({ action, targets, context, read, send, onProgress }) {
    let index = 0;
    let running = false;
    let stopped = false;
    let pending = null;
    const results = [];
    const snapshot = () => ({ running, done: index === targets.length, total: targets.length, results: [...results] });
    async function run() {
      if (running || index === targets.length) return;
      running = true;
      stopped = false;
      onProgress();
      try {
        while (index < targets.length && !stopped) {
          const target = targets[index];
          try {
            if (!pending) {
              const { detail, hasNote, note } = await read(target);
              if (stopped) break;
              const reason = workflowBulkReason(action, detail, hasNote, target.releaseOptions, note);
              const currentBody = reason ? null : workflowBulkCommand(action, detail, target.body.command_id, target.releaseOptions, note);
              if (detail?.evaluation?.id !== target.id || detail?.evaluation?.assignment?.id !== target.assignmentId
                || detail?.evaluation?.submission?.source_revision_id !== target.revisionId
                || action === 'approve-note' && note?.note?.id !== target.noteId
                || action === 'release' && (detail.evaluation.context?.type !== context.type
                  || detail.evaluation.context?.id !== context.id || detail.evaluation.context?.revision !== context.revision)
                || reason || JSON.stringify(currentBody) !== JSON.stringify(target.body)) {
                results.push({ ...target, status: 'skipped', reason: reason || '확인 후 평가 정보가 변경됨' });
                index += 1;
                onProgress();
                continue;
              }
              const endpoint = action === 'approve-feedback' && target.body.payload?.decision === 'teacher_draft' ? 'review-feedback'
                : action === 'approve-note' && target.body.payload?.decision === 'teacher_draft' ? 'review' : WORKFLOW_BULK[action].endpoint;
              pending = { path: action === 'approve-note'
                ? `/student-notes/${encodeURIComponent(target.noteId)}/commands/${endpoint}?${contextQuery(context)}`
                : `/submission-evaluations/${encodeURIComponent(target.id)}/commands/${endpoint}?${contextQuery(context)}`, body: target.body };
            }
            // A lost response must replay the original command, not generate a second request.
            const response = await send(pending.path, { method: 'POST', idempotencyKey: pending.body.command_id, body: pending.body });
            if (!workflowBulkReceipt(action, target.id, pending.body, response, target.noteId)) throw new Error('처리 응답을 확인하지 못했습니다. 이어하기로 확인해 주세요.');
            if (action === 'approve-feedback' && pending.body.payload?.decision === 'teacher_draft') {
              // The saved draft is approved with a pre-issued command id so a lost response replays exactly.
              const approveBody = approveFeedbackCommand(target.approveCommandId, pending.body.expected, response.data.feedback_revision);
              pending = { path: pending.path.replace('/commands/review-feedback?', '/commands/approve-feedback?'), body: approveBody };
              continue;
            }
            if (action === 'approve-note' && pending.body.payload?.decision === 'teacher_draft') {
              // The saved note draft is approved with a pre-issued command id so a lost response replays exactly.
              const saved = response.data.note_revision;
              const approveBody = approveStudentNoteCommand(target.approveCommandId,
                { id: pending.body.expected.expected_official_review_id, hash: pending.body.expected.expected_official_review_hash },
                { latest_revision_id: saved.id, latest_revision_hash: saved.hash, latest_revision_no: saved.revision_no });
              pending = { path: pending.path.replace('/commands/review?', '/commands/approve?'), body: approveBody };
              continue;
            }
            const failedRun = Boolean(WORKFLOW_BULK[action].operation) && ['failed', 'cancelled'].includes(response.data.run.state);
            results.push({ ...target, status: failedRun ? 'failed' : 'succeeded', reason: failedRun ? '생성 작업 실패 또는 취소 · 개별 확인 필요' : action === 'release' ? '공개 완료' : action === 'approve-feedback' ? '피드백 승인 완료' : action === 'approve-note' ? '특기사항 승인 완료' : WORKFLOW_BULK[action].approval ? '승인 완료' : '생성 요청 등록' });
          } catch (error) {
            if (![404, 409, 422].includes(error?.status)) throw error;
            results.push({ ...target, status: 'failed', reason: error.status === 409 ? '변경 충돌 · 개별 확인 필요' : error.status === 404 ? '접근 대상 없음' : '입력·처리 조건 확인 필요' });
          }
          pending = null;
          index += 1;
          onProgress();
        }
      } finally {
        running = false;
        onProgress();
      }
    }
    return Object.freeze({ run, snapshot, stop: () => { stopped = true; } });
  }

  function scorePending(detail) {
    return ['requested', 'queued', 'running'].includes(detail?.evaluation?.state);
  }

  function preserveScrollPosition(element, render) {
    const scrollTop = element.scrollTop;
    const scrollLeft = element.scrollLeft;
    render();
    element.scrollTop = scrollTop;
    element.scrollLeft = scrollLeft;
  }

  function selectedScoreRejection(detail) {
    const resultId = detail?.selected_result?.id;
    if (!resultId) return null;
    const reviews = Array.isArray(detail.reviews) ? detail.reviews : [];
    const latest = reviews.filter(review => review.result_id === resultId)
      .reduce((previous, review) => !previous || review.review_no > previous.review_no ? review : previous, null);
    return latest?.decision === 'rejected' ? latest : null;
  }

  function canRetryScore(detail) {
    const evaluation = detail?.evaluation;
    const run = evaluation?.latest_run;
    if (scoreApproved(detail)) return false;
    if (!evaluation?.id || !run?.id || !Number.isInteger(run.run_no) || run.run_no < 1
      || !evaluation.submission?.is_source_current) return false;
    return (['review_required', 'reviewed'].includes(evaluation.state) && run.state === 'succeeded')
      || (evaluation.state === 'failed' && run.state === 'failed')
      || (evaluation.state === 'cancelled' && run.state === 'cancelled');
  }

  function retryScoreCommand(detail, commandId) {
    if (!canRetryScore(detail) || typeof commandId !== 'string' || !commandId) {
      throw new TypeError('현재 평가 상태를 확인한 뒤 다시 시도해 주세요.');
    }
    const evaluation = detail.evaluation;
    return {
      command_id: commandId,
      expected: {
        expected_state: evaluation.state,
        expected_run_id: evaluation.latest_run.id,
        expected_run_no: evaluation.latest_run.run_no,
        expected_latest_result_id: evaluation.candidate?.id ?? null,
      },
      payload: { reason: selectedScoreRejection(detail) ? '교사가 반려한 AI 점수의 재채점을 요청했습니다.' : '교사가 평가를 다시 시작했습니다.' },
    };
  }

  function createScoreStatusPoller({ read, apply, canPoll, onError, schedule, cancel }) {
    let generation = 0;
    let timer = null;
    function stop() {
      generation += 1;
      if (timer !== null) cancel(timer);
      timer = null;
    }
    function start() {
      stop();
      const current = generation;
      let failures = 0;
      async function tick() {
        timer = null;
        if (current !== generation || !canPoll()) return;
        try {
          const detail = await read();
          if (current !== generation || !canPoll()) return;
          apply(detail);
          failures = 0;
        } catch (error) {
          if (current !== generation || !canPoll()) return;
          failures += 1;
          onError(error);
          if ([401, 403, 404].includes(error?.status)) return;
        }
        if (current === generation && canPoll()) timer = schedule(tick, Math.min(30000, 5000 * (failures + 1)));
      }
      if (canPoll()) timer = schedule(tick, 1500);
    }
    return Object.freeze({ start, stop });
  }

  function reportWritingIssues(values, schoolRecord = false) {
    const issues = new Set();
    values.forEach((value) => {
      // Check prose only; never rewrite the teacher's text or quoted source evidence.
      const prose = String(value || '').replace(/“[^”]*”|‘[^’]*’|"[^"]*"/gu, '');
      prose.split(/[.!?。](?!\d)|\n/u).forEach((sentence) => {
        const text = sentence.trim().replace(/[\s)\]»]+$/u, '');
        if (!/[가-힣]/u.test(text)) return;
        const last = text.charCodeAt(text.length - 1);
        if (last < 0xac00 || last > 0xd7a3 || (last - 0xac00) % 28 !== 16) {
          issues.add('문장 끝을 명사형(~함·~음·~됨·~임)으로 확인하세요.');
        }
      });
      if (schoolRecord && /(?:^|\s)(?:나는|저는|내가|제가|나의|저의)\s/u.test(prose)) {
        issues.add('학생의 1인칭 대신 교사가 관찰한 수행을 서술하세요.');
      }
      if (schoolRecord && /깨달았|깨달음|느꼈|느낌|다짐했|다짐함/u.test(prose)) {
        issues.add('내면의 변화는 추정하지 말고 제출물에서 확인되는 표현과 수행으로 바꾸세요.');
      }
    });
    return [...issues];
  }

  function sheetPoints(value) {
    if (value === null || value === undefined || value === '') return null;
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
  }

  // D-016: one printable sheet per learner; the teacher copy includes unreleased content with its status.
  // D-017: noteDetail undefined = special notes not loaded (no permission); null = no note written.
  function reportSheetNote(detail, noteDetail) {
    if (noteDetail === undefined) return { text: null, status: [] };
    const latest = studentNoteLatestRevision(noteDetail);
    const usable = ['ai_draft', 'teacher_draft', 'approved', 'superseded'].includes(latest?.state);
    const status = !latest || latest.state === 'rejected' ? '특기사항 없음' : latest.state === 'approved' ? '특기사항 승인'
      : latest.state === 'superseded' ? '특기사항 재확인 필요' : '특기사항 미승인';
    const current = (detail?.releases || []).find(release => release.is_current);
    const released = ['released', 'corrected'].includes(detail?.evaluation?.release?.state);
    const included = released && current?.student_projection?.value?.special_note?.visibility === 'shown';
    return { text: usable ? String(latest.content?.summary?.text || '') : '',
      status: [status, ...(released ? [included ? '특기사항 공개 포함' : '특기사항 공개 미포함'] : [])] };
  }

  function reportSheetModel(detail, noteDetail = undefined) {
    const note = reportSheetNote(detail, noteDetail);
    const result = detail?.selected_result || {};
    const official = officialReview(detail);
    const approved = scoreApproved(detail) && Boolean(official);
    const latestReview = (detail?.reviews || []).reduce((previous, review) => !previous || review.review_no > previous.review_no ? review : previous, null);
    const draft = !approved && latestReview?.decision === 'draft' && latestReview.result_id === result.id ? latestReview : null;
    const decisions = new Map(((approved ? official : draft)?.score_decisions?.value?.items || []).map(item => [item.binding_key, item]));
    const items = [...(Array.isArray(result.items) ? result.items : [])].sort((a, b) => Number(a.position || 0) - Number(b.position || 0));
    const rows = items.map(item => {
      const decided = decisions.get(item.binding_key);
      const points = sheetPoints(decided ? decided.official_points : item.candidate_points);
      const level = points === null ? null : (Array.isArray(item.levels) ? item.levels : []).find(entry => sheetPoints(entry.points) === points);
      return { label: bindingLabel(detail, item), level: level?.label || '-',
        points: points === null ? '미채점' : `${points.toLocaleString(LOCALE)} / ${Number(item.maximum_points).toLocaleString(LOCALE)}` };
    });
    const maximum = sheetPoints(result.maximum_score ?? detail?.evaluation?.candidate?.maximum_score);
    let total = approved ? sheetPoints(official.official_score) : draft ? sheetPoints(draft.official_score) : null;
    if (!approved && !draft && items.length && items.every(item => sheetPoints(item.candidate_points) !== null)) {
      total = items.reduce((sum, item) => sum + sheetPoints(item.candidate_points), 0);
    }
    const score = total === null ? '미채점'
      : `${total.toLocaleString(LOCALE)}${maximum === null ? '' : ` / ${maximum.toLocaleString(LOCALE)}`}${approved ? '' : draft ? ' (저장 · 미승인)' : ' (제안)'}`;
    const latest = approved ? latestFeedback(detail) : null;
    const usable = ['ai_draft', 'teacher_draft', 'approved'].includes(latest?.state) ? feedbackProfile(latest) : null;
    const criteria = Array.isArray(usable?.criterion_feedback) ? usable.criterion_feedback : [];
    const labelOf = item => bindingLabel(detail, items.find(entry => entry.binding_key === item.binding_key) || item);
    const releaseState = detail?.evaluation?.release?.state;
    const feedbackStatus = latest?.state === 'approved' ? '피드백 승인' : latest?.state === 'ai_draft' ? '피드백 AI 초안'
      : latest?.state === 'teacher_draft' ? '피드백 미승인' : '피드백 없음';
    return {
      score,
      rows,
      feedback: criteria.filter(item => item?.next_step).map(item => `${labelOf(item)}: ${item.next_step}`),
      strengths: criteria.filter(item => item?.strength).map(item => `${labelOf(item)}: ${item.strength}`),
      nextSteps: (Array.isArray(usable?.next_steps) ? usable.next_steps : []).filter(Boolean).map(String),
      overall: usable?.overall_feedback ? String(usable.overall_feedback) : '',
      specialNote: note.text,
      status: [approved ? '점수 승인' : '점수 미승인', feedbackStatus,
        ['released', 'corrected'].includes(releaseState) ? '공개됨' : releaseState === 'withdrawn' ? '공개 회수' : '미공개', ...note.status].join(' · '),
    };
  }

  const adapter = Object.freeze({
    scoreBulkMode,
    feedbackDraftPayload,
    reportSheetModel,
    scoreDownloadRow,
    nonSubmissionScoreDownloadRow,
    scoreDownloadCsv,
    scoreDownloadFilename,
    readScoreDownload,
    loadAssignedContexts,
    loadAssignedParticipants,
    workflowBulkReason,
    workflowBulkCommand,
    createWorkflowBulk,
    reportWritingIssues,
    bulkCandidateCount,
    assignmentBatchCommand,
    createAssignmentBatch,
    scorePending,
    preserveScrollPosition,
    selectedScoreRejection,
    canRetryScore,
    scoreApproved,
    retryScoreCommand,
    createScoreStatusPoller,
    runFailureMessage,
    scoreInputRefreshCommand,
    rosterSubmissionState,
    buildRosterItems,
    rosterCounts,
    normalizeDecimal,
    officialTotalLabel,
    abstainMessage,
    reviewAttentionItems,
    reviewAttentionReasons,
    priorityLabel,
    evaluationListScore,
    reviewCommand,
    feedbackExpected,
    generateFeedbackCommand,
    reviewFeedbackCommand,
    approveFeedbackCommand,
    releaseResultCommand,
    withdrawResultCommand,
    latestFeedback,
    generateStudentNoteCommand,
    reviewStudentNoteCommand,
    approveStudentNoteCommand,
    changeStudentNoteReportInclusionCommand,
    contextQuery,
    evaluateSubmissionCommand,
    responseText,
  });
  window.OJAISubmissionEvaluationReviewWorkbench = adapter;

  function activateTab(name, focus = false) {
    if (!shell) return;
    const tabs = [...shell.querySelectorAll('[data-assessment-tab]')];
    const panels = [...shell.querySelectorAll('[data-assessment-panel]')];
    const target = tabs.find((item) => item.dataset.assessmentTab === name) || tabs[0];
    if (!target) return;
    tabs.forEach((item) => {
      const active = item === target;
      item.setAttribute('aria-selected', active ? 'true' : 'false');
      item.tabIndex = active ? 0 : -1;
    });
    panels.forEach((item) => {
      const hidden = item.dataset.assessmentPanel !== target.dataset.assessmentTab;
      if (hidden) item.querySelectorAll('dialog[open]').forEach((dialog) => {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
      });
      item.hidden = hidden;
    });
    document.dispatchEvent(new CustomEvent('ojai:assessment-tab-change', { detail: { tab: target.dataset.assessmentTab } }));
    if (focus) target.focus();
  }

  if (shell) {
    shell.addEventListener('click', (event) => {
      const tab = event.target.closest('[data-assessment-tab]');
      if (tab && shell.contains(tab)) activateTab(tab.dataset.assessmentTab);
    });
    shell.addEventListener('keydown', (event) => {
      const tab = event.target.closest('[data-assessment-tab]');
      if (!tab || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
      const tabs = [...shell.querySelectorAll('[data-assessment-tab]')];
      const direction = event.key === 'ArrowRight' ? 1 : -1;
      const index = (tabs.indexOf(tab) + direction + tabs.length) % tabs.length;
      event.preventDefault();
      activateTab(tabs[index].dataset.assessmentTab, true);
    });
    activateTab(shell.dataset.defaultTab || 'submission');
  }

  if (!root) return;

  const learnerLabels = window.OJAILearnerLabels.create(root);
  const learnerNameNode = (tag, identity, suffix = '') => learnerLabels.bind(node(tag), identity, suffix);

  const fields = {
    context: root.querySelector('[data-review-field="context"]'),
    assignment: root.querySelector('[data-review-field="assignment"]'),
    state: root.querySelector('[data-review-field="state"]'),
    submissionStatus: root.querySelector('[data-review-field="submission-status"]'),
    search: root.querySelector('[data-review-field="search"]'),
    rejectReason: root.querySelector('[data-review-field="reject-reason"]'),
    feedbackRejectReason: root.querySelector('[data-feedback-field="reject-reason"]'),
    studentNoteRejectReason: root.querySelector('[data-student-note-field="reject-reason"]'),
    releaseScoreVisibility: root.querySelector('[data-release-field="score-visibility"]'),
    releaseFeedbackVisibility: root.querySelector('[data-release-field="feedback-visibility"]'),
    releaseSpecialNote: root.querySelector('[data-release-field="special-note"]'),
    releaseReasonCode: root.querySelector('[data-release-field="reason-code"]'),
    releaseReasonNote: root.querySelector('[data-release-field="reason-note"]'),
  };
  const elements = {
    summary: root.querySelector('[data-role="submission-summary"]'),
    notice: root.querySelector('[data-review-role="notice"]'),
    content: root.querySelector('[data-review-role="content"]'),
    list: root.querySelector('[data-review-role="list"]'),
    detail: root.querySelector('[data-review-role="detail"]'),
    loadMore: root.querySelector('[data-review-action="load-more"]'),
    rejectDialog: root.querySelector('[data-review-role="reject-dialog"]'),
    rejectStatus: root.querySelector('[data-review-role="reject-status"]'),
    feedbackRejectDialog: root.querySelector('[data-feedback-role="reject-dialog"]'),
    feedbackRejectStatus: root.querySelector('[data-feedback-role="reject-status"]'),
    studentNoteRejectDialog: root.querySelector('[data-student-note-role="reject-dialog"]'),
    studentNoteRejectStatus: root.querySelector('[data-student-note-role="reject-status"]'),
    releaseDialog: root.querySelector('[data-release-role="dialog"]'),
    releaseTitle: root.querySelector('[data-release-role="title"]'),
    releaseReasonSection: root.querySelector('[data-release-role="reason-section"]'),
    releaseStatus: root.querySelector('[data-release-role="status"]'),
    batchButton: root.querySelector('[data-review-action="bulk-grade"]'),
    batch: root.querySelector('[data-review-role="batch"]'),
    batchStatus: root.querySelector('[data-review-role="batch-status"]'),
    batchFailures: root.querySelector('[data-review-role="batch-failures"]'),
    batchDialog: root.querySelector('[data-review-role="batch-dialog"]'),
    batchScope: root.querySelector('[data-review-role="batch-scope"]'),
    batchTargets: root.querySelector('[data-review-role="batch-targets"]'),
    batchResume: root.querySelector('[data-review-action="bulk-resume"]'),
    batchStop: root.querySelector('[data-review-action="bulk-stop"]'),
    batchDismiss: root.querySelector('[data-review-action="bulk-dismiss"]'),
    workflowActions: root.querySelector('[data-review-role="workflow-actions"]'),
    workflowDialog: root.querySelector('[data-review-role="workflow-dialog"]'),
    workflowProgress: root.querySelector('[data-review-role="workflow-progress"]'),
  };
  const state = {
    contexts: [],
    assignments: [],
    assignmentScopes: [],
    activeScope: null,
    worksheetChoices: [],
    items: [],
    nextEvaluationCursor: '',
    nextCandidateCursor: '',
    selectedId: '',
    selectedType: '',
    detail: null,
    candidateDetail: null,
    listRequest: 0,
    detailRequest: 0,
    submitting: false,
    canAssess: root.dataset.canAssess === '1',
    canReview: root.dataset.canReview === '1',
    canManageStudentNotes: root.dataset.canManageStudentNotes === '1',
    studentNote: null,
    studentNoteLoading: false,
    studentNoteRequest: 0,
    draftPollToken: 0,
    pollingOperation: null,
    rosterReady: false,
    rosterCutoff: '',
    batch: null,
    batchConfirmation: null,
    workflowPlan: null,
    workflowJob: null,
    workflowPreparing: false,
    workflowRequest: 0,
    scoreDownloadRequest: 0,
    scoreDownloading: false,
  };

  const entryParams = new URLSearchParams(window.location?.search || '');
  // D-015: result publishing is the primary action of the report stage; older "release" links open it.
  const workflowStage = ['report', 'release'].includes(entryParams.get('stage')) ? entryParams.get('stage') : 'assessment';
  root.dataset.nativeStage = workflowStage;
  if(workflowStage!=='assessment'&&window.OJAINativeDocuments)root.dataset.nativeDocumentsActive='true';
  const nativeHeading=root.querySelector('.oj-ai-submission-review__header h1,.oj-ai-submission-review__header h2');if(nativeHeading&&workflowStage!=='assessment')nativeHeading.textContent=workflowStage==='release'?'학생 결과 공개':'학생별 문서';
  if(!root.querySelector('[data-review-action="toggle-roster"]')){const nav=node('div','oj-ai-native-grade-navigation');const toggle=button('학생 명단 접기','toggle-roster');toggle.setAttribute('aria-expanded','true');elements.list.parentElement.id ||= 'oj-ai-native-roster';toggle.setAttribute('aria-controls',elements.list.parentElement.id);const tabs=node('div');tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','채점 작업 영역');for(const [action,label]of[['grade-evidence','학생 제출물'],['grade-rubric','루브릭 채점']]){const tab=button(label,action);tab.dataset.gradeMobileTab='';tab.setAttribute('role','tab');tab.setAttribute('aria-selected',String(action==='grade-evidence'));tab.tabIndex=action==='grade-evidence'?0:-1;tabs.append(tab);}append(nav,toggle,tabs);root.querySelector('.oj-ai-submission-review__filters')?.after(nav);}
  if (fields.submissionStatus) fields.submissionStatus.closest('label').hidden = workflowStage !== 'assessment';
  const requestedWorksheetId = window.OJAIWorkflow?.read().worksheetId || '';
  let assignmentsUnavailable = false;
  let assignmentRequest = 0;
  let contextsLoading = false;
  let contextSelection = null;
  const requestedContextType = String(entryParams.get('context_type') || '');
  const requestedContextId = String(entryParams.get('context_id') || '');
  const requestedContextRevision = String(entryParams.get('context_revision') || '');
  const requestedEvaluationValue = String(entryParams.get('evaluation_id') || '');
  const requestedEvaluationId = /^[0-9A-HJKMNP-TV-Z]{26}$/.test(requestedEvaluationValue) ? requestedEvaluationValue : '';
  const requestedAssignmentValue = String(entryParams.get('assignment_id') || '');
  const requestedAssignmentId = /^[0-9A-HJKMNP-TV-Z]{26}$/.test(requestedAssignmentValue) ? requestedAssignmentValue : '';

  function node(tag, className = '', text = null) {
    const value = document.createElement(tag);
    const primitive = {button:'ojp-button', input:'ojp-input', select:'ojp-select', textarea:'ojp-textarea', table:'ojp-table', dialog:'ojp-dialog'}[tag] || '';
    const emphasis = tag === 'button' && className.includes('__primary') ? 'ojp-button--primary' : tag === 'button' && className.includes('__danger') ? 'ojp-button--danger' : tag === 'button' && className.includes('__icon-button') ? 'ojp-icon-button ojp-button--plain' : '';
    value.className = [primitive, emphasis, className].filter(Boolean).join(' ');
    if (text !== null && text !== undefined) value.textContent = String(text);
    return value;
  }

  function append(parent, ...children) {
    children.filter(Boolean).forEach((child) => parent.appendChild(child));
    return parent;
  }

  function button(label, action, className = '') {
    const value = node('button', className, label);
    value.type = 'button';
    value.dataset.reviewAction = action;
    return value;
  }

  function icon(name) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'ojp-icon oj-ai-icon');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `${root.dataset.iconSprite}#${name}`);
    svg.appendChild(use);
    return svg;
  }

  function iconButton(name, action, className, label) {
    const control = button('', action, className);
    control.appendChild(icon(name));
    control.setAttribute('aria-label', label);
    control.title = label;
    return control;
  }

  function feedbackButton(label, action, className = '') {
    const value = node('button', className, label);
    value.type = 'button';
    value.dataset.feedbackAction = action;
    value.disabled = state.submitting;
    return value;
  }

  function studentNoteButton(label, action, className = '') {
    const value = node('button', className, label);
    value.type = 'button';
    value.dataset.studentNoteAction = action;
    value.disabled = state.submitting;
    return value;
  }

  function releaseButton(label, action, className = '') {
    const value = node('button', className, label);
    value.type = 'button';
    value.dataset.releaseAction = action;
    value.disabled = state.submitting;
    return value;
  }

  function wait(milliseconds) {
    return new Promise((resolve) => window.setTimeout(resolve, milliseconds));
  }

  function option(value, label, selected = false) {
    const item = node('option', '', label);
    item.value = value;
    item.selected = selected;
    return item;
  }

  function badge(label, tone = 'neutral') {
    const value = node('span', 'oj-ai-submission-review__badge', label);
    value.dataset.tone = tone;
    return value;
  }

  function labelFor(map, value, fallback = '확인 중') {
    return map[value] || fallback;
  }

  function toneForState(value) {
    if (value === 'failed' || value === 'cancelled') return 'danger';
    if (value === 'review_required' || value === 'queued' || value === 'running') return 'attention';
    if (value === 'reviewed') return 'success';
    return 'neutral';
  }

  function dateLabel(value) {
    if (typeof value !== 'string' || !value) return '-';
    const parsed = new Date(`${value.replace(' ', 'T')}Z`);
    if (Number.isNaN(parsed.getTime())) return value;
    try {
      return new Intl.DateTimeFormat(LOCALE, {
        month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: TIME_ZONE,
      }).format(parsed);
    } catch (_error) {
      return value;
    }
  }

  function scoreLabel(score, maximum) {
    if (score === null || score === undefined) return '판단 보류';
    return `${Number(score).toLocaleString()} / ${Number(maximum).toLocaleString()}`;
  }

  function token(prefix) {
    const random = window.crypto?.randomUUID
      ? window.crypto.randomUUID().replaceAll('-', '')
      : `${Math.random().toString(36).slice(2)}${Date.now().toString(36)}`;
    return `${prefix}:${Date.now().toString(36)}:${random}`;
  }

  function filterContext() {
    if (fields.context.value === '') return null;
    const index = Number(fields.context.value);
    return Number.isInteger(index) && index >= 0 ? state.contexts[index] || null : null;
  }

  function filterAssignment() {
    const raw = String(fields.assignment.value || '');
    if (!raw) return null;
    const index = Number(raw);
    return Number.isInteger(index) && index >= 0 ? state.assignments[index] || null : null;
  }

  function currentContext() { return state.activeScope?.context || filterContext(); }
  function currentAssignment() { return state.activeScope?.assignment || filterAssignment(); }
  function activateItem(item) {
    state.activeScope = item?.scopeContext ? { context: item.scopeContext, assignment: item.scopeAssignment } : null;
  }

  function organizeParticipantFilters() {
    if (!requestedWorksheetId || root.querySelector('[data-participant-filters]')) return;
    const filters = root.querySelector('.oj-ai-submission-review__filters');
    const disclosure = node('details'); disclosure.dataset.participantFilters = '';
    const controls = node('div', 'oj-ai-participant-filter-controls');
    for (const child of [...filters.children]) if (!child.contains(fields.search)) controls.append(child);
    append(disclosure, node('summary', '', '그룹·배포·상태 필터'), controls);
    filters.prepend(disclosure);
  }

  function showNotice(message, tone = 'neutral') {
    elements.notice.textContent = message;
    elements.notice.dataset.tone = tone;
    elements.notice.hidden = !message;
  }

  function problemMessage(error, fallback) {
    if (error?.status === 409) return '평가가 바뀌었습니다. 최신 내용을 다시 불러왔습니다.';
    if (error?.status === 403) return '이 작업을 수행할 권한이 없습니다.';
    if (error?.status === 404) return '평가를 찾을 수 없습니다.';
    if (error?.status === 422 || error?.status === 503) {
      const base = error.message || (error.status === 422 ? '점수와 사유를 확인해 주세요.' : fallback);
      const stage = typeof error?.safeData?.projection_stage === 'string' ? error.safeData.projection_stage : '';
      const path = typeof error?.safeData?.path === 'string' ? error.safeData.path : '';
      const detail = typeof error?.safeData?.detail === 'string' ? error.safeData.detail : '';
      const suffix = [stage, path, detail].filter(Boolean).join(': ');
      return suffix ? `${base} (${suffix})` : base;
    }
    return error?.message || fallback;
  }

  function feedbackProblemMessage(error, fallback) {
    if (error?.status === 409) return '피드백이 변경되었습니다. 다시 확인해 주세요.';
    if (error?.status === 403) return '피드백을 작성할 권한이 없습니다.';
    if (error?.status === 404) return '평가를 찾을 수 없습니다.';
    if (error?.status === 422) return error.message || '피드백 내용을 확인해 주세요.';
    return error?.message || fallback;
  }

  function studentNoteProblemMessage(error, fallback) {
    if (error?.status === 409) return '특기사항이 변경되었습니다. 다시 확인해 주세요.';
    if (error?.status === 403) return '특기사항을 관리할 권한이 없습니다.';
    if (error?.status === 404) return '학생 특기사항을 찾을 수 없습니다.';
    if (error?.status === 422) return error.message || '특기사항 내용을 확인해 주세요.';
    return error?.message || fallback;
  }

  function releaseProblemMessage(error, fallback) {
    if (error?.status === 409) return '공개 상태가 변경되었습니다. 최신 내용을 다시 불러왔습니다.';
    if (error?.status === 403) return '결과를 공개할 권한이 없습니다.';
    if (error?.status === 404) return '평가를 찾을 수 없습니다.';
    if (error?.status === 422) return error.message || '공개 설정을 확인해 주세요.';
    return error?.message || fallback;
  }

  async function request(path, options = {}) {
    const method = options.method || 'GET';
    const headers = {
      Accept: 'application/json',
      'X-WP-Nonce': root.dataset.restNonce || '',
    };
    if (method !== 'GET') {
      headers['Content-Type'] = 'application/json';
      headers['Idempotency-Key'] = options.idempotencyKey || token('idem');
    }
    const response = await window.fetch(`${root.dataset.restRoot}${path}`, {
      method,
      headers,
      credentials: 'same-origin',
      body: method === 'GET' ? undefined : JSON.stringify(options.body || {}),
    });
    let payload = null;
    try { payload = await response.json(); } catch (_error) { payload = null; }
    if (!response.ok) {
      const error = new Error(payload?.message || '요청을 처리하지 못했습니다.');
      error.status = Number(payload?.data?.status || response.status || 500);
      error.code = payload?.code || '';
      error.safeData = payload?.data || {};
      throw error;
    }
    if (!payload || typeof payload !== 'object' || !Object.prototype.hasOwnProperty.call(payload, 'data')) {
      const error = new Error('응답을 확인할 수 없습니다.');
      error.status = 503;
      throw error;
    }
    return payload;
  }

  function visibleItems() {
    const term = String(fields.search.value || '').trim().toLocaleLowerCase();
    return state.items.filter((item) => {
      if (item.roster) {
        if (fields.submissionStatus?.value && item.submissionStatus !== fields.submissionStatus.value) return false;
        const evaluationState = itemType(item) === 'candidate' ? 'not_evaluated' : item.state;
        if (fields.state.value && evaluationState !== fields.state.value) return false;
      }
      const value = `${item?.assignment?.title || ''} ${learnerLabels.searchText(item?.learner)}`.toLocaleLowerCase();
      return value.includes(term);
    });
  }

  function updateBatchButton() {
    const download = root.querySelector('[data-review-action="download-scores"]');
    if (download) {
      download.hidden = workflowStage !== 'assessment' || !(state.canAssess || state.canReview);
      download.disabled = download.hidden || contextsLoading || assignmentsUnavailable || !state.rosterReady
        || !currentContext() || !currentAssignment() || state.submitting || state.scoreDownloading || workflowBusy()
        || Boolean(state.batch && !state.batch.controller.snapshot().done);
    }
    if (elements.workflowActions) updateWorkflowBulkButtons();
    if (!elements.batchButton) return;
    elements.batchButton.hidden = workflowStage !== 'assessment' || !state.canAssess;
    elements.batchButton.disabled = elements.batchButton.hidden || state.submitting || !state.rosterReady || !currentContext()
      || !['open', 'closed'].includes(currentAssignment()?.state) || !bulkCandidateCount(state.items)
      || Boolean(state.batch && !state.batch.controller.snapshot().done) || Boolean(state.workflowPreparing || state.workflowJob && !state.workflowJob.controller.snapshot().done);
  }

  function resetBatch() {
    state.batch?.controller.stop();
    state.batch = null;
    state.batchConfirmation = null;
    if (elements.batchDialog?.open) elements.batchDialog.close();
    if (elements.batch) elements.batch.hidden = true;
    updateBatchButton();
  }

  function openScoreDownload() {
    const control = root.querySelector('[data-review-action="download-scores"]');
    if (!control || control.disabled || !canLeaveDetail()) return;
    const dialog = root.querySelector('[data-review-role="score-download-dialog"]');
    dialog.querySelector('[data-review-role="score-download-scope"]').textContent = `${currentContext().label} · ${currentAssignment().title}`;
    dialog.querySelector('[data-review-role="score-download-status"]').textContent = '';
    dialog.showModal();
  }

  async function downloadScores() {
    const dialog = root.querySelector('[data-review-role="score-download-dialog"]');
    if (!dialog?.open || state.scoreDownloading || workflowStage !== 'assessment' || !(state.canAssess || state.canReview)
      || !currentContext() || !currentAssignment() || state.submitting || workflowBusy()) return;
    const context = currentContext();
    const assignment = currentAssignment();
    const requestId = ++state.scoreDownloadRequest;
    const status = dialog.querySelector('[data-review-role="score-download-status"]');
    const mode = dialog.querySelector('[data-review-field="score-download-mode"]');
    const confirm = dialog.querySelector('[data-review-action="confirm-score-download"]');
    const labelMode = root.querySelector('[data-learner-label-mode]')?.value || 'display_name';
    const isCurrent = () => requestId === state.scoreDownloadRequest && dialog.open && currentContext() === context
      && currentAssignment() === assignment && !root.closest('[hidden]');
    state.scoreDownloading = true;
    confirm.disabled = true; mode.disabled = true;
    updateBatchButton();
    status.textContent = '배포 전체의 최신 점수를 확인하는 중입니다.';
    try {
      const result = await readScoreDownload({ context, assignment, request, allPages: window.OJAIWorkflow.allPages,
        onlyOfficial: mode.value === 'official', isCurrent,
        label: learner => window.OJAILearnerLabels?.label(learner, labelMode) || learner.display_name || '',
        onProgress: (done, total) => { status.textContent = `점수 확인 ${done} / ${total}명`; },
      });
      if (!isCurrent()) return;
      const csv = scoreDownloadCsv(result.rows);
      const url = window.URL.createObjectURL(new window.Blob([csv], { type: 'text/csv;charset=utf-8' }));
      const link = node('a');
      try {
        link.href = url; link.download = scoreDownloadFilename(context, assignment); link.hidden = true;
        document.body.appendChild(link); link.click();
      } finally {
        link.remove();
        window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
      }
      dialog.close();
      showNotice(`${context.label} · ${assignment.title} · 점수 ${result.rows.length}명 다운로드 · 제외 ${result.excluded}명`);
    } catch (error) {
      if (isCurrent()) status.textContent = problemMessage(error, '점수를 다운로드하지 못했습니다. 다시 시도해 주세요.');
    } finally {
      if (requestId === state.scoreDownloadRequest) {
        state.scoreDownloading = false;
        confirm.disabled = false; mode.disabled = false;
        updateBatchButton();
      }
    }
  }

  function renderBatch(batch) {
    if (state.batch !== batch || !elements.batch) return;
    const progress = batch.controller.snapshot();
    const counts = progress.counts;
    elements.batch.hidden = false;
    const status = progress.done ? '등록 완료' : progress.running ? '등록 중' : '등록 중단';
    elements.batchStatus.textContent = `${status} · 채점 대기 등록 ${counts.created}명 · 기존 작업 ${counts.existing}명 · 제외 ${counts.skipped}명 · 등록 실패 ${counts.failed}명${batch.error ? ` · ${batch.error}` : ''}`;
    elements.batchResume.hidden = progress.running || progress.done || batch.blocked;
    elements.batchStop.hidden = !progress.running;
    elements.batchStop.disabled = false;
    elements.batchDismiss.hidden = progress.running;
    elements.batchFailures.hidden = !progress.failures.length;
    const list = elements.batchFailures.querySelector('ul');
    list.replaceChildren();
    const reasons = {
      artifact_not_ready: '첨부파일 처리 확인 필요',
      submission_evaluation_source_stale: '제출 내용 변경',
      submission_evaluation_configuration_changed: 'AI 운영 설정 변경',
      submission_evaluation_not_routable: 'AI 연결 확인 필요',
      submission_evaluation_input_too_large: '제출 입력 크기 확인 필요',
    };
    progress.failures.forEach(item => list.appendChild(learnerNameNode('li', batch.names.get(item.submission_id), ` · ${reasons[item.reason] || '등록 실패, 개별 평가에서 확인 필요'}`)));
    updateBatchButton();
  }

  function openBatchDialog() {
    updateBatchButton();
    if (!elements.batchButton || elements.batchButton.disabled || !canLeaveDetail()) return;
    const assignment = currentAssignment();
    const context = currentContext();
    try { assignmentBatchCommand('batch-preflight', assignment, state.rosterCutoff); }
    catch (error) { showNotice(error.message, 'error'); return; }
    state.batchConfirmation = { assignment, context, cutoff: state.rosterCutoff };
    elements.batchScope.textContent = `${context.label} · ${assignment.title}`;
    const failedCount = bulkCandidateCount(state.items.filter(item => item.kind === 'evaluation'));
    elements.batchTargets.textContent = `미채점 제출 ${bulkCandidateCount(state.items) - failedCount}명 · 실패 재채점 ${failedCount}명`;
    elements.batchDialog.showModal();
  }

  async function runBatch(batch) {
    if (state.submitting || state.batch !== batch || !state.canAssess || batch.blocked || batch.controller.snapshot().running) return;
    batch.error = '';
    scorePoller.stop();
    try {
      await batch.controller.run();
    } catch (error) {
      batch.blocked = [401, 403, 404, 409, 422].includes(error?.status);
      batch.refreshAssignment = error?.status === 409;
      batch.error = error?.status === 409 ? '배포가 변경되었습니다. 새로고침해 주세요.'
        : problemMessage(error, '등록하지 못한 작업이 있습니다. 연결을 확인해 주세요.');
      if (error?.status === 403) state.canAssess = false;
    } finally {
      if (state.batch === batch) {
        if (batch.refreshAssignment) await loadAssignmentsForContext(batch.context, batch.assignment.id);
        if (state.batch !== batch) return;
        if (!hasDetailChanges()) await loadEvaluations(false, state.selectedId, state.selectedType || 'evaluation');
        renderBatch(batch);
        scorePoller.start();
      }
    }
  }

  function startBatch() {
    const confirmed = state.batchConfirmation;
    if (!confirmed || confirmed.assignment !== currentAssignment() || confirmed.context !== currentContext()
      || state.submitting || !state.canAssess || !canLeaveDetail()) return;
    elements.batchDialog.close();
    state.batchConfirmation = null;
    const batch = { ...confirmed, error: '', blocked: false, names: new Map(state.items.map(item => [item.submission?.id, item.learner])), controller: null };
    batch.controller = createAssignmentBatch({ ...confirmed, send: request, makeId: () => token('batch'), onProgress: () => renderBatch(batch) });
    state.batch = batch;
    runBatch(batch);
  }

  function priorityLabel(item, detail = null) {
    if (item?.kind === 'candidate') return '';
    const currentDetail = detail?.evaluation?.id === item?.id && detail?.selected_result?.id === item?.candidate?.id ? detail : null;
    if (item?.latest_run?.operation === 'manual_prepare' || (currentDetail && manualScore(currentDetail))) return scoreApproved({ evaluation: item }) ? '교사 채점 완료' : '교사 채점 대기';
    if (scoreApproved({ evaluation: item })) return '';
    if (item?.candidate?.safety_flagged) return '안전 확인';
    if (item?.candidate?.abstained) return '판단 보류';
    const count = currentDetail ? reviewAttentionItems(currentDetail).length : item?.priority?.review_needed_count || 0;
    if (count > 0) return `확인 필요 · 평가 항목 ${count}개`;
    return '';
  }

  function workflowNode(role) {
    return root.querySelector(`[data-review-role="workflow-${role}"]`);
  }

  function workflowBusy() {
    return state.workflowPreparing || Boolean(state.workflowJob && !state.workflowJob.controller.snapshot().done);
  }

  function workflowPermission(action) {
    if (action === 'release') return root.dataset.canPublish === '1';
    return ['note', 'approve-note'].includes(action) ? state.canManageStudentNotes : state.canReview;
  }

  const workflowDisabled = new Map();
  function updateWorkflowBulkButtons() {
    const record = root.querySelector('[data-report-record-link]');
    if (record) {
      const assignment = currentAssignment(), context = currentContext();
      record.hidden = workflowStage !== 'report' || !assignment || !context || assignmentsUnavailable || !window.OJAIWorkflow;
      if (!record.hidden) record.href = window.OJAIWorkflow.url('summary', {worksheet_id: assignment.worksheet_id,
        assignment_id: assignment.id, publication_id: assignment.publication_id, publication_hash: assignment.publication_hash,
        context_type: context.type, context_id: context.id, context_revision: context.revision, open_record: '1'});
    }
    root.querySelectorAll('[data-workflow-bulk]').forEach(control => {
      const action = control.dataset.workflowBulk;
      const stage = WORKFLOW_BULK[action].stage;
      control.hidden = !workflowPermission(action) || workflowStage !== stage;
      control.disabled = control.hidden || !currentAssignment() || assignmentsUnavailable || !currentContext()
        || state.submitting || workflowBusy() || Boolean(state.batch && !state.batch.controller.snapshot().done);
      control.title = !currentAssignment() ? '배포를 선택하세요.' : WORKFLOW_BULK[action].label;
    });
    const toolbar = root.querySelector('.ojp-bulk-approve');
    if (toolbar) {
      toolbar.hidden = ![...toolbar.querySelectorAll('[data-workflow-bulk]')].some(control => !control.hidden);
      const count = toolbar.querySelector('[data-review-role="bulk-count"]');
      const items = state.items || [];
      // Roster mode lists every learner once; filtered paging only knows the rows loaded so far.
      if (count) count.textContent = !currentAssignment() || !items.length ? ''
        : state.activeScope ? `선택한 배포 · ${currentContext().label} · ${currentAssignment().title}`
          : state.rosterReady ? `전체 ${rosterCounts(items).total}명` : `목록 ${items.length}건`;
    }
    const locked = workflowBusy();
    root.querySelectorAll('.oj-ai-submission-review__filters input,.oj-ai-submission-review__filters select').forEach(control => {
      if (locked) {
        if (!workflowDisabled.has(control)) workflowDisabled.set(control, control.disabled);
        control.disabled = true;
      } else if (workflowDisabled.has(control)) {
        control.disabled = workflowDisabled.get(control);
        workflowDisabled.delete(control);
      }
    });
    elements.detail.inert = locked;
  }

  async function readWorkflowTarget(action, target, context, noteSummaries = null) {
    const envelope = await request(`/submission-evaluations/${encodeURIComponent(target.id)}?${contextQuery(context)}`);
    const detail = envelope.data;
    if (detail?.evaluation?.id !== target.id) throw new Error('평가 응답을 확인할 수 없습니다.');
    if (action === 'approve-note' || ['release', 'print'].includes(action) && (target.noteId || noteSummaries)) {
      // The preview lists the deployment's notes once; the run re-reads each note by id for a fresh precondition.
      const summary = noteSummaries?.get(target.id);
      // A release only needs approved notes; printing shows every written note with its status.
      const wanted = action !== 'release' || target.noteId || summary?.latest_revision?.state === 'approved';
      const noteId = target.noteId || (wanted ? summary?.id : null) || null;
      const note = noteId ? await loadStudentNoteDetail(noteId, context) : null;
      return { detail, hasNote: Boolean(note), note };
    }
    const hasNote = action === 'note' && Boolean(await findStudentNoteSummary(context, target.assignmentId, target.id));
    return { detail, hasNote };
  }

  function updateWorkflowSelection() {
    const boxes = [...workflowNode('targets').querySelectorAll('input[type="checkbox"]')];
    boxes.forEach(box => { box.disabled = state.workflowPreparing; });
    workflowNode('student-work').disabled = state.workflowPreparing;
    const count = boxes.filter(box => box.checked).length;
    const all = workflowNode('select-all');
    all.checked = Boolean(boxes.length) && count === boxes.length;
    all.indeterminate = count > 0 && count < boxes.length;
    all.disabled = state.workflowPreparing || !boxes.length;
    const confirm = root.querySelector('[data-workflow-control="confirm"]');
    confirm.disabled = state.workflowPreparing || !count || !state.workflowPlan
      || (workflowAttested(state.workflowPlan.action) && !workflowNode('reviewed').checked);
    const kind = WORKFLOW_BULK[state.workflowPlan?.action] || {};
    confirm.textContent = kind.release ? `${count}명 공개` : kind.print ? `${count}명 출력`
      : kind.approval || kind.feedbackApproval || kind.noteApproval ? `${count}명 승인` : `${count}명 요청`;
  }

  function workflowAttested(action) {
    const kind = WORKFLOW_BULK[action] || {};
    return Boolean(kind.approval || kind.feedbackApproval || kind.noteApproval || kind.release);
  }

  function renderWorkflowTargets(plan, selected = null) {
    workflowNode('targets').replaceChildren();
    workflowNode('exclusions').replaceChildren();
    plan.targets.forEach((target, index) => {
      const label = node('label', 'oj-ai-submission-review__bulk-check');
      const checkbox = node('input'); checkbox.type = 'checkbox'; checkbox.checked = !selected || selected.has(target.id); checkbox.value = String(index);
      append(label, checkbox, learnerNameNode('span', target.learner, target.scoreLabel ? ` · ${target.scoreLabel}` : ''));
      workflowNode('targets').appendChild(label);
    });
    plan.excluded.forEach(item => workflowNode('exclusions').appendChild(learnerNameNode('li', item.learner, ` · ${item.reason}`)));
    workflowNode('preview-status').textContent = `대상 ${plan.targets.length}명 · 제외 ${plan.excluded.length}명`;
  }

  function refreshReleasePreview(plan, selected = null) {
    const scoreVisibility = workflowNode('score-visibility').value;
    const feedbackChoice = workflowNode('feedback-visibility').value;
    const noteChoice = Boolean(workflowNode('special-note')?.checked);
    plan.targets = [];
    plan.excluded = [...plan.baseExcluded];
    let scoreOnly = 0;
    let withNotes = 0;
    for (const { target, detail, note } of plan.releaseCandidates) {
      // D-016 "auto": approved feedback is released with the score; otherwise only the score is released.
      const withFeedback = feedbackChoice === 'shown' || feedbackChoice === 'auto' && latestFeedback(detail)?.state === 'approved';
      // D-017: "특기사항도 공개" adds only approved notes for the current score; others are released without a note.
      const noteRevisionId = noteChoice ? releasableNoteRevisionId(detail, note) : null;
      const options = { scoreVisibility, feedbackVisibility: withFeedback ? 'shown' : 'hidden', specialNote: Boolean(noteRevisionId) };
      const reason = workflowBulkReason('release', detail, false, options);
      if (reason) plan.excluded.push({ ...target, reason });
      else {
        if (feedbackChoice === 'auto' && !withFeedback) scoreOnly += 1;
        if (noteRevisionId) withNotes += 1;
        plan.targets.push({ ...target, releaseOptions: options, noteId: noteRevisionId ? note.note.id : undefined,
          scoreLabel: `${officialTotalLabel([officialReview(detail).official_score])}${feedbackChoice === 'auto' ? withFeedback ? ' · 피드백 포함' : ' · 점수만(피드백 미승인)' : ''}${noteChoice ? noteRevisionId ? ' · 특기사항 포함' : ' · 특기사항 미포함(미승인)' : ''}`,
          body: workflowBulkCommand('release', detail, target.commandId, options, note) });
      }
    }
    workflowNode('reviewed').checked = false;
    renderWorkflowTargets(plan, selected);
    if (feedbackChoice === 'auto') {
      workflowNode('preview-status').textContent += ` · 피드백 포함 ${plan.targets.length - scoreOnly}명 · 점수만 ${scoreOnly}명`;
    }
    if (noteChoice) workflowNode('preview-status').textContent += ` · 특기사항 포함 ${withNotes}명`;
    updateWorkflowSelection();
  }

  async function openWorkflowBulk(action) {
    if (!WORKFLOW_BULK[action] || !workflowPermission(action) || workflowBusy() || state.submitting
      || !currentAssignment() || !currentContext() || state.batch && !state.batch.controller.snapshot().done) return;
    if (hasDetailChanges()) { showNotice('변경한 점수 또는 보고서를 먼저 저장해 주세요.', 'error'); return; }
    const assignment = currentAssignment();
    const context = currentContext();
    const plan = { action, assignment, context, targets: [], excluded: [], releaseCandidates: [] };
    const requestId = ++state.workflowRequest;
    state.workflowPlan = plan;
    state.workflowPreparing = true;
    workflowNode('title').textContent = WORKFLOW_BULK[action].label;
    workflowNode('scope').textContent = `${context.label} · ${assignment.title} · 배포 전체 (검색·상태 필터와 무관)`;
    workflowNode('policy').textContent = action === 'release'
      ? '점수 승인된 미공개 결과만 공개합니다. 기존 공개·회수 이력은 제외합니다. 피드백은 승인된 학생에게만 함께 공개되고, 승인되지 않은 학생은 점수만 공개됩니다. 특기사항은 "특기사항도 공개"를 켠 경우에만 승인된 학생에게 함께 공개됩니다.' : action === 'score'
      ? '저장된 교사 점수가 있으면 교사 점수로, 없으면 AI 점수로 승인합니다. 미채점 항목·반려·판단 보류·개별 확인 대상·기존 승인 점수·변경된 제출은 제외하며 학생에게 공개하지 않습니다.' : action === 'teacher'
      ? '저장된 교사 점수만 확정합니다. 미채점 항목·기존 확정 점수·변경된 제출은 제외하며 학생에게 공개하지 않습니다.'
      : action === 'accept'
      ? '기존 확정 점수·반려·판단 보류·개별 확인 대상 제외. 점수만 확정하며 학생에게 공개하지 않습니다.'
      : action === 'approve-feedback'
      ? '점수 승인된 학생의 AI 초안·교사 초안 피드백(피드백·잘한 점·다음에 해볼 것·종합 의견)을 승인합니다. 점수 미승인·피드백 없음·이미 승인·생성 중은 제외하며 학생에게 공개하지 않습니다. 승인 후 내용을 고치려면 승인을 회수해야 하고, 다시 승인해야 합니다.'
      : action === 'approve-note'
      ? '점수 승인된 학생의 교사 초안·AI 초안 특기사항을 승인합니다. AI 초안은 내용을 바꾸지 않고 교사 초안으로 저장한 뒤 승인합니다. 특기사항 없음·이미 승인·생성 중·기각·점수 변경으로 다시 작성이 필요한 학생은 제외합니다. 점수·피드백 승인과 공개 상태는 바뀌지 않고 학생에게 공개하지 않으며, 학교생활기록부 최종 입력을 대신하지 않습니다.'
      : action === 'print'
      ? '선택한 학생마다 한 장씩 점수·평가 기준·피드백·잘한 점·다음에 해볼 것·종합 의견을 출력합니다. 교사용 출력에는 공개 전 내용도 들어가며 아래쪽에 승인·공개 상태를 표시합니다.'
      : '점수 확정·초안 없는 학생 대상. 기존 초안·승인 기록·생성 중인 작업 제외. 생성 후 개별 검토가 필요하며 자동 승인·공개하지 않습니다.';
    workflowNode('attestation').hidden = !workflowAttested(action);
    workflowNode('attestation').querySelector('span').textContent = action === 'release'
      ? '선택한 학생과 점수·피드백 공개 범위를 확인했습니다.' : action === 'approve-note'
      ? '선택한 학생 특기사항의 관찰 근거·명사형 문체·기재 제한 사항을 검토했습니다.' : action === 'approve-feedback'
      ? '선택한 학생의 피드백 내용을 검토했습니다.' : action === 'teacher'
      ? '선택한 학생의 저장 점수와 채점 근거를 검토했습니다.' : action === 'score'
      ? '선택한 학생의 점수와 채점 근거를 검토했습니다.' : '선택한 학생의 AI 점수와 채점 근거를 검토했습니다.';
    workflowNode('reviewed').checked = false;
    workflowNode('release-options').hidden = action !== 'release';
    workflowNode('print-options').hidden = action !== 'print';
    workflowNode('student-work').checked = false;
    workflowNode('score-visibility').value = 'total_and_criteria';
    workflowNode('feedback-visibility').value = 'auto';
    if (workflowNode('special-note')) workflowNode('special-note').checked = false;
    workflowNode('release-options').disabled = true;
    workflowNode('targets').replaceChildren();
    workflowNode('exclusions').replaceChildren();
    workflowNode('preview-status').textContent = '대상을 확인하는 중입니다.';
    updateWorkflowSelection();
    updateBatchButton();
    elements.workflowDialog.showModal();
    try {
      const scope = contextQuery(context, { assignment_id: assignment.id });
      const roster = await request(`/submission-evaluation-roster?${scope}`);
      const evaluations = await window.OJAIWorkflow.allPages(request, `/submission-evaluations?${scope}&limit=100`);
      if (!Array.isArray(roster?.data?.items)) throw new Error('학생 명단을 확인할 수 없습니다.');
      const items = buildRosterItems(roster.data.items, evaluations, [], assignment);
      const noteSummaries = action === 'approve-note' || ['release', 'print'].includes(action) && state.canManageStudentNotes
        ? new Map((await window.OJAIWorkflow.allPages(request, `/student-notes?${contextQuery(context, { assignment_id: assignment.id, limit: '50' })}`))
          .filter(item => item?.evaluation?.id).map(item => [item.evaluation.id, item]))
        : null;
      for (const item of items) {
        if (requestId !== state.workflowRequest || !elements.workflowDialog.open) return;
        const target = { id: item.id, learner: item.learner, assignmentId: assignment.id, revisionId: item.submission?.source_revision_id };
        let reason = item.kind !== 'evaluation' ? '평가 결과 없음'
          : !item.roster.assigned || item.submissionStatus !== 'submitted' ? '공식 제출 대상 아님'
            : !['submitted', 'auto_submitted', 'proxy_submitted', 'locked'].includes(item.roster.status) ? '재제출 작성 중' : '';
        if (action === 'release' && item.kind !== 'evaluation' && item.roster.non_submission_grade?.status === 'confirmed') {
          reason = '미제출 학생 확정 점수 · 공개할 제출 평가 없음';
        }
        if (!reason) {
          try {
            const { detail, hasNote, note } = await readWorkflowTarget(action, target, context, noteSummaries);
            if (detail.evaluation.assignment?.id !== assignment.id || detail.evaluation.submission?.source_revision_id !== target.revisionId
              || action === 'print' && (detail.evaluation.learner?.user_id !== target.learner?.user_id || detail.evaluation.submission?.id !== item.submission?.id)
              || action === 'release' && (detail.evaluation.context?.type !== context.type || detail.evaluation.context?.id !== context.id || detail.evaluation.context?.revision !== context.revision)) reason = '제출 또는 배포 변경';
            else if (action === 'release') {
              target.commandId = token('bulk-release');
              plan.releaseCandidates.push({ target, detail, note });
            } else reason = workflowBulkReason(action, detail, hasNote, null, note);
            if (!reason && WORKFLOW_BULK[action].print) {
              target.detail = detail;
              if (noteSummaries) target.note = note || null;
              target.scoreLabel = reportSheetModel(detail).score;
            } else if (!reason && action !== 'release') {
              target.body = workflowBulkCommand(action, detail, token(`bulk-${action}`), null, note);
              if (action === 'approve-note') {
                target.noteId = note.note.id;
                target.approveCommandId = token('bulk-approve-note');
                target.scoreLabel = STUDENT_NOTE_LABELS[studentNoteLatestRevision(note).state] || '';
              }
              if (action === 'approve-feedback') {
                target.approveCommandId = token('bulk-approve-feedback');
                target.scoreLabel = FEEDBACK_LABELS[latestFeedback(detail).state] || '';
              }
              const mode = action === 'score' ? scoreBulkMode(detail) : action;
              if (mode === 'teacher') target.scoreLabel = officialTotalLabel(savedTeacherBulkItems(detail).map(item => item.official_points));
            }
          } catch (error) {
            if (![404, 409, 422].includes(error?.status)) throw error;
            reason = '평가 조회 불가 · 개별 확인 필요';
          }
        }
        if (reason) plan.excluded.push({ ...target, reason });
        else if (action !== 'release') plan.targets.push(target);
        workflowNode('preview-status').textContent = `${plan.targets.length + plan.excluded.length + plan.releaseCandidates.length} / ${items.length}명 확인 중`;
      }
      if (requestId !== state.workflowRequest || !elements.workflowDialog.open) return;
      if (action === 'release') {
        plan.baseExcluded = [...plan.excluded];
        refreshReleasePreview(plan);
      } else renderWorkflowTargets(plan);
    } catch (error) {
      if (requestId !== state.workflowRequest) return;
      state.workflowPlan = null;
      workflowNode('preview-status').textContent = problemMessage(error, '대상을 확인하지 못했습니다. 다시 시도해 주세요.');
    } finally {
      if (requestId === state.workflowRequest) {
        state.workflowPreparing = false;
        workflowNode('release-options').disabled = false;
        updateWorkflowSelection();
        updateBatchButton();
      }
    }
  }

  function renderWorkflowProgress(job) {
    if (state.workflowJob !== job) return;
    const progress = job.controller.snapshot();
    elements.workflowProgress.hidden = false;
    const count = status => progress.results.filter(item => item.status === status).length;
    workflowNode('progress-status').textContent = `${WORKFLOW_BULK[job.action].label} · ${progress.done ? '처리 완료' : progress.running ? '처리 중' : '중지됨'} · ${progress.results.length}/${progress.total}명 · ${job.action === 'release' ? '공개' : WORKFLOW_BULK[job.action].approval || WORKFLOW_BULK[job.action].feedbackApproval || WORKFLOW_BULK[job.action].noteApproval ? '승인' : '요청 등록'} ${count('succeeded')}명 · 제외 ${count('skipped')}명 · 실패 ${count('failed')}명${job.error ? ` · ${job.error}` : ''}`;
    workflowNode('results').replaceChildren(...progress.results.map(item => learnerNameNode('li', item.learner, ` · ${item.reason}`)));
    root.querySelector('[data-workflow-control="resume"]').hidden = progress.running || progress.done || job.blocked;
    root.querySelector('[data-workflow-control="stop"]').hidden = !progress.running;
    root.querySelector('[data-workflow-control="stop"]').disabled = false;
    root.querySelector('[data-workflow-control="dismiss"]').hidden = progress.running;
    updateBatchButton();
  }

  async function runWorkflowJob(job) {
    if (state.workflowJob !== job || state.submitting || !workflowPermission(job.action) || job.blocked) return;
    state.submitting = true;
    job.error = '';
    scorePoller.stop();
    state.draftPollToken += 1;
    state.pollingOperation = null;
    try { await job.controller.run(); }
    catch (error) {
      job.blocked = [401, 403].includes(error?.status);
      job.error = problemMessage(error, '연결을 확인한 뒤 이어서 처리해 주세요.');
      if (error?.status === 403) {
        if (job.action === 'release') root.dataset.canPublish = '0';
        else if (['note', 'approve-note'].includes(job.action)) revokeStudentNotePermission(); else revokeReviewPermission();
      }
    } finally {
      state.submitting = false;
      if (state.workflowJob === job) {
        await loadEvaluations(false, state.selectedId, state.selectedType || 'evaluation');
        renderWorkflowProgress(job);
        scorePoller.start();
      }
    }
  }

  function reportSheetSection(title, values) {
    const section = node('section', 'ojp-report-sheet__section');
    section.appendChild(node('h3', '', title));
    const list = (Array.isArray(values) ? values : [values]).map(value => String(value || '').trim()).filter(Boolean);
    if (!list.length) section.appendChild(node('p', 'ojp-report-sheet__empty', '작성하지 않음'));
    else if (list.length === 1) section.appendChild(node('p', '', list[0]));
    else {
      const items = node('ul');
      list.forEach(value => items.appendChild(node('li', '', value)));
      section.appendChild(items);
    }
    return section;
  }

  function reportSheet(plan, target) {
    const model = reportSheetModel(target.detail, target.note);
    const sheet = node('article', 'ojp-report-sheet');
    const head = node('header', 'ojp-report-sheet__head');
    const titles = node('div');
    append(titles, node('p', 'ojp-report-sheet__meta', `AI 평가 · ${plan.context.label || ''}`), node('h2', '', plan.assignment.title || '활동지 평가'));
    append(head, titles, learnerNameNode('div', target.learner));
    head.lastChild.className = 'ojp-report-sheet__student';
    const score = node('div', 'ojp-report-sheet__score');
    append(score, node('span', '', '점수'), node('strong', '', model.score));
    append(sheet, head, score);
    if (model.rows.length) {
      const table = node('table');
      const headRow = node('tr');
      ['평가 기준', '수준', '점수'].forEach(label => headRow.appendChild(node('th', '', label)));
      const body = node('tbody');
      model.rows.forEach(row => {
        const tr = node('tr');
        [row.label, row.level, row.points].forEach(value => tr.appendChild(node('td', '', value)));
        body.appendChild(tr);
      });
      append(table, append(node('thead'), headRow), body);
      sheet.appendChild(table);
    }
    append(sheet, reportSheetSection('피드백', model.feedback), reportSheetSection('잘한 점', model.strengths),
      reportSheetSection('다음에 해볼 것', model.nextSteps), reportSheetSection('종합 의견', model.overall));
    if (model.specialNote !== null) sheet.appendChild(reportSheetSection('특기사항', model.specialNote));
    const foot = node('footer', 'ojp-report-sheet__foot');
    let today = '';
    try { today = new Intl.DateTimeFormat('en-CA', { timeZone: TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date()); }
    catch (_error) { today = new Date().toISOString().slice(0, 10); }
    append(foot, node('span', '', `작성일 ${today}`), node('span', '', model.status));
    sheet.appendChild(foot);
    return sheet;
  }

  // Older platforms have no OJP.printReports; print the same sheets from a separate window instead.
  const REPORT_PRINT_FALLBACK_CSS = '@page{size:A4;margin:14mm}body{margin:0;font:14px/1.6 system-ui,"Malgun Gothic",sans-serif;color:black;background:white}'
    + '.ojp-report-sheet{break-after:page;page-break-after:always;break-inside:avoid-page}.ojp-report-sheet:last-child{break-after:auto;page-break-after:auto}'
    + '.ojp-report-sheet__head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;padding-bottom:10px;border-bottom:2px solid black}'
    + '.ojp-report-sheet__head h2{margin:0;font-size:20px}.ojp-report-sheet__meta{margin:0;color:dimgray;font-size:12px}.ojp-report-sheet__student{font-weight:700;font-size:17px}'
    + '.ojp-report-sheet__score{display:flex;align-items:baseline;gap:8px;margin:14px 0 8px}.ojp-report-sheet__score strong{font-size:28px}'
    + '.ojp-report-sheet table{width:100%;border-collapse:collapse;margin:8px 0}.ojp-report-sheet th,.ojp-report-sheet td{padding:6px 8px;border:1px solid gray;text-align:start;vertical-align:top}'
    + '.ojp-report-sheet thead th{background:gainsboro}.ojp-report-sheet__section{margin-top:14px}.ojp-report-sheet__section h3{margin:0 0 4px;font-size:15px}'
    + '.ojp-report-sheet__section p,.ojp-report-sheet__section ul{margin:0;white-space:pre-wrap}.ojp-report-sheet__empty{color:dimgray}'
    + '.ojp-report-sheet__foot{display:flex;justify-content:space-between;gap:12px;margin-top:20px;padding-top:8px;border-top:1px solid gray;color:dimgray;font-size:12px}'
    + '.ojp-report-sheet--student-work{break-inside:auto;page-break-inside:auto;height:auto;max-height:none;overflow:visible}'
    + '.ojp-report-sheet--student-work .ojp-report-sheet__section{break-inside:auto;page-break-inside:auto}'
    + '.ojp-report-sheet__student-text{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;tab-size:4;margin:0;max-height:none;overflow:visible}';

  // Only the frozen student-answer containers are read, never surrounding worksheet/reference content.
  function studentWorkText(value) {
    if (value.nodeType === 3) return value.nodeValue;
    if (value.nodeType !== 1 || ['SCRIPT', 'STYLE', 'TEMPLATE', 'IFRAME', 'OBJECT', 'IMG', 'AUDIO', 'VIDEO'].includes(value.tagName)
      || value.classList.contains('attachments')) return '';
    if (value.tagName === 'BR') return '\n';
    if (value.tagName === 'TR') return [...value.children].filter(cell => ['TD', 'TH'].includes(cell.tagName))
      .map(studentWorkText).join('\t');
    const children = [...value.childNodes];
    return children.map((child, index) => studentWorkText(child) + (index < children.length - 1 && child.nodeType === 1
      && ['P', 'DIV', 'LI', 'PRE', 'BLOCKQUOTE', 'TR', 'THEAD', 'TBODY', 'TFOOT'].includes(child.tagName) ? '\n' : '')).join('');
  }

  function assertStudentWorkSnapshot(plan, target, detail) {
    const evaluation = detail?.evaluation;
    const revision = detail?.source?.submission_revision;
    const publication = detail?.source?.worksheet_publication;
    const expected = target.detail.source;
    if (evaluation?.id !== target.id || evaluation.assignment?.id !== plan.assignment.id || evaluation.learner?.user_id !== target.learner?.user_id
      || evaluation.submission?.id !== target.detail.evaluation.submission?.id || evaluation.submission?.is_source_current !== true
      || evaluation.submission?.source_revision_id !== target.revisionId
      || evaluation.context?.type !== plan.context.type || evaluation.context?.id !== plan.context.id
      || evaluation.context?.revision !== plan.context.revision || revision?.id !== target.revisionId || revision.is_official !== true
      || !revision.content_hash || revision.content_hash !== expected?.submission_revision?.content_hash
      || !publication?.id || publication.id !== expected?.worksheet_publication?.id
      || !publication.content_hash || publication.content_hash !== expected?.worksheet_publication?.content_hash) {
      throw new Error('학생·배포 또는 공식 제출본이 변경되었습니다. 새로고침 후 다시 확인해 주세요.');
    }
  }

  async function readStudentWork(plan, target) {
    assertStudentWorkSnapshot(plan, target, target.detail);
    const evaluation = target.detail.evaluation;
    const envelope = await request(`/submission-revisions/${encodeURIComponent(target.revisionId)}/view?${contextQuery(plan.context)}`);
    const view = envelope.data?.submission_view;
    if (view?.revision_id !== target.revisionId || view?.submission_id !== evaluation.submission.id || typeof view?.html !== 'string') {
      throw new Error('학생 공식 제출본을 확인하지 못했습니다. 새로고침 후 다시 시도해 주세요.');
    }
    // Parse in the template's inert owner document; never adopt original nodes into the live page.
    const template = document.createElement('template');
    const range = template.content.ownerDocument.createRange();
    range.selectNodeContents(template.content);
    template.content.appendChild(range.createContextualFragment(view.html));
    const sections = [...template.content.querySelectorAll('main .response')].map(response => {
      const answer = [...response.children].find(child => child.classList.contains('answer'));
      const label = [...response.children].find(child => child.tagName === 'H4');
      if (!answer) throw new Error('학생 작성 내용 형식을 확인하지 못했습니다.');
      const text = studentWorkText(answer);
      const media = answer.querySelector('.attachments, img, audio, video, .drawing-answer');
      return { label: label?.textContent || '작성 내용', text: text.trim() ? text + (media ? '\n첨부 파일·이미지·그림은 텍스트 부록에 포함하지 않습니다.' : '') : media
        ? '첨부 파일·이미지·그림은 텍스트 부록에 포함하지 않습니다.' : '미작성' };
    });
    if (!template.content.querySelector('main')) throw new Error('학생 공식 제출 문서를 확인하지 못했습니다.');
    return { student: learnerLabels.label(target.learner), activity: plan.assignment.title || '활동지 평가', sections };
  }

  function studentWorkSheet(options) {
    if (typeof window.OJP?.reportStudentWork === 'function') return window.OJP.reportStudentWork(options);
    const sheet = node('article', 'ojp-report-sheet ojp-report-sheet--student-work');
    // Inline pagination also supports cores that have printReports but not the appendix helper/styles.
    Object.assign(sheet.style, { breakInside: 'auto', pageBreakInside: 'auto', height: 'auto', maxHeight: 'none', overflow: 'visible' });
    const head = node('header', 'ojp-report-sheet__head');
    append(head, append(node('div'), node('p', 'ojp-report-sheet__meta', options.activity), node('h2', '', '학생 작성 내용')),
      node('div', 'ojp-report-sheet__student', options.student));
    sheet.appendChild(head);
    options.sections.forEach(entry => {
      const section = node('section', 'ojp-report-sheet__section');
      Object.assign(section.style, { breakInside: 'auto', pageBreakInside: 'auto' });
      const text = node('pre', 'ojp-report-sheet__student-text', entry.text);
      Object.assign(text.style, { whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', font: 'inherit', breakInside: 'auto', pageBreakInside: 'auto', maxHeight: 'none', overflow: 'visible' });
      append(section, node('h3', '', entry.label), text);
      sheet.appendChild(section);
    });
    if (!options.sections.length) sheet.appendChild(node('p', 'ojp-report-sheet__empty', '저장된 학생 작성 내용이 없습니다.'));
    return sheet;
  }

  function printReportSheets(plan, targets, originals = null, reservedPopup = null) {
    const sheets = targets.filter(target => target.detail).flatMap(target => {
      const sheet = reportSheet(plan, target);
      return originals ? [sheet, studentWorkSheet(originals.get(target.id))] : [sheet];
    });
    if (!sheets.length) { showNotice('출력할 학생 보고서가 없습니다.', 'error'); return; }
    const title = `${plan.assignment.title || '활동지 평가'} 학생별 보고서`;
    if (typeof window.OJP?.printReports === 'function') {
      window.OJP.printReports(sheets, { title });
      return;
    }
    const popup = reservedPopup || window.open('', '_blank');
    if (!popup) { showNotice('출력 창을 열지 못했습니다. 팝업 차단을 해제한 뒤 다시 시도해 주세요.', 'error'); return; }
    const doc = popup.document;
    doc.open();
    doc.write('<!doctype html><html lang="ko"><head><meta charset="utf-8"><title></title><style></style></head><body></body></html>');
    doc.close();
    doc.title = title;
    doc.querySelector('style').textContent = REPORT_PRINT_FALLBACK_CSS;
    sheets.forEach(sheet => doc.body.appendChild(doc.importNode(sheet, true)));
    popup.focus();
    popup.print();
  }

  async function printWithStudentWork(plan, targets) {
    const requestId = ++state.workflowRequest;
    // Reserve the old-core window in the click gesture, before awaiting authorized originals.
    const popup = typeof window.OJP?.printReports === 'function' ? null : window.open('', '_blank');
    if (typeof window.OJP?.printReports !== 'function' && !popup) {
      showNotice('출력 창을 열지 못했습니다. 팝업 차단을 해제한 뒤 다시 시도해 주세요.', 'error'); return;
    }
    state.workflowPreparing = true;
    updateWorkflowSelection();
    updateBatchButton();
    const current = () => requestId === state.workflowRequest && state.workflowPlan === plan && elements.workflowDialog.open
      && plan.assignment === currentAssignment() && plan.context === currentContext();
    try {
      const originals = new Map();
      for (const target of targets) {
        workflowNode('preview-status').textContent = `학생 작성 내용 확인 중 · ${originals.size}/${targets.length}명`;
        const original = await readStudentWork(plan, target);
        if (!current()) { popup?.close(); return; }
        originals.set(target.id, original);
      }
      // Recheck after all originals load so a newer attempt cannot be paired with an old report preview.
      for (const target of targets) {
        const fresh = await request(`/submission-evaluations/${encodeURIComponent(target.id)}?${contextQuery(plan.context)}`);
        if (!current()) { popup?.close(); return; }
        assertStudentWorkSnapshot(plan, target, fresh.data);
      }
      printReportSheets(plan, targets, originals, popup);
      elements.workflowDialog.close();
    } catch (error) {
      popup?.close();
      if (current()) workflowNode('preview-status').textContent = problemMessage(error, '학생 작성 내용을 불러오지 못했습니다. 출력하지 않았습니다.');
    } finally {
      if (requestId === state.workflowRequest) {
        state.workflowPreparing = false;
        updateWorkflowSelection();
        updateBatchButton();
      }
    }
  }

  function startWorkflowJob() {
    const plan = state.workflowPlan;
    if (!plan || state.workflowPreparing || state.submitting || workflowBusy() || !workflowPermission(plan.action)
      || plan.assignment !== currentAssignment() || plan.context !== currentContext() || hasDetailChanges()
      || workflowAttested(plan.action) && !workflowNode('reviewed').checked) return;
    const targets = [...workflowNode('targets').querySelectorAll('input:checked')].map(box => plan.targets[Number(box.value)]).filter(Boolean);
    if (!targets.length) return;
    if (WORKFLOW_BULK[plan.action].print) {
      if (workflowNode('student-work').checked) { printWithStudentWork(plan, targets); return; }
      elements.workflowDialog.close();
      state.workflowPlan = null;
      printReportSheets(plan, targets);
      return;
    }
    const job = { ...plan, targets, error: '', blocked: false, controller: null };
    job.controller = createWorkflowBulk({ action: job.action, targets, context: job.context, send: request,
      read: target => readWorkflowTarget(job.action, target, job.context), onProgress: () => renderWorkflowProgress(job) });
    state.workflowJob = job;
    elements.workflowDialog.close();
    runWorkflowJob(job);
  }

  function itemType(item) {
    return ['candidate', 'roster'].includes(item?.kind) ? item.kind : 'evaluation';
  }

  function itemTimestamp(item) {
    return String(item?.submission?.submitted_at_utc || item?.updated_at_utc || '');
  }

  function mergeSubmissionItems(existing, evaluations, candidates) {
    const combined = [
      ...existing,
      ...evaluations.map((item) => ({ ...item, kind: 'evaluation' })),
      ...candidates.map((item) => ({ ...item, kind: 'candidate' })),
    ];
    const evaluatedSources = new Set(combined
      .filter((item) => itemType(item) === 'evaluation')
      .map((item) => `${item.submission?.id || ''}:${item.submission?.source_revision_id || ''}`));
    const seen = new Set();
    return combined
      .filter((item) => {
        const type = itemType(item);
        if (
          type === 'candidate'
          && evaluatedSources.has(`${item.submission?.id || ''}:${item.submission?.official_revision_id || ''}`)
        ) {
          return false;
        }
        const key = `${type}:${item.id || ''}`;
        if (!item.id || seen.has(key)) return false;
        seen.add(key);
        return true;
      })
      .sort((left, right) => {
        const time = itemTimestamp(right).localeCompare(itemTimestamp(left));
        return time || String(left.id).localeCompare(String(right.id));
      });
  }

  function renderList() {
    preserveScrollPosition(elements.list.parentElement, renderListEntries);
    root.querySelector('[data-native-document-bulk]')?.nativeDocumentRefresh?.();
  }

  function renderListEntries() {
    elements.list.replaceChildren();
    if (state.worksheetChoices.length) {
      const term = String(fields.search.value || '').trim().toLocaleLowerCase();
      for (const choice of state.worksheetChoices.filter(item => `${item.title} ${item.groups.join(' ')}`.toLocaleLowerCase().includes(term))) {
        const target = new URL(window.OJAIWorkflow.url(workflowStage, { worksheet_id:choice.id }), location.href);
        for (const key of ['assignment_id','publication_id','publication_hash','context_type','context_id','context_revision']) target.searchParams.delete(key);
      const link = node('a', 'oj-ai-submission-review__list-item ojp-navigation-item');
        link.dataset.assessmentEntry = choice.id; link.href = target.href;
        append(link, node('strong', '', choice.title), node('span', 'oj-ai-submission-review__assignment', choice.groups.join(' · ')));
        elements.list.append(link);
      }
      return;
    }
    const items = visibleItems();
    if (!items.length) {
      elements.list.appendChild(node('div', 'oj-ai-submission-review__empty', state.items.length ? '검색 결과가 없습니다.' : '평가할 제출이 없습니다.'));
      return;
    }
    items.forEach((item) => {
      const type = itemType(item);
      const entry = button('', 'select', 'oj-ai-submission-review__list-item');
      entry.dataset.itemId = item.id;
      entry.dataset.itemType = type;
      if (type === 'evaluation') entry.dataset.evaluationId = item.id;
      if (type === 'candidate') entry.dataset.submissionId = item.id;
      entry.setAttribute('aria-current', item.id === state.selectedId && type === state.selectedType ? 'true' : 'false');
      const title = node('div', 'oj-ai-submission-review__list-title');
      append(title, learnerNameNode('strong', item.learner), item.roster
        ? badge(item.submissionLabel, item.submissionStatus === 'submitted' ? 'success' : item.submissionStatus === 'not_submitted' ? 'attention' : 'neutral')
        : badge(labelFor(STATE_LABELS, item.state), toneForState(item.state)));
      const displayed = type === 'evaluation' ? evaluationListScore(item) : null;
      const score = type === 'candidate'
        ? '채점 전'
        : type === 'roster' ? (item.roster.non_submission_grade?.status === 'confirmed' ? scoreLabel(item.roster.non_submission_grade.score, item.roster.non_submission_grade.maximum_score)
          : item.roster.grading?.allowed ? '교사 채점 가능' : item.submissionStatus === 'submitted' ? '평가 가능 상태 확인 필요' : '채점 대상 아님') : displayed
          ? scoreLabel(displayed.score, displayed.maximum)
          : item.latest_run?.operation === 'manual_prepare' ? '채점 전' : '결과 대기';
      const meta = node('div', 'oj-ai-submission-review__list-meta');
      const scoreNode = node('span', '', score);
      if (displayed) { scoreNode.title = displayed.source; scoreNode.setAttribute('aria-label', `${displayed.source}: ${score}`); }
      append(meta, scoreNode, node('span', '', dateLabel(item.submission?.submitted_at_utc)));
      const attention = priorityLabel(item, state.detail);
      append(entry, title, node('span', 'oj-ai-submission-review__assignment', [item.scopeContext?.label, item.assignment?.title || '활동지'].filter(Boolean).join(' · ')), meta);
      if (item.roster && type === 'evaluation') entry.appendChild(badge(labelFor(STATE_LABELS, item.state), toneForState(item.state)));
      if (type === 'roster' && item.roster.non_submission_grade?.status === 'confirmed') entry.appendChild(badge('교사 확정', 'success'));
      if (item.roster?.current_member === false) entry.appendChild(node('span', 'oj-ai-submission-review__assignment', '현재 그룹·수업 명단에서 제외됨'));
      else if (item.roster?.current_member === null) entry.appendChild(node('span', 'oj-ai-submission-review__assignment', '현재 명단 확인 불가'));
      if (attention) entry.appendChild(node('span', 'oj-ai-submission-review__priority', attention));
      elements.list.appendChild(entry);
    });
  }

  function renderEmptyDetail(title, message) {
    const empty = node('div', 'oj-ai-submission-review__empty');
    append(empty, node('strong', '', title), node('span', '', message));
    replaceDetail(empty);
  }

  function selectRosterItem(item) {
    activateItem(item);
    scorePoller.stop();
    ++state.detailRequest;
    ++state.draftPollToken;
    state.selectedId = item.id;
    state.selectedType = 'roster';
    state.detail = null;
    state.candidateDetail = null;
    if (workflowStage !== 'assessment' && window.OJAINativeDocuments) {
      mountNativeDocuments(item);
      renderList();
      return;
    }
    if (workflowStage === 'assessment' && item.submissionStatus === 'not_submitted' && item.roster.grading) {
      renderNonSubmissionGrade(item);
      renderList();
      return;
    }
    const messages = {
      not_submitted: item.roster.status === 'draft' ? '답안을 작성 중이며 아직 제출하지 않았습니다.' : '아직 제출한 답안이 없습니다.',
      not_assigned: item.roster.target_state === 'revoked' ? '선택한 배포의 대상에서 해제되었습니다.' : '선택한 배포에 포함되지 않은 학생입니다.',
      submitted: '제출 기록은 있으나 현재 평가 가능한 항목이 없습니다. 배포 및 제출 상태를 확인해 주세요.',
    };
    renderEmptyDetail('', messages[item.submissionStatus]);
    learnerLabels.bind(elements.detail.querySelector('strong'), item.learner, ` · ${item.submissionLabel}`);
    renderList();
  }

  function renderNonSubmissionGrade(item) {
    const grade = item.roster.non_submission_grade;
    const confirmed = grade?.status === 'confirmed';
    const editable = state.canReview && item.roster.grading.allowed;
    const fragment = document.createDocumentFragment();
    const header = node('header', 'oj-ai-submission-review__detail-header');
    const identity = node('div');
    append(identity, node('h2', '', item.assignment.title), learnerNameNode('p', item.learner));
    append(header, identity, badge(item.submissionLabel, 'attention'));
    append(fragment, header);
    const history = answerHistoryPanel(item.submission?.id, item.roster.grading.bindings);
    append(fragment, history);
    if (editable) append(fragment, exceptionPolicySettings(item));
    const form = node('form', 'oj-ai-submission-review__missing-grade');
    form.dataset.targetGrade = item.id;
    const heading = node('h3', '', confirmed ? '점수 승인 완료' : '미제출 학생 채점');
    append(form, heading);
    if (confirmed) {
      append(form, node('p', 'oj-ai-submission-review__official-score', `${targetGradeLabel(grade.category)}: ${scoreLabel(grade.score, grade.maximum_score)}`));
      if (grade.category === 'rubric') append(form, targetRubricFields(item, grade, true));
      if (grade.memo) append(form, node('p', '', grade.memo));
      append(form, node('p', 'oj-ai-submission-review__muted', `확정 일시: ${dateLabel(grade.updated_at_utc)}`));
      if (editable) append(form, button('점수 승인 회수', 'withdraw-missing-grade', 'oj-ai-submission-review__secondary'));
    } else if (editable) {
      const modes = node('fieldset', 'oj-ai-submission-review__grade-modes');
      append(modes, node('legend', '', '채점 방식'));
      for (const category of ['rubric', 'not_submitted', 'long_absence']) {
        const control = node('input'); control.type = 'radio'; control.name = 'category'; control.value = category;
        control.checked = category === 'rubric';
        const label = node('label');
        append(label, control, node('span'));
        append(modes, label);
      }
      append(form, modes, targetRubricFields(item, grade, false));
      const score = node('input'); score.name = 'score'; score.type = 'number'; score.readOnly = true; score.tabIndex = -1;
      score.max = item.roster.grading.maximum_score;
      const memo = node('textarea'); memo.name = 'memo'; memo.maxLength = 500; memo.rows = 3; memo.value = grade?.memo || '';
      for (const [text, control] of [[`최종 점수 (배점 ${score.max}점)`, score], ['채점 메모', memo]]) {
        const label = node('label'); append(label, node('span', '', text), control); append(form, label);
      }
      const submit = button('점수 확정', '', 'oj-ai-submission-review__primary'); submit.type = 'submit'; append(form, submit);
      form.addEventListener('submit', event => { event.preventDefault(); saveNonSubmissionGrade(item, 'confirm', form); });
      form.addEventListener('change', event => {
        if (event.target.name === 'category' && event.target.value !== 'rubric') {
          form.querySelectorAll('[data-target-level]').forEach(control => { control.checked = false; });
          form.querySelectorAll('[data-target-points]').forEach(control => { control.value = ''; });
        }
        syncTargetGrade(item, form);
      });
      form.addEventListener('input', () => syncTargetGrade(item, form));
      syncTargetGrade(item, form);
    } else append(form, node('p', '', '현재 점수를 입력할 수 없습니다.'));
    append(fragment, form);
    replaceDetail(fragment);
  }

  function targetGradeLabel(category) {
    return { rubric: '루브릭 채점', not_submitted: '미제출 점수', long_absence: '장기결석 점수', base: '기본점수' }[category] || '교사 점수';
  }

  function exceptionPolicySettings(item) {
    const limits = item.roster.grading;
    const details = node('details', 'oj-ai-submission-review__exception-policy');
    append(details, node('summary', '', '이 배포의 별도 점수 설정'));
    const form = node('form', 'oj-ai-submission-review__missing-grade');
    form.dataset.exceptionPolicy = '';
    const status = node('p', 'oj-ai-submission-review__muted'); status.dataset.policyStatus = '';
    append(form, status);
    const project = root.closest('[data-project-worksheet]');
    const sameWorksheet = project?.dataset.projectWorksheet && project.dataset.projectWorksheet === item.assignment.worksheet_id;
    const suggestions = [];
    for (const category of ['not_submitted', 'long_absence']) {
      const control = node('input'); control.type = 'number'; control.name = category;
      control.min = '0'; control.max = limits.maximum_score; control.step = '0.0001'; control.placeholder = '미설정';
      control.value = limits.exception_scores?.[category] ?? '';
      const label = node('label'); append(label, node('span', '', `${targetGradeLabel(category)} (배점 ${limits.maximum_score}점)`), control); append(form, label);
      const saved = sameWorksheet ? project.getAttribute(`data-score-${category.replace('_', '-')}`) : null;
      if (saved != null) suggestions.push([control, saved]);
    }
    details.open = item.roster.non_submission_grade?.status !== 'confirmed'
      && ['not_submitted', 'long_absence'].some(key => limits.exception_scores?.[key] == null);
    const reason = node('textarea'); reason.name = 'reason'; reason.rows = 2; reason.maxLength = 500; reason.required = true;
    const label = node('label'); append(label, node('span', '', '변경 사유'), reason); append(form, label);
    if (suggestions.length) {
      const load = button('평가 기준 점수 가져오기', '', 'oj-ai-submission-review__secondary');
      load.addEventListener('click', () => {
        for (const [control, saved] of suggestions) control.value = saved;
        if (!reason.value.trim()) reason.value = '평가 기준의 별도 점수 적용';
        const invalid = suggestions.find(([control]) => !control.validity.valid);
        if (invalid) invalid[0].reportValidity();
      });
      append(form, load);
    }
    const save = button('별도 점수 저장', '', 'oj-ai-submission-review__secondary'); save.type = 'submit'; append(form, save);
    const reset = button('변경 취소', '', 'oj-ai-submission-review__secondary');
    reset.addEventListener('click', () => {
      for (const key of ['not_submitted', 'long_absence']) form.elements[key].value = item.roster.grading.exception_scores?.[key] ?? '';
      form.elements.reason.value = '';
      form.dataset.baseline = policyInputs(form);
    });
    append(form, reset);
    form.dataset.baseline = policyInputs(form);
    updatePolicyStatus(form, limits.exception_policy);
    form.addEventListener('submit', event => { event.preventDefault(); saveExceptionPolicy(item, form); });
    append(details, form);
    return details;
  }

  function policyInputs(form) {
    return JSON.stringify([...form.querySelectorAll('input,textarea')].map(control => control.value));
  }

  function updatePolicyStatus(form, policy) {
    form.querySelector('[data-policy-status]').textContent = policy
      ? `${policy.revision}차 · ${dateLabel(policy.updated_at_utc)} · ${policy.reason}` : '배포 당시 설정';
  }

  async function saveExceptionPolicy(item, form) {
    const context = currentContext(); const assignment = currentAssignment();
    if (state.submitting || !state.canReview || !item.roster.grading.allowed || item.id !== state.selectedId || !context || assignment?.id !== item.assignment.id) return;
    const body = {
      scores: Object.fromEntries(['not_submitted', 'long_absence'].map(key => [key, form.elements[key].value === '' ? null : form.elements[key].value])),
      reason: form.elements.reason.value.trim(),
      expected_hash: item.roster.grading.exception_policy?.hash ?? null,
      publication_hash: item.roster.grading.publication_hash,
    };
    if (!body.reason) { form.elements.reason.focus(); return; }
    const signature = JSON.stringify(body);
    if (form.dataset.commandSignature !== signature) { form.dataset.commandSignature = signature; form.dataset.commandId = token('idem'); }
    state.submitting = true;
    const controls = [...elements.detail.querySelectorAll('button,input,select,textarea')].map(control => [control, control.disabled]);
    controls.forEach(([control]) => { control.disabled = true; });
    updateBatchButton();
    try {
      const response = await request(`/assignment-exception-scores?${contextQuery(context, { assignment_id: assignment.id })}`, { method: 'POST', idempotencyKey: form.dataset.commandId, body });
      if (currentContext() !== context || currentAssignment()?.id !== assignment.id || state.selectedId !== item.id || !form.isConnected) return;
      const policy = response.data?.policy;
      if (!policy || policy.assignment_id !== assignment.id || policy.publication_hash !== body.publication_hash || !policy.scores || !policy.hash) throw new Error('별도 점수 설정을 확인하지 못했습니다. 새로고침해 주세요.');
      for (const row of state.items) {
        if (row.assignment?.id === assignment.id && row.roster?.grading) {
          row.roster.grading.exception_policy = policy;
          row.roster.grading.exception_scores = policy.scores;
        }
      }
      for (const key of ['not_submitted', 'long_absence']) form.elements[key].value = policy.scores[key] ?? '';
      form.elements.reason.value = '';
      form.dataset.baseline = policyInputs(form);
      updatePolicyStatus(form, policy);
      showNotice('별도 점수를 저장했습니다. 기존 확정 점수는 유지됩니다.');
    } catch (error) {
      showNotice(problemMessage(error, '별도 점수를 저장하지 못했습니다.'), 'error');
    } finally {
      state.submitting = false;
      controls.forEach(([control, disabled]) => { if (control.isConnected) control.disabled = disabled; });
      const gradeForm = elements.detail.querySelector('[data-target-grade]');
      if (gradeForm?.dataset.targetGrade === item.id) syncTargetGrade(item, gradeForm);
      updateBatchButton();
    }
  }

  function targetRubricFields(item, grade, readonly) {
    const container = node('div', 'oj-ai-submission-review__target-rubric');
    const previous = new Map((grade?.category === 'rubric' ? grade.items || [] : []).map(decision => [decision.binding_key, decision]));
    for (const binding of item.roster.grading.bindings || []) {
      const fieldset = node('fieldset', 'oj-ai-submission-review__rubric-levels');
      fieldset.dataset.targetBinding = binding.binding_key;
      fieldset.disabled = readonly;
      append(fieldset, node('legend', '', `${binding.label} · ${binding.maximum_points}점`));
      if (binding.levels?.length) {
        for (const level of binding.levels) {
          const label = node('label', 'oj-ai-submission-review__rubric-level');
          const control = node('input'); control.type = 'radio'; control.name = `target-${binding.binding_key}`;
          control.dataset.targetLevel = level.level_key; control.dataset.points = level.points; control.value = level.level_key;
          control.checked = previous.get(binding.binding_key)?.level_key === level.level_key;
          control.required = !readonly;
          append(label, control, node('span', '', level.label), node('strong', '', `${level.points}점`));
          append(fieldset, label);
        }
      } else {
        const control = node('input'); control.type = 'number'; control.min = '0'; control.max = binding.maximum_points;
        control.step = '0.0001'; control.dataset.targetPoints = ''; control.required = !readonly;
        control.value = previous.get(binding.binding_key)?.score ?? '';
        control.setAttribute('aria-label', `${binding.label} 점수`); append(fieldset, control);
      }
      append(container, fieldset);
    }
    return container;
  }

  function targetGradeItems(form) {
    return [...form.querySelectorAll('[data-target-binding]')].map(fieldset => {
      const selected = fieldset.querySelector('[data-target-level]:checked');
      return { binding_key: fieldset.dataset.targetBinding, level_key: selected?.dataset.targetLevel ?? null,
        score: selected?.dataset.points ?? fieldset.querySelector('[data-target-points]')?.value ?? '' };
    });
  }

  function syncTargetGrade(item, form) {
    let category = form.elements.category?.value;
    if (!category || !form.elements.score) return;
    if (category !== 'rubric' && item.roster.grading.exception_scores?.[category] == null) {
      form.elements.category.value = 'rubric';
      category = 'rubric';
    }
    const rubric = category === 'rubric';
    form.querySelectorAll('[data-target-binding]').forEach(fieldset => { fieldset.disabled = !rubric || state.submitting; });
    form.querySelectorAll('input[name="category"]').forEach(control => {
      const available = control.value === 'rubric' || item.roster.grading.exception_scores?.[control.value] != null;
      control.dataset.unavailable = available ? '0' : '1';
      control.disabled = state.submitting || !available;
      const suffix = !available ? ' (미설정)' : control.value === 'rubric' ? '' : ` (${Number(item.roster.grading.exception_scores[control.value])}점)`;
      control.closest('label').querySelector('span').textContent = targetGradeLabel(control.value) + suffix;
    });
    const items = targetGradeItems(form);
    form.elements.score.value = rubric
      ? (items.length && items.every(item => item.score !== '') ? String(items.reduce((sum, item) => sum + Math.round(Number(item.score) * 10000), 0) / 10000) : '')
      : item.roster.grading.exception_scores?.[category] ?? '';
    const submit = form.querySelector('[type="submit"]');
    if (submit) submit.disabled = state.submitting || form.elements.score.value === '';
  }

  async function saveNonSubmissionGrade(item, action, form) {
    const context = currentContext();
    const assignment = currentAssignment();
    if (state.submitting || !state.canReview || !item.roster.grading?.allowed || item.id !== state.selectedId
      || !context || assignment?.id !== item.assignment.id) return;
    const policyForm = elements.detail.querySelector('[data-exception-policy]');
    if (policyForm && policyInputs(policyForm) !== policyForm.dataset.baseline) {
      showNotice('별도 점수 설정의 변경 내용을 먼저 저장하거나 취소해 주세요.', 'error');
      return;
    }
    const grade = item.roster.non_submission_grade;
    const body = {
      target_id: item.roster.id, action,
      category: action === 'withdraw' ? grade.category : form.elements.category.value,
      score: action === 'withdraw' ? grade.score : form.elements.score.value,
      memo: action === 'withdraw' ? grade.memo : form.elements.memo.value.trim(),
      expected_hash: grade?.hash ?? null, publication_hash: item.roster.grading.publication_hash,
      exception_policy_hash: item.roster.grading.exception_policy?.hash ?? null,
      items: action === 'withdraw' ? grade.items || [] : form.elements.category.value === 'rubric' ? targetGradeItems(form) : [],
    };
    // Keep the same key after uncertain network delivery; the server replays the receipt.
    const signature = JSON.stringify(body);
    if (form.dataset.commandSignature !== signature) { form.dataset.commandSignature = signature; form.dataset.commandId = token('idem'); }
    state.submitting = true;
    form.querySelectorAll('button,input,select,textarea').forEach(control => { control.disabled = true; });
    updateBatchButton();
    try {
      await request(`/assignment-target-grades?${contextQuery(context, { assignment_id: assignment.id })}`, { method: 'POST', idempotencyKey: form.dataset.commandId, body });
      if (currentContext() !== context || currentAssignment()?.id !== assignment.id || state.selectedId !== item.id) return;
      detailBaseline = null;
      await loadEvaluations(false, item.id, 'roster');
      showNotice(action === 'withdraw' ? '점수 승인을 회수했습니다.' : '교사 점수를 확정했습니다.');
    } catch (error) {
      showNotice(problemMessage(error, '점수를 저장하지 못했습니다.'), 'error');
    } finally {
      state.submitting = false;
      if (form.isConnected) {
        form.querySelectorAll('button,input,select,textarea').forEach(control => { control.disabled = false; });
        syncTargetGrade(item, form);
      }
      const activeForm = elements.detail.querySelector('[data-target-grade]');
      if (activeForm && activeForm !== form && activeForm.dataset.targetGrade === item.id) syncTargetGrade(item, activeForm);
      updateBatchButton();
    }
  }

  function section(title, count = null) {
    const value = node('section', 'oj-ai-submission-review__section');
    const heading = node('h3', '', title);
    if (count !== null) heading.appendChild(node('span', 'oj-ai-submission-review__count', count));
    value.appendChild(heading);
    return value;
  }

  function detailHeader(detail) {
    const evaluation = detail.evaluation;
    const header = node('header', 'oj-ai-submission-review__detail-header');
    const identity = node('div');
    append(
      identity,
      node('h2', '', evaluation.assignment?.title || '학생 제출'),
      learnerNameNode('p', evaluation.learner, ` · ${dateLabel(evaluation.submission?.submitted_at_utc)}`)
    );
    const badges = node('div', 'oj-ai-submission-review__detail-badges');
    const rejected = ['review_required', 'reviewed'].includes(evaluation.state) && selectedScoreRejection(detail);
    const approved = scoreApproved(detail);
    badges.appendChild(badge(approved ? '점수 승인 완료' : rejected ? 'AI 점수 반려' : labelFor(STATE_LABELS, evaluation.state), approved ? 'success' : rejected ? 'danger' : toneForState(evaluation.state)));
    if (!evaluation.submission?.is_source_current) badges.appendChild(badge('새 제출 있음', 'attention'));
    if (!window.OJAINativeDocuments && workflowStage === 'release' && root.dataset.canPublish === '1' && officialReview(detail)) {
      const releaseLabel = evaluation.release?.current_id ? '정정 공개' : '결과 공개';
      append(badges, releaseButton(releaseLabel, 'open', 'oj-ai-submission-review__secondary'));
      if (['released', 'corrected'].includes(evaluation.release?.state)) {
        append(badges, releaseButton('공개 회수', 'withdraw', 'oj-ai-submission-review__secondary'));
      }
    }
    const refresh = iconButton('refresh-cw', 'detail-refresh', 'oj-ai-submission-review__icon-button', '평가 새로고침');
    const viewer = window.OJAISubmissionDocument?.viewButton(root, evaluation.submission?.source_revision_id, currentContext(), evaluation.submission?.id);
    if (viewer) append(badges, viewer);
    append(badges, refresh);
    append(header, identity, badges);
    return header;
  }

  function metrics(detail) {
    const evaluation = detail.evaluation;
    const result = detail.selected_result;
    const release = evaluation.release?.state ? labelFor(RELEASE_LABELS, evaluation.release.state) : '미공개';
    const official = scoreApproved(detail) ? officialReview(detail) : null;
    const attention = reviewAttentionItems(detail);
    const saved = (detail.reviews || []).at(-1);
    const draft = saved?.decision === 'draft' && saved.result_id === result?.id ? saved : null;
    const neededCount = manualScore(detail) ? (result?.items || []).filter(item => item.candidate_points == null && !latestReviewItems(detail).has(item.binding_key)).length
      : result ? attention.length : evaluation.priority?.review_needed_count ?? 0;
    const values = [
      [official ? '확정 점수' : draft ? '저장 점수 · 미확정' : manualScore(detail) ? '교사 채점' : selectedScoreRejection(detail) ? 'AI 점수 (반려)' : 'AI 점수', official ? scoreLabel(official.official_score, result?.maximum_score) : draft ? scoreLabel(draft.official_score, result?.maximum_score) : manualScore(detail) ? '채점 전' : result ? scoreLabel(result.candidate_score, result.maximum_score) : '-'],
      ['AI 신뢰도', result && !manualScore(detail) ? `${Math.round(Number(result.overall_confidence) * 100)}%` : '-'],
      [official ? '검토 상태' : manualScore(detail) ? '채점 필요' : '확인 필요', official ? '승인 완료' : neededCount],
      ['학생 공개', release],
    ];
    const container = node('dl', 'oj-ai-submission-review__metrics');
    values.forEach(([label, value], index) => {
      const metric = node('div', 'oj-ai-submission-review__metric');
      const control = index === 2 && workflowStage === 'assessment' && attention.length
        ? button(`${value}개`, 'attention-summary', 'oj-ai-submission-review__attention-count') : node('strong', '', value);
      if (control.tagName === 'BUTTON') {
        control.appendChild(icon('arrow-right'));
        control.title = '교사 확인 항목 보기';
        control.setAttribute('aria-label', `교사 확인 항목 ${value}개 보기`);
      }
      append(metric, node('dt', '', label), append(node('dd'), control));
      container.appendChild(metric);
    });
    return container;
  }

  function renderReviewAttention(detail) {
    const items = reviewAttentionItems(detail);
    if (!items.length) return null;
    const value = section('교사 확인 항목', `${items.length}개`);
    value.dataset.reviewRole = 'attention-summary';
    value.tabIndex = -1;
    const list = node('ul', 'oj-ai-submission-review__attention-list');
    items.forEach(item => {
      const row = node('li', 'oj-ai-submission-review__attention-item');
      const content = node('div');
      append(content, node('h4', '', bindingLabel(detail, item)), node('p', 'oj-ai-submission-review__attention-response', responseLabel(detail, item)));
      const reasons = node('ul', 'oj-ai-submission-review__attention-reasons');
      reviewAttentionReasons(item).forEach(reason => reasons.appendChild(node('li', '', reason)));
      content.appendChild(reasons);
      const jump = iconButton('arrow-right', 'attention-item', 'oj-ai-submission-review__icon-button', `${bindingLabel(detail, item)} 점수와 근거 확인`);
      jump.dataset.attentionBinding = item.binding_key;
      append(row, content, jump);
      list.appendChild(row);
    });
    value.appendChild(list);
    return value;
  }

  function renderTableAnswer(answer) {
    const wrapper = node('div', 'oj-ai-submission-review__answer-table-wrap');
    const table = node('table', 'oj-ai-submission-review__answer-table');
    const rows = Array.isArray(answer?.rows) ? answer.rows : [];
    rows.forEach((row) => {
      const tr = node('tr');
      tr.appendChild(node('th', '', row.label || '행'));
      (Array.isArray(row.cells) ? row.cells : []).forEach((cell) => {
        const value = typeof cell.value === 'boolean' ? (cell.value ? '예' : '아니요') : String(cell.value ?? '-');
        const td = node('td');
        append(td, node('span', 'oj-ai-submission-review__cell-label', cell.label || ''), node('span', '', value));
        tr.appendChild(td);
      });
      table.appendChild(tr);
    });
    wrapper.appendChild(table);
    return wrapper;
  }

  function renderResponses(detail) {
    const responses = Array.isArray(detail.source?.responses) ? detail.source.responses : [];
    const value = node('div', 'oj-ai-submission-review__responses');
    responses.forEach((response) => {
      const article = node('article', 'oj-ai-submission-review__response');
      article.dataset.responseId = response.response_id || '';
      article.appendChild(node('h4', '', response.label || `문항 ${Number(response.position || 0) + 1}`));
      if (response.kind === 'table' && Array.isArray(response.answer?.rows)) {
        article.appendChild(renderTableAnswer(response.answer));
      } else {
        article.appendChild(node('p', 'oj-ai-submission-review__answer', responseText(response)));
      }
      value.appendChild(article);
    });
    return value;
  }

  function submissionAnswerText(value, attachments) {
    if (value === null || value === undefined || value === '') return '미작성';
    if (typeof value === 'boolean') return value ? '선택함' : '선택하지 않음';
    if (typeof value === 'string') return attachments.get(value) ? `첨부: ${attachments.get(value)}` : value;
    if (Array.isArray(value)) {
      return value.length ? value.map((item) => submissionAnswerText(item, attachments)).join(', ') : '미작성';
    }
    if (typeof value === 'object') {
      const values = Object.values(value).map((item) => submissionAnswerText(item, attachments)).filter(Boolean);
      return values.length ? values.join(' · ') : '미작성';
    }
    return String(value);
  }

  function answerHistoryPanel(submissionId, bindings = []) {
    const panel = section('학생 작성 내용 · 저장 이력');
    panel.dataset.answerHistory = '';
    if (!submissionId) {
      append(panel, node('p', 'oj-ai-submission-review__muted', '서버에 저장된 작성 내용이 없습니다.'));
      return panel;
    }
    const requestId = state.detailRequest;
    const selection = state.selectedId;
    const context = currentContext();
    const current = () => panel.isConnected && requestId === state.detailRequest && selection === state.selectedId && context === currentContext();
    const toolbar = node('div', 'oj-ai-submission-review__history-toolbar');
    const older = iconButton('arrow-left', '', 'oj-ai-submission-review__icon-button', '이전 저장 시점');
    const newer = iconButton('arrow-right', '', 'oj-ai-submission-review__icon-button', '다음 저장 시점');
    const refresh = iconButton('refresh-cw', '', 'oj-ai-submission-review__icon-button', '작성 내용 새로고침');
    const select = node('select'); select.setAttribute('aria-label', '저장 시점');
    const compare = node('input'); compare.type = 'checkbox';
    const compareLabel = node('label'); append(compareLabel, compare, node('span', '', '이전 내용 비교'));
    const status = node('p', 'oj-ai-submission-review__muted', '저장 내용을 불러오는 중입니다.'); status.setAttribute('role', 'status');
    const body = node('div', 'oj-ai-submission-review__responses');
    append(toolbar, older, select, newer, refresh, compareLabel); append(panel, toolbar, status, body);
    let revisions = [], cursor = '', index = 0, busy = false, attachments = new Map(), snapshot = null;
    const seenCursors = new Set();
    const label = revision => `${dateLabel(revision.created_at_utc)} · ${revision.revision_no}차${revision.is_current ? ' · 현재 저장본' : ''}${revision.is_official ? ' · 공식 제출본' : ''}${revision.state === 'conflict' ? ' · 저장 충돌' : ''}`;
    function controls() {
      older.disabled = busy || (index >= revisions.length - 1 && !cursor);
      newer.disabled = busy || index === 0;
      select.disabled = busy || !revisions.length; refresh.disabled = busy;
      compare.disabled = busy || (index >= revisions.length - 1 && !cursor);
      panel.setAttribute('aria-busy', String(busy));
    }
    function render() {
      const revision = revisions[index];
      select.replaceChildren(...revisions.map((entry, i) => option(String(i), label(entry), i === index)));
      body.replaceChildren(); controls();
      if (!revision) { status.textContent = '서버에 저장된 작성 내용이 없습니다.'; return; }
      const before = revisions[index + 1];
      const answers = revision.response?.answers || {};
      const old = before?.response?.answers || {};
      const ids = [...new Set([...Object.keys(answers), ...(compare.checked ? Object.keys(old) : [])])];
      const changed = before ? new Set([...Object.keys(answers), ...Object.keys(old)].filter(key => JSON.stringify(answers[key]) !== JSON.stringify(old[key]))) : null;
      status.textContent = `${label(revision)}${changed ? ` · 이전 저장 대비 ${changed.size}개 응답 변경` : ''}`;
      if (!ids.length) append(body, node('p', '', '작성 내용이 없습니다.'));
      ids.forEach((id, i) => {
        const article = node('article', 'oj-ai-submission-review__response');
        const title = bindings.find(binding => binding.response_id === id)?.label || `응답 ${i + 1}`;
        const heading = node('h4', '', title);
        if (changed?.has(id)) append(heading, badge('변경', 'attention'));
        append(article, heading);
        if (compare.checked && before && changed?.has(id)) {
          append(article, node('h5', '', '이전 저장 내용'), node('p', 'oj-ai-submission-review__answer', submissionAnswerText(old[id], attachments)), node('h5', '', '선택한 시점의 내용'));
        }
        append(article, node('p', 'oj-ai-submission-review__answer', submissionAnswerText(answers[id], attachments)));
        append(body, article);
      });
    }
    async function page(first) {
      if (busy || !context) return false;
      busy = true; controls();
      try {
        if (first) {
          const detail = await request(`/submissions/${encodeURIComponent(submissionId)}?${contextQuery(context)}`);
          if (!current()) return false;
          snapshot = detail.data?.submission;
          attachments = new Map((snapshot?.attachments || []).map(file => [file.id, file.name || '첨부 파일']));
        }
        const after = first ? '' : cursor;
        const result = await request(`/submissions/${encodeURIComponent(submissionId)}/revisions?${contextQuery(context, { limit: '20', ...(after ? { cursor: after } : {}) })}`);
        if (!current()) return false;
        const rows = result.data?.revisions;
        if (!Array.isArray(rows)) throw new Error('저장 이력 응답을 확인할 수 없습니다.');
        const next = result.meta?.next_cursor || '';
        if (next && (next === after || (!first && seenCursors.has(next)))) throw new Error('저장 이력을 다시 불러와 주세요.');
        if (first) { revisions = []; index = 0; seenCursors.clear(); }
        if (next) seenCursors.add(next);
        const known = new Set(revisions.map(entry => entry.id));
        revisions.push(...rows.filter(entry => !known.has(entry.id)));
        if (first) {
          const saved = revisions.findIndex(entry => entry.id === snapshot?.current_revision?.id);
          if (saved >= 0) index = saved;
        }
        cursor = next;
        render();
        return true;
      } catch (error) {
        if (current()) {
          status.textContent = problemMessage(error, '작성 이력을 불러오지 못했습니다. 새로고침해 주세요.');
          if (!revisions.length && snapshot?.current_revision) {
            revisions = [{ ...snapshot.current_revision, is_current: true, is_official: snapshot.current_revision.id === snapshot.official_revision?.id }];
            render();
            status.textContent += ' · 이력 조회 실패';
          }
        }
        return false;
      } finally { busy = false; if (current()) controls(); }
    }
    older.addEventListener('click', async () => {
      if (busy) return;
      if (index + 1 >= revisions.length && cursor && !await page(false)) return;
      if (current() && index + 1 < revisions.length) { index++; render(); }
    });
    newer.addEventListener('click', () => { if (!busy && index > 0) { index--; render(); } });
    select.addEventListener('change', () => { index = Number(select.value); render(); });
    compare.addEventListener('change', async () => {
      if (compare.checked && index + 1 >= revisions.length && cursor && !await page(false)) return;
      if (current()) render();
    });
    refresh.addEventListener('click', () => page(true));
    controls();
    // The fragment is mounted synchronously by the caller before requests settle.
    void page(true);
    return panel;
  }

  function candidateDetailHeader(submission) {
    const header = node('header', 'oj-ai-submission-review__detail-header');
    const identity = node('div');
    append(
      identity,
      node('h2', '', submission.assignment_title || '학생 제출'),
      learnerNameNode('p', submission.target, ` · ${dateLabel(submission.submitted_at_utc)}`)
    );
    const badges = node('div', 'oj-ai-submission-review__detail-badges');
    badges.appendChild(badge('평가 전'));
    const viewer = window.OJAISubmissionDocument?.viewButton(root, submission.official_revision?.id, currentContext(), submission.id);
    if (viewer) badges.appendChild(viewer);
    badges.appendChild(iconButton('refresh-cw', 'detail-refresh', 'oj-ai-submission-review__icon-button', '제출 새로고침'));
    append(header, identity, badges);
    return header;
  }

  function renderCandidateDetail() {
    const submission = state.candidateDetail?.submission;
    if (!submission?.official_revision) {
      renderEmptyDetail('제출을 불러오지 못했습니다.', '공식 제출본을 다시 확인해 주세요.');
      return;
    }
    const fragment = document.createDocumentFragment();
    fragment.appendChild(candidateDetailHeader(submission));

    const answers = submission.official_revision.response?.answers || {};
    const entries = Object.values(answers);
    const attachments = new Map((Array.isArray(submission.attachments) ? submission.attachments : [])
      .map((item) => [String(item.id || ''), String(item.name || '첨부 파일')]));
    const responses = section('학생 답변', entries.length);
    const list = node('div', 'oj-ai-submission-review__responses');
    if (!entries.length) {
      list.appendChild(node('p', 'oj-ai-submission-review__summary-text', '작성 내용이 없습니다.'));
    } else {
      entries.forEach((value, index) => {
        const article = node('article', 'oj-ai-submission-review__response');
        append(
          article,
          node('h4', '', `문항 ${index + 1}`),
          node('p', 'oj-ai-submission-review__answer', submissionAnswerText(value, attachments))
        );
        list.appendChild(article);
      });
    }
    responses.appendChild(list);
    fragment.appendChild(responses);
    fragment.appendChild(answerHistoryPanel(submission.id));

    const actions = node('div', 'oj-ai-submission-review__review-actions');
    const status = node('div');
    append(status, node('strong', '', 'AI 평가 전'), node('span', '', '공식 제출본'));
    const controls = node('div');
    if (state.canAssess) {
      const evaluate = button('AI 평가 시작', 'evaluate-submission', 'oj-ai-submission-review__secondary');
      evaluate.disabled = state.submitting;
      controls.appendChild(evaluate);
    }
    append(actions, status, controls);
    fragment.appendChild(actions);
    const preview = state.candidateDetail.rubric_preview;
    if (state.canReview && preview?.items?.length) {
      const detail = {
        is_preview: true,
        evaluation: { state: 'not_evaluated' },
        source: { bindings: preview.bindings || [] },
        selected_result: { provider_status: 'not_requested', items: preview.items },
      };
      const criteria = section('점수와 근거', preview.items.length);
      const list = node('div', 'oj-ai-submission-review__criteria');
      preview.items.forEach(item => list.appendChild(renderCriterion(detail, item)));
      append(criteria, list);
      const footer=reviewActions(detail);if(footer){footer.classList.add('oj-ai-native-grade-footer');criteria.append(footer);}
      fragment.appendChild(criteria);
    }
    const workspace=node('div','oj-ai-review-grade-workspace'),evidence=node('section','oj-ai-review-evidence'),rubric=node('section','oj-ai-review-rubric');
    const header=fragment.firstChild;const children=[...fragment.childNodes].slice(1);
    for(const child of children){if(child.querySelector?.('[data-binding-key],[data-review-action="evaluate-submission"]'))rubric.append(child);else evidence.append(child);}
    append(workspace,evidence,rubric);fragment.append(workspace);
    replaceDetail(fragment);
    updateOfficialTotal();
  }

  function latestReviewItems(detail) {
    const reviews = Array.isArray(detail.reviews) ? detail.reviews : [];
    const latest = officialReview(detail) || (reviews.at(-1)?.decision === 'withdrawn'
      ? [...reviews].reverse().find(item => ['accepted', 'adjusted'].includes(item.decision) && item.result_id === detail.selected_result?.id)
      : reviews.at(-1));
    if (!latest || latest.result_id !== detail.selected_result?.id || latest.decision === 'rejected') return new Map();
    const items = latest.score_decisions?.value?.items;
    return new Map((Array.isArray(items) ? items : []).map((item) => [item.binding_key, item]));
  }

  function officialReview(detail) {
    if (detail.evaluation?.review?.official_scope !== 'this_evaluation') return null;
    return (Array.isArray(detail.reviews) ? detail.reviews : []).find((item) => item?.is_official) || null;
  }

  function scoreApproved(detail) {
    return detail?.evaluation?.state === 'reviewed' && Boolean(detail.review_precondition?.expected_official_review_id
      || detail.evaluation.review?.official_id);
  }

  function manualScore(detail) {
    return detail?.selected_result?.provider_status === 'not_requested';
  }

  function foreignApproval(detail) {
    return detail?.evaluation?.review?.official_scope === 'other_evaluation';
  }

  function latestFeedback(detail) {
    const items = Array.isArray(detail.feedback) ? detail.feedback : [];
    const latest = items[items.length - 1] || null;
    const current = detail.review_precondition?.expected_official_review_hash;
    return latest && current && (latest.review_id !== detail.review_precondition.expected_official_review_id || feedbackProfile(latest)?.source_hash !== current)
      ? { ...latest, state: 'stale' } : latest;
  }

  function feedbackProfile(item) {
    const value = item?.profile?.value;
    return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
  }

  function officialFeedbackItems(detail) {
    const items = officialReview(detail)?.score_decisions?.value?.items;
    return (Array.isArray(items) ? [...items] : []).sort((left, right) => Number(left.position || 0) - Number(right.position || 0));
  }

  function bindingLabel(detail, item) {
    const binding = (detail.source?.bindings || []).find((value) => value.binding_key === item.binding_key);
    const criterion = (detail.source?.rubric?.criteria || []).find((value) => value.criterion_id === item.criterion_id);
    return binding?.label || criterion?.label || `평가 기준 ${Number(item.position || 0) + 1}`;
  }

  function responseLabel(detail, item) {
    if (!item.response_id) return '전체 제출';
    return (detail.source?.responses || []).find((value) => value.response_id === item.response_id)?.label || '연결 문항';
  }

  function reasonControls(item, previous, manual = false) {
    const controls = node('div', 'oj-ai-submission-review__reason');
    controls.dataset.reviewRole = 'reason-controls';
    const reasonLabel = node('label');
    reasonLabel.appendChild(node('span', '', manual ? '채점 사유' : '조정 사유'));
    const select = node('select');
    select.dataset.reviewField = 'reason-code';
    select.appendChild(option('', '사유 선택'));
    REASONS.forEach(([value, label]) => select.appendChild(option(value, label, previous?.reason_code === value)));
    reasonLabel.appendChild(select);
    const noteLabel = node('label');
    noteLabel.appendChild(node('span', '', '메모'));
    const textarea = node('textarea');
    textarea.dataset.reviewField = 'reason-note';
    textarea.rows = 2;
    textarea.maxLength = 2000;
    textarea.placeholder = item.flags?.includes('safety_review_required') ? '확인한 내용을 입력하세요.' : '필요할 때 입력하세요.';
    textarea.value = previous?.reason_note || '';
    noteLabel.appendChild(textarea);
    append(controls, reasonLabel, noteLabel);
    return controls;
  }

  function itemNeedsTeacher(article) {
    const candidate = article.dataset.candidatePoints;
    const points = article.querySelector('[data-review-field="official-points"]')?.value.trim() || '';
    return article.dataset.selectionSource === 'teacher_assigned' || article.dataset.safety === '1' || !candidate || Number(points) !== Number(candidate);
  }

  function updateCriterion(article) {
    const controls = article.querySelector('[data-review-role="reason-controls"]');
    if (controls) controls.hidden = !itemNeedsTeacher(article);
    updateOfficialTotal();
  }

  function rubricChoices(item, selectedPoints, editable) {
    const group = node('fieldset', 'oj-ai-submission-review__rubric');
    group.appendChild(node('legend', '', editable ? '평가 루브릭 · 최종 선택' : '평가 루브릭 · 확정 결과'));
    if (editable) {const row=node('label','oj-ai-submission-review__rubric-level'),radio=node('input');radio.type='radio';radio.name=`rubric-${item.binding_key}`;radio.value='';radio.dataset.reviewField='rubric-level';radio.checked=selectedPoints==null;append(row,radio,node('span','','미채점'),node('span','','점수 없음'));group.append(row);}
    [...item.levels].sort((a, b) => Number(b.points) - Number(a.points)).forEach(level => {
      const row = node('label', 'oj-ai-submission-review__rubric-level');
      const radio = node('input');
      radio.type = 'radio';
      radio.name = `rubric-${item.binding_key}`;
      radio.value = String(Number(level.points));
      radio.dataset.reviewField = 'rubric-level';
      radio.checked = selectedPoints != null && Number(level.points) === Number(selectedPoints);
      radio.disabled = !editable || state.submitting;
      const text = node('span', 'oj-ai-submission-review__rubric-description', level.label);
      const score = node('span', 'oj-ai-submission-review__rubric-score', `${Number(level.points)}점`);
      if (item.candidate_points != null && Number(item.candidate_points) === Number(level.points)) score.appendChild(badge('AI 선택', 'neutral'));
      append(row, radio, text, score);
      group.appendChild(row);
    });
    return group;
  }

  function renderCriterion(detail, item, previous) {
    const article = node('article', 'oj-ai-submission-review__criterion');
    article.tabIndex = -1;
    article.dataset.bindingKey = item.binding_key;
    article.dataset.selectionSource = previous?.source || 'teacher_assigned';
    article.dataset.candidatePoints = item.candidate_points ?? '';
    article.dataset.maximumPoints = item.maximum_points;
    article.dataset.safety = item.flags?.includes('safety_review_required') ? '1' : '0';
    const header = node('header', 'oj-ai-submission-review__criterion-header');
    const title = node('div');
    append(title, node('h4', '', bindingLabel(detail, item)), node('span', '', responseLabel(detail, item)));
    const score = manualScore(detail) ? '교사 채점' : item.candidate_points === null ? '판단 보류' : `${Number(item.candidate_points)} / ${Number(item.maximum_points)}점`;
    append(header, title, badge(score, item.candidate_points === null ? 'attention' : 'neutral'));
    article.appendChild(header);

    if (item.rationale) article.appendChild(node('p', 'oj-ai-submission-review__rationale', item.rationale));
    const abstention = manualScore(detail) ? '' : abstainMessage(item);
    if (abstention) article.appendChild(node('p', 'oj-ai-submission-review__rationale', abstention));
    if (item.evidence?.length) {
      const evidence = node('div', 'oj-ai-submission-review__evidence');
      evidence.appendChild(node('strong', '', '근거'));
      item.evidence.forEach((entry) => evidence.appendChild(node('p', '', entry.quote || '연결된 응답을 확인해 주세요.')));
      article.appendChild(evidence);
    }
    if (item.flags?.length) {
      const flags = node('div', 'oj-ai-submission-review__flags');
      item.flags.forEach((flag) => {
        const label = flag === 'evidence_limited' && /^evidence_/.test(item.abstain_reason || '')
          ? '근거 검증 실패' : labelFor(FLAG_LABELS, flag, '확인 필요');
        flags.appendChild(badge(label, flag === 'safety_review_required' ? 'danger' : 'attention'));
      });
      article.appendChild(flags);
    }

    const editable = state.canReview && !scoreApproved(detail) && !foreignApproval(detail)
      && (detail.is_preview || ['review_required', 'reviewed'].includes(detail.evaluation?.state));
    const selectedPoints = previous?.official_points ?? null;
    const hasLevels = Array.isArray(item.levels) && item.levels.length;
    if (hasLevels) article.appendChild(rubricChoices(item, selectedPoints, editable));
    if (editable) {
      const controls = node('div', 'oj-ai-submission-review__score-control');
      const label = node('label');
      label.appendChild(node('span', '', '최종 점수'));
      let input;
      if (hasLevels) {
        input = node('input');
        input.type = 'hidden';
        input.value = selectedPoints == null ? '' : String(Number(selectedPoints));
        label.hidden = true;
      } else {
        input = node('input');
        input.type = 'number';
        input.min = '0';
        input.max = String(Number(item.maximum_points));
        input.step = '0.0001';
        input.inputMode = 'decimal';
        input.value = selectedPoints ?? '';
      }
      input.dataset.reviewField = 'official-points';
      label.appendChild(input);
      controls.appendChild(label);
      article.appendChild(controls);
      article.appendChild(reasonControls(item, previous || (manualScore(detail) ? { reason_code: 'manual_assessment' } : null), manualScore(detail)));
      updateCriterion(article);
    } else if (previous?.official_points !== undefined) {
      article.appendChild(node('p', 'oj-ai-submission-review__official-score', `확정 ${Number(previous.official_points)}점`));
    }
    return article;
  }

  function updateOfficialTotal() {
    const target = elements.detail.querySelector('[data-review-role="official-total"]');
    if (!target) return;
    const inputs = [...elements.detail.querySelectorAll('[data-review-field="official-points"]')];
    target.textContent = officialTotalLabel(inputs.map(input => input.value));
    const accept = elements.detail.querySelector('[data-review-action="accept"]');
    if (accept) accept.disabled = state.submitting || !canAccept(state.detail) || [...elements.detail.querySelectorAll('[data-binding-key]')].some(itemNeedsTeacher);
  }

  function canAccept(detail) {
    return state.canReview
      && ['review_required', 'reviewed'].includes(detail.evaluation?.state)
      && !scoreApproved(detail)
      && !foreignApproval(detail)
      && !selectedScoreRejection(detail)
      && detail.selected_result?.items?.length > 0
      && !detail.selected_result.abstained
      && !detail.selected_result.safety_flagged
      && detail.selected_result.items.every((item) => item.candidate_points !== null && !item.flags?.includes('safety_review_required'));
  }

  function reviewActions(detail) {
    if (!state.canReview || (!detail.is_preview && (!detail.review_precondition || !['review_required', 'reviewed'].includes(detail.evaluation?.state)))) return null;
    if (foreignApproval(detail)) return node('p', 'oj-ai-submission-review__official-score', '다른 채점 이력에서 점수가 확정되어 있습니다. 확정된 채점의 승인을 먼저 회수해 주세요.');
    const value = node('div', 'oj-ai-submission-review__review-actions');
    if (scoreApproved(detail)) {
      value.classList.add('oj-ai-submission-review__review-actions--confirmed');
      const official = officialReview(detail);
      const status = node('div', 'oj-ai-submission-review__official-total');
      append(status, node('strong', '', manualScore(detail) ? '교사 채점 확정 완료' : official?.decision === 'adjusted' ? '조정 점수 확정 완료' : 'AI 점수 승인 완료'),
        node('span', '', `확정 점수 ${scoreLabel(official?.official_score, detail.selected_result?.maximum_score)}`));
      const withdraw = button('점수 승인 회수', 'withdraw-score', 'oj-ai-submission-review__secondary');
      withdraw.disabled = state.submitting;
      append(value, status, withdraw);
      return value;
    }
    const total = node('div', 'oj-ai-submission-review__official-total');
    append(total, node('span', '', '최종 합계'), node('strong', '', '-'));
    total.querySelector('strong').dataset.reviewRole = 'official-total';
    const actions = node('div');
    const accept = button('AI 점수 승인', 'accept', 'oj-ai-submission-review__secondary');
    accept.disabled = !canAccept(detail);
    const reject = button('반려', 'reject', 'oj-ai-submission-review__danger-link');
    reject.disabled = state.submitting || Boolean(selectedScoreRejection(detail));
    if (!manualScore(detail)) { accept.textContent = 'AI 제안 검토·확정'; actions.appendChild(accept); }
    actions.appendChild(button('채점 저장', 'save-score', 'oj-ai-submission-review__secondary'));
    actions.appendChild(button('저장 후 다음 학생', 'save-next', 'oj-ai-submission-review__secondary'));
    if (!manualScore(detail)) actions.appendChild(button('AI 제안을 초안에 채택', 'adopt-proposal', 'oj-ai-submission-review__secondary')); 
    actions.appendChild(button(manualScore(detail) ? '채점 점수 확정' : '선택 점수 확정', 'adjust', 'oj-ai-submission-review__primary'));
    if (!manualScore(detail)) actions.appendChild(reject);
    append(value, total, actions);
    return value;
  }

  function renderReviewHistory(detail) {
    const reviews = Array.isArray(detail.reviews) ? detail.reviews : [];
    if (!reviews.length) return null;
    const value = section('검토 이력', reviews.length);
    const list = node('ul', 'oj-ai-submission-review__timeline');
    [...reviews].reverse().forEach((review) => {
      const item = node('li');
      append(
        item,
        node('strong', '', `검토 ${review.review_no}`),
        node('span', '', review.decision === 'draft' ? `교사 채점 저장 · ${Number(review.official_score)}점 · 미확정` : review.decision === 'accepted' ? 'AI 점수 승인' : review.decision === 'adjusted' ? '점수 조정' : review.decision === 'withdrawn' ? '점수 승인 회수' : '반려'),
        node('span', '', dateLabel(review.created_at_utc))
      );
      if (review.reason) item.appendChild(node('p', '', review.reason));
      list.appendChild(item);
    });
    value.appendChild(list);
    return value;
  }

  function latestRunForOperation(detail, operation) {
    const runs = Array.isArray(detail?.runs) ? detail.runs : [];
    return runs.find((run) => run.operation === operation) || null;
  }

  function runFailureMessage(run, fallbackVerb) {
    if (!run || run.state !== 'failed') return null;
    const code = run.last_error_code;
    const detailMessage = run.last_error_message;
    if (code === 'student_note_schema_invalid') {
      const cause = detailMessage || 'AI 특기사항 응답의 형식·근거·기재 내용 검증을 통과하지 못했습니다. 이 실행에는 세부 원인이 기록되지 않았습니다.';
      return `${cause} 이번 초안은 저장하지 않았습니다. AI 특기사항을 다시 생성해 주세요. 기존 점수와 승인 기록은 변경되지 않았습니다.`;
    }
    if (code === 'output_schema_invalid'
      && /\$\.(?:source_hash\b|evaluation_ref\b|schema_id\|schema_version\|evaluation_ref\|source_hash)/.test(detailMessage || '')) {
      return 'AI 응답의 원본 제출 확인 정보가 올바르지 않아 이번 결과를 저장하지 않았습니다. AI 평가를 다시 시작해 주세요. 학생 제출 내용은 변경되지 않았습니다.';
    }
    if (code === 'output_domain_invalid' && /\$\.items\[\d+\]\.binding_key\b/.test(detailMessage || '')) {
      return 'AI가 평가 항목을 정확히 연결하지 못해 이번 결과를 저장하지 않았습니다. AI 평가를 다시 시작해 주세요. 학생 제출 내용은 변경되지 않았습니다.';
    }
    if (['output_domain_invalid', 'output_schema_invalid'].includes(code)
      && /\$\.items\[\d+\]\.evidence\[\d+\]/.test(detailMessage || '')) {
      const cause = /\.quote \(not found in (response|artifact)\)/.test(detailMessage)
        ? 'AI가 인용한 문장이 해당 학생 답변 또는 첨부자료에서 확인되지 않았습니다.'
        : /scope mismatch/.test(detailMessage) && !/or quote not found/.test(detailMessage)
          ? 'AI가 이 평가 항목의 대상이 아닌 다른 응답을 근거로 연결했습니다.'
          : 'AI가 제시한 근거를 해당 학생 답변 또는 첨부자료와 연결하지 못했습니다.';
      return `${cause} 이번 점수는 저장하지 않았습니다. AI 평가를 다시 시작해 주세요. 학생 제출 내용은 변경되지 않았습니다.`;
    }
    const base = RUN_FAILURE_LABELS[code] || `${fallbackVerb}에 실패했습니다.${code ? ` (${code})` : ''} 다시 시도하거나 관리자에게 문의해 주세요.`;
    return base + (detailMessage ? ` [${detailMessage}]` : '');
  }

  function scoreInputRefreshCommand(detail, commandId) {
    const evaluation = detail?.evaluation;
    const latestScore = (detail?.runs || []).find((run) => run.operation === 'score');
    const bindings = detail?.source?.bindings;
    const error = latestScore?.last_error_message || '';
    const legacyBindingFailure = /\$\.items\[\d+\]\.binding_key\b/.test(error)
      && Array.isArray(bindings) && bindings.length
      && !bindings.some((binding) => Object.hasOwn(binding, 'binding_ref'));
    const promptVersion = /^student_submission_assessment_prompt\.v([1-9]\d*)$/.exec(detail?.configuration?.prompt_contract_version || '');
    const legacyEvidenceFailure = /\$\.items\[\d+\]\.evidence\[\d+\]/.test(error)
      && promptVersion && Number(promptVersion[1]) < 9;
    const legacyAbstention = promptVersion && Number(promptVersion[1]) < 9
      && detail.selected_result?.abstained && canRetryScore(detail);
    if (!legacyAbstention && (evaluation?.state !== 'failed' || latestScore?.state !== 'failed'
      || !['output_domain_invalid', 'output_schema_invalid'].includes(latestScore.last_error_code)
      || !(legacyBindingFailure || legacyEvidenceFailure))) return null;
    const revision = detail?.source?.submission_revision;
    if (!evaluation.submission?.is_source_current || !revision?.is_official
      || evaluation.submission.source_revision_id !== revision.id) {
      throw new Error('제출 내용이 바뀌었습니다. 최신 제출을 확인한 뒤 평가를 시작해 주세요.');
    }
    return {
      submissionId: evaluation.submission.id,
      body: evaluateSubmissionCommand(commandId, {
        id: evaluation.submission.id,
        official_revision_id: revision.id,
        official_revision: revision,
      }),
    };
  }

  function runPendingMessage(run) {
    if (!run || !['queued', 'leased', 'running', 'retry_wait'].includes(run.state)) return null;
    return 'AI가 생성하고 있습니다. 완료되면 자동으로 반영됩니다.';
  }

  function feedbackTone(stateValue) {
    if (stateValue === 'approved') return 'success';
    if (stateValue === 'rejected') return 'danger';
    if (stateValue === 'ai_draft' || stateValue === 'teacher_draft' || stateValue === 'stale') return 'attention';
    return 'neutral';
  }

  function renderFeedbackContent(detail, feedback) {
    const profile = feedbackProfile(feedback);
    if (!profile) return null;
    const value = node('div', 'oj-ai-submission-review__feedback-readonly');
    if (profile.overall_feedback) {
      const overall = node('div');
      append(overall, node('strong', '', '종합 의견'), node('p', '', profile.overall_feedback));
      value.appendChild(overall);
    }
    const criterionItems = Array.isArray(profile.criterion_feedback) ? profile.criterion_feedback : [];
    if (criterionItems.length) {
      const criteria = node('div', 'oj-ai-submission-review__feedback-readonly-criteria');
      criterionItems.forEach((item) => {
        const article = node('article');
        append(
          article,
          node('h4', '', bindingLabel(detail, item)),
          node('strong', '', '잘한 점'),
          node('p', '', item.strength || '-'),
          node('strong', '', '다음에 해볼 것'),
          node('p', '', item.next_step || '-')
        );
        criteria.appendChild(article);
      });
      value.appendChild(criteria);
    }
    const nextSteps = Array.isArray(profile.next_steps) ? profile.next_steps.filter(Boolean) : [];
    if (nextSteps.length) {
      const block = node('div');
      block.appendChild(node('strong', '', '다음 단계'));
      const list = node('ul', 'oj-ai-submission-review__feedback-next-list');
      nextSteps.forEach((item) => list.appendChild(node('li', '', item)));
      block.appendChild(list);
      value.appendChild(block);
    }
    return value;
  }

  function feedbackEditor(detail, feedback = null) {
    const profile = feedbackProfile(feedback) || {};
    const previous = new Map((Array.isArray(profile.criterion_feedback) ? profile.criterion_feedback : []).map((item) => [item.binding_key, item]));
    const editor = node('div', 'oj-ai-submission-review__feedback-editor');
    const criteria = node('div', 'oj-ai-submission-review__feedback-criteria');
    officialFeedbackItems(detail).forEach((item) => {
      const saved = previous.get(item.binding_key) || {};
      const article = node('article', 'oj-ai-submission-review__feedback-criterion');
      article.dataset.feedbackBindingKey = item.binding_key;
      article.appendChild(node('h4', '', bindingLabel(detail, item)));
      const strengthLabel = node('label');
      strengthLabel.appendChild(node('span', '', '잘한 점'));
      const strength = node('textarea');
      strength.rows = 3;
      strength.maxLength = 600;
      strength.dataset.feedbackField = 'strength';
      strength.value = saved.strength || '';
      strengthLabel.appendChild(strength);
      const nextLabel = node('label');
      nextLabel.appendChild(node('span', '', '다음에 해볼 것'));
      const next = node('textarea');
      next.rows = 3;
      next.maxLength = 600;
      next.dataset.feedbackField = 'criterion-next-step';
      next.value = saved.next_step || '';
      nextLabel.appendChild(next);
      append(article, strengthLabel, nextLabel);
      criteria.appendChild(article);
    });
    editor.appendChild(criteria);
    const overallLabel = node('label', 'oj-ai-submission-review__feedback-field');
    overallLabel.appendChild(node('span', '', '종합 의견'));
    const overall = node('textarea');
    overall.rows = 4;
    overall.maxLength = 2000;
    overall.dataset.feedbackField = 'overall';
    overall.value = profile.overall_feedback || '';
    overallLabel.appendChild(overall);
    const nextStepsLabel = node('label', 'oj-ai-submission-review__feedback-field');
    nextStepsLabel.appendChild(node('span', '', '다음 단계'));
    const nextSteps = node('textarea');
    nextSteps.rows = 3;
    nextSteps.maxLength = 902;
    nextSteps.placeholder = '한 줄에 하나, 최대 3개';
    nextSteps.dataset.feedbackField = 'next-steps';
    nextSteps.value = (Array.isArray(profile.next_steps) ? profile.next_steps : []).join('\n');
    nextStepsLabel.appendChild(nextSteps);
    append(editor, overallLabel, nextStepsLabel);
    appendWritingCheck(editor);
    return editor;
  }

  function renderFeedbackHistory(detail) {
    const items = Array.isArray(detail.feedback) ? detail.feedback : [];
    if (!items.length) return null;
    const value = node('details', 'oj-ai-submission-review__feedback-history');
    value.appendChild(node('summary', '', `작성 이력 ${items.length}`));
    const list = node('ul', 'oj-ai-submission-review__timeline');
    [...items].reverse().forEach((item) => {
      const entry = node('li');
      append(
        entry,
        node('strong', '', `기록 ${item.revision_no}`),
        node('span', '', FEEDBACK_LABELS[item.state] || '확인'),
        node('span', '', dateLabel(item.created_at_utc))
      );
      list.appendChild(entry);
    });
    value.appendChild(list);
    return value;
  }

  function renderFeedback(detail) {
    const feedbackItems = Array.isArray(detail.feedback) ? detail.feedback : [];
    const latest = latestFeedback(detail);
    const value = section('학생 피드백', feedbackItems.length);
    const official = officialReview(detail);
    if (!official || !detail.review_precondition?.expected_official_review_id) {
      value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', '점수를 먼저 확정하세요.'));
      return value;
    }
    const header = node('div', 'oj-ai-submission-review__feedback-header');
    append(
      header,
      node('p', '', latest ? '학생에게 전할 내용을 확인하세요.' : '학생에게 전할 내용을 작성하세요.'),
      badge(latest ? (FEEDBACK_LABELS[latest.state] || '확인') : '작성 전', feedbackTone(latest?.state))
    );
    value.appendChild(header);

    if (latest?.state === 'approved') {
      const approved = node('div', 'oj-ai-submission-review__feedback-approved');
      append(approved, node('strong', '', '승인됨'), node('span', '', '공개 상태: ' + (RELEASE_LABELS[detail.evaluation.release?.state] || '미공개')));
      value.appendChild(approved);
      value.appendChild(renderFeedbackContent(detail, latest));
      if (state.canReview) {
        const approvedActions = node('div', 'oj-ai-submission-review__feedback-actions');
        approvedActions.appendChild(feedbackButton('승인 회수', 'withdraw-approval', 'oj-ai-submission-review__secondary'));
        value.appendChild(approvedActions);
      }
      append(value, renderFeedbackHistory(detail));
      return value;
    }

    if (latest?.state === 'rejected' || latest?.state === 'stale') {
      const profile = feedbackProfile(latest);
      const message = latest.state === 'stale'
        ? '점수가 바뀌었습니다. 새 피드백을 준비하세요.'
        : profile?.reason || '새 피드백을 작성하세요.';
      const warning = node('p', 'oj-ai-submission-review__feedback-warning', message);
      warning.dataset.tone = latest.state === 'rejected' ? 'danger' : 'attention';
      value.appendChild(warning);
    }
    if (latest?.state === 'ai_draft' && feedbackProfile(latest)?.safety_flags?.length) {
      value.appendChild(node('p', 'oj-ai-submission-review__feedback-warning', 'AI 초안을 직접 확인해 주세요.'));
    }

    if (!latest || ['rejected', 'stale'].includes(latest.state)) {
      const run = latestRunForOperation(detail, 'feedback_draft');
      const failure = runFailureMessage(run, 'AI 피드백 생성');
      const pending = runPendingMessage(run);
      if (failure) {
        const warning = node('p', 'oj-ai-submission-review__feedback-warning', failure);
        warning.dataset.tone = 'danger';
        value.appendChild(warning);
      } else if (pending) {
        value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', pending));
      }
    }

    const editable = ['ai_draft', 'teacher_draft'].includes(latest?.state);
    if (state.canReview) {
      value.appendChild(feedbackEditor(detail, editable ? latest : null));
      const actions = node('div', 'oj-ai-submission-review__feedback-actions');
      const feedbackGenerating = 'feedback_draft' === state.pollingOperation;
      if (!latest || ['rejected', 'stale'].includes(latest.state)) {
        const generateButton = feedbackButton(feedbackGenerating ? 'AI 초안 생성 중...' : 'AI 초안', 'generate', 'oj-ai-submission-review__secondary');
        if (feedbackGenerating) generateButton.disabled = true;
        actions.appendChild(generateButton);
      }
      actions.appendChild(feedbackButton(editable ? '수정 저장' : '초안 저장', 'save', 'oj-ai-submission-review__secondary'));
      if (editable) actions.appendChild(feedbackButton('기각', 'reject', 'oj-ai-submission-review__danger-link'));
      if (latest?.state === 'teacher_draft') actions.appendChild(feedbackButton('승인', 'approve', 'oj-ai-submission-review__primary'));
      value.appendChild(actions);
    } else if (latest) {
      value.appendChild(renderFeedbackContent(detail, latest));
    } else {
      value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', '작성된 피드백이 없습니다.'));
    }
    append(value, renderFeedbackHistory(detail));
    return value;
  }

  function studentNoteTone(stateValue) {
    if (stateValue === 'approved') return 'success';
    if (stateValue === 'rejected') return 'danger';
    if (stateValue === 'ai_draft' || stateValue === 'teacher_draft' || stateValue === 'superseded') return 'attention';
    return 'neutral';
  }

  function studentNoteLatestRevision(noteDetail) {
    const revisions = Array.isArray(noteDetail?.revisions) ? noteDetail.revisions : [];
    return revisions.length ? revisions[revisions.length - 1] : null;
  }

  function studentNoteEvidenceItems(noteDetail) {
    const evidence = studentNoteLatestRevision(noteDetail)?.content?.evidence;
    return Array.isArray(evidence) ? evidence : [];
  }

  function studentNoteEditor(noteDetail) {
    const latest = studentNoteLatestRevision(noteDetail);
    const content = latest.content;
    const usedKeys = new Set([
      ...(content.summary?.evidence_keys || []),
      ...content.strengths.flatMap((item) => item.evidence_keys || []),
      ...content.support_suggestions.flatMap((item) => item.evidence_keys || []),
    ]);
    const editor = node('div', 'oj-ai-submission-review__student-note-editor');
    const evidenceBlock = node('div', 'oj-ai-submission-review__student-note-evidence');
    evidenceBlock.appendChild(node('strong', '', '사용할 근거 선택'));
    studentNoteEvidenceItems(noteDetail).forEach((item) => {
      const label = node('label', 'oj-ai-submission-review__student-note-evidence-item');
      const checkbox = node('input');
      checkbox.type = 'checkbox';
      checkbox.dataset.studentNoteField = 'evidence';
      checkbox.value = item.evidence_key;
      checkbox.checked = usedKeys.has(item.evidence_key);
      append(label, checkbox, node('span', '', item.observation));
      evidenceBlock.appendChild(label);
    });
    editor.appendChild(evidenceBlock);

    const summaryLabel = node('label', 'oj-ai-submission-review__feedback-field');
    summaryLabel.appendChild(node('span', '', '학생부 기록 초안'));
    const summary = node('textarea');
    summary.rows = 4;
    summary.maxLength = 2000;
    summary.dataset.studentNoteField = 'summary';
    summary.value = content.summary?.text || '';
    summaryLabel.appendChild(summary);

    const strengthsLabel = node('label', 'oj-ai-submission-review__feedback-field');
    strengthsLabel.appendChild(node('span', '', '강점 (선택, 최대 3개)'));
    const strengths = node('textarea');
    strengths.rows = 3;
    strengths.dataset.studentNoteField = 'strengths';
    strengths.value = content.strengths.map((item) => item.text).join('\n');
    strengthsLabel.appendChild(strengths);

    const suggestionsLabel = node('label', 'oj-ai-submission-review__feedback-field');
    suggestionsLabel.appendChild(node('span', '', '지도 참고사항 (학생부 기록과 별도, 최대 3개)'));
    const suggestions = node('textarea');
    suggestions.rows = 3;
    suggestions.dataset.studentNoteField = 'support-suggestions';
    suggestions.value = content.support_suggestions.map((item) => item.text).join('\n');
    suggestionsLabel.appendChild(suggestions);

    append(editor, summaryLabel, strengthsLabel, suggestionsLabel);
    appendWritingCheck(editor, true);
    return editor;
  }

  function appendWritingCheck(editor, schoolRecord = false) {
    editor.dataset.reportWriting = schoolRecord ? 'school-record' : 'feedback';
    const warning = node('p', 'oj-ai-submission-review__feedback-warning');
    warning.dataset.writingCheck = '';
    warning.setAttribute('role', 'status');
    editor.appendChild(warning);
    updateWritingCheck(editor);
  }

  function updateWritingCheck(editor) {
    const warning = editor.querySelector('[data-writing-check]');
    const values = [...editor.querySelectorAll('textarea')].map((control) => control.value);
    const issues = reportWritingIssues(values, editor.dataset.reportWriting === 'school-record');
    warning.textContent = issues.join(' ');
    warning.hidden = issues.length === 0;
  }

  function studentNoteWritingGuidance() {
    const guidance = node('details', 'oj-ai-submission-review__feedback-history');
    guidance.appendChild(node('summary', '', '학생부 특기사항 작성요령'));
    const list = node('ul', 'oj-ai-submission-review__feedback-next-list');
    [
      '학생참여형 수업과 수업 연계 수행평가에서 교사가 관찰·평가한 내용만 기록합니다.',
      '성취기준에 따른 성취 특성, 참여 정도, 자기주도적 학습의 변화와 성장을 근거가 있는 범위에서 서술합니다.',
      '실제로 이해·수행한 내용과 학습 특성을 적습니다. 보고서의 자기 진술만으로 참여 태도나 성장을 단정하지 않습니다.',
      '명사형으로 종결합니다. 예: 설명함. 비교하여 분석함. 오류를 찾아 수정함. 문제 해결 과정이 체계적임.',
      '‘하였음’, ‘할 수 있음’을 일괄 금지하지 않습니다. 실제 관찰·평가 근거가 있어야 합니다.',
      '한글 표기를 원칙으로 하고 아라비아 숫자를 사용합니다. 총 500자 안에서 이 활동의 분량만 배정합니다.',
      '교외 실적, 외부 시험·자격, 가정 배경 등 기재 제한 사항은 넣지 않고, 지도 참고사항은 학생부 기록과 분리합니다. AI 초안은 교사가 실제 근거에 맞게 검토·수정합니다.',
    ].forEach((text) => list.appendChild(node('li', '', text)));
    guidance.appendChild(list);
    return guidance;
  }

  function renderStudentNoteContent(noteDetail) {
    const content = studentNoteLatestRevision(noteDetail).content;
    const value = node('div', 'oj-ai-submission-review__feedback-readonly');
    const summary = node('div');
    append(summary, node('strong', '', '학생부 기록 초안'), node('p', '', content.summary?.text || '-'));
    value.appendChild(summary);
    if (content.strengths.length) {
      const block = node('div');
      block.appendChild(node('strong', '', '강점'));
      const list = node('ul', 'oj-ai-submission-review__feedback-next-list');
      content.strengths.forEach((item) => list.appendChild(node('li', '', item.text)));
      block.appendChild(list);
      value.appendChild(block);
    }
    if (content.support_suggestions.length) {
      const block = node('div');
      block.appendChild(node('strong', '', '지도 참고사항 (학생부 기록과 별도)'));
      const list = node('ul', 'oj-ai-submission-review__feedback-next-list');
      content.support_suggestions.forEach((item) => list.appendChild(node('li', '', item.text)));
      block.appendChild(list);
      value.appendChild(block);
    }
    return value;
  }

  function renderStudentNoteHistory(noteDetail) {
    const items = Array.isArray(noteDetail?.revisions) ? noteDetail.revisions : [];
    if (!items.length) return null;
    const value = node('details', 'oj-ai-submission-review__feedback-history');
    value.appendChild(node('summary', '', `작성 이력 ${items.length}`));
    const list = node('ul', 'oj-ai-submission-review__timeline');
    [...items].reverse().forEach((item) => {
      const entry = node('li');
      append(
        entry,
        node('strong', '', `기록 ${item.revision_no}`),
        node('span', '', STUDENT_NOTE_LABELS[item.state] || '확인'),
        node('span', '', dateLabel(item.created_at_utc))
      );
      list.appendChild(entry);
    });
    value.appendChild(list);
    return value;
  }

  function renderStudentNote(detail) {
    if (!state.canManageStudentNotes) return null;
    const official = officialReview(detail);
    const value = section('학생 특기사항');
    value.appendChild(studentNoteWritingGuidance());
    if (!official || !detail.review_precondition?.expected_official_review_id) {
      value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', '점수를 먼저 확정하세요.'));
      return value;
    }
    if (state.studentNoteLoading) {
      value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', '특기사항을 불러오는 중입니다.'));
      return value;
    }
    const noteDetail = state.studentNote;
    const latest = studentNoteLatestRevision(noteDetail);
    const header = node('div', 'oj-ai-submission-review__feedback-header');
    append(
      header,
      node('p', '', latest ? '학생 특기사항을 확인하세요.' : '학생 특기사항을 작성하세요.'),
      badge(latest ? (STUDENT_NOTE_LABELS[latest.state] || '확인') : '작성 전', studentNoteTone(latest?.state))
    );
    value.appendChild(header);

    if (latest?.state === 'approved') {
      const approved = node('div', 'oj-ai-submission-review__feedback-approved');
      append(approved, node('strong', '', '승인됨'), node('span', '', latest.include_in_reports ? '보고서에 포함됨' : '보고서 미포함'));
      value.appendChild(approved);
      value.appendChild(renderStudentNoteContent(noteDetail));
      const inclusionActions = node('div', 'oj-ai-submission-review__feedback-actions');
      inclusionActions.appendChild(studentNoteButton(
        latest.include_in_reports ? '보고서에서 제외' : '보고서에 포함',
        latest.include_in_reports ? 'exclude' : 'include',
        'oj-ai-submission-review__secondary'
      ));
      if (latest.include_in_reports) {
        inclusionActions.appendChild(node('span', 'oj-ai-submission-review__feedback-warning', '보고서 포함을 해제하면 승인을 회수할 수 있습니다.'));
      } else {
        inclusionActions.appendChild(studentNoteButton('승인 회수', 'withdraw-approval', 'oj-ai-submission-review__secondary'));
      }
      value.appendChild(inclusionActions);
      append(value, renderStudentNoteHistory(noteDetail));
      return value;
    }

    if (latest?.state === 'rejected' || latest?.state === 'superseded') {
      const message = latest.state === 'superseded'
        ? '평가가 갱신되어 특기사항을 다시 작성해야 합니다.'
        : '새 특기사항을 작성하세요.';
      const warning = node('p', 'oj-ai-submission-review__feedback-warning', message);
      warning.dataset.tone = latest.state === 'rejected' ? 'danger' : 'attention';
      value.appendChild(warning);
    }

    if (!latest || ['rejected', 'superseded'].includes(latest.state)) {
      const run = latestRunForOperation(detail, 'special_note_draft');
      const failure = runFailureMessage(run, 'AI 특기사항 생성');
      const pending = runPendingMessage(run);
      if (failure) {
        const warning = node('p', 'oj-ai-submission-review__feedback-warning', failure);
        warning.dataset.tone = 'danger';
        value.appendChild(warning);
      } else if (pending) {
        value.appendChild(node('p', 'oj-ai-submission-review__feedback-empty', pending));
      }
    }

    const editable = ['ai_draft', 'teacher_draft'].includes(latest?.state);
    if (editable) {
      value.appendChild(studentNoteEditor(noteDetail));
    }
    const actions = node('div', 'oj-ai-submission-review__feedback-actions');
    const noteGenerating = 'special_note_draft' === state.pollingOperation;
    if (!latest || ['rejected', 'superseded'].includes(latest.state)) {
      const generateButton = studentNoteButton(noteGenerating ? 'AI 특기사항 생성 중...' : 'AI 특기사항 생성', 'generate', 'oj-ai-submission-review__secondary');
      if (noteGenerating) generateButton.disabled = true;
      actions.appendChild(generateButton);
    }
    if (editable) {
      actions.appendChild(studentNoteButton('수정 저장', 'save', 'oj-ai-submission-review__secondary'));
      actions.appendChild(studentNoteButton('기각', 'reject', 'oj-ai-submission-review__danger-link'));
    }
    if (latest?.state === 'teacher_draft') {
      actions.appendChild(studentNoteButton('승인', 'approve', 'oj-ai-submission-review__primary'));
    }
    value.appendChild(actions);
    append(value, renderStudentNoteHistory(noteDetail));
    return value;
  }

  let detailBaseline = null;
  let detailScrollSelection = '';
  const gradeDrafts = new Map();
  const gradeDraftKey = () => `oj-ai-native-grade:${root.dataset.actorId}:${currentContext()?.revision}:${currentAssignment()?.id}:${state.selectedType}:${state.selectedId}`;
  const gradeBasis = () => JSON.stringify(state.detail?.review_precondition || state.candidateDetail?.submission?.official_revision || {});
  function preserveGradeDraft() {
    const controls=[...elements.detail.querySelectorAll('[data-binding-key]')].map(article=>({key:article.dataset.bindingKey,score:article.querySelector('[data-review-field="official-points"]')?.value ?? '',reason:article.querySelector('[data-review-field="reason-code"]')?.value || '',note:article.querySelector('[data-review-field="reason-note"]')?.value || '',source:article.dataset.selectionSource}));
    if(!controls.length)return;
    const draft={basis:gradeBasis(),controls};gradeDrafts.set(gradeDraftKey(),draft);
    try{sessionStorage.setItem(gradeDraftKey(),JSON.stringify(draft));}catch(_){/* Native server save is authoritative. */}
  }
  function clearGradeDraft() {gradeDrafts.delete(gradeDraftKey());try{sessionStorage.removeItem(gradeDraftKey());}catch(_){/* No browser persistence available. */}}
  function restoreGradeDraft() {
    let draft=gradeDrafts.get(gradeDraftKey());if(!draft){try{draft=JSON.parse(sessionStorage.getItem(gradeDraftKey())||'null');}catch(_){return;}}
    if(!draft || draft.basis!==gradeBasis())return;
    for(const saved of draft.controls){const article=[...elements.detail.querySelectorAll('[data-binding-key]')].find(x=>x.dataset.bindingKey===saved.key);if(!article)continue;article.dataset.selectionSource=saved.source||'teacher_assigned';
      const input=article.querySelector('[data-review-field="official-points"]');if(input&&!input.disabled)input.value=saved.score;
      for(const radio of article.querySelectorAll('[data-review-field="rubric-level"]'))radio.checked=saved.score!==''&&radio.value===saved.score;
      const reason=article.querySelector('[data-review-field="reason-code"]'),note=article.querySelector('[data-review-field="reason-note"]');if(reason)reason.value=saved.reason;if(note)note.value=saved.note;updateCriterion(article);}
  }
  const nativeDocumentChanges = () => [...elements.detail.querySelectorAll('[data-native-documents]')].some(host=>host.nativeDocumentDirty?.());
  function preserveDetailDrafts() {preserveGradeDraft();elements.detail.querySelectorAll('[data-native-documents]').forEach(host=>host.nativeDocumentPreserve?.());}
  const detailInputs = () => JSON.stringify([...elements.detail.querySelectorAll('input,textarea,select')].filter(control => !control.closest('[data-answer-history],[data-exception-policy],[data-native-documents]')).map(control => [control.name, control.type, control.value, control.checked]));
  const hasDetailChanges = () => nativeDocumentChanges() || (detailBaseline !== null && detailInputs() !== detailBaseline)
    || [...elements.detail.querySelectorAll('[data-exception-policy]')].some(form => policyInputs(form) !== form.dataset.baseline);
  const canLeaveDetail = () => {if(state.submitting)return false;if(!hasDetailChanges())return true;if(!window.confirm('저장하지 않은 채점 또는 문서 초안이 있습니다. 이 브라우저에 학생별로 보관하고 이동할까요? 서버 저장은 별도입니다.'))return false;preserveDetailDrafts();return true;};
  function replaceDetail(content) {
    const selection = `${state.selectedType}:${state.selectedId}`;
    if (selection !== detailScrollSelection) {
      elements.detail.scrollTop = 0;
      elements.detail.scrollLeft = 0;
      detailScrollSelection = selection;
    }
    preserveScrollPosition(elements.detail, () => elements.detail.replaceChildren(content));
    detailBaseline = detailInputs();
    restoreGradeDraft();
    scheduleWorkspaceViewport();
  }

  function scheduleWorkspaceViewport() {
    // The score body follows page height, including long source answers and rubric text.
    root.style.removeProperty('--oj-ai-review-height');
  }
  document.addEventListener('ojai:before-navigation', event => {
    if (workflowBusy()) { event.preventDefault(); showNotice('일괄 작업을 중지하고 처리 현황을 닫은 뒤 이동해 주세요.'); return; }
    if (!canLeaveDetail()) event.preventDefault();
  });
  window.addEventListener('beforeunload', event => { if(hasDetailChanges() || state.batch?.controller.snapshot().running || workflowBusy()){event.preventDefault();event.returnValue='';} });
  root.addEventListener('click', event => {
    if (contextsLoading) { event.preventDefault(); event.stopImmediatePropagation(); return; }
    if (state.scoreDownloading && !event.target.closest('[data-review-role="score-download-dialog"]')) { event.preventDefault(); event.stopImmediatePropagation(); return; }
    if (workflowBusy() && !event.target.closest('[data-workflow-control]') && !elements.workflowDialog?.contains(event.target)) {
      event.preventDefault(); event.stopImmediatePropagation(); return;
    }
    const action=event.target.closest('[data-review-action]')?.dataset.reviewAction;
    if(['select','refresh','detail-refresh'].includes(action) && !canLeaveDetail()){event.preventDefault();event.stopImmediatePropagation();}
  }, true);
  root.addEventListener('focusin', event => { if([fields.context,fields.assignment,fields.state,fields.submissionStatus].includes(event.target))event.target.dataset.navigationPreviousValue=event.target.value; });
  root.addEventListener('change', event => {
    if (contextsLoading) { event.stopImmediatePropagation(); return; }
    if(![fields.context,fields.assignment,fields.state,fields.submissionStatus].includes(event.target))return;
    if(!canLeaveDetail()){event.target.value=event.target.dataset.navigationPreviousValue || '';event.stopImmediatePropagation();}
  }, true);

  function workflowLink(stage, label) {
    if(window.OJAIWorkflow.canNavigate && !window.OJAIWorkflow.canNavigate(stage))return document.createDocumentFragment();
    const link = node('a', 'oj-ai-submission-review__secondary ojp-action-link', label);
    link.href = window.OJAIWorkflow.url(stage, { evaluation_id: state.detail?.evaluation?.id });
    link.dataset.workflowStep = stage;
    return link;
  }

  function renderScoreStatus(detail) {
    if (scoreApproved(detail) || foreignApproval(detail)) return null;
    if (manualScore(detail) || (!scorePending(detail) && detail.selected_result && !selectedScoreRejection(detail) && !detail.selected_result.abstained)) {
      if (!state.canAssess || !detail.evaluation?.submission?.is_source_current) return null;
      const actions = node('div', 'oj-ai-submission-review__review-actions');
      const evaluate = button(manualScore(detail) ? 'AI 평가 시작' : 'AI 재채점', manualScore(detail) ? 'evaluate-submission' : 'retry-evaluation', 'oj-ai-submission-review__primary');
      evaluate.disabled = state.submitting;
      actions.appendChild(evaluate);
      return actions;
    }
    const evaluation = detail.evaluation;
    const rejection = selectedScoreRejection(detail);
    const failed = evaluation.state === 'failed';
    const cancelled = evaluation.state === 'cancelled';
    const pending = scorePending(detail);
    const abstained = Boolean(detail.selected_result?.abstained);
    if (!pending && !failed && !cancelled && !rejection && !abstained && detail.selected_result) return null;
    const title = pending ? 'AI 평가 진행 상태' : failed ? '평가 실패' : cancelled ? '평가 취소' : rejection ? 'AI 점수 반려' : abstained ? 'AI 판단 보류' : '평가 상태';
    const status = section(title);
    const latestRun = latestRunForOperation(detail, 'score');
    const message = pending
      ? evaluation.state === 'running' ? '서버에서 AI 평가를 진행하고 있습니다.' : '평가 작업이 서버 대기열에 등록되어 있습니다.'
      : failed ? (runFailureMessage(latestRun, 'AI 평가') || 'AI 평가에 실패했습니다. 다시 시도해 주세요.')
        : cancelled ? 'AI 평가가 취소되었습니다.' : rejection ? '이 AI 점수는 반려되었습니다.' : abstained ? '항목별 보류 사유를 확인한 뒤 재채점하거나 직접 점수를 입력할 수 있습니다.' : '표시할 AI 평가 결과가 없습니다.';
    status.appendChild(node('p', 'oj-ai-submission-review__summary-text', message));
    if (rejection?.reason) status.appendChild(node('p', '', `반려 사유: ${rejection.reason}`));
    if (state.canAssess && canRetryScore(detail)) {
      const retry = button(rejection || abstained ? 'AI 재채점' : 'AI 평가 다시 시작', 'retry-evaluation', 'oj-ai-submission-review__primary');
      retry.disabled = state.submitting;
      status.appendChild(retry);
    }
    if (state.canReview && (!detail.selected_result || failed || cancelled) && !pending && evaluation.submission?.is_source_current) {
      const manual = button('채점 루브릭 열기', 'manual-assessment', 'oj-ai-submission-review__secondary');
      manual.disabled = state.submitting;
      status.appendChild(manual);
    }
    return status;
  }

  // Result publishing (결과 공개) lives in the report stage: what students see now next to the confirmed result.
  function releaseComparison(detail) {
    const comparison = node('div', 'oj-ai-release-comparison');
    const published = section('현재 학생에게 공개된 내용');
    const currentId = detail.evaluation.release?.current_id;
    const current = detail.releases?.find(row => row.is_current && row.id === currentId);
    const snapshot = current?.student_projection?.value;
    if (detail.evaluation.release?.state === 'withdrawn') published.appendChild(node('p', '', '회수된 결과입니다.'));
    else if (!currentId) published.appendChild(node('p', '', '공개된 결과가 없습니다.'));
    else if (!snapshot) published.appendChild(node('p', '', '현재 공개본을 확인할 수 없습니다.'));
    else {
      published.appendChild(node('p', '', snapshot.score.visibility === 'hidden' ? '점수 비공개' : '공개 점수: ' + snapshot.score.total));
      if (snapshot.score.visibility === 'total_and_criteria') {
        for (const row of snapshot.score.criteria) published.appendChild(node('p', '', row.label + ': ' + row.points + ' / ' + row.maximum_points));
      }
      published.appendChild(node('p', '', snapshot.feedback.visibility === 'shown' ? snapshot.feedback.overall_feedback : '피드백 비공개'));
    }
    const preview = section('새 확정본 · 공개 전');
    const official = officialReview(detail);
    preview.appendChild(node('p', '', '확정 점수: ' + scoreLabel(official.official_score, detail.selected_result?.maximum_score)));
    const feedback = latestFeedback(detail);
    if (feedback?.state === 'approved') append(preview, renderFeedbackContent(detail, feedback));
    else preview.appendChild(node('p', '', '승인된 학생 피드백이 없습니다. 피드백을 먼저 승인해 주세요.'));
    append(comparison, published, preview);
    return comparison;
  }

  function documentRoster() {
    return visibleItems().map(row => ({
      studentId: Number(row.learner?.user_id),
      name: row.learner?.management_name || row.learner?.display_name || '학생',
      assignmentTitle: [row.scopeContext?.label, row.assignment?.title].filter(Boolean).join(' · '),
      context: { source: 'oj-ai-dashboard', evaluation: 'worksheet:' + row.assignment.id, assignment: 'worksheet:' + row.assignment.id, student: Number(row.learner?.user_id) },
    }));
  }

  function mountNativeDocuments(item, detail = null) {
    root.dataset.nativeDocumentsActive = 'true';
    const host = node('section', 'oj-ai-native-documents');
    host.dataset.nativeDocuments = '';
    replaceDetail(host);
    const assignment = item.assignment;
    window.OJAINativeDocuments.mount(host, {
      context: { source: 'oj-ai-dashboard', evaluation: 'worksheet:' + assignment.id, assignment: 'worksheet:' + assignment.id, student: Number(item.learner.user_id) },
      request, actorId: root.dataset.actorId,
      studentName: item.learner.management_name || item.learner.display_name || '학생', title: assignment.title,
      roster: documentRoster,
      bulkToolbar: !!root.querySelector('[data-native-document-bulk]'),
      canReview: state.canReview, canNote: state.canManageStudentNotes, canReport: root.dataset.canReport === '1', canPublish: root.dataset.canPublish === '1', publicationOnly: workflowStage === 'release',
      legacy: detail ? () => {
        const dialog = node('dialog', 'oj-ai-native-report-dialog');
        const close = button('닫기', 'close-legacy-documents', 'oj-ai-submission-review__secondary');
        close.addEventListener('click', () => dialog.close());
        append(dialog, node('h2', '', '기존 피드백·특기사항 이력'), close, renderFeedback(detail));
        const note = renderStudentNote(detail); if (note) dialog.append(note);
        host.append(dialog); dialog.addEventListener('close', () => dialog.remove(), { once: true }); dialog.showModal();
      } : undefined,
    });
  }

  function renderDetail() {
    const detail = state.detail;
    if (!detail?.evaluation) {
      renderEmptyDetail('결과가 없습니다.', '제출을 다시 선택해 주세요.');
      return;
    }
    const fragment = document.createDocumentFragment();
    const context = node('header', 'oj-ai-review-context');
    append(context, detailHeader(detail), metrics(detail));
    fragment.appendChild(context);
    if (workflowStage !== 'assessment' && window.OJAINativeDocuments) {
      mountNativeDocuments(detail.evaluation, detail);
      return;
    }
    delete root.dataset.nativeDocumentsActive;
    if (workflowStage !== 'assessment') {
      if (!officialReview(detail)) {
        append(fragment, node('p', '', '점수를 먼저 확정해 주세요.'), workflowLink('assessment', '점수 검토'));
      } else if (workflowStage === 'release') {
        if (root.dataset.canPublish === '1') fragment.appendChild(releaseComparison(detail));
      } else {
        const outputs = node('div', 'oj-ai-review-output-workspace');
        outputs.ariaLabel = '피드백과 특기사항';
        if (state.canReview || state.canManageStudentNotes) {
          outputs.appendChild(renderFeedback(detail));
          const note = renderStudentNote(detail);
          if (note) outputs.appendChild(note);
          const actions = node('div', 'oj-ai-submission-review__feedback-actions');
          append(actions, workflowLink('summary', '보고서'));
          outputs.appendChild(actions);
        }
        fragment.appendChild(outputs);
      }
      replaceDetail(fragment);
      return;
    }
    const result = detail.selected_result;
    if (scoreApproved(detail)) fragment.appendChild(reviewActions(detail) || node('p', 'oj-ai-submission-review__official-score', '점수 승인 완료'));
    const scoreStatus = renderScoreStatus(detail);
    if (scoreStatus) fragment.appendChild(scoreStatus);
    if (!result) { replaceDetail(fragment); return; }
    const workspace = node('div', 'oj-ai-review-grade-workspace');
    const evidence = node('section', 'oj-ai-review-evidence');
    evidence.ariaLabel = '학생 제출과 채점 근거';
    const rubric = node('section', 'oj-ai-review-rubric');
    rubric.ariaLabel = '루브릭 점수 검토';
    const attention=renderReviewAttention(detail);if(attention){const drawer=node('details','oj-ai-native-grade-attention');drawer.append(node('summary','','교사 확인 사항'),attention);rubric.append(drawer);}
    if (!scoreApproved(detail) && !manualScore(detail) && (result.safety_flagged || result.abstained)) {
      const warning = node('div', 'oj-ai-submission-review__warning');
      warning.dataset.tone = result.safety_flagged ? 'danger' : 'attention';
      append(warning, node('strong', '', result.safety_flagged ? '직접 확인이 필요합니다.' : 'AI가 일부 점수를 판단하지 못했습니다.'), node('span', '', '학생 답변과 근거를 확인한 뒤 점수를 입력하세요.'));
      rubric.appendChild(warning);
    }
    const responses = section('학생 답변', detail.source?.responses?.length || 0);
    responses.appendChild(renderResponses(detail));
    evidence.appendChild(responses);
    evidence.appendChild(answerHistoryPanel(detail.evaluation.submission?.id));
    if (!manualScore(detail)) {
      const summary = section('AI 평가 요약');
      summary.appendChild(node('p', 'oj-ai-submission-review__summary-text', result.summary));
      evidence.appendChild(summary);
    }
    const criteria = section('점수와 근거', result.items?.length || 0);
    const previous = latestReviewItems(detail);
    const list = node('div', 'oj-ai-submission-review__criteria');
    (result.items || []).forEach(item => list.appendChild(renderCriterion(detail, item, previous.get(item.binding_key))));
    criteria.appendChild(list);
    const actions = scoreApproved(detail) ? null : reviewActions(detail);
    rubric.appendChild(criteria);
    if(actions){actions.classList.add('oj-ai-native-grade-footer');rubric.appendChild(actions);}
    if (result.limitations?.length) {
      const limitations = section('확인 사항', result.limitations.length);
      const listNode = node('ul', 'oj-ai-submission-review__limitations');
      result.limitations.forEach(item => listNode.appendChild(node('li', '', item)));
      limitations.appendChild(listNode);
      rubric.appendChild(limitations);
    }
    append(workspace, evidence, rubric);
    fragment.appendChild(workspace);
    const history = renderReviewHistory(detail);
    if (history) fragment.appendChild(history);
    if (officialReview(detail)) fragment.appendChild(workflowLink('report', '보고서 작성'));
    replaceDetail(fragment);
    updateOfficialTotal();
  }

  async function loadDetail(evaluationId) {
    scorePoller.stop();
    const selectedItem = state.items.find(item => item.id === evaluationId && itemType(item) === 'evaluation');
    if (selectedItem) activateItem(selectedItem);
    const context = currentContext();
    if (!context || !evaluationId) return;
    const scrollTop = state.selectedType === 'evaluation' && state.selectedId === evaluationId ? elements.detail.scrollTop : 0;
    if (state.detail?.evaluation?.id !== evaluationId) {
      state.draftPollToken += 1;
      state.pollingOperation = null;
    }
    state.selectedId = evaluationId;
    state.selectedType = 'evaluation';
    state.candidateDetail = null;
    renderList();
    const requestId = ++state.detailRequest;
    renderEmptyDetail('불러오는 중', '학생 답변과 평가 근거를 확인하고 있습니다.');
    const item = state.items.find((value) => value.id === evaluationId);
    const extra = item?.candidate?.id ? { result_id: item.candidate.id } : {};
    try {
      const envelope = await request(`/submission-evaluations/${encodeURIComponent(evaluationId)}?${contextQuery(context, extra)}`);
      if (requestId !== state.detailRequest) return;
      if (envelope.data?.evaluation?.id !== evaluationId) throw new Error('평가 응답을 확인할 수 없습니다.');
      state.detail = envelope.data;
      state.items = state.items.map(row => row.id === evaluationId && itemType(row) === 'evaluation'
        ? { ...row, ...state.detail.evaluation } : row);
      renderList();
      state.studentNote = null;
      const detailAssignment = state.detail?.evaluation?.assignment;
      const assignment = state.assignments.find((value) => value.id === detailAssignment?.id);
      if (detailAssignment?.id && !(requestedWorksheetId && state.assignmentScopes.length)) window.OJAIWorkflow?.setSelection({
        assignmentId: detailAssignment.id,
        assignmentTitle: detailAssignment.title,
        context,
        ...(assignment ? {
          worksheetId: assignment.worksheet_id,
          publicationId: assignment.worksheet_publication_id,
          publicationHash: assignment.publication_hash,
        } : {}),
      });
      renderDetail();
      elements.detail.scrollTop = scrollTop;
      scorePoller.start();
      refreshStudentNote();
    } catch (error) {
      if (requestId !== state.detailRequest) return;
      state.detail = null;
      renderEmptyDetail('평가를 불러오지 못했습니다.', problemMessage(error, '잠시 후 다시 시도해 주세요.'));
    }
  }

  async function loadCandidateDetail(submissionId) {
    scorePoller.stop();
    const selectedItem = state.items.find(item => item.id === submissionId && itemType(item) === 'candidate')
      || state.items.find(item => item.submission?.id === submissionId);
    if (selectedItem) activateItem(selectedItem);
    const context = currentContext();
    if (!context || !submissionId) return;
    const scrollTop = state.selectedType === 'candidate' && state.selectedId === submissionId ? elements.detail.scrollTop : 0;
    state.selectedId = submissionId;
    state.selectedType = 'candidate';
    state.detail = null;
    state.candidateDetail = null;
    state.studentNote = null;
    state.draftPollToken += 1;
    state.pollingOperation = null;
    renderList();
    if (workflowStage !== 'assessment' && window.OJAINativeDocuments && selectedItem) {
      mountNativeDocuments(selectedItem);
      return;
    }
    const requestId = ++state.detailRequest;
    renderEmptyDetail('불러오는 중', '학생의 공식 제출본을 확인하고 있습니다.');
    try {
      const envelope = await request(`/submission-evaluation-candidates/${encodeURIComponent(submissionId)}?${contextQuery(context)}`);
      if (requestId !== state.detailRequest) return;
      if (envelope.data?.submission?.id !== submissionId) throw new Error('제출 응답을 확인할 수 없습니다.');
      state.candidateDetail = envelope.data;
      renderCandidateDetail();
      elements.detail.scrollTop = scrollTop;
    } catch (error) {
      if (requestId !== state.detailRequest) return;
      if (state.candidateDetail) {
        renderCandidateDetail();
        showNotice(problemMessage(error, '채점 루브릭을 열지 못했습니다. 다시 시도해 주세요.'), 'error');
      } else renderEmptyDetail('제출을 불러오지 못했습니다.', problemMessage(error, '잠시 후 다시 시도해 주세요.'));
    }
  }

  async function findStudentNoteSummary(context, assignmentId, evaluationId) {
    const params = contextQuery(context, { assignment_id: assignmentId, limit: '50' });
    const items = await window.OJAIWorkflow.allPages(request, `/student-notes?${params}`);
    return items.find((item) => item?.evaluation?.id === evaluationId) || null;
  }

  async function loadStudentNoteDetail(noteId, context) {
    const envelope = await request(`/student-notes/${encodeURIComponent(noteId)}?${contextQuery(context)}`);
    return envelope.data;
  }

  async function refreshStudentNote() {
    if (workflowStage !== 'report') return;
    const context = currentContext();
    const detail = state.detail;
    if (!state.canManageStudentNotes || !context || !detail?.evaluation || !officialReview(detail)) {
      state.studentNote = null;
      state.studentNoteLoading = false;
      if (state.detail === detail) renderDetail();
      return;
    }
    const requestId = ++state.studentNoteRequest;
    state.studentNoteLoading = true;
    renderDetail();
    try {
      const summary = await findStudentNoteSummary(context, detail.evaluation.assignment.id, detail.evaluation.id);
      if (requestId !== state.studentNoteRequest) return;
      state.studentNote = summary ? await loadStudentNoteDetail(summary.id, context) : null;
      if (requestId !== state.studentNoteRequest) return;
    } catch (_error) {
      if (requestId !== state.studentNoteRequest) return;
      state.studentNote = null;
    } finally {
      if (requestId === state.studentNoteRequest) {
        state.studentNoteLoading = false;
        renderDetail();
      }
    }
  }

  const SETTLED_RUN_STATES = Object.freeze(['succeeded', 'failed', 'cancelled']);

  /**
   * Poll the evaluation detail (which already carries every operation's
   * latest run) until the given operation's run leaves a pending state, so
   * the teacher sees a clear "generating" indicator the whole time instead
   * of a one-shot toast that never updates. Stops as soon as the run
   * settles -- renderFeedback()/renderStudentNote() already know how to
   * show a settled success/failure from detail.runs.
   */
  async function pollDraftGeneration(evaluationId, context, operation) {
    const pollToken = ++state.draftPollToken;
    state.pollingOperation = operation;
    renderDetail();
    for (let attempt = 0; attempt < 12; attempt += 1) {
      await wait(attempt === 0 ? 900 : 1800);
      if (pollToken !== state.draftPollToken || state.detail?.evaluation?.id !== evaluationId) return;
      try {
        const envelope = await request(`/submission-evaluations/${encodeURIComponent(evaluationId)}?${contextQuery(context)}`);
        if (pollToken !== state.draftPollToken || state.detail?.evaluation?.id !== evaluationId) return;
        state.detail = envelope.data;
        const run = latestRunForOperation(state.detail, operation);
        if (run && SETTLED_RUN_STATES.includes(run.state)) {
          state.pollingOperation = null;
          if ('special_note_draft' === operation) { await refreshStudentNote(); } else { renderDetail(); }
          return;
        }
        renderDetail();
      } catch (_error) {
        // transient errors are tolerated; polling continues until the attempt budget is used.
      }
    }
    if (pollToken === state.draftPollToken) {
      state.pollingOperation = null;
      showNotice('아직 생성이 끝나지 않았습니다. 잠시 후 새로고침해 주세요.', 'error');
      renderDetail();
    }
  }

  async function loadRosterEvaluations(context, assignment, preferredId, preferredType) {
    state.rosterReady = false;
    state.rosterCutoff = '';
    updateBatchButton();
    scorePoller.stop();
    const requestId = ++state.listRequest;
    ++state.detailRequest;
    state.detail = null;
    state.candidateDetail = null;
    elements.content.hidden = true;
    elements.loadMore.hidden = true;
    elements.summary.textContent = `${context.label} · 제출 현황 확인 중`;
    showNotice('학생 명단과 제출 상태를 불러오는 중입니다.');
    window.OJAIWorkflow?.setSelection({ worksheetId: assignment.worksheet_id || requestedWorksheetId, assignmentId: assignment.id, publicationId: assignment.worksheet_publication_id, publicationHash: assignment.publication_hash, assignmentTitle: assignment.title, context });
    const scope = contextQuery(context, { assignment_id: assignment.id });
    try {
      const [rosterEnvelope, evaluations, candidates] = await Promise.all([
        request(`/submission-evaluation-roster?${scope}`),
        window.OJAIWorkflow.allPages(request, `/submission-evaluations?${scope}&limit=100`),
        (state.canAssess || state.canReview) ? window.OJAIWorkflow.allPages(request, `/submission-evaluation-candidates?${scope}&limit=100`) : Promise.resolve([]),
      ]);
      if (requestId !== state.listRequest) return;
      if (!Array.isArray(rosterEnvelope?.data?.items)) throw new Error('학생 명단 응답을 확인하지 못했습니다.');
      state.items = buildRosterItems(rosterEnvelope.data.items, evaluations, candidates, assignment, preferredId);
      state.rosterCutoff = rosterEnvelope.meta?.server_time_utc || '';
      state.rosterReady = true;
      updateBatchButton();
      state.nextEvaluationCursor = '';
      state.nextCandidateCursor = '';
      const counts = rosterCounts(state.items);
      const membershipUnavailable = rosterEnvelope.data.membership?.state === 'unavailable';
      elements.summary.textContent = `${context.label} · ${membershipUnavailable ? '기존 배포 기록' : '전체'} ${counts.total}명 · 제출 ${counts.submitted}명 · 미제출 ${counts.not_submitted}명${counts.not_assigned ? ` · 배포 대상 아님 ${counts.not_assigned}명` : ''}`;
      elements.content.hidden = false;
      showNotice(state.items.length ? '' : '학생 명단이 없습니다.');
      if (membershipUnavailable) showNotice('현재 명단 연동 지연 · 기존 배포 대상만 표시 중입니다.');
      renderList();
      const items = visibleItems();
      const next = items.find(item => item.id === preferredId && itemType(item) === preferredType)
        || items.find(item => item.id === state.selectedId && itemType(item) === state.selectedType) || items[0];
      if (next?.kind === 'roster') selectRosterItem(next);
      else if (next?.kind === 'candidate') await loadCandidateDetail(next.id);
      else if (next) await loadDetail(next.id);
      else {
        state.selectedId = ''; state.selectedType = '';
        renderEmptyDetail('조건에 맞는 학생이 없습니다.', '제출 상태와 평가 상태를 확인해 주세요.');
      }
    } catch (error) {
      if (requestId !== state.listRequest) return;
      state.items = [];
      state.selectedId = ''; state.selectedType = '';
      elements.content.hidden = true;
      elements.summary.textContent = `${context.label} · 제출 현황 확인 불가`;
      showNotice(problemMessage(error, '학생 명단과 제출 상태를 불러오지 못했습니다. 새로고침해 주세요.'), 'error');
    } finally {
      if (requestId === state.listRequest) updateBatchButton();
    }
  }

  async function loadWorksheetParticipants(preferredId, preferredType) {
    const requestId = ++state.listRequest;
    ++state.detailRequest;
    state.activeScope = null;
    state.detail = null; state.candidateDetail = null;
    const context = filterContext(), assignment = filterAssignment();
    window.OJAIWorkflow?.setSelection({ worksheetId:requestedWorksheetId, context, assignmentId:assignment?.id || '',
      assignmentTitle:assignment?.title || '', publicationId:assignment?.worksheet_publication_id || '', publicationHash:assignment?.publication_hash || '' });
    const contextKind = root.querySelector('[data-context-type]')?.value || 'all';
    const scopes = state.assignmentScopes.filter(scope => (context ? scope.context === context : contextKind === 'all' || scope.context.type === contextKind) && (!assignment || scope.assignment.id === assignment.id));
    elements.content.hidden = true; elements.loadMore.hidden = true;
    showNotice('이 평가의 배정 대상과 제출 상태를 불러오는 중입니다.');
    try {
      const items = await loadAssignedParticipants(scopes, request, window.OJAIWorkflow.allPages, state.canAssess || state.canReview, preferredId);
      if (requestId !== state.listRequest) return;
      state.items = items; state.rosterReady = true;
      if (workflowStage === 'report' && window.OJAINativeDocuments) {
        let tools = root.querySelector('[data-native-document-bulk]');
        if (!tools) { tools = node('section', 'oj-ai-native-documents'); tools.dataset.nativeDocumentBulk = ''; const filters = root.querySelector('.oj-ai-submission-review__filters'); (filters.closest('.oj-ai-native-review-tools') || filters).after(tools); }
        else { const next = tools.cloneNode(false); tools.replaceWith(next); tools = next; }
        const scope = scopes[0];
        if (scope) window.OJAINativeDocuments.mount(tools, {
          bulkOnly: true, context: { source:'oj-ai-dashboard', evaluation:'worksheet:'+scope.assignment.id, assignment:'worksheet:'+scope.assignment.id, student:0 },
          request, actorId:root.dataset.actorId, roster:documentRoster,
          canReview:state.canReview, canNote:state.canManageStudentNotes, canReport:root.dataset.canReport==='1', canPublish:root.dataset.canPublish==='1',
        });
        else tools.textContent = '이 평가의 배정 대상이 없습니다. 문서 일괄 생성·승인 대상 0건';
      }
      state.nextEvaluationCursor = ''; state.nextCandidateCursor = '';
      const counts = rosterCounts(items);
      elements.summary.textContent = `이 평가의 배정 대상 ${counts.total}건 · 제출 ${counts.submitted}건 · 미제출 ${counts.not_submitted}건 · 배포 ${scopes.length}개`;
      elements.content.hidden = false;
      showNotice(items.length ? '' : '이 조건에 맞는 배정 대상이 없습니다. 그룹·배포 필터를 확인하세요.');
      if (items.some(item => item.roster.current_member === null)) showNotice('현재 명단 연동 지연 · 기존 배포 대상만 표시 중입니다.');
      renderList();
      const next = visibleItems().find(item => item.id === preferredId && itemType(item) === preferredType) || visibleItems()[0];
      if (next?.kind === 'roster') selectRosterItem(next);
      else if (next?.kind === 'candidate') await loadCandidateDetail(next.id);
      else if (next) await loadDetail(next.id);
      else {
        state.selectedId = ''; state.selectedType = '';
        renderEmptyDetail(items.length ? '조건에 맞는 학생이 없습니다.' : '배정 대상이 없습니다.', '다른 그룹·배포·상태 필터를 선택해 주세요.');
      }
    } catch (error) {
      if (requestId !== state.listRequest) return;
      state.items = []; state.rosterReady = false;
      elements.summary.textContent = '배정 목록 확인 불가';
      showNotice(problemMessage(error, '배정 목록을 불러오지 못했습니다. 새로고침해 주세요.'), 'error');
    } finally { if (requestId === state.listRequest) updateBatchButton(); }
  }

  async function loadEvaluations(appendItems = false, preferredId = '', preferredType = 'evaluation') {
    state.rosterReady = false;
    updateBatchButton();
    scorePoller.stop();
    if (requestedWorksheetId && state.assignmentScopes.length && !assignmentsUnavailable) return loadWorksheetParticipants(preferredId, preferredType);
    state.activeScope = null;
    const context = filterContext();
    if (assignmentsUnavailable || (context && (requestedWorksheetId || workflowStage === 'assessment') && !currentAssignment())) {
      ++state.listRequest; ++state.detailRequest;
      state.items = []; state.selectedId = ''; state.detail = null; state.candidateDetail = null;
      elements.content.hidden = true; elements.loadMore.hidden = true;
      elements.summary.textContent = '배포 선택 필요';
      showNotice(assignmentsUnavailable ? '배포를 불러오지 못했습니다. 다시 불러와 주세요.' : state.assignments.length ? '평가할 배포를 선택해 주세요.' : '선택한 대상의 배포가 없습니다.');
      return;
    }
    if (!context) {
      ++state.listRequest; ++state.detailRequest;
      state.items = [];
      state.nextEvaluationCursor = '';
      state.nextCandidateCursor = '';
      state.selectedId = '';
      state.selectedType = '';
      state.detail = null;
      state.candidateDetail = null;
      elements.content.hidden = true;
      elements.summary.textContent = '대상을 선택하세요.';
      showNotice('대상을 선택하세요.');
      return;
    }

    if (workflowStage === 'assessment') return loadRosterEvaluations(context, currentAssignment(), preferredId, preferredType);

    const requestId = ++state.listRequest;
    const selectedState = String(fields.state.value || '');
    const includeEvaluations = selectedState !== 'not_evaluated';
    const includeCandidates = (state.canAssess || state.canReview) && (!selectedState || selectedState === 'not_evaluated');
    const loadEvaluationsPage = includeEvaluations && (!appendItems || Boolean(state.nextEvaluationCursor));
    const loadCandidatesPage = includeCandidates && (!appendItems || Boolean(state.nextCandidateCursor));
    showNotice(appendItems ? '제출을 더 불러오는 중입니다.' : '학생 제출을 불러오는 중입니다.');

    const evaluationExtra = { limit: '40' };
    if (selectedState && selectedState !== 'not_evaluated') evaluationExtra.state = selectedState;
    if (appendItems && state.nextEvaluationCursor) evaluationExtra.cursor = state.nextEvaluationCursor;
    const candidateExtra = { limit: '40' };
    if (appendItems && state.nextCandidateCursor) candidateExtra.cursor = state.nextCandidateCursor;
    const assignment = currentAssignment();
    if (assignment) {
      window.OJAIWorkflow?.setSelection({ worksheetId: assignment.worksheet_id || requestedWorksheetId, assignmentId: assignment.id, publicationId: assignment.worksheet_publication_id, publicationHash: assignment.publication_hash, assignmentTitle: assignment.title, context });
      evaluationExtra.assignment_id = assignment.id;
      candidateExtra.assignment_id = assignment.id;
    }

    try {
      const [evaluationEnvelope, candidateEnvelope] = await Promise.all([
        loadEvaluationsPage
          ? request(`/submission-evaluations?${contextQuery(context, evaluationExtra)}`)
          : Promise.resolve(null),
        loadCandidatesPage
          ? request(`/submission-evaluation-candidates?${contextQuery(context, candidateExtra)}`)
          : Promise.resolve(null),
      ]);
      if (requestId !== state.listRequest) return;

      const evaluations = Array.isArray(evaluationEnvelope?.data?.items) ? evaluationEnvelope.data.items : [];
      const candidates = Array.isArray(candidateEnvelope?.data?.items) ? candidateEnvelope.data.items : [];
      state.items = mergeSubmissionItems(appendItems ? state.items : [], evaluations, candidates);
      if (loadEvaluationsPage) state.nextEvaluationCursor = evaluationEnvelope?.meta?.next_cursor || '';
      else if (!appendItems || !includeEvaluations) state.nextEvaluationCursor = '';
      if (loadCandidatesPage) state.nextCandidateCursor = candidateEnvelope?.meta?.next_cursor || '';
      else if (!appendItems || !includeCandidates) state.nextCandidateCursor = '';

      elements.loadMore.hidden = !(state.nextEvaluationCursor || state.nextCandidateCursor);
      elements.content.hidden = false;
      elements.summary.textContent = `${context.label} · ${state.items.length}건`;
      showNotice(state.items.length ? '' : '이 조건에 맞는 제출이 없습니다.');
      renderList();

      const preferred = preferredId
        ? state.items.find((item) => item.id === preferredId && (!preferredType || itemType(item) === preferredType))
        : null;
      const current = state.selectedId
        ? state.items.find((item) => item.id === state.selectedId && itemType(item) === state.selectedType)
        : null;
      const next = preferred || current || state.items[0] || null;
      if (next && itemType(next) === 'candidate') await loadCandidateDetail(next.id);
      else if (next) await loadDetail(next.id);
      else {
        state.selectedId = '';
        state.selectedType = '';
        state.detail = null;
        state.candidateDetail = null;
        renderEmptyDetail('평가할 제출이 없습니다.', '다른 상태나 대상을 선택해 주세요.');
      }
    } catch (error) {
      if (requestId !== state.listRequest) return;
      elements.content.hidden = true;
      showNotice(problemMessage(error, '학생 제출을 불러오지 못했습니다.'), 'error');
    }
  }
  async function loadAssignmentsForContext(context, preferredAssignmentId = '', prefetched = null) {
    const requestId = ++assignmentRequest;
    assignmentsUnavailable = false;
    state.assignments = [];
    fields.assignment.replaceChildren(option('', requestedWorksheetId ? '모든 배포' : workflowStage === 'assessment' ? '배포 선택' : '전체 활동지'));
    fields.assignment.value = '';
    fields.assignment.disabled = true;
    if (!context && requestedWorksheetId) {
      const kind = root.querySelector('[data-context-type]')?.value || 'all';
      state.assignments = state.assignmentScopes.filter(scope => kind === 'all' || scope.context.type === kind).map(scope => scope.assignment);
      state.assignments.forEach((assignment, index) => fields.assignment.appendChild(option(String(index), assignment.title || '활동지')));
      fields.assignment.disabled = false;
      return;
    }
    if (!context) return;
    try {
      const items = prefetched ?? await window.OJAIWorkflow.allPages(request, `/assignments?${contextQuery(context, { limit: '100' })}`);
      if (requestId !== assignmentRequest) return;
      state.assignments = items.filter(item => !requestedWorksheetId || item.worksheet_id === requestedWorksheetId);
      fields.assignment.replaceChildren(option('', requestedWorksheetId ? '모든 배포' : workflowStage === 'assessment' ? '배포 선택' : '전체 활동지'));
      state.assignments.forEach((assignment, index) => fields.assignment.appendChild(option(String(index), assignment.title || '활동지')));
      const requestedIndex = preferredAssignmentId
        ? state.assignments.findIndex((assignment) => assignment.id === preferredAssignmentId)
        : -1;
      if (requestedIndex >= 0) fields.assignment.value = String(requestedIndex);
      else if (!preferredAssignmentId && !requestedWorksheetId && workflowStage === 'assessment' && state.assignments.length === 1) fields.assignment.value = '0';
      else if (preferredAssignmentId) assignmentsUnavailable = true;
    } catch (_error) {
      if (requestId !== assignmentRequest) return;
      assignmentsUnavailable = _error?.status !== 403 || Boolean(requestedWorksheetId || preferredAssignmentId);
      state.assignments = [];
      fields.assignment.replaceChildren(option('', '전체 활동지'));
    } finally {
      if (requestId === assignmentRequest) fields.assignment.disabled = false;
    }
  }

  async function loadContexts(selection = {
    context: { type: requestedContextType, id: requestedContextId, revision: requestedContextRevision },
    assignmentId: requestedAssignmentId, evaluationId: requestedEvaluationId, evaluationType: 'evaluation',
  }) {
    if (contextsLoading) return;
    contextSelection = selection;
    contextsLoading = true;
    scorePoller.stop();
    ++assignmentRequest; ++state.listRequest; ++state.detailRequest;
    state.rosterReady = false;
    state.contexts = []; state.assignments = []; state.items = []; state.assignmentScopes = []; state.activeScope = null; state.worksheetChoices = [];
    state.detail = null; state.candidateDetail = null;
    state.selectedId = ''; state.selectedType = '';
    elements.content.hidden = true; elements.loadMore.hidden = true;
    window.OJAIWorkflow.contextPicker(fields.context, [], -1, { allContexts:Boolean(requestedWorksheetId) });
    fields.assignment.replaceChildren(option('', workflowStage === 'assessment' ? '배포 선택' : '전체 활동지'));
    const typePicker = root.querySelector('[data-context-type]');
    const refresh = root.querySelector('[data-review-action="refresh"]');
    fields.context.disabled = true; fields.assignment.disabled = true;
    if (typePicker) typePicker.disabled = true;
    if (refresh) refresh.disabled = true;
    updateBatchButton();
    showNotice('배포 대상을 불러오는 중입니다.');
    try {
      const contexts = await window.OJAIWorkflow.allPages(request, '/contexts?limit=100');
      const pinned = Boolean(requestedAssignmentId && requestedContextId && requestedContextRevision && selection.assignmentId === requestedAssignmentId && selection.context?.id === requestedContextId);
      const deployed = requestedWorksheetId || (workflowStage === 'assessment' && !pinned)
        ? await loadAssignedContexts(contexts, requestedWorksheetId, request, window.OJAIWorkflow.allPages) : null;
      state.assignmentScopes = deployed?.flatMap(scope => scope.assignments.map(assignment => ({ context: scope.context, assignment }))) || [];
      state.contexts = deployed ? deployed.map(item => item.context) : contexts.filter((item) => item.selectable);
      if (!requestedWorksheetId && !selection.assignmentId && !selection.context?.id && deployed?.length) {
        const choices = new Map();
        for (const scope of state.assignmentScopes) {
          const id = scope.assignment.worksheet_id;
          if (!id) continue;
          if (!choices.has(id)) choices.set(id, { id, title:scope.assignment.title || '활동지 평가', groups:[] });
          if (!choices.get(id).groups.includes(scope.context.label)) choices.get(id).groups.push(scope.context.label);
        }
        state.worksheetChoices = [...choices.values()];
        if (state.worksheetChoices.length) {
          for (const child of root.querySelector('.oj-ai-submission-review__filters').children) if (!child.contains(fields.search)) child.hidden = true;
          elements.summary.textContent = `평가 ${state.worksheetChoices.length}개 · 평가를 열면 모든 배정 대상이 표시됩니다.`;
          elements.content.hidden = false; elements.loadMore.hidden = true;
          showNotice('평가를 선택하세요. 그룹·배포를 먼저 고르지 않아도 됩니다.');
          renderList(); renderEmptyDetail('평가를 선택하세요.', '선택한 평가 안에서 그룹·배포는 선택 필터로 사용할 수 있습니다.');
          return;
        }
      }
      if (!state.contexts.length) {
        window.OJAIWorkflow.contextPicker(fields.context, []);
        elements.content.hidden = true;
        elements.summary.textContent = workflowStage === 'assessment' ? '배포된 대상이 없습니다.' : '등록된 대상이 없습니다.';
        showNotice(workflowStage === 'assessment'
          ? requestedWorksheetId ? '이 활동지의 배포된 대상이 없습니다.' : '배포된 대상이 없습니다.'
          : '평가할 대상이 없습니다.');
        return;
      }
      const selectedContext = selection.context;
      const requestedIndex = state.contexts.findIndex((context) => (
        context.id === selectedContext?.id
        && (!selectedContext.type || context.type === selectedContext.type)
        && (!selectedContext.revision || context.revision === selectedContext.revision)
      ));
      const initialIndex = requestedIndex >= 0 ? requestedIndex : requestedWorksheetId ? -1 : !selectedContext?.id ? window.OJAIWorkflow.preferredContextIndex(state.contexts, false) : -1;
      window.OJAIWorkflow.contextPicker(fields.context, state.contexts, initialIndex);
      if (requestedWorksheetId && fields.context.options[0]?.value === '') fields.context.options[0].textContent = '모든 그룹·수업';
      organizeParticipantFilters();
      const prefetched = deployed?.find(item => item.context === currentContext())?.assignments;
      await loadAssignmentsForContext(currentContext(), selection.assignmentId, prefetched);
      if (pinned) {
        if (requestedIndex < 0 || currentAssignment()?.id !== requestedAssignmentId) {
          elements.content.hidden = true;
          showNotice('이 배포를 열 수 없습니다. 배포 목록에서 접근 권한과 배포 상태를 확인해 주세요.', 'error');
          return;
        }
        const contextPicker = fields.context.closest('.oj-ai-context-picker');
        const assignmentLabel = fields.assignment.closest('label');
        if (contextPicker) contextPicker.hidden = true;
        if (assignmentLabel) {
          assignmentLabel.hidden = true;
          let info = root.querySelector('[data-selected-deployment]');
          if (!info) {
            info = document.createElement('span'); info.dataset.selectedDeployment = '';
            root.querySelector('.oj-ai-submission-review__filters').prepend(info);
          }
          info.textContent = [currentContext()?.label, currentAssignment().title].filter(Boolean).join(' · ');
          if (window.OJAIWorkflow.canNavigate('assignment')) {
            const back = document.createElement('a'), target = new URL(window.OJAIWorkflow.url('assignment'),location.href);
            for (const field of ['assignment_id','context_id','context_type','context_revision','publication_id','publication_hash']) target.searchParams.delete(field);
            back.className = 'ojp-action-link'; back.href = target.href; back.textContent = '다른 배포 보기';
            info.append(' · ',back);
          }
          const filters = assignmentLabel.closest('.oj-ai-submission-review__filters');
          if (filters && !filters.querySelector('[data-deployment-filters]')) {
            const more = document.createElement('details'), summary = document.createElement('summary');
            const controls = document.createElement('div');
            more.dataset.deploymentFilters = ''; summary.textContent = '상태·표시 설정';
            for (const field of [fields.submissionStatus,fields.state,root.querySelector('[data-learner-label-mode]')]) {
              const label = field?.closest('label'); if (label) controls.append(label);
            }
            if (controls.children.length) { more.append(summary,controls); filters.append(more); }
          }
        }
      }
      await loadEvaluations(false, selection.evaluationId, selection.evaluationType);
      if (selectedContext?.id && requestedIndex < 0) showNotice('선택한 대상의 배포를 확인할 수 없습니다. 배포 대상을 다시 선택해 주세요.');
    } catch (error) {
      state.contexts = []; state.assignments = [];
      window.OJAIWorkflow.contextPicker(fields.context, []);
      elements.content.hidden = true;
      elements.summary.textContent = '배포 대상을 불러오지 못했습니다.';
      showNotice(problemMessage(error, '배포 대상을 불러오지 못했습니다.'), 'error');
    } finally {
      contextsLoading = false;
      fields.context.disabled = false;
      fields.assignment.disabled = !requestedWorksheetId && !filterContext();
      if (typePicker) typePicker.disabled = false;
      if (refresh) refresh.disabled = false;
      updateBatchButton();
    }
  }

  function collectAdjustedItems(partial = false) {
    const articles = [...elements.detail.querySelectorAll('[data-binding-key]')];
    if (!articles.length) throw new Error('확정할 점수 항목이 없습니다.');
    const items = articles.map((article) => {
      const input = article.querySelector('[data-review-field="official-points"]');
      if (partial && !input?.value.trim()) return null;
      if (!input?.value.trim()) throw new Error('모든 평가 항목의 루브릭을 선택하거나 점수를 입력해 주세요.');
      const points = normalizeDecimal(input?.value, article.dataset.maximumPoints);
      const teacher = itemNeedsTeacher(article);
      if (!teacher) {
        return { binding_key: article.dataset.bindingKey, source: 'ai_accepted', official_points: points, reason_code: null, reason_note: null };
      }
      const reason = article.querySelector('[data-review-field="reason-code"]')?.value || '';
      const note = article.querySelector('[data-review-field="reason-note"]')?.value.trim() || '';
      if (!reason) throw new Error('조정한 점수의 사유를 선택해 주세요.');
      if ((reason === 'other' || article.dataset.safety === '1') && !note) throw new Error('확인한 내용을 메모에 입력해 주세요.');
      return {
        binding_key: article.dataset.bindingKey,
        source: 'teacher_assigned',
        official_points: points,
        reason_code: reason,
        reason_note: note || null,
      };
    }).filter(Boolean);
    if (!items.length) throw new Error('저장할 루브릭 점수를 선택해 주세요.');
    return items;
  }

  function setReviewButtons(disabled) {
    elements.detail.querySelectorAll('[data-review-field="rubric-level"], [data-review-field="official-points"], [data-review-field="reason-code"], [data-review-field="reason-note"]').forEach((input) => {
      if (disabled) {
        input.dataset.reviewSaving = input.disabled ? '1' : '0';
        input.disabled = true;
      } else if (input.dataset.reviewSaving !== undefined) {
        input.disabled = input.dataset.reviewSaving === '1';
        delete input.dataset.reviewSaving;
      }
    });
    elements.detail.querySelectorAll('[data-review-action="accept"], [data-review-action="adjust"], [data-review-action="save-score"], [data-review-action="reject"], [data-review-action="withdraw-score"], [data-review-action="evaluate-submission"], [data-review-action="retry-evaluation"]').forEach((item) => {
      item.disabled = disabled || (item.dataset.reviewAction === 'accept' && !canAccept(state.detail))
        || (item.dataset.reviewAction === 'accept' && [...elements.detail.querySelectorAll('[data-binding-key]')].some(itemNeedsTeacher))
        || (item.dataset.reviewAction === 'reject' && Boolean(selectedScoreRejection(state.detail)));
    });
  }

  function collectFeedback() {
    const criterionFeedback = [...elements.detail.querySelectorAll('[data-feedback-binding-key]')].map((article) => {
      const strength = article.querySelector('[data-feedback-field="strength"]')?.value.trim() || '';
      const nextStep = article.querySelector('[data-feedback-field="criterion-next-step"]')?.value.trim() || '';
      if (!strength || !nextStep) throw new Error('평가 기준마다 잘한 점과 다음에 해볼 것을 입력해 주세요.');
      if (strength.length + nextStep.length > 600) throw new Error('평가 기준별 피드백을 조금 줄여 주세요.');
      return { binding_key: article.dataset.feedbackBindingKey, strength, next_step: nextStep };
    });
    if (!criterionFeedback.length) throw new Error('피드백 기준을 불러오지 못했습니다.');
    const overall = elements.detail.querySelector('[data-feedback-field="overall"]')?.value.trim() || '';
    if (!overall) throw new Error('종합 의견을 입력해 주세요.');
    if (overall.length > 2000) throw new Error('종합 의견을 조금 줄여 주세요.');
    const nextSteps = (elements.detail.querySelector('[data-feedback-field="next-steps"]')?.value || '')
      .split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
    if (nextSteps.length > 3 || nextSteps.some((item) => item.length > 300)) {
      throw new Error('다음 단계는 3개까지 짧게 입력해 주세요.');
    }
    return { criterion_feedback: criterionFeedback, next_steps: nextSteps, overall_feedback: overall };
  }

  function collectStudentNote() {
    const checked = [...elements.detail.querySelectorAll('[data-student-note-field="evidence"]:checked')];
    if (!checked.length) throw new Error('사용할 근거를 한 개 이상 선택해 주세요.');
    const known = new Map(studentNoteEvidenceItems(state.studentNote).map((item) => [item.evidence_key, item]));
    const evidence = checked.map((input) => {
      const item = known.get(input.value);
      if (!item) throw new Error('근거 정보를 확인할 수 없습니다.');
      return { evidence_key: item.evidence_key, observation: item.observation };
    });
    const evidenceKeys = evidence.map((item) => item.evidence_key);
    const summaryText = elements.detail.querySelector('[data-student-note-field="summary"]')?.value.trim() || '';
    if (!summaryText) throw new Error('학생부 기록 초안을 입력해 주세요.');
    if (summaryText.length > 2000) throw new Error('학생부 기록 초안을 조금 줄여 주세요.');
    const strengths = (elements.detail.querySelector('[data-student-note-field="strengths"]')?.value || '')
      .split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
    if (strengths.length > 3 || strengths.some((item) => item.length > 500)) {
      throw new Error('강점은 최대 3개, 각각 500자 이내로 입력해 주세요.');
    }
    const suggestions = (elements.detail.querySelector('[data-student-note-field="support-suggestions"]')?.value || '')
      .split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
    if (suggestions.length > 3 || suggestions.some((item) => item.length > 500)) {
      throw new Error('지도 참고사항은 최대 3개, 각각 500자 이내로 입력해 주세요.');
    }
    return {
      evidence,
      strengths: strengths.map((text) => ({ evidence_keys: evidenceKeys, text })),
      summary: { evidence_keys: evidenceKeys, text: summaryText },
      support_suggestions: suggestions.map((text) => ({ evidence_keys: evidenceKeys, text })),
    };
  }

  function setFeedbackButtons(disabled) {
    elements.detail.querySelectorAll('[data-feedback-action]').forEach((item) => { item.disabled = disabled; });
  }

  function setStudentNoteButtons(disabled) {
    elements.detail.querySelectorAll('[data-student-note-action]').forEach((item) => { item.disabled = disabled; });
  }

  function setReleaseButtons(disabled) {
    elements.detail.querySelectorAll('[data-release-action]').forEach((item) => { item.disabled = disabled; });
  }

  function revokeAssessPermission() {
    state.canAssess = false;
    root.dataset.canAssess = '0';
    state.items = state.items.filter((item) => itemType(item) !== 'candidate');
    state.nextCandidateCursor = '';
    if (state.selectedType === 'candidate') {
      state.selectedId = '';
      state.selectedType = '';
      state.candidateDetail = null;
      renderEmptyDetail('평가 권한이 없습니다.', '권한을 확인한 뒤 새로고침해 주세요.');
    }
    renderList();
  }

  async function submitCandidateEvaluation() {
    const context = currentContext();
    const submission = state.candidateDetail?.submission || (state.detail?.evaluation?.submission?.is_source_current ? {
      id: state.detail.evaluation.submission.id,
      official_revision_id: state.detail.evaluation.submission.source_revision_id,
      official_revision: { id: state.detail.evaluation.submission.source_revision_id, content_hash: state.detail.source.submission_revision.content_hash },
    } : null);
    if (state.submitting || !state.canAssess || !context || !submission?.id || !canLeaveDetail()) return;
    if (state.detail && (scoreApproved(state.detail) || foreignApproval(state.detail))) return;
    let retryExisting = false;
    state.submitting = true;
    if (state.candidateDetail) renderCandidateDetail();
    showNotice('AI 평가 작업을 만드는 중입니다.');
    try {
      const commandId = token('evaluate');
      const envelope = await request(`/submissions/${encodeURIComponent(submission.id)}/commands/evaluate?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body: evaluateSubmissionCommand(commandId, submission),
      });
      const evaluationId = String(envelope.data?.evaluation?.id || '');
      await loadEvaluations(false, evaluationId, 'evaluation');
      retryExisting = envelope.meta?.idempotent_replay === true && state.detail?.evaluation?.id === evaluationId && canRetryScore(state.detail);
      showNotice('AI 평가를 시작했습니다.', 'success');
    } catch (error) {
      const message = problemMessage(error, 'AI 평가를 시작하지 못했습니다.');
      if (error?.status === 403) revokeAssessPermission();
      if (error?.status === 409) {
        await loadEvaluations();
      }
      showNotice(message, 'error');
    } finally {
      state.submitting = false;
      updateBatchButton();
      if (state.selectedType === 'candidate' && state.candidateDetail) renderCandidateDetail();
      else if (state.detail) renderDetail();
      scorePoller.start();
    }
    if (retryExisting) await retryEvaluation();
  }

  async function requestAiEvaluation() {
    if (state.submitting || !state.canAssess || (state.detail && (scoreApproved(state.detail) || foreignApproval(state.detail)))) return;
    if (hasDetailChanges()) {
      try {
        if (!await submitReview('draft', collectAdjustedItems(true))) return;
      } catch (error) { showNotice(error.message, 'error'); return; }
    }
    if (state.candidateDetail || manualScore(state.detail)) await submitCandidateEvaluation();
    else await retryEvaluation();
  }

  async function retryEvaluation() {
    const context = currentContext();
    const evaluation = state.detail?.evaluation;
    if (state.submitting || !state.canAssess || !context || !canRetryScore(state.detail) || !canLeaveDetail()) return;
    state.submitting = true;
    renderDetail();
    showNotice('AI 평가를 다시 시작하는 중입니다.');
    try {
      const commandId = token('retry');
      const refreshed = scoreInputRefreshCommand(state.detail, commandId);
      const endpoint = refreshed
        ? `/submissions/${encodeURIComponent(refreshed.submissionId)}/commands/evaluate`
        : `/submission-evaluations/${encodeURIComponent(evaluation.id)}/commands/retry`;
      const envelope = await request(`${endpoint}?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body: refreshed?.body || retryScoreCommand(state.detail, commandId),
      });
      await loadEvaluations(false, String(envelope.data?.evaluation?.id || evaluation.id), 'evaluation');
      showNotice('AI 평가를 다시 시작했습니다.', 'success');
    } catch (error) {
      const message = problemMessage(error, 'AI 평가를 다시 시작하지 못했습니다.');
      if (error?.status === 403) revokeAssessPermission();
      if (error?.status === 409) await loadDetail(evaluation.id);
      showNotice(message, 'error');
    } finally {
      state.submitting = false;
      updateBatchButton();
      if (state.selectedType === 'evaluation' && state.detail) renderDetail();
      scorePoller.start();
    }
  }

  function revokeReviewPermission() {
    state.canReview = false;
    root.dataset.canReview = '0';
    closeRejectDialog();
    closeFeedbackRejectDialog();
    closeReleaseDialog();
    if (state.detail) renderDetail();
    else if (state.candidateDetail) renderCandidateDetail();
  }

  function revokeStudentNotePermission() {
    state.canManageStudentNotes = false;
    root.dataset.canManageStudentNotes = '0';
    closeStudentNoteRejectDialog();
    if (state.detail) renderDetail();
  }

  async function submitReview(decision, items = [], reason = null) {
    if (state.candidateDetail) return saveCandidateReview(decision, items);
    const context = currentContext();
    const detail = state.detail;
    if (state.submitting || !state.canReview || !context || !detail?.review_precondition) return;
    if (foreignApproval(detail)) return;
    if (decision === 'accepted' && (!canAccept(detail) || [...elements.detail.querySelectorAll('[data-binding-key]')].some(itemNeedsTeacher))) return;
    if ((decision === 'withdrawn') !== scoreApproved(detail)) return;
    if (decision === 'rejected' && selectedScoreRejection(detail)) return;
    state.submitting = true;
    setReviewButtons(true);
    showNotice('검토를 저장하는 중입니다.');
    try {
      const commandId = token('review');
      await request(`/submission-evaluations/${encodeURIComponent(detail.evaluation.id)}/commands/review?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body: reviewCommand(commandId, detail.review_precondition, decision, items, reason),
      });
      clearGradeDraft();
      await loadEvaluations(false, detail.evaluation.id);
      showNotice(decision === 'draft' ? '채점 점수를 저장했습니다. 아직 확정되지 않았습니다.' : decision === 'withdrawn' ? '점수 승인을 회수했습니다. 검토 대기 상태입니다.' : decision === 'rejected' ? '평가를 반려했습니다.' : '점수를 확정했습니다.', 'success');
      return state.detail?.evaluation?.id === detail.evaluation.id;
    } catch (error) {
      const message = problemMessage(error, '검토를 저장하지 못했습니다.');
      if (error?.status === 403) {
        revokeReviewPermission();
      }
      if (error?.status === 409) {
        await loadEvaluations(false, detail.evaluation.id);
        showNotice(message, 'error');
      } else {
        showNotice(message, 'error');
      }
      return false;
    } finally {
      state.submitting = false;
      updateBatchButton();
      setReviewButtons(false);
      if (state.detail && state.detail !== detail) renderDetail();
      scorePoller.start();
    }
  }

  async function saveCandidateReview(decision, items) {
    const context = currentContext();
    const candidate = state.candidateDetail;
    if (state.submitting || !state.canReview || !context || !candidate?.rubric_preview?.items?.length
      || !['draft', 'adjusted'].includes(decision) || !items.length) return false;
    state.submitting = true;
    setReviewButtons(true);
    showNotice('채점 점수를 저장하는 중입니다.');
    try {
      // Preparation starts only after an explicit save. Keep the receipt for safe retries.
      if (!candidate.gradingPreparation) {
        const commandId = candidate.preparationCommandId ||= token('rubric-save');
        const prepared = await request(`/submissions/${encodeURIComponent(candidate.submission.id)}/commands/start-manual-assessment?${contextQuery(context)}`, {
          method: 'POST', idempotencyKey: commandId,
          body: evaluateSubmissionCommand(commandId, candidate.submission),
        });
        const evaluationId = prepared.data?.evaluation?.id;
        if (!evaluationId) throw new Error('채점표를 확인할 수 없습니다.');
        const envelope = await request(`/submission-evaluations/${encodeURIComponent(evaluationId)}?${contextQuery(context)}`);
        const detail = envelope.data;
        const rubricIdentity = entries => JSON.stringify((entries || []).map(item => [item.binding_key, Number(item.maximum_points),
          (item.levels || []).map(level => [level.label, Number(level.points)])]));
        if (detail?.evaluation?.id !== evaluationId || !manualScore(detail) || !detail.review_precondition
          || detail.review_precondition.expected_review_no !== 0 || scoreApproved(detail) || foreignApproval(detail)
          || rubricIdentity(detail.selected_result.items) !== rubricIdentity(candidate.rubric_preview.items)) {
          throw Object.assign(new Error('채점 내용이 변경되었습니다. 새로고침한 뒤 다시 확인해 주세요.'), { status: 409 });
        }
        candidate.gradingPreparation = detail;
      }
      const detail = candidate.gradingPreparation;
      const signature = JSON.stringify([decision, items]);
      if (candidate.saveAttempt?.signature !== signature) candidate.saveAttempt = { signature, id: token('review') };
      const commandId = candidate.saveAttempt.id;
      await request(`/submission-evaluations/${encodeURIComponent(detail.evaluation.id)}/commands/review?${contextQuery(context)}`, {
        method: 'POST', idempotencyKey: commandId,
        body: reviewCommand(commandId, detail.review_precondition, decision, items, null),
      });
      clearGradeDraft();
      await loadEvaluations(false, detail.evaluation.id);
      showNotice(decision === 'draft' ? '채점 점수를 저장했습니다. 아직 확정되지 않았습니다.' : '점수를 확정했습니다.', 'success');
      return state.detail?.evaluation?.id === detail.evaluation.id;
    } catch (error) {
      if (error?.status === 403) revokeReviewPermission();
      showNotice(problemMessage(error, '채점 점수를 저장하지 못했습니다.'), 'error');
      return false;
    } finally {
      state.submitting = false;
      updateBatchButton();
      setReviewButtons(false);
      if (state.detail) renderDetail();
      scorePoller.start();
    }
  }

  function openRejectDialog(withdraw = false) {
    if (state.submitting || !state.canReview || (withdraw !== scoreApproved(state.detail))
      || (!withdraw && selectedScoreRejection(state.detail))) return;
    elements.rejectDialog.dataset.decision = withdraw ? 'withdrawn' : 'rejected';
    elements.rejectDialog.querySelector('h2').textContent = withdraw ? '점수 승인 회수' : '평가 반려';
    elements.rejectDialog.querySelector('label > span').textContent = withdraw ? '회수 사유' : '반려 사유';
    elements.rejectDialog.querySelector('[data-review-action="confirm-reject"]').textContent = withdraw ? '승인 회수' : '반려';
    fields.rejectReason.placeholder = withdraw ? '점수 승인을 회수하는 이유를 입력하세요.' : '다시 평가해야 하는 이유를 입력하세요.';
    fields.rejectReason.value = '';
    elements.rejectStatus.textContent = withdraw ? '확정 점수를 해제하고 검토 대기로 돌아갑니다. 공개된 결과는 재공개 전까지 숨겨집니다.' : '';
    if (typeof elements.rejectDialog.showModal === 'function') elements.rejectDialog.showModal();
    else elements.rejectDialog.setAttribute('open', '');
    fields.rejectReason.focus();
  }

  function closeRejectDialog() {
    if (typeof elements.rejectDialog.close === 'function') elements.rejectDialog.close();
    else elements.rejectDialog.removeAttribute('open');
  }

  function openFeedbackRejectDialog() {
    if (!fields.feedbackRejectReason || !elements.feedbackRejectDialog) return;
    fields.feedbackRejectReason.value = '';
    elements.feedbackRejectStatus.textContent = '';
    if (typeof elements.feedbackRejectDialog.showModal === 'function') elements.feedbackRejectDialog.showModal();
    else elements.feedbackRejectDialog.setAttribute('open', '');
    fields.feedbackRejectReason.focus();
  }

  function closeFeedbackRejectDialog() {
    if (!elements.feedbackRejectDialog) return;
    if (typeof elements.feedbackRejectDialog.close === 'function') elements.feedbackRejectDialog.close();
    else elements.feedbackRejectDialog.removeAttribute('open');
  }

  function openStudentNoteRejectDialog() {
    if (!fields.studentNoteRejectReason || !elements.studentNoteRejectDialog) return;
    fields.studentNoteRejectReason.value = '';
    elements.studentNoteRejectStatus.textContent = '';
    if (typeof elements.studentNoteRejectDialog.showModal === 'function') elements.studentNoteRejectDialog.showModal();
    else elements.studentNoteRejectDialog.setAttribute('open', '');
    fields.studentNoteRejectReason.focus();
  }

  function closeStudentNoteRejectDialog() {
    if (!elements.studentNoteRejectDialog) return;
    if (typeof elements.studentNoteRejectDialog.close === 'function') elements.studentNoteRejectDialog.close();
    else elements.studentNoteRejectDialog.removeAttribute('open');
  }

  function openReleaseDialog(withdraw = false) {
    if (root.dataset.canPublish !== '1') return;
    const detail = state.detail;
    if (!elements.releaseDialog || !detail?.evaluation) return;
    const mode = detail.evaluation.release?.current_id ? 'correction' : 'release';
    if (withdraw && !['released', 'corrected'].includes(detail.evaluation.release?.state)) return;
    elements.releaseDialog.dataset.mode = withdraw ? 'withdraw' : mode;
    const feedbackApproved = latestFeedback(detail)?.state === 'approved';
    if (elements.releaseTitle) elements.releaseTitle.textContent = mode === 'correction' ? '정정 공개' : '결과 공개';
    const confirmButton = elements.releaseDialog.querySelector('[data-release-action="confirm"]');
    if (confirmButton) confirmButton.textContent = mode === 'correction' ? '정정 공개' : '공개';
    if (withdraw) {
      if (elements.releaseTitle) elements.releaseTitle.textContent = '학생 공개 회수';
      if (confirmButton) confirmButton.textContent = '공개 회수';
    }
    [fields.releaseScoreVisibility, fields.releaseFeedbackVisibility].forEach((field) => {
      if (field) field.disabled = withdraw;
    });
    if (fields.releaseScoreVisibility) fields.releaseScoreVisibility.value = 'total_and_criteria';
    if (fields.releaseFeedbackVisibility) {
      const shownOption = fields.releaseFeedbackVisibility.querySelector('option[value="shown"]');
      if (shownOption) shownOption.disabled = !feedbackApproved;
      fields.releaseFeedbackVisibility.value = feedbackApproved ? 'shown' : 'hidden';
    }
    if (fields.releaseSpecialNote) {
      // D-017: off by default; available only for an approved note written for the current score.
      fields.releaseSpecialNote.checked = false;
      fields.releaseSpecialNote.disabled = withdraw || !releasableNoteRevisionId(detail, state.studentNote);
    }
    if (fields.releaseReasonCode) fields.releaseReasonCode.value = '';
    if (fields.releaseReasonNote) fields.releaseReasonNote.value = '';
    if (elements.releaseReasonSection) elements.releaseReasonSection.hidden = !withdraw && mode !== 'correction';
    if (elements.releaseStatus) elements.releaseStatus.textContent = '';
    if (typeof elements.releaseDialog.showModal === 'function') elements.releaseDialog.showModal();
    else elements.releaseDialog.setAttribute('open', '');
    (withdraw ? fields.releaseReasonCode : fields.releaseScoreVisibility)?.focus();
  }

  function closeReleaseDialog() {
    if (!elements.releaseDialog) return;
    if (typeof elements.releaseDialog.close === 'function') elements.releaseDialog.close();
    else elements.releaseDialog.removeAttribute('open');
  }

  async function submitRelease(scoreVisibility, feedbackVisibility, reasonCode, reasonNote, withdraw = false) {
    const context = currentContext();
    const detail = state.detail;
    if (state.submitting || root.dataset.canPublish !== '1' || !context || !officialReview(detail)) return;
    const commandId = token('release');
    let body;
    try {
      body = withdraw ? withdrawResultCommand(commandId, detail, reasonCode, reasonNote)
        : releaseResultCommand(commandId, detail, scoreVisibility, feedbackVisibility, reasonCode, reasonNote,
          fields.releaseSpecialNote?.checked && !fields.releaseSpecialNote.disabled ? releasableNoteRevisionId(detail, state.studentNote) : null);
    } catch (error) {
      showNotice(error.message, 'error');
      return;
    }
    state.submitting = true;
    setReviewButtons(true);
    setFeedbackButtons(true);
    setStudentNoteButtons(true);
    setReleaseButtons(true);
    showNotice('결과 공개를 저장하는 중입니다.');
    try {
      await request(`/submission-evaluations/${encodeURIComponent(detail.evaluation.id)}/commands/${withdraw ? 'withdraw-release' : 'release'}?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body,
      });
      await loadDetail(detail.evaluation.id);
      showNotice(withdraw ? '학생 공개를 회수했습니다.' : body.payload.mode === 'correction' ? '결과를 정정 공개했습니다.' : '결과를 공개했습니다.', 'success');
    } catch (error) {
      const message = releaseProblemMessage(error, '결과를 공개하지 못했습니다.');
      if (error?.status === 403) root.dataset.canPublish = '0';
      if (error?.status === 409) {
        await loadDetail(detail.evaluation.id);
        showNotice(message, 'error');
      } else {
        showNotice(message, 'error');
        if (state.detail) renderDetail();
      }
    } finally {
      state.submitting = false;
      updateBatchButton();
      setReviewButtons(false);
      setFeedbackButtons(false);
      setStudentNoteButtons(false);
      setReleaseButtons(false);
    }
  }

  async function submitFeedback(action, feedback = null, reason = null) {
    const context = currentContext();
    const detail = state.detail;
    if (state.submitting || !state.canReview || !context || !officialReview(detail)) return;
    const latest = latestFeedback(detail);
    const commandId = token(`feedback-${action}`);
    let path = '';
    let body = null;
    let success = '';
    if (action === 'generate') {
      path = 'generate-feedback';
      body = generateFeedbackCommand(commandId, detail.review_precondition);
      success = 'AI 초안을 요청했습니다.';
    } else if (action === 'save') {
      const sourceMode = ['ai_draft', 'teacher_draft'].includes(latest?.state) ? 'edit' : 'direct';
      path = 'review-feedback';
      body = reviewFeedbackCommand(commandId, detail.review_precondition, latest, 'teacher_draft', sourceMode, feedback, null);
      success = '피드백 초안을 저장했습니다.';
    } else if (action === 'reject') {
      path = 'review-feedback';
      body = reviewFeedbackCommand(commandId, detail.review_precondition, latest, 'rejected', 'edit', null, reason);
      success = '피드백을 기각했습니다.';
    } else if (action === 'approve') {
      path = 'approve-feedback';
      body = approveFeedbackCommand(commandId, detail.review_precondition, latest);
      success = '새 피드백을 승인했습니다. 학생 공개는 공개 화면에서 확인하세요.';
    } else if (action === 'withdraw-approval') {
      path = 'withdraw-feedback-approval';
      body = withdrawFeedbackApprovalCommand(commandId, detail.review_precondition, latest);
      success = '승인을 회수했습니다. 다시 수정할 수 있습니다.';
    } else {
      return;
    }

    state.submitting = true;
    setReviewButtons(true);
    setFeedbackButtons(true);
    showNotice('피드백을 저장하는 중입니다.');
    try {
      await request(`/submission-evaluations/${encodeURIComponent(detail.evaluation.id)}/commands/${path}?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body,
      });
      await loadDetail(detail.evaluation.id);
      showNotice(success, 'success');
      if (action === 'generate') pollDraftGeneration(detail.evaluation.id, context, 'feedback_draft');
    } catch (error) {
      const message = feedbackProblemMessage(error, '피드백을 저장하지 못했습니다.');
      if (error?.status === 403) revokeReviewPermission();
      if (error?.status === 409) {
        await loadDetail(detail.evaluation.id);
        showNotice(message, 'error');
      } else {
        showNotice(message, 'error');
        if (state.detail) renderDetail();
      }
    } finally {
      state.submitting = false;
      updateBatchButton();
      setReviewButtons(false);
      if ('feedback_draft' !== state.pollingOperation) setFeedbackButtons(false);
    }
  }

  async function submitStudentNote(action, note = null, reason = null) {
    const context = currentContext();
    const detail = state.detail;
    if (state.submitting || !state.canManageStudentNotes || !context || !officialReview(detail) || !detail.review_precondition) return;
    const officialRef = {
      id: detail.review_precondition.expected_official_review_id,
      hash: detail.review_precondition.expected_official_review_hash,
    };
    const noteDetail = state.studentNote;
    const precondition = noteDetail ? noteDetail.precondition : null;
    const commandId = token(`student-note-${action}`);
    let path = '';
    let body = null;
    let success = '';
    if (action === 'generate') {
      path = `submission-evaluations/${encodeURIComponent(detail.evaluation.id)}/commands/generate-student-note`;
      body = generateStudentNoteCommand(commandId, officialRef);
      success = 'AI 특기사항 초안을 요청했습니다.';
    } else if (action === 'save') {
      if (!noteDetail) return;
      path = `student-notes/${encodeURIComponent(noteDetail.note.id)}/commands/review`;
      body = reviewStudentNoteCommand(commandId, officialRef, precondition, 'teacher_draft', 'edit', note, null);
      success = '특기사항 초안을 저장했습니다.';
    } else if (action === 'reject') {
      if (!noteDetail) return;
      path = `student-notes/${encodeURIComponent(noteDetail.note.id)}/commands/review`;
      body = reviewStudentNoteCommand(commandId, officialRef, precondition, 'rejected', 'edit', null, reason);
      success = '특기사항을 기각했습니다.';
    } else if (action === 'approve') {
      if (!noteDetail) return;
      if (hasDetailChanges()) {
        showNotice('변경한 내용을 먼저 저장한 뒤 승인하세요.', 'error');
        return;
      }
      if (!(await (window.OJP && typeof window.OJP.confirm === 'function' ? window.OJP.confirm({title:'특기사항을 승인할까요?',message:'실제 관찰 근거, 수행 과정, 명사형 문체와 기재 제한 사항을 검토했는지 확인하세요. 이 승인은 학교생활기록부 최종 입력을 대신하지 않습니다.',confirmLabel:'승인'}) : Promise.resolve(window.confirm('실제 관찰 근거, 수행 과정, 명사형 문체와 기재 제한 사항을 검토·수정했나요? 이 승인은 학교생활기록부 최종 입력을 대신하지 않습니다.'))))) return;
      path = `student-notes/${encodeURIComponent(noteDetail.note.id)}/commands/approve`;
      body = approveStudentNoteCommand(commandId, officialRef, precondition);
      success = '특기사항을 승인했습니다.';
    } else if (action === 'withdraw-approval') {
      if (!noteDetail) return;
      path = `student-notes/${encodeURIComponent(noteDetail.note.id)}/commands/withdraw-approval`;
      body = withdrawStudentNoteApprovalCommand(commandId, officialRef, precondition);
      success = '승인을 회수했습니다. 다시 수정할 수 있습니다.';
    } else if (action === 'include' || action === 'exclude') {
      if (!noteDetail) return;
      const target = action === 'include';
      path = `student-notes/${encodeURIComponent(noteDetail.note.id)}/commands/${target ? 'include-in-reports' : 'exclude-from-reports'}`;
      body = changeStudentNoteReportInclusionCommand(commandId, officialRef, precondition, target);
      success = target ? '보고서에 포함했습니다.' : '보고서에서 제외했습니다.';
    } else {
      return;
    }

    state.submitting = true;
    setReviewButtons(true);
    setFeedbackButtons(true);
    setStudentNoteButtons(true);
    showNotice('특기사항을 저장하는 중입니다.');
    try {
      await request(`/${path}?${contextQuery(context)}`, {
        method: 'POST',
        idempotencyKey: commandId,
        body,
      });
      if (action === 'generate') {
        showNotice(success, 'success');
        pollDraftGeneration(detail.evaluation.id, context, 'special_note_draft');
      } else {
        await refreshStudentNote();
        showNotice(success, 'success');
      }
    } catch (error) {
      const message = studentNoteProblemMessage(error, '특기사항을 저장하지 못했습니다.');
      if (error?.status === 403) revokeStudentNotePermission();
      if (error?.status === 409) {
        await refreshStudentNote();
        showNotice(message, 'error');
      } else {
        showNotice(message, 'error');
        if (state.detail) renderDetail();
      }
    } finally {
      state.submitting = false;
      updateBatchButton();
      setReviewButtons(false);
      setFeedbackButtons(false);
      if ('special_note_draft' !== state.pollingOperation) setStudentNoteButtons(false);
    }
  }

  root.addEventListener('click', async (event) => {
    const workflowAction = event.target.closest('[data-workflow-bulk]');
    if (workflowAction) {
      if (!workflowAction.disabled) {
        if (workflowAction.dataset.workflowBulk==='release' && workflowStage==='release' && window.OJAINativeDocuments) {
          const host=elements.detail.querySelector('[data-native-documents]');
          if(host?.nativePublicationBulk)host.nativePublicationBulk().catch(error=>showNotice(error.message,'error'));
          else showNotice('공개 범위를 정하려면 공식 제출이 있는 학생을 먼저 선택하세요.','error');
        } else openWorkflowBulk(workflowAction.dataset.workflowBulk);
      }
      return;
    }
    const workflowControl = event.target.closest('[data-workflow-control]');
    if (workflowControl) {
      const action = workflowControl.dataset.workflowControl;
      if (action === 'confirm') startWorkflowJob();
      if (action === 'resume' && state.workflowJob) runWorkflowJob(state.workflowJob);
      if (action === 'stop' && state.workflowJob) {
        state.workflowJob.controller.stop();
        workflowControl.disabled = true;
        workflowNode('progress-status').textContent += ' · 현재 요청 완료 후 중지';
      }
      if (action === 'dismiss' && !state.workflowJob?.controller.snapshot().running) {
        state.workflowJob = null;
        elements.workflowProgress.hidden = true;
        updateBatchButton();
      }
      return;
    }
    const feedbackTarget = event.target.closest('[data-feedback-action]');
    if (feedbackTarget && root.contains(feedbackTarget)) {
      const feedbackAction = feedbackTarget.dataset.feedbackAction;
      if (feedbackAction === 'generate') submitFeedback('generate');
      if (feedbackAction === 'save') {
        try { submitFeedback('save', collectFeedback()); }
        catch (error) { showNotice(error.message, 'error'); }
      }
      if (feedbackAction === 'approve') submitFeedback('approve');
      if (feedbackAction === 'withdraw-approval') submitFeedback('withdraw-approval');
      if (feedbackAction === 'reject') openFeedbackRejectDialog();
      if (feedbackAction === 'confirm-reject') {
        const reason = fields.feedbackRejectReason?.value.trim() || '';
        if (!reason) {
          elements.feedbackRejectStatus.textContent = '기각 사유를 입력해 주세요.';
          return;
        }
        closeFeedbackRejectDialog();
        submitFeedback('reject', null, reason);
      }
      return;
    }
    const studentNoteTarget = event.target.closest('[data-student-note-action]');
    if (studentNoteTarget && root.contains(studentNoteTarget)) {
      const studentNoteAction = studentNoteTarget.dataset.studentNoteAction;
      if (studentNoteAction === 'generate') submitStudentNote('generate');
      if (studentNoteAction === 'save') {
        try { submitStudentNote('save', collectStudentNote()); }
        catch (error) { showNotice(error.message, 'error'); }
      }
      if (studentNoteAction === 'approve') submitStudentNote('approve');
      if (studentNoteAction === 'withdraw-approval') submitStudentNote('withdraw-approval');
      if (studentNoteAction === 'include') submitStudentNote('include');
      if (studentNoteAction === 'exclude') submitStudentNote('exclude');
      if (studentNoteAction === 'reject') openStudentNoteRejectDialog();
      if (studentNoteAction === 'confirm-reject') {
        const reason = fields.studentNoteRejectReason?.value.trim() || '';
        if (!reason) {
          elements.studentNoteRejectStatus.textContent = '기각 사유를 입력해 주세요.';
          return;
        }
        closeStudentNoteRejectDialog();
        submitStudentNote('reject', null, reason);
      }
      return;
    }
    const releaseTarget = event.target.closest('[data-release-action]');
    if (releaseTarget && root.contains(releaseTarget)) {
      const releaseAction = releaseTarget.dataset.releaseAction;
      if (releaseAction === 'open') openReleaseDialog();
      if (releaseAction === 'withdraw') openReleaseDialog(true);
      if (releaseAction === 'confirm') {
        const scoreVisibility = fields.releaseScoreVisibility?.value || '';
        const feedbackVisibility = fields.releaseFeedbackVisibility?.value || '';
        const reasonCode = fields.releaseReasonCode?.value || '';
        const reasonNote = fields.releaseReasonNote?.value || '';
        const mode = state.detail?.evaluation?.release?.current_id ? 'correction' : 'release';
        const withdraw = elements.releaseDialog?.dataset.mode === 'withdraw';
        if (!withdraw && scoreVisibility === 'hidden' && feedbackVisibility === 'hidden') {
          if (elements.releaseStatus) elements.releaseStatus.textContent = '점수와 피드백을 모두 비공개로 할 수 없습니다.';
          return;
        }
        if (mode === 'correction' && !reasonCode) {
          if (elements.releaseStatus) elements.releaseStatus.textContent = '정정 사유를 선택해 주세요.';
          return;
        }
        if (mode === 'correction' && reasonCode === 'other' && !reasonNote.trim()) {
          if (elements.releaseStatus) elements.releaseStatus.textContent = '정정 사유를 자세히 입력해 주세요.';
          return;
        }
        closeReleaseDialog();
        submitRelease(scoreVisibility, feedbackVisibility, mode === 'correction' ? reasonCode : null, mode === 'correction' ? (reasonNote.trim() || null) : null, withdraw);
      }
      return;
    }
    const target = event.target.closest('[data-review-action]');
    if (!target || !root.contains(target)) return;
    const action = target.dataset.reviewAction;
    if (action === 'attention-summary' || action === 'attention-item') {
      const destination = action === 'attention-summary' ? elements.detail.querySelector('[data-review-role="attention-summary"]')
        : [...elements.detail.querySelectorAll('[data-binding-key]')].find(item => item.dataset.bindingKey === target.dataset.attentionBinding);
      const drawer=destination?.closest('details');if(drawer)drawer.open=true;
      destination?.scrollIntoView({ block: 'nearest' });
      destination?.focus({ preventScroll: true });
      return;
    }
    if (action === 'withdraw-missing-grade') {
      const item = state.items.find(row => row.id === state.selectedId && row.kind === 'roster');
      if (item) saveNonSubmissionGrade(item, 'withdraw', target.closest('form'));
    }
    if (action === 'download-scores') openScoreDownload();
    if (action === 'confirm-score-download') downloadScores();
    if (action === 'bulk-grade') openBatchDialog();
    if (action === 'bulk-confirm') startBatch();
    if (action === 'bulk-resume' && state.batch) runBatch(state.batch);
    if (action === 'bulk-stop' && state.batch) {
      state.batch.controller.stop();
      elements.batchStop.disabled = true;
      elements.batchStatus.textContent += ' · 현재 등록 요청 완료 후 중지';
    }
    if (action === 'bulk-dismiss' && !state.batch?.controller.snapshot().running) resetBatch();
    if (action === 'refresh') {
      if (workflowStage === 'assessment' && !state.batch?.controller.snapshot().running) loadContexts({
        context: filterContext() || (requestedWorksheetId ? null : contextSelection?.context),
        assignmentId: filterAssignment()?.id || '',
        evaluationId: state.selectedId, evaluationType: state.selectedType || 'evaluation',
      });
      else loadEvaluations(false, state.selectedId, state.selectedType || 'evaluation');
    }
    if (action === 'load-more') loadEvaluations(true);
    if (action === 'select' && target.dataset.itemType === 'candidate') loadCandidateDetail(target.dataset.itemId);
    if (action === 'select' && target.dataset.itemType === 'roster') {
      const item = state.items.find(row => row.id === target.dataset.itemId && row.kind === 'roster');
      if (item) selectRosterItem(item);
    }
    if (action === 'select' && !['candidate', 'roster'].includes(target.dataset.itemType)) loadDetail(target.dataset.itemId);
    if (action === 'detail-refresh' && state.selectedType === 'candidate') loadCandidateDetail(state.selectedId);
    if (action === 'detail-refresh' && state.selectedType === 'evaluation') loadDetail(state.selectedId);
    if (action === 'evaluate-submission' && canLeaveDetail()) requestAiEvaluation();
    if (action === 'manual-assessment' && state.canReview && canLeaveDetail()) {
      loadCandidateDetail(state.candidateDetail?.submission?.id || state.detail?.evaluation?.submission?.id);
    }
    if (action === 'retry-evaluation' && canLeaveDetail()) requestAiEvaluation();
    if (action === 'toggle-roster') {
      const collapsed=root.dataset.rosterCollapsed!=='true';root.dataset.rosterCollapsed=String(collapsed);target.setAttribute('aria-expanded',String(!collapsed));target.textContent=collapsed?'학생 명단 펼치기':'학생 명단 접기';return;
    }
    if (action === 'grade-evidence' || action === 'grade-rubric') {root.dataset.gradePanel=action==='grade-evidence'?'evidence':'rubric';root.querySelectorAll('[data-grade-mobile-tab]').forEach(x=>{x.setAttribute('aria-selected',String(x===target));x.tabIndex=x===target?0:-1;});return;}
    if (action === 'adopt-proposal') {
      if(hasDetailChanges()&&!window.confirm('현재 학생의 입력한 초안을 AI 제안 점수로 바꿀까요? 확정 점수는 변경하지 않습니다.'))return;
      for(const article of elements.detail.querySelectorAll('[data-binding-key]')){const value=article.dataset.candidatePoints;if(value==='')continue;const input=article.querySelector('[data-review-field="official-points"]');if(input)input.value=value;article.dataset.selectionSource='ai_accepted';for(const radio of article.querySelectorAll('[data-review-field="rubric-level"]'))radio.checked=radio.value!==''&&Number(radio.value)===Number(value);updateCriterion(article);}preserveGradeDraft();return;
    }
    if (action === 'save-next') {
      try{const selected=state.selectedId;const rows=visibleItems();const index=rows.findIndex(row=>row.id===selected);const next=rows.slice(index+1).find(row=>['evaluation','candidate'].includes(itemType(row)));
        const saved=await submitReview('draft',collectAdjustedItems(true));if(saved&&next){if(itemType(next)==='candidate')await loadCandidateDetail(next.id);else await loadDetail(next.id);}else if(saved)showNotice('초안을 저장했습니다. 현재 목록의 마지막 학생입니다.','success');
      }catch(error){showNotice(error.message,'error');}return;
    }
    if (action === 'save-score') {
      try { submitReview('draft', collectAdjustedItems(true)); }
      catch (error) { showNotice(error.message, 'error'); }
    }
    if (action === 'accept') submitReview('accepted');
    if (action === 'adjust') {
      try {
        const items = collectAdjustedItems();
        const adjusted = items.some(item => item.source === 'teacher_assigned');
        submitReview(adjusted ? 'adjusted' : 'accepted', adjusted ? items : []);
      }
      catch (error) { showNotice(error.message, 'error'); }
    }
    if (action === 'reject') openRejectDialog();
    if (action === 'withdraw-score') openRejectDialog(true);
    if (action === 'confirm-reject') {
      const decision = elements.rejectDialog.dataset.decision || 'rejected';
      const reason = fields.rejectReason.value.trim();
      if (!reason) {
        elements.rejectStatus.textContent = decision === 'withdrawn' ? '회수 사유를 입력해 주세요.' : '반려 사유를 입력해 주세요.';
        return;
      }
      closeRejectDialog();
      submitReview(decision, [], reason);
    }
  });

  root.addEventListener('keydown',event=>{
    const tab=event.target.closest('[data-grade-mobile-tab]');if(!tab||!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
    const tabs=[...root.querySelectorAll('[data-grade-mobile-tab]')];const next=event.key==='Home'?tabs[0]:event.key==='End'?tabs.at(-1):tabs[(tabs.indexOf(tab)+(event.key==='ArrowRight'?1:tabs.length-1))%tabs.length];event.preventDefault();next.click();next.focus();
  });
  root.addEventListener('input', event=>{if(event.target.matches('[data-review-field="official-points"],[data-review-field="reason-code"],[data-review-field="reason-note"]')){const article=event.target.closest('[data-binding-key]');if(article)article.dataset.selectionSource='teacher_assigned';preserveGradeDraft();}});
  root.addEventListener('change', (event) => {
    if (event.target.matches('[data-review-field="rubric-level"]')) {
      const article = event.target.closest('[data-binding-key]');
      const points = article?.querySelector('[data-review-field="official-points"]');
      if(article)article.dataset.selectionSource='teacher_assigned';
      if (points && event.target.checked) { points.value = event.target.value; updateCriterion(article); preserveGradeDraft(); }
      return;
    }
    if (elements.workflowDialog?.contains(event.target)) {
      if (event.target.matches('[data-review-role="workflow-score-visibility"],[data-review-role="workflow-feedback-visibility"],[data-review-role="workflow-special-note"]')
        && state.workflowPlan?.action === 'release' && !state.workflowPreparing) {
        const selected = new Set([...workflowNode('targets').querySelectorAll('input:checked')].map(box => state.workflowPlan.targets[Number(box.value)]?.id));
        refreshReleasePreview(state.workflowPlan, selected);
        return;
      }
      if (event.target === workflowNode('select-all')) workflowNode('targets').querySelectorAll('input').forEach(box => { box.checked = event.target.checked; });
      updateWorkflowSelection();
      return;
    }
    if (event.target === fields.context) {
      state.activeScope = null;
      resetBatch();
      scorePoller.stop();
      const context = filterContext();
      contextSelection = { context, assignmentId: '' };
      ++state.listRequest; ++state.detailRequest;
      state.items = []; state.detail = null; state.candidateDetail = null;
      elements.content.hidden = true;
      renderEmptyDetail('대상 변경', '배포 대상을 선택해 주세요.');
      window.OJAIWorkflow.setSelection({context,assignmentId:'',assignmentTitle:'',publicationId:'',publicationHash:''});
      loadAssignmentsForContext(context, '', requestedWorksheetId ? state.assignmentScopes.filter(scope => scope.context === context).map(scope => scope.assignment) : null).then(() => { if (filterContext() === context) loadEvaluations(); });
    } else if (event.target === fields.assignment || event.target === fields.state || event.target === fields.submissionStatus) {
      if (event.target === fields.assignment) state.activeScope = null;
      if (event.target === fields.assignment) resetBatch();
      if (event.target === fields.assignment && currentAssignment()) assignmentsUnavailable = false;
      loadEvaluations();
    }
    if (event.target.matches('[data-review-field="reason-code"]')) {
      const article = event.target.closest('[data-binding-key]');
      if (article) updateCriterion(article);
    }
  });

  root.addEventListener('input', (event) => {
    const writingEditor = event.target.closest('[data-report-writing]');
    if (writingEditor) updateWritingCheck(writingEditor);
    if (event.target === fields.search) renderList();
    if (event.target.matches('[data-review-field="official-points"]')) {
      const article = event.target.closest('[data-binding-key]');
      if (article) updateCriterion(article);
    }
  });

  if (workflowStage !== 'assessment') {
    const heading = root.querySelector('.oj-ai-submission-review__header h1, .oj-ai-submission-review__header h2');
    if (heading) heading.textContent = '보고서';
    fields.state.value = 'reviewed';
  }
  const scorePoller = createScoreStatusPoller({
    schedule: (callback, delay) => window.setTimeout(callback, delay),
    cancel: timer => window.clearTimeout(timer),
    canPoll: () => workflowStage === 'assessment'
      && document.visibilityState !== 'hidden' && !root.closest('[hidden]')
      && !state.submitting && !hasDetailChanges() && !root.querySelector('dialog[open]')
      && state.selectedType === 'evaluation' && state.selectedId === state.detail?.evaluation?.id
      && scorePending(state.detail),
    read: async () => {
      const envelope = await request(`/submission-evaluations/${encodeURIComponent(state.selectedId)}?${contextQuery(currentContext())}`);
      return envelope.data;
    },
    apply: detail => {
      if (detail?.evaluation?.id !== state.selectedId) throw new Error('평가 상태 응답을 확인할 수 없습니다.');
      state.detail = detail;
      state.items = state.items.map(item => item.kind === 'evaluation' && item.id === detail.evaluation.id
        ? { ...item, ...detail.evaluation } : item);
      renderList();
      renderDetail();
    },
    onError: error => showNotice(problemMessage(error, '평가 상태를 확인하지 못했습니다. 연결 후 다시 확인합니다.'), 'error'),
  });
  document.addEventListener('visibilitychange', () => scorePoller.start());
  document.addEventListener('ojai:assessment-tab-change', () => scorePoller.start());
  window.addEventListener('pageshow', () => scorePoller.start());
  window.addEventListener('pagehide', () => scorePoller.stop());
  window.addEventListener('pagehide', () => state.batch?.controller.stop());
  window.addEventListener('pagehide', () => state.workflowJob?.controller.stop());
  function resetScoreDownload() {
    state.scoreDownloadRequest += 1;
    state.scoreDownloading = false;
    const dialog = root.querySelector('[data-review-role="score-download-dialog"]');
    if (dialog) {
      dialog.querySelector('[data-review-action="confirm-score-download"]').disabled = false;
      dialog.querySelector('[data-review-field="score-download-mode"]').disabled = false;
    }
    updateBatchButton();
  }
  window.addEventListener('pagehide', () => {
    resetScoreDownload();
    root.querySelector('[data-review-role="score-download-dialog"][open]')?.close();
  });
  root.querySelector('[data-review-role="score-download-dialog"]')?.addEventListener('close', resetScoreDownload);
  elements.workflowDialog?.addEventListener('close', () => {
    state.workflowRequest += 1;
    state.workflowPreparing = false;
    state.workflowPlan = null;
    updateBatchButton();
  });
  updateBatchButton();
  loadContexts();
})(window, document);
