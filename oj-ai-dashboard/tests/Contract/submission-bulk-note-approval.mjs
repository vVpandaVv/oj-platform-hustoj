import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

// D-016 follow-up: "특기사항 일괄 승인" approves saved student-note drafts one learner at a time through the
// existing review/approve commands, and never touches score, feedback or release state.
const window = {};
vm.runInNewContext(await readFile('resources/js/submission-evaluation-review-workbench.js', 'utf8'), {
  window, document: { querySelector: () => null }, URLSearchParams, Intl,
});
const { workflowBulkReason: reason, workflowBulkCommand: command, createWorkflowBulk: create } = window.OJAISubmissionEvaluationReviewWorkbench;
const clone = value => JSON.parse(JSON.stringify(value));
const hash = 'a'.repeat(64);
const hash2 = 'c'.repeat(64);
const context = { type: 'group', id: 'group:10', revision: 'membership-4' };

function detail({ id = 'evaluation-1', reviewed = true, runs = [] } = {}) {
  return {
    evaluation: { id, state: reviewed ? 'reviewed' : 'review_required', assignment: { id: 'assignment-1' }, context,
      submission: { is_source_current: true, state: 'submitted', source_revision_id: 'revision-1' },
      review: { official_scope: reviewed ? 'this_evaluation' : 'none', official_id: reviewed ? 'official-1' : null }, release: {} },
    selected_result: { id: 'result-1', items: [] },
    review_precondition: { expected_result_id: 'result-1', expected_result_hash: hash,
      expected_official_review_id: reviewed ? 'official-1' : null, expected_official_review_hash: reviewed ? hash : null, expected_review_no: reviewed ? 1 : 0 },
    reviews: reviewed ? [{ id: 'official-1', result_id: 'result-1', review_no: 1, decision: 'accepted', official_score: '16', is_official: true }] : [],
    feedback: [], releases: [], runs,
  };
}
const content = (extra = {}) => ({ summary: { text: '자료 두 개를 비교해 근거를 연결함.', evidence_keys: ['E1'] },
  strengths: [{ text: '자료를 정확히 인용함.', evidence_keys: ['E1'] }], support_suggestions: [{ text: '반대 사례 검토를 안내함.', evidence_keys: ['E1'] }],
  evidence: [{ evidence_key: 'E1', observation: '자료 두 개를 비교함.' }], safety_flags: [], ...extra });
function note(state, { evaluationId = 'evaluation-1', review = 'official-1', reviewHash = hash, body = content() } = {}) {
  const revision = { id: `note-revision-${state}`, revision_no: 2, state, include_in_reports: false, content: body, content_hash: hash,
    source: { official_review_id: review, official_review_hash: reviewHash } };
  return { note: { id: `note-${evaluationId}`, evaluation: { id: evaluationId } }, revisions: [{ id: 'first', state: 'ai_draft' }, revision],
    precondition: { latest_revision_id: revision.id, latest_revision_hash: hash, latest_revision_no: 2, latest_state: state, include_in_reports: false } };
}

// Skip reasons: only a current, unapproved draft for the approved score is a target.
assert.equal(reason('approve-note', detail({ reviewed: false }), false, null, note('teacher_draft')), '점수 미승인');
assert.equal(reason('approve-note', detail(), false, null, null), '특기사항 없음');
assert.equal(reason('approve-note', detail(), true, null, note('approved')), '이미 특기사항 승인됨');
assert.equal(reason('approve-note', detail(), true, null, note('rejected')), '기각된 특기사항');
assert.match(reason('approve-note', detail(), true, null, note('superseded')), /다시 작성/);
assert.match(reason('approve-note', detail(), true, null, note('teacher_draft', { review: 'old-review' })), /점수 변경/, 'A note for an older score is stale.');
assert.match(reason('approve-note', detail(), true, null, note('teacher_draft', { reviewHash: hash2 })), /점수 변경/);
assert.equal(reason('approve-note', detail({ runs: [{ operation: 'special_note_draft', state: 'running' }] }), true, null, note('ai_draft')), '특기사항 생성 중');
assert.equal(reason('approve-note', detail(), true, null, note('ai_draft', { body: content({ safety_flags: ['x'] }) })), 'AI 초안 직접 확인 필요');
assert.equal(reason('approve-note', detail(), true, null, note('teacher_draft', { body: content({ summary: { text: ' ', evidence_keys: ['E1'] } }) })), '특기사항 비어 있음');
assert.equal(reason('approve-note', detail(), true, null, note('teacher_draft', { evaluationId: 'evaluation-9' })), '특기사항 상태 확인 필요', 'Another learner\'s note is never approved.');
const drifted = note('teacher_draft'); drifted.precondition.latest_revision_id = 'other';
assert.equal(reason('approve-note', detail(), true, null, drifted), '특기사항 상태 확인 필요');
assert.equal(reason('approve-note', detail(), true, null, note('teacher_draft')), '');
assert.equal(reason('approve-note', detail(), true, null, note('ai_draft')), '');

// Commands: teacher draft → approve; AI draft → saved unchanged as teacher draft (edit) first.
const teacherBody = command('approve-note', detail(), 'approve-1', null, note('teacher_draft'));
assert.deepEqual(clone(teacherBody), { command_id: 'approve-1', payload: {}, expected: { expected_include_in_reports: false,
  expected_official_review_hash: hash, expected_official_review_id: 'official-1', expected_revision_hash: hash,
  expected_revision_id: 'note-revision-teacher_draft', expected_revision_no: 2, expected_state: 'teacher_draft' } });
const aiBody = command('approve-note', detail(), 'save-1', null, note('ai_draft'));
assert.equal(aiBody.payload.decision, 'teacher_draft');
assert.equal(aiBody.payload.source_mode, 'edit');
assert.equal(aiBody.expected.expected_state, 'ai_draft');
const { safety_flags: _flags, ...unchanged } = content();
assert.deepEqual(clone(aiBody.payload.note), unchanged, 'The AI draft is saved without changes.');

const receipt = (path, body, noteId = 'note-evaluation-1', id = 'evaluation-1') => {
  const state = path.includes('/commands/review?') ? 'teacher_draft' : 'approved';
  return { data: { note_id: noteId, evaluation_id: id,
    official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash },
    note_revision: { id: `${state}-${body.command_id}`, hash: hash2, revision_no: body.expected.expected_revision_no + 1, state,
      include_in_reports: false, previous_revision_id: body.expected.expected_revision_id, source_evaluation_run_id: null } } };
};
const target = (d, n, id = 'evaluation-1') => ({ id, assignmentId: 'assignment-1', revisionId: 'revision-1', learner: { user_id: 1 },
  noteId: n.note.id, approveCommandId: `approve-${id}`, body: command('approve-note', d, `save-${id}`, null, n) });

// AI draft: save, then approve with the pre-issued id; a lost approval response replays the exact command.
{
  const posts = [];
  let lost = true;
  const d = detail();
  const n = note('ai_draft');
  const batch = create({ action: 'approve-note', targets: [target(d, n)], context, onProgress() {},
    read: async () => ({ detail: d, hasNote: true, note: n }),
    send: async (path, request) => {
      posts.push(clone({ path, request }));
      if (path.includes('/commands/approve?') && lost) { lost = false; throw new Error('response lost'); }
      return receipt(path, request.body);
    } });
  await assert.rejects(batch.run(), /lost/);
  await batch.run();
  assert.deepEqual(posts.map(post => post.path.split('?')[0]), [
    '/student-notes/note-evaluation-1/commands/review',
    '/student-notes/note-evaluation-1/commands/approve',
    '/student-notes/note-evaluation-1/commands/approve']);
  assert.ok(posts[0].path.includes('context_type=group'), 'Every command carries the group scope.');
  assert.deepEqual(posts[1], posts[2], 'Uncertain approval replays the exact command.');
  assert.equal(posts[1].request.body.command_id, 'approve-evaluation-1');
  assert.equal(posts[1].request.idempotencyKey, 'approve-evaluation-1');
  assert.equal(posts[1].request.body.expected.expected_revision_id, 'teacher_draft-save-evaluation-1');
  assert.equal(posts[1].request.body.expected.expected_revision_hash, hash2);
  assert.equal(posts[1].request.body.expected.expected_revision_no, 3);
  assert.equal(posts[1].request.body.expected.expected_state, 'teacher_draft');
  assert.ok(posts.every(post => !/submission-evaluations|feedback|release/.test(post.path)), 'Note approval never changes score, feedback or release state.');
  assert.deepEqual(clone(batch.snapshot().results.map(r => [r.status, r.reason])), [['succeeded', '특기사항 승인 완료']]);
}
// Teacher draft approved directly; a learner whose note was approved, went stale or changed meanwhile is skipped without a request.
{
  const posts = [];
  const ok = note('teacher_draft');
  const targets = ['evaluation-1', 'evaluation-2', 'evaluation-3', 'evaluation-4'].map(id => target(detail({ id }), note('teacher_draft', { evaluationId: id }), id));
  const current = {
    'evaluation-1': ok,
    'evaluation-2': note('approved', { evaluationId: 'evaluation-2' }),
    'evaluation-3': note('teacher_draft', { evaluationId: 'evaluation-3', review: 'old-review' }),
    'evaluation-4': note('teacher_draft', { evaluationId: 'evaluation-4', body: content({ summary: { text: '교사가 다시 고친 문장임.', evidence_keys: ['E1'] } }) }),
  };
  current['evaluation-4'].precondition.latest_revision_hash = hash2;
  const batch = create({ action: 'approve-note', targets, context, onProgress() {},
    read: async t => ({ detail: detail({ id: t.id }), hasNote: true, note: current[t.id] }),
    send: async (path, request) => { posts.push(path); return receipt(path, request.body); } });
  await batch.run();
  assert.deepEqual(posts.map(path => path.split('?')[0]), ['/student-notes/note-evaluation-1/commands/approve']);
  assert.deepEqual(clone(batch.snapshot().results.map(r => [r.status, r.reason])), [
    ['succeeded', '특기사항 승인 완료'], ['skipped', '이미 특기사항 승인됨'], ['skipped', '점수 변경 · 특기사항 다시 작성 필요'], ['skipped', '확인 후 평가 정보가 변경됨']]);
}
// Another teacher's or learner's note (404) is a per-learner failure; a conflict (409) is too.
{
  const d = detail();
  const n = note('teacher_draft');
  const outcomes = [404, 409];
  const batch = create({ action: 'approve-note', targets: [target(d, n), target(d, n)], context, onProgress() {},
    read: async () => ({ detail: d, hasNote: true, note: n }),
    send: async () => { const error = new Error('denied'); error.status = outcomes.shift(); throw error; } });
  await batch.run();
  assert.deepEqual(clone(batch.snapshot().results.map(r => [r.status, r.reason])), [['failed', '접근 대상 없음'], ['failed', '변경 충돌 · 개별 확인 필요']]);
}
// Lost permission (403) stops the batch instead of recording a skip.
{
  const d = detail();
  const n = note('teacher_draft');
  const batch = create({ action: 'approve-note', targets: [target(d, n)], context, onProgress() {},
    read: async () => ({ detail: d, hasNote: true, note: n }), send: async () => { const error = new Error('denied'); error.status = 403; throw error; } });
  await assert.rejects(batch.run(), error => error.status === 403);
  assert.equal(batch.snapshot().results.length, 0);
}
// A note replaced by a different note id after the preview is not approved.
{
  const posts = [];
  const d = detail();
  const n = note('teacher_draft');
  const other = note('teacher_draft'); other.note.id = 'note-other';
  const batch = create({ action: 'approve-note', targets: [target(d, n)], context, onProgress() {},
    read: async () => ({ detail: d, hasNote: true, note: other }), send: async path => { posts.push(path); return {}; } });
  await batch.run();
  assert.equal(posts.length, 0);
  assert.equal(batch.snapshot().results[0].status, 'skipped');
}
console.log('PASS D-016 bulk special-note approval: skips (none/approved/stale/generating/safety/other learner), AI draft save-then-approve replay, 404/409 failures, permission stop, no score/feedback/release writes.');
