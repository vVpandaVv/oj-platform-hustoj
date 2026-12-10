<?php
declare(strict_types=1);

use OJ\EssayInterview\{Authoring, Core\Plugin, Deployment, DeploymentReport as Report, Grading, Roster, Store, StudentNotes as Notes};

const OJEI_NOTE_FIXTURE_ONLY = true;
require __DIR__ . '/report.php';
function user_can(int $user, string $cap): bool {
    return $GLOBALS['workerAllowed'] && $user === 1 && $cap === 'oj_addon_oj_essay_interview_teach';
}
$workerAllowed = true;
(new ReflectionProperty(Plugin::class, 'databaseReady'))->setValue(null, true);
$read = static fn (int $s = 2) => Notes::record($id, 1, $target, $s, null);
$write = static fn ($state, $action, array $fields = []) => Notes::record($id, 1, $target, 2,
    ['revision' => $state['revision'], 'key' => $state['key'], 'action' => $action] + $fields);
$worker = static fn () => Notes::worker($id, 1, $target, 0, 0, 0);
$bulk = static fn (array $items, int $teacher = 1, ?int $t = null) => Notes::approveMany($id, $teacher, $t ?? $target, $items);
$item = static fn (array $state, int $s = 2) => ['student' => $s, 'revision' => $state['revision'], 'key' => $state['key']];
$opts = Notes::settings($id, 1, null)['options'];
check(!$read()['eligible'] && !$read()['draft'] && is_wp_error($write($read(), 'approve')), 'open deployment has no individual draft');
$set = ['revision' => 0, 'options' => array_replace($opts, ['first' => false, 'direction' => 'sequence'])];
check(Notes::settings($id, 1, $set)['revision'] === 1 && Notes::settings($id, 1, $set)->data['status'] === 409
    && Notes::settings($id, 9, null)->data['status'] === 404, 'owner-scoped options and settings CAS');
Deployment::updateTarget($id, 1, $target, ['close' => true]);
check(end($scheduled)[1] === Notes::HOOK, 'closing deployment schedules actual note worker');
$scheduled = [];
Notes::scheduleExisting(0, 0);
check(count($scheduled) === 1 && $scheduled[0][1] === Notes::HOOK && $scheduled[0][2][2] === $target,
    'upgrade schedules the existing closed deployment without creating notes or exposing student data');
$workerAllowed = false;
$worker();
check($read()['revision'] === 0, 'revoked capability prevents background preparation');
$workerAllowed = true;
$worker(); $worker();
$prepared = $read();
check($prepared['revision'] === 1 && $prepared['text'] === $prepared['draft'] && !$prepared['approved']
    && !$prepared['included'] && count($prepared['proof']) === 1 && str_contains($prepared['text'], '같은 시간에 측정해요.')
    && str_contains($prepared['text'], '0/10점') && !str_contains($prepared['text'], '그늘에 온도계')
    && !str_contains($prepared['text'], '조건은 어떻게') && !str_contains(serialize($prepared), '비공개 원안'), 'closed worker is idempotent, selects only follow-up student work and confirmed zero');
$auto = $bulk([$item($prepared)]);
check($prepared['bulkSkip'] === '교사 저장 전 초안' && $auto['approved'] === 0 && $auto['results'][0]['result'] === 'skipped'
    && $auto['results'][0]['reason'] === '교사 저장 전 초안' && !$read()['approved'], 'bulk approval skips the unsaved automatic draft');
check(!$read(3)['eligible'] && !$read(5)['eligible'] && !$read(6)['eligible'] && !$read(3)['revision'], 'unconfirmed, active and absent students not prepared');
$wpdb->update('wp_oj_essay_sessions', ['transcript'=>wp_json_encode(array_slice(json_decode($record,true),0,2))], ['assignment_id'=>$id,'student_id'=>5]);
Grading::save($id,1,5,[['score'=>8]]);
$worker();
check($read(5)['blocked'] === '선택한 학생 답변 없음' && !$read(5)['revision'], 'even a confirmed grade cannot replace the missing selected source');
$set = ['revision' => 1, 'options' => array_replace($opts, ['onClose' => false, 'writeDraft' => false])];
Notes::settings($id, 1, $set);
check($read()['text'] === $prepared['text'] && $read()['options']['direction'] === 'sequence', 'new settings do not rewrite prepared notes');
check(is_wp_error($write($prepared, 'include')), 'cannot include unapproved note');
$edited = $write($prepared, 'save', ['text' => '개별 승인 문장', 'memo' => '']);
check(is_wp_error($write($prepared, 'save', ['text' => '오래된 탭', 'memo' => ''])), 'simultaneous edit preserved');
$approved = $write($edited, 'approve');
check($approved['approved'] && !$approved['included'] && !$approved['memo'], 'approval without observation memo never implies inclusion');
$fields = ['evidence' => '배포 기록', 'observation' => '', 'nextLesson' => ''];
Report::save($id, 1, $target, ['revision' => 0, 'fields' => $fields]);
$included = $write($approved, 'include');
check(!str_contains(Report::download($id, 1, $target)['content'], '개별 승인 문장'), 'unsaved appendix not in saved TXT');
$refs = array_column(Report::read($id, 1, $target)['includedNotes'], 'ref');
check(Report::save($id, 1, $target, ['revision' => 1, 'fields' => $fields, 'noteRefs' => $refs])['revision'] === 2
    && str_contains(Report::download($id, 1, $target)['content'], '개별 승인 문장'), 'explicit inclusion and report save add verified note');
check(!str_contains(serialize([studentRequest('session', $id,2), studentRequest('studentListing', 2), Grading::scores($id,1,true),
    Authoring::detail($id,1), Grading::progress($id,1,['student'=>2])]), '개별 승인 문장'), 'no private text in student, CSV, assignment or ordinary grading responses');
$original = Store::row($id,2)['transcript'];
$events = json_decode($original,true);
$events[1]['text'] = '다시 제출한 답';
$wpdb->update('wp_oj_essay_sessions', ['transcript'=>wp_json_encode($events)], ['assignment_id'=>$id,'student_id'=>2]);
check($read()['stale'] && !$read()['approved'] && !$read()['included'] && $read()['text'] === '개별 승인 문장'
    && is_wp_error($write($included, 'approve')) && !str_contains(Report::download($id,1,$target)['content'], '개별 승인 문장'), 'changed source preserves editable wording but removes it from saved export');
$review = $write($read(), 'save', ['text'=>'재검토한 문장','memo'=>'비공개 관찰']);
$inc = $write($write($review,'approve'),'include');
Grading::save($id,1,2,[['score'=>8]]);
check($read()['stale'] && !$read()['included'] && is_wp_error($write($inc,'include')), 'new human grade invalidates approval independent of timestamp');
Grading::save($id,1,3,[['score'=>8]]);
$worker();
check($read(3)['eligible'] && !$read(3)['revision'], 'on-close disabled: later confirmed student remains manual');
$set = ['revision'=>2, 'options'=>array_replace($opts,['writeDraft'=>false])];
Notes::settings($id,1,$set); $worker();
check($read(3)['revision'] === 1 && $read(3)['text'] === '' && !$read(3)['approved'], 'preparation without writing text is supported');
// 특기사항 일괄 승인: same locked checks as the individual approval, per-student results, other approvals untouched.
$skip = $bulk([$item($read()), $item($read(3), 3), $item($read(6), 6)]);
check(array_column($skip['results'], 'result') === ['skipped', 'skipped', 'skipped'] && $skip['approved'] === 0
    && array_column($skip['results'], 'reason') === ['재검토 필요(근거 바뀜)', '문장 비어 있음', $read(6)['blocked']], 'bulk skips stale, empty and ineligible notes with reasons');
$fresh = $write($read(), 'save', ['text' => '일괄 승인 문장', 'memo' => '']);
$grades = static fn () => $wpdb->get_results("SELECT student_id, status, grade, teacher_grade, published_grade, published_at, reviewed_at FROM wp_oj_essay_sessions ORDER BY id", ARRAY_A);
$before = $grades();
foreach ([[], array_fill(0, 101, $item($fresh)), [$item($fresh), $item($fresh)], [['student' => 2, 'revision' => 1, 'key' => 'x']], ['2']] as $bad) {
    check($bulk($bad)->data['status'] === 400, 'bulk payload is bounded and exact');
}
check($bulk([$item($fresh)], 9)->data['status'] === 404 && !$read()['approved'], 'another teacher cannot bulk approve');
$foreign = $bulk([$item($fresh)], 1, $second);
check(!is_wp_error($foreign) && $foreign['results'][0]['reason'] === '대상 아님' && !$read()['approved'], 'student outside the deployment is skipped');
$changed = $bulk([['student' => 2, 'revision' => $fresh['revision'], 'key' => str_repeat('0', 64)]]);
check($changed['results'][0]['result'] === 'failed' && !$read()['approved'], 'outdated evidence key is not approved');
$done = $bulk([$item($fresh)]);
check($done['approved'] === 1 && $done['results'][0]['result'] === 'done' && $read()['approved'] && !$read()['included']
    && $read()['text'] === '일괄 승인 문장' && $grades() === $before, 'bulk approval changes only the note, never score, feedback or publication');
check($bulk([$item($read())])['results'][0]['reason'] === '이미 승인됨' && $read()['bulkSkip'] === '이미 승인됨', 'already approved note is skipped');
// D-017: 특기사항 reaches the student only through 결과 공개 with 특기사항도 공개, and only when approved.
$noteRow = static fn () => array_values(array_filter(Grading::progress($id, 1, ['target' => $target])['students'], static fn ($s) => $s['studentId'] === 2))[0];
check(Grading::publish($id, 1, [2], $target, ['notes' => false])['results'][0]['note'] === false && !isset(studentRequest('session', $id, 2)['grade']['note'])
    && !$noteRow()['note']['published'] && $noteRow()['note']['state'] === 'approved', 'publishing without 특기사항도 공개 keeps the approved note private');
$withNote = Grading::publish($id, 1, [2], $target, ['notes' => true]);
check($withNote['results'][0]['note'] === true && studentRequest('session', $id, 2)['grade']['note'] === '일괄 승인 문장' && $noteRow()['note']['published']
    && !$noteRow()['note']['republish'], '특기사항도 공개 shows the approved note to the student');
$redrafted = $write($read(), 'save', ['text' => '고친 문장', 'memo' => '관찰 근거']);
check(studentRequest('session', $id, 2)['grade']['note'] === '일괄 승인 문장' && $noteRow()['note']['state'] === 'draft', 'editing after publication changes nothing until published again');
$reapproved = $write($redrafted, 'approve');
check($noteRow()['note']['republish'] && studentRequest('session', $id, 2)['grade']['note'] === '일괄 승인 문장', 'an approved change waits for 재공개');
Grading::publish($id, 1, [2], $target, ['notes' => true]);
check(studentRequest('session', $id, 2)['grade']['note'] === '고친 문장' && !$noteRow()['note']['republish'], 'republishing carries the newly approved note');
$write($reapproved, 'save', ['text' => '승인 전 문장', 'memo' => '']);
Grading::publish($id, 1, [2], $target, ['notes' => true]);
check(!isset(studentRequest('session', $id, 2)['grade']['note']), 'an unapproved note is never published');
$sheet = Grading::sheets($id, 1, $target, [2])['sheets'][0]['note'];
check($sheet['text'] === '승인 전 문장' && !$sheet['approved'] && !$sheet['published'], 'teacher sheet carries the note with its approval and publication state');
$legacyPublished = json_decode($wpdb->get_var("SELECT published_grade FROM wp_oj_essay_sessions WHERE assignment_id = {$id} AND student_id = 2 ORDER BY attempt DESC LIMIT 1"), true);
unset($legacyPublished['publish']);
$legacyPublished['note'] = ['text' => '예전 기록'];
$wpdb->update('wp_oj_essay_sessions', ['published_grade' => wp_json_encode($legacyPublished)], ['assignment_id' => $id, 'student_id' => 2]);
check(!isset(studentRequest('session', $id, 2)['grade']['note']), 'a publication without a recorded 특기사항 choice reads as notes not included');
check(Notes::record($id,9,$target,2,null)->data['status'] === 404 && Notes::record($id,1,$second,2,null)->data['status'] === 404,
    'cross-teacher, target and student identities cannot be combined');
Roster::$classes['group:g2'] = [3];
check($read()->data['status'] === 403 && $write($inc, 'exclude')->data['status'] === 403 && $bulk([$item($fresh)])->data['status'] === 403,
    'revoked roster denies read, write and bulk approval');
