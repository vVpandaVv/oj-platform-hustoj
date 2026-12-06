import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

// D-016: score approval, feedback approval and result release run as separate bulk actions.
const window = {};
vm.runInNewContext(await readFile('resources/js/submission-evaluation-review-workbench.js', 'utf8'), {
  window, document: { querySelector: () => null }, URLSearchParams, Intl,
});
const api = window.OJAISubmissionEvaluationReviewWorkbench;
const { workflowBulkReason: reason, workflowBulkCommand: command, createWorkflowBulk: create, scoreBulkMode, reportSheetModel } = api;
const clone = value => JSON.parse(JSON.stringify(value));
const hash = 'a'.repeat(64);
const hash2 = 'c'.repeat(64);
const context = { type: 'group', id: 'group:10', revision: 'membership-4' };
const profile = (extra = {}) => ({ value: { source_hash: hash, overall_feedback: '근거를 연결해 설명함.', next_steps: ['자료 출처를 함께 적기'],
  criterion_feedback: [{ binding_key: hash, strength: '자료를 정확히 인용함.', next_step: '반대 사례도 검토하기' }], ...extra } });
function detail({ id = 'evaluation-1', reviewed = true, feedback = null } = {}) {
  return {
    evaluation: { id, state: reviewed ? 'reviewed' : 'review_required', assignment: { id: 'assignment-1' }, context,
      submission: { is_source_current: true, state: 'submitted', source_revision_id: 'revision-1' },
      candidate: { id: 'result-1', maximum_score: '20' }, priority: { review_needed_count: 0 },
      review: { official_scope: reviewed ? 'this_evaluation' : 'none', official_id: reviewed ? 'official-1' : null }, release: {} },
    selected_result: { id: 'result-1', maximum_score: '20', abstained: false, safety_flagged: false,
      items: [{ binding_key: hash, decision: 'score', candidate_points: '16', maximum_points: '20', flags: [], position: 0,
        levels: [{ points: '20', label: '우수' }, { points: '16', label: '보통' }, { points: '0', label: '미흡' }] }] },
    source: { bindings: [{ binding_key: hash, label: '근거 설명' }] },
    review_precondition: { expected_result_id: 'result-1', expected_result_hash: hash,
      expected_official_review_id: reviewed ? 'official-1' : null, expected_official_review_hash: reviewed ? hash : null, expected_review_no: reviewed ? 1 : 0 },
    reviews: reviewed ? [{ id: 'official-1', result_id: 'result-1', review_no: 1, decision: 'accepted', official_score: '16', is_official: true,
      score_decisions: { value: { items: [{ binding_key: hash, official_points: '16.0000', source: 'ai_accepted' }] } } }] : [],
    feedback: feedback ? [feedback] : [], releases: [], runs: [],
  };
}
const revision = (state, extra = {}) => ({ id: `feedback-${state}`, hash, revision_no: 1, state, review_id: 'official-1', profile: profile(), ...extra });

// Score approval: one standard action resolves to the saved teacher grade or the AI score.
assert.equal(scoreBulkMode(detail({ reviewed: false })), 'accept');
assert.equal(reason('score', detail({ reviewed: false })), '');
assert.equal(command('score', detail({ reviewed: false }), 'score-1').payload.decision, 'accepted');
const draft = detail({ reviewed: false });
draft.selected_result.provider_status = 'not_requested';
draft.review_precondition.expected_review_no = 1;
draft.reviews = [{ id: 'draft-1', result_id: 'result-1', review_no: 1, decision: 'draft', score_decisions: { value: { items: [
  { binding_key: hash, source: 'teacher_assigned', official_points: '20.0000', reason_code: 'manual_assessment', reason_note: '확인함.' }] } } }];
assert.equal(scoreBulkMode(draft), 'teacher');
assert.equal(reason('score', draft), '');
assert.equal(command('score', draft, 'score-2').payload.decision, 'adjusted');
assert.notEqual(reason('score', detail()), '', 'An approved score is skipped.');

// Feedback approval needs an approved score and an unapproved current draft.
assert.equal(reason('approve-feedback', detail({ reviewed: false, feedback: revision('teacher_draft') })), '점수 미승인');
assert.equal(reason('approve-feedback', detail()), '피드백 없음');
assert.equal(reason('approve-feedback', detail({ feedback: revision('approved') })), '이미 피드백 승인됨');
assert.equal(reason('approve-feedback', detail({ feedback: revision('rejected') })), '기각된 피드백');
assert.match(reason('approve-feedback', detail({ feedback: revision('teacher_draft', { review_id: 'old-review' }) })), /점수 변경/);
assert.equal(reason('approve-feedback', detail({ feedback: revision('ai_draft', { profile: profile({ safety_flags: ['x'] }) }) })), 'AI 초안 직접 확인 필요');
const generating = detail({ feedback: revision('teacher_draft') }); generating.runs = [{ operation: 'feedback_draft', state: 'running' }];
assert.equal(reason('approve-feedback', generating), '피드백 생성 중');
const brokenDraft = detail({ feedback: revision('ai_draft', { profile: profile({ overall_feedback: '' }) }) });
assert.notEqual(reason('approve-feedback', brokenDraft), '', 'Incomplete AI drafts are left for individual review.');
assert.equal(reason('approve-feedback', detail({ feedback: revision('teacher_draft') })), '');
assert.equal(reason('approve-feedback', detail({ feedback: revision('ai_draft') })), '');
const teacherBody = command('approve-feedback', detail({ feedback: revision('teacher_draft') }), 'approve-1');
assert.deepEqual(clone(teacherBody.payload), {});
assert.equal(teacherBody.expected.expected_feedback_revision_id, 'feedback-teacher_draft');
const aiBody = command('approve-feedback', detail({ feedback: revision('ai_draft') }), 'save-1');
assert.equal(aiBody.payload.decision, 'teacher_draft');
assert.equal(aiBody.payload.source_mode, 'edit');
assert.deepEqual(clone(aiBody.payload.feedback), { criterion_feedback: [{ binding_key: hash, strength: '자료를 정확히 인용함.', next_step: '반대 사례도 검토하기' }],
  next_steps: ['자료 출처를 함께 적기'], overall_feedback: '근거를 연결해 설명함.' });

// Editing approved feedback creates a new teacher draft, which must be approved again.
const edited = detail({ feedback: revision('approved') });
edited.feedback.push(revision('teacher_draft', { id: 'feedback-edited', revision_no: 3 }));
assert.equal(reason('approve-feedback', edited), '');
assert.notEqual(reason('release', edited, false, { scoreVisibility: 'total', feedbackVisibility: 'shown' }), '', 'Edited feedback is no longer releasable as approved.');
assert.equal(reason('release', edited, false, { scoreVisibility: 'total', feedbackVisibility: 'hidden' }), '', 'Score-only release stays available.');
assert.notEqual(reason('release', detail({ reviewed: false }), false, { scoreVisibility: 'total', feedbackVisibility: 'hidden' }), '', 'Release needs an approved score.');

const receipt = (body, state, id = 'evaluation-1') => ({ data: { evaluation_id: id,
  official_review: { id: body.expected.expected_official_review_id, hash: body.expected.expected_official_review_hash },
  feedback_revision: { id: `${state}-${body.command_id}`, hash: hash2, revision_no: body.expected.expected_feedback_revision_no + 1, state,
    previous_revision_id: body.expected.expected_feedback_revision_id } } });
const target = (d, id = 'evaluation-1') => ({ id, assignmentId: 'assignment-1', revisionId: 'revision-1', learner: { user_id: 1 },
  approveCommandId: `approve-${id}`, body: command('approve-feedback', d, `save-${id}`) });

// AI draft: save unchanged as teacher draft, then approve; a lost approval response replays the same command.
{
  const posts = [];
  let lost = true;
  const ai = detail({ feedback: revision('ai_draft') });
  const batch = create({ action: 'approve-feedback', targets: [target(ai)], context, onProgress() {},
    read: async () => ({ detail: ai }),
    send: async (path, request) => {
      posts.push(clone({ path, request }));
      const body = request.body;
      if (path.includes('/approve-feedback?') && lost) { lost = false; throw new Error('response lost'); }
      return receipt(body, path.includes('/review-feedback?') ? 'teacher_draft' : 'approved');
    } });
  await assert.rejects(batch.run(), /lost/);
  await batch.run();
  assert.deepEqual(posts.map(post => post.path.split('?')[0]), [
    '/submission-evaluations/evaluation-1/commands/review-feedback',
    '/submission-evaluations/evaluation-1/commands/approve-feedback',
    '/submission-evaluations/evaluation-1/commands/approve-feedback']);
  assert.deepEqual(posts[1], posts[2], 'Uncertain approval replays the exact command.');
  assert.equal(posts[1].request.body.command_id, 'approve-evaluation-1');
  assert.equal(posts[1].request.body.expected.expected_feedback_revision_id, 'teacher_draft-save-evaluation-1');
  assert.ok(posts.every(post => !/\/(release|review)\?/.test(post.path)), 'Feedback approval never changes score or release state.');
  assert.equal(batch.snapshot().results[0].status, 'succeeded');
  assert.equal(batch.snapshot().results[0].reason, '피드백 승인 완료');
}
// Teacher draft is approved directly; a target whose score approval disappeared is skipped without a request.
{
  const posts = [];
  const ok = detail({ id: 'evaluation-1', feedback: revision('teacher_draft') });
  const later = detail({ id: 'evaluation-2', feedback: revision('teacher_draft') });
  const targets = [target(ok), target(later, 'evaluation-2')];
  const withdrawn = detail({ id: 'evaluation-2', reviewed: false, feedback: revision('teacher_draft') });
  const batch = create({ action: 'approve-feedback', targets, context, onProgress() {},
    read: async t => ({ detail: t.id === 'evaluation-2' ? withdrawn : ok }),
    send: async (path, request) => { posts.push(path); return receipt(request.body, 'approved'); } });
  await batch.run();
  assert.deepEqual(posts.map(path => path.split('?')[0]), ['/submission-evaluations/evaluation-1/commands/approve-feedback']);
  assert.deepEqual(clone(batch.snapshot().results.map(r => [r.status, r.reason])), [['succeeded', '피드백 승인 완료'], ['skipped', '점수 미승인']]);
}
// Permission loss stops the batch instead of being recorded as a per-student skip.
{
  const d = detail({ feedback: revision('teacher_draft') });
  const batch = create({ action: 'approve-feedback', targets: [target(d)], context, onProgress() {},
    read: async () => ({ detail: d }), send: async () => { const error = new Error('denied'); error.status = 403; throw error; } });
  await assert.rejects(batch.run(), error => error.status === 403);
  assert.equal(batch.snapshot().results.length, 0);
}
// Score approval does not touch feedback; release does not approve feedback.
{
  const posts = [];
  const d = detail({ reviewed: false });
  const batch = create({ action: 'score', targets: [{ id: 'evaluation-1', assignmentId: 'assignment-1', revisionId: 'revision-1', body: command('score', d, 'score-x') }],
    context, onProgress() {}, read: async () => ({ detail: d }),
    send: async (path, request) => { posts.push(path); return { data: { evaluation: { id: 'evaluation-1' },
      result: { id: request.body.expected.expected_result_id, hash: request.body.expected.expected_result_hash },
      review: { id: 'new', decision: request.body.payload.decision }, official_review: { id: 'new' } } }; } });
  await batch.run();
  assert.deepEqual(posts.map(path => path.split('?')[0]), ['/submission-evaluations/evaluation-1/commands/review']);
}

// Report sheet: approved content, legacy approved feedback, and status footer.
{
  const model = reportSheetModel(detail({ feedback: revision('approved') }));
  assert.equal(model.score, '16 / 20');
  assert.deepEqual(clone(model.rows), [{ label: '근거 설명', level: '보통', points: '16 / 20' }]);
  assert.deepEqual(clone(model.feedback), ['근거 설명: 반대 사례도 검토하기']);
  assert.deepEqual(clone(model.strengths), ['근거 설명: 자료를 정확히 인용함.']);
  assert.deepEqual(clone(model.nextSteps), ['자료 출처를 함께 적기']);
  assert.equal(model.overall, '근거를 연결해 설명함.');
  assert.equal(model.status, '점수 승인 · 피드백 승인 · 미공개');
  const released = detail({ feedback: revision('approved') }); released.evaluation.release = { state: 'released' };
  assert.equal(reportSheetModel(released).status, '점수 승인 · 피드백 승인 · 공개됨');
  const suggested = reportSheetModel(detail({ reviewed: false }));
  assert.equal(suggested.score, '16 / 20 (제안)');
  assert.equal(suggested.status, '점수 미승인 · 피드백 없음 · 미공개');
  assert.equal(suggested.overall, '');
  assert.equal(reportSheetModel(detail({ feedback: revision('ai_draft') })).status, '점수 승인 · 피드백 AI 초안 · 미공개');
}
console.log('PASS D-016 bulk score/feedback approval separation, AI draft save-then-approve replay, skips, permission stop and report sheet model.');
