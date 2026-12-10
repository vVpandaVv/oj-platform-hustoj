<?php
declare(strict_types=1);

// Explicit deterministic provider boundary for the real native REST/SQL/SocraticAI UI journey.
// The separate engine test retains production InterviewAI/AddonAiTaskRequestV1; no external AI is called here.
require_once $project . '/oj-essay-interview/src/SocraticAI.php';
$GLOBALS['socraticUiProviderCalls'] = [];
$GLOBALS['socraticUiProviderSettled'] = false;
$GLOBALS['socraticUiSettledCriteria'] = [];
$GLOBALS['socraticUiQuestionNumber'] = 0;
\OJ\EssayInterview\InterviewAI::$ai = true;
\OJ\EssayInterview\InterviewAI::$assist = static fn (): string => '어떤 표현이 어려운지 먼저 짚어 보세요.';
\OJ\EssayInterview\InterviewAI::$asker = static function (string $mode, array $input, array $schema): array {
    $GLOBALS['socraticUiProviderCalls'][] = ['mode'=>$mode, 'input'=>$input];
    if ($mode === 'rephrase') { return ['question'=>'작품을 올리는 상황에서 무엇을 먼저 확인하겠어요?']; }
    if ($mode === 'socratic_question_review') { return ['safe'=>true,'grounded'=>true,'neutral'=>true]; }
    if ($mode === 'socratic_question') {
        $number = ++$GLOBALS['socraticUiQuestionNumber'];
        return ['criterion'=>$input['eligibleCriteria'][0], 'question'=>'이 상황의 ' . $number . '번째 관점에서 어떤 판단을 하겠어요?',
            'purpose'=>$number === 1 ? 'diagnose' : 'clarify', 'gap'=>'학생의 판단과 근거를 더 확인한다.'];
    }
    if (in_array($mode, ['socratic_observe','socratic_verify'], true)) {
        $answers = array_values(array_filter($input['transcript'], static fn(array $m): bool => $m['role'] === 'student'));
        $items = [];
        foreach ($input['criteria'] as $index=>$criterion) {
            $settled = (!empty($GLOBALS['socraticUiProviderSettled']) || in_array($index+1, $GLOBALS['socraticUiSettledCriteria'], true)) && $answers !== [];
            $last = $answers ? end($answers) : null;
            $items[] = ['criterion'=>$index+1,'state'=>$settled ? 'scored' : ($answers ? 'insufficient' : 'unobserved'),
                'score'=>$settled ? max(array_column($criterion['levels'],'score')) : null,
                'origin'=>$answers ? 'student' : 'absent','evidence'=>$last ? [['answer'=>$last['answer'],'segment'=>$last['segments'][0]['segment']]] : [],
                'boundaryEvidence'=>[],'settled'=>$settled,'gap'=>$settled ? '' : '현재 판단의 이유를 확인한다.',
                'reason'=>$settled ? '독립 발언에서 조건에 맞는 판단이 확인되었다.' : '추가 확인이 필요한 합성 공급자 응답'];
        }
        return ['items'=>$items];
    }
    throw new LogicException('Unconfigured UI provider mode ' . $mode);
};
