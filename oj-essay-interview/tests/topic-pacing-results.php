<?php
declare(strict_types=1);

const OJEI_SOCRATIC_RESULTS_FIXTURE_ONLY = true;
require __DIR__ . '/socratic-results.php';

use OJ\EssayInterview\{Store, Rest, InterviewAI};

$topicProviderInputs = [];
$topicScoredCriteria = [];
$rejectReading = false;
$topicQuestions = ['이 상황에서 무엇을 먼저 살펴보면 좋을까요?', '그렇게 판단한 까닭은 무엇인가요?',
    '다른 선택과 어떤 점이 다르다고 생각하나요?', '선택을 바꾸면 어떤 점이 달라질까요?',
    '판단할 때 중요하게 본 부분은 무엇인가요?', '그 생각을 새 상황에 적용하면 어떨까요?',
    '서로 다르게 설명한 부분을 어떻게 연결할 수 있나요?', '그 생각을 확인할 방법을 하나 말해 줄 수 있나요?'];
InterviewAI::$asker = static function(string $mode, array $input) use (&$topicProviderInputs, &$questionNumber, &$topicScoredCriteria, &$rejectReading, $topicQuestions): array {
    $topicProviderInputs[] = ['mode' => $mode, 'input' => $input];
    if ($mode === 'socratic_question') {
        $question = $topicQuestions[$questionNumber++ % count($topicQuestions)];
        return ['criterion' => $input['eligibleCriteria'][0], 'question' => $question, 'purpose' => 'clarify', 'gap' => '학생의 추가 판단 근거'];
    }
    if ($mode === 'socratic_question_review') { return ['safe' => true, 'grounded' => true, 'neutral' => true]; }
    if (in_array($mode, ['socratic_observe', 'socratic_verify'], true)) {
        if ($rejectReading) { throw new \OJ\EssayInterview\InterviewFailure('grade.evidence'); }
        $answers = array_values(array_filter($input['transcript'], static fn(array $message): bool => $message['role'] === 'student'));
        $firstAnswer = $answers[0]; $items = [];
        foreach ($input['criteria'] as $index => $criterion) {
            $scored = isset($topicScoredCriteria[$index + 1]);
            $quotes = $scored ? [['answer' => $firstAnswer['answer'], 'segment' => $firstAnswer['segments'][0]['segment']]] : [];
            $items[] = ['criterion' => $index + 1, 'state' => $scored ? 'scored' : 'unobserved',
                'score' => $scored ? 0 : null, 'origin' => $scored ? 'student' : 'absent', 'settled' => $scored,
                'evidence' => $quotes, 'boundaryEvidence' => $quotes,
                'reason' => $scored ? '실제 발언을 등록 수준에 대조했다.' : '독립 수행을 아직 확인하지 못했다.',
                'gap' => $scored ? '' : '추가 판단 확인'];
        }
        return ['items' => $items];
    }
    throw new RuntimeException('Unexpected pacing fixture task ' . $mode);
};

function pacedAssignment(int $duration = 40, bool $marker = true): int
{
    global $wpdb;
    $id = socraticAssignment([6], 3, $duration);
    if ($marker) {
        $plan = json_decode($wpdb->get_var("SELECT blueprint FROM wp_oj_essay_assignments WHERE id={$id}"), true);
        $plan['pacing'] = ['kind' => 'topic_time', 'version' => 1, 'reviewPercent' => 10];
        $wpdb->update('wp_oj_essay_assignments', ['blueprint' => wp_json_encode($plan)], ['id' => $id]);
    }
    return $id;
}
/** Simulate a legitimately issued, earlier session by moving every persisted time anchor together. */
function elapsedPacedFixture(int $id, int $seconds): void
{
    global $wpdb;
    $row = Store::row($id, 6);
    $changes = [];
    foreach (['started_at', 'deadline_at', 'last_question_at'] as $key) {
        if (!empty($row[$key])) { $changes[$key] = gmdate('Y-m-d H:i:s', strtotime($row[$key] . ' UTC') - $seconds); }
    }
    $ledger = json_decode($row['ledger'], true);
    if (isset($ledger['pacing'])) {
        foreach (['startsAt', 'deadlineAt', 'lastServerNow', 'topicStartedAt', 'topicEndsAt'] as $key) {
            if (is_int($ledger['pacing'][$key] ?? null)) { $ledger['pacing'][$key] -= $seconds; }
        }
    }
    $messages = json_decode($row['transcript'], true);
    foreach ($messages as &$message) {
        if (isset($message['at'])) { $message['at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($message['at']) - $seconds); }
    }
    unset($message);
    $changes += ['ledger' => wp_json_encode($ledger), 'transcript' => wp_json_encode($messages, JSON_UNESCAPED_UNICODE)];
    $wpdb->update('wp_oj_essay_sessions', $changes, ['id' => $row['id']]);
}
function lastTopicQuestionInput(): array
{
    global $topicProviderInputs;
    $questions = array_values(array_filter($topicProviderInputs, static fn(array $entry): bool => $entry['mode'] === 'socratic_question'));
    return end($questions)['input'];
}
function unansweredTopicAdvance(int $id, string $answer = "아직 판단 근거를 정리하고 있습니다.\n원문 줄바꿈입니다."): array|WP_Error
{
    $row = Store::row($id, 6);
    return Rest::advance(new WP_REST_Request(['id' => $id], ['attempt' => (int) $row['attempt'], 'turn' => (int) $row['turn'],
        'answer' => $answer, 'clock' => ['startsAt' => 1, 'deadlineAt' => 2, 'serverNow' => PHP_INT_MAX], 'serverNow' => PHP_INT_MAX]));
}

$id = pacedAssignment(); $before = time(); $first = startSocratic($id); $after = time();
check(!is_wp_error($first) && $first['status'] === 'active', 'Actual timed pacing session starts through Store/SQL');
$clock = lastTopicQuestionInput()['clock'];
$observedClock = json_decode(Store::row($id, 6)['ledger'], true)['pacing'];
check($observedClock['lastServerNow'] >= $before && $observedClock['lastServerNow'] <= $after
    && !array_key_exists('serverNow', $clock)
    && $clock['deadlineAt'] - $clock['startsAt'] === 2400, 'Only server time and persisted40minute deadline supply the engine clock');
$p = $first['currentPacing'];
check($p['phase'] === 'topic' && $p['criterionIndex'] === 1 && in_array($p['recommendedSeconds'], [719, 720], true)
    && $p['reviewReservedSeconds'] === 240, 'Initial40minute3criterion budget is about12minutes each plus4minute review');
check(array_keys($p) === ['kind', 'version', 'phase', 'criterionIndex', 'criterionLabel', 'recommendedSeconds', 'remainingSeconds', 'reviewReservedSeconds']
    && !str_contains(wp_json_encode($first), '비공개 판단 조건'), 'Student currentPacing is an explicit public whitelist without the private plan or ledger');
$firstFollow = unansweredTopicAdvance($id);
check(!is_wp_error($firstFollow) && $firstFollow['currentPacing']['criterionIndex'] === 1 && $firstFollow['turn'] === 2,
    'Within a topic soft budget the next real question stays on that unfinished topic');
$actual = lastTopicQuestionInput()['clock'];
$observedClock = json_decode(Store::row($id, 6)['ledger'], true)['pacing'];
check(abs($observedClock['lastServerNow'] - time()) <= 2 && $actual['startsAt'] === $clock['startsAt']
    && $actual['deadlineAt'] === $clock['deadlineAt'], 'Client-supplied clock poison is ignored by the actual REST adapter');

$paused = pacedAssignment(); startSocratic($paused); elapsedPacedFixture($paused, 20);
$rejectReading = true; $failed = unansweredTopicAdvance($paused, '실패 후 재입력 없이 보존하는 답');
$rejectReading = false;
check(is_wp_error($failed) && Store::row($paused, 6)['status'] === 'pending', 'Failure after receipt keeps the saved answer pending');
elapsedPacedFixture($paused, 750);
$retry = Store::advance($paused, 6, 0, null, 1); $retried = Store::row($paused, 6);
$retryLedger = json_decode($retried['ledger'], true); $entries = json_decode($retried['transcript'], true);
$studentSeconds = strtotime($entries[1]['at']) - strtotime($entries[0]['at']);
check($retry['status'] === 'active' && $retry['turn'] === 2 && $studentSeconds >= 20 && count($entries) === 3
    && $retry['currentPacing']['criterionIndex'] === 1 && $retryLedger['pacing']['spentSeconds']['c1'] === $studentSeconds
    && $retryLedger['questions'][2]['waitSeconds'] === strtotime($entries[2]['at']) - strtotime($entries[1]['at'])
    && $retryLedger['questions'][2]['waitSeconds'] >= 750 && $retryLedger['pacing']['accountedAnswers'] === 1,
    'Same-turn retry records over twelve minutes of server waiting separately, retains one answer and charges only its response time');

$boundary = pacedAssignment(); startSocratic($boundary); elapsedPacedFixture($boundary, 722);
$answer = "확인할 근거가 더 필요합니다.\n학생 원문 그대로";
$continued = unansweredTopicAdvance($boundary, $answer); $raw = Store::row($boundary, 6);
check(!is_wp_error($continued) && $continued['status'] === 'active' && $continued['turn'] === 2
    && $continued['currentPacing']['criterionIndex'] === 2 && $continued['currentPacing']['phase'] === 'topic',
    'Elapsed first12minute topic connects to the next topic without ending the interview');
check($raw['grade'] === null && $raw['teacher_grade'] === null && $raw['published_grade'] === null,
    'A soft topic boundary creates no grade, base score, confirmation or publication');
$messages = json_decode($raw['transcript'], true); $ledger = json_decode($raw['ledger'], true);
check($messages[1]['text'] === $answer && $ledger['analysedAnswers'] === 1
    && $ledger['criteria']['c1']['score'] === null && $ledger['pacing']['spentSeconds']['c1'] >= 720,
    'Current answer is saved and analysed before topic change; original student text and null evidence remain intact');

$review = pacedAssignment(); startSocratic($review); elapsedPacedFixture($review, 2162);
$reviewState = unansweredTopicAdvance($review);
check(!is_wp_error($reviewState) && $reviewState['status'] === 'active' && $reviewState['currentPacing']['phase'] === 'review'
    && Store::row($review, 6)['grade'] === null, 'Global final4minute review starts as more dialogue, never a count-based grade');

$topicScoredCriteria = [1 => true]; $achieved = pacedAssignment(); startSocratic($achieved);
$observedText = '첫 주제에서 실제로 확인한 학생 판단입니다.';
$early = unansweredTopicAdvance($achieved, $observedText); $earlyLedger = json_decode(Store::row($achieved, 6)['ledger'], true);
check(!is_wp_error($early) && $early['status'] === 'active' && $early['currentPacing']['criterionIndex'] === 2
    && in_array($early['currentPacing']['recommendedSeconds'], [1079, 1080], true)
    && $earlyLedger['criteria']['c1']['score'] === 0 && Store::row($achieved, 6)['grade'] === null,
    'Early sufficient achievement moves topic and redistributes remaining topic time without premature grading');
elapsedPacedFixture($achieved, 2405);
$achievedDone = unansweredTopicAdvance($achieved, '다음 주제는 아직 충분히 설명하지 못했습니다.');
$achievedGrade = privateProposal($achieved); $achievedLedger = json_decode(Store::row($achieved, 6)['ledger'], true);
check($achievedDone['status'] === 'graded' && $achievedGrade['baseScoreCount'] === 2
    && $achievedGrade['items'][0]['score'] === 0 && $achievedGrade['items'][0]['assessmentState'] === 'scored'
    && empty($achievedGrade['items'][0]['baseScoreApplied']) && $achievedLedger['criteria']['c1']['evidenceQuotes'][0]['quote'] === $observedText,
    'Whole-time projection preserves already verified zero and exact original evidence while basing only remaining criteria');
$topicScoredCriteria = [];

$hard = pacedAssignment(); startSocratic($hard); elapsedPacedFixture($hard, 2405);
$hardBefore = Store::row($hard, 6);
check(Store::window($hardBefore) === 'grace', 'Whole-time expiry fixture is inside the original120second final-answer grace');
$lastAnswer = "유예 안에 보낸 최종 답변\n문장을 보존합니다.";
$done = unansweredTopicAdvance($hard, $lastAnswer); $hardAfter = Store::row($hard, 6); $grade = json_decode($hardAfter['grade'], true);
check(!is_wp_error($done) && $done['status'] === 'graded' && $done['closedReason'] === 'time_limit'
    && $grade['baseScoreCount'] === 3 && $grade['total'] === 0, 'Only whole-time ending applies registered unobserved base marks');
$hardMessages = json_decode($hardAfter['transcript'], true); $hardLedger = json_decode($hardAfter['ledger'], true);
check(end($hardMessages)['text'] === $lastAnswer && $hardAfter['turn'] === $hardBefore['turn']
    && $hardAfter['last_question_at'] === $hardBefore['last_question_at']
    && $hardLedger['pacing']['spentSeconds']['c1'] === strtotime($hardAfter['deadline_at'] . ' UTC') - strtotime($hardMessages[0]['at'])
    && $hardLedger['criteria']['c1']['score'] === null && $hardAfter['published_grade'] === null,
    'Grace reply is persisted once without an extra question or changed issue time; base projection never changes actual evidence/publication');

$voluntary = pacedAssignment(); startSocratic($voluntary); elapsedPacedFixture($voluntary, 722);
$voluntaryState = Rest::stop(new WP_REST_Request(['id' => $voluntary], ['attempt' => 1, 'turn' => 1]));
$voluntaryGrade = json_decode(Store::row($voluntary, 6)['grade'], true);
check($voluntaryState['closedReason'] === 'student_stop' && $voluntaryGrade['total'] === null && $voluntaryGrade['baseScoreCount'] === 0,
    'Voluntary stop after a topic budget elapsed still preserves null and does not pretend whole time expired');

$old = pacedAssignment(40, false); $oldFirst = startSocratic($old); $oldNext = unansweredTopicAdvance($old);
$oldRaw = Store::row($old, 6); $oldBases = json_decode($oldRaw['question_bases'], true); $oldLedger = json_decode($oldRaw['ledger'], true);
check(!isset($oldFirst['currentPacing']) && !isset($oldNext['currentPacing']) && !isset($oldLedger['pacing'])
    && !isset($oldBases[2]['pacing']) && $oldBases[2]['criterionIndex'] === 2,
    'Marker-free existing plan/session retains its original unvisited-criterion scheduling and absent pacing DTO');

$untimed = pacedAssignment(0); $untimedTarget = (int) Store::row($untimed, 6)['target_id'];
$wpdb->update('wp_oj_essay_targets', ['closes_at' => gmdate('Y-m-d H:i:s', time() + 86400)], ['id' => $untimedTarget]);
$untimedState = startSocratic($untimed); $untimedInput = lastTopicQuestionInput();
check($untimedInput['clock'] === null && $untimedState['currentPacing']['phase'] === 'untimed'
    && $untimedState['currentPacing']['recommendedSeconds'] === null && $untimedState['currentPacing']['reviewReservedSeconds'] === null,
    'No personal duration keeps a null engine clock even when a deployment closes tomorrow');

$range = pacedAssignment(); startSocratic($range); elapsedPacedFixture($range, 10);
$rangeTarget = (int) Store::row($range, 6)['target_id']; $shortDeadline = time() + 1200;
$wpdb->update('wp_oj_essay_targets', ['closes_at' => gmdate('Y-m-d H:i:s', $shortDeadline)], ['id' => $rangeTarget]);
$short = unansweredTopicAdvance($range); $shortLedger = json_decode(Store::row($range, 6)['ledger'], true);
check(!is_wp_error($short) && lastTopicQuestionInput()['clock']['deadlineAt'] === $shortDeadline
    && Store::row($range, 6)['grade'] === null, 'An earlier server deployment deadline is authoritative without a topic-boundary grade');
$longerDeadline = time() + 1800;
$wpdb->update('wp_oj_essay_targets', ['closes_at' => gmdate('Y-m-d H:i:s', $longerDeadline)], ['id' => $rangeTarget]);
$extended = unansweredTopicAdvance($range); $extendedLedger = json_decode(Store::row($range, 6)['ledger'], true);
check(!is_wp_error($extended) && lastTopicQuestionInput()['clock']['deadlineAt'] === $longerDeadline
    && $extendedLedger['pacing']['spentSeconds']['c1'] >= $shortLedger['pacing']['spentSeconds']['c1'],
    'Server deadline extension retains spent time and does not reject the current ledger or reset progress');
$wpdb->update('wp_oj_essay_targets', ['closes_at' => gmdate('Y-m-d H:i:s', time() - 5)], ['id' => $rangeTarget]);
check(Store::finalize($range, 6) === 'graded' && privateProposal($range)['baseScoreCount'] === 3,
    'A teacher shortened whole deployment deadline finalizes with registered bases instead of a pacing error');

$beforeStart = pacedAssignment(); startSocratic($beforeStart); unansweredTopicAdvance($beforeStart);
$beforeStartTarget = (int) Store::row($beforeStart, 6)['target_id'];
$wpdb->update('wp_oj_essay_targets', ['closes_at' => '2020-01-01 00:00:00'], ['id' => $beforeStartTarget]);
check(Store::finalize($beforeStart, 6) === 'graded' && privateProposal($beforeStart)['baseScoreCount'] === 3,
    'Forced whole deadline before the original start also closes safely with zero pacing budget');

echo "Topic pacing Store/SQL/REST regression passed.\n";
