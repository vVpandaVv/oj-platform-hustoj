<?php
declare(strict_types=1);

// Run with PHP CLI. Validates authoring input without WordPress.
namespace {
    final class WP_Error
    {
        public function __construct(public string $code, public string $message, public array $data) {}
    }
    function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException('Failed: ' . $message);
        }
    }
    require dirname(__DIR__) . '/src/AssignmentInput.php';

    use OJ\EssayInterview\AssignmentInput;

    $rubric = [['label' => '근거', 'levels' => [
        ['score' => 20, 'description' => '두 가지 자료를 활용한다.'], ['score' => 7, 'description' => '관찰 자료 한 가지를 제시한다.'],
        ['score' => 2, 'description' => '관찰 자료를 제시하지 않는다.']], 'unobservedScore' => 2,
        'coreQuestions' => [['question' => '교통 정책의 효과는 어떻게 확인하겠어요?', 'followUp' => '추가로 어떤 관찰을 하겠어요?']]]];
    $saved = AssignmentInput::rubric($rubric, 3);
    check($saved[0]['max'] === 20 && array_column($saved[0]['levels'], 'score') === [2, 7, 20], 'actual level scores, no inferred zero');
    check($saved[0]['coreQuestions'] === $rubric[0]['coreQuestions'], 'teacher-approved questions retained');
    $altered = $rubric;
    unset($altered[0]['coreQuestions']);
    check(is_wp_error(AssignmentInput::rubric($altered, 3)) && !is_wp_error(AssignmentInput::rubric($altered)),
        'questions are required only when the design is approved');
    $altered = $rubric;
    $altered[0]['coreQuestions'][0]['followUp'] = '교통정책의 효과는 어떻게 확인하겠어요!';
    check(is_wp_error(AssignmentInput::rubric($altered, 3)), 'core and follow-up cannot repeat modulo punctuation or spaces');
    $altered = $rubric;
    $altered[0]['coreQuestions'][] = ['question' => '어떤 자료를 모으겠어요?'];
    $altered[0]['coreQuestions'][] = ['question' => '두 관찰 결과를 어떻게 비교하겠어요?'];
    check(is_wp_error(AssignmentInput::rubric($altered, 2)), 'cap cannot prevent offering every common question');
    $many = $rubric;
    $many[0]['coreQuestions'] = array_map(static fn (int $i): array => ['question' => '질문 ' . $i . '번에 답해 보세요?', 'followUp' => ''], range(1, 32));
    check(!is_wp_error(AssignmentInput::rubric($many, 32)) && is_wp_error(AssignmentInput::rubric($many, 31)), 'all 32 common questions must fit');
    $altered = $rubric;
    $altered[0]['coreQuestions'][0]['followUp'] = '두 가지 자료를 활용한다. 이 기준에 맞춰볼까요?';
    check(is_wp_error(AssignmentInput::validateQuestions('', AssignmentInput::rubric($altered, 3))), 'private rubric sentence cannot be embedded in a follow-up');
    $altered = $rubric;
    $altered[0]['levels'][0]['score'] = 7;
    check(is_wp_error(AssignmentInput::rubric($altered)), 'duplicate thresholds rejected');
    $altered = $rubric;
    $altered[0]['unobservedScore'] = 0;
    check(is_wp_error(AssignmentInput::rubric($altered)), 'unlisted no-evidence score rejected');
    $altered = $rubric;
    $altered[0]['max'] = 999;
    check(is_wp_error(AssignmentInput::rubric($altered)), 'max must equal the highest level');
    $goal = $rubric;
    unset($goal[0]['coreQuestions']);
    $goal[0]['goal'] = '정책 효과를 자료로 판단한다.';
    $goal[0]['units'] = ['u1', 'u3'];
    $kept = AssignmentInput::rubric($goal);
    check($kept[0]['goal'] === '정책 효과를 자료로 판단한다.' && $kept[0]['units'] === ['u1', 'u3'], 'goal and linked content kept');
    $goal[0]['units'] = ['u1', 'u1'];
    check(is_wp_error(AssignmentInput::rubric($goal)), 'duplicate linked content rejected');
    $goal[0]['units'] = ['x1'];
    check(is_wp_error(AssignmentInput::rubric($goal)), 'malformed content id rejected');

    $settings = AssignmentInput::settings(['material' => '정류장별 대기 시간을 조사했다.', 'helpEnabled' => true,
        'aids' => [['term' => '근거', 'explanation' => '먼저 읽어보세요. 정류장별 대기 시간을 조사했다!']]], $saved);
    check(is_wp_error($settings), 'private passage embedded in a public aid rejected');
    $settings = AssignmentInput::settings(['material' => '', 'helpEnabled' => true,
        'aids' => [['term' => '근거', 'explanation' => '두 가지 자료를 활용한다']]], $saved);
    check(is_wp_error($settings), 'rubric wording excluded from public aid');

    $content = AssignmentInput::content(['title' => '열의 이동', 'topic' => '그늘과 양지의 온도 차이',
        'materials' => [['name' => '교과서', 'text' => '햇빛을 받는 땅은 데워진다.']],
        'units' => [
            ['id' => 'u1', 'kind' => 'principle', 'title' => '온도 차이', 'statement' => '햇빛을 받는 땅이 더 데워진다.', 'core' => true],
            ['id' => 'u2', 'kind' => 'term', 'title' => '복사', 'statement' => '빛으로 에너지가 전해지는 방식이에요.', 'core' => true, 'public' => true],
            ['id' => 'u3', 'kind' => 'misconception', 'title' => '찬 기운', 'statement' => '그늘이 찬 기운을 내는 것은 아니다.'],
        ], 'outOfScope' => '대류의 수식', 'helpEnabled' => true]);
    check(!is_wp_error($content) && $content['units'][1]['core'] === false && $content['units'][1]['public'] === true, 'term units can be public but never core');
    $material = AssignmentInput::engineMaterial($content['materials'], $content['units'], $content['outOfScope']);
    check(str_contains($material, '[교과서]') && str_contains($material, '햇빛을 받는 땅이 더 데워진다.') && !str_contains($material, '빛으로 에너지가')
        && str_contains($material, '대류의 수식'), 'engine reads materials, private statements and scope but not public help');
    check(AssignmentInput::aids($content['units']) === [['term' => '복사', 'explanation' => '빛으로 에너지가 전해지는 방식이에요.']], 'public terms become student help');
    $bad = ['title' => '평가', 'units' => [['id' => 'u1', 'kind' => 'concept', 'title' => '개념', 'statement' => '설명', 'public' => true]]];
    check(is_wp_error(AssignmentInput::content($bad)), 'only terms can be public');
    $bad = ['title' => '평가', 'materials' => [['name' => '자료', 'text' => '가'], ['name' => '자료', 'text' => '나']]];
    check(is_wp_error(AssignmentInput::content($bad)), 'material names must differ');
    $bad = ['title' => '평가', 'materials' => [['name' => '자료', 'text' => str_repeat('가', 60001)]]];
    check(is_wp_error(AssignmentInput::content($bad)), 'material length bound');
    $bad = ['title' => '평가', 'units' => [['id' => 'u1', 'kind' => 'concept', 'title' => '같음', 'statement' => '가'],
        ['id' => 'u2', 'kind' => 'concept', 'title' => '같 음', 'statement' => '나']]];
    check(is_wp_error(AssignmentInput::content($bad)), 'unit titles must differ');
    check(is_wp_error(AssignmentInput::content(['title' => ''])), 'title required');
    // Student practice is opt-in; explicit teacher choices survive partial settings saves.
    check(AssignmentInput::assessmentSettings([])['practice'] === false, 'new and unspecified practice defaults to false');
    check(AssignmentInput::assessmentSettings(['practice' => true])['practice'] === true, 'explicit practice opt-in remains supported');
    check(AssignmentInput::assessmentSettings(['practice' => false])['practice'] === false, 'explicit practice opt-out remains supported');
    $partial = AssignmentInput::assessmentSettings(['reflection' => false], ['practice' => true, 'signalThreshold' => 7]);
    check($partial['practice'] === true && $partial['reflection'] === false && $partial['signalThreshold'] === 7, 'partial settings keep explicit true and unrelated values');
    $optOut = AssignmentInput::assessmentSettings(['practice' => false], ['practice' => true]);
    check($optOut['practice'] === false, 'explicit false replaces a previous true');
    foreach (['false', 'true', 0, 1, null, []] as $invalidPractice) {
        check(is_wp_error(AssignmentInput::assessmentSettings(['practice' => $invalidPractice])), 'practice only accepts actual JSON booleans');
    }
    echo "Authoring input validation OK\n";
}
