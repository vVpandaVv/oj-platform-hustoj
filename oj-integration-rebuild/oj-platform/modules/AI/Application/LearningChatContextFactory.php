<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

use CodingPanda\OjPlatform\Modules\AI\Contract\LearnerLevelRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblemProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\AiFeedbackSubmissionProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionQuery;
use DomainException;

final class LearningChatContextFactory
{
    public function __construct(
        private readonly LearningProblemProvider $problems,
        private readonly AiFeedbackSubmissionProvider $submissions,
        private readonly SubmissionProjectionProvider $history,
        private readonly LearnerLevelRepository $levels,
        private readonly ?\CodingPanda\OjPlatform\Modules\AI\Contract\LearningChatPageContextProvider $pages = null,
        private readonly ?LearningChatScreens $screens = null
    ) {}

    public function forJob(int $actor, array $selection): array
    {
        return $this->screens?->select($actor, $selection, $this->screens->policy()) ?? $selection;
    }

    public function create(int $userId, string $login, array $selection, bool $includeRecent = true, bool $publicPreview = false): array
    {
        $policy = $this->screens?->policy();
        if ($policy!==null && !isset($selection['screen_path']) && $selection!==[]) {
            throw new DomainException('이전 화면의 요청입니다. 새로고침 후 다시 질문해 주세요.');
        }
        if ($policy !== null) { $selection = $this->screens->select($userId, $selection, $policy); }
        $problemId = max(0, (int) ($selection['problem_id'] ?? 0));
        $submissionId = max(0, (int) ($selection['submission_id'] ?? 0));
        $classId = max(0, (int) ($selection['class_id'] ?? 0));
        if ((int) ($selection['contest_id'] ?? 0) > 0) {
            throw new DomainException('대회 중에는 학습 챗봇을 사용할 수 없습니다.');
        }
        $submission = null;
        if ($submissionId > 0) {
            $submission = $this->submissions->findForActor($userId, $login, $submissionId);
            if ($submission === null || $submission->ownerUserId() !== $userId
                || ! $submission->isValid() || $submission->isProcessing()
                || $submission->contestId() > 0) {
                throw new DomainException('본인의 채점 완료 제출이며 AI 도움이 허용된 경우에만 사용할 수 있습니다.');
            }
            if ($problemId > 0 && $problemId !== $submission->problemId()) {
                throw new DomainException('현재 문제와 제출이 일치하지 않습니다.');
            }
            $problemId = $submission->problemId();
            $classId = $submission->classId() ?? 0;
            if ($policy !== null && ($policy->denies('/problems/'.$problemId) || $policy->limits('/problems/'.$problemId)
                || ($classId && ($policy->denies('/classes/'.$classId) || $policy->limits('/classes/'.$classId))))) {
                throw new DomainException('관리자가 해당 자료의 전송을 제한했습니다.');
            }
        } elseif ($classId > 0 && $this->screens === null) {
            throw new DomainException('수업에서는 AI 도움이 허용된 본인의 제출 결과에서 질문해 주세요.');
        }
        $context = ['problem_id' => $problemId, 'submission_id' => $submissionId,
            'class_id' => $classId, 'contest_id' => 0, 'recent_attempts' => [], 'wrong_count' => 0,
            'screen_context' => $problemId > 0 ? 'available' : 'unavailable'];
        $addonSelection=$selection['addon_context']??[];
        if ($addonSelection!==[]) {
            if (!is_array($addonSelection) || $problemId>0 || $submissionId>0 || $classId>0) { throw new DomainException('화면 자료 연결 정보가 서로 충돌합니다.'); }
            if ($policy !== null && (!($this->pages instanceof \CodingPanda\OjPlatform\Modules\AI\Contract\ChatScreenRouteProvider)
                || !$this->pages->matchesScreen((string)($addonSelection['page_key'] ?? ''), $selection['screen_path']))) {
                throw new DomainException('현재 주소에 등록된 애드온 자료가 아닙니다.');
            }
            $snapshot=$selection['addon_snapshot']??[];
            if (!is_array($snapshot)) { throw new DomainException('현재 실습 상태 형식이 올바르지 않습니다.'); }
            $page=$snapshot === [] ? $this->pages?->resolve($userId,$addonSelection)
                : ($this->pages instanceof \CodingPanda\OjPlatform\Modules\AI\Contract\LearningChatSnapshotContextProvider
                    ? $this->pages->resolveSnapshot($userId,$addonSelection,$snapshot) : null);
            if ($page===null) { throw new DomainException('이 화면 자료는 연결되지 않았거나 현재 권한으로 읽을 수 없습니다.'); }
            if ($publicPreview && ($page['visibility']??'')!=='public') { throw new DomainException('학생 개인 활동의 원문은 관리자 미리보기에서 제공하지 않습니다.'); }
            $context['screen_context']='available';
            $context['addon_context']=$page['selection'];
            $context['page']=$page['evidence'];
            $context['page_hash']=$page['hash'];
            $context['workspace_snapshot_included']=$snapshot!==[];
        }
        elseif (($selection['addon_snapshot']??[])!==[]) { throw new DomainException('연결된 화면 없이 현재 실습 상태를 보낼 수 없습니다.'); }
        if ($policy !== null) {
            $context['screen_policy_revision']=$policy->revision();
            $context['screen_path']=$selection['screen_path'];
            if (!empty($selection['screen_denied'])) { $context['screen_denied']=true; }
            elseif ($problemId===0 && !isset($context['page'])) {
                $context['screen_context']='available';
                $context['page']=$this->screens->guide($userId,$selection,$policy);
                $context['page_hash']=hash('sha256',json_encode($context['page'],JSON_THROW_ON_ERROR));
            }
        }
        if ($problemId > 0) {
            $problem = $this->problems->findForUser($userId, $problemId);
            if ($problem === null || ($policy !== null && !$problem->isPublished())) { throw new DomainException('현재 권한으로 문제를 읽을 수 없습니다.'); }
            $context['problem'] = ['title' => $problem->title(), 'description' => $problem->description(),
                'input' => $problem->input(), 'output' => $problem->output(), 'hint' => $problem->hint()];
            if ($policy !== null) {
                foreach (['description','input','output','hint'] as $key) {
                    $context['problem'][$key]=LearningChatScreens::publicText($context['problem'][$key]);
                }
                $context['problem']['sample_input']=$problem->sampleInput;
                $context['problem']['sample_output']=$problem->sampleOutput;
                if (!$policy->allows('body')) { $context['problem']=['title'=>$problem->title()]; }
            }
            if (strlen(json_encode($context['problem'], JSON_THROW_ON_ERROR)) > 100000) {
                throw new DomainException('문제 본문이 대화 입력 한도를 초과했습니다. 제출 AI 피드백을 이용해 주세요.');
            }
            $context['problem_hash'] = $policy===null ? $problem->contentHash() : hash('sha256',json_encode($context['problem'],JSON_THROW_ON_ERROR));
        }
        if ($submission !== null) {
            $context['result'] = $submission->resultCode();
            $context['language_id'] = $submission->languageId();
            $context['source_hash'] = $submission->sourceHash();
            $context['source'] = self::excerpt($submission->source(), 16000);
            $context['diagnostic'] = self::excerpt($submission->compileError() . "\n" . $submission->runtimeError(), 4000);
            $rows = ! $includeRecent ? [] : $this->history->search($userId, $login, new SubmissionProjectionQuery(
                userLogins: [$login], problemIds: [$problemId], contestId: 0,
                classId: $classId > 0 ? $classId : null, limit: 1000
            ));
            usort($rows, static fn ($a, $b): int => $b->submissionId() <=> $a->submissionId());
            $seen = [];
            foreach ($rows as $row) {
                if ($row->submissionId() > $submissionId || isset($seen[$row->submissionId()])
                    || $row->userLogin() !== $login || ! $row->isValid() || $row->isProcessing()
                    || $row->contestId() > 0 || ($row->classId() ?? 0) !== $classId) { continue; }
                $seen[$row->submissionId()] = true;
                if ($row->resultCode() === 4) { break; }
                if (! in_array($row->resultCode(), [5, 6, 7, 8, 9, 10, 11], true)) { continue; }
                ++$context['wrong_count'];
                if (count($context['recent_attempts']) >= 5) { continue; }
                // Only the bounded source samples require another detail lookup.
                $attempt = $this->submissions->findForActor($userId, $login, $row->submissionId());
                if ($attempt === null || $attempt->ownerUserId() !== $userId || $attempt->contestId() > 0
                    || ($attempt->classId() ?? 0) !== $classId) { continue; }
                if (count($context['recent_attempts']) < 5) {
                    $context['recent_attempts'][] = ['submission_id' => $attempt->submissionId(),
                        'result' => $attempt->resultCode(), 'language_id' => $attempt->languageId(),
                        'source' => self::excerpt($attempt->source(), 8000),
                        'diagnostic' => self::excerpt($attempt->compileError() . "\n" . $attempt->runtimeError(), 2000)];
                }
            }
        }
        $draft = $selection['draft_source'] ?? '';
        if (! is_string($draft) || strlen($draft) > 20000 || preg_match('//u', $draft) !== 1) {
            throw new DomainException('작성 중 코드는 UTF-8 20KB 이내로 보내 주세요.');
        }
        if ($draft !== '' && $problemId > 0 && $classId === 0) { $context['draft_source'] = $draft; }
        $level = $this->levels->find($userId);
        $context['learner'] = ['status' => $level?->analysisStatus() ?? 'insufficient',
            'level' => $level?->level(), 'analyzed_at' => $level?->analyzedAt()];
        $context['answer_guidance'] = match ($level?->level()) {
            'beginner' => '확인할 위치와 다음 한 가지 행동을 구체적으로 안내한다.',
            'intermediate' => '변수 값과 실행 흐름을 추적하게 한다.',
            'advanced' => '경계값, 불변식과 복잡도를 스스로 검토하게 한다.',
            default => '수준을 추정하지 않고 결과 이해와 한 가지 확인 행동을 돕는다.',
        };
        if ($policy !== null && !$policy->allows('code')) {
            unset($context['source'],$context['source_hash'],$context['draft_source'],$context['diagnostic']);
            foreach ($context['recent_attempts'] as &$attemptData) { unset($attemptData['source'],$attemptData['diagnostic']); }
            unset($attemptData);
        }
        if ($policy !== null && !$policy->allows('level')) { unset($context['learner'],$context['answer_guidance']); }
        return $context;
    }

    public static function excerpt(string $text, int $bytes): string
    {
        $part = substr($text, 0, $bytes);
        while ($part !== '' && preg_match('//u', $part) !== 1) { $part = substr($part, 0, -1); }
        return $part . (strlen($text) > $bytes ? "\n[이하 생략]" : '');
    }
}
