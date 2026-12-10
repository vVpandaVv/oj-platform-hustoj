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
    use CodingPanda\OjPlatform\Kernel\Autoloader;
    use OJ\EssayInterview\Core\Plugin;
    use OJ\EssayInterview\InterviewAI;
    use OJ\EssayInterview\InterviewFailure;
    use OJ\EssayInterview\SocraticAI;

    require dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php';
    Autoloader::register(dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform');
    foreach (['AssignmentInput', 'InterviewFailure', 'InterviewAI', 'TeacherPersona', 'AdaptiveAI', 'SocraticAI'] as $file) {
        require_once dirname(__DIR__) . '/src/' . $file . '.php';
    }
    function get_current_user_id(): int { return 17; }

    /** Synthetic provider only: production InterviewAI task/actor/callback/DTO path is retained. */
    final class SocraticTestRuntime
    {
        public array $inputs = [];
        public array $primary = [];
        public ?array $secondary = null;
        public ?string $question = null;
        public int $criterion = 1;
        public int $questions = 0;
        public array $review = ['safe' => true, 'grounded' => true, 'neutral' => true];
        /** Reviews returned before $review, one per review request. */
        public array $reviewQueue = [];
        public bool $success = true;
        public ?string $failedMode = null;
        public ?string $problemCode = null;
        public bool $available = true;
        public function snapshot(?string $key = null): self { return $this; }
        public function status(): string { return 'accepted'; }
        public function aiTasks(): self { return $this; }
        public function isAvailable(): bool { return $this->available; }
        public function execute(AddonAiTaskRequestV1 $request): self
        {
            $this->inputs[] = $request->input();
            return $this;
        }
        public function isSuccessful(): bool { return $this->success && end($this->inputs)['mode'] !== $this->failedMode; }
        public function problem(): ?object
        {
            return $this->problemCode === null ? null : new class($this->problemCode) {
                public function __construct(private string $value) {}
                public function code(): string { return $this->value; }
            };
        }
        public function output(): array
        {
            $input = end($this->inputs);
            return match ($input['mode']) {
                'socratic_question' => ['criterion' => $this->criterion,
                    'question' => $this->question ?? '이 상황의 ' . (++$this->questions) . '번째 관점에서 어떤 판단을 하겠어요?',
                    'purpose' => 'diagnose', 'gap' => '아직 확인하지 못한 판단 근거'],
                'socratic_question_review' => $this->reviewQueue ? array_shift($this->reviewQueue) : $this->review,
                'socratic_observe' => ['items' => $this->primary],
                'socratic_verify' => ['items' => $this->secondary ?? $this->primary],
                default => throw new LogicException('Unexpected AI mode: ' . $input['mode']),
            };
        }
    }
    $checks = [];
    function check(bool $condition, string $message): void
    {
        global $checks;
        if (!$condition) { throw new LogicException($message); }
        $checks[] = $message;
    }
    function rejects(callable $action, string $stage, string $message): void
    {
        try { $action(); }
        catch (InterviewFailure $error) {
            check($error->stage === $stage, $message . ' [' . $error->stage . ']');
            return;
        }
        throw new LogicException($message . ': accepted');
    }
    function fixture(int $count = 1): array
    {
        $criteria = $plan = [];
        for ($i = 1; $i <= $count; $i++) {
            $criteria[] = ['label' => '판단 기준 ' . $i, 'max' => 10, 'unobservedScore' => 5,
                'standardCodes' => ['9정05-01'], 'goal' => '조건에 따른 판단',
                'levels' => [
                    ['score' => 0, 'description' => '상황의 조건과 명시적으로 어긋나는 판단을 함', 'achievementLevel' => '미도달'],
                    ['score' => 5, 'description' => '선택은 적절하지만 조건을 연결하지 못함', 'achievementLevel' => '기초'],
                    ['score' => 10, 'description' => '조건을 확인해 적절한 결정을 내림', 'achievementLevel' => '충분'],
                ],
                // This legacy poison must not become a first question or a question-count budget.
                'coreQuestions' => [['question' => '절대로 학생에게 제공하지 않을 고정 질문입니다?']]];
            $plan[] = ['evidence' => '학생이 주어진 조건에서 어떤 판단을 하는지 확인',
                'publicContext' => '학생회 사진을 게시할지 정해야 합니다. 사진 속 사람에게 공개해도 되는지 물을 수 있습니다. 사례 ' . $i];
        }
        return ['mode' => 'socratic', 'limit' => null, 'topic' => '디지털 사회의 판단',
            'policy' => ['dialoguePolicy' => ['kind' => 'socratic', 'version' => 1], 'criteria' => $criteria,
                'standards' => [['code' => '9정05-01', 'text' => '디지털 사회의 생활을 이해하고 실천한다.']],
                'material' => '이 문장은 교사만 보는 비공개 판단 자료이므로 질문에 그대로 옮기면 안 됩니다.'],
            'blueprint' => ['kind' => 'socratic', 'version' => 1, 'criteria' => $plan], 'units' => []];
    }
    function provider(): SocraticTestRuntime
    {
        $runtime = new SocraticTestRuntime();
        Plugin::$context = $runtime;
        return $runtime;
    }
    function observation(int $id, ?int $score = null, array $evidence = [], array $boundary = [], bool $settled = false,
        string $origin = 'student', string $state = 'insufficient'): array
    {
        return ['criterion' => $id, 'state' => $score === null ? $state : 'scored', 'score' => $score,
            'origin' => $origin, 'evidence' => $evidence, 'boundaryEvidence' => $boundary, 'settled' => $settled,
            'gap' => '조건에 대한 판단 근거', 'reason' => '학생 원문과 등록된 수행 기술을 대조했습니다.'];
    }
    function answer(array $result, string $text, array $messages = []): array
    {
        return [...$messages, ['role' => 'assistant', 'text' => $result['question']], ['role' => 'student', 'text' => $text]];
    }

    if (defined('OJEI_SOCRATIC_AI_FIXTURE_ONLY') && OJEI_SOCRATIC_AI_FIXTURE_ONLY) { return; }

    $context = fixture(); $runtime = provider(); $callbacks = 0;
    $first = SocraticAI::start($context, static function () use (&$callbacks): void { $callbacks++; });
    check($callbacks === 2 && array_column($runtime->inputs, 'mode') === ['socratic_question', 'socratic_question_review'],
        'First question uses real task DTO and two guarded provider calls, not an approved fixed opener');
    check($first['question'] !== $context['policy']['criteria'][0]['coreQuestions'][0]['question']
        && $first['basis']['publicContext'] === $context['blueprint']['criteria'][0]['publicContext']
        && $first['basis']['criterionIndex'] === 1 && !array_key_exists('level', $first['basis']),
        'Issued question exposes its approved public case and native criterion identity without an invented L0-L4 level');
    check($runtime->inputs[0]['criteria'][0]['standardCodes'] === ['9정05-01']
        && $runtime->inputs[0]['criteria'][0]['levels'][2]['achievementLevel'] === '충분'
        && !isset($runtime->inputs[0]['criteria'][0]['coreQuestions']),
        'Dynamic question receives the exact achievement-standard and teacher-level links');

    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true)];
    $short = SocraticAI::next($context, answer($first, '동의'), $first['ledger']);
    check(($short['finish'] ?? false) && $short['grade']['total'] === 10 && $short['grade']['items'][0]['score'] === 10,
        'A one-word answer can establish the registered performance; answer length does not lower achievement');
    check($short['grade']['finishReason'] === 'evidence_sufficient' && $short['grade']['requiresTeacherReview'] === true,
        'Sufficient achievement stops without teaching to an artificial turn count and still requires teacher review');
    $readers = array_slice($runtime->inputs, -2);
    check($readers[0]['mode'] === 'socratic_observe' && $readers[1]['mode'] === 'socratic_verify'
        && !isset($readers[1]['proposal']) && $readers[0]['transcript'] === $readers[1]['transcript'],
        'Independent second reader receives student source rather than the first score proposal');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, 0, [['answer' => 1, 'segment' => 1]],
        [['answer' => 1, 'segment' => 1]], true)];
    $zero = SocraticAI::next($context, answer($first, '동의 없이 올리겠어요.'), $first['ledger']);
    check($zero['grade']['total'] === 0 && $zero['grade']['items'][0]['assessmentState'] === 'scored'
        && $zero['grade']['items'][0]['observed'] === true, 'Observed wrong performance can be a genuine numeric zero');
    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, 0, [['answer' => 1, 'segment' => 1]],
        [['answer' => 1, 'segment' => 1]], true)];
    rejects(fn () => SocraticAI::next($context, answer($first, '모르겠어요.'), $first['ledger']), 'grade.evidence',
        'Bare uncertainty cannot be turned into a demonstrated zero even if a provider proposes it');
    $runtime->primary = [observation(1, 0, [['answer' => 1, 'segment' => 2]], [['answer' => 1, 'segment' => 2]], true)];
    rejects(fn () => SocraticAI::next($context, answer($first, '모르겠어요.'), $first['ledger']), 'grade.evidence',
        'A non-existent fragment of bare uncertainty cannot bypass the observed-zero evidence check');

    $runtime = provider(); $first = SocraticAI::start($context);
    $unseen = SocraticAI::next($context + ['finish' => true, 'finishReason' => 'time_limit'],
        [['role' => 'assistant', 'text' => $first['question']]], $first['ledger']);
    check($unseen['grade']['total'] === null && $unseen['grade']['items'][0]['score'] === null
        && $unseen['grade']['items'][0]['evidenceStatus'] === 'no_opportunity'
        && $unseen['grade']['finishReason'] === 'time_limit',
        'Engine retains an unobserved null at time limit; only the server may apply a labelled time base score');
    check($unseen['ledger']['criteria']['c1']['score'] === null && $unseen['grade']['items'][0]['observed'] === false,
        'Time termination never manufactures achievement in the dialogue ledger');

    $runtime = provider(); $context2 = fixture(2); $first = SocraticAI::start($context2);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true),
        observation(2, null, [], [], false, 'absent', 'unobserved')];
    $partial = SocraticAI::next($context2 + ['finish' => true, 'finishReason' => 'student_stop'],
        answer($first, '동의'), $first['ledger']);
    check($partial['grade']['total'] === null && $partial['grade']['subtotal'] === 10 && $partial['grade']['max'] === 20
        && array_column($partial['grade']['items'], 'score') === [10, null],
        'Stopping preserves established achievement separately from an unobserved criterion and does not invent a total');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, null, [['answer' => 1, 'segment' => 1]], [], false, 'supplied_only')];
    $helpContext = $context + ['help' => [['turn' => 1, 'question' => '이 말이 뭐예요?', 'reply' => '물어볼 수 있습니다.']]];
    $supplied = SocraticAI::next($helpContext + ['finish' => true, 'finishReason' => 'student_stop'],
        answer($first, '물어볼 수 있습니다.'), $first['ledger']);
    check($supplied['grade']['items'][0]['score'] === null && $supplied['grade']['items'][0]['evidenceStatus'] === 'supplied_only'
        && !$supplied['grade']['items'][0]['observed'], 'Repeating a supplied fact is recorded without claiming independent achievement');
    check(end($runtime->inputs)['help'] === $helpContext['help'], 'Actual completed help is visible to the independent achievement readers');
    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true)];
    $independent = SocraticAI::next($helpContext, answer($first, '공개 범위를 허락한 경우에만 올릴래요.'), $first['ledger']);
    check($independent['grade']['total'] === 10, 'Help use does not penalize new independent judgement demonstrated by the student');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true)];
    $runtime->secondary = [observation(1, 5, [['answer' => 1, 'segment' => 1]], [['answer' => 1, 'segment' => 1]], true)];
    $conflict = SocraticAI::next($context, answer($first, '동의'), $first['ledger']);
    check(isset($conflict['question']) && $conflict['ledger']['criteria']['c1']['score'] === null
        && $conflict['ledger']['criteria']['c1']['evidenceStatus'] === 'conflicted',
        'Independent disagreement reopens missing evidence rather than silently picking a score');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'quote' => '학생이 하지 않은 말']], [], true)];
    rejects(fn () => SocraticAI::next($context, answer($first, '동의'), $first['ledger']), 'grade.evidence',
        'Evidence must be an exact passage from the numbered student answer');
    $runtime->primary = [observation(1, 5, [['answer' => 1, 'segment' => 1]], [], true)];
    rejects(fn () => SocraticAI::next($context, answer($first, '동의'), $first['ledger']), 'grade.evidence',
        'Unasked higher performance is not evidence for a lower numeric level');
    $runtime->primary = [observation(1, 7, [['answer' => 1, 'segment' => 1]], [['answer' => 1, 'segment' => 1]], true)];
    rejects(fn () => SocraticAI::next($context, answer($first, '동의'), $first['ledger']), 'grade.evidence',
        'Only registered native rubric scores are accepted');

    $runtime = provider(); $first = SocraticAI::start($context); $messages = [];
    $state = $first;
    for ($turn = 1; $turn <= 40; $turn++) {
        $messages = answer($state, '생각을 확인하는 답변 ' . $turn, $messages);
        $runtime->primary = [observation(1)];
        $state = SocraticAI::next($context, $messages, $state['ledger']);
        if (!isset($state['question']) || $state['ledger']['criteria']['c1']['score'] !== null) {
            throw new LogicException('Artificial count-based termination at ' . $turn);
        }
    }
    check($state['ledger']['analysedAnswers'] === 40 && $state['ledger']['criteria']['c1']['opportunities'] === 41,
        'More than 32 overall turns and four probes per criterion remain possible without a count-based score or finish');
    $pendingMessages = [...$messages, ['role' => 'assistant', 'text' => $state['question']]];
    $stopped = SocraticAI::next($context + ['finish' => true, 'finishReason' => 'student_stop'], $pendingMessages, $state['ledger']);
    check($stopped['grade']['total'] === null && $stopped['grade']['finishReason'] === 'student_stop',
        'Stopping with a newly issued unanswered question preserves the already-read transcript prefix');
    $edited = $messages; $edited[1]['text'] = '바뀐 과거 답변';
    rejects(fn () => SocraticAI::next($context, [...$edited, ['role' => 'assistant', 'text' => $state['question']],
        ['role' => 'student', 'text' => '다음 답']], $state['ledger']), 'session.result',
        'Adding a new answer cannot hide an edited already-read student answer');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1, null, [], [['answer' => 1, 'segment' => 1]], true, 'absent')];
    $again = SocraticAI::next($context, answer($first, '모르겠어요.'), $first['ledger']);
    check(isset($again['question']), 'One uncertainty reply cannot settle all observation opportunities');
    $runtime->primary = [observation(1, null, [], [['answer' => 1, 'segment' => 1],
        ['answer' => 2, 'segment' => 1]], true, 'absent')];
    $review = SocraticAI::next($context, answer($again, '아직 모르겠어요.', answer($first, '모르겠어요.')), $again['ledger']);
    check(($review['finish'] ?? false) && $review['grade']['total'] === null
        && $review['grade']['finishReason'] === 'review_required',
        'Repeated independently verified inability may finish for teacher review without teaching to mastery or assigning zero');

    $runtime = provider(); $first = SocraticAI::start($context2);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true), observation(2)];
    $runtime->criterion = 2; $next = SocraticAI::next($context2, answer($first, '동의'), $first['ledger']);
    check($next['basis']['criterionIndex'] === 2 && $next['ledger']['criteria']['c1']['settled'],
        'The next question can move to another criterion once current performance is established');
    $runtime->primary = [observation(1, null, [['answer' => 1, 'segment' => 1]], [], false),
        observation(2, 10, [['answer' => 2, 'segment' => 1]], [], true)];
    $runtime->criterion = 1;
    $revisit = SocraticAI::next($context2, answer($next, '하지만 동의는 필요 없어요.', answer($first, '동의')), $next['ledger']);
    check($revisit['basis']['criterionIndex'] === 1 && $revisit['ledger']['criteria']['c1']['score'] === null,
        'Later contradictory evidence can reopen a formerly settled criterion');
    $runtime = provider(); $first = SocraticAI::start($context2);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true),
        observation(2, 10, [['answer' => 1, 'segment' => 1]], [], true)];
    $cross = SocraticAI::next($context2, answer($first, '동의'), $first['ledger']);
    check($cross['grade']['total'] === 20 && $cross['ledger']['criteria']['c2']['opportunities'] === 0,
        'Verified sufficient cross-criterion performance is recognized without asking a redundant fixed question');

    $runtime = provider(); $context3 = fixture(3); $first = SocraticAI::start($context3);
    $messages = answer($first, '동의 없이 올리겠어요.');
    $runtime->primary = [observation(1), observation(2, 0, [['answer' => 1, 'segment' => 1]],
        [['answer' => 1, 'segment' => 1]], true), observation(3, null, [], [], false, 'absent', 'unobserved')];
    $runtime->criterion = 2;
    $second = SocraticAI::next($context3, $messages, $first['ledger']);
    check($second['ledger']['criteria']['c2']['score'] === null && !$second['ledger']['criteria']['c2']['settled']
        && $second['ledger']['criteria']['c2']['evidenceStatus'] === 'no_opportunity',
        'Agreement on a low score for a criterion never directly asked cannot manufacture an observed low level');
    check($second['basis']['criterionIndex'] === 2 && !$second['ledger']['criteria']['c1']['settled'],
        'First-pass breadth offers another criterion without falsely completing the first');
    $runtime->primary = [observation(1), observation(2), observation(3)];
    $runtime->criterion = 3; $messages = answer($second, '아직 확인할 생각이 있어요.', $messages);
    $third = SocraticAI::next($context3, $messages, $second['ledger']);
    check($third['basis']['criterionIndex'] === 3 && array_column($third['ledger']['criteria'], 'opportunities') === [1, 1, 1],
        'All three criteria receive an observation opportunity before repeat probing');
    $runtime->criterion = 1; $messages = answer($third, '다시 생각해 볼게요.', $messages);
    $back = SocraticAI::next($context3, $messages, $third['ledger']);
    check($back['basis']['criterionIndex'] === 1 && !$back['ledger']['criteria']['c2']['settled'],
        'After broad initial opportunity, unresolved evidence can be freely revisited with no per-goal cap');
    $observations = array_values(array_filter($runtime->inputs, static fn (array $input): bool => $input['mode'] === 'socratic_observe'));
    check(count($observations[0]['issuedPublicContexts']) === 1 && count(end($observations)['issuedPublicContexts']) === 3,
        'Readers distinguish actually issued public cases from future unshown situations in the teacher plan');

    $runtime = provider(); $first = SocraticAI::start($context);
    $runtime->primary = [observation(1)]; $runtime->question = $first['question'];
    rejects(fn () => SocraticAI::next($context, answer($first, '일부만 생각했어요.'), $first['ledger']), 'plan.question',
        'A repeated question stays a technical preparation failure, not a completion or score fallback');
    check($first['ledger']['criteria']['c1']['score'] === null && !$first['ledger']['criteria']['c1']['settled'],
        'Rejecting a duplicate question cannot mutate the committed achievement ledger');

    foreach (['정답은 동의입니다. 그렇죠?', '이 문장은 교사만 보는 비공개 판단 자료이므로 질문에 그대로 옮기면 안 됩니다. 무엇인가요?'] as $unsafe) {
        $runtime = provider(); $runtime->question = $unsafe;
        rejects(fn () => SocraticAI::start($context), 'plan.question', 'Leading or verbatim private-answer questions have no fixed fallback');
    }
    $runtime = provider(); $runtime->review['grounded'] = false;
    rejects(fn () => SocraticAI::start($context), 'scope.unsupported', 'Out-of-context generated questions stay pending instead of reaching students');
    $reviews = count(array_filter($runtime->inputs, static fn (array $i): bool => $i['mode'] === 'socratic_question_review'));
    check($reviews === InterviewAI::AUTO_RETRIES + 1, 'A rejected question is regenerated and reviewed a bounded number of times before failing');
    $runtime = provider(); $runtime->reviewQueue = [['safe' => true, 'grounded' => false, 'neutral' => true]];
    $regenerated = SocraticAI::start($context);
    $modes = array_column($runtime->inputs, 'mode');
    check(isset($regenerated['question']) && str_contains($regenerated['question'], '2번째')
        && $modes === ['socratic_question', 'socratic_question_review', 'socratic_question', 'socratic_question_review'],
        'One rejected question is replaced by a newly generated, independently reviewed question instead of an error');
    $runtime = provider(); $first = SocraticAI::start($context);
    $sourceText = "먼저 의견을 들어요.\r\n자료 3.14와  </em>도 그대로 두겠어요!";
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 2]], [], true)];
    $cited = SocraticAI::next($context, answer($first, $sourceText), $first['ledger']);
    check($cited['ledger']['criteria']['c1']['evidenceQuotes'] === [['answer' => 1, 'quote' => '자료 3.14와  </em>도 그대로 두겠어요!']],
        'A selected segment preserves the exact student-written spacing, decimal, literal markup and punctuation');
    $readers = array_slice($runtime->inputs, -2);
    $refSchema = $readers[0]['output_contract']['json_schema']['properties']['items']['items']['properties']['evidence']['items'];
    check($refSchema['required'] === ['answer', 'segment'] && $refSchema['additionalProperties'] === false
        && $readers[0]['transcript'][1] === ['role' => 'student', 'answer' => 1, 'segments' => [
            ['segment' => 1, 'text' => '먼저 의견을 들어요.'], ['segment' => 2, 'text' => '자료 3.14와  </em>도 그대로 두겠어요!']]]
        && $readers[0]['transcript'] === $readers[1]['transcript'], 'Both readers see the same numbered source once and can output only references');

    $runtime = provider(); $first = SocraticAI::start($context);
    foreach ([['answer' => 2, 'segment' => 1], ['answer' => 1, 'segment' => 0], ['answer' => 1, 'segment' => '1'],
        ['answer' => 1, 'segment' => 3], ['answer' => 1, 'segment' => 1, 'quote' => '학생이 하지 않은 말'],
        ['answer' => 1, 'quote' => '학생이 하지 않은 말']] as $invalidRef) {
        $runtime->primary = [observation(1, 10, [$invalidRef], [], true)];
        rejects(fn () => SocraticAI::next($context, answer($first, '확인해요.'), $first['ledger']), 'grade.evidence',
            'Unknown answer/segment, extra text, and copied quote-only responses cannot become ledger evidence');
    }
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 2], ['answer' => 1, 'segment' => 1]], [], true)];
    $long = str_repeat('가', 799) . '🙂끝';
    $longGrade = SocraticAI::next($context, answer($first, $long), $first['ledger']);
    $longQuotes = $longGrade['ledger']['criteria']['c1']['evidenceQuotes'];
    check($longQuotes[0]['quote'] === '끝' && $longQuotes[1]['quote'] === str_repeat('가', 799) . '🙂'
        && mb_strlen($longQuotes[1]['quote'], 'UTF-8') === 800, 'A long unpunctuated student answer stays selectable beyond 800 Unicode characters');
    $runtime = provider(); $first = SocraticAI::start($context);
    $dense = str_repeat("가\n", 2996) . '다른내용끝123';
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 8]], [], true)];
    $denseGrade = SocraticAI::next($context, answer($first, $dense), $first['ledger']);
    $parts = end($runtime->inputs)['transcript'][1]['segments'];
    check(mb_strlen($dense, 'UTF-8') === 6000 && array_column($parts, 'segment') === range(1, 8)
        && implode('', array_column($parts, 'text')) === $dense
        && strlen(json_encode($parts, JSON_UNESCAPED_UNICODE)) < strlen(json_encode($dense, JSON_UNESCAPED_UNICODE)) + 512
        && $denseGrade['ledger']['criteria']['c1']['evidenceQuotes'] === [['answer' => 1, 'quote' => $parts[7]['text']]],
        'A full-length answer with thousands of short lines is sent once in eight contiguous segments and its final passage remains citable');

    // Synthetic five-turn reproduction of session 100. The former inline "</em>" cannot enter the evidence format.
    $runtime = provider(); $first = $step = SocraticAI::start($context); $record = [];
    $runtime->primary = [observation(1)];
    $fourth = '설문을 온라인으로 배포하고 결과를 해석하며, 오류를 확인하는 등의 일을 해요';
    foreach (['더 명확하게 이야기해주세요', '컴퓨터로 일을 하며 프로그램을 관리해요', '모르겠어요', $fourth] as $text) {
        $record = answer($step, $text, $record);
        $step = SocraticAI::next($context, $record, $step['ledger']);
    }
    $record = answer($step, '다른 공간에서도 같이 일을 할 수 있고 서로 다른 시간에도 협업을 할 수 있어요', $record);
    $ref = ['answer' => 4, 'segment' => 1]; $boundary = ['answer' => 3, 'segment' => 1];
    $proposal = observation(1, null, [$ref], [$boundary]); $proposal['score'] = 4;
    $runtime->primary = [$proposal]; $before = count($runtime->inputs);
    $recovered = SocraticAI::next($context, $record, $step['ledger']);
    $item = $recovered['ledger']['criteria']['c1'];
    check(isset($recovered['question']) && $recovered['ledger']['analysedAnswers'] === 5
        && $item['score'] === null && $item['evidenceQuotes'] === [['answer' => 4, 'quote' => $fourth]]
        && $item['boundaryEvidence'] === [['answer' => 3, 'quote' => '모르겠어요']]
        && array_column(array_slice($runtime->inputs, $before), 'mode') === ['socratic_observe','socratic_verify','socratic_question','socratic_question_review'],
        'After the fifth answer, both readers cite answer four directly from the source and the sixth question opens without a repeated call or invented mark');
    $runtime = provider(); $runtime->success = false; $runtime->problemCode = 'addon_ai_request_pending';
    rejects(fn () => SocraticAI::start($context), 'gateway.pending', 'Technical quota/provider pending is not an achievement finish or invented score');
    $runtime = provider();
    rejects(fn () => SocraticAI::start($context, static function (): void { throw new InterviewFailure('gateway.pending'); }),
        'gateway.pending', 'The server before-request lease/quota guard executes before a real provider call');
    check($runtime->inputs === [], 'A failed server request guard dispatches zero AI calls');
    $runtime = provider(); $bad = $context; $bad['mode'] = 'fixed';
    rejects(fn () => SocraticAI::start($bad), 'plan.scenario', 'Legacy sessions cannot accidentally enter the new engine');
    $bad = $context; $bad['limit'] = 100000;
    rejects(fn () => SocraticAI::start($bad), 'plan.scenario', 'A large numeric question limit does not simulate the unbounded mode');
    $bad = $context; $bad['policy']['criteria'][0]['standardCodes'] = ['unknown'];
    rejects(fn () => SocraticAI::start($bad), 'plan.scenario', 'Unregistered achievement-standard links are rejected');
    $runtime = provider(); $first = SocraticAI::start($context); $bad = $context; $bad['blueprint']['criteria'][0]['evidence'] .= ' 수정';
    rejects(fn () => SocraticAI::next($bad, answer($first, '동의'), $first['ledger']), 'session.result',
        'Changing the approved performance plan cannot reuse a prior dialogue ledger');

    $originalChecks = count($checks);
    function pacedFixture(int $count = 3, bool $clock = true): array
    {
        $context = fixture($count);
        $context['blueprint']['pacing'] = ['kind' => 'topic_time', 'version' => 1, 'reviewPercent' => 10];
        if ($clock) { $context['clock'] = ['startsAt' => 1800000000, 'deadlineAt' => 1800002400, 'serverNow' => 1800000000]; }
        return $context;
    }
    function elapsed(array $context, int $seconds): array
    {
        $context['clock']['serverNow'] = $context['clock']['startsAt'] + $seconds;
        return $context;
    }
    function timedAnswer(array $step, string $text, int $received, array $previous = [], ?int $issued = null): array
    {
        $p = $step['ledger']['pacing'];
        $at = static fn (int $s): string => gmdate('Y-m-d\TH:i:s\Z', $s);
        return [...$previous,
            ['role' => 'assistant', 'text' => $step['question'], 'at' => $at($issued === null ? $p['lastServerNow'] : $p['startsAt'] + $issued)],
            ['role' => 'student', 'text' => $text, 'at' => $at($p['startsAt'] + $received)]];
    }
    function pendingRows(int $count = 3): array
    {
        return array_map(static fn (int $i): array => observation($i), range(1, $count));
    }

    $runtime = provider(); $paced = pacedFixture(); $first = SocraticAI::start($paced);
    check($first['basis']['pacing']['recommendedSeconds'] === 720 && $first['basis']['pacing']['reviewReservedSeconds'] === 240
        && $first['basis']['pacing']['phase'] === 'topic', 'Forty-minute three-topic plan starts with twelve minutes per topic and four reserved review minutes');
    $state = $first; $messages = []; $runtime->primary = pendingRows();
    for ($n = 1; $n <= 5; $n++) {
        $messages = timedAnswer($state, '현재 주제에서 확인할 생각 ' . $n, $n * 60, $messages);
        $state = SocraticAI::next(elapsed($paced, $n * 60), $messages, $state['ledger']);
        if ($state['basis']['criterionIndex'] !== 1) { throw new LogicException('Paced topic disconnected before its budget or finding'); }
    }
    check($state['ledger']['criteria']['c1']['opportunities'] === 6 && $state['ledger']['criteria']['c2']['opportunities'] === 0,
        'A paced topic keeps more than four connected follow-ups without the legacy first-pass rotation');
    $messages = timedAnswer($state, '예산 경계에서 아직 확인할 답', 720, $messages); $runtime->criterion = 2;
    $second = SocraticAI::next(elapsed($paced, 720), $messages, $state['ledger']);
    check($second['basis']['criterionIndex'] === 2 && $second['ledger']['analysedAnswers'] === 6
        && $second['ledger']['criteria']['c1']['score'] === null && !$second['ledger']['criteria']['c1']['settled']
        && $second['ledger']['stopReason'] === null && !isset($second['grade']),
        'At twelve minutes the received answer is analysed before topic movement; movement never grades or ends it');
    check($second['ledger']['pacing']['spentSeconds'] === ['c1' => 720, 'c2' => 0, 'c3' => 0]
        && $second['basis']['pacing']['recommendedSeconds'] === 720, 'Topic spending uses the issued question and submitted answer timestamps');
    $messages = timedAnswer($second, '두 번째 주제의 경계 답', 1440, $messages); $runtime->criterion = 3;
    $third = SocraticAI::next(elapsed($paced, 1440), $messages, $second['ledger']);
    $messages = timedAnswer($third, '세 번째 주제의 경계 답', 2160, $messages); $runtime->criterion = 1;
    $review = SocraticAI::next(elapsed($paced, 2160), $messages, $third['ledger']);
    check($review['basis']['pacing']['phase'] === 'review' && $review['basis']['criterionIndex'] === 1
        && $review['basis']['pacing']['recommendedSeconds'] === 80 && array_column($review['ledger']['criteria'], 'score') === [null, null, null],
        'Final reserved review revisits unresolved topics without prematurely applying time base scores');
    $runtime = provider(); $lateFirst = SocraticAI::start($paced); $runtime->primary = pendingRows(); $runtime->criterion = 2;
    $late = SocraticAI::next(elapsed($paced, 2200), timedAnswer($lateFirst, '늦게 마무리한 첫 주제 답', 2200), $lateFirst['ledger']);
    check($late['basis']['pacing']['phase'] === 'review' && $late['basis']['criterionIndex'] === 2
        && $late['ledger']['analysedAnswers'] === 1 && $late['ledger']['criteria']['c3']['score'] === null,
        'A first answer arriving after global review time still gives never-visited topics review eligibility');
    $pending = [...$messages, ['role' => 'assistant', 'text' => $review['question']]];
    $stop = SocraticAI::next(elapsed($paced, 2200) + ['finish' => true, 'finishReason' => 'student_stop'], $pending, $review['ledger']);
    $replayed = SocraticAI::next(elapsed($paced, 2200) + ['finish' => true, 'finishReason' => 'student_stop'], $pending, $stop['ledger']);
    check($stop['ledger']['pacing']['spentSeconds'] === $replayed['ledger']['pacing']['spentSeconds']
        && array_sum($replayed['ledger']['pacing']['spentSeconds']) === 2160,
        'Stopping without a submitted answer does not charge the unanswered question or double-spend on replay');
    $time = SocraticAI::next(elapsed($paced, 2520) + ['finish' => true, 'finishReason' => 'time_limit'], $pending, $stop['ledger']);
    check($time['grade']['total'] === null && array_sum($time['ledger']['pacing']['spentSeconds']) === 2160
        && $time['grade']['finishReason'] === 'time_limit', 'Grace after the hard deadline adds no topic time and engine still leaves time-base scoring to Store');

    $runtime = provider(); $first = SocraticAI::start($paced);
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true), observation(2), observation(3)];
    $runtime->criterion = 2;
    $early = SocraticAI::next(elapsed($paced, 300), timedAnswer($first, '동의', 300), $first['ledger']);
    check($early['basis']['criterionIndex'] === 2 && $early['basis']['pacing']['recommendedSeconds'] === 930
        && $early['ledger']['criteria']['c1']['score'] === 10,
        'Early sufficient achievement carries seven unused minutes into the two remaining topic budgets');
    $runtime->primary = [observation(1, 10, [['answer' => 1, 'segment' => 1]], [], true),
        observation(2, 0, [['answer' => 2, 'segment' => 1]], [['answer' => 2, 'segment' => 1]], true), observation(3)];
    $runtime->criterion = 3;
    $zero = SocraticAI::next(elapsed($paced, 600), timedAnswer($early, '동의 없이 올릴래요.', 600, timedAnswer($first, '동의', 300)), $early['ledger']);
    check($zero['basis']['pacing']['recommendedSeconds'] === 1560 && $zero['ledger']['criteria']['c2']['score'] === 0,
        'Registered observed zero can settle a topic early; pacing neither changes it nor imposes a higher level');

    $runtime = provider(); $untimed = pacedFixture(3, false); $state = SocraticAI::start($untimed); $messages = [];
    $runtime->primary = pendingRows();
    for ($n = 1; $n <= 6; $n++) {
        $messages = answer($state, '중립적으로 더 확인하는 답 ' . $n, $messages);
        $state = SocraticAI::next($untimed, $messages, $state['ledger']);
    }
    check($state['basis']['criterionIndex'] === 1 && $state['basis']['pacing']['phase'] === 'untimed'
        && $state['basis']['pacing']['recommendedSeconds'] === null && array_sum($state['ledger']['pacing']['spentSeconds']) === 0,
        'Without an authoritative clock, connected dialogue has no fake timeout or per-topic question cap');
    $runtime->primary = [observation(1, null, [], [['answer' => 1, 'segment' => 1],
        ['answer' => 2, 'segment' => 1]], true), observation(2), observation(3)];
    $runtime->criterion = 2;
    $next = SocraticAI::next($untimed, answer($state, '설명할 근거가 없어요.', $messages), $state['ledger']);
    check($next['basis']['criterionIndex'] === 2 && $next['ledger']['criteria']['c1']['score'] === null,
        'Untimed dialogue gives another topic its opportunity after a verified review finding rather than teaching endlessly to mastery');

    $runtime = provider(); $first = SocraticAI::start($paced); $runtime->primary = pendingRows();
    $runtime->criterion = 2; $extended = $paced; $extended['clock']['deadlineAt'] += 1200;
    $extension = SocraticAI::next(elapsed($extended, 720), timedAnswer($first, '확인이 더 필요해요.', 720), $first['ledger']);
    check($extension['basis']['pacing']['recommendedSeconds'] === 1260 && $extension['ledger']['pacing']['spentSeconds']['c1'] === 720,
        'Authoritative deadline extension preserves spent/visited history and redistributes newly available time');
    $short = elapsed($extended, 721); $short['clock']['deadlineAt'] = $short['clock']['startsAt'] - 1;
    $closed = SocraticAI::next($short + ['finish' => true, 'finishReason' => 'deadline'],
        [...answer($first, '확인이 더 필요해요.'), ['role' => 'assistant', 'text' => $extension['question']]], $extension['ledger']);
    check($closed['grade']['finishReason'] === 'deadline' && $closed['grade']['total'] === null
        && $closed['ledger']['pacing']['visited'] === $extension['ledger']['pacing']['visited'],
        'A real teacher deadline shortened before session start can force close without corrupting evidence or scheduling history');

    $runtime = provider(); $committed = SocraticAI::start($paced); $runtime->primary = pendingRows();
    $runtime->criterion = 2; $runtime->failedMode = 'socratic_question_review'; $ledgerBefore = $committed['ledger'];
    rejects(fn () => SocraticAI::next(elapsed($paced, 720), timedAnswer($committed, '경계에서 받은 답', 720), $committed['ledger']),
        'gateway.failed', 'Provider failure after answer observation does not publish a partial topic transition');
    check($committed['ledger'] === $ledgerBefore, 'A failed attempt leaves committed evidence and time-spending ledger unchanged');
    $runtime->failedMode = null;
    $retry = SocraticAI::next(elapsed($paced, 730), timedAnswer($committed, '경계에서 받은 답', 720), $committed['ledger']);
    check($retry['ledger']['pacing']['spentSeconds']['c1'] === 720 && $retry['ledger']['analysedAnswers'] === 1,
        'Retry at 730 seconds charges only the 720 seconds before acceptance and submits the answer once');

    $runtime = provider(); $first = SocraticAI::start($paced); $runtime->primary = pendingRows();
    $initial = timedAnswer($first, '짧게 제출한 응답', 200, [], 170);
    $slow = SocraticAI::next(elapsed($paced, 760), $initial, $first['ledger']);
    check($slow['basis']['criterionIndex'] === 1 && $slow['basis']['pacing']['remainingSeconds'] === 690
        && $slow['ledger']['pacing']['spentSeconds']['c1'] === 30, 'Initial generation and a long post-answer wait cannot exhaust an active topic budget');
    $legacyLedger = $slow['ledger'];
    unset($legacyLedger['pacing']['accountedAnswers'], $legacyLedger['pacing']['topicStartResponseSeconds']);
    $legacyLedger['pacing']['spentSeconds']['c1'] = 760;
    $continued = SocraticAI::next(elapsed($paced, 900), timedAnswer($slow, '다음 응답', 890, $initial, 880), $legacyLedger);
    check($continued['basis']['pacing']['remainingSeconds'] === 680 && $continued['ledger']['pacing']['accountedAnswers'] === 2
        && $continued['ledger']['pacing']['spentSeconds']['c1'] === 40, 'A running old ledger rebuilds actual student intervals and maintains the current topic and previous evidence');
    $missing = SocraticAI::next(elapsed($paced, 900), answer($first, '시각 없는 예전 답변'), $first['ledger']);
    check($missing['ledger']['pacing']['spentSeconds']['c1'] === 0 && $missing['basis']['pacing']['remainingSeconds'] === 720,
        'Missing historical timestamps cannot turn server waiting into student response time');
    $runtime->criterion = 2;
    $lastChance = SocraticAI::next(elapsed($paced, 2250), $initial, $first['ledger']);
    check($lastChance['basis']['pacing']['phase'] === 'review' && $lastChance['basis']['criterionIndex'] === 2
        && $lastChance['ledger']['pacing']['spentSeconds']['c1'] === 30,
        'Near the real deadline an unvisited topic still gets a chance without counting AI waits as response time');

    $runtime = provider(); $first = SocraticAI::start($paced); $runtime->primary = pendingRows();
    $state = SocraticAI::next(elapsed($paced, 100), answer($first, '추가로 확인해요.'), $first['ledger']);
    $beforeCalls = count($runtime->inputs);
    rejects(fn () => SocraticAI::next(elapsed($paced, 99), [...answer($first, '추가로 확인해요.'),
        ['role' => 'assistant', 'text' => $state['question']]], $state['ledger']), 'session.result', 'Server clock rollback fails before further AI dispatch');
    check(count($runtime->inputs) === $beforeCalls, 'Rejected backwards time cannot dispatch or re-account spending');
    foreach (['1800000000', null, false] as $badNow) {
        $badClock = $paced; $badClock['clock']['serverNow'] = $badNow;
        rejects(fn () => SocraticAI::start($badClock), 'session.result', 'Pacing rejects non-integer or missing authoritative serverNow');
    }
    $badClock = $paced; $badClock['clock']['startsAt']++;
    rejects(fn () => SocraticAI::next($badClock, answer($first, '추가로 확인해요.'), $first['ledger']), 'session.result',
        'Pacing cannot move the session start to manufacture a fresh topic budget');
    $badPlan = $paced; $badPlan['blueprint']['pacing']['extra'] = true;
    rejects(fn () => SocraticAI::start($badPlan), 'plan.scenario', 'Only the explicit reviewed topic-time v1 policy activates pacing');
    $runtime = provider(); $legacy = fixture(3); $legacy['clock'] = ['serverNow' => 'ignored legacy extra'];
    $old = SocraticAI::start($legacy);
    check(!array_key_exists('pacing', $old['ledger']) && !array_key_exists('pacing', $old['basis'])
        && $old['ledger']['version'] === 4, 'Marker-free plans keep the original ledger version and do not acquire pacing state');

    // 2.16.10: a reader that leaves a criterion unobserved/insufficient but fills the nullable score with 0
    // (typical for topics not yet reached in a paced plan) must not stall the turn or become a mark.
    $runtime = provider(); $paced = pacedFixture(); $first = SocraticAI::start($paced);
    $runtime->primary = [observation(1), observation(2, null, [], [], false, 'absent', 'unobserved'), observation(3, null, [], [], false, 'absent', 'unobserved')];
    $runtime->primary[1]['score'] = 0; $runtime->primary[2]['score'] = 0; $runtime->secondary = $runtime->primary;
    $stray = SocraticAI::next(elapsed($paced, 60), answer($first, '현재 주제의 첫 답'), $first['ledger']);
    check(isset($stray['question']) && $stray['ledger']['criteria']['c2']['score'] === null && $stray['ledger']['criteria']['c3']['score'] === null
        && $stray['ledger']['criteria']['c2']['assessmentState'] === 'unobserved' && !$stray['ledger']['criteria']['c2']['settled'],
        'A stray score on an unobserved paced topic is dropped and the next question is still issued');
    $runtime->primary[1]['score'] = '0'; $runtime->secondary = $runtime->primary;
    rejects(fn () => SocraticAI::next(elapsed($paced, 60), answer($first, '현재 주제의 첫 답'), $first['ledger']), 'grade.score',
        'A non-numeric score on a non-scored reading is still a malformed reading');
    $runtime->secondary = null;

    echo json_encode(['ok' => true, 'checks' => count($checks), 'originalChecks' => $originalChecks,
        'pacingChecks' => count($checks) - $originalChecks, 'assertions' => $checks,
        'boundary' => 'Actual SocraticAI/InterviewAI/AddonAiTaskRequestV1 with a synthetic provider; no external AI, WordPress DB, accuracy guarantee or Store time-default claim.'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
}
