import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

// D-017: "특기사항도 공개" is an opt-in on result release; the printed sheet adds a "특기사항" section;
// the student result view shows the note only when that release included it.
const window = {};
vm.runInNewContext(await readFile('resources/js/submission-evaluation-review-workbench.js', 'utf8'), {
  window, document: { querySelector: () => null }, URLSearchParams, Intl,
});
const { releaseResultCommand, workflowBulkCommand, workflowBulkReason, reportSheetModel } = window.OJAISubmissionEvaluationReviewWorkbench;
const clone = value => JSON.parse(JSON.stringify(value));
const hash = 'a'.repeat(64);
const context = { type: 'group', id: 'group:10', revision: 'membership-4' };

function detail({ released = false, includedNote = false } = {}) {
  return {
    evaluation: { id: 'evaluation-1', state: 'reviewed', assignment: { id: 'assignment-1' }, context,
      submission: { is_source_current: true, state: 'submitted', source_revision_id: 'revision-1' },
      review: { official_scope: 'this_evaluation', official_id: 'official-1' },
      release: released ? { state: 'released', current_id: 'release-1', current_hash: hash, count: 1 } : {} },
    selected_result: { id: 'result-1', maximum_score: '20', items: [{ binding_key: hash, candidate_points: '16', maximum_points: '20', position: 0, levels: [] }] },
    source: { bindings: [{ binding_key: hash, label: '근거 설명' }] },
    review_precondition: { expected_result_id: 'result-1', expected_result_hash: hash,
      expected_official_review_id: 'official-1', expected_official_review_hash: hash, expected_review_no: 1 },
    reviews: [{ id: 'official-1', result_id: 'result-1', review_no: 1, decision: 'accepted', official_score: '16', is_official: true,
      score_decisions: { value: { items: [{ binding_key: hash, official_points: '16.0000', source: 'ai_accepted' }] } } }],
    feedback: [], runs: [],
    releases: released ? [{ id: 'release-1', is_current: true, student_projection: { value: includedNote ? { special_note: { text: '관찰함.', visibility: 'shown' } } : {} } }] : [],
  };
}
function note(state, review = 'official-1') {
  const revision = { id: `note-${state}`, revision_no: 1, state, include_in_reports: false, content_hash: hash,
    content: { summary: { text: '자료 두 개를 비교하여 근거를 설명함.', evidence_keys: ['E1'] }, strengths: [], support_suggestions: [], evidence: [], safety_flags: [] },
    source: { official_review_id: review, official_review_hash: hash } };
  return { note: { id: 'note-root-1', evaluation: { id: 'evaluation-1' } }, revisions: [revision],
    precondition: { latest_revision_id: revision.id, latest_revision_hash: hash, latest_revision_no: 1, latest_state: state, include_in_reports: false } };
}

// Default: no special-note keys at all, so existing releases and digests are unchanged.
const plain = releaseResultCommand('release-1', detail(), 'total_and_criteria', 'hidden');
assert.equal('special_note_visibility' in plain.payload, false);
assert.equal('expected_student_note_revision_id' in plain.expected, false);
const withNote = releaseResultCommand('release-2', detail(), 'total_and_criteria', 'hidden', null, null, 'note-approved');
assert.equal(withNote.payload.special_note_visibility, 'shown');
assert.equal(withNote.expected.expected_student_note_revision_id, 'note-approved');

// Bulk: the note is attached only for an approved note written for the current score.
const options = { scoreVisibility: 'total_and_criteria', feedbackVisibility: 'hidden', specialNote: true };
assert.equal(workflowBulkReason('release', detail(), false, options, note('approved')), '');
assert.equal(workflowBulkCommand('release', detail(), 'bulk-1', options, note('approved')).expected.expected_student_note_revision_id, 'note-approved');
for (const [label, n] of [['draft', note('teacher_draft')], ['stale', note('approved', 'old-review')], ['missing', null]]) {
  const body = workflowBulkCommand('release', detail(), 'bulk-2', options, n);
  assert.equal('special_note_visibility' in body.payload, false, `A ${label} note is never released.`);
}
const off = workflowBulkCommand('release', detail(), 'bulk-3', { ...options, specialNote: false }, note('approved'));
assert.equal('special_note_visibility' in off.payload, false, 'The checkbox is off by default and then nothing is attached.');

// Report sheet: a sixth "특기사항" section with approval and inclusion status in the foot.
assert.equal(reportSheetModel(detail()).specialNote, null, 'Without note access the sheet keeps the five standard sections.');
assert.doesNotMatch(reportSheetModel(detail()).status, /특기사항/);
const draftSheet = reportSheetModel(detail(), note('teacher_draft'));
assert.equal(draftSheet.specialNote, '자료 두 개를 비교하여 근거를 설명함.', 'The teacher copy includes unapproved content.');
assert.match(draftSheet.status, /특기사항 미승인$/);
assert.equal(reportSheetModel(detail(), null).specialNote, '');
assert.match(reportSheetModel(detail(), null).status, /특기사항 없음$/);
assert.match(reportSheetModel(detail({ released: true, includedNote: true }), note('approved')).status, /공개됨 · 특기사항 승인 · 특기사항 공개 포함$/);
assert.match(reportSheetModel(detail({ released: true }), note('approved')).status, /특기사항 승인 · 특기사항 공개 미포함$/);
assert.ok(clone(draftSheet.rows).length === 1);

// Student "내 결과": the special note renders under the standard title only when the release included it.
const studentSource = await readFile('resources/js/student-results.js', 'utf8');
assert.match(studentSource, /'특기사항'/);
assert.doesNotMatch(studentSource, /선생님 관찰 기록/);
assert.match(studentSource, /projection\.special_note\?\.visibility === 'shown'/);
console.log('PASS D-017 special-note release opt-in (approved/current only, off by default), report sheet section/status and student view gate.');
