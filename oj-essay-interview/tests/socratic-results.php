<?php
declare(strict_types=1);

// Real Store/Grading/REST and SQLite; only identity/group/provider boundaries are local fixtures.
const OJEI_STORE_FIXTURE_ONLY = true;
require __DIR__ . '/store.php';
require_once dirname(__DIR__) . '/src/SocraticAI.php';
require_once dirname(__DIR__) . '/src/Rest.php';
require_once dirname(__DIR__) . '/src/WorkflowSource.php';
require_once dirname(__DIR__) . '/src/LearningWorkspace.php';

use OJ\EssayInterview\{Store, Grading, Rest, InterviewAI, WorkflowSource, WorkflowPublication, StudentNotes, DeploymentReport, LearningWorkspace};

if (!function_exists('get_userdata')) {
    function get_userdata(int $id): object { return (object) ['display_name' => '학생 ' . $id]; }
}
if (!class_exists('WP_REST_Request')) {
    final class WP_REST_Request {
        public function __construct(private array $url, private array $body = []) {}
        public function get_url_params(): array { return $this->url; }
        public function get_json_params(): array { return $this->body; }
        public function get_param(string $key): mixed { return null; }
    }
}

$actor = 6; $admin = false; $workflowLearner = true;
$providerMode = 'pending'; $questionNumber = 0;
InterviewAI::$asker = static function (string $mode, array $input) use (&$providerMode, &$questionNumber): array {
    if ($providerMode === 'failure' && in_array($mode, ['socratic_observe', 'socratic_verify'], true)) {
        throw new RuntimeException('fixture provider unavailable');
    }
    if ($mode === 'socratic_question') {
        ++$questionNumber;
        $question = $questionNumber % 2 ? '이 상황에서 어떤 점을 살펴보면 좋을까요?' : '그렇게 판단한 까닭을 한 가지 말해 줄 수 있나요?';
        return ['criterion' => $input['eligibleCriteria'][0], 'question' => $question, 'purpose' => 'diagnose', 'gap' => '학생의 판단 근거'];
    }
    if ($mode === 'socratic_question_review') { return ['safe' => true, 'grounded' => true, 'neutral' => true]; }
    if (in_array($mode, ['socratic_observe', 'socratic_verify'], true)) {
        $answers = array_values(array_filter($input['transcript'], static fn(array $message): bool => $message['role'] === 'student'));
        $last = end($answers); $items = [];
        foreach ($input['criteria'] as $index => $criterion) {
            $scored = in_array($providerMode, ['scored', 'conflict'], true);
            $score = $scored ? ($index === 0 ? 0 : 8) : null;
            if ($providerMode === 'conflict' && $mode === 'socratic_verify') { $score = 10; }
            $items[] = ['criterion' => $index + 1, 'state' => $scored ? 'scored' : 'unobserved',
                'score' => $score, 'origin' => $scored ? 'student' : 'absent', 'settled' => $scored,
                'evidence' => $scored ? [['answer' => $last['answer'], 'segment' => $last['segments'][0]['segment']]] : [],
                'boundaryEvidence' => $scored ? [['answer' => $last['answer'], 'segment' => $last['segments'][0]['segment']]] : [], 'reason' => $scored ? '등록된 수행 기준과 실제 답변을 대조했다.' : '충분한 학생 수행을 아직 확인하지 못했다.',
                'gap' => $scored ? '' : '추가 근거 확인'];
        }
        return ['items' => $items];
    }
    throw new RuntimeException('unexpected fixture task ' . $mode);
};

function socraticAssignment(array $students = [6], int $criteriaCount = 2, int $duration = 0): int
{
    global $wpdb, $rubric;
    $criteria = [];
    for ($i = 1; $i <= $criteriaCount; ++$i) {
        $criterion = $rubric[0]; $criterion['label'] = '판단 근거 ' . $i;
        $criterion['standardCodes'] = ['9정05-01'];
        foreach ($criterion['levels'] as &$level) { $level['achievementLevel'] = '등록 수행 ' . $level['score']; }
        unset($level); $criteria[] = $criterion;
    }
    $id = deployed(1, '실제 상황 판단', $criteria, 0, $students, ['durationMinutes' => $duration]);
    $row = $wpdb->get_row("SELECT * FROM wp_oj_essay_assignments WHERE id = {$id}", ARRAY_A);
    $policy = Store::policy($row); $policy['dialoguePolicy'] = ['kind' => 'socratic', 'version' => 1];
    $policy['standards'] = [['code' => '9정05-01', 'text' => '상황의 판단 근거를 설명한다.']];
    $plan = ['kind' => 'socratic', 'version' => 1, 'criteria' => []];
    foreach ($criteria as $index => $criterion) {
        $plan['criteria'][] = ['evidence' => '비공개 판단 조건 ' . ($index + 1), 'publicContext' => '학생용 상황 ' . ($index + 1) . ': 두 선택의 차이를 생각해 보세요.'];
    }
    $wpdb->update('wp_oj_essay_assignments', ['mode' => 'socratic', 'question_limit' => 0,
        'rubric' => wp_json_encode($policy), 'blueprint' => wp_json_encode($plan),
        'settings' => wp_json_encode(['engine' => 3, 'publishImmediately' => true])], ['id' => $id]);
    return $id;
}
function startSocratic(int $id, int $student = 6): array
{
    global $actor, $questionNumber; $actor = $student; $questionNumber = 0;
    return Store::advance($id, $student, 0, null, 1);
}
function privateProposal(int $id, int $student = 6): array
{
    return json_decode(Store::row($id, $student)['grade'] ?? 'null', true) ?? [];
}
function expireSocratic(int $id, int $student = 6): void
{
    global $wpdb;
    $wpdb->update('wp_oj_essay_sessions', ['started_at' => '2020-01-01 00:00:00', 'deadline_at' => '2020-01-01 00:01:00',
        'last_question_at' => '2020-01-01 00:00:10'], ['assignment_id' => $id, 'student_id' => $student]);
}

if (defined('OJEI_SOCRATIC_RESULTS_FIXTURE_ONLY')) { return; }

$id = socraticAssignment(); $initial = Store::session($id, 6);
check($initial['mode'] === 'socratic' && $initial['limit'] === null && $initial['dialoguePolicy']['version'] === 1,
    'Student session exposes explicit Socratic discriminator and null limit, never zero questions');
$list = Store::studentListing(6);
check($list[0]['mode'] === 'socratic' && $list[0]['limit'] === null, 'Student assignment listing also preserves unlimited null DTO');
$first = startSocratic($id);
check(!is_wp_error($first) && $first['status'] === 'active' && $first['turn'] === 1 && $first['canStop'], 'DB limit zero does not end or suppress the first dynamic question');
check(isset($first['readings']['materials']['socratic-c1']) && !isset($first['readings']['materials']['socratic-c2'])
    && !str_contains(wp_json_encode($first), '비공개 판단 조건'), 'Only the actually issued criterion public context reaches the student');
$stopped = Rest::stop(new WP_REST_Request(['id' => $id], ['attempt' => 1, 'turn' => 1]));
$proposal = privateProposal($id);
check($stopped['status'] === 'graded' && $stopped['closedReason'] === 'student_stop' && $proposal['total'] === null
    && $proposal['items'][0]['score'] === null && $proposal['baseScoreCount'] === 0, 'Explicit stop without an answer preserves unobserved null, not a default zero');
$raw = Store::row($id, 6);
check($raw['teacher_grade'] === null && $raw['published_grade'] === null && $stopped['grade'] === null, 'Immediate-publication setting cannot approve or publish a Socratic AI proposal');
check(Rest::stop(new WP_REST_Request(['id' => $id], ['attempt' => 1, 'turn' => 1]))['status'] === 'graded', 'Repeated stop is idempotent for the same attempt and turn');
check(Rest::stop(new WP_REST_Request(['id' => $id], ['attempt' => 2, 'turn' => 1]))->data['status'] === 409, 'Stop refuses a stale/different attempt');

$answerId = socraticAssignment([7]); startSocratic($answerId, 7);
$answer = "학생의 최종 답변\n원문을 보존합니다.";
$stopped = Rest::stop(new WP_REST_Request(['id' => $answerId], ['attempt' => 1, 'turn' => 1, 'answer' => $answer]));
check($stopped['status'] === 'graded' && end($stopped['messages'])['text'] === $answer && privateProposal($answerId, 7)['total'] === null,
    'Confirmed optional final answer is persisted verbatim exactly once before a null unfinished judgement');
$before = Store::row($answerId, 7)['transcript'];
Rest::stop(new WP_REST_Request(['id' => $answerId], ['attempt' => 1, 'turn' => 1, 'answer' => $answer]));
check(Store::row($answerId, 7)['transcript'] === $before
    && Rest::stop(new WP_REST_Request(['id' => $answerId], ['attempt' => 1, 'turn' => 1, 'answer' => '다른 답변']))->data['status'] === 409,
    'Stop retries neither duplicate nor replace an already accepted answer');

$timed = socraticAssignment([6], 2, 1); startSocratic($timed); expireSocratic($timed);
check(Store::finalize($timed, 6) === 'graded', 'Time finalization uses the real persisted deadline');
$base = privateProposal($timed);
check($base['total'] === 0 && $base['baseScoreCount'] === 2 && $base['items'][0]['assessmentState'] === 'base_score'
    && $base['items'][0]['baseScoreApplied'] && !$base['items'][0]['observed'] && $base['items'][0]['holdForReview'],
    'Time-unobserved zero is explicitly a base mark with a review hold, not observed achievement');
check(Store::row($timed, 6)['teacher_grade'] === null && Store::row($timed, 6)['published_grade'] === null,
    'Numeric time-base totals remain private unconfirmed proposals');

$providerMode = 'scored'; $partialTime = socraticAssignment([6], 2, 1); startSocratic($partialTime);
$next = Store::advance($partialTime, 6, 1, '실제 첫 판단 근거를 말합니다.', 1);
check(!is_wp_error($next), 'Continue actual Socratic engine without provider failure');
check($next['status'] === 'active' && $next['turn'] === 2 && isset($next['readings']['materials']['socratic-c2']),
    'A new criterion is explored without using a fixed question cap');
expireSocratic($partialTime); Store::finalize($partialTime, 6); $partialBase = privateProposal($partialTime);
check($partialBase['items'][0]['score'] === 0 && $partialBase['items'][0]['assessmentState'] === 'scored'
    && empty($partialBase['items'][0]['baseScoreApplied']) && $partialBase['items'][1]['baseScoreApplied'],
    'Observed justified zero is preserved while only the time-unobserved criterion gets a base mark');
$ledger = json_decode(Store::row($partialTime, 6)['ledger'], true);
check($ledger['criteria']['c2']['score'] === null && $partialBase['items'][1]['score'] === 0, 'Result base marks never overwrite actual null evidence in the engine ledger');

$rawConflict = ['items' => [['score' => null, 'assessmentState' => 'insufficient', 'evidenceStatus' => 'conflicted', 'observed' => false]]];
$criterion = Store::policy(Store::row($id, 6))['criteria'];
$clockConflict = Grading::socraticProposal($rawConflict, [$criterion[0]], 'time_limit');
$stopConflict = Grading::socraticProposal($rawConflict, [$criterion[0]], 'student_stop');
check($clockConflict['items'][0]['baseScoreApplied'] && $clockConflict['items'][0]['originalEvidenceStatus'] === 'conflicted'
    && $clockConflict['items'][0]['holdForReview'] && $stopConflict['total'] === null, 'Time-conflict base provenance and non-time conflicted null remain distinct');

$actor = 1; $admin = true; $target = (int) Store::row($id, 6)['target_id'];
$draft = Grading::save($id, 1, 6, [['score' => null], ['score' => 0]], $target);
check(!is_wp_error($draft) && $draft['grade']['total'] === null && !$draft['grade']['complete'] && !$draft['grade']['feedbackApproved'], 'Teacher partial rubric saves preserve null and cannot silently approve a total or feedback');
$monitor = Grading::progress($id, 1)['students'][0];
check(!$monitor['scoreApproved'] && !$monitor['scoreConfirmed'] && $monitor['pendingCriteria'] === 1, 'Roster DTO never labels a partially saved teacher rubric as approved');
check(Grading::publish($id, 1, [6], $target)['published'] === 0, 'Native publication refuses an unfinished teacher total');
$ctx = WorkflowPublication::context($id, $target, 6); $source = WorkflowSource::load(1, $ctx, 'read');
check($source['confirmedGrade'] === null, 'Shared feedback/note/report source cannot treat a partial teacher grade as confirmed');
$csv = Grading::scores($id, 1, false)['content']; $csvRows = array_map('str_getcsv', explode("\r\n", trim($csv)));
check($csvRows[1][5] === '' && $csvRows[1][6] === '' && str_contains($csvRows[1][4], '판정 유보'), 'CSV retains unfinished totals as empty with pending state, never numeric zero');
$method = new ReflectionMethod(LearningWorkspace::class, 'evidence');
$evidence = $method->invoke(null, Store::row($id, 6), true, null, false);
check(!array_key_exists('score', $evidence) && $evidence['assessment_state'] === 'pending', 'Integrated assessment projection does not float-cast an unfinished total to zero');
check(is_wp_error(Grading::save($id, 1, 6, [['score' => '0'], ['score' => 0]], $target)), 'Manual score validation still rejects string zero and unregistered values');
$saved = Grading::save($id, 1, 6, [['score' => 0, 'reason' => '교사가 확인한 수행'], ['score' => 0]], $target, null, false);
check($saved['grade']['total'] === 0 && $saved['grade']['complete'] && WorkflowSource::load(1, $ctx, 'read')['confirmedGrade']['grade']['total'] === 0,
    'Explicit complete teacher rubric can confirm a genuine total zero');

$providerMode = 'scored'; $bulkId = socraticAssignment([6], 1); $actor = 6; startSocratic($bulkId);
$finished = Store::advance($bulkId, 6, 1, '직접 확인할 수 있는 판단 근거입니다.', 1);
$actor = 1; $admin = true; $bulk = Grading::confirm($bulkId, 1, [6]);
check($finished['status'] === 'graded' && $bulk['confirmed'] === 1 && json_decode(Store::row($bulkId, 6)['teacher_grade'], true)['by'] === 'teacher',
    'Verified complete no-hold proposal remains eligible for explicit teacher bulk confirmation');
$blocked = Grading::confirm($timed, 1, [6]);
check($blocked['confirmed'] === 0 && $blocked['results'][0]['result'] === 'skipped', 'Base-score review holds stay excluded with individual reasons in bulk confirmation');


// Full native DTO/report boundaries retain the difference between unconfirmed null and an approved zero.
$actor = 1; $admin = true;
$answerTarget = (int) Store::row($answerId, 7)['target_id'];
Grading::save($answerId, 1, 7, [['score' => null], ['score' => 0]], $answerTarget, null, false);
$sheets = Grading::sheets($answerId, 1, $answerTarget, [7]);
check($sheets['sheets'][0]['total'] === null && $sheets['sheets'][0]['items'][0]['score'] === null
    && !$sheets['sheets'][0]['scoreApproved'], 'PDF/report-sheet DTO keeps unfinished score null and unapproved');
$report = DeploymentReport::activity($answerId, 1, $answerTarget, true);
check($report['students'][0]['total'] === null && str_contains($report['students'][0]['state'], '미확정'),
    'Native deployment report does not count a partial teacher rubric as confirmed');
$analysis = Grading::analysis($answerId, 1);
check($analysis['students']['confirmed'] === 0 && $analysis['criteria'][0]['average'] === null,
    'Group averages and confirmed counts exclude unfinished teacher totals');
$feedback = Grading::saveFeedback($answerId, 1, 7, $answerTarget, ['feedback' => '교사 문구 초안'], null, true);
check(is_wp_error($feedback) && $feedback->data['status'] === 409, 'Independent feedback cannot be approved from an unfinished native grade');

// Returned score-only publications omit every new item-level proof field as well as original detail fields.
$approved = json_decode(Store::row($bulkId, 6)['teacher_grade'], true);
$approved['publish'] = ['scores' => 'total', 'feedback' => false, 'notes' => false];
$studentPublic = Grading::studentGrade($approved);
check(!isset($studentPublic['items'][0]['score']) && !isset($studentPublic['items'][0]['evidenceQuotes'])
    && !isset($studentPublic['items'][0]['boundaryEvidence']) && !isset($studentPublic['items'][0]['assessmentState']),
    'Total-only native publication never leaks new rubric evidence/provenance detail');

// Complete native bulk approval -> publication -> student raw JSON must enforce the chosen public scope.
$actor = 1; $admin = true; $bulkTarget = (int) Store::row($bulkId, 6)['target_id'];
Grading::saveFeedback($bulkId, 1, 6, $bulkTarget, ['feedback' => '승인된 공개 피드백'], null, true);
$published = Grading::publish($bulkId, 1, [6], $bulkTarget, ['scores' => 'total', 'feedback' => true, 'notes' => false]);
$actor = 6; $admin = false; $wire = Store::session($bulkId, 6); $wireGrade = $wire['grade'];
check($published['published'] === 1 && $wireGrade['total'] === 0 && $wireGrade['summary']['feedback'] === '승인된 공개 피드백',
    'Actual SQL bulk-confirm publication preserves total zero and explicitly approved public feedback');
$privateKeys = ['score', 'max', 'evidence', 'reason', 'evidenceQuotes', 'boundaryEvidence', 'assessmentState',
    'evidenceStatus', 'achievementLevel', 'standardCodes', 'originalAssessmentState', 'originalEvidenceStatus', 'teacherReview', 'teacherReviewed', 'holdForReview'];
check(!array_intersect($privateKeys, array_keys($wireGrade['items'][0]))
    && !isset($wireGrade['requiresTeacherReview']) && !isset($wireGrade['judgementVersion']),
    'Actual raw student session JSON excludes every private/new per-criterion field in total-only scope');

// A pending provider request cannot be stolen, and a failed provider is not replaced with a synthetic score.
$providerMode = 'pending'; $busyId = socraticAssignment([6]); startSocratic($busyId);
$wpdb->update('wp_oj_essay_sessions', ['status' => 'processing', 'lease_token' => 'owner-live',
    'lease_until' => gmdate('Y-m-d H:i:s', time() + 600)], ['assignment_id' => $busyId, 'student_id' => 6]);
$busyBefore = Store::row($busyId, 6);
$busy = Rest::stop(new WP_REST_Request(['id' => $busyId], ['attempt' => 1, 'turn' => 1, 'answer' => '동시 입력']));
check(is_wp_error($busy) && $busy->data['status'] === 409 && Store::row($busyId, 6)['transcript'] === $busyBefore['transcript']
    && Store::row($busyId, 6)['lease_token'] === 'owner-live', 'Stop refuses a live lease without replacing its answer or owner');
$failureId = socraticAssignment([6]); startSocratic($failureId); $providerMode = 'failure';
$failed = Rest::stop(new WP_REST_Request(['id' => $failureId], ['attempt' => 1, 'turn' => 1, 'answer' => '실패해도 보존할 최종 답변']));
$failureRow = Store::row($failureId, 6);
check(is_wp_error($failed) && $failed->data['status'] === 503 && $failureRow['grade'] === null
    && $failureRow['teacher_grade'] === null && $failureRow['published_grade'] === null,
    'Provider failure preserves accepted answer/pending state and creates no artificial null or base grade');
$providerMode = 'pending';
$retried = Rest::stop(new WP_REST_Request(['id' => $failureId], ['attempt' => 1, 'turn' => 1, 'answer' => '실패해도 보존할 최종 답변']));
check($retried['status'] === 'graded' && count(array_filter($retried['messages'], static fn(array $m): bool => $m['role'] === 'student')) === 1,
    'Uncertain stop retry uses the original accepted answer exactly once');

// A current turn above the legacy maximum reaches the same real service, without a hidden fixed-count finish.
$longId = socraticAssignment([6], 1); startSocratic($longId); $transcript = [];
for ($i = 1; $i <= 33; ++$i) {
    $transcript[] = ['role' => 'assistant', 'text' => '이전에 발급한 문항 ' . $i . '?'];
    if ($i < 33) { $transcript[] = ['role' => 'student', 'text' => '보존된 응답 ' . $i]; }
}
$wpdb->update('wp_oj_essay_sessions', ['turn' => 33, 'transcript' => wp_json_encode($transcript)], ['assignment_id' => $longId, 'student_id' => 6]);
$long = Rest::advance(new WP_REST_Request(['id' => $longId], ['attempt' => 1, 'turn' => 33, 'answer' => '현재도 추가 확인이 필요한 답변입니다.']));
check(!is_wp_error($long) && $long['status'] === 'active' && $long['turn'] === 34 && $long['limit'] === null,
    'Real REST/Store accepts current turn33 and issues34 rather than ending at32 or DBzero');
$wrongMode = socraticAssignment([6]);
$wpdb->update('wp_oj_essay_assignments', ['settings' => '{"engine":2}'], ['id' => $wrongMode]);
check(Store::advance($wrongMode, 6, 0, null, 1)->data['status'] === 409, 'Missing engine3 discriminator fails closed instead of invoking a legacy engine');

// The real common service uses only the teacher-confirmed grade for independent outputs/publication/PDF snapshots.
require_once __DIR__ . '/support/WorkflowJourney.php';
$actor = 1; $admin = true;
$journeyId = $partialTime; $journeyTarget = (int) Store::row($journeyId, 6)['target_id'];
$wpdb->update('wp_oj_essay_targets', ['closes_at' => '2020-01-01 00:01:00'], ['id' => $journeyTarget]);
Grading::save($journeyId, 1, 6, [['score' => 0, 'reason' => '실제 발언을 교사가 확인함'],
    ['score' => 0, 'reason' => '시간 종료 기본점수임을 교사가 검토함']], $journeyTarget, null, false);
$baseContext = WorkflowPublication::context($journeyId, $journeyTarget, 6);
$baseSource = WorkflowSource::load(1, $baseContext, 'output.generate');
check($baseSource['aiEvidence']['confirmedAssessment']['items'][1]['baseScoreApplied'] === true
    && $baseSource['aiEvidence']['confirmedAssessment']['items'][1]['achievementLevel'] === null
    && str_contains($baseSource['aiEvidence']['assessmentInterpretation'], '성취가 낮다고 확인한 점수가 아닙니다')
    && $baseSource['aiEvidence']['conversation'][1]['text'] === '실제 첫 판단 근거를 말합니다.',
    'Real AI document source separates teacher-approved time base marks from actual student evidence and achievement');
$nativeNote = StudentNotes::state(Store::row($journeyId, 6), ['closes_at' => '2020-01-01 00:01:00'], StudentNotes::options([]));
check($nativeNote['marks'][1]['baseScoreApplied'] && str_contains($nativeNote['draft'], '성취 확인 아님'),
    'Native note draft explicitly labels a time base mark instead of inventing low achievement');
$analysis = Grading::analysis($journeyId, 1);
check($analysis['criterionEvidence'][1]['confirmedBase'] === 1 && $analysis['criterionEvidence'][1]['confirmedObserved'] === 0,
    'Class analysis keeps confirmed base marks separate from observed achievement counts');
$journey = essayWorkflowJourney(WorkflowPublication::context($journeyId, $journeyTarget, 6), 1, 6,
    static function(int $user): void { $GLOBALS['actor'] = $user; $GLOBALS['admin'] = $user === 1; },
    [WorkflowSource::class, 'load'], 'check');
check(isset($journey['gateway']), 'Teacher-reviewed Socratic base grade completes actual individual/bulk document approval/publication/PDF snapshot journey');

// Explicit stop during the final-answer grace period closes now even when no unsent answer was selected.
$providerMode = 'pending'; $graceId = socraticAssignment([6], 2, 1); startSocratic($graceId);
$cutoff = time() - 5;
$wpdb->update('wp_oj_essay_sessions', ['started_at' => gmdate('Y-m-d H:i:s', $cutoff - 60),
    'deadline_at' => gmdate('Y-m-d H:i:s', $cutoff), 'last_question_at' => gmdate('Y-m-d H:i:s', $cutoff - 20)],
    ['assignment_id' => $graceId, 'student_id' => 6]);
$graceBefore = Store::row($graceId, 6);
check(Store::window($graceBefore) === 'grace', 'Explicit no-answer stop fixture is really inside the unexpired120second grace window');
$graceStopped = Rest::stop(new WP_REST_Request(['id' => $graceId], ['attempt' => 1, 'turn' => 1]));
$graceAfter = Store::row($graceId, 6); $graceGrade = json_decode($graceAfter['grade'], true);
check(!is_wp_error($graceStopped) && $graceStopped['status'] === 'graded' && $graceStopped['closedReason'] === 'time_limit'
    && $graceGrade['baseScoreCount'] === 2 && $graceGrade['total'] === 0
    && $graceAfter['transcript'] === $graceBefore['transcript'] && $graceAfter['last_question_at'] === $graceBefore['last_question_at'],
    'No-answer explicit stop finalizes immediately in grace with time bases and unchanged unsubmitted text/question timestamp');

echo "Socratic result/stop/SQL/REST/projection regression passed.\n";
