// In-memory server contract for browser checks. No real AI or student data.
export function installBulkFixture({ stage, mode = 'normal', teacher = false, drafts = false }) {
  const hash = 'a'.repeat(64);
  const context = { type: 'group', id: 'group:10', revision: 'membership-4', label: '검증 1학년 1반', selectable: true };
  const assignment = { id: 'assignment-1', worksheet_id: 'worksheet-1', title: '디지털 사회 탐구', state: 'open', schedule_version: 1 };
  const details = new Map();
  const rows = [];
  const notes = new Set(['evaluation-3']);
  const noteDetails = new Map();
  const noteContent = n => ({ summary: { text: `학생 ${n}의 근거 연결 수행을 확인함.`, evidence_keys: ['E1'] },
    strengths: [{ text: '자료를 정확히 인용함.', evidence_keys: ['E1'] }], support_suggestions: [],
    evidence: [{ evidence_key: 'E1', observation: '자료 두 개를 비교함.' }], safety_flags: [] });
  const reviewed = stage === 'report' || stage === 'release';
  for (let n = 1; n <= 6; n += 1) {
    const id = `evaluation-${n}`;
    const learner = { user_id: n, display_name: `학생 ${n}`, login: `1010${n}`, management_name: `1반 ${n}번` };
    const evaluation = { id, state: reviewed ? 'reviewed' : 'review_required', assignment, context, learner,
      submission: { id: `submission-${n}`, state: 'submitted', source_revision_id: `revision-${n}`, is_source_current: true, submitted_at_utc: '2026-09-21 01:00:00' },
      candidate: { id: `result-${n}`, score: '16', maximum_score: '20', confidence: '0.9', abstained: false, safety_flagged: false },
      priority: { review_needed_count: 0 }, feedback: { count: 0 }, release: {},
      review: { official_scope: reviewed ? 'this_evaluation' : 'none', official_id: reviewed ? `official-${n}` : null },
      latest_run: { id: `run-${n}`, run_no: 1, state: 'succeeded' } };
    const detail = { evaluation, selected_result: { id: `result-${n}`, maximum_score: '20', abstained: false, safety_flagged: false, summary: '주어진 자료의 근거를 연결하여 설명함.',
      items: [{ binding_key: hash, criterion_id: 'criterion-1', label: '근거 설명', decision: 'score', candidate_points: '16', maximum_points: '20', flags: [], evidence: [], position: 0 }] },
      review_precondition: { expected_result_id: `result-${n}`, expected_result_hash: hash, expected_official_review_id: reviewed ? `official-${n}` : null, expected_official_review_hash: reviewed ? hash : null, expected_review_no: reviewed ? 1 : 0 },
      reviews: reviewed ? [{ id: `official-${n}`, result_id: `result-${n}`, is_official: true, review_no: 1, decision: 'accepted', official_score: '16' }] : [], feedback: [], releases: [], runs: [],
      source: { submission_revision: { id: `revision-${n}`, content_hash: hash, is_official: true }, worksheet_publication: { id: 'publication-1', content_hash: hash },
        responses: [], bindings: [{ binding_key: hash, label: '근거 설명', maximum_points: '20' }] } };
    if (reviewed) {
      if (n === 2) { detail.feedback = [{ id: 'feedback-2', hash, state: 'approved', review_id: 'official-2', profile: { value: { source_hash: hash } } }]; evaluation.feedback.count = 1; }
      if (n === 4) detail.runs = [{ operation: 'feedback_draft', state: 'queued' }, { operation: 'special_note_draft', state: 'queued' }];
      if (drafts && (n === 1 || n === 3)) {
        // D-016: teacher draft (1) and AI draft (3) awaiting feedback approval.
        detail.feedback = [{ id: `feedback-${n}`, hash, revision_no: 1, state: n === 1 ? 'teacher_draft' : 'ai_draft', review_id: `official-${n}`,
          profile: { value: { source_hash: hash, overall_feedback: `학생 ${n}의 종합 의견임.`, next_steps: ['출처를 함께 적기'],
            criterion_feedback: [{ binding_key: hash, strength: '근거를 정확히 인용함.', next_step: '반대 사례도 검토하기' }] } } }];
        evaluation.feedback.count = 1;
      }
      if (drafts && [1, 2, 3, 4].includes(n)) {
        // D-016: teacher draft (1), approved (2), AI draft (3) and a note still generating (4) for special-note approval.
        const state = { 1: 'teacher_draft', 2: 'approved', 3: 'ai_draft', 4: 'teacher_draft' }[n];
        const revision = { id: `note-revision-${n}`, revision_no: 1, state, include_in_reports: false, content: noteContent(n), content_hash: hash,
          source: { official_review_id: `official-${n}`, official_review_hash: hash } };
        noteDetails.set(`note-${id}`, { note: { id: `note-${id}`, evaluation: { id } }, revisions: [revision],
          precondition: { latest_revision_id: revision.id, latest_revision_hash: hash, latest_revision_no: 1, latest_state: state, include_in_reports: false } });
      }
      if (drafts) detail.reviews[0].score_decisions = { value: { items: [{ binding_key: hash, official_points: '16.0000', source: 'ai_accepted', position: 0 }] } };
    } else {
      if (n === 3) { detail.selected_result.abstained = true; detail.selected_result.items[0].candidate_points = null; }
      if (n === 4) { evaluation.state = 'reviewed'; evaluation.review.official_id = 'already-reviewed'; }
    }
    if (teacher) {
      detail.selected_result.provider_status = 'not_requested';
      detail.selected_result.items[0].candidate_points = null;
      detail.review_precondition.expected_review_no = 1;
      detail.reviews = [{ id: `draft-${n}`, result_id: `result-${n}`, review_no: 1, decision: 'draft', official_score: n === 1 ? '12' : '0',
        score_decisions: { value: { items: n === 3 ? [] : [{ binding_key: hash, source: 'teacher_assigned', official_points: n === 1 ? '12.0000' : '0.0000', reason_code: 'manual_assessment', reason_note: '답안을 확인함.' }] } } }];
    }
    if (stage === 'release') {
      if (n === 1) { detail.reviews[0].official_score = '0'; detail.reviews[0].decision = 'adjusted'; }
      if (n === 3) { evaluation.release = { current_id: 'existing-release', current_hash: hash, state: 'released', count: 1 }; detail.releases = [{ id: 'existing-release', state: 'released' }]; }
      if (n === 4) { evaluation.state = 'review_required'; evaluation.review.official_scope = 'none'; detail.review_precondition.expected_official_review_id = null; detail.reviews = []; }
    }
    if (n === 5) evaluation.submission.is_source_current = false;
    details.set(id, detail);
    rows.push({ id: `target-${n}`, learner, assigned: n !== 6, current_member: true, status: 'submitted',
      submission: { id: `submission-${n}`, official_revision_id: `revision-${n}` } });
  }
  const clone = value => JSON.parse(JSON.stringify(value));
  const envelope = (data, meta = {}) => ({ data: clone(data), meta });
  const response = (payload, status = 200) => ({ ok: status < 400, status, json: async () => clone(payload) });
  window.__bulkPosts = [];
  window.__bulkReads = [];
  window.__bulkMode = mode;
  window.__bulkMutate = id => {
    details.get(id).review_precondition.expected_result_hash = 'b'.repeat(64);
    details.get(id).review_precondition.expected_official_review_hash = 'b'.repeat(64);
  };
  window.__bulkReadCount = 0;
  window.__bulkOriginalMode = 'normal';
  const escape = value => String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
  const originalText = n => n === 2 ? Array.from({ length: 240 }, (_, index) => `학생 2 원문 ${index + 1}: 자료를 비교하고 직접 작성한 긴 설명을 끝까지 보존합니다.`).join('\n') + '\n학생 2 원문 마지막 줄 END-ORIGINAL-2'
    : `\n학생 ${n} 원문 <img src=x onerror="window.__originalAttack=1"> & <script>window.__originalAttack=2</script>\n  들여쓴 코드\n    return a < b;\n\n`;
  window.__bulkOriginalText = originalText;
  const originalView = n => ({ revision_id: `revision-${n}`, submission_id: `submission-${n}`,
    html: `<!doctype html><html><head><style>.hidden{display:none}</style></head><body><main>
      <p>TEACHER-REFERENCE MODEL-ANSWER PRIVATE-RUBRIC AI-PROMPT must never print</p>
      ${n === 3 ? '' : `<section class="response"><h4>학생 ${n} 서술 답안</h4><div class="answer"><div class="answer-text">${escape(originalText(n))}</div></div></section>
      <section class="response"><h4>표 작성</h4><div class="answer"><table><thead><tr><th>자료</th><th>학생 의견</th></tr></thead><tbody><tr><th>자료 A</th><td>학생 ${n} 표 내용</td></tr><tr><th>자료 B</th><td>반대 근거</td></tr></tbody></table></div></section>
      <section class="response"><h4>선택한 답</h4><div class="answer"><div class="choice selected">선택한 보기 ${n}</div><div class="choice selected">추가 선택 ${n}</div></div></section>
      <section class="response"><h4>코드</h4><div class="answer"><pre><code>if (a &lt; b) {\n  return "학생 ${n}";\n}</code></pre></div></section>
      <section class="response"><h4>첨부</h4><div class="answer"><ul class="attachments"><li><img src="https://untrusted.test/student-image.png">student-image.png</li></ul></div></section>`}
      </main><script>window.__originalAttack=3</script></body></html>` });
  const receipts = new Map();
  window.fetch = async (url, options = {}) => {
    const value = new URL(url);
    const path = value.pathname.replace('/wp-json/oj-ai/v1', '');
    const query = value.searchParams;
    if (options.method === 'POST') {
      const body = JSON.parse(options.body);
      if (path.startsWith('/student-notes/')) {
        window.__bulkPosts.push({ path, body, key: options.headers['Idempotency-Key'] });
        if (receipts.has(body.command_id)) return response(receipts.get(body.command_id));
        const noteDetail = noteDetails.get(path.split('/')[2]);
        const latest = noteDetail.revisions.at(-1);
        const state = path.endsWith('/approve') ? 'approved' : 'teacher_draft';
        const revision = { ...latest, id: `${state}-${noteDetail.note.id}`, revision_no: latest.revision_no + 1, state, previous_revision_id: latest.id };
        noteDetail.revisions.push(revision);
        noteDetail.precondition = { latest_revision_id: revision.id, latest_revision_hash: hash, latest_revision_no: revision.revision_no, latest_state: state, include_in_reports: false };
        const result = envelope({ note_id: noteDetail.note.id, evaluation_id: noteDetail.note.evaluation.id,
          official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash },
          note_revision: { id: revision.id, hash, revision_no: revision.revision_no, state, include_in_reports: false, previous_revision_id: latest.id, source_evaluation_run_id: null } });
        receipts.set(body.command_id, result);
        return response(result);
      }
      const id = path.split('/')[2];
      const d = details.get(id);
      window.__bulkPosts.push({ path, body, key: options.headers['Idempotency-Key'] });
      if (window.__bulkMode === 'denied') return response({ message: '권한이 변경되었습니다.', data: { status: 403 } }, 403);
      if (window.__bulkMode === 'conflict' && id === 'evaluation-1') return response({ message: '수정 충돌', data: { status: 409 } }, 409);
      if (receipts.has(body.command_id)) return response(receipts.get(body.command_id));
      if (window.__bulkMode === 'slow') await new Promise(resolve => { window.__bulkResolve = resolve; });
      let result;
      if (path.endsWith('/review')) {
        d.evaluation.state = 'reviewed';
        d.evaluation.review = { official_scope: 'this_evaluation', official_id: `official-${id}` };
        result = envelope({ evaluation: { id }, result: { id: body.expected.expected_result_id, hash: body.expected.expected_result_hash }, review: { id: `official-${id}`, decision: body.payload.decision }, official_review: { id: `official-${id}` } });
      } else if (path.endsWith('/review-feedback') || path.endsWith('/approve-feedback')) {
        const state = path.endsWith('/approve-feedback') ? 'approved' : 'teacher_draft';
        const revision = { id: `${state}-${id}`, hash, revision_no: body.expected.expected_feedback_revision_no + 1, state,
          previous_revision_id: body.expected.expected_feedback_revision_id, review_id: body.expected.expected_official_review_id,
          profile: d.feedback.at(-1)?.profile };
        d.feedback.push(revision);
        result = envelope({ evaluation_id: id, official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash }, feedback_revision: revision });
      } else if (path.endsWith('/release')) {
        d.evaluation.release = { current_id: `release-${id}`, current_hash: hash, state: 'released', count: 1 };
        d.releases.push({ id: `release-${id}`, state: 'released' });
        result = envelope({ evaluation_id: id, official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash },
          release: { id: `release-${id}`, hash, projection_hash: hash, state: 'released', release_no: 1, feedback_revision_id: body.expected.expected_feedback_revision_id } });
      } else {
        const operation = path.endsWith('/generate-feedback') ? 'feedback_draft' : 'special_note_draft';
        d.runs.unshift({ id: `new-${id}`, state: 'queued', operation });
        result = envelope({ evaluation_id: id, official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash }, run: { id: `new-${id}`, state: 'queued', operation } });
      }
      receipts.set(body.command_id, result);
      if (window.__bulkMode === 'lost') { window.__bulkMode = 'normal'; throw new Error('응답 연결 끊김'); }
      return response(result);
    }
    window.__bulkReads.push(path + value.search);
    if (path === '/contexts') return response(envelope({ items: [context] }));
    if (path === '/assignments') return response(envelope({ items: [assignment] }));
    if (path === '/submission-evaluation-roster') return response(envelope({ items: rows }, { server_time_utc: '2026-09-21 02:00:00' }));
    if (path === '/submission-evaluation-candidates') return response(envelope({ items: [] }));
    if (path === '/submission-evaluations') {
      const values = [...details.values()].map(d => d.evaluation);
      const second = query.get('cursor') === 'page2';
      return response(envelope({ items: second ? values.slice(2) : values.slice(0, 2) }, { next_cursor: second ? '' : 'page2' }));
    }
    if (path.startsWith('/submission-revisions/')) {
      if (query.get('context_type') !== context.type || query.get('context_id') !== context.id || query.get('context_revision') !== context.revision) {
        return response({ message: '범위가 다릅니다.', data: { status: 403 } }, 403);
      }
      if (window.__bulkOriginalMode === 'denied') return response({ message: '학생 작성 내용 조회 권한이 없습니다.', data: { status: 403 } }, 403);
      if (window.__bulkOriginalMode === 'missing') return response({ message: '공식 제출 문서가 없습니다.', data: { status: 404 } }, 404);
      const n = Number(path.split('/')[2].replace('revision-', ''));
      const view = originalView(n);
      if (window.__bulkOriginalMode === 'wrong-student') view.submission_id = 'submission-6';
      if (window.__bulkOriginalMode === 'wrong-revision') view.revision_id = 'revision-old';
      if (window.__bulkOriginalMode === 'invalid') view.html = '<p>문서 불러오기 실패</p>';
      if (window.__bulkOriginalMode === 'changed-source') details.get(`evaluation-${n}`).evaluation.submission.is_source_current = false;
      if (window.__bulkOriginalMode === 'changed-hash') details.get(`evaluation-${n}`).source.submission_revision.content_hash = 'c'.repeat(64);
      if (window.__bulkOriginalMode === 'changed-publication') details.get(`evaluation-${n}`).source.worksheet_publication.id = 'publication-other';
      if (window.__bulkOriginalMode === 'slow') await new Promise(resolve => { window.__bulkOriginalResolve = resolve; });
      return response(envelope({ submission_view: view }));
    }
    if (path.startsWith('/submission-evaluations/')) {
      window.__bulkReadCount += 1;
      return response(envelope(details.get(path.split('/')[2])));
    }
    if (path === '/student-notes') return response(envelope({ items: [...(noteDetails.size ? noteDetails.values() : [])].map(d => d.note)
      .concat(noteDetails.size ? [] : [...notes].map(id => ({ id: `note-${id}`, evaluation: { id } }))) }));
    if (path.startsWith('/student-notes/')) return response(envelope(noteDetails.get(path.split('/')[2]) || { note: { id: path.split('/')[2] }, revisions: [], precondition: {} }));
    return response({ message: 'Fixture route missing: ' + path, data: { status: 404 } }, 404);
  };
}
