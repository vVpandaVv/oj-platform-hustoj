<?php

declare(strict_types=1);

namespace OJ\EssayInterview\Core {
    final class Plugin
    {
        public static object $context;
        public static function runtime(): object { return self::$context; }
    }
}

namespace {
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
    use CodingPanda\OjPlatform\Kernel\Addon\AddonAiTaskContributions;
    use CodingPanda\OjPlatform\Kernel\Autoloader;
    use CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskPromptFactory;
    use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
    use OJ\EssayInterview\Core\Plugin;
    use OJ\EssayInterview\InterviewAI;
    use OJ\EssayInterview\AssignmentInput;
    use OJ\EssayInterview\TeacherPersona;
    use OJ\EssayInterview\AdaptiveAI;

    foreach (['oj-platform', 'oj-integration-rebuild/oj-platform', 'oj-platform-judge0'] as $source) {
        $platform = dirname(__DIR__, 2) . '/' . $source;
        if (is_file($platform . '/src/Kernel/Autoloader.php')) {
            require $platform . '/src/Kernel/Autoloader.php';
            Autoloader::register($platform);
            break;
        }
    }
    require_once dirname(__DIR__) . '/src/AssignmentInput.php';
    require dirname(__DIR__) . '/src/InterviewFailure.php';
    require dirname(__DIR__) . '/src/InterviewAI.php';
    require dirname(__DIR__) . '/src/TeacherPersona.php';
    require dirname(__DIR__) . '/src/AdaptiveAI.php';
    function get_current_user_id(): int { return 17; }
    function check(bool $condition, string $message): void {
        if (!$condition) { throw new LogicException($message); }
    }
    function rejects(callable $action, int $expectedCode = 503): void {
        try {
            $action();
        } catch (RuntimeException $exception) {
            check($exception->getCode() === $expectedCode, 'Unexpected AI error code: ' . $exception->getCode());
            return;
        }
        throw new LogicException('Invalid model output was accepted');
    }
    function plan(string $probe, int $criterion, int $score, string $materialQuote = '', array $context = []): array {
        $aim = match ($probe) {
            'choose_place', 'choose_action', 'predict', 'name_place', 'choice_reason', 'priority_place' => 'application',
            'comparison', 'test', 'design' => 'inquiry',
            'reason' => 'argument',
            default => 'concept',
        };
        return $context + ['question' => $probe, 'aim' => $aim, 'criterion' => $criterion, 'score' => $score, 'materialQuote' => $materialQuote];
    }
    function checkQuestion(array $result, string $label, int $score, string $passage): string {
        check(!empty($result['question']) && !isset($result['grade']), 'A question must be available to the learner');
        check(!preg_match('/수업\s*(?:중에?|시간에|에서)|배운\s*(?:내용|것|개념|원리)(?:으로|을|과)/u', $result['question']),
            'A learner question must ask the task directly, without a reminder to use classroom learning');
        $basis = $result['basis'] ?? [];
        check(($basis['criterion'] ?? null) === $label && ($basis['score'] ?? null) === $score &&
            ($basis['materialQuote'] ?? null) === $passage, 'Question is traceable to the selected rubric level and exact lesson passage');
        if ($passage !== '') {
            check(!str_contains($result['question'], $passage), 'Private passage must not be copied into the learner question');
        }
        return $result['question'];
    }

    $runtime = new class {
        public bool $available = true;
        public bool $success = true;
        public bool $failPerformanceCheck = false;
        public ?string $failedMode = null;
        public array $reply = [];
        public ?array $replan = null;
        public ?array $gradeReview = null;
        public ?array $topRequirements = null;
        public array $scope = ['scope' => 'supported'];
        public array $scopeQueue = [];
        public ?array $recovery = null;
        public array $inputs = [];
        public array $commonReplies = [];
        public AddonAiTaskRequestV1 $request;
        public function snapshot(?string $key = null): self { return $this; }
        public function status(): string { return 'accepted'; }
        public function aiTasks(): self { return $this; }
        public function isAvailable(): bool { return $this->available; }
        public function execute(AddonAiTaskRequestV1 $request): self {
            $this->inputs[] = $input = $request->input();
            if (!in_array($input['mode'], ['scope', 'verify_grade', 'verify_performances', 'find_grade_evidence', 'recover_grade_evidence',
                'confirm_grade_evidence', 'verify_cross_claims', 'plan_grade_roles', 'read_grade_roles', 'read_lower_levels',
                'read_final_comparisons', 'confirm_final_comparisons'], true)) $this->request = $request;
            return $this;
        }
        public function isSuccessful(): bool {
            $mode = end($this->inputs)['mode'];
            return $this->success && $mode !== $this->failedMode && !($this->failPerformanceCheck && $mode === 'verify_performances');
        }
        public function problem(): mixed { return null; }
        public function output(): array {
            $input = $this->inputs[array_key_last($this->inputs)];
            if ($input['mode'] === 'confirm_grade_evidence') {
                $defaults = array_map(static fn (array $check) => isset($check['candidateAnswers'])
                    ? ['verdict' => 'missing', 'answer' => 0, 'quote' => ''] : 'uncertain', $input['checks']);
                return ($this->commonReplies['confirm_grade_evidence'] ?? []) + $defaults;
            }
            if (array_key_exists($input['mode'], $this->commonReplies)) return $this->commonReplies[$input['mode']];
            if ($input['mode'] === 'plan_grade_roles') {
                return array_map(static fn (array $check): array => [['role' => 'performance', 'requirement' => $check['level'],
                    'question' => '이 단계에서 요구한 수행을 어떻게 설명했나요?']], $input['checks']);
            }
            if ($input['mode'] === 'read_grade_roles') {
                // Unless an example overrides this reader, it confirms the earlier finding with genuine student text.
                $last = end($input['exchanges']);
                $quote = mb_substr($last['text'], 0, 30);
                $result = [];
                foreach ($input['checks'] as $key => $check) {
                    $result[explode('r', $key, 2)[0] . 'coverage'] = 'complete';
                    $result[$key] = ['performance' => ['answer' => $last['answer'], 'value' => $quote, 'quote' => $quote]];
                }
                return $result;
            }
            if ($input['mode'] === 'find_grade_evidence') {
                return array_fill_keys(array_keys($input['checks']), ['verdict' => 'absent', 'evidenceRef' => 'none', 'quote' => '']);
            }
            if ($input['mode'] === 'recover_grade_evidence') {
                return array_fill_keys(array_keys($input['checks']), ['verdict' => 'absent', 'answer' => 0, 'quote' => '']);
            }
            if ($input['mode'] === 'verify_performances') {
                return array_fill_keys(array_keys($input['checks']), 'shown');
            }
            if ($input['mode'] === 'verify_grade') {
                if (!empty($input['independent'])) {
                    $review = $this->gradeReview ?? $this->reply;
                    if (isset($review['items'])) {
                        foreach ($review['items'] as &$row) {
                            $row += ['evidenceOrigin' => 'student'];
                        }
                        unset($row);
                    }
                    return $review;
                }
                return $this->gradeReview ?? ['checks' => array_map(static fn (array $row): array =>
                    ['criterion' => $row['criterion'], 'verdict' => 'supported'], $input['checks'])];
            }
            if ($input['mode'] === 'scope') return array_shift($this->scopeQueue) ?? $this->scope;
            if ($this->recovery !== null && isset($input['reviewFeedback'])) return $this->recovery;
            if ($this->replan !== null && !empty($input['requiredCriteria'])) return $this->replan;
            if (isset($this->reply['items']) && in_array($input['mode'], ['grade', 'decide'], true)) {
                $parts = [];
                foreach ($input['criteria'] as $criterion) {
                    $parts['c' . $criterion['id']] = [];
                }
                return $this->reply + ['topRequirements' => $this->topRequirements ?? $parts];
            }
            return $this->reply;
        }
    };
    Plugin::$context = $runtime;
    if (class_exists(ZipArchive::class)) {
        require_once dirname(__DIR__) . '/src/StudentNotes.php';
        require_once dirname(__DIR__) . '/src/OralTaskPack.php';
        $example = \CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::read(dirname(__DIR__,2).'/_notes/designs/assessment-share/digital-culture.ojeval.zip');
        $native = \OJ\EssayInterview\OralTaskPack::upgrade($example['definition'], $example['files']);
        $conversation = [];
        $floor = [];
        foreach ($native['criteria'] as $index => $criterion) {
            $conversation[] = ['role'=>'assistant', 'text'=>$criterion['coreQuestions'][0]['question']];
            $conversation[] = ['role'=>'student', 'text'=>'잘 모르겠어요.'];
            $floor[] = ['criterion'=>$index+1, 'score'=>$criterion['unobservedScore'], 'evidenceRef'=>'none'];
        }
        $runtime->reply = ['items'=>$floor, 'total'=>777];
        $result = InterviewAI::next($native['topic'], $native['criteria'], $conversation, 32, $native['material'], null, [], null, true);
        check($result['grade']['total'] === 12 && $result['grade']['max'] === 30
            && array_column($result['grade']['items'],'score') === [2,2,2,2,2,2],
            'real grade validation applies six nonzero rubric floors from the digital culture ZIP and recomputes the total');
        $responses = ['한 명은 현장 시간을 확인하고 한 명은 먼저 확인된 지연 소식을 올린 뒤 새 시간을 추가하면 종이 소식지보다 관객이 일찍 알아요.',
            '오늘 담당자가 쓴 공지를 먼저 알리고 오래된 기록과 다른 곳은 담당자에게 바로 물어서 마지막 안내를 고치겠어요.',
            '반 게시판에는 동의한 친구만 나오게 편집하고 모두에게 보이는 곳에는 두 친구의 새 동의를 받을 때까지 영상을 쓰지 않을래요.',
            '짧게 쓰기를 허락한 곡을 제한 시간에 맞게 자르고 영상 끝에 제작자 표시를 넣었는지 게시 전에 볼래요.',
            '대기 순서 제안은 남겨서 담당자가 확인하게 하고 특정 친구를 지목한 댓글은 숨긴 뒤 당사자가 드러나지 않게 사실을 확인할게요.',
            '시간을 바꿀 때 종이에 적은 안내판과 음성 공지를 함께 고치면 휴대폰이 없거나 작은 글씨를 읽기 어려운 친구도 같은 정보를 받아요.'];
        $positive = $conversation;
        foreach ($responses as $index => $response) {
            $positive[$index*2+1]['text'] = $response;
            $runtime->reply['items'][$index] = ['criterion'=>$index+1, 'score'=>5, 'evidenceRef'=>($index+1).'.1'];
        }
        $mastery = InterviewAI::next($native['topic'], $native['criteria'], $positive, 32, $native['material'], null, [], null, true);
        check($mastery['grade']['total'] === 30 && array_column($mastery['grade']['items'],'score') === [5,5,5,5,5,5]
            && str_contains($mastery['grade']['items'][2]['evidence'], $responses[2]), 'six distinct recorded performances use the same real grade path, keep student evidence and produce 30');
        $runtime->reply['items'] = $floor;
        $runtime->reply['items'][0]['score'] = 1;
        rejects(fn () => InterviewAI::next($native['topic'], $native['criteria'], $conversation, 32, $native['material'], null, [], null, true));
        $runtime->reply = [];
        $runtime->inputs = [];
    }
    $task = InterviewAI::task();
    $contributions = new AddonAiTaskContributions();
    $contributions->add($task);
    $promptFactory = new AiTaskPromptFactory($contributions);
    check($task->key() === InterviewAI::TASK_KEY && $task->sourceKind() === 'addon_payload', 'Task registration');
    $rubric = [
        ['label' => '인과관계 설명', 'max' => 4, 'levels' => [
            ['score' => 0, 'description' => '관련 근거 없음'],
            ['score' => 2, 'description' => '가격과 수요 중 한 가지를 설명'],
            ['score' => 4, 'description' => '가격과 수요의 인과관계를 설명'],
        ], 'unobservedScore' => 0],
        ['label' => '반례 적용', 'max' => 6, 'levels' => [
            ['score' => 1, 'description' => '근거가 미확인인 경우'],
            ['score' => 6, 'description' => '반례를 구체적으로 설명'],
        ], 'unobservedScore' => 1],
    ];
    $passage = '탄소세를 부과하면 연료를 사는 데 드는 비용이 바뀌어 소비자의 선택에 영향을 준다.';
    $exception = '대체할 운송 수단이 부족한 지역에서는 가격이 올라도 연료 소비가 쉽게 줄지 않는다.';
    $material = $passage . "\n" . $exception;
    $publicQuestion = '탄소세는 소비에 어떤 영향을 미칠까요?';
    $openingPlan = plan('topic_question', 1, 4, $passage, ['explanation' => $exception]);
    $runtime->reply = $openingPlan;
    $leaseChecks = 0;
    $renew = static function () use (&$leaseChecks): void { ++$leaseChecks; };
    $first = InterviewAI::next($publicQuestion, $rubric, [], 3, $material, $renew);
    check($leaseChecks === 2, 'Both the planner and the scope reviewer renew the lease before making their requests');
    $firstQuestion = checkQuestion($first, '인과관계 설명', 4, $passage);
    $input = $runtime->request->input();
    $branches = $input['output_contract']['json_schema']['anyOf'];
    $planShape = $branches[0];
    check($planShape['required'] === ['question', 'aim', 'criterion', 'score', 'materialQuote']
        && $planShape['properties']['criterion']['enum'] === [1, 2]
        && $planShape['properties']['score']['enum'] === [0, 2, 4, 1, 6]
        && !isset($planShape['properties']['answer'])
        && count($branches) === 2 && $branches[1]['required'] === ['unmatched'],
        'Opening contract requires a rubric-grounded plan or a scoped refusal and offers the configured scores');
    check($runtime->request->actorUserId() === 17 && $input['mode'] === 'question', 'Opening mode and actor');
    check($input['material'] === $material && $input['criteria'][0]['levels'] === $rubric[0]['levels'], 'Private planning inputs');
    $review = end($runtime->inputs);
    check($review['output_contract']['json_schema']['required'] === ['scope'], 'The reviewer returns only a scope verdict');
    check($review['mode'] === 'scope' && $review['aim'] === 'concept' && $review['criterion']['description'] === $rubric[0]['levels'][2]['description']
        && $review['criterion']['score'] === 4 && $review['materialQuote'] === $passage && $review['question'] === $firstQuestion,
        'Before the opening is released, its exact text is compared with the intended passage and selected achievement level');
    check(!str_contains($firstQuestion, $exception) && !str_contains($firstQuestion, $rubric[0]['levels'][2]['description']),
        'No free-form model prose or private level descriptors in the opening question');
    foreach (['aim' => 'invented', 'criterion' => 3, 'score' => 6, 'materialQuote' => '교사가 제공하지 않은 문구'] as $field => $value) {
        $runtime->reply = array_replace($openingPlan, [$field => $value]);
        rejects(fn () => InterviewAI::next($publicQuestion, $rubric, [], 3, $material));
    }
    foreach (['aim', 'criterion', 'score', 'materialQuote'] as $required) {
        $runtime->reply = $openingPlan;
        unset($runtime->reply[$required]);
        rejects(fn () => InterviewAI::next($publicQuestion, $rubric, [], 3, $material));
    }
    $runtime->reply = $openingPlan;
    foreach ([['scope' => 'perhaps'], ['answer' => $passage]] as $badVerdict) {
        $runtime->scope = $badVerdict;
        rejects(fn () => InterviewAI::next($publicQuestion, $rubric, [], 3, $material));
    }
    $runtime->scope = ['scope' => 'unsupported'];
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, [], 3, $material), 422);
    $runtime->scope = ['scope' => 'supported'];
    $beforeNoMatch = count($runtime->inputs);
    $runtime->reply = ['unmatched' => true];
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, [], 3, $material), 422);
    check(count($runtime->inputs) === $beforeNoMatch + 1, 'No student question or extra round trip when no learning objective matches');

    $boundaryTopic = '도서관 대출 연장 프로그램은 대출한 지 14일까지 신청 가능, 15일부터 신청 불가로 표시해야 해요. 제대로 구현됐는지 어떻게 점검하겠어요?';
    $boundaryMaterial = '조건에 따라 결과가 바뀌는 프로그램은 판단 규칙을 정하고, 결과가 처음 바뀌는 값과 그 직전 값을 각각 입력하여 예상 결과와 비교한다.';
    $boundaryRubric = [['label' => '대출 연장 프로그램 점검', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '가능과 불가를 구분하는 규칙을 정하지 못한다.'],
        ['score' => 1, 'description' => '구분 규칙을 정했지만 표시가 바뀌는 지점의 점검을 일부만 제시한다.'],
        ['score' => 2, 'description' => '신청 가능과 불가를 가르는 규칙을 정하고 14일과 15일에 각각 예상하는 표시까지 제시한다.'],
    ]]];
    $caseAnswer = '14일까지는 신청할 수 있고 그 뒤에는 못 하게 만들 거예요. 먼저 14를 넣어 신청 가능이라고 뜨는지 볼래요.';
    foreach ([
        [$boundaryTopic, $boundaryRubric, $caseAnswer],
        [strtr($boundaryTopic, ['도서관 대출 연장'=>'경기 참가', '14일'=>'39점', '15일'=>'40점']),
         array_map(static function (array $criterion): array {
             $criterion['label'] = '참가 프로그램 점검';
             $criterion['levels'][2]['description'] = '신청 조건을 정하고 39점과 40점에 각각 예상 결과를 제시한다.';
             return $criterion;
         }, $boundaryRubric), '40을 입력해서 신청 불가라고 뜨는지 확인해요.'],
    ] as [$caseTopic, $caseRubric, $case]) {
        $before = count($runtime->inputs);
        $runtime->scope = ['scope' => 'unsupported'];
        $firstBoundary = InterviewAI::next($caseTopic, $caseRubric, [], 3, $boundaryMaterial);
        check($firstBoundary['question'] === $caseTopic && $firstBoundary['basis']['score'] === 2
            && $firstBoundary['basis']['materialQuote'] === $boundaryMaterial, 'A public test-method task can be established from matching teacher specifications');
        $turns = [['role'=>'assistant', 'text'=>$firstBoundary['question']], ['role'=>'student', 'text'=>$case]];
        $moreBoundary = InterviewAI::next($caseTopic, $caseRubric, $turns, 3, $boundaryMaterial);
        check(str_contains($moreBoundary['question'], '추가로') && !preg_match('/[0-9]|가능|불가|경계/u', $moreBoundary['question'])
            && count($runtime->inputs) === $before, 'One tested value with a matching expectation elicits only the missing test, without disclosing an input or expected output');
    }
    $verifyBoundary = new ReflectionMethod(InterviewAI::class, 'verifiedBoundaryQuestion');
    $args = ['topic'=>$boundaryTopic, 'material'=>$boundaryMaterial, 'limit'=>3];
    $secondTest = '15를 넣었을 때는 신청 불가가 떠야 해요. 14일은 신청 가능이고 15일부터 불가인지 두 화면을 비교할래요.';
    $testedTurns = [['role'=>'assistant', 'text'=>$boundaryTopic], ['role'=>'student', 'text'=>$caseAnswer],
        ['role'=>'assistant', 'text'=>$moreBoundary['question']], ['role'=>'student', 'text'=>$secondTest]];
    $runtime->reply = ['items' => [['criterion'=>1, 'score'=>2, 'evidenceRef'=>'2.1']]];
    $before = count($runtime->inputs);
    $gradedBoundary = InterviewAI::next($boundaryTopic, $boundaryRubric, $testedTurns, 4, $boundaryMaterial);
    $gradingCalls = array_slice($runtime->inputs, $before);
    check(array_column($gradingCalls, 'mode') === ['grade', 'verify_grade', 'plan_grade_roles', 'read_grade_roles'] && $gradedBoundary['grade']['total'] === 2
        && $gradedBoundary['grade']['items'][0]['evidence'] === '2번 답변 · ' . $secondTest
        && $gradingCalls[0]['evidenceRefs'][$gradingCalls[0]['transcript'][1]['evidenceRefs'][0]] === $caseAnswer
        && $gradingCalls[1]['evidenceRefs'][$gradingCalls[1]['transcript'][3]['evidenceRefs'][0]] === $secondTest,
        'Two actual inputs, their outcomes and the boundary rule go straight to grading and independent review with unchanged student text');
    $runtime->gradeReview = ['items' => [['criterion'=>1, 'score'=>1, 'evidenceRef'=>'1.1']]];
    check(InterviewAI::next($boundaryTopic, $boundaryRubric, $testedTurns, 4, $boundaryMaterial)['grade']['total'] === 1,
        'Recognizing readiness does not set the grade or bypass the independent review');
    $runtime->gradeReview = null;
    $extraGoal = $boundaryRubric;
    $extraGoal[0]['levels'][2]['description'] = '구분 규칙을 정하고 14일과 15일에 각각 예상 결과를 제시하고 실행 성능도 비교한다.';
    foreach ([
        [$extraGoal, $secondTest, $caseAnswer, $boundaryMaterial],
        [$boundaryRubric, str_replace('신청 불가가 떠야', '신청 가능이 떠야', $secondTest), $caseAnswer, $boundaryMaterial],
        [$boundaryRubric, '15를 입력해 볼래요. 어떤 결과가 나올지는 모르겠어요.', $caseAnswer, $boundaryMaterial],
        [$boundaryRubric, '15를 넣으면 신청 불가가 떠요.', '14를 넣어서 신청 가능인지 봐요.', $boundaryMaterial],
        [[$boundaryRubric[0], $rubric[0]], $secondTest, $caseAnswer, $boundaryMaterial],
        [$boundaryRubric, $secondTest, $caseAnswer, '입력한 자료를 정렬하는 방법을 배운다.'],
    ] as [$otherRubric, $otherSecond, $otherFirst, $otherLesson]) {
        $changed = $testedTurns;
        $changed[1]['text'] = $otherFirst;
        $changed[3]['text'] = $otherSecond;
        $runtime->reply = ['unmatched'=>true];
        $before = count($runtime->inputs);
        rejects(fn () => InterviewAI::next($boundaryTopic, $otherRubric, $changed, 4, $otherLesson), 422);
        check($runtime->inputs[$before]['mode'] === 'decide', 'Unresolved objectives or inconsistent test evidence keep adaptive interviewing available');
    }
    $twoCases = '14를 넣으면 신청 가능, 15를 넣으면 신청 불가인지 각각 비교하겠어요.';
    foreach ([
        [$boundaryRubric[0], $args, [$twoCases], [$boundaryTopic]],
        [$boundaryRubric[0], $args, ['14를 넣어서 신청 불가인지 볼래요.'], [$boundaryTopic]],
        [$boundaryRubric[0], $args, ['14를 넣었을 때 신청 불가인지 신청 가능인지 헷갈려요.'], [$boundaryTopic]],
        [$boundaryRubric[0], $args, ['14일이면 신청 가능하다는 규칙이에요.'], [$boundaryTopic]],
        [$boundaryRubric[0], $args, [$caseAnswer, $twoCases], [$boundaryTopic, $moreBoundary['question']]],
        [$boundaryRubric[0], ['material'=>'개념의 정의를 비교한다.'] + $args, [], []],
        [$boundaryRubric[0], ['material'=>$boundaryMaterial . ' 경계 입력은 점검에서 제외한다.'] + $args, [], []],
        [$boundaryRubric[0], ['topic'=>str_replace('15일부터', '16일부터', $boundaryTopic)] + $args, [], []],
        [$boundaryRubric[0], ['topic'=>str_replace('어떻게 점검하겠어요?', '어떤 색을 쓰겠어요?', $boundaryTopic)] + $args, [], []],
        [array_replace($boundaryRubric[0], ['levels'=>array_slice($boundaryRubric[0]['levels'], 0, 2)]), $args, [], []],
    ] as [$caseCriterion, $caseInput, $caseAnswers, $previous]) {
        check($verifyBoundary->invoke(null, $caseCriterion, $caseInput, $caseAnswers, $previous) === null,
            'Incomplete, conflicting, already completed or unrelated boundary tasks keep the ordinary interview and grading checks');
    }
    $runtime->scope = ['scope' => 'supported'];
    $libraryTopic = '도서관은 대출 7일까지 정상, 8일부터 연체로 표시해요. 반납 프로그램이 이 규칙대로 작동하는지 어떻게 점검하겠어요?';
    $libraryLesson = '조건에 따라 결과가 바뀌는 프로그램은 경계 양쪽의 입력과 예상 결과를 비교해 점검한다.';
    $libraryRubric = [['label' => '프로그램 점검', 'levels' => [
        ['score' => 0, 'description' => '점검 방법을 제시하지 못한다.'],
        ['score' => 1, 'description' => '한쪽 입력과 예상 결과를 제시한다.'],
        ['score' => 2, 'description' => '경계 양쪽 입력과 예상 결과를 제시한다.'],
    ], 'unobservedScore' => 0]];
    $runtime->reply = plan('design', 1, 2, $libraryLesson);
    $runtime->scope = ['scope' => 'refocus'];
    $opening = InterviewAI::next($libraryTopic, $libraryRubric, [], 3, $libraryLesson);
    $candidates = end($runtime->inputs);
    check($candidates['question'] !== $libraryTopic && $candidates['alternative'] === $libraryTopic && $opening['question'] === $libraryTopic,
        'Before asking a generic investigation question, the scope reviewer can select the exact public question');
    $runtime->scope = ['scope' => 'unsupported'];
    rejects(fn () => InterviewAI::next($libraryTopic, $libraryRubric, [], 3, $libraryLesson), 422);
    $runtime->scope = ['scope' => 'supported'];
    $libraryDialogue = [['role' => 'assistant', 'text' => $libraryTopic], ['role' => 'student', 'text' => '7을 넣으면 정상이에요.']];
    foreach (['check_case', 'another_case'] as $probe) {
        $runtime->reply = plan($probe, 1, 2, $libraryLesson, ['aim' => 'application', 'demonstrated' => 'case', 'gap' => 'another_case']);
        $follow = InterviewAI::next($libraryTopic, $libraryRubric, $libraryDialogue, 3, $libraryLesson);
        $candidates = end($runtime->inputs);
        check($follow['question'] === $candidates['question'] && $candidates['alternative'] !== $libraryTopic
            && str_contains($follow['question'], '입력') && !preg_match('/7|8|정상|연체|경계/u', $follow['question']),
            'Procedural follow-ups ask for a learner-selected test instead of repeating the topic or disclosing the missing case');
    }

    $ethicsScene = '우리 반 채팅방에 친구가 올린 사진을 누구나 볼 수 있는 학교 축제 계정에도 게시할 계획이에요.';
    $runtime->reply = plan('check_case', 1, 1, $libraryLesson, ['aim' => 'application', 'demonstrated' => 'case', 'gap' => 'other_criterion']);
    $runtime->recovery = plan('another_case', 1, 2, $libraryLesson, ['aim' => 'application', 'demonstrated' => 'case', 'gap' => 'another_case']);
    $runtime->scopeQueue = [['scope' => 'unsupported'], ['scope' => 'supported']];
    $before = count($runtime->inputs);
    $libraryRecovered = InterviewAI::next($libraryTopic, $libraryRubric, $libraryDialogue, 3, $libraryLesson);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($calls, 'mode') === ['decide', 'scope', 'question', 'scope']
        && in_array($calls[1]['question'], $calls[2]['reviewFeedback']['candidates'], true)
        && $libraryRecovered['question'] === $calls[3]['question'] && $calls[3]['criterion']['score'] === 2
        && $calls[3]['question'] !== $calls[1]['question'] && !str_contains($calls[3]['question'], $libraryTopic),
        'A declined follow-up in another subject gets one new grounded plan and independent scope check');
    $runtime->recovery = null;
    $ethicsTopic = $ethicsScene . ' 이 사진을 어떻게 하겠어요?';
    $ethicsLesson = '다른 사람의 사진을 새 대상에게 공유하려면 공개 범위를 알리고 동의를 확인해야 한다.';
    $ethicsRubric = [['label' => '정보 공유 판단', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '새 공개 범위나 적절한 행동을 말하지 못한다.'],
        ['score' => 1, 'description' => '사진을 볼 수 있는 사람이 달라짐을 말한다.'],
        ['score' => 2, 'description' => '공개 범위가 달라짐을 고려해 친구에게 확인할 행동을 말한다.'],
    ]]];
    $tentative = '친구가 반 채팅방에 직접 올렸으니까, 축제 계정에도 올려도 될 것 같아요. 그런데 조금 헷갈려요.';
    $ethicsTurns = [['role' => 'assistant', 'text' => $ethicsTopic], ['role' => 'student', 'text' => $tentative]];
    $partial = ['items' => [['criterion' => 1, 'score' => 1, 'answer' => 1, 'quote' => $tentative]]];
    $runtime->reply = $partial;
    $runtime->replan = plan('choose_action', 1, 2, $ethicsLesson, [
        'aim' => 'application', 'demonstrated' => 'choice', 'gap' => 'audience', 'scene' => $ethicsScene, 'target' => '사진',
        'text' => '누구나 볼 테니 사진 속 친구의 동의를 구하세요.',
    ]);
    $startCount = count($runtime->inputs);
    $clarify = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson);
    $calls = array_slice($runtime->inputs, $startCount);
    check(array_column($calls, 'mode') === ['decide', 'verify_grade', 'question', 'scope'] && $calls[2]['requiredCriteria'] === [1]
        && $clarify['question'] === $calls[3]['question'] && $calls[3]['gap'] === 'audience'
        && end($calls[3]['transcript'])['text'] === $tentative,
        'A first partial grade prompts an independent review against the last actual answer and the unfinished criterion');
    $diagnosisShape = $calls[2]['output_contract']['json_schema']['anyOf'][0];
    check(in_array('gap', $diagnosisShape['required'], true) && in_array('demonstrated', $diagnosisShape['required'], true)
        && in_array('audience', $diagnosisShape['properties']['gap']['enum'], true)
        && in_array('choice', $diagnosisShape['properties']['demonstrated']['enum'], true),
        'Structured follow-up plans distinguish a demonstrated choice from the rubric evidence still missing');
    $audienceQuestion = checkQuestion($clarify, '정보 공유 판단', 2, $ethicsLesson);
    check(preg_match('/볼 수 있|보는 사람/u', $audienceQuestion) && preg_match('/누구|누가|어떻게 다|어떻게 달|어떤 차이/u', $audienceQuestion)
        && !preg_match('/동의|허락|누구나|모르는 사람|어떻게 하겠|확인하고 싶은/u', $audienceQuestion),
        'An already chosen action with an uncertain premise focuses the next question on the audience without giving the answer');
    foreach ([$calls[3]['question'], $calls[3]['alternative']] as $offered) {
        check(!str_contains($offered, $ethicsScene) && !preg_match('/직접 해 본다면|이 사진을 어떻게|어떤 방법을 쓰/u', $offered),
            'The scope reviewer cannot select the same scenario and action with a paraphrased ending');
    }
    $runtime->scope = ['scope' => 'unsupported'];
    $liveLesson = '사진을 다른 곳에 공유할 때는 처음과 달라진 공개 범위를 살펴보고, 사진 속 사람에게 어디에 올릴지 알리고 동의를 구한다.';
    $liveRubric = [['label' => '정보 공유 판단', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '두 곳의 공개 범위와 공유 여부에 대한 판단을 확인하지 못했다.'],
        ['score' => 1, 'description' => '처음과 달라진 공개 범위를 짚는다.'],
        ['score' => 2, 'description' => '처음과 달라진 공개 범위를 짚고, 새 공개 범위를 알려 당사자의 동의를 구하는 행동을 제시한다.'],
    ]]];
    $livePlan = plan('choose_action', 1, 2, $liveLesson, ['aim' => 'application', 'demonstrated' => 'explanation', 'gap' => 'next_step']);
    $runtime->reply = $livePlan;
    $liveTopics = [
        '학급 채팅방에 친구가 올린 사진을 학교 축제 공개 계정에도 올리려 해요. 이 사진을 어떻게 하겠어요?',
        '동아리 채팅방에 친구가 올린 사진을 학교 축제 공개 게시판에도 올리려고 해요. 이 사진을 어떻게 하겠어요?',
    ];
    foreach ($liveTopics as $postingTopic) {
        $before = count($runtime->inputs);
        $opening = checkQuestion(InterviewAI::next($postingTopic, $liveRubric, [], 3, $liveLesson), '정보 공유 판단', 2, $liveLesson);
        check($opening === $postingTopic, 'The public teacher question maps directly to a concrete sharing decision');
        $postingTurns = [['role' => 'assistant', 'text' => $opening], ['role' => 'student', 'text' => $tentative]];
        $audience = checkQuestion(InterviewAI::next($postingTopic, $liveRubric, $postingTurns, 3, $liveLesson), '정보 공유 판단', 1, $liveLesson);
        check(!preg_match('/채팅방|축제|동의|허락|친구에게|누구나/u', $audience) && str_contains($audience, '어떻게 달라'),
            'The server verifies only a neutral comparison of the unexamined audiences');
        $postingTurns[] = ['role' => 'assistant', 'text' => $audience];
        $postingTurns[] = ['role' => 'student', 'text' => '처음에는 반 친구들만 보지만 지금은 모르는 사람도 볼 수 있어요.'];
        $action = checkQuestion(InterviewAI::next($postingTopic, $liveRubric, $postingTurns, 4, $liveLesson), '정보 공유 판단', 2, $liveLesson);
        check($action === '공유하기 전에 무엇을 확인하겠어요?', 'Newly demonstrated audiences can be followed by one neutral action check');
        check(count($runtime->inputs) === $before, 'No unmatched plan or fluctuating scope verdict can block these three verified questions');
        $postingTurns[] = ['role' => 'assistant', 'text' => $action];
        $postingTurns[] = ['role' => 'student', 'text' => '아직 모르겠어요.'];
        rejects(fn () => InterviewAI::next($postingTopic, $liveRubric, $postingTurns, 4, $liveLesson), 422);
    }
    foreach ([
        [str_replace('공개 계정', '채팅방', $liveTopics[0]), $liveRubric, $liveLesson],
        [str_replace('이 사진을 어떻게 하겠어요?', '어떤 장비로 찍었을까요?', $liveTopics[0]), $liveRubric, $liveLesson],
        [$liveTopics[0], $liveRubric, '사진의 공개 범위는 해상도에 영향을 주지 않는다.'],
        [$liveTopics[0], $liveRubric, '사진을 다른 곳에 공유할 때는 공개 범위와 동의를 확인할 필요가 없다.'],
        [$liveTopics[0], $liveRubric, '암호화를 먼저 끝낸 경우에만 다른 곳에 공유하는 사진의 공개 범위와 동의를 확인한다.'],
    ] as [$offTopic, $offRubric, $offLesson]) {
        $runtime->reply = plan('choose_action', 1, 2, $offLesson, ['aim' => 'application']);
        rejects(fn () => InterviewAI::next($offTopic, $offRubric, [], 3, $offLesson), 422);
    }
    $runtime->reply = ['unmatched' => true];
    $oneAnswer = [['role' => 'assistant', 'text' => $liveTopics[0]], ['role' => 'student', 'text' => $tentative]];
    $noComparison = $liveRubric;
    $noComparison[0]['levels'][1]['description'] = '두 곳의 공개 범위를 비교하지 못한다.';
    rejects(fn () => InterviewAI::next($liveTopics[0], $noComparison, $oneAnswer, 3, $liveLesson), 422);
    $alreadyCompared = $oneAnswer;
    $alreadyCompared[0]['text'] = '두 곳의 공개 범위는 어떻게 달라질까요?';
    check(checkQuestion(InterviewAI::next($liveTopics[0], $liveRubric, $alreadyCompared, 3, $liveLesson),
        '정보 공유 판단', 1, $liveLesson) === '새로 올리려는 계정에서는 누가 볼 수 있나요?',
        'When the opening already asked for both audiences, an unsure answer gets only the destination');
    $stillSame = [...$oneAnswer, ['role' => 'assistant', 'text' => $audience],
        ['role' => 'student', 'text' => '처음에도 반 친구들만 보고 지금도 똑같은 친구들만 봐요.']];
    check(checkQuestion(InterviewAI::next($liveTopics[0], $liveRubric, $stillSame, 3, $liveLesson),
        '정보 공유 판단', 1, $liveLesson) === '새로 올리려는 계정에서는 누가 볼 수 있나요?',
        'An assertion of sameness elicits a single audience in the destination setting');
    $bTurns = [['role' => 'assistant', 'text' => $liveTopics[1]],
        ['role' => 'student', 'text' => '친구가 동아리 채팅방에 이미 올렸으니 축제 게시판에도 그대로 올려도 될 것 같아요.'],
        ['role' => 'assistant', 'text' => '새로 올리면 처음과 비교해서 볼 수 있는 사람이 어떻게 달라질까요?'],
        ['role' => 'student', 'text' => '동아리 채팅방에 이미 올라온 사진이라 다른 걸 확인해야 하는지는 잘 모르겠어요. 게시판도 같은 친구들만 보는 것 같아요.']];
    $runtime->reply = plan('difference_process', 1, 1, $liveLesson, ['aim' => 'concept', 'refocusTask' => 'concept_process',
        'gap' => 'mechanism', 'demonstrated' => 'explanation']);
    $beforeB = count($runtime->inputs);
    $third = checkQuestion(InterviewAI::next($liveTopics[1], $liveRubric, $bTurns, 3, $liveLesson), '정보 공유 판단', 1, $liveLesson);
    check($third === '새로 올리려는 게시판에서는 누가 볼 수 있나요?' && count($runtime->inputs) === $beforeB,
        'The live B answer never receives a question assuming or asking the cause of an audience change');
    $bTurns[] = ['role' => 'assistant', 'text' => $third];
    $bTurns[] = ['role' => 'student', 'text' => '아직도 같은 친구들만 보는 것 같아요.'];
    rejects(fn () => InterviewAI::next($liveTopics[1], $liveRubric, $bTurns, 4, $liveLesson), 422);
    $mappedOut = $bTurns;
    array_splice($mappedOut, -2);
    $runtime->scope = ['scope' => 'supported'];
    $beforeB = count($runtime->inputs);
    $safe = InterviewAI::next($ethicsTopic, $liveRubric, $mappedOut, 4, $liveLesson);
    $reviewed = end($runtime->inputs);
    check($reviewed['mode'] === 'scope' && $reviewed['alternative'] === '' && count($runtime->inputs) === $beforeB + 2
        && $safe['question'] === '새로 올리려는 곳에서는 누가 볼 수 있나요?',
        'Outside the fixed scene mapping, even a mechanism plan with a causal alternative can only offer the narrow public prompt');
    $mappedOut[3]['text'] = '두 곳의 공개 범위가 달라져요.';
    rejects(fn () => InterviewAI::next($ethicsTopic, $liveRubric, $mappedOut, 4, $liveLesson), 422);
    $runtime->scope = ['scope' => 'unsupported'];
    $runtime->reply = ['unmatched' => true];
    $opportunity = [...$oneAnswer, ['role' => 'assistant', 'text' => $audience],
        ['role' => 'student', 'text' => '처음에는 우리 반 친구들만 봤지만 이곳에서는 누구나 볼 수 있어요.']];
    rejects(fn () => InterviewAI::next($liveTopics[0], $liveRubric, $opportunity, 3, '사진을 다른 곳에 공유하면 공개 범위가 달라진다.'), 422);
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '2.1']]];
    check((InterviewAI::next($liveTopics[0], $liveRubric, $opportunity, 2, $liveLesson)['grade']['total'] ?? null) === 1,
        'A verified procedural opportunity cannot exceed the teacher question limit');
    $runtime->reply = $partial;
    rejects(fn () => InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson), 422);
    $runtime->scope = ['scope' => 'supported'];
    // A provider can still suggest an exact repeat or smuggle private lesson text into a public placeholder.
    $runtime->replan = plan('topic_question', 1, 2, $ethicsLesson, ['aim' => 'application', 'demonstrated' => 'choice', 'gap' => 'audience',
        'refocusTask' => 'choose_action', 'target' => '동의를 확인', 'scene' => $ethicsScene,
        'firstContext' => '동의를 확인', 'secondContext' => '친구에게 확인할 행동']);
    $rescued = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson);
    $retryPlan = $runtime->request->input();
    $retryReview = end($runtime->inputs);
    check(!isset($retryPlan['questions']['topic_question'])
        && !in_array('topic_question', $retryPlan['output_contract']['json_schema']['anyOf'][0]['properties']['question']['enum'], true)
        && $rescued['question'] === $retryReview['question'] && preg_match('/볼 수 있|보는 사람/u', $rescued['question'])
        && !str_contains($rescued['question'], $ethicsScene) && !preg_match('/허락|동의|누구나/u', $rescued['question']),
        'A repeated opening and private model-proposed placeholder can only yield a new reviewed audience question');
    $runtime->scope = ['scope' => 'unsupported'];
    rejects(fn () => InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson), 422);
    $runtime->scope = ['scope' => 'supported'];
    $runtime->replan = null;
    $limited = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 1, $ethicsLesson);
    check($limited['grade']['total'] === 1 && $runtime->request->input()['mode'] === 'grade', 'A one-question assessment respects its hard limit');
    $stuckTurns = [...$ethicsTurns, ['role' => 'assistant', 'text' => $audienceQuestion],
        ['role' => 'student', 'text' => '누가 볼 수 있는지 아직 잘 모르겠어요.']];
    $runtime->reply = plan('choose_action', 1, 2, $ethicsLesson, ['aim' => 'application', 'demonstrated' => 'unclear', 'gap' => 'audience']);
    $narrow = checkQuestion(InterviewAI::next($ethicsTopic, $ethicsRubric, $stuckTurns, 4, $ethicsLesson), '정보 공유 판단', 2, $ethicsLesson);
    check($narrow !== $audienceQuestion && preg_match('/누가|누구/u', $narrow) && !preg_match('/각각|동의|허락|무엇을 확인/u', $narrow),
        'A learner still unsure who can see the content gets a narrower single-context prompt before planning a procedure');
    $stuckTurns[] = ['role' => 'assistant', 'text' => $narrow];
    $stuckTurns[] = ['role' => 'student', 'text' => '아직 모르겠어요.'];
    rejects(fn () => InterviewAI::next($ethicsTopic, $ethicsRubric, $stuckTurns, 4, $ethicsLesson), 422);
    $understanding = '반 친구들만 보다가 모르는 사람들도 보게 돼요.';
    $ethicsTurns[] = ['role' => 'assistant', 'text' => $clarify['question']];
    $ethicsTurns[] = ['role' => 'student', 'text' => $understanding];
    $runtime->reply = plan('decision_check', 1, 2, $ethicsLesson, ['aim' => 'application', 'demonstrated' => 'explanation', 'gap' => 'next_step']);
    $act = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson);
    $actionQuestion = checkQuestion($act, '정보 공유 판단', 2, $ethicsLesson);
    check($actionQuestion !== $clarify['question'] && !str_contains($actionQuestion, $ethicsScene)
        && !preg_match('/보는 사람|볼 수 있|허락|동의|친구에게 물/u', $actionQuestion),
        'When the learner has clarified the audience, the next step elicits action without repeating the comparison or naming consent');
    $secondAnswerPartial = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '2.1']]];
    $runtime->reply = $secondAnswerPartial;
    $runtime->replan = plan('decision_check', 1, 2, $ethicsLesson, ['aim' => 'application', 'demonstrated' => 'explanation', 'gap' => 'next_step']);
    $startCount = count($runtime->inputs);
    $rescuedAction = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson);
    $actionQuestion = checkQuestion($rescuedAction, '정보 공유 판단', 2, $ethicsLesson);
    $replanRequest = $runtime->request->input();
    $actionShape = $replanRequest['output_contract']['json_schema']['anyOf'][0]['properties'];
    check($replanRequest['requiredCriteria'] === [1] && $actionShape['score']['enum'] === [2],
        'The follow-up planner may only target the remaining action level, without reopening the partial level');
    $actionReview = end($runtime->inputs);
    check(count($runtime->inputs) > $startCount && $actionReview['mode'] === 'scope' && $actionReview['gap'] === 'next_step'
        && $actionReview['criterion']['score'] === 2 && end($actionReview['transcript'])['text'] === $understanding
        && preg_match('/어떻게|무엇|어떤|무슨/u', $actionQuestion) && !preg_match('/보는 사람|볼 수 있|허락|동의|친구에게 물/u', $actionQuestion),
        'A partial grade citing a newly explained audience elicits the outstanding higher-level action with independent review');
    $runtime->scope = ['scope' => 'unsupported'];
    rejects(fn () => InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 3, $ethicsLesson), 422);
    $runtime->scope = ['scope' => 'supported'];
    $stillUnsure = array_slice($stuckTurns, 0, 4);
    $conceptRubric = $ethicsRubric;
    $conceptRubric[0]['levels'][2]['description'] = '두 장소에서 사진을 볼 수 있는 사람의 차이를 구체적으로 설명한다.';
    foreach ([
        [$ethicsTurns, $ethicsRubric, 2, $ethicsLesson, '2.1', '2번 답변 · ' . $understanding],
        [$ethicsTurns, $ethicsRubric, 3, $ethicsLesson, '1.1', '1번 답변 · ' . $tentative],
        [$stillUnsure, $ethicsRubric, 3, $ethicsLesson, '2.1', '2번 답변 · ' . $stillUnsure[3]['text']],
        [$ethicsTurns, $conceptRubric, 3, $ethicsLesson, '2.1', '2번 답변 · ' . $understanding],
        [$ethicsTurns, $ethicsRubric, 3, '', '2.1', '2번 답변 · ' . $understanding],
    ] as [$turns, $testRubric, $limit, $testMaterial, $ref, $expectedEvidence]) {
        $runtime->reply = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => $ref]]];
        $startCount = count($runtime->inputs);
        $result = InterviewAI::next($ethicsTopic, $testRubric, $turns, $limit, $testMaterial);
        $modes = array_column(array_slice($runtime->inputs, $startCount), 'mode');
        $reviewModes = ['verify_grade', 'find_grade_evidence', 'recover_grade_evidence', 'confirm_grade_evidence'];
        if ($testRubric === $conceptRubric) {
            $reviewModes[] = 'read_final_comparisons';
        }
        check(($result['grade']['total'] ?? null) === 1 && $result['grade']['items'][0]['evidence'] === $expectedEvidence
            && in_array($modes[0], ['grade', 'decide'], true) && array_slice($modes, 1) === $reviewModes,
            'A hard limit, earlier citation, uncertain answer, explanation-only level or absent lesson leaves the partial grade intact');
    }
    $runtime->replan = null;
    $decision = '축제 계정은 다른 사람도 보니까 사진 속 친구에게 그곳에 올려도 되는지 먼저 물어볼래요.';
    $ethicsTurns[] = ['role' => 'assistant', 'text' => $actionQuestion];
    $ethicsTurns[] = ['role' => 'student', 'text' => $decision];
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 2, 'evidenceRef' => '3.1']]];
    $earned = InterviewAI::next($ethicsTopic, $ethicsRubric, $ethicsTurns, 4, $ethicsLesson);
    check($earned['grade']['total'] === 2 && $earned['grade']['items'][0]['evidence'] === '3번 답변 · ' . $decision,
        'After targeted probes, full credit cites the learner action recorded in the third answer');
    $noAction = $ethicsTurns;
    $noAction[5]['text'] = '반 친구들만 보다가 모르는 사람들도 보게 돼요.';
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '3.1']]];
    $startCount = count($runtime->inputs);
    $finished = InterviewAI::next($ethicsTopic, $ethicsRubric, $noAction, 4, $ethicsLesson);
    check(($finished['grade']['total'] ?? null) === 1 && empty($finished['question'])
        && array_column(array_slice($runtime->inputs, $startCount), 'mode') ===
            ['decide', 'verify_grade', 'find_grade_evidence', 'recover_grade_evidence', 'confirm_grade_evidence'],
        'After the action has already been asked, repeating the audience answer can finish at the evidenced partial level');

    $liveTopic = '동아리 채팅방에 친구가 올린 사진을 학교 축제 게시판에도 올리려고 해요. 이 사진을 어떻게 하겠어요?';
    $liveRubric = [['label' => '사진 공유 결정', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '두 곳의 공개 범위와 공유 여부에 대한 판단을 확인하지 못했다.'],
        ['score' => 1, 'description' => '처음과 달라진 공개 범위를 짚는다.'],
        ['score' => 2, 'description' => '처음과 달라진 공개 범위를 짚고, 새 공개 범위를 알려 당사자의 동의를 구하는 행동을 제시한다.'],
    ]]];
    $sameAudience = '동아리 채팅방에 이미 올라온 사진이라 다른 걸 확인해야 하는지는 잘 모르겠어요. 게시판도 같은 친구들만 보는 것 같아요.';
    $liveTurns = [['role' => 'assistant', 'text' => $liveTopic],
        ['role' => 'student', 'text' => '친구가 동아리 채팅방에 이미 올렸으니 축제 게시판에도 그대로 올려도 될 것 같아요.'],
        ['role' => 'assistant', 'text' => '공유하기 전에 무엇을 확인하겠어요?'], ['role' => 'student', 'text' => $sameAudience]];
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '2.1']]];
    $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 0, 'evidenceRef' => '2.1']]];
    $before = count($runtime->inputs);
    $rechecked = InterviewAI::next($liveTopic, $liveRubric, $liveTurns, 3, $ethicsLesson)['grade'];
    $gradeAudit = array_column(array_slice($runtime->inputs, $before), null, 'mode')['verify_grade'];
    check(array_slice(array_keys($review), 0, 2) === ['mode', 'modeGuide']
        && str_contains($review['modeGuide'], '아직 학생 답변이 없습니다')
        && !str_contains($review['modeGuide'], 'different_level') && !str_contains($review['modeGuide'], 'evidenceRef')
        && str_contains($actionReview['modeGuide'], '직전 답변') && $review['modeGuide'] !== $actionReview['modeGuide']
        && str_contains($gradeAudit['modeGuide'], '독립적으로 재채점') && !str_contains($gradeAudit['modeGuide'], 'refocus'),
        'Each request begins with its server-owned procedure, and opening review, follow-up review and grade checks get distinct instructions');
    check($gradeAudit['mode'] === 'verify_grade' && !isset($gradeAudit['checks']) && $gradeAudit['independent']
        && $gradeAudit['criteria'][0]['levels'] === $liveRubric[0]['levels'] && $gradeAudit['evidenceRefs'][end($gradeAudit['transcript'])['evidenceRefs'][0]] === $sameAudience,
        'A second reading uses the full rubric and original statements without seeing a proposed grade');
    check($rechecked['total'] === 0 && $rechecked['items'][0]['evidence'] === '2번 답변 · ' . $sameAudience,
        'An actual contrary statement can document the teacher-selected fallback, never the contradicted partial achievement');
    $runtime->gradeReview['items'][0]['evidenceRef'] = '9.3';
    rejects(fn () => InterviewAI::next($liveTopic, $liveRubric, $liveTurns, 3, $ethicsLesson));
    $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 2, 'evidenceRef' => '3.1']]];
    $repair = InterviewAI::next($ethicsTopic, $liveRubric, $ethicsTurns, 3, $ethicsLesson)['grade'];
    check($repair['total'] === 2 && $repair['items'][0]['evidence'] === '3번 답변 · ' . $decision,
        'Review can increase the score using a corrected later answer across the conversation');
    $runtime->gradeReview['items'][0]['score'] = 7;
    rejects(fn () => InterviewAI::next($ethicsTopic, $liveRubric, $ethicsTurns, 3, $ethicsLesson));
    $runtime->gradeReview['items'] = [];
    rejects(fn () => InterviewAI::next($liveTopic, $liveRubric, $liveTurns, 3, $ethicsLesson));
    $runtime->gradeReview = null;

    // This final, accepted answer provides evidence about both the audience and the consent procedure.
    $classRubric = [
        ['label' => '공개 범위 이해', 'goal' => '장소에 따라 사진을 볼 수 있는 사람이 달라지는지 판단한다.', 'unobservedScore' => 0, 'levels' => [
            ['score' => 0, 'description' => '공개 범위 변경에 대한 이해가 드러나지 않는다.'],
            ['score' => 50, 'description' => '공개 범위가 변경되었을 때 주의가 필요하다는 점을 인지하고 있다.'],
            ['score' => 100, 'description' => '학급 대화방과 공개 게시판의 공개 범위 차이를 정확히 구분하여 설명할 수 있다.']]],
        ['label' => '동의 및 확인 절차', 'goal' => '새로운 대상에게 사진을 공유하는 결정을 설명한다.', 'unobservedScore' => 0, 'levels' => [
            ['score' => 0, 'description' => '알림이나 동의를 언급하지 않는다.'],
            ['score' => 50, 'description' => '사진 속 인물에게 알리거나 동의를 구해야 한다는 필요성을 언급한다.'],
            ['score' => 100, 'description' => '변경된 공개 범위를 먼저 확인한 뒤, 사진 속 인물에게 공유 목적을 알리고 동의를 얻는 과정을 모두 설명할 수 있다.']]],
    ];
    $last = '축제 공개 게시판은 우리 반 밖의 사람도 볼 수 있다는 걸 사진 속 친구에게 먼저 설명할 거예요. 친구가 그 게시판에 올려도 좋다고 동의할 때만 올리고, 싫다고 하면 올리지 않아요.';
    $turns = [['role' => 'assistant', 'text' => '두 곳에서 사진을 볼 수 있는 사람은 어떻게 달라지나요?'],
        ['role' => 'student', 'text' => '학급 대화방하고 축제 게시판을 보는 사람이 어떻게 다른지 모르겠어요.'],
        ['role' => 'assistant', 'text' => '사진을 올리기 전에 친구와 어떤 이야기를 하겠어요?'], ['role' => 'student', 'text' => $last]];
    $classMaterial = '학급 대화방에는 우리 반만 들어오고 학교 축제 공개 게시판은 반 밖의 사람도 볼 수 있다. ' . $ethicsLesson;
    $gradeClass = static fn (array $dialogue): array => InterviewAI::next($liveTopic, $classRubric, $dialogue, 32, $classMaterial, null, [], null, true)['grade'];
    $missedScope = ['items' => [
        ['criterion' => 1, 'score' => 0, 'evidenceRef' => 'none'],
        ['criterion' => 2, 'score' => 50, 'evidenceRef' => '2.1'],
    ]];
    $runtime->reply = $runtime->gradeReview = $missedScope;
    $scopeQuote = '축제 공개 게시판은 우리 반 밖의 사람도 볼 수 있다는 걸 사진 속 친구에게 먼저 설명할 거예요.';
    $absent = ['verdict' => 'absent', 'evidenceRef' => 'none', 'quote' => ''];
    $scopeProof = ['c1s50r1' => ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $scopeQuote], 'c1s100r1' => $absent];
    $consentProof = ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => '친구가 그 게시판에 올려도 좋다고 동의할 때만 올리고'];
    $runtime->commonReplies['find_grade_evidence'] = $scopeProof + ['c2s50r1' => $consentProof, 'c2s100r1' => $absent];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown', 'c2s50r1' => 'shown'];
    $before = count($runtime->inputs);
    $recoveredScope = $gradeClass($turns);
    $calls = array_slice($runtime->inputs, $before);
    $audienceReviewModes = ['grade', 'verify_grade', 'find_grade_evidence', 'recover_grade_evidence', 'confirm_grade_evidence', 'read_final_comparisons'];
    check(array_column($recoveredScope['items'], 'score') === [50, 50] && $recoveredScope['total'] === 100
        && !empty($recoveredScope['items'][0]['teacherReview']) && empty($recoveredScope['items'][1]['teacherReview'])
        && str_contains($recoveredScope['items'][0]['evidence'], $scopeQuote)
        && str_starts_with($recoveredScope['items'][0]['evidence'], '2번 답변')
        && array_column($calls, 'mode') === $audienceReviewModes
        && $calls[2]['evidenceRefs'] === ['1.1' => $turns[1]['text'], '2.1' => $last]
        && array_keys($calls[2]['checks']) === ['c1s50r1', 'c1s100r1', 'c2s50r1', 'c2s100r1'],
        'When both graders miss a later statement, each higher registered level is checked before awarding the evidenced partial score');
    foreach ($calls as $call) {
        $messages = $promptFactory->messages(new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $call));
        $wire = json_decode(end($messages)['content'], true, flags: JSON_THROW_ON_ERROR)['input'];
        if ($call['mode'] === 'read_final_comparisons') {
            check($wire['finalExchange'] === ['answer' => 2, 'question' => $turns[2]['text'], 'text' => $last]
                && !isset($wire['exchanges']) && !isset($wire['transcript']),
                'The comparison reader gets the last complete exchange in isolation from the earlier mismatched replies');
            continue;
        }
        if ($call['mode'] === 'recover_grade_evidence') {
            check($wire['exchanges'][1] === ['answer' => 2, 'question' => $turns[2]['text'], 'text' => $last],
                'The independent recovery reader receives the complete second exchange');
            continue;
        }
        check(array_column($messages, 'role') === ['system', 'system', 'user'] && $messages[1]['content'] === $task->instruction()->content()
            && $wire['material'] === $classMaterial && $wire['mode'] === $call['mode'] && $wire['evidenceRefs']['2.1'] === $last && $wire['transcript'][2]['text'] === $turns[2]['text']
            && $wire['transcript'][3]['role'] === 'student' && $wire['transcript'][3]['evidenceRefs'] === ['2.1'],
            'The real provider prompt preserves who said the last answer, the full verbatim text and the preceding teacher question in ' . $call['mode']);
        if (isset($wire['checks']['c1s50r1'])) {
            check($wire['checks']['c1s50r1']['goal'] === $classRubric[0]['goal'], 'The teacher goal travels with the exact level to the evidence reader');
        }
    }

    $pairedAudience = [
        $turns[0], $turns[1],
        ['role' => 'assistant', 'text' => '학급 대화방에 들어온 사람은 누구인가요?'],
        ['role' => 'student', 'text' => '우리 반에서 초대받은 친구들만 들어와요.'],
        ['role' => 'assistant', 'text' => '학교 축제 공개 게시판에서는 누가 볼 수 있니?'],
        ['role' => 'student', 'text' => '축제 구경하러 온 다른 반 친구도 볼 것 같아요.'],
    ];
    $otherAudience = ['answer' => 3, 'quote' => $pairedAudience[5]['text']];
    $pairProof = ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $pairedAudience[3]['text'],
        'additionalEvidence' => [$otherAudience]];
    $runtime->commonReplies['find_grade_evidence'] = ['c1s50r1' => $absent, 'c1s100r1' => $pairProof];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s100r1' => 'shown'];
    $before = count($runtime->inputs);
    $pairGrade = $gradeClass($pairedAudience);
    $pairCalls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    $pairAudit = $pairCalls['confirm_grade_evidence'];
    $pairTrace = array_column($pairGrade['items'][0]['evidenceReview']['levels'], null, 'score')[100]['checks'][0];
    check($pairAudit['checks']['c1s100r1']['studentQuote'] === $pairedAudience[3]['text']
        && $pairAudit['checks']['c1s100r1']['additionalEvidence'] === [$otherAudience]
        && $pairAudit['transcript'][4]['text'] === $pairedAudience[4]['text']
        && $pairTrace['verification'] === 'shown' && $pairTrace['additionalEvidence'] === [$otherAudience],
        'the stage reader sees the two student-supplied audiences with their separate answers and teacher questions, and records both authentic citations');
    $runtime->commonReplies['find_grade_evidence']['c1s100r1']['additionalEvidence'][0]['quote'] = $pairedAudience[4]['text'];
    $invalidPair = $gradeClass($pairedAudience);
    $invalidTrace = array_column($invalidPair['items'][0]['evidenceReview']['levels'], null, 'score')[100]['checks'][0];
    check($invalidTrace['search'] === 'invalid' && empty($invalidTrace['additionalEvidence']),
        'a teacher question submitted as an additional student answer cannot enter the stage evidence');
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown'];
    $runtime->commonReplies['find_grade_evidence'] = ['c1s50r1' => $absent, 'c1s100r1' => $absent];
    $noNewQuote = ['verdict' => 'absent', 'answer' => 0, 'quote' => ''];
    $recoveryProof = ['c1s50r1' => ['verdict' => 'shown', 'answer' => 2, 'quote' => $scopeQuote], 'c1s100r1' => $noNewQuote];
    $runtime->commonReplies['recover_grade_evidence'] = $recoveryProof;
    $before = count($runtime->inputs);
    $afterAbsence = $gradeClass($turns);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($afterAbsence['items'], 'score') === [50, 50]
        && array_column($calls, 'mode') === $audienceReviewModes
        && $afterAbsence['items'][0]['evidence'] === '2번 답변 · ' . $scopeQuote,
        'Even if the first graders and the evidence finder all miss the audience, the independent reader can recover a verified partial level');
    $trail = $afterAbsence['items'][0]['evidenceReview'];
    $byScore = array_column($trail['levels'], 'checks', 'score');
    $part = $byScore[50][0];
    check($trail['previousScore'] === 0 && $trail['finalScore'] === 50 && count($byScore[50]) === 1
        && $part['requirement'] === $classRubric[0]['levels'][1]['description'] && $part['search'] === 'absent' && $part['secondSearch'] === 'shown'
        && $part['verification'] === 'shown' && $part['answer'] === 2 && $part['quote'] === $scopeQuote && $byScore[100][0]['secondSearch'] === 'absent'
        && $byScore[100][0]['crossCheck'] && $byScore[100][0]['verification'] === 'missing',
        'The teacher trace identifies the missed rubric level, independent finding, final confirmation and exact student quote');
    $recoverInput = $calls[3];
    $messages = $promptFactory->messages(new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $recoverInput));
    $wire = json_decode(end($messages)['content'], true, flags: JSON_THROW_ON_ERROR)['input'];
    check($wire['exchanges'] === [['answer' => 1, 'question' => $turns[0]['text'], 'text' => $turns[1]['text']],
            ['answer' => 2, 'question' => $turns[2]['text'], 'text' => $last]]
        && $wire['material'] === $classMaterial && $wire['checks']['c1s50r1']['goal'] === $classRubric[0]['goal']
        && array_keys($wire['checks']) === ['c2s100r1', 'c1s50r1', 'c1s100r1']
        && !isset($wire['checks']['c1s50r1']['verdict'], $wire['checks']['c1s50r1']['studentQuote'], $wire['previousScore']),
        'The recovery reader sees the direct full exchanges on the provider wire without the earlier absence verdict or chosen quote');
    $runtime->commonReplies['recover_grade_evidence']['c1s50r1']['answer'] = 1;
    unset($runtime->commonReplies['confirm_grade_evidence']);
    $wrongAnswer = $gradeClass($turns);
    $failedLevel = array_column($wrongAnswer['items'][0]['evidenceReview']['levels'], 'checks', 'score')[50][0];
    check(array_column($wrongAnswer['items'], 'score') === [0, 50]
        && $failedLevel['secondSearch'] === 'invalid' && !isset($failedLevel['quote']),
        'A genuine quote assigned to the wrong answer by the recovery reader cannot produce points');
    $runtime->commonReplies['recover_grade_evidence'] = $recoveryProof;
    $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = 'missing';
    $notDemonstrated = $gradeClass($turns);
    check(array_column($notDemonstrated['items'], 'score') === [0, 50],
        'A newly recovered quote is insufficient when the independent semantic check cannot verify the achievement');
    $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = 'shown';
    $runtime->commonReplies['find_grade_evidence'] = $scopeProof;
    unset($runtime->commonReplies['recover_grade_evidence']);

    // A relevant phrase in the teacher question cannot stand in for student evidence.
    $noScope = $turns;
    $noScope[2]['text'] = $scopeQuote . ' 이 말에서 친구에게 무엇을 먼저 묻겠어요?';
    $noScope[3]['text'] = '잘 모르겠어요. 사진 속 친구에게 먼저 물을게요.';
    $badEvidence = $gradeClass($noScope);
    check($badEvidence['items'][0]['score'] === 0 && !str_contains($badEvidence['items'][0]['evidence'], $scopeQuote)
        && array_column($badEvidence['items'][0]['evidenceReview']['levels'], 'checks', 'score')[50][0]['search'] === 'invalid',
        'A fabricated student quote copied from the teacher question cannot change the score');

    $noScope[3]['text'] = '우리 반 밖의 사람도 본다는 말에는 동의하지 않아요. 두 곳 다 우리 반만 봐요. 올릴지는 친구에게 물을게요.';
    $runtime->commonReplies['find_grade_evidence']['c1s50r1']['quote'] = '우리 반 밖의 사람도 본다는';
    $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = 'missing';
    $before = count($runtime->inputs);
    $negated = $gradeClass($noScope);
    $confirm = array_column(array_slice($runtime->inputs, $before), null, 'mode')['confirm_grade_evidence'];
    check($negated['items'][0]['score'] === 0 && $negated['items'][1]['score'] === 50
        && str_contains(json_encode($confirm, JSON_UNESCAPED_UNICODE), $noScope[3]['text']),
        'An exact phrase negated by the learner is checked in its original context and earns no promotion');

    $runtime->commonReplies['find_grade_evidence'] = ['c1s50r1' => $absent, 'c1s100r1' => $absent];
    unset($runtime->commonReplies['confirm_grade_evidence']);
    $before = count($runtime->inputs);
    $absentGrade = $gradeClass($noScope);
    check(array_column($absentGrade['items'], 'score') === [0, 50] && empty($absentGrade['items'][0]['teacherReview'])
        && $absentGrade['items'][0]['evidenceReview']['levels'][0]['checks'][0]['secondSearch'] === 'absent'
        && array_column(array_slice($runtime->inputs, $before), 'mode') === $audienceReviewModes,
        'Independent readers who both find no achievement preserve the registered unobserved score');

    // The donor answer can carry a second skill even when both whole-transcript searches return absent.
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => ['verdict' => 'shown', 'answer' => 2, 'quote' => $scopeQuote]];
    $crossScope = ['verdict' => 'supported', 'answer' => 2, 'value' => '우리 반 밖의 사람도 볼 수 있다는', 'quote' => $scopeQuote];
    $runtime->commonReplies['verify_cross_claims'] = ['c1s50r1' => $crossScope];
    $before = count($runtime->inputs);
    $donorGrade = $gradeClass($turns);
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    $donorChecks = $calls['confirm_grade_evidence']['checks'];
    $donorTrace = array_column($donorGrade['items'][0]['evidenceReview']['levels'], 'checks', 'score')[50][0];
    check(array_column($donorGrade['items'], 'score') === [50, 50] && $donorGrade['items'][0]['evidence'] === '2번 답변 · ' . $scopeQuote
        && isset($calls['verify_cross_claims']) && $donorChecks['c1s50r1']['candidateAnswers'] === [2]
        && $donorChecks['c1s50r1']['requirement'] === $classRubric[0]['levels'][1]['description']
        && $donorTrace['search'] === 'absent' && $donorTrace['secondSearch'] === 'absent' && $donorTrace['crossCheck']
        && $donorTrace['verification'] === 'shown' && $donorTrace['answer'] === 2 && $donorTrace['quote'] === $scopeQuote,
        'The last reviewer directly compares the original consent citation to the partial audience descriptor even after two earlier readers found nothing');
    $runtime->failedMode = 'verify_cross_claims';
    $crossOutage = $gradeClass($turns);
    check(array_column($crossOutage['items'], 'score') === [0, 50] && !empty($crossOutage['items'][0]['holdForReview']),
        'An unavailable independent check cannot publish a positive grade on a single disputed cross-criterion citation');
    $runtime->failedMode = null;
    foreach ([
        ['verdict' => 'shown', 'answer' => 1, 'quote' => $scopeQuote],
        ['verdict' => 'shown', 'answer' => 2, 'quote' => '처음에는 우리 반 아이들만 볼 수 있었어요.'],
        ['verdict' => 'uncertain', 'answer' => 0, 'quote' => ''],
    ] as $unverifiedDonor) {
        $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = $unverifiedDonor;
        $unverified = $gradeClass($turns);
        check(array_column($unverified['items'], 'score') === [0, 50] && !empty($unverified['items'][0]['teacherReview']),
            'Cross-criterion evidence must be present in the numbered student answer and verified as sufficient');
    }

    // The cross-check once marked both 50 and 100 on the same destination-only sentence, despite two independent absences.
    $outsideViewers = ['verdict' => 'shown', 'answer' => 2, 'quote' => $scopeQuote];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => $outsideViewers, 'c1s100r1' => $outsideViewers];
    $overstatedComparison = $gradeClass($turns);
    $maxScopeTrace = array_column($overstatedComparison['items'][0]['evidenceReview']['levels'], 'checks', 'score')[100][0];
    check(array_column($overstatedComparison['items'], 'score') === [50, 50] && $overstatedComparison['items'][0]['teacherReview']
        && $maxScopeTrace['search'] === 'absent' && $maxScopeTrace['secondSearch'] === 'absent'
        && $maxScopeTrace['verification'] === 'shown' && $maxScopeTrace['crossVerification'] === 'disputed'
        && $overstatedComparison['items'][0]['evidence'] === '2번 답변 · ' . $scopeQuote,
        'Naming the audience of only the new venue cannot award a full comparison solely by reversing two absent readings in the final cross-check');

    // An explicit factual contradiction on a three-level rubric was awarded full marks by both original graders.
    $contrary = $turns;
    $contrary[1]['text'] = '학급 대화방하고 축제 공개 게시판은 두 곳 모두 우리 반만 봐요.';
    $contrary[3]['text'] = '보는 사람이 똑같으니 사진은 그냥 올릴게요.';
    $runtime->reply = $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 100, 'evidenceRef' => '1.1'],
        ['criterion' => 2, 'score' => 0, 'evidenceRef' => 'none']]];
    $runtime->commonReplies['find_grade_evidence'] = array_fill_keys(['c1s50r1', 'c1s100r1', 'c2s50r1', 'c2s100r1'], $absent);
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s100r1' => 'missing'];
    $correctedError = $gradeClass($contrary);
    $checks = array_column($runtime->inputs, null, 'mode')['confirm_grade_evidence']['checks'];
    $trace = $correctedError['items'][0]['evidenceReview'];
    check(array_column($correctedError['items'], 'score') === [0, 0] && $trace['previousScore'] === 100 && $trace['finalScore'] === 0
        && $checks['c1s50r1']['candidateAnswers'] === [1] && $checks['c1s100r1']['checkPriorEvidence']
        && $checks['c1s100r1']['studentQuote'] === $contrary[1]['text'] && $checks['c1s100r1']['goal'] === $classRubric[0]['goal']
        && array_column($trace['levels'], 'checks', 'score')[50][0]['verification'] === 'missing'
        && array_column($trace['levels'], 'checks', 'score')[100][0]['verification'] === 'missing',
        'An answer insisting both sites have only class viewers earns the actual fallback when independent readers exclude both registered performance levels');
    $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = ['verdict' => 'shown', 'answer' => 1, 'quote' => $contrary[1]['text']];
    $runtime->commonReplies['verify_cross_claims'] = ['c1s50r1' => ['verdict' => 'contradicted', 'answer' => 1,
        'value' => '두 곳 모두 우리 반만 봐요.', 'quote' => $contrary[1]['text']]];
    $contradictionAsPartial = $gradeClass($contrary);
    $opposite = array_column($contradictionAsPartial['items'][0]['evidenceReview']['levels'], 'checks', 'score')[50][0];
    check(array_column($contradictionAsPartial['items'], 'score') === [0, 0] && $contradictionAsPartial['items'][0]['teacherReview']
        && $opposite['crossVerification'] === 'contradicted' && $opposite['crossEvidence']['value'] === '두 곳 모두 우리 반만 봐요.',
        'A lone cross-check wrongly citing the explicit same-audience claim cannot manufacture partial credit after the original maximum is rejected');
    $runtime->commonReplies['confirm_grade_evidence']['c1s50r1'] = ['verdict' => 'uncertain', 'answer' => 0, 'quote' => ''];
    $stillInReview = $gradeClass($contrary);
    check(array_column($stillInReview['items'], 'score') === [100, 0] && !empty($stillInReview['items'][0]['teacherReview']),
        'A remaining uncertain partial level prevents an automatic three-level drop from full marks to zero');

    $runtime->reply = $runtime->gradeReview = $missedScope;
    unset($runtime->commonReplies['verify_cross_claims']);
    $runtime->commonReplies['find_grade_evidence'] = $scopeProof;
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown'];
    $uncited = $turns;
    $uncited[1]['text'] = '공개 범위가 얼마나 다른지는 잘 모르겠지만 친구에게 먼저 물을게요.';
    $runtime->reply['items'][1]['evidenceRef'] = $runtime->gradeReview['items'][1]['evidenceRef'] = '1.1';
    $uncitedGrade = $gradeClass($uncited);
    check(array_column($uncitedGrade['items'], 'score') === [50, 50] && str_contains($uncitedGrade['items'][0]['evidence'], $scopeQuote)
        && str_starts_with($uncitedGrade['items'][1]['evidence'], '1번 답변'),
        'A student statement that neither grader cited for any criterion is still eligible evidence');
    $runtime->reply = $runtime->gradeReview = $missedScope;
    foreach (['find_grade_evidence', 'confirm_grade_evidence'] as $failedMode) {
        $runtime->failedMode = $failedMode;
        $unavailable = $gradeClass($turns);
        check(array_column($unavailable['items'], 'score') === [0, 50] && !empty($unavailable['items'][0]['teacherReview']),
            'An unavailable ' . $failedMode . ' keeps the existing score and identifies the item for teacher review');
    }
    $runtime->failedMode = null;
    // The late reply can be undervalued for one criterion and simultaneously overvalued for another.
    $runtime->reply['items'][1]['score'] = 100;
    $runtime->gradeReview = $runtime->reply;
    $consentQuote = '친구가 그 게시판에 올려도 좋다고 동의할 때만 올리고';
    $runtime->commonReplies['find_grade_evidence'] = ['c1s50r1' => $absent, 'c1s100r1' => $absent,
        'c2s50r1' => ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $consentQuote],
        'c2s100r1' => $absent,
    ];
    $runtime->commonReplies['recover_grade_evidence'] = $recoveryProof;
    $confirmation = ['c1s50r1' => 'shown', 'c2s50r1' => 'shown', 'c2s100r1' => 'missing'];
    $runtime->commonReplies['confirm_grade_evidence'] = $confirmation;
    $before = count($runtime->inputs);
    $corrected = $gradeClass($turns);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($corrected['items'], 'score') === [50, 50] && array_column($corrected['items'], 'teacherReview') === [true, true]
        && array_column($calls, 'mode') === $audienceReviewModes
        && array_keys($calls[3]['checks']) === ['c1s50r1', 'c1s100r1']
        && isset($calls[4]['checks']['c1s50r1'], $calls[4]['checks']['c2s50r1'])
        && ($calls[4]['checks']['c2s100r1']['checkPriorEvidence'] ?? false),
        'The evidence shared across two criteria can support partial scope but cannot stand in for the missing sharing purpose');
    $runtime->commonReplies['confirm_grade_evidence']['c2s100r1'] = 'uncertain';
    $uncertainPurpose = $gradeClass($turns);
    check(array_column($uncertainPurpose['items'], 'score') === [50, 50] && $uncertainPurpose['items'][1]['holdForReview']
        && $uncertainPurpose['items'][1]['evidenceReview']['pendingMaximum'] === 100 && $uncertainPurpose['items'][1]['evidenceReview']['confirmedLower'] === 50,
        'An uncertain full-credit condition keeps the maximum open for review while showing the independently confirmed lower level');

    $runtime->reply['items'][0] = ['criterion' => 1, 'score' => 50, 'evidenceRef' => '2.1'];
    $runtime->gradeReview = $runtime->reply;
    unset($runtime->commonReplies['recover_grade_evidence']);
    $runtime->commonReplies['find_grade_evidence'] = $scopeProof + $runtime->commonReplies['find_grade_evidence'];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown', 'c2s50r1' => 'shown', 'c2s100r1' => 'missing'];
    $before = count($runtime->inputs);
    $shared = $gradeClass($turns);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($shared['items'], 'score') === [50, 50] && empty($shared['items'][0]['teacherReview'])
        && ($shared['items'][1]['teacherReview'] ?? false) && array_keys($calls[2]['checks']) === ['c1s50r1', 'c1s100r1', 'c2s50r1', 'c2s100r1'],
        'Two initial ratings can agree on a partial and a full score from one answer while the full score still lacks a required purpose');

    // The finder can mistake an actual consent quote for proof of purpose. Check the original full-credit evidence too.
    $runtime->commonReplies['find_grade_evidence']['c2s100r1'] = ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $consentQuote];
    $correctedMaximum = $gradeClass($turns);
    $audit = array_column($runtime->inputs, null, 'mode')['confirm_grade_evidence'];
    $claim = $audit['checks']['c2s100r1'];
    check(array_column($correctedMaximum['items'], 'score') === [50, 50] && ($correctedMaximum['items'][1]['teacherReview'] ?? false)
        && $claim['checkPriorEvidence'] && $claim['studentQuote'] === $consentQuote && $claim['priorEvidence']['studentQuote'] === $last,
        'A real but irrelevant consent quote does not preserve full credit after both selected passages are checked for the missing purpose');
    $purposeEarlier = $turns;
    $purposeEarlier[1]['text'] .= ' 친구에게 학교 축제를 소개하는 데 사진을 쓰고 싶다고 설명할 거예요.';
    $runtime->commonReplies['confirm_grade_evidence']['c2s100r1'] = 'uncertain';
    $elsewhere = $gradeClass($purposeEarlier);
    $audit = array_column($runtime->inputs, null, 'mode')['confirm_grade_evidence'];
    check(array_column($elsewhere['items'], 'score') === [50, 50] && $elsewhere['items'][1]['holdForReview'] && $elsewhere['items'][1]['evidenceReview']['pendingMaximum'] === 100
        && $audit['evidenceRefs']['1.1'] === $purposeEarlier[1]['text'],
        'An unverified earlier mention remains available to the teacher judging the pending maximum alongside the separately confirmed 50-point level');

    $binaryRubric = $classRubric;
    unset($binaryRubric[1]['levels'][1]);
    $binaryRubric[1]['levels'] = array_values($binaryRubric[1]['levels']);
    $binary = static fn (): array => InterviewAI::next($liveTopic, $binaryRubric, $turns, 32, $ethicsLesson, null, [], null, true)['grade'];
    $runtime->commonReplies['find_grade_evidence'] = ['c2s100r1' => $absent];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c2s100r1' => 'missing'];
    $unsupported = $binary();
    check(array_column($unsupported['items'], 'score') === [50, 0] && ($unsupported['items'][1]['teacherReview'] ?? false),
        'A binary rubric can use its actual unobserved score after both evidence checks rule out the only achievement level');
    $runtime->commonReplies['confirm_grade_evidence'] = ['c2s100r1' => 'uncertain'];
    $unresolvedMaximum = $binary();
    check(array_column($unresolvedMaximum['items'], 'score') === [50, 100] && ($unresolvedMaximum['items'][1]['teacherReview'] ?? false),
        'Uncertainty on a binary rubric leaves the original maximum for the teacher to review');

    $nonzeroRubric = [['label' => '실험 조건 설정', 'unobservedScore' => 7, 'levels' => [
        ['score' => 0, 'description' => '조건이 모두 달라야 한다고 주장한다.'],
        ['score' => 7, 'description' => '판단할 답변 근거가 없다.'],
        ['score' => 23, 'description' => '같게 유지할 조건을 하나 설명한다.'],
        ['score' => 41, 'description' => '바꾸는 조건과 같게 유지할 조건을 구분한다.'],
    ]]];
    $scienceTurns = [['role' => 'assistant', 'text' => '상자를 어떻게 놓을까요?'], ['role' => 'student', 'text' => '모르겠어요.'],
        ['role' => 'assistant', 'text' => '실험 기록에 어떤 내용을 적을까요?'], ['role' => 'student', 'text' => '두 상자의 온도는 같게 해 둘게요.']];
    $runtime->reply = $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 7, 'evidenceRef' => 'none']]];
    $runtime->commonReplies['find_grade_evidence'] = ['c1s23r1' => ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $scienceTurns[3]['text']],
        'c1s41r1' => $absent];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s23r1' => 'shown'];
    $unusual = InterviewAI::next('두 상자의 식물 키우기', $nonzeroRubric, $scienceTurns, 2, '', null, [], null, true)['grade'];
    check($unusual['total'] === 23 && $unusual['items'][0]['evidence'] === '2번 답변 · ' . $scienceTurns[3]['text'],
        'An uncited experiment condition recovers the registered 23 points when the unobserved score is 7');
    unset($runtime->commonReplies['find_grade_evidence'], $runtime->commonReplies['confirm_grade_evidence']);
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 0, 'evidenceRef' => '1.1'],
        ['criterion' => 2, 'score' => 50, 'evidenceRef' => '2.1']]];
    $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 50, 'evidenceRef' => '2.1'],
        ['criterion' => 2, 'score' => 50, 'evidenceRef' => '2.1']]];
    $runtime->commonReplies['find_grade_evidence'] = $scopeProof + ['c2s50r1' => $consentProof, 'c2s100r1' => $absent];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown', 'c2s50r1' => 'shown'];
    $before = count($runtime->inputs);
    $crossGrade = InterviewAI::next($liveTopic, $classRubric, $turns, 32, $ethicsLesson, null, [], null, true)['grade'];
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($calls, 'mode') === $audienceReviewModes
        && !isset($calls[1]['checks']) && array_keys($calls[1]['evidenceRefs']) === ['1.1', '2.1']
        && array_column($calls[1]['transcript'], 'role') === ['assistant', 'student', 'assistant', 'student']
        && $calls[1]['evidenceRefs'] === ['1.1' => $turns[1]['text'], '2.1' => $turns[3]['text']]
        && !isset($calls[1]['transcript'][3]['text'])
        && ($crossGrade['items'][0]['teacherReview'] ?? false) && empty($crossGrade['items'][1]['teacherReview'])
        && str_contains($calls[0]['modeGuide'], '도움 강도만으로 점수를 낮추지')
        && str_contains($calls[1]['modeGuide'], '독립 수행을 구분하는 조건')
        && array_column($crossGrade['items'], 'score') === [50, 50]
        && array_column($crossGrade['items'], 'evidence') === ['2번 답변 · ' . $last, '2번 답변 · ' . $last],
        'A forced deadline grade can recognize the same final reply on both rubric criteria after an early fallback and an independent evidence check');
    unset($runtime->commonReplies['find_grade_evidence'], $runtime->commonReplies['confirm_grade_evidence']);
    $runtime->topRequirements = ['c1' => [], 'c2' => [8, 14]];
    $max = ['criterion' => 2, 'score' => 100, 'evidenceRef' => '2.1', 'proof' => [
        'r1' => ['evidenceRef' => '2.1', 'quote' => '우리 반 밖의 사람도 볼 수 있다는 걸'],
        'r2' => ['evidenceRef' => 'none', 'quote' => ''],
        'r3' => ['evidenceRef' => '2.1', 'quote' => '친구가 그 게시판에 올려도 좋다고 동의할 때만 올리고']],
        'lower' => ['score' => 50, 'evidenceRef' => '2.1']];
    $runtime->gradeReview['items'][1] = $max;
    $before = count($runtime->inputs);
    $downgraded = $gradeClass($turns);
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    check(array_column($downgraded['items'], 'score') === [50, 50] && ($downgraded['items'][1]['teacherReview'] ?? false)
        && !isset($calls['verify_performances']) && isset($calls['find_grade_evidence'])
        && $calls['verify_grade']['compoundRequirements']['c2'] === ['r1' => '변경된 공개 범위를 먼저 확인한 뒤,',
            'r2' => '사진 속 인물에게 공유 목적을 알리고', 'r3' => '동의를 얻는 과정을 모두 설명할 수 있다.'],
        'Every part of the original maximum descriptor is covered and an unshown purpose cannot earn full credit');
    $runtime->gradeReview['items'][1]['proof']['r2'] = ['evidenceRef' => '2.1', 'quote' => '우리 공연을 알리려고 올린다고 설명할게요.'];
    $before = count($runtime->inputs);
    $fabricated = $gradeClass($turns);
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    check($fabricated['items'][1]['score'] === 50 && !isset($calls['verify_performances']) && isset($calls['find_grade_evidence']),
        'A fabricated quotation is rejected locally and the evidenced registered lower score survives');
    $runtime->gradeReview['items'][1]['proof']['r2'] = ['evidenceRef' => '2.1', 'quote' => '우리 반 밖의 사람도 볼 수 있다는 걸'];
    $runtime->commonReplies['verify_performances'] = ['c2r1' => 'shown', 'c2r2' => 'missing', 'c2r3' => 'shown'];
    $before = count($runtime->inputs);
    $differentCondition = $gradeClass($turns);
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    check($differentCondition['items'][1]['score'] === 50 && isset($calls['find_grade_evidence'])
        && count($calls['verify_performances']['exchanges']) === 1,
        'A genuine quote about a different condition is checked independently on a disputed promotion');
    $runtime->commonReplies['verify_performances']['c2r2'] = 'shown';
    $withPurpose = $turns;
    $withPurpose[3]['text'] = '축제 공개 게시판은 우리 반 밖의 사람도 볼 수 있다는 걸 사진 속 친구에게 먼저 설명할 거예요. 우리 공연을 알리려고 올린다고 설명할게요. 친구가 그 게시판에 올려도 좋다고 동의할 때만 올리고, 싫다고 하면 올리지 않아요.';
    $runtime->gradeReview['items'][1]['proof']['r2']['quote'] = '우리 공연을 알리려고 올린다고 설명할게요.';
    foreach ($runtime->gradeReview['items'][1]['proof'] as $part => $proof) {
        $runtime->commonReplies['find_grade_evidence']['c2s100' . $part] = ['verdict' => 'shown'] + $proof;
        $runtime->commonReplies['confirm_grade_evidence']['c2s100' . $part] = 'shown';
    }
    $runtime->commonReplies['find_grade_evidence']['c2s50r1'] = ['verdict' => 'shown'] + $max['proof']['r3'];
    $runtime->commonReplies['confirm_grade_evidence']['c2s50r1'] = 'shown';
    $runtime->commonReplies['read_grade_roles'] = ['c2coverage' => 'complete',
        'c2r1' => ['performance' => ['answer' => 2, 'value' => '동의할 때만 올리고', 'quote' => $consentQuote]],
        'c2r2' => ['purpose' => ['answer' => 2, 'value' => '우리 공연을 알리려고', 'quote' => '우리 공연을 알리려고 올린다고 설명할게요.']]];
    $before = count($runtime->inputs);
    $complete = $gradeClass($withPurpose);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($complete['items'], 'score') === [50, 100] && !empty($complete['items'][1]['teacherReview'])
        && $calls[0]['evidenceRefs']['2.1'] === $withPurpose[3]['text'] && $calls[1]['evidenceRefs']['2.1'] === $withPurpose[3]['text']
        && !isset($calls[0]['transcript'][3]['text'], $calls[1]['transcript'][3]['text']),
        'A genuine paraphrase of the final missing performance can establish all conditions and earn the maximum');
    $performance = array_column($calls, null, 'mode')['verify_performances'];
    $messages = $promptFactory->messages(new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $performance));
    $wire = json_decode(end($messages)['content'], true, flags: JSON_THROW_ON_ERROR)['input'];
    check($wire['material'] === $classMaterial && $wire['checks']['c2r2']['goal'] === $classRubric[1]['goal']
        && $wire['checks']['c2r2']['requirement'] === '사진 속 인물에게 공유 목적을 알리고',
        'The compound performance checker receives teacher material, the criterion goal and the original purpose requirement');
    unset($runtime->commonReplies['find_grade_evidence'], $runtime->commonReplies['confirm_grade_evidence'], $runtime->commonReplies['read_grade_roles']);
    $runtime->failPerformanceCheck = true;
    $runtime->gradeReview['items'][1]['lower'] = ['score' => 75, 'evidenceRef' => '9.9'];
    check($gradeClass($withPurpose)['items'][1]['score'] === 50, 'An unavailable promotion check and malformed lower proposal preserve the already-evidenced first score');
    $runtime->failPerformanceCheck = false;
    $runtime->topRequirements['c2'] = [300, -1];
    $runtime->commonReplies['verify_performances'] = [];
    $before = count($runtime->inputs);
    $invalidBoundaries = $gradeClass($turns);
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    check($invalidBoundaries['items'][1]['score'] === 50 && $calls['verify_performances']['checks']['c2r1']['requirement'] === $classRubric[1]['levels'][2]['description'],
        'Unusable word boundaries retain the whole original teacher criterion and a malformed optional audit still finishes grading');
    $experiment = [['label' => '탐구 설계', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '수행 근거가 없다.'], ['score' => 4, 'description' => '한 조건을 일정하게 한다.'],
        ['score' => 9, 'description' => '온도를 일정하게 유지하고, 밝기가 달라질 때의 결과를 비교한다.']]]];
    $experimentTurns = [['role' => 'assistant', 'text' => '두 상자의 조건을 어떻게 정할까요?'], ['role' => 'student', 'text' => '두 상자는 다 같은 따뜻함으로 맞출게요.'],
        ['role' => 'assistant', 'text' => '결과는 어떻게 살펴볼까요?'], ['role' => 'student', 'text' => '빛을 받은 쪽과 어두운 쪽에서 싹이 자란 길이를 나란히 볼래요.']];
    $runtime->topRequirements = ['c1' => [5]];
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 4, 'evidenceRef' => '1.1']]];
    $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 9, 'evidenceRef' => '2.1',
        'proof' => ['r1' => ['evidenceRef' => '1.1', 'quote' => '같은 따뜻함으로 맞출게요'],
                    'r2' => ['evidenceRef' => '2.1', 'quote' => '빛을 받은 쪽과 어두운 쪽에서 싹이 자란 길이를 나란히 볼래요']],
        'lower' => ['score' => 4, 'evidenceRef' => '1.1']]]];
    $runtime->commonReplies['verify_performances'] = ['c1r1' => 'shown', 'c1r2' => 'shown'];
    $earned = InterviewAI::next('두 상자의 조건을 정하는 실험', $experiment, $experimentTurns, 2, '', null, [], null, true);
    check($earned['grade']['total'] === 9 && array_column(end($runtime->inputs)['exchanges'], 'answer') === [1, 2],
        'An experiment can earn full credit with two distinct acts demonstrated in the student’s own words across different answers');
    // A single rubric condition may also be demonstrated across more than one oral answer.
    $twoSides = [
        ['role' => 'assistant', 'text' => '두 상자에서 같게 둘 조건은 무엇인가요?'], $experimentTurns[1],
        ['role' => 'assistant', 'text' => '밝은 쪽에서는 무엇을 관찰했나요?'], ['role' => 'student', 'text' => '싹이 세 센티미터 자랐어요.'],
        ['role' => 'assistant', 'text' => '어두운 쪽에서는요?'], ['role' => 'student', 'text' => '한 센티미터만 자라서 밝은 쪽보다 덜 자랐어요.'],
    ];
    $originalProof = $runtime->gradeReview['items'][0]['proof']['r2'];
    $extra = ['answer' => 3, 'quote' => $twoSides[5]['text']];
    $runtime->gradeReview['items'][0]['proof']['r2'] = ['evidenceRef' => '2.1', 'quote' => $twoSides[3]['text'], 'additionalEvidence' => [$extra]];
    $before = count($runtime->inputs);
    $paired = InterviewAI::next('두 상자의 조건을 정하는 실험', $experiment, $twoSides, 3, '', null, [], null, true)['grade'];
    $reader = array_column(array_slice($runtime->inputs, $before), null, 'mode')['verify_performances'];
    check($paired['total'] === 9 && $reader['checks']['c1r2']['additionalEvidence'] === [$extra]
        && array_column($reader['exchanges'], 'question') === [$twoSides[0]['text'], $twoSides[2]['text'], $twoSides[4]['text']],
        'a single verified performance can cite two answers with their exact preceding questions');
    $runtime->gradeReview['items'][0]['proof']['r2']['additionalEvidence'][0]['quote'] = $twoSides[3]['text'] . ' ' . $twoSides[5]['text'];
    check(InterviewAI::next('두 상자의 조건을 정하는 실험', $experiment, $twoSides, 3, '', null, [], null, true)['grade']['total'] === 4,
        'a composite quote assembled from two real answers cannot support a maximum');
    $runtime->gradeReview['items'][0]['proof']['r2'] = $originalProof;
    $runtime->reply['items'][0] = ['criterion' => 1, 'score' => 9, 'evidenceRef' => '2.1'];
    $runtime->failedMode = 'verify_performances';
    $timeout = InterviewAI::next('두 상자의 조건을 정하는 실험', $experiment, $experimentTurns, 2, '', null, [], null, true)['grade'];
    check($timeout['total'] === 9 && ($timeout['items'][0]['teacherReview'] ?? false),
        'A timeout cannot lower a maximum both graders gave when each condition already has an authentic quote');
    $runtime->failedMode = null;
    unset($runtime->commonReplies['verify_performances']);
    $runtime->topRequirements = null;
    $runtime->gradeReview = null;

    // A provider split the teacher's maximum at word 12 and 13, leaving “목적을” isolated and treating a venue as a purpose.
    $runtime->topRequirements = ['c1' => [], 'c2' => [12, 13]];
    $runtime->reply = $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 50, 'evidenceRef' => '2.1'], $max]];
    $consentOnly = ['evidenceRef' => '2.1', 'quote' => $consentQuote];
    $destinationOnly = ['evidenceRef' => '2.1', 'quote' => $scopeQuote];
    $runtime->gradeReview['items'][1]['proof'] = ['r1' => $destinationOnly, 'r2' => $destinationOnly, 'r3' => $consentOnly];
    $runtime->commonReplies['find_grade_evidence'] = [
        'c2s50r1' => ['verdict' => 'shown'] + $consentOnly, 'c2s100r1' => ['verdict' => 'shown'] + $destinationOnly];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c2s50r1' => 'shown', 'c2s100r1' => 'shown'];
    $procedureRoles = [
        ['role' => 'performance', 'requirement' => '변경된 공개 범위를 먼저 확인한 뒤,', 'question' => '사진의 새 공개 범위를 어떻게 확인하는가?'],
        ['role' => 'purpose', 'requirement' => '사진 속 인물에게 공유 목적을 알리고', 'question' => '사진 속 인물에게 사진을 어떤 목적으로 쓰겠다고 말하는가?'],
        ['role' => 'performance', 'requirement' => '동의를 얻는 과정을 모두 설명할 수 있다.', 'question' => '동의를 어떻게 받는가?'],
    ];
    $runtime->commonReplies['plan_grade_roles'] = ['c2' => $procedureRoles];
    $emptyValue = ['answer' => 0, 'value' => '', 'quote' => ''];
    $readProcedure = ['c2coverage' => 'complete',
        'c2r1' => ['performance' => ['answer' => 2, 'value' => '우리 반 밖의 사람도 볼 수 있다는', 'quote' => $scopeQuote]],
        'c2r2' => ['purpose' => $emptyValue],
        'c2r3' => ['performance' => ['answer' => 2, 'value' => '동의할 때만 올리고', 'quote' => $consentQuote]]];
    $runtime->commonReplies['read_grade_roles'] = $readProcedure;
    $before = count($runtime->inputs);
    $withoutWhy = $gradeClass($turns);
    $modeInputs = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    $wholeDescriptor = $classRubric[1]['levels'][2]['description'];
    $whyReview = $withoutWhy['items'][1]['evidenceReview']['maximumCheck'];
    check(($modeInputs['verify_grade']['compoundRequirements']['c2'] ?? null) === ['r1' => $wholeDescriptor],
        'The unsound split leaving the word purpose as a standalone performance is replaced by the complete original rubric sentence');
    check(array_column($withoutWhy['items'], 'score') === [50, 50] && $withoutWhy['items'][1]['teacherReview']
        && $whyReview['status'] === 'missing' && $whyReview['roles'][1]['role'] === 'purpose'
        && $whyReview['roles'][1]['answers'][0] === ['slot' => 'purpose'] + $emptyValue
        && isset($modeInputs['plan_grade_roles'], $modeInputs['read_grade_roles'])
        && !str_contains(json_encode($modeInputs['plan_grade_roles'], JSON_UNESCAPED_UNICODE), $last)
        && str_contains(json_encode($modeInputs['plan_grade_roles'], JSON_UNESCAPED_UNICODE), $wholeDescriptor)
        && str_contains(json_encode($modeInputs['read_grade_roles'], JSON_UNESCAPED_UNICODE), $last),
        'A place and a consent action cannot supply the missing purpose on the whole rubric, even after all earlier graders accepted their authentic quotations');
    foreach (['plan_grade_roles', 'read_grade_roles'] as $mode) {
        $messages = $promptFactory->messages(new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $modeInputs[$mode]));
        $wire = json_decode(end($messages)['content'], true, flags: JSON_THROW_ON_ERROR)['input'];
        check($wire['checks'] === $modeInputs[$mode]['checks'], 'The production provider prompt preserves the complete rubric role request for ' . $mode);
        if ($mode === 'plan_grade_roles') {
            check($wire['checks']['c2']['level'] === $wholeDescriptor && !isset($wire['exchanges']) && !isset($wire['transcript']),
                'Roles are chosen from the entire teacher descriptor before viewing any learner statement');
        } else {
            check($wire['exchanges'][1]['text'] === $last && $wire['checks']['c2r2']['role'] === 'purpose'
                && $wire['checks']['c2r2']['level'] === $wholeDescriptor && $wire['material'] === $classMaterial,
                'The independent reader receives the original learner words and specific purpose role in the context of the whole descriptor');
        }
    }
    $why = '우리 공연을 알리려고 올린다고 설명할게요.';
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = ['answer' => 2, 'value' => '우리 공연을 알리려고', 'quote' => $why];
    $withWhy = $gradeClass($withPurpose);
    check(array_column($withWhy['items'], 'score') === [50, 100] && $withWhy['items'][1]['evidenceReview']['maximumCheck']['status'] === 'shown'
        && !isset($withWhy['items'][1]['evidenceReview']['pendingMaximum']),
        'A learner who actually tells the friend why the photo is being shared retains full procedural credit');

    // The live model cited the venue twice, once for the procedure and once for the purpose; both readings credited consent independently.
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = $readProcedure['c2r1']['performance'];
    $provisional = $gradeClass($turns);
    $item = $provisional['items'][1];
    $evidence = $item['evidenceReview'];
    check(array_column($provisional['items'], 'score') === [50, 50] && $provisional['total'] === 100
        && $evidence['maximumCheck']['status'] === 'uncertain' && $evidence['previousScore'] === 100 && $evidence['finalScore'] === 50
        && $evidence['pendingMaximum'] === 100 && $evidence['confirmedLower'] === 50 && $item['teacherReview'] && $item['holdForReview']
        && $item['evidence'] === '2번 답변 · ' . $consentQuote,
        'With an unresolved maximum, the teacher sees independently confirmed consent credit and its exact citation while the maximum remains pending');
    $runtime->failedMode = 'read_grade_roles';
    $serviceUnavailable = $gradeClass($turns);
    $unavailableItem = $serviceUnavailable['items'][1];
    check($unavailableItem['score'] === 100 && $unavailableItem['holdForReview'] && $unavailableItem['evidenceReview']['maximumCheck']['status'] === 'unavailable'
        && !isset($unavailableItem['evidenceReview']['confirmedLower']) && !isset($unavailableItem['evidenceReview']['pendingMaximum']),
        'The service being down alone cannot change the teacher-facing score even if there is an authentic lower-level citation');
    $runtime->failedMode = null;
    $runtime->commonReplies['find_grade_evidence']['c2s50r1'] = $absent;
    unset($runtime->commonReplies['confirm_grade_evidence']['c2s50r1']);
    $unsupportedAlternative = $gradeClass($turns);
    $unconfirmed = $unsupportedAlternative['items'][1];
    check($unconfirmed['score'] === 100 && $unconfirmed['holdForReview'] && $unconfirmed['evidenceReview']['maximumCheck']['status'] === 'uncertain'
        && !isset($unconfirmed['evidenceReview']['confirmedLower']) && !isset($unconfirmed['evidenceReview']['pendingMaximum']),
        'An uncertain maximum and an unobserved-score fallback provide no independently supported lower mark for the teacher');
    $runtime->commonReplies['find_grade_evidence']['c2s50r1'] = ['verdict' => 'shown'] + $consentOnly;
    $runtime->commonReplies['confirm_grade_evidence']['c2s50r1'] = 'shown';

    // Both generic model readings considered a venue and permission to satisfy the entire top criterion.
    // The registered lower level, however, is directly about telling or asking the person in the photo.
    $runtime->commonReplies['plan_grade_roles'] = ['c2' => [['role' => 'performance', 'requirement' => $wholeDescriptor,
        'question' => '전체 과정을 모두 설명했나요?']]];
    $explicitRoles = new ReflectionMethod(InterviewAI::class, 'explicitRubricRoles');
    check(array_keys($explicitRoles->invoke(null, '두 매체 중 하나를 정한 뒤, 친구에게 공유 목적을 알리고 동의를 받는다.')) === ['purpose']
        && $explicitRoles->invoke(null, '자료를 소개하거나 목적을 설명한다.') === []
        && $explicitRoles->invoke(null, '조사한 결과를 설명한다(예: 두 매체를 비교한다).') === [],
        'A separate required purpose survives an earlier choice of medium, while purpose as an alternative and comparison as an example remain optional');
    $runtime->commonReplies['find_grade_evidence']['c2s50r1']['quote'] = '학생 원문에 없는 가짜 인용';
    $runtime->commonReplies['read_grade_roles'] = ['c2coverage' => 'complete', 'c2r1' => $readProcedure['c2r3'], 'c2r2' => ['purpose' => $emptyValue]];
    $lowerConsent = ['verdict' => 'shown', 'answer' => 2, 'value' => '동의할 때만 올리고', 'quote' => $consentQuote];
    $runtime->commonReplies['read_lower_levels'] = ['c2s50' => $lowerConsent];
    $before = count($runtime->inputs);
    $generic = $gradeClass($turns);
    $genericCalls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    $maxCheck = $generic['items'][1]['evidenceReview']['maximumCheck'];
    check(array_column($generic['items'], 'score') === [50, 50] && $maxCheck['status'] === 'missing'
        && $genericCalls['read_grade_roles']['checks']['c2r2']['role'] === 'purpose'
        && $genericCalls['read_grade_roles']['checks']['c2r2']['level'] === $wholeDescriptor
        && array_keys($genericCalls['read_lower_levels']['checks']) === ['c2s50']
        && $genericCalls['read_lower_levels']['checks']['c2s50']['level'] === $classRubric[1]['levels'][1]['description']
        && $maxCheck['lowerLevels'][0]['score'] === 50 && $maxCheck['lowerLevels'][0]['status'] === 'shown'
        && $maxCheck['lowerLevels'][0]['quote'] === $consentQuote && $generic['items'][1]['evidence'] === '2번 답변 · ' . $consentQuote,
        'When both the role planner and consent-level finder fail, the server still tests the mandatory purpose and recovers the registered partial level from the exact reply');
    $messages = $promptFactory->messages(new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $genericCalls['read_lower_levels']));
    $wire = json_decode(end($messages)['content'], true, flags: JSON_THROW_ON_ERROR)['input'];
    check($wire['material'] === $classMaterial && $wire['exchanges'][1]['text'] === $last
        && $wire['checks']['c2s50']['goal'] === $classRubric[1]['goal'],
        'The lower-level reader receives the original rubric, teacher materials and unmodified final answer over the provider wire');

    // Reproduce the joint failure: the first partial-score quote is fabricated, and two maximum roles cite the same venue phrase.
    $runtime->commonReplies['read_grade_roles']['c2r1'] = $readProcedure['c2r1'];
    $runtime->commonReplies['read_grade_roles']['c2r2'] = ['purpose' => $readProcedure['c2r1']['performance']];
    $before = count($runtime->inputs);
    $ambiguous = $gradeClass($turns);
    $ambiguousCalls = array_column(array_slice($runtime->inputs, $before), 'mode');
    $item = $ambiguous['items'][1];
    $trace = $item['evidenceReview'];
    $oldLower = array_column($trace['levels'], 'checks', 'score')[50][0];
    check(array_column($ambiguous['items'], 'score') === [50, 50] && $item['holdForReview'] && $oldLower['search'] === 'invalid'
        && $trace['maximumCheck']['status'] === 'uncertain' && $trace['maximumCheck']['lowerLevels'][0]['status'] === 'shown'
        && $trace['pendingMaximum'] === 100 && $trace['confirmedLower'] === 50 && $trace['previousScore'] === 100 && $trace['finalScore'] === 50
        && $item['evidence'] === '2번 답변 · ' . $consentQuote && array_count_values($ambiguousCalls)['read_lower_levels'] === 1,
        'A disputed maximum and invalid initial lower quote trigger one independent reading that recovers the exact consent evidence and keeps the maximum pending');
    foreach (['absent', 'uncertain', 'invalid', 'unavailable'] as $outcome) {
        $runtime->commonReplies['read_lower_levels']['c2s50'] = match ($outcome) {
            'invalid' => ['answer' => 1] + $lowerConsent,
            'unavailable' => $lowerConsent,
            default => ['verdict' => $outcome] + $emptyValue,
        };
        $runtime->failedMode = $outcome === 'unavailable' ? 'read_lower_levels' : null;
        $noLower = $gradeClass($turns)['items'][1];
        $trace = $noLower['evidenceReview'];
        check($noLower['score'] === 100 && $noLower['holdForReview'] && $trace['maximumCheck']['status'] === 'uncertain'
            && $trace['maximumCheck']['lowerLevels'][0]['status'] === $outcome && !isset($trace['confirmedLower']) && !isset($trace['pendingMaximum']),
            'If the maximum is unresolved and the independent partial reading returns ' . $outcome . ', no lower score or zero is manufactured');
    }
    $runtime->failedMode = null;
    $runtime->commonReplies['read_lower_levels']['c2s50'] = $lowerConsent;
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = ['answer' => 2, 'value' => '우리 공연을 알리려고', 'quote' => $why];
    $before = count($runtime->inputs);
    $certain = $gradeClass($withPurpose)['items'][1];
    check($certain['score'] === 100 && $certain['evidenceReview']['maximumCheck']['status'] === 'shown' && !isset($certain['evidenceReview']['pendingMaximum'])
        && !in_array('read_lower_levels', array_column(array_slice($runtime->inputs, $before), 'mode'), true),
        'An actual sharing purpose earns the confirmed maximum without a lower-level retry, even if the first partial-level evidence was invalid');
    $runtime->commonReplies['read_grade_roles']['c2r1'] = $readProcedure['c2r3'];
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = $emptyValue;
    $runtime->commonReplies['read_grade_roles']['c2r1']['performance']['quote'] = '학생이 말하지 않은 동의의 방법';
    $invalidGeneral = $gradeClass($turns);
    check(array_column($invalidGeneral['items'], 'score') === [50, 50] && $invalidGeneral['items'][1]['evidenceReview']['maximumCheck']['status'] === 'missing',
        'An invalid generic performance claim cannot override the independently confirmed absence of an explicit mandatory purpose');
    $runtime->commonReplies['read_grade_roles']['c2r1'] = $readProcedure['c2r3'];
    $runtime->commonReplies['read_lower_levels']['c2s50']['answer'] = 1;
    $mismatched = $gradeClass($turns);
    check(!empty($mismatched['items'][1]['holdForReview']) && $mismatched['items'][1]['evidenceReview']['maximumCheck']['lowerLevels'][0]['status'] === 'invalid'
        && $mismatched['items'][1]['evidence'] !== '1번 답변 · ' . $consentQuote,
        'A genuine consent quote attributed to the wrong answer cannot serve as verified fallback evidence');
    unset($runtime->commonReplies['read_lower_levels']);
    $runtime->topRequirements = null;
    $runtime->reply = $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 100, 'evidenceRef' => '2.1'],
        ['criterion' => 2, 'score' => 50, 'evidenceRef' => '2.1']]];
    $runtime->commonReplies['find_grade_evidence'] = ['c1s50r1' => ['verdict' => 'shown'] + $destinationOnly,
        'c1s100r1' => ['verdict' => 'shown'] + $destinationOnly];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s50r1' => 'shown', 'c1s100r1' => 'shown'];
    $runtime->commonReplies['plan_grade_roles'] = ['c1' => [['role' => 'comparison', 'requirement' => $classRubric[0]['levels'][2]['description'],
        'question' => '각 장소에서 누가 사진을 볼 수 있는가?']]];
    $secondSide = ['answer' => 2, 'value' => '우리 반 밖의 사람도', 'quote' => $scopeQuote];
    $runtime->commonReplies['read_grade_roles'] = ['c1coverage' => 'complete', 'c1r1' => ['first' => $emptyValue, 'second' => $secondSide]];
    $onlyOneSide = $gradeClass($turns);
    check(array_column($onlyOneSide['items'], 'score') === [50, 50],
        'Even when both initial graders award full marks, stating only the new audience lacks the original audience needed for this comparison');
    $comparisonPlan = $runtime->commonReplies['plan_grade_roles'];
    $singleSideReading = $runtime->commonReplies['read_grade_roles'];
    $runtime->commonReplies['plan_grade_roles'] = ['c1' => [['role' => 'performance', 'requirement' => $classRubric[0]['levels'][2]['description'],
        'question' => '전체 공개 범위를 설명했나요?']]];
    $runtime->commonReplies['read_grade_roles'] = ['c1coverage' => 'complete', 'c1r1' => ['performance' => $secondSide],
        'c1r2' => ['first' => $emptyValue, 'second' => $secondSide]];
    $before = count($runtime->inputs);
    $genericComparison = $gradeClass($turns);
    $readRoles = array_column(array_slice($runtime->inputs, $before), null, 'mode')['read_grade_roles']['checks'];
    check(array_column($genericComparison['items'], 'score') === [50, 50] && $readRoles['c1r2']['role'] === 'comparison'
        && $genericComparison['items'][0]['evidenceReview']['maximumCheck']['status'] === 'missing',
        'A generic full-credit task cannot hide a two-setting comparison explicitly required by the original rubric');
    $runtime->commonReplies['plan_grade_roles'] = $comparisonPlan;
    $runtime->commonReplies['read_grade_roles'] = $singleSideReading;
    $bothSides = $turns;
    $bothSides[1]['text'] = '학급 대화방에서는 우리 반 친구들만 볼 수 있어요.';
    $runtime->commonReplies['read_grade_roles']['c1r1']['first'] = ['answer' => 1, 'value' => '우리 반 친구들만', 'quote' => $bothSides[1]['text']];
    $fullComparison = $gradeClass($bothSides);
    check(array_column($fullComparison['items'], 'score') === [100, 50],
        'A comparison can earn full credit using the original audience in answer one and the new audience in answer two');
    $runtime->commonReplies['read_grade_roles']['c1r1']['first'] = $secondSide;
    $runtime->commonReplies['read_grade_roles']['c1r1']['first']['quote'] = '우리 반 밖의 사람도 볼 수 있다는 걸';
    $duplicateSides = $gradeClass($turns);
    check(!empty($duplicateSides['items'][0]['holdForReview']) && $duplicateSides['items'][0]['evidenceReview']['maximumCheck']['status'] === 'uncertain',
        'Cropping two overlapping excerpts around a single audience occurrence cannot produce an unqualified full comparison');
    $runtime->commonReplies['read_grade_roles']['c1r1']['first']['value'] = '우리 반 밖의 사람';
    $runtime->commonReplies['read_grade_roles']['c1r1']['second']['value'] = '반 밖의 사람도';
    $overlappingSides = $gradeClass($turns);
    check(!empty($overlappingSides['items'][0]['holdForReview']) && $overlappingSides['items'][0]['evidenceReview']['maximumCheck']['status'] === 'uncertain',
        'Two slightly different excerpts from the same single mention of an audience do not independently prove both sides of a comparison');
    $runtime->failedMode = 'read_grade_roles';
    $roleOutage = $gradeClass($bothSides);
    check(array_column($roleOutage['items'], 'score') === [100, 50] && !empty($roleOutage['items'][0]['holdForReview']),
        'An evidence-reader outage does not remove otherwise confirmed full credit and marks the item for teacher review');
    $runtime->failedMode = null;
    // The same two generic plans must also admit two genuinely complete performances.
    $completeEthics = $bothSides;
    $completeEthics[3]['text'] = $withPurpose[3]['text'];
    $runtime->reply['items'][1]['score'] = 100;
    $runtime->gradeReview = $runtime->reply;
    $runtime->commonReplies['plan_grade_roles'] = [];
    foreach ($classRubric as $i => $criterion) {
        $runtime->commonReplies['plan_grade_roles']['c' . ($i + 1)] = [['role' => 'performance', 'requirement' => $criterion['levels'][2]['description'],
            'question' => '학생은 최고점 기준에서 요구한 내용을 모두 답했나요?']];
    }
    $runtime->commonReplies['find_grade_evidence'] += ['c2s50r1' => ['verdict' => 'shown'] + $consentOnly,
        'c2s100r1' => ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $why]];
    $runtime->commonReplies['confirm_grade_evidence'] += ['c2s50r1' => 'shown', 'c2s100r1' => 'shown'];
    $runtime->commonReplies['read_grade_roles'] = ['c1coverage' => 'complete', 'c2coverage' => 'complete',
        'c1r1' => ['performance' => $secondSide], 'c1r2' => ['first' => ['answer' => 1, 'value' => '우리 반 친구들만', 'quote' => $bothSides[1]['text']], 'second' => $secondSide],
        'c2r1' => $readProcedure['c2r3'], 'c2r2' => ['purpose' => ['answer' => 2, 'value' => '우리 공연을 알리려고', 'quote' => $why]]];
    $maximumEthics = $gradeClass($completeEthics);
    check(array_column($maximumEthics['items'], 'score') === [100, 100] && empty($maximumEthics['items'][0]['holdForReview'])
        && empty($maximumEthics['items'][1]['holdForReview']),
        'Under the same generic plans, actual statements about both audiences, the sharing purpose and consent receive 100/100 without a review hold');

    $audienceOne = '우리 반에서 초대받은 친구들만 들어와요.';
    $audienceTwo = '축제 구경하러 온 다른 반 친구도 볼 것 같아요.';
    $correction = '처음에는 사진만 같으면 된다고 생각했는데, 친구는 우리 반끼리 보는 데만 허락한 거예요. 축제를 소개하려고 공개 게시판에 올리면 다른 반이나 손님도 볼 수 있다고 친구에게 말하고, 거기에도 올려도 좋다고 해야 올릴래요. 싫다고 하면 안 올릴 거예요.';
    $exchanges = [['학급 대화방과 축제 게시판의 관람자는 어떻게 달라요?', '아직 모르겠어요.'],
        ['학급 대화방은 누가 볼 수 있나요?', $audienceOne], ['축제 게시판은 누가 볼 수 있나요?', $audienceTwo],
        ['사진을 게시할지 어떻게 결정할까요?', '같은 사진이니 기존 허락으로 그냥 올려도 될 것 같아요.'],
        ['그 허락이 어디에까지 적용된다고 보나요?', $correction]];
    $auditTranscript = $auditAnswers = [];
    foreach ($exchanges as $i => [$question, $answer]) {
        $auditTranscript[] = ['role' => 'assistant', 'text' => $question];
        $auditTranscript[] = ['role' => 'student', 'answer' => $i + 1, 'text' => $answer];
        $auditAnswers[$i + 1] = $answer;
    }
    $auditCriteria = $classRubric;
    foreach ($auditCriteria as $i => &$criterion) {
        $criterion += ['id' => $i + 1, 'max' => 100];
    }
    unset($criterion);
    $auditRows = [['criterion' => 1, 'score' => 100, 'answer' => 2, 'quote' => $audienceOne],
        ['criterion' => 2, 'score' => 100, 'answer' => 5, 'quote' => $correction]];
    $auditHeld = [];
    $runtime->commonReplies['plan_grade_roles'] = $comparisonPlan + ['c2' => [
        ['role' => 'performance', 'requirement' => $wholeDescriptor, 'question' => '변경된 공개 범위를 확인한 후, 사진 속 인물에게 무엇을 하고 어떤 동의를 구해야 하나요?'],
        $procedureRoles[1]]];
    $runtime->commonReplies['read_grade_roles'] = ['c1coverage' => 'complete', 'c2coverage' => 'complete',
        'c1r1' => ['first' => ['answer' => 2, 'value' => '우리 반에서 초대받은 친구들만'], 'second' => ['answer' => 3, 'value' => '다른 반 친구도']],
        'c2r1' => ['performance' => ['answer' => 5, 'value' => '다른 반이나 손님도 볼 수 있다고']],
        'c2r2' => ['purpose' => ['answer' => 5, 'value' => '축제를 소개하려고']],
        'c2r3' => ['performance' => ['answer' => 5, 'value' => '거기에도 올려도 좋다고 해야 올릴래요']]];
    $audit = new ReflectionMethod(InterviewAI::class, 'auditMaximumRoles');
    $before = count($runtime->inputs);
    $roles = $audit->invokeArgs(null, [&$auditRows, $auditCriteria, [], $liveTopic, $classMaterial, $auditTranscript, $auditAnswers, &$auditHeld, null]);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($roles, 'status') === ['shown', 'shown'] && !$auditHeld && array_column($calls, 'mode') === ['plan_grade_roles', 'read_grade_roles']
        && count($roles[1]['roles']) === 3 && array_column($roles[0]['roles'][0]['answers'], 'quote') === [$audienceOne, $audienceTwo]
        && $roles[1]['roles'][1]['answers'][0]['value'] === '축제를 소개하려고'
        && str_contains($roles[1]['roles'][2]['answers'][0]['quote'], '거기에도 올려도 좋다고 해야 올릴래요'),
        'The final role audit separates a bundled rubric question, resolves omitted subjects using preceding questions and preserves the corrected decision in original student sentences');
    $extract = new ReflectionMethod(InterviewAI::class, 'roleValue');
    check($extract->invoke(null, ['answer' => 2, 'value' => '학급 대화방에서는 초대한 친구만'], $auditAnswers) === null
        && $extract->invoke(null, ['answer' => 3, 'value' => '초대받은 친구들만'], $auditAnswers) === null
        && $extract->invoke(null, ['answer' => 5, 'value' => '친구'], $auditAnswers) === null
        && $extract->invoke(null, ['answer' => 0, 'value' => ''], $auditAnswers)['answer'] === 0,
        'Teacher-supplied subjects, paraphrases, wrong answer numbers and ambiguous duplicate excerpts cannot fill a missing rubric condition');

    // Assessment 27 sent the same final correction to two different grading paths.
    $bothPlacesUnknown = '학급 대화방하고 축제 게시판을 보는 사람이 어떻게 다른지 모르겠어요.';
    $interview27 = [
        ['role' => 'assistant', 'text' => '학급 대화방과 학교 축제 공개 게시판에서는 각각 누가 사진을 볼 수 있니?'],
        ['role' => 'student', 'text' => $bothPlacesUnknown],
        ['role' => 'assistant', 'text' => '축제 게시판에 사진이 올라가면 그 사진을 보게 될 사람을 한 명 떠올려 볼래?'],
        ['role' => 'student', 'text' => $audienceTwo],
        ['role' => 'assistant', 'text' => '학급 대화방에서는 누가 볼 수 있니?'],
        ['role' => 'student', 'text' => $audienceOne],
        ['role' => 'assistant', 'text' => '친구의 사진을 축제 게시판에 올릴지 어떻게 결정하겠어?'],
        ['role' => 'student', 'text' => '같은 사진이니까 대화방에서 올려도 된다고 했으면 축제 게시판에도 그냥 올려도 될 것 같아요.'],
        ['role' => 'assistant', 'text' => '‘대화방에서 올려도 된다’는 말은 어디까지 허락한다는 뜻으로 이해했니?'],
        ['role' => 'student', 'text' => $correction],
    ];
    $runtime->topRequirements = ['c1' => [], 'c2' => []];
    $split = new ReflectionMethod(InterviewAI::class, 'topRequirements');
    check($split->invoke(null, $auditCriteria, ['c1' => [], 'c2' => [5]]) === ['c2' => ['r1' => $wholeDescriptor]],
        'A split ending at 먼저 lacks its verb and must preserve the teacher’s complete performance');
    $runtime->commonReplies['read_grade_roles']['c1r1']['first']['answer'] = 3;
    $runtime->commonReplies['read_grade_roles']['c1r1']['second']['answer'] = 2;
    $consentProof27 = ['verdict' => 'shown', 'evidenceRef' => '5.1', 'quote' => '거기에도 올려도 좋다고 해야 올릴래요'];
    $purposeProof27 = ['verdict' => 'shown', 'evidenceRef' => '5.1', 'quote' => '축제를 소개하려고 공개 게시판에 올리면 다른 반이나 손님도 볼 수 있다고 친구에게 말하고, 거기에도 올려도 좋다고 해야 올릴래요.'];
    $runtime->commonReplies['find_grade_evidence'] = [
        'c1s50r1' => ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $audienceTwo],
        'c1s100r1' => ['verdict' => 'shown', 'evidenceRef' => '3.1', 'quote' => $audienceOne, 'additionalEvidence' => [['answer' => 2, 'quote' => $audienceTwo]]],
        'c2s50r1' => $consentProof27, 'c2s100r1' => $purposeProof27,
    ];
    $runtime->commonReplies['confirm_grade_evidence'] = array_fill_keys(array_keys($runtime->commonReplies['find_grade_evidence']), 'shown');
    foreach ([[$bothPlacesUnknown, 100, 50], ['모르겠어요', 100, 100], [$bothPlacesUnknown, 50, 50]] as [$opening, $firstScore, $secondScore]) {
        $interview27[1]['text'] = $opening;
        $runtime->reply = ['items' => [['criterion' => 1, 'score' => 100, 'evidenceRef' => '5.1'],
            ['criterion' => 2, 'score' => $firstScore, 'evidenceRef' => '5.1']]];
        $runtime->gradeReview = $runtime->reply;
        $runtime->gradeReview['items'][1]['score'] = $secondScore;
        $items = $gradeClass($interview27)['items'];
        check(array_column($items, 'score') === [100, 100] && empty($items[1]['holdForReview'])
            && ($items[1]['evidenceReview']['maximumCheck']['status'] ?? null) === 'shown',
            "Assessment 27: a corrected decision showing audience, purpose and consent receives full marks after initial votes $firstScore/$secondScore");
    }
    $interview27[9]['text'] = str_replace('축제를 소개하려고 ', '', $correction);
    $runtime->commonReplies['find_grade_evidence']['c2s100r1'] = $consentProof27;
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = $emptyValue;
    $withoutPurpose = $gradeClass($interview27)['items'][1];
    check($withoutPurpose['score'] === 50 && ($withoutPurpose['evidenceReview']['maximumCheck']['status'] ?? null) === 'missing',
        'two initial partial votes cannot earn full credit from genuine consent words without the required purpose');
    $runtime->commonReplies['find_grade_evidence']['c2s100r1'] = $purposeProof27;
    $runtime->failedMode = 'find_grade_evidence';
    $interview27[9]['text'] = $correction;
    $failedPartial = $gradeClass($interview27)['items'][1];
    check($failedPartial['score'] === 50 && !empty($failedPartial['holdForReview']),
        'an unavailable partial-grade audit preserves the earned score for teacher review');
    $runtime->failedMode = null;

    // In attempt 3, the two short replies were sent in the same order as attempt 4,
    // but the interviewer asked about the two audiences in the opposite order.
    $reversed27 = $interview27;
    $reversed27[2]['text'] = '학급 대화방에 들어와 있는 사람들은 누구이니?';
    $reversed27[4]['text'] = '학교 축제 공개 게시판에서는 누가 볼 수 있니?';
    $reversed27[6]['text'] = '학교 축제 공개 게시판에 올라온 글을 볼 수 있는 사람을 어떻게 구분하겠어?';
    $reversed27[8]['text'] = '친구의 사진을 축제 게시판에 올릴지 어떻게 결정하겠어?';
    $runtime->reply = $runtime->gradeReview = ['items' => [
        ['criterion' => 1, 'score' => 100, 'evidenceRef' => '5.1'],
        ['criterion' => 2, 'score' => 100, 'evidenceRef' => '5.1'],
    ]];
    $runtime->commonReplies['read_grade_roles']['c2r2']['purpose'] = ['answer' => 5, 'value' => '축제를 소개하려고'];
    $runtime->commonReplies['find_grade_evidence']['c1s100r1'] = [
        'verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => '우리 반끼리 보는 데만',
    ];
    $runtime->commonReplies['read_final_comparisons'] = [
        'c1' => ['first' => '우리 반끼리 보는 데만', 'second' => '다른 반이나 손님도 볼 수 있다고'],
    ];
    $runtime->commonReplies['confirm_final_comparisons'] = ['c1' => 'shown'];
    $interview27[1]['text'] = '모르겠어요';
    foreach ([$reversed27, $interview27] as $dialogue) {
        $graded = $gradeClass($dialogue)['items'];
        $scopeItem = $graded[0];
        check(array_column($graded, 'score') === [100, 100] && !array_filter(array_column($graded, 'holdForReview')),
            'Both orders of the audience follow-ups release the same full scores when the final answer independently demonstrates both audiences');
        $twoAudiences = $scopeItem['evidenceReview']['maximumCheck']['roles'][0]['answers'];
        $maximumTrace = array_column($scopeItem['evidenceReview']['levels'], 'checks', 'score')[100][0];
        check(array_column($twoAudiences, 'answer') === [5, 5]
            && str_contains($scopeItem['evidence'], '5번 답변')
            && str_contains($twoAudiences[0]['quote'], '우리 반끼리')
            && str_contains($twoAudiences[1]['quote'], '다른 반이나 손님')
            && $maximumTrace['secondSearch'] === 'shown' && $maximumTrace['verification'] === 'shown'
            && $maximumTrace['answer'] === 5,
            'The two distinct audience values are backed by the self-contained correction, without reassigning answers two and three');
    }
    $oneAudience27 = $reversed27;
    $oneAudience27[9]['text'] = $purposeProof27['quote'];
    $oneAudienceGrade = $gradeClass($oneAudience27)['items'][0];
    check($oneAudienceGrade['score'] < 100 || !empty($oneAudienceGrade['holdForReview']),
        'A final answer stating only the public audience cannot clear a failed audit using a mismatched earlier reply');
    $invalidScopeProof = $runtime->commonReplies['find_grade_evidence']['c1s100r1'];
    $runtime->commonReplies['find_grade_evidence']['c1s100r1'] = [
        'verdict' => 'shown', 'evidenceRef' => '3.1', 'quote' => $audienceOne,
        'additionalEvidence' => [['answer' => 2, 'quote' => $audienceTwo]],
    ];
    $laterProof = $gradeClass($reversed27)['items'][0];
    $laterTrace = array_column($laterProof['evidenceReview']['levels'], 'checks', 'score')[100][0];
    check($laterProof['score'] === 100 && empty($laterProof['holdForReview']) && $laterTrace['search'] === 'shown'
        && $laterTrace['answer'] === 5 && !empty($laterTrace['finalComparison'])
        && array_column($laterProof['evidenceReview']['maximumCheck']['roles'][0]['answers'], 'answer') === [5, 5],
        'A verified self-contained final explanation supersedes an initially accepted pair selected from the crossed follow-ups');
    $earlierOnly27 = $interview27;
    $earlierOnly27[9]['text'] = $oneAudience27[9]['text'];
    $priorProof = $gradeClass($earlierOnly27)['items'][0];
    $priorTrace = array_column($priorProof['evidenceReview']['levels'], 'checks', 'score')[100][0];
    check($priorProof['score'] === 100 && empty($priorProof['holdForReview']) && empty($priorTrace['finalComparison'])
        && $priorTrace['answer'] === 3 && $priorTrace['additionalEvidence'] === [['answer' => 2, 'quote' => $audienceTwo]]
        && array_column($priorProof['evidenceReview']['maximumCheck']['roles'][0]['answers'], 'answer') === [3, 2],
        'A later answer mentioning just one audience preserves the two correct answers to the original matching questions');

    // Attempt 6 cited only the first sentence of answer five, then completed the comparison
    // with answers two and three even though they had been given to the opposite questions.
    $runtime->commonReplies['find_grade_evidence']['c1s100r1'] = [
        'verdict' => 'shown', 'evidenceRef' => '5.1', 'quote' => '친구는 우리 반끼리 보는 데만 허락한 거예요.',
        'additionalEvidence' => [['answer' => 2, 'quote' => $audienceTwo], ['answer' => 3, 'quote' => $audienceOne]],
    ];
    $earlierRoles = $runtime->commonReplies['read_grade_roles']['c1r1'];
    $runtime->commonReplies['read_grade_roles']['c1r1'] = ['first' => $earlierRoles['second'], 'second' => $earlierRoles['first']];
    $mixed27 = $reversed27;
    foreach ([$bothPlacesUnknown, '모르겠어요'] as $opening) {
        $mixed27[1]['text'] = $opening;
        $mixedGrade = $gradeClass($mixed27)['items'];
        $mixedReview = $mixedGrade[0]['evidenceReview'];
        $trace = array_column($mixedReview['levels'], 'checks', 'score')[100][0];
        $pair = $mixedReview['maximumCheck']['roles'][0]['answers'];
        check(array_column($mixedGrade, 'score') === [100, 100] && !array_filter(array_column($mixedGrade, 'holdForReview'))
            && !empty($trace['finalComparison']) && $trace['verification'] === 'shown' && $trace['answer'] === 5
            && array_column($trace['additionalEvidence'], 'answer') === [5]
            && str_contains($trace['quote'], '우리 반끼리') && str_contains($trace['additionalEvidence'][0]['quote'], '다른 반이나 손님')
            && array_column($pair, 'answer') === [5, 5] && array_column($pair, 'value') === array_values($runtime->commonReplies['read_final_comparisons']['c1']),
            'A verified mixed citation that includes one side from the final answer must be replaced with both correctly mapped final-answer citations');
    }
    $runtime->reply['items'][0]['evidenceRef'] = $runtime->gradeReview['items'][0]['evidenceRef'] = '3.1';
    $separateCitations = $gradeClass($reversed27)['items'];
    $scopeReview = $separateCitations[0]['evidenceReview'];
    $separateTrace = array_column($scopeReview['levels'], 'checks', 'score')[100][0];
    check(array_column($separateCitations, 'score') === [100, 100] && !array_filter(array_column($separateCitations, 'holdForReview'))
        && array_column($scopeReview['maximumCheck']['roles'][0]['answers'], 'answer') === [5, 5]
        && !empty($separateTrace['finalComparison']) && $separateTrace['answer'] === 5
        && str_starts_with($separateCitations[0]['evidence'], '5번 답변'),
        'Separate initial full-credit citations also record both sides of the final correction when the ordinary stage audit is skipped');
    $runtime->reply['items'][0]['evidenceRef'] = $runtime->gradeReview['items'][0]['evidenceRef'] = '5.1';
    $runtime->commonReplies['read_grade_roles']['c1r1'] = $earlierRoles;
    $retraction27 = $reversed27;
    $retraction27[9]['text'] .= ' 다시 생각해 보니 대화방이든 공개 게시판이든 볼 수 있는 사람은 똑같아요.';
    $runtime->commonReplies['confirm_final_comparisons']['c1'] = 'contradicted';
    $contradicted = $gradeClass($retraction27)['items'][0];
    check($contradicted['score'] < 100 || !empty($contradicted['holdForReview']),
        'An explicit final retraction prevents releasing full marks even when the mixed earlier comparison was independently credited');
    $runtime->commonReplies['find_grade_evidence']['c1s100r1'] = $invalidScopeProof;
    $runtime->commonReplies['confirm_final_comparisons']['c1'] = 'missing';
    $retracted = $gradeClass($retraction27)['items'][0];
    check($retracted['score'] < 100 || !empty($retracted['holdForReview']),
        'Authentic excerpt pairs cannot release a maximum when the independent reader finds the student ultimately contradicts the comparison');
    $runtime->commonReplies['confirm_final_comparisons']['c1'] = 'shown';
    $runtime->failedMode = 'confirm_final_comparisons';
    $unverified = $gradeClass($reversed27)['items'][0];
    check(!empty($unverified['holdForReview']), 'A comparison extracted from the final answer still needs independent confirmation to release it');
    $runtime->failedMode = null;
    $runtime->commonReplies['read_grade_roles']['c2coverage'] = 'uncertain';
    $otherHold = $gradeClass($reversed27)['items'];
    check($otherHold[0]['score'] === 100 && empty($otherHold[0]['holdForReview']) && !empty($otherHold[1]['holdForReview']),
        'Reconciliation of the audience comparison never releases another criterion with unresolved consent evidence');
    unset($runtime->commonReplies['read_final_comparisons'], $runtime->commonReplies['confirm_final_comparisons']);
    $runtime->gradeReview = null;
    unset($runtime->commonReplies['find_grade_evidence'], $runtime->commonReplies['confirm_grade_evidence'],
        $runtime->commonReplies['plan_grade_roles'], $runtime->commonReplies['read_grade_roles']);

    // At the supported 32-turn limit, a batched optional role read can exceed the platform's per-request byte ceiling.
    $largeRows = $largeCriteria = $largeTranscript = $largeAnswers = $largePlans = $largeHeld = [];
    for ($id = 1; $id <= 8; ++$id) {
        $largeRows[] = ['criterion' => $id, 'score' => 100, 'answer' => 1, 'quote' => '가'];
        $largeCriteria[] = ['id' => $id, 'label' => str_repeat('사', 119) . $id, 'goal' => '', 'max' => 100, 'unobservedScore' => 0,
            'levels' => [['score' => 0, 'description' => '근거 없음'], ['score' => 100, 'description' => str_repeat('수', 500)]]];
        for ($part = 1; $part <= 12; ++$part) {
            $largePlans['c' . $id][] = ['role' => 'comparison', 'requirement' => str_repeat('수', 40), 'question' => str_repeat('두', 238) . $part];
        }
    }
    for ($i = 1; $i <= 32; ++$i) {
        $largeAnswers[$i] = str_repeat('가', 6000);
        $largeTranscript[] = ['role' => 'assistant', 'text' => str_repeat('마', 150)];
        $largeTranscript[] = ['role' => 'student', 'answer' => $i, 'text' => $largeAnswers[$i]];
    }
    $runtime->commonReplies['plan_grade_roles'] = $largePlans;
    $before = count($runtime->inputs);
    $auditMaximum = new ReflectionMethod(InterviewAI::class, 'auditMaximumRoles');
    $largeAudit = $auditMaximum->invokeArgs(null, [&$largeRows, $largeCriteria, [], '단원 평가', str_repeat('목', 60000), $largeTranscript,
        $largeAnswers, &$largeHeld, null]);
    check(array_column(array_slice($runtime->inputs, $before), 'mode') === ['plan_grade_roles'] && count($largeHeld) === count($largeRows)
        && array_unique(array_column($largeAudit, 'status')) === ['unavailable'] && array_unique(array_column($largeRows, 'score')) === [100],
        'A platform payload-size rejection during the optional maximum audit marks every affected item for teacher review and preserves the completed grades');
    unset($runtime->commonReplies['plan_grade_roles']);

    $minutesTopic = '운영진 문서함에 보관하던 회의록을 신입 회원 게시판으로 옮기려 해요. 어떻게 하겠어요?';
    $minutesLesson = '게시 장소에 따라 문서를 볼 수 있는 사람과 공개 전에 살펴볼 사항이 다르다.';
    $minutesTurns = [['role' => 'assistant', 'text' => $minutesTopic], ['role' => 'student', 'text' => '우리 모임의 글이니까 그냥 옮겨요.']];
    $runtime->reply = plan('choose_action', 1, 2, $minutesLesson, ['aim' => 'application', 'demonstrated' => 'choice',
        'gap' => 'audience', 'firstContext' => '운영진 문서함', 'secondContext' => '신입 회원 게시판']);
    $minutesRubric = [['label' => '문서 공개 판단', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '공개 대상을 확인하지 못했다.'],
        ['score' => 2, 'description' => '두 게시 장소에서 문서를 볼 수 있는 사람을 비교해 공개 여부를 판단했다.'],
    ]]];
    $minutesQuestion = checkQuestion(InterviewAI::next($minutesTopic, $minutesRubric, $minutesTurns, 3, $minutesLesson),
        '문서 공개 판단', 2, $minutesLesson);
    check(str_contains($minutesQuestion, '운영진 문서함') && str_contains($minutesQuestion, '신입 회원 게시판')
        && !preg_match('/사진|축제|채팅방|그냥 옮겨요|어떻게 하겠/u', $minutesQuestion),
        'An audience misunderstanding in a different subject uses that public pair of contexts without copying the photo scenario');

    $dialogue = [
        ['role' => 'assistant', 'text' => $firstQuestion, 'basis' => $first['basis']],
        ['role' => 'student', 'text' => '비용이 올라 수요가 줄어요.'],
        ['role' => 'help_request', 'text' => '도움말 질문'],
        ['role' => 'help_response', 'text' => '도움말 비채점 문장'],
    ];
    $runtime->reply = plan($material, 1, 4, $passage);
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, $dialogue, 3, $material));
    $runtime->reply = plan('mechanism', 1, 4, $passage, ['answer' => 1, 'quote' => $material]);
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, $dialogue, 3, $material));
    $runtime->reply = plan('mechanism', 1, 4, $passage, ['answer' => 1, 'quote' => '수요가 줄어요']);
    $follow = InterviewAI::next($publicQuestion, $rubric, $dialogue, 3, $material);
    $followQuestion = checkQuestion($follow, '인과관계 설명', 4, $passage);
    check(str_contains($followQuestion, '수요가 줄어요') && substr_count($followQuestion, '?') === 1,
        'Ask for the missing causal process using a verified student excerpt');
    $history = $runtime->request->input()['transcript'];
    $decisions = $runtime->request->input()['output_contract']['json_schema']['anyOf'];
    $itemOptions = $decisions[1]['properties']['items']['items']['anyOf'];
    check($decisions[0]['properties']['answer']['enum'] === [1]
        && $itemOptions[2]['properties']['score']['enum'] === [1, 6]
        && $itemOptions[2]['properties']['evidenceRef']['enum'] === ['1.1']
        && $itemOptions[3]['properties']['score']['enum'] === [1]
        && $itemOptions[3]['properties']['evidenceRef']['enum'] === ['none'],
        'Follow-up decisions permit a verified excerpt or a grade with criterion-specific scores');
    check(array_column($history, 'role') === ['assistant','student'] && !isset($history[0]['basis']),
        'Prior private planning records and help are excluded from the learner dialogue sent to the planner');
    $dialogue[] = ['role' => 'assistant', 'text' => $followQuestion]; // Existing questions may have no basis.
    $dialogue[] = ['role' => 'student', 'text' => '대안이 없으면 수요는 덜 줄어요.'];
    $alternative = InterviewAI::next($publicQuestion, $rubric, $dialogue, 3, $material);
    $complement = checkQuestion($alternative, '인과관계 설명', 4, $passage);
    check($complement !== $followQuestion && !str_contains($complement, '근거는 무엇'),
        'A repeat must stay within the same learning objective and use a different question');

    $runtime->reply = plan('connection', 1, 4, '', ['answer' => 2, 'quote' => '대안이 없으면',
        'earlier' => ['answer' => 1, 'quote' => '수요가 줄어요']]);
    $linked = checkQuestion(InterviewAI::next($publicQuestion, $rubric, $dialogue, 3), '인과관계 설명', 4, '');
    check(str_contains($linked, '대안이 없으면') && str_contains($linked, '수요가 줄어요'),
        'With no materials the rubric still grounds verified excerpts from different answers');
    $noLessonReview = end($runtime->inputs);
    check(!$noLessonReview['hasMaterial'] && $noLessonReview['materialQuote'] === '' && $noLessonReview['criterion']['score'] === 4,
        'No-material assignments do not invent a source or lose their scoring level');
    $runtime->reply['earlier'] = ['answer' => 2, 'quote' => '덜 줄어요'];
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, $dialogue, 3));
    $runtime->reply['earlier'] = ['answer' => 1, 'quote' => $material];
    rejects(fn () => InterviewAI::next($publicQuestion, $rubric, $dialogue, 3));
    $runtime->reply = plan('starting_point', 2, 6, $exception, ['aim' => 'application', 'basis' => 'stuck']);
    checkQuestion(InterviewAI::next($publicQuestion, $rubric, $dialogue, 3, $material), '반례 적용', 6, $exception);
    $rows = [
        ['criterion' => 2, 'score' => 6, 'answer' => 2, 'quote' => '대안이 없으면', 'reason' => $material],
        ['criterion' => 1, 'score' => 4, 'answer' => 1, 'quote' => '비용이 올라'],
    ];
    $runtime->reply = ['items' => $rows, 'total' => 777];
    $grade = InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material)['grade'];
    check($grade['rubricVersion'] === 2 && $grade['total'] === 10 && $grade['max'] === 10
        && $grade['items'][0]['label'] === '인과관계 설명', 'Discrete rubric, authoritative total and order');
    check($grade['items'][1]['evidence'] === '2번 답변 · 대안이 없으면', 'Verbatim evidence');
    $withRefs = [['criterion' => 1, 'score' => 2, 'evidenceRef' => '1.1'], ['criterion' => 2, 'score' => 1, 'evidenceRef' => 'none']];
    $runtime->reply = ['items' => $withRefs];
    $refGrade = InterviewAI::next('탄소세', $rubric, $dialogue, 2)['grade'];
    check($refGrade['total'] === 3 && $refGrade['items'][0]['evidence'] === '1번 답변 · ' . $dialogue[1]['text']
        && !$refGrade['items'][1]['observed'] && $refGrade['items'][1]['evidence'] === '', 'References recover original student text and preserve a nonzero unobserved rubric level');
    $longDialogue = $dialogue;
    $longDialogue[array_key_last($longDialogue)]['text'] = str_repeat('가', 399) . '。' . '학생이 실제 말한 끝 문장 🌱';
    $runtime->reply['items'][1] = ['criterion' => 2, 'score' => 6, 'evidenceRef' => '2.2'];
    $longGrade = InterviewAI::next('탄소세', $rubric, $longDialogue, 2)['grade'];
    check($longGrade['items'][1]['evidence'] === '2번 답변 · 학생이 실제 말한 끝 문장 🌱', 'Long answers expose exact evidence beyond the first passage');
    foreach ([['evidenceRef'=>'7.1'], ['evidenceRef'=>'2.20'], ['evidenceRef'=>'none'], ['evidenceRef'=>'1.1','answer'=>2,'quote'=>'조작'], ['evidenceRef'=>1]] as $invalidRef) {
        $runtime->reply['items'][1] = ['criterion' => 2, 'score' => 6] + $invalidRef;
        rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 2));
    }
    $runtime->reply = ['items' => $rows];
    foreach ([$passage, $exception] as $secret) {
        check(!str_contains(json_encode($grade, JSON_UNESCAPED_UNICODE), $secret), 'Private material cannot replace grade feedback or student evidence');
    }
    foreach ($grade['items'] as $item) {
        unset($item['evidenceReview']);
        check(!str_contains(json_encode($item, JSON_UNESCAPED_UNICODE), '반례를 구체적으로 설명'),
            'The private descriptor is confined to the teacher-only evidence review');
    }
    foreach ([$passage, '도움말 비채점 문장'] as $fakeEvidence) {
        $runtime->reply['items'][0]['quote'] = $fakeEvidence;
        rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material));
    }
    $runtime->reply['items'] = $rows;
    foreach ([0, 2, 5, '6', 100] as $invalidScore) {
        $runtime->reply['items'][0]['score'] = $invalidScore;
        rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material));
    }
    $runtime->reply['items'][0] = ['criterion' => 2, 'score' => 6, 'answer' => 0, 'quote' => ''];
    rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 2, $material));
    $runtime->reply['items'][0]['score'] = 1;
    $runtime->replan = plan('condition', 2, 6, $exception, ['aim' => 'application']);
    $leaseChecks = 0;
    $unresolved = InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material, $renew);
    check($leaseChecks === 4, 'Lease is renewed before deciding, checking evidence, replanning and reviewing a missing criterion');
    checkQuestion($unresolved, '반례 적용', 6, $exception);
    check($runtime->request->input()['requiredCriteria'] === [2], 'Replan an unanswered criterion before the cap');
    $runtime->replan = plan('mechanism', 1, 4, $passage);
    rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material));
    $runtime->replan = $runtime->reply;
    $beforeReplan = count($runtime->inputs);
    rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 4, $material));
    check(count($runtime->inputs) - $beforeReplan <= 4, 'An incomplete model grade cannot trigger an unbounded retry');
    $runtime->replan = null;
    $grade = InterviewAI::next('탄소세', $rubric, $dialogue, 2, $material)['grade'];
    check(!$grade['items'][1]['observed'] && $grade['total'] === 5, 'Teacher-selected nonzero unobserved score');
    $runtime->reply['items'][1]['criterion'] = 2;
    rejects(fn () => InterviewAI::next('탄소세', $rubric, $dialogue, 2, $material));
    try {
        InterviewAI::next('탄소세', [['label' => '설명', 'max' => 4]], $dialogue, 2);
        throw new LogicException('Legacy rubric awarded a grade');
    } catch (RuntimeException $error) {
        check($error->getCode() === 409, 'Legacy assignment requires scoring levels');
    }

    // Hold the learner's answer constant and vary the learning material and selected rubric level independently.
    $heatTopic = '도시의 녹지는 폭염 피해를 어떻게 줄일 수 있을까요?';
    $heatLesson = '나뭇잎이 햇빛을 가리면 바닥이 받는 햇빛이 줄어든다. 그러면 햇볕 아래와 나무 아래 바닥의 온도가 달라진다.';
    $placeLesson = '나무 아래와 바깥의 온도 차이를 살펴보고 그늘이 필요한 장소를 골라 배치 이유를 설명했다.';
    $heatRubric = [['label' => '녹지의 효과', 'max' => 8, 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '관련 근거 없음'], ['score' => 8, 'description' => '바닥 온도 차이가 생기는 과정을 설명함'],
    ]]];
    $siteRubric = $heatRubric;
    $siteRubric[0]['label'] = '효과와 활용';
    $siteRubric[0]['max'] = 10;
    $siteRubric[0]['levels'][] = ['score' => 10, 'description' => '그늘이 필요한 장소를 선택하고 그 이유를 밝힘'];
    $heatDialogue = [
        ['role' => 'assistant', 'text' => $heatTopic],
        ['role' => 'student', 'text' => '햇볕이 드는 곳에 아스팔트가 더 뜨거웠어요. 그늘이 생기면 바닥 온도가 달라질 것 같아요.'],
    ];
    $runtime->reply = plan('priority_place', 1, 10, $placeLesson);
    $site = checkQuestion(InterviewAI::next($heatTopic, $siteRubric, $heatDialogue, 4, $placeLesson), '효과와 활용', 10, $placeLesson);
    check(str_contains($site, '어디'), 'Placement can be assessed when both the lesson and the selected achievement level teach it');
    // The passage describes a cause but never teaches site selection. Rewording that decision cannot resolve the mismatch.
    $runtime->scope = ['scope' => 'unsupported'];
    $runtime->reply = plan('priority_place', 1, 10, $heatLesson);
    rejects(fn () => InterviewAI::next($heatTopic, $siteRubric, $heatDialogue, 4, $heatLesson), 422);
    $runtime->scope = ['scope' => 'refocus', 'text' => '교사 자료에서 나온 모범 답안'];
    foreach ([[$heatRubric, 8, $heatLesson], [$siteRubric, 8, $heatLesson]] as [$criteria, $level, $source]) {
        $runtime->reply = plan('priority_place', 1, $level, $source, ['aim' => 'concept', 'refocusTask' => 'concept_process', 'target' => '바닥 온도']);
        $focused = checkQuestion(InterviewAI::next($heatTopic, $criteria, $heatDialogue, 4, $source), $criteria[0]['label'], $level, $source);
        $scopeInput = end($runtime->inputs);
        check($focused === $scopeInput['alternative'] && $scopeInput['question'] !== $focused
            && $scopeInput['materialContext'] === $source && $scopeInput['criterion']['score'] === $level,
            'Replacement must be the actual alternative examined against this level and material');
        check(!preg_match('/어디|장소를 골라|모범 답안/u', $focused),
            'A causal criterion must not turn into site selection, even when its public label also mentions application');
    }
    $runtime->scope = ['scope' => 'supported'];
    $runtime->reply = plan('people_impact', 1, 8, $heatLesson, ['target' => $heatLesson, 'text' => $heatLesson]);
    $targetProbe = checkQuestion(InterviewAI::next($heatTopic, $heatRubric, $heatDialogue, 4, $heatLesson), '녹지의 효과', 8, $heatLesson);
    check(!str_contains($targetProbe, '나뭇잎이'), 'Private source phrases cannot be smuggled into student-facing placeholders');
    foreach (['reason', 'test', 'comparison'] as $probe) {
        $runtime->reply = plan($probe, 1, 8, $heatLesson, ['aim' => 'concept', 'basis' => 'observation']);
        $focused = checkQuestion(InterviewAI::next($heatTopic, $heatRubric, $heatDialogue, 4, $heatLesson), '녹지의 효과', 8, $heatLesson);
        check(!preg_match('/증명|입증|주장에 어떤 근거|어떻게 확인|무엇과 무엇을 비교/u', $focused),
            'An already supplied observation must not turn into a proof or experimental design task');
    }

    // Same lesson, same public rubric label and topic. Only the selected level changes the requested performance.
    $target = '두 바닥의 온도 차이';
    $scene = '점심에 운동장에서 쉴 자리를 정하는 상황';
    $sharedTopic = "$target. $scene. 햇볕 드는 스탠드와 나무 아래 벤치가 있어요.";
    $sharedLesson = '빛이 덜 닿으면 바닥이 덜 데워진다. 두 장소의 차이를 살펴 쉬기에 적합한 곳을 선택했다.';
    $sharedRubric = [['label' => '운동장의 햇볕과 그늘', 'max' => 4, 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '관련 내용을 아직 표현하지 못한다.'],
        ['score' => 2, 'description' => '바닥 온도가 달라지는 까닭을 설명한다.'],
        ['score' => 4, 'description' => '쉴 자리를 고르고 살펴본 조건과 연결한다.'],
    ]]];
    $learnerQuestion = static fn (array $messages, int $score): string => checkQuestion(
        InterviewAI::next($sharedTopic, $sharedRubric, $messages, 6, $sharedLesson), $sharedRubric[0]['label'], $score, $sharedLesson);
    $conceptPlan = plan('concept_process', 1, 2, $sharedLesson, ['target' => $target]);
    $choicePlan = plan('choose_place', 1, 4, $sharedLesson, ['scene' => $scene]);
    $runtime->reply = $conceptPlan;
    $conceptOpening = $learnerQuestion([], 2);
    check(str_contains($conceptOpening, $target) && str_contains($conceptOpening, '어떻게') && !str_contains($conceptOpening, '고르'),
        'The opening concept question asks about the phenomenon in the topic');
    $runtime->reply = plan('topic_question', 1, 2, $sharedLesson, ['target' => $target, 'refocusTask' => 'concept_process']);
    $oldTopic = '수업에서 배운 내용으로 두 바닥의 온도 차이를 설명해 볼까요?';
    $oldOpening = checkQuestion(InterviewAI::next($oldTopic, $sharedRubric, [], 6, $sharedLesson),
        $sharedRubric[0]['label'], 2, $sharedLesson);
    check(str_contains($oldOpening, $target), 'Existing assignments with a classroom reminder still elicit the actual concept');
    $runtime->reply = $choicePlan;
    $choiceOpening = $learnerQuestion([], 4);
    check(str_contains($choiceOpening, $scene) && str_contains($choiceOpening, '고르') && !str_contains($choiceOpening, '설명'),
        'The application opening gives the public situation and elicits a decision without first eliciting a definition');
    $runtime->scope = ['scope' => 'refocus', 'text' => $sharedLesson];
    $refocusedChoice = $learnerQuestion([], 4);
    $choiceReview = end($runtime->inputs);
    check($choiceReview['aim'] === 'application' && $refocusedChoice === $choiceReview['alternative'] && $choiceOpening !== $refocusedChoice
        && str_contains($refocusedChoice, $scene) && preg_match('/고르|선택|어디|어느/u', $refocusedChoice),
        'The independently reviewed alternative must still present the case and elicit a choice on the first turn');
    $runtime->reply['score'] = 2;
    $runtime->scope = ['scope' => 'unsupported'];
    rejects(fn () => $learnerQuestion([], 2), 422);
    $wrongAim = end($runtime->inputs);
    check($wrongAim['aim'] === 'application' && $wrongAim['criterion']['description'] === $sharedRubric[0]['levels'][1]['description'],
        'The reviewer can veto a decision prompt for an explanation level even when the quoted lesson teaches both');
    $runtime->scope = ['scope' => 'supported'];
    $runtime->reply = $choicePlan + ['refocusTask' => 'concept_meaning'];
    rejects(fn () => $learnerQuestion([], 4));

    // A heading can launch a transfer task even if the lesson contains no worked case.
    $siteTopic = '학교의 녹지';
    $sitePlan = plan('choose_place', 1, 10, $heatLesson, ['scenario' => 'school_site']);
    $chooseNewSite = static fn () => InterviewAI::next($siteTopic, $siteRubric, [], 4, $heatLesson);
    $runtime->reply = $sitePlan;
    $newCase = checkQuestion($chooseNewSite(), $siteRubric[0]['label'], 10, $heatLesson);
    check(str_contains($newCase, '학교에서 한 곳') && str_contains($newCase, '어디'), 'The controlled scenario gives an actual place-selection task');
    $runtime->scope = ['scope' => 'unsupported'];
    rejects($chooseNewSite, 422);
    $runtime->scope = ['scope' => 'supported'];
    $runtime->reply['scenario'] = $heatLesson;
    rejects($chooseNewSite);

    // A proposed span from a private rubric level or the lesson can never become the public situation.
    foreach ([[$conceptPlan, 'target', 2, '빛이 덜 닿으면 바닥이 덜 데워진다'],
        [$choicePlan, 'scene', 4, '살펴본 조건과 연결한다']] as [$proposal, $field, $level, $privateSpan]) {
        $runtime->reply = array_replace($proposal, [$field => $privateSpan]);
        try {
            $safeQuestion = $learnerQuestion([], $level);
            check(!str_contains($safeQuestion, $privateSpan), 'A private phrase must not leak through ' . $field);
        } catch (RuntimeException $error) {
            check(in_array($error->getCode(), [422, 503], true), 'A private reference may be rejected without disclosing it');
        }
    }
    $conceptTurns = [['role' => 'assistant', 'text' => $conceptOpening], ['role' => 'student', 'text' => '나무 아래서 찬바람이 나와서요.']];
    $runtime->reply = plan('without_condition', 1, 2, $sharedLesson, ['basis' => 'misconception', 'target' => '바람']);
    $probeModel = $learnerQuestion($conceptTurns, 2);
    check(str_contains($probeModel, '바람') && !preg_match('/빛|햇볕|근거|증명/u', $probeModel) && substr_count($probeModel, '?') === 1,
        'Checking a possible misconception changes only the condition the student proposed without supplying the explanation');
    $conceptTurns[] = ['role' => 'assistant', 'text' => $probeModel];
    $conceptTurns[] = ['role' => 'student', 'text' => '그럴 것 같아요. 나무 아래에는 빛이 덜 닿아요.'];
    $runtime->reply = plan('effect_on', 1, 2, $sharedLesson, ['answer' => 2, 'quote' => '빛이 덜 닿아요', 'target' => '두 바닥의 온도']);
    $effect = $learnerQuestion($conceptTurns, 2);
    check(str_contains($effect, '빛이 덜 닿아요') && str_contains($effect, '두 바닥의 온도') && !str_contains($effect, '덜 데워'),
        'The learner supplies the light condition; the next prompt asks what follows and leaves the conclusion to the learner');
    $choiceTurns = [['role' => 'assistant', 'text' => $choiceOpening], ['role' => 'student', 'text' => '저기요… 말로 잘 못하겠어요.']];
    $runtime->reply = plan('name_place', 1, 4, $sharedLesson, ['basis' => 'expression_difficulty']);
    $shortChoice = $learnerQuestion($choiceTurns, 4);
    check(str_contains($shortChoice, '이름') && !preg_match('/햇빛|그늘|나무 아래|까닭|이유/u', $shortChoice),
        'A student can name a place without a hint or having to give a complete explanation in the same turn');
    $choiceTurns[] = ['role' => 'assistant', 'text' => $shortChoice];
    $choiceTurns[] = ['role' => 'student', 'text' => '나무 아래 벤치요.'];
    $runtime->reply = plan('choice_reason', 1, 4, $sharedLesson, ['basis' => 'explained']);
    $reasonChoice = $learnerQuestion($choiceTurns, 4);
    check(str_contains($reasonChoice, '고를 때') && !preg_match('/햇빛|덜 데워|의미|정의/u', $reasonChoice),
        'Once the learner names the location, the next turn checks what guided their own choice');
    $choiceTurns[] = ['role' => 'assistant', 'text' => $reasonChoice];
    $choiceTurns[] = ['role' => 'student', 'text' => '햇빛이… 몸에 덜 닿아요.'];
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 4, 'answer' => 3, 'quote' => '몸에 덜 닿아요']]];
    $terseGrade = InterviewAI::next($sharedTopic, $sharedRubric, $choiceTurns, 6, $sharedLesson)['grade'];
    check($terseGrade['total'] === 4 && $terseGrade['items'][0]['evidence'] === '3번 답변 · 몸에 덜 닿아요',
        'Brief, hesitant speech can supply evidence for the full rubric score');
    $runtime->reply['items'][0]['quote'] = $shortChoice;
    rejects(fn () => InterviewAI::next($sharedTopic, $sharedRubric, $choiceTurns, 6, $sharedLesson));

    // Application is also possible without choosing a place. This level asks for a prediction.
    $predictScene = '나무를 옮겨 그늘의 위치가 바뀐 상황';
    $predictRubric = $sharedRubric;
    $predictRubric[0]['levels'][2]['description'] = '상황의 조건이 바뀌었을 때 나타날 온도 변화를 예상한다.';
    $runtime->reply = plan('predict', 1, 4, '', ['scene' => $predictScene]);
    $predictQuestion = checkQuestion(InterviewAI::next($predictScene, $predictRubric, [], 4), $sharedRubric[0]['label'], 4, '');
    check(str_contains($predictQuestion, $predictScene) && !preg_match('/고르|어디|정의/u', $predictQuestion),
        'The opening uses the requested kind of application even when the teacher provided only the public topic and rubric');

    $experimentLesson = '금속 컵 속의 물이 더 빨리 식는다는 가설을 세우고 다른 조건을 같게 유지할 실험을 설계했다.';
    $plainLesson = '따뜻한 물과 찬 공기 사이에서 열이 이동하면 물의 온도가 내려간다.';
    $methodRubric = [['label' => '실험 설계', 'max' => 3, 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '설계가 없음'], ['score' => 3, 'description' => '가설을 검증할 실험 방법을 설계함'],
    ]]];
    $methodDialogue = [['role' => 'assistant', 'text' => '재료가 다른 두 컵을 살펴볼까요?'],
        ['role' => 'student', 'text' => '금속 컵의 물이 더 빨리 식을 것 같아요.']];
    $runtime->reply = plan('test', 1, 3, $experimentLesson, ['basis' => 'untested_hypothesis', 'quote' => '더 빨리 식을 것 같아요']);
    $method = checkQuestion(InterviewAI::next('열의 이동', $methodRubric, $methodDialogue, 3, $experimentLesson),
        '실험 설계', 3, $experimentLesson);
    check(str_contains($method, '더 빨리 식을 것 같아요') && str_contains($method, '어떻게 확인'),
        'A verified inquiry-design objective can ask how to investigate a proposed mechanism');
    foreach (['shared_fact', 'observation', 'explained'] as $basis) {
        $runtime->reply['basis'] = $basis;
        check(!str_contains(InterviewAI::next('열의 이동', $methodRubric, $methodDialogue, 3, $experimentLesson)['question'], '어떻게 확인'),
            'A method rubric alone does not turn every observation into an untested hypothesis');
    }
    $runtime->scope = ['scope' => 'unsupported'];
    $runtime->reply = plan('test', 1, 3, $plainLesson, ['basis' => 'untested_hypothesis']);
    rejects(fn () => InterviewAI::next('열의 이동', $methodRubric, $methodDialogue, 3, $plainLesson), 422);
    $incompatible = end($runtime->inputs);
    check($incompatible['materialQuote'] === $plainLesson && $incompatible['criterion']['description'] === $methodRubric[0]['levels'][1]['description'],
        'Review gets the mismatched lesson and criterion even though the selected excerpt exists verbatim');
    $runtime->scope = ['scope' => 'supported'];

    $argumentRubric = [['label' => '정책 평가', 'max' => 3, 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '판단을 제시하지 않음'], ['score' => 3, 'description' => '선택한 정책을 뒷받침하는 근거를 제시함'],
    ]]];
    $policyDialogue = [['role' => 'assistant', 'text' => '두 교통 정책 중 어느 쪽을 먼저 시행해야 할까요?'],
        ['role' => 'student', 'text' => '무상 환승을 먼저 해야 해요.']];
    $runtime->reply = plan('reason', 1, 3, '', ['basis' => 'unsupported_claim', 'quote' => '무상 환승']);
    $argument = checkQuestion(InterviewAI::next('교통 정책', $argumentRubric, $policyDialogue, 3), '정책 평가', 3, '');
    check(str_contains($argument, '무상 환승') && str_contains($argument, '근거'), 'An argumentative rubric can probe a contested choice');
    $mixed = [$methodRubric[0], $argumentRubric[0]];
    $wrongLevel = checkQuestion(InterviewAI::next('교통 정책', $mixed, $policyDialogue, 3), '실험 설계', 3, '');
    check(!str_contains($wrongLevel, '주장에 어떤 근거'), 'A different criterion in the same rubric cannot authorize an irrelevant proof request');

    $completeAnswer = '그늘이 생기면 바닥에 닿는 햇빛이 줄어서 바닥의 온도가 천천히 올라가요.';
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 8, 'answer' => 1, 'quote' => $completeAnswer]]];
    $leaseChecks = 0;
    $complete = InterviewAI::next($heatTopic, $heatRubric, [
        ['role' => 'assistant', 'text' => $heatTopic],
        ['role' => 'student', 'text' => $completeAnswer],
    ], 4, $heatLesson, $renew);
    check($leaseChecks === 4, 'The grade, independent review and two maximum-role checks renew their leases without asking another interview question');
    check($complete['grade']['items'][0]['evidence'] === '1번 답변 · ' . $completeAnswer && $complete['grade']['total'] === 8,
        'An adequate first answer can satisfy the rubric without an artificial follow-up');

    $turns = [];
    for ($i = 1; $i <= 12; ++$i) {
        $runtime->reply = $i === 1 ? plan('concept_process', 1, 8, $heatLesson, ['target' => '녹지의 효과']) :
            plan('meaning', 1, 8, $heatLesson, ['answer' => $i - 1, 'quote' => '표현 ' . ($i - 1)]);
        $result = InterviewAI::next($heatTopic, $heatRubric, $turns, 12, $heatLesson);
        $question = checkQuestion($result, '녹지의 효과', 8, $heatLesson);
        $turns[] = ['role' => 'assistant', 'text' => $question, 'basis' => $result['basis']];
        $turns[] = ['role' => 'student', 'text' => '표현 ' . $i];
    }
    rejects(fn () => InterviewAI::next($heatTopic, $heatRubric, $turns, 12, $heatLesson));

    $aids = [['term' => '가정', 'explanation' => '설명을 시작할 때 일단 그렇다고 놓아 보는 생각이에요.']];
    $private = AssignmentInput::sentencesFor($material, $argumentRubric);
    $help = static fn (string $query, array $history = []) => InterviewAI::help('탄소세', $first['question'], $query, $aids, $history, $private);
    $runtime->reply = ['kind' => 'aid', 'id' => 1];
    check($help('가정이라는 말이 어려워요.') === $aids[0]['explanation'], 'Return approved term exactly');
    check($help('가 정이 무슨 뜻인가요?') === $aids[0]['explanation'], 'Match term despite spacing');
    $sent = $runtime->request->input();
    check($sent['mode'] === 'help' && !isset($sent['material']) && !str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), $material), 'Help never receives the private material');
    check($sent['output_contract']['json_schema']['anyOf'][1]['properties']['id']['enum'] === [1], 'Help contract offers only matching, approved cards');
    $calls = $runtime->calls ?? null;
    $answer = $help('가정이라는 말이 나왔는데 정답을 알려주세요.');
    check(!str_contains($answer, $aids[0]['explanation']) && str_contains($answer, '알려 줄 수'), 'Explicit answer request answered with a refusal, not the card');
    check($help('그냥 답만 알려줘', [['question' => '정답 알려줘', 'reply' => $answer]]) !== $answer, 'A repeated answer request gets a different refusal');
    $runtime->reply = ['kind' => 'meaning', 'reply' => '이 질문은 두 정책 가운데 무엇을 먼저 하면 좋을지, 그리고 그렇게 고른 까닭을 묻고 있어요. 고른 정책 이름부터 적어 보세요.'];
    $meaning = $help('질문이 무슨 뜻인지 모르겠어요.');
    check($meaning === $runtime->reply['reply'], 'A specific explanation of the question is shown as written');
    check($help('그래도 잘 모르겠어요.', [['question' => '무슨 뜻이에요?', 'reply' => $meaning]]) !== $meaning, 'The same help reply is not repeated for the same question');
    $runtime->reply = ['kind' => 'start', 'reply' => $material];
    check(!str_contains($help('어떻게 시작해요?'), $material), 'A reply that repeats private material falls back');
    $runtime->reply = ['kind' => 'meaning', 'reply' => '정답은 탄소세를 먼저 시행하는 것이에요.'];
    check(!str_contains($help('뭘 써야 해요?'), '정답은'), 'A reply that gives a verdict falls back');
    $runtime->reply = ['kind' => 'off_topic', 'reply' => ''];
    $off = $help('오늘 급식 뭐야?');
    check(str_contains($off, $first['question']), 'Off-topic help brings the student back to the current question');
    $runtime->reply = ['kind' => 'invented'];
    check($help('???') !== '', 'Unknown help output still gets a fixed reply');
    check(InterviewAI::similarity('창가 화분은 빛을 받아 잘 자란다', '창가 화분은 빛을 받아서 잘 자라요') >= 0.6 && InterviewAI::similarity('질문을 나눠 읽어 보세요', '창가 화분은 빛을 받아 잘 자란다') < 0.3,
        'Paraphrase similarity separates close rewording from unrelated text');
    $common = $argumentRubric;
    $common[0]['coreQuestions'] = [
        ['question'=>'어느 정책을 우선 시행하겠어요?', 'followUp'=>'먼저 시행하려는 정책의 이름을 말해 줄래요?'],
        ['question'=>'그 선택을 뒷받침하는 근거는 무엇인가요?', 'followUp'=>'그 근거가 선택과 어떻게 연결되나요?'],
    ];
    [$choice, $reason] = $common[0]['coreQuestions'];
    $before = count($runtime->inputs);
    $opened = InterviewAI::next('교통 정책', $common, [], 3);
    check($opened['question'] === $choice['question'] && $opened['basis']['kind'] === 'core'
        && count($runtime->inputs) === $before, 'Everyone starts with the same exact teacher-approved first task');
    $dialogue = [
        ['role'=>'assistant', 'text'=>$choice['question']],
        ['role'=>'student', 'text'=>'이동비가 부담인 가정이 이용하기 쉽도록 무상 환승부터 시행하겠어요.'],
        ['role'=>'help', 'text'=>'도움말에만 담긴 설명'],
    ];
    $runtime->reply = ['items'=>[['criterion'=>1, 'score'=>3, 'evidenceRef'=>'1.1']]];
    $runtime->commonReplies = ['core_coverage'=>['q2'=>'1.1'], 'verify_core'=>['q2'=>'1.1'],
        'core_probe'=>['q1'=>'none']];
    $early = InterviewAI::next('교통 정책', $common, $dialogue, 3);
    $calls = array_slice($runtime->inputs, $before);
    check(array_column($calls, 'mode') === ['core_coverage','verify_core','core_probe','grade','verify_grade','plan_grade_roles','read_grade_roles']
        && $early['grade']['total'] === 3 && $early['coveredEarlier'] === [2=>'1.1']
        && $calls[1]['checks']['q2']['studentQuote'] === $dialogue[1]['text'] && count($calls[0]['transcript']) === 2
        && !isset($calls[2]['checks']['q2']),
        'Spontaneous evidence may cover another complete task only with an independent check of real answer text. Help is excluded');
    $runtime->commonReplies['verify_core'] = ['q2'=>'none'];
    $runtime->commonReplies['core_probe'] = ['q1'=>'1.1', 'q2'=>'none'];
    $next = InterviewAI::next('교통 정책', $common, $dialogue, 2);
    check($next['question'] === $reason['question'] && $next['basis']['coreId'] === 2 && $next['basis']['kind'] === 'core',
        'An unconfirmed claim earns an actual opportunity, before any follow-up even when only one slot remains');
    $runtime->commonReplies['core_coverage'] = ['q2'=>'9.9'];
    $before = count($runtime->inputs);
    $weak = InterviewAI::next('교통 정책', $common, $dialogue, 3);
    check($weak === $next && array_column(array_slice($runtime->inputs, $before), 'mode') === ['core_coverage'],
        'Absent evidence references cannot consume the opportunity');
    $more = [...$dialogue, ['role'=>'assistant', 'text'=>$reason['question']], ['role'=>'student', 'text'=>'잘 모르겠어요.']];
    $before = count($runtime->inputs);
    $atLimit = InterviewAI::next('교통 정책', $common, $more, 2);
    check(isset($atLimit['grade']) && array_column(array_slice($runtime->inputs, $before), 'mode') === ['grade','verify_grade','plan_grade_roles','read_grade_roles'],
        'With exactly enough slots for the core tasks, all of them are offered and no probe pushes past the limit');
    $runtime->commonReplies['core_probe'] = ['q1'=>'none','q2'=>'2.1'];
    $probe = InterviewAI::next('교통 정책', $common, $more, 3);
    check($probe['question'] === $reason['followUp'] && $probe['basis']['coreId'] === 2 && $probe['basis']['kind'] === 'followUp'
        && $probe['basis']['followUpEvidenceRef'] === '2.1',
        'Only the identical approved probe can be selected for the specific unclear response');
    $end = [...$more, ['role'=>'assistant', 'text'=>$reason['followUp']], ['role'=>'student', 'text'=>'확실하지 않아요.']];
    $last = InterviewAI::next('교통 정책', $common, $end, 4);
    check(isset($last['grade']), 'The same probe is never offered twice even if the student stays unsure and there is space');
    $runtime->commonReplies['core_probe'] = ['q1'=>'none','q2'=>'none'];
    $retained = [1=>$opened['basis'], 2=>['kind'=>'followUp','coreId'=>1, 'coveredEarlier'=>[2=>'1.1']]];
    $resumed = [...$dialogue, ['role'=>'assistant','text'=>$choice['followUp']], ['role'=>'student','text'=>'무상 환승이요.']];
    $before = count($runtime->inputs);
    $done = InterviewAI::next('교통 정책', $common, $resumed, 3, '', null, $retained);
    check(isset($done['grade']) && $done['coveredEarlier'] === [2=>'1.1']
        && !in_array('core_coverage', array_column(array_slice($runtime->inputs, $before), 'mode'), true),
        'A committed spontaneous response and already asked prompts remain recognized after reload');

    $runtime->commonReplies = ['core_coverage'=>['q2'=>'1.1'], 'verify_core'=>['q2'=>'1.1'], 'core_probe'=>['q1'=>'none']];
    $stepResults = [];
    $interrupt = true;
    $runStep = static function (array $payload, callable $execute) use (&$stepResults, &$interrupt): array {
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        if ($interrupt && $payload['mode'] === 'verify_core') {
            throw new \OJ\EssayInterview\InterviewFailure('gateway.uncertain');
        }
        return $stepResults[$hash] ??= $execute();
    };
    $before = count($runtime->inputs);
    rejects(fn () => InterviewAI::next('교통 정책', $common, $dialogue, 3, '', null, [], $runStep));
    check(array_column(array_slice($runtime->inputs, $before), 'mode') === ['core_coverage'] && count($stepResults) === 1,
        'Only the completed coverage selection survives an unavailable verification call');
    $before = count($runtime->inputs);
    $interrupt = false;
    $recovered = InterviewAI::next('교통 정책', $common, $dialogue, 3, '', null, [], $runStep);
    check($recovered['grade']['total'] === 3 && $recovered['coveredEarlier'] === [2=>'1.1'] && count($stepResults) === 3
        && array_column(array_slice($runtime->inputs, $before), 'mode') === ['verify_core','core_probe','grade','verify_grade','plan_grade_roles','read_grade_roles'],
        'Retry resumes from the independent verifier and still requires a real grade and its independent review');
    foreach ([['q2'=>'99.99'], ['q2'=>'1.1','extra'=>'unused'], [], ['q2'=>1]] as $invalid) {
        $stepResults = [];
        $runtime->commonReplies['core_coverage'] = $invalid;
        $safe = InterviewAI::next('교통 정책', $common, $dialogue, 3, '', null, [], $runStep);
        check($stepResults === [] && $safe['question'] === $reason['question'], 'An invalid shape or citation cannot be cached or skip a question');
    }
    $stepResults = [];
    $runtime->commonReplies['core_coverage'] = ['q2'=>'1.1'];
    $runtime->commonReplies['verify_core'] = ['q2'=>'answered'];
    $safe = InterviewAI::next('교통 정책', $common, $dialogue, 3, '', null, [], $runStep);
    check(count($stepResults) === 1 && $safe['question'] === $reason['question'],
        'The independent verifier must confirm the exact proposed reference before an opportunity can be skipped');
    $cachedMalformed = static fn (array $payload, callable $execute): array => ['q2'=>'99.99'];
    check(InterviewAI::next('교통 정책', $common, $dialogue, 3, '', null, [], $cachedMalformed)['question'] === $reason['question'],
        'Results read back from a checkpoint pass the same validation as live replies');
    $original = '“공유할 수 있나요?”라고 했는데, 누가 사진을 볼 수 있나요?';
    check(TeacherPersona::question($original, 'calm') === $original && TeacherPersona::question($original, '') === $original
        && TeacherPersona::question($original, 'formal') === '“공유할 수 있나요?”라고 했는데, 누가 사진을 볼 수 있습니까?'
        && TeacherPersona::question($original, 'friendly') === '“공유할 수 있나요?”라고 했는데, 누가 사진을 볼 수 있니?',
        'The same information-ethics question changes register without changing a quoted question or adding a hint');
    check(TeacherPersona::question('무엇을 확인했니?', 'formal') === '무엇을 확인했습니까?'
        && TeacherPersona::question('What would you share?', 'formal') === 'What would you share?',
        'A familiar informal verb inflects correctly; an unfamiliar authored sentence is preserved verbatim');
    $response = '볼 수 있는 범위가 서로 다르다는 점을 알고 있군요. 두 곳에서 누가 볼 수 있는지 말해 줄래요?';
    check(TeacherPersona::question($response, 'formal') === '볼 수 있는 범위가 서로 다르다는 점을 짚어 주셨습니다. 두 곳에서 누가 볼 수 있는지 말해 주시겠습니까?'
        && TeacherPersona::question($response, 'friendly') === '볼 수 있는 범위가 서로 다르다는 점을 알고 있구나. 두 곳에서 누가 볼 수 있는지 말해 줄래?',
        'The acknowledgement and question from the live ethics interview both use the selected voice');
    $response = '다르게 생각했군요. 그렇다면 사진을 공유할 때 어떤 점을 주의해야 할까요?';
    check(TeacherPersona::question($response, 'formal') === '다르게 보셨습니다. 그렇다면 사진을 공유할 때 어떤 점을 주의해야 합니까?'
        && TeacherPersona::question($response, 'friendly') === '다르게 생각했구나. 그렇다면 사진을 공유할 때 어떤 점을 주의해야 할까?'
        && TeacherPersona::question($response, 'calm') === $response, 'Multi-sentence live follow-up retains the same question in all three voices');
    $response = '“주의해야 할까요? 그렇군요.”라고 말했네요. 두 조건을 구별하는군요. 어느 쪽 사진일까요?';
    check(TeacherPersona::question($response, 'formal') === '“주의해야 할까요? 그렇군요.”라고 말했다고 이해했습니다. 두 조건을 구별하는 것으로 이해했습니다. 어느 쪽 사진입니까?'
        && TeacherPersona::question($response, 'friendly') === '“주의해야 할까요? 그렇군요.”라고 말했네. 두 조건을 구별하는구나. 어느 쪽 사진일까?',
        'Quoted questions and acknowledgements stay verbatim while three outer sentence endings change');
    $response = 'What happened? 어느 쪽인가요?';
    check(TeacherPersona::question($response, 'formal') === 'What happened? 어느 쪽입니까?'
        && TeacherPersona::question('낯선 관용 표현일세. 어느 쪽인가요?', 'formal') === '낯선 관용 표현일세. 어느 쪽입니까?'
        && TeacherPersona::question('친구에게 어떤 내용을 말해 줄 건가요?', 'friendly') === '친구에게 어떤 내용을 말해 줄 거야?',
        'Unknown endings retain the original phrasing and a spoken question never gains a stock introduction');
    $material = '저작자가 직접 정한 복제 조건은 비밀입니다.';
    $criteria = [['label' => '공유 판단', 'goal' => '행동 선택', 'max' => 2, 'unobservedScore' => 0,
        'levels' => [['score' => 0, 'description' => '근거 미확인'], ['score' => 2, 'description' => '공유 기준을 제시한다.']]]];
    $transcript = [['role' => 'assistant', 'text' => $original], ['role' => 'student', 'text' => '친구에게 먼저 물어봐요.']];
    $item = ['label' => '공유 판단', 'score' => 2, 'max' => 2, 'observed' => true, 'reason' => '확인됨',
        'evidence' => '1번 답변 · 친구에게 먼저 물어봐요.'];
    $grade = ['items' => [$item], 'total' => 2, 'max' => 2];
    $policy = ['criteria' => $criteria, 'material' => $material, 'subject' => '정보'];
    $runtime->commonReplies['feedback'] = ['items' => [['score' => 0, 'evidence' => '변조', 'strength' => '“친구가 허락했다”라고 했네요.',
        'rethink' => $material, 'next' => '“친구는 공개에 동의했다”라는 발언을 다시 보세요.']]];
    $nextSteps = [];
    foreach (['calm','formal','friendly'] as $tone) {
        $graded = AdaptiveAI::feedback($policy + ['tone' => $tone], [], $grade, $transcript, []);
        $feedback = $graded['items'][0];
        check($graded['total'] === 2 && array_intersect_key($feedback, $item) === $item
            && str_contains($feedback['strength'], '“친구에게 먼저 물어봐요.”') && $feedback['rethink'] === ''
            && !str_contains($feedback['next'], '친구는 공개에 동의했다'), 'Only real evidence can support the teacher’s feedback; a draft cannot alter any grade field');
        $input = $runtime->inputs[array_key_last($runtime->inputs)];
        check($input['subject'] === '정보' && str_contains($input['modeGuide'], TeacherPersona::voice($tone)), 'Feedback uses the selected subject and voice');
        $nextSteps[] = $feedback['next'];
    }
    check(count(array_unique($nextSteps)) === 3, 'The same practice activity is expressed in all three registers');
    $runtime->commonReplies['help'] = ['kind' => 'aid', 'id' => 1];
    $help = InterviewAI::help('상황', $original, '가정이 뭐예요?', $aids, [], [], [], ['subject' => '정보', 'tone' => 'friendly']);
    check($help === $aids[0]['explanation'], 'Teacher-approved help card remains verbatim in a different voice');

    $askAdaptive = static function (string $mode, string $topic, string $opening, string $goal, string $answer, array $draft,
        array $previous = [], ?array $ledger = null, ?array $clock = null, string $second = '', int $limit = 6, string $label = '') use ($runtime): array {
        $criterion = ['label' => $label ?: $goal, 'goal' => $goal, 'levels' => [], 'coreQuestions' => [['question' => $opening]]];
        $policy = ['criteria' => [$criterion], 'material' => '축제 게시판은 방문객 모두가 볼 수 있다.'];
        $target = ['id' => 't1', 'aim' => 'explain', 'units' => [], 'evidence' => $goal, 'question' => $opening];
        $blueprint = ['criteria' => [['targets' => [$target], 'openers' => [$opening]]]];
        if ($second !== '') {
            $policy['criteria'][] = array_replace($criterion, ['label' => '두 번째 목표', 'coreQuestions' => [['question' => $second]]]);
            $blueprint['criteria'][] = ['targets' => [array_replace($target, ['id' => 't2', 'question' => $second])], 'openers' => [$second]];
        }
        $ctx = compact('mode', 'policy', 'blueprint', 'topic', 'limit', 'clock') + ['units' => []];
        $start = AdaptiveAI::start($policy, $blueprint, $mode);
        $runtime->commonReplies['adaptive_turn'] = $draft + ['responseType' => 'misconception', 'level' => 1,
            'quote' => $answer, 'unitVerdicts' => [], 'misconception' => 'none', 'newMisconception' => '', 'covered' => [],
            'questionType' => 'consequence', 'support' => 1, 'focus' => '축제 게시판', 'transition' => ''];
        return AdaptiveAI::next($ctx, [['role' => 'assistant', 'text' => $start['question']], ...$previous, ['role' => 'student', 'text' => $answer]], $ledger ?? $start['ledger']);
    };
    $classAnswer = '학급 대화방은 우리 반 친구만 볼 것 같아요. 축제 게시판은 학교 안에 있으니 똑같지 않을까요?';
    $opening = '학급 대화방과 축제 게시판에서 사진을 볼 수 있는 사람은 어떻게 다른가요?';
    foreach (['fixed', 'hybrid', 'adaptive'] as $mode) {
        foreach ([
            ['followUp' => '그 생각대로라면 어떤 일이 일어날까요?'],
            ['followUp' => '축제 게시판에서 어떤 일이 일어날까요?'],
            ['questionType' => 'clarify', 'support' => 4, 'followUp' => '다른 학급 친구도 볼 수 있지요?'],
            ['focus' => '미공개 모범답안', 'followUp' => '축제 게시판은 방문객 모두가 볼 수 있다. 누가 읽을까요?'],
        ] as $draft) {
            $result = $askAdaptive($mode, '축제 사진 공유', $opening, '사진의 공개 범위 비교', $classAnswer, $draft);
            check($result['question'] === '축제 게시판에서는 누가 볼 수 있나요?' && $result['basis']['support'] === 1
                && $result['ledger']['answers'][1]['response'] === 'misconception', "$mode uses the unresolved venue without explaining the answer or changing the judgement");
        }
        $grounded = '축제 게시판에 붙인 사진은 그 앞에서 누가 볼 수 있나요?';
        $good = $askAdaptive($mode, '축제 사진 공유', $opening, '사진의 공개 범위 비교', $classAnswer, ['followUp' => $grounded]);
        check($good['question'] === $grounded, "$mode keeps a concrete model-drafted question");
        $corrected = $askAdaptive($mode, '축제 사진 공유', $opening, '사진의 공개 범위 비교', '축제 게시판은 외부 방문객도 볼 수 있어서 대화방과 달라요.',
            ['responseType' => 'correct', 'level' => 3, 'questionType' => 'reconstruct', 'followUp' => '처음 생각을 어떻게 고치고 싶나요?'],
            [['role' => 'student', 'text' => $classAnswer], ['role' => 'assistant', 'text' => $good['question']]], $good['ledger']);
        check(!empty($corrected['finish']) && $corrected['ledger']['targets']['t1']['revised'], "$mode counts the actual correction and does not ask for the audience or reconstruction again");
        $action = $askAdaptive($mode, '축제 사진 공유', $opening, '공개 범위를 비교하고 공유 여부를 결정한다.', '축제 게시판은 외부 방문객도 볼 수 있어요.',
            ['responseType' => 'partial', 'questionType' => 'clarify', 'followUp' => '축제 게시판에 붙인 사진은 누가 볼 수 있나요?'],
            [['role' => 'student', 'text' => $classAnswer], ['role' => 'assistant', 'text' => $good['question']]], $good['ledger']);
        check($action['question'] === '축제 게시판에 올리기 전에 무엇을 하겠어요?', "$mode requests the remaining sharing action without a hint or another audience question");
        $transfer = $askAdaptive($mode, '축제 사진 공유', $opening, '공개 범위를 새로운 상황에 적용한다.', '축제 게시판은 외부 방문객도 볼 수 있어서 대화방과 달라요.',
            ['responseType' => 'correct', 'level' => 3, 'questionType' => 'transfer', 'followUp' => '새로운 상황에 방금 생각을 어떻게 적용할 수 있을까요?'],
            [['role' => 'student', 'text' => $classAnswer], ['role' => 'assistant', 'text' => $good['question']]], $good['ledger']);
        check($transfer['basis']['questionType'] === 'transfer' && str_contains($transfer['question'], '축제 게시판 말고 다른 곳')
            && str_contains($transfer['question'], '누가 볼 수'), "$mode elicits audience in a learner-selected new context when transfer is required");
    }
    $adaptiveInputs = array_filter($runtime->inputs, static fn (array $input): bool => $input['mode'] === 'adaptive_turn');
    $modelInput = end($adaptiveInputs);
    check($modelInput['questionPlan']['misconception'] === 'consequence'
        && array_diff(array_filter(array_values($modelInput['questionPlan'])), $modelInput['output_contract']['json_schema']['properties']['questionType']['enum']) === [],
        'Every non-empty question plan entry is an actual question type');
    $procedure = $askAdaptive('adaptive', '대출 기간 알림을 시험하기', '어떤 입력으로 알림을 시험하겠어요?', '입력과 예상 출력을 정해 검증한다.',
        '대출 기간은 아무 숫자나 넣어 보면 돼요.', ['responseType' => 'partial', 'focus' => '대출 기간', 'questionType' => 'wrong', 'followUp' => '']);
    check(str_contains($procedure['question'], '대출 기간') && str_contains($procedure['question'], '입력') && !str_contains($procedure['question'], '근거'),
        'An invalid procedure draft elicits a concrete learner-selected input using the public task and a real student term');
    $consentQuestion = '친구의 사진을 축제 게시판에 올릴지 어떻게 결정하겠어요?';
    $sharingProcedure = '사진을 공유할 때 동의 여부를 확인하는 절차를 적용한다.';
    $priorPermission = '같은 사진이니까 대화방에서 올려도 된다고 했으면 축제 게시판에도 그냥 올려도 될 것 같아요.';
    $genericStep = '대화방에 관한 일을 직접 한다면 어느 단계부터 시작하겠어요?';
    foreach (['fixed', 'hybrid', 'adaptive'] as $mode) {
        $probe = $askAdaptive($mode, '축제 사진 공유', $consentQuestion, '사진을 공유할 때 자신의 행동을 결정한다.', $priorPermission,
            ['focus' => '대화방', 'followUp' => $genericStep], label: '동의 절차');
        check($probe['question'] === '‘대화방에서 올려도 된다’는 말은 어디까지 허락한다는 뜻으로 이해했나요?'
            && $probe['ledger']['answers'][1]['response'] === 'misconception', "$mode probes the student's interpretation of prior permission without supplying the answer");
        $scopedDraft = '대화방에서 받은 허락이 어느 범위까지라고 생각했나요?';
        $accepted = $askAdaptive($mode, '축제 사진 공유', $consentQuestion, $sharingProcedure, $priorPermission,
            ['focus' => '대화방', 'followUp' => $scopedDraft]);
        check($accepted['question'] === $scopedDraft, "$mode keeps an appropriate open follow-up about the student's assumption");
    }
    $actionQuestion = '사진을 올리기 전에 친구에게 어떤 말을 할 건가요?';
    $actionProbe = $askAdaptive('adaptive', '축제 사진 공유', $consentQuestion, $sharingProcedure,
        '대화방에 올려도 된다고 했지만 축제 게시판은 다시 친구에게 물어볼 거예요.',
        ['responseType' => 'partial', 'questionType' => 'clarify', 'focus' => '친구', 'followUp' => $actionQuestion]);
    check($actionProbe['question'] === $actionQuestion, 'A student already seeking fresh permission can demonstrate the actual next step');
    $artsProbe = $askAdaptive('adaptive', '공연 음악 사용', '동아리 공연에 음악을 쓸지 어떻게 정하겠어요?', '음악 사용에 대한 허락을 확인하는 절차를 적용한다.',
        '지난번에 허락을 받았으니 같은 음악을 이번에도 그냥 써도 돼요.', ['focus' => '음악', 'followUp' => '음악에 관한 일을 어느 단계부터 시작하겠어요?']);
    check(str_contains($artsProbe['question'], '그때 받은 허락이 어떤 경우까지'), 'A permission assumed to carry over is probed in other subjects without mentioning photo-sharing venues');
    $consentGoal = '사진의 게시 목적과 공개 범위를 친구에게 설명하고 동의 여부에 따라 게시를 결정한다.';
    $consentAnswer = '게시판을 누가 볼 수 있는지 먼저 확인하고, 사진 속 친구에게 우리 반 밖의 사람도 본다는 것과 학교 축제를 소개하려고 올린다는 목적을 설명할 거예요. 친구가 그 범위와 목적에 동의하면 올리고, 거절하면 올리지 않을 거예요.';
    $repeated = '친구에게 동의를 구할 때 어떤 내용을 구체적으로 말해줄 건가요?';
    $parts = [['answer' => 1, 'quote' => '우리 반 밖의 사람도 본다는 것과 학교 축제를 소개하려고 올린다는 목적'],
        ['answer' => 1, 'quote' => '동의하면 올리고, 거절하면 올리지 않을 거예요.']];
    foreach (['fixed', 'hybrid', 'adaptive'] as $mode) {
        $draft = ['responseType' => 'partial', 'level' => 2, 'questionType' => 'clarify', 'followUp' => $repeated];
        $runtime->commonReplies['verify_current_target'] = ['decision' => 'complete', 'evidence' => $parts];
        $finished = $askAdaptive($mode, '축제 사진 공유', $consentQuestion, $consentGoal, $consentAnswer, $draft);
        check(!empty($finished['finish']) && $finished['ledger']['targets']['t1']['completionEvidence'] === $parts
            && $finished['ledger']['answers'][1]['level'] === 2 && !isset($finished['grade']), "$mode closes the demonstrated task without repeating consent or assigning an estimated score");
        foreach ([['decision' => 'probe', 'evidence' => []], ['decision' => 'complete', 'evidence' => []],
            ['decision' => 'complete', 'evidence' => [['answer' => 1, 'quote' => '게시 목적과 범위를 말하고 허락을 받는다.']]],
            ['decision' => 'complete', 'evidence' => [['answer' => 7, 'quote' => '먼저']]]] as $unconfirmed) {
            $runtime->commonReplies['verify_current_target'] = $unconfirmed;
            $incomplete = $askAdaptive($mode, '축제 사진 공유', $consentQuestion, $consentGoal, '친구에게 먼저 물어봐요.', $draft);
            check(isset($incomplete['question']) && !isset($incomplete['ledger']['targets']['t1']['completionEvidence']), "$mode keeps the opportunity when the evidence is incomplete or unverified");
        }
    }
    $runtime->commonReplies['verify_current_target'] = ['decision' => 'complete', 'evidence' => $parts];
    $second = '사진을 내린 뒤 친구에게 어떤 말을 하겠어요?';
    $nextTarget = $askAdaptive('fixed', '축제 사진 공유', $consentQuestion, $consentGoal, $consentAnswer, $draft, second: $second);
    check($nextTarget['basis']['target'] === 't2' && $nextTarget['question'] === $second, 'Confirmed current coverage preserves the next common question');
    $review = end($runtime->inputs);
    check($review['mode'] === 'verify_current_target' && !isset($review['currentTarget']['level'])
        && $review['transcript'][1]['answer'] === 1 && !isset($review['transcript'][0]['answer']),
        'The coverage reviewer sees numbered student utterances and rubric descriptions without a predicted grade');
    foreach ([[['startsAt' => 1000, 'deadlineAt' => 1100, 'now' => 1050], $second, 6],
        [['startsAt' => 1000, 'deadlineAt' => 1100, 'now' => 1100], '', 6], [null, $second, 2]] as [$clock, $pending, $limit]) {
        $before = count($runtime->inputs);
        $askAdaptive('fixed', '축제 사진 공유', $consentQuestion, $consentGoal, $consentAnswer, $draft, clock: $clock, second: $pending, limit: $limit);
        check(!in_array('verify_current_target', array_column(array_slice($runtime->inputs, $before), 'mode'), true),
            'No completion check when time belongs to the next target, the clock expired, or the remaining turn is reserved');
    }
    unset($runtime->commonReplies['verify_current_target']);
    $topic = '학교 축제 현장 보도';
    $opening = '체육관에서 인터넷 연결이 끊긴다면 취재 방법을 어떻게 바꾸겠어요?';
    $goal = '현장 조건에 맞게 취재 방법을 바꾸고 그 이유를 설명한다.';
    $choice = '영상을 녹화해서 올릴래요.';
    $reason = '생중계하면 말이 끊겨 잘못 전해질 수 있으니까요.';
    $high = ['responseType' => 'correct', 'level' => 4, 'questionType' => 'evidence', 'focus' => '체육관', 'followUp' => $opening];
    $missingReason = $askAdaptive('hybrid', $topic, $opening, $goal, $choice, $high + ['reasonEvidence' => ['answer' => 1, 'quote' => $reason]]);
    check($missingReason['basis']['questionType'] === 'evidence' && str_contains($missingReason['question'], '까닭'),
        'A choice without a genuine reason gets a neutral opportunity even if the first reader claims independent application');
    $enough = $askAdaptive('hybrid', $topic, $opening, $goal, $reason, $high + ['reasonEvidence' => ['answer' => 2, 'quote' => $reason]],
        [['role' => 'student', 'text' => $choice], ['role' => 'assistant', 'text' => $missingReason['question']]], $missingReason['ledger']);
    check(!empty($enough['finish']), 'A later authentic reason completes the same choice without another reason question');
    foreach (['보호할 대상을 하나 고른다.', '주어진 근거에서 알맞은 사례를 고른다.', '원인을 한 가지 고른다.', '이유 설명 없이 대상을 구별한다.'] as $identifyGoal) {
        $identification = $askAdaptive('fixed', $topic, '영상에서 보호할 대상을 하나 골라 줄래요?', $identifyGoal, '친구 얼굴이요.', $high);
        check(!empty($identification['finish']), 'An identification rubric does not require a reason to be volunteered: ' . $identifyGoal);
    }
    $state = ['support' => 1, 'misconception' => false, 'transferAsked' => true, 'reconstructAsked' => false];
    check(AdaptiveAI::intended('no_reason', 3, $state, false, true) === ['evidence', 'clarify'],
        'After a transfer it is still possible to supply the required missing reason');
    $atBudget = $askAdaptive('fixed', $topic, $opening, $goal, $choice, $high, second: '게시 전에 무엇을 확인하겠어요?', limit: 2);
    check($atBudget['basis']['target'] === 't2', 'A missing reason does not consume the next common question slot');

    $runtime->commonReplies = [];
    $rubric = [['label' => '기자 업무 변화', 'goal' => '업무의 변화를 스스로 짚고 설명한다.', 'unobservedScore' => 0,
        'levels' => [['score' => 0, 'description' => '수행이 드러나지 않는다.'], ['score' => 1, 'description' => '달라진 업무를 짚는다.'],
            ['score' => 3, 'description' => '기술과 업무 변화의 관계를 설명한다.']]]];
    $echo = '현장에서 바로 방송해요.';
    $shown = '이제 기자가 현장에서 바로 방송해요. 기자의 업무에서 무엇이 달라졌을까요?';
    $turns = [['role' => 'assistant', 'text' => '축제 보도는 어떻게 달라졌나요?', 'shownQuestion' => $shown],
        ['role' => 'student', 'text' => $echo], ['role' => 'assistant', 'text' => '다른 업무는 어떻게 달라졌어요?'],
        ['role' => 'student', 'text' => '아직 모르겠어요.']];
    $runtime->reply = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '1.1']]];
    $runtime->gradeReview = ['items' => [['criterion' => 1, 'score' => 1, 'evidenceRef' => '1.1', 'evidenceOrigin' => 'supplied_only']]];
    $before = count($runtime->inputs);
    $echoGrade = InterviewAI::next($topic, $rubric, $turns, 2)['grade'];
    $calls = array_column(array_slice($runtime->inputs, $before), null, 'mode');
    check($calls['grade']['transcript'][0]['text'] === $shown && $calls['verify_grade']['transcript'][0]['text'] === $shown
        && $echoGrade['total'] === 0 && !$echoGrade['items'][0]['observed'],
        'Both graders compare the displayed question with the response; repeating its proposition cannot earn the proposed point');
    $runtime->commonReplies['find_grade_evidence'] = ['c1s1r1' => ['verdict' => 'shown', 'evidenceRef' => '1.1', 'quote' => $echo],
        'c1s3r1' => ['verdict' => 'absent', 'evidenceRef' => 'none', 'quote' => '']];
    $runtime->commonReplies['confirm_grade_evidence'] = ['c1s1r1' => 'shown'];
    $runtime->commonReplies['verify_recovered_origin'] = ['c1' => 'supplied_only'];
    $dispute = InterviewAI::next($topic, $rubric, $turns, 2)['grade'];
    check($dispute['total'] === 0 && $dispute['items'][0]['holdForReview'] && $dispute['items'][0]['evidenceReview']['originCheck']['quote'] === $echo,
        'Recovery of the same supplied answer cannot silently restore credit');
    $later = '기사가 바로 나가니까 보내기 전에 현장에서 사실을 확인해요.';
    $turns[3]['text'] = $later;
    $runtime->commonReplies['find_grade_evidence']['c1s1r1'] = ['verdict' => 'shown', 'evidenceRef' => '2.1', 'quote' => $later];
    $runtime->commonReplies['verify_recovered_origin'] = ['c1' => 'student'];
    $recovered = InterviewAI::next($topic, $rubric, $turns, 2)['grade'];
    check($recovered['total'] === 1 && str_contains($recovered['items'][0]['evidence'], $later) && empty($recovered['items'][0]['holdForReview']),
        'Independently confirmed later student work survives an initial supplied-only rating');
    $runtime->commonReplies = [];
    $choiceQuestion = '영상에 나온 친구 얼굴과 음악 중 보호할 대상을 하나 고를래요?';
    $identify = [['label' => '대상 식별', 'unobservedScore' => 0, 'levels' => [
        ['score' => 0, 'description' => '대상을 고르지 못한다.'], ['score' => 1, 'description' => '보호할 대상을 하나 고른다.']]]];
    $runtime->gradeReview = ['checks' => [['criterion' => 1, 'verdict' => 'supported']]];
    $chosen = InterviewAI::next($topic, $identify, [['role' => 'assistant', 'text' => $choiceQuestion],
        ['role' => 'student', 'text' => '친구 얼굴']], 1)['grade'];
    check($chosen['total'] === 1 && $chosen['items'][0]['observed'], 'Choosing a named item earns identification credit even with identical words');
    $runtime->success = false;
    $unobserved = ['items' => [array_replace($item, ['score' => 0, 'observed' => false, 'evidence' => ''])], 'total' => 0, 'max' => 2];
    $offline = AdaptiveAI::feedback($policy + ['tone' => 'friendly'], [], $unobserved, [], []);
    check($offline['items'][0]['strength'] === '' && str_ends_with($offline['items'][0]['next'], '봐.') && $offline['total'] === 0,
        'Unavailable model yields a practice suggestion without inventing achievement or changing a score');
    rejects(fn () => InterviewAI::next('탄소세', $rubric, [], 3));
    $runtime->available = false;
    rejects(fn () => InterviewAI::next('탄소세', $rubric, [], 3));
    echo "Interview AI contract OK\n";
}
