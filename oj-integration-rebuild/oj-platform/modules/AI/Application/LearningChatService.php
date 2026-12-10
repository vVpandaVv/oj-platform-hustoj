<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

use CodingPanda\OjPlatform\Modules\AI\Contract\LearningAssistanceStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobDispatcher;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobQuery;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobController;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobTarget;
use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRouter;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot;
use DomainException;
use Throwable;

final class LearningChatService
{
    private ?\Closure $participationPolicy=null;
    public function attachParticipationPolicy(callable $policy):void
    {if($this->participationPolicy!==null){throw new \LogicException('학습 도움 참여 정책 중복 연결');}$this->participationPolicy=\Closure::fromCallable($policy);}
    private function participation(int $actor,?array $context=null,string $operation='read'):?string
    {return $this->participationPolicy===null?null:($this->participationPolicy)($actor,$context,$operation);}
    private const CONVERSATION_SCOPE = 'site';

    public function __construct(
        private readonly LearningAssistanceSettingsService $settings,
        private readonly LearningAssistanceStore $store,
        private readonly LearningChatContextFactory $contexts,
        private readonly AiTaskRouter $ai,
        private readonly FeedbackOutputValidator $outputs,
        private readonly JobDispatcher $jobs,
        private readonly JobQuery $query,
        private readonly JobController $control,
        private readonly WordPressUserGateway $users
    ) {}

    public function bootstrap(int $userId, string $login, array $selection): array
    {
        $config = $this->settings->current();
        if (! $config->chatEnabled && ! $config->repeatEnabled) { return ['enabled' => false]; }
        $contextNotice = null;
        try { $context = $this->contexts->create($userId, $login, $selection); }
        catch (DomainException $error) {
            if (! $config->chatEnabled) { throw $error; }
            $context = $this->contexts->create($userId, $login, [], false);
            unset($context['page'], $context['page_hash']);
            $context['screen_context']='unavailable';
            $contextNotice = '현재 화면의 문제·제출 정보는 연결하지 않고 일반 학습 질문으로 대화합니다.';
        }
        if ($context['screen_context'] === 'unavailable') {
            $contextNotice = !empty($context['screen_denied']) ? '화면 읽기 금지 · 이 화면 자료는 AI에 보내지 않습니다.' : '현재 화면 자료 미연결 · 본문과 예시코드를 확인할 수 없습니다.';
        } elseif (isset($context['page'])) {
            $contextNotice = '연결된 자료: ' . $context['page']['title']
                . (in_array($context['page']['resource_type']??'',['guide','workspace'],true) ? ' · 기본 설명만 연결됨' : '');
        } elseif (isset($context['screen_path'],$context['problem'])) {
            $contextNotice = '연결된 자료: 문제 ' . $context['problem_id'] . ' · ' . $context['problem']['title'];
        }
        $this->participation($userId,$context,'context');
        $scope = $this->scope($context);
        $sessionId = '';
        $notice = $this->store->transact($userId, function (array &$state) use ($context, $scope, $config, &$sessionId): ?string {
            $this->touch($state);
            $sessionId = $state['session_id'];
            $count = $context['wrong_count'];
            $previous = $state['notices'][$scope] ?? [];
            if (! $config->repeatEnabled || $count < $config->threshold
                || ($count - $config->threshold) % $config->repeatEvery !== 0
                || (int) ($previous['submission_id'] ?? 0) >= $context['submission_id']
                || time() - (int) ($previous['at'] ?? 0) < $config->cooldownSeconds) { return null; }
            $state['notices'][$scope] = ['submission_id' => $context['submission_id'], 'at' => time()];
            $state['notices'] = array_slice($state['notices'], -100, null, true);
            return sprintf('같은 문제에서 최근 %d회 연속 오답·오류가 발생했습니다. 최근 시도를 함께 살펴볼까요?', $count);
        });
        if ($notice !== null && $config->autoGenerate && $this->ai->canRoute('submission_feedback', true)) {
            try {
                $this->send($userId, $login, $selection, '최근 반복 시도에서 공통으로 잘못된 부분과 다음에 확인할 행동을 알려 주세요.',
                    hash('sha256', 'repeat:' . $scope . ':' . $context['submission_id'] . ':' . $sessionId), true);
            } catch (DomainException) { /* A current conversation takes precedence over automatic help. */ }
        }
        return ['enabled' => true, 'chat_enabled' => $config->chatEnabled,
            'stream_available' => true, 'display_name' => $this->users->findById($userId)?->displayName() ?? '나',
            'viewer_name' => $this->users->findById($userId)?->displayName() ?: $login,
            'stream_available' => true,
            'model_ready' => $this->ai->canRoute('learning_chat', true), 'notice' => $notice,
            'context_selection' => array_intersect_key($context, array_flip(['problem_id', 'submission_id', 'class_id', 'contest_id', 'addon_context'])),
            'context_scope' => $scope,
            'context_notice' => $contextNotice,
            'context_label' => $this->contextLabel($context),
            'history_minutes' => $config->historyMinutes] + $this->status($userId);
    }

    public function send(int $userId, string $login, array $selection, string $question, string $requestId, bool $automatic = false): array
    {
        $config = $this->settings->current();
        if ((! $automatic && ! $config->chatEnabled)
            || ($automatic && (! $config->repeatEnabled || ! $config->autoGenerate))) {
            throw new DomainException('현재 학습 챗봇 요청이 꺼져 있습니다.');
        }
        $task = $automatic ? 'submission_feedback' : 'learning_chat';
        if (! $this->ai->canRoute($task, true)) {
            throw new DomainException('학습 챗봇 모델 배정과 제출 코드 처리 승인을 관리자에게 확인해 주세요.');
        }
        $question = trim($question);
        if ($question === '' || strlen($question) > 6000 || preg_match('//u', $question) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $requestId) !== 1) {
            throw new DomainException('질문은 UTF-8 6KB 이내로 입력해 주세요.');
        }
        $context = $this->contexts->create($userId, $login, $selection, false);
        $participationId=$this->participation($userId,$context,'context');
        $scope = self::CONVERSATION_SCOPE;
        $contextScope = $this->scope($context);
        $contextLabel = $this->contextLabel($context);
        $assignment = $this->ai->snapshot($task, true);
        $reserved = $this->store->transact($userId, function (array &$state) use ($requestId, $question, $scope, $contextScope, $contextLabel, $automatic, $config,$participationId): bool {
            $this->normalizeConversation($state);
            $this->touch($state);
            $active = $state['active'] ?? [];
            if (($active['request_id'] ?? '') === $requestId) { return false; }
            if (in_array($active['status'] ?? '', ['queued', 'running', 'cancelling'], true)
                && (int) ($active['expires_at'] ?? 0) > time()) {
                throw new DomainException('이전 질문을 처리하고 있습니다. 완료하거나 취소한 뒤 질문해 주세요.');
            }
            if (time() - (int) ($state['last_sent_at'] ?? 0) < 2) {
                throw new DomainException('질문을 너무 빠르게 보냈습니다. 잠시 후 다시 보내 주세요.');
            }
            $state['last_sent_at'] = time();
            $state['active'] = ['request_id' => $requestId, 'scope' => $scope, 'question' => $question,
                'context_scope' => $contextScope, 'context_label' => $contextLabel,
                'status' => 'queued', 'job_id' => 0, 'expires_at' => time() + 900, 'automatic' => $automatic,
                'restrict_problem_solutions' => $config->restrictProblemSolutions];
            if($participationId!==null){$state['active']['participationId']=$participationId;}
            return true;
        });
        if (! $reserved) { return $this->status($userId, $scope); }
        try {
            $authorized = $this->contexts->forJob($userId, $selection);
            foreach (['draft_source','addon_snapshot'] as $field) {
                if (empty($authorized[$field])) { unset($selection[$field]); }
            }
            $job = $this->jobs->enqueue('learning_chat_generate', 'single', $userId,
                [new JobTarget('learning_chat', $requestId, ($participationId===null?[]:['participationId'=>$participationId])+[
                    'request_id' => $requestId, 'selection' => $selection, 'contract_version' => 'learning-chat-v2',
                    'context_hash' => $this->contextHash($context), 'assignment' => $assignment->toArray(),
                ])], ['contract' => 'learning-chat-v1'], ['request_id' => $requestId], 'ai_feedback.learning_chat');
            $this->store->transact($userId, function (array &$state) use ($requestId, $job): void {
                if (($state['active']['request_id'] ?? '') === $requestId) { $state['active']['job_id'] = $job->jobId(); }
            });
        } catch (Throwable $error) {
            $this->finish($userId, $requestId, null, '질문 작업을 등록하지 못했습니다. 다시 시도해 주세요.');
            throw $error;
        }
        return $this->status($userId, $scope);
    }

    public function run(int $userId, array $payload): void
    {
        $id = (string) ($payload['request_id'] ?? '');
        try {
            if (($payload['contract_version'] ?? '') !== 'learning-chat-v2') { throw new DomainException('이전 채팅 작업입니다. 새 질문으로 다시 요청해 주세요.'); }
            $actor = $this->users->findById($userId);
            if ($actor === null) { throw new DomainException('요청 계정을 찾을 수 없습니다.'); }
            $config = $this->settings->current();
            if (! $config->chatEnabled && (! $config->repeatEnabled || ! $config->autoGenerate)) {
                throw new DomainException('관리자가 학습 챗봇을 껐습니다.');
            }
            $context = $this->contexts->create($userId, $actor->userLogin(), $payload['selection'] ?? []);
            $participationId=$this->participation($userId,$context,'execute');if($participationId!==null&&($payload['participationId']??null)!==$participationId){throw new DomainException('이전 평가 밖에서 준비한 학습 도움은 현재 평가에 사용하지 않습니다.',403);}
            if (! hash_equals((string) ($payload['context_hash'] ?? ''), $this->contextHash($context))) {
                throw new DomainException('문제 또는 제출이 변경되었습니다. 현재 화면에서 다시 질문해 주세요.');
            }
            $input = $this->store->transact($userId, function (array &$state) use ($id, $context,$participationId): ?array {
                $this->normalizeConversation($state);
                $active = $state['active'] ?? [];
                if (($active['request_id'] ?? '') !== $id || ($active['status'] ?? '') !== 'queued') { return null; }
                $policy = $this->settings->current();
                if (($active['automatic'] ?? false) ? (! $policy->repeatEnabled || ! $policy->autoGenerate) : ! $policy->chatEnabled) {
                    throw new DomainException('관리자가 이 학습 도움 요청을 껐습니다.');
                }
                if (! ($active['automatic'] ?? false) && ($active['restrict_problem_solutions'] ?? true) !== $policy->restrictProblemSolutions) {
                    throw new DomainException('채팅 정책이 변경되었습니다. 현재 설정으로 다시 질문해 주세요.');
                }
                $state['active']['status'] = 'running';
                $conversation = $this->cleanMessages($state['conversations'][$active['scope']] ?? []);
                if($participationId!==null){$conversation=array_values(array_filter($conversation,static fn($m)=>($m['participationId']??null)===$participationId));}
                if ($active['automatic'] ?? false) {
                    $conversation = array_values(array_filter($conversation,
                        static fn (array $message): bool => ($message['context_scope'] ?? '') === ($active['context_scope'] ?? null)));
                } elseif (isset($context['screen_policy_revision'])) {
                    $currentScope = $active['context_scope'] ?? '';
                    $conversation = array_values(array_filter($conversation, static fn(array $message): bool =>
                        ($message['context_scope'] ?? null) === $currentScope));
                } elseif ($context['screen_context'] === 'unavailable') {
                    $conversation = array_values(array_filter($conversation,
                        static fn (array $message): bool => ($message['general_history_only'] ?? false) === true));
                }
                $conversation = array_slice($conversation, -12);
                $modelContext = $context;
                unset($modelContext['screen_path'],$modelContext['screen_policy_revision']);
                return ['context' => $modelContext, 'question' => $active['question'],
                    'conversation' => $conversation,
                    'mode' => ($active['automatic'] ?? false) ? 'feedback' : 'chat',
                    'policy' => ['restrict_problem_solutions' => $policy->restrictProblemSolutions]];
            });
            if ($input === null) { return; }
            if ($input['mode'] === 'chat' && ($unavailable = $this->screenUnavailableAnswer($input['context'], $input['question'])) !== null) {
                $this->finish($userId, $id, ['text' => $unavailable], null);
                return;
            }
            $assignment = AiTaskAssignmentSnapshot::fromArray($payload['assignment'] ?? []);
            if ($input['mode'] === 'feedback') {
                $input['output_contract'] = self::outputContract();
                $answer = $this->outputs->validate($this->ai->execute($assignment, new AiTaskRequest('submission_feedback', '1', $input, [], $userId))->output());
            } else {
                $buffer = ''; $lastFlush = 0.0; $receivedText = false;
                $filter = new ChatAnswerFilter();
                $delta = function (string $part) use ($userId, $id, &$buffer, &$lastFlush, &$receivedText, $filter): void {
                    $receivedText = $receivedText || $part !== '';
                    $part = $filter->push($part);
                    if ($part === '') { return; }
                    $buffer .= $part;
                    if (preg_match('//u', $buffer) !== 1 || strlen($buffer) > 48000) { throw new DomainException('채팅 답변의 전송 한도를 초과했습니다.'); }
                    if (microtime(true) - $lastFlush < 0.1) { return; }
                    $this->participation($userId,null,'read');
                    $this->store->transact($userId, function (array &$state) use ($id, $buffer): void {
                        if (($state['active']['request_id'] ?? '') !== $id || ($state['active']['status'] ?? '') !== 'running') {
                            throw new DomainException('취소되었거나 만료된 채팅 요청입니다.');
                        }
                        $state['active']['partial'] = $buffer;
                        $state['active']['progress_at'] = time();
                        $this->trimState($state);
                    });
                    $lastFlush = microtime(true);
                };
                $request = new AiTaskRequest('learning_chat', 'learning-chat-v2', $input, [], $userId);
                $generate = fn (AiTaskRequest $current): \CodingPanda\OjPlatform\Shared\Ai\AiTaskResponse =>
                    $this->ai instanceof \CodingPanda\OjPlatform\Shared\Ai\TextAiTaskRouter
                        ? $this->ai->executeText($assignment, $current, $delta)
                        : $this->ai->execute($assignment, $current);
                $historyReduced = false;
                try { $response = $generate($request); }
                catch (AiProviderException $error) {
                    if ($error->safeCode() !== 'context_too_small' || $receivedText || $input['conversation'] === []) { throw $error; }
                    // Only older dialogue may be omitted; keep current question and authorized evidence intact.
                    $input['conversation'] = [];
                    $response = $generate(new AiTaskRequest('learning_chat', 'learning-chat-v2', $input, [], $userId));
                    $historyReduced = true;
                }
                $answer = $response->output();
                if ($historyReduced) { $answer['history_reduced'] = true; }
                if (! is_string($answer['text'] ?? null) || trim($answer['text']) === '' || strlen($answer['text']) > 48000 || preg_match('//u', $answer['text']) !== 1) {
                    throw new DomainException('AI가 채팅 답변을 반환하지 않았습니다.');
                }
                $answer['text'] = ChatAnswerFilter::clean($answer['text']);
                if (trim($answer['text']) === '') {
                    throw new DomainException('AI가 최종 답변 대신 내부 검토 내용을 반환했습니다. 다시 질문해 주세요.');
                }
            }
            $fresh = $this->contexts->create($userId, $actor->userLogin(), $payload['selection'] ?? [], false);
            $freshParticipation=$this->participation($userId,$fresh,'execute');if($freshParticipation!==null&&($payload['participationId']??null)!==$freshParticipation){throw new DomainException('답변 생성 중 평가 참여 범위가 변경되었습니다.',403);}
            if (! hash_equals((string) ($payload['context_hash'] ?? ''), $this->contextHash($fresh))) {
                throw new DomainException('답변 생성 중 문제 또는 제출이 변경되어 중단했습니다. 표시된 내용은 변경 전 맥락입니다.');
            }
            $this->finish($userId, $id, $answer, null);
        } catch (Throwable $error) {
            $message = $error instanceof DomainException || $error instanceof AiProviderException
                ? $error->getMessage() : '학습 답변을 만들지 못했습니다. 다시 시도해 주세요.';
            $this->finish($userId, $id, null, $message);
            throw $error;
        }
    }

    public function status(int $userId, ?string $scope = null): array
    {
        $participationId=$this->participation($userId);
        return $this->store->transact($userId, function (array &$state) use ($userId, $scope,$participationId): array {
            $this->normalizeConversation($state);
            $this->touch($state, false);
            foreach ($state['conversations'] ?? [] as $key => $messages) {
                $state['conversations'][$key] = $this->cleanMessages($messages);
            }
            if (is_string($state['active']['partial'] ?? null)) {
                $state['active']['partial'] = ChatAnswerFilter::clean($state['active']['partial']);
            }
            $active = $state['active'] ?? [];
            $policy = $this->settings->current();
            if (in_array($active['status'] ?? '', ['queued', 'running'], true)
                && (($active['automatic'] ?? false) ? (! $policy->repeatEnabled || ! $policy->autoGenerate)
                    : (! $policy->chatEnabled || ($active['restrict_problem_solutions'] ?? true) !== $policy->restrictProblemSolutions))) {
                $state['active']['status'] = ($active['status'] ?? '') === 'running' ? 'cancelling' : 'cancelled';
                $state['active']['message'] = '관리자가 학습 도움 정책을 변경해 요청을 중지했습니다.';
                unset($state['active']['partial']); $active = $state['active'];
            }
            $needsJob = in_array($active['status'] ?? '', ['queued', 'running', 'cancelling'], true)
                && !(($active['status'] ?? '') === 'running' && time() - (int) ($active['progress_at'] ?? 0) < 30);
            $job = $needsJob && (int) ($active['job_id'] ?? 0) > 0 ? $this->query->find($active['job_id']) : null;
            if (in_array($active['status'] ?? '', ['queued', 'running', 'cancelling'], true)
                && (($job !== null && $job->isTerminal()) || (int) ($active['expires_at'] ?? 0) < time())) {
                $state['active']['status'] = ($active['status'] ?? '') === 'cancelling' ? 'cancelled' : 'failed';
                $state['active']['message'] = $job?->resultMessage() ?? '응답 대기 시간이 지났습니다. 다시 시도해 주세요.';
                $active = $state['active'];
            }
            $scope = self::CONVERSATION_SCOPE;
            $messages=$state['conversations'][$scope]??[];if($participationId!==null){$messages=array_values(array_filter($messages,static fn($m)=>($m['participationId']??null)===$participationId));if(($active['participationId']??null)!==$participationId){$active=[];}}
            return ['scope' => $scope, 'session_id' => $state['session_id'], 'session_expires_at' => $state['expires_at'],
                'messages' => $messages,
                'active' => $active === [] ? null : array_intersect_key($active,
                    array_flip(['request_id', 'scope', 'context_scope', 'context_label', 'status', 'message', 'job_id', 'question', 'partial', 'automatic']))];
        });
    }

    public function progress(int $userId): array
    {
        $participationId=$this->participation($userId);
        return $this->store->transact($userId, static function (array &$state)use($participationId): array {
            $active = $state['active'] ?? [];
            if($participationId!==null&&($active['participationId']??null)!==$participationId){$active=[];}
            if (is_string($active['partial'] ?? null)) { $active['partial'] = ChatAnswerFilter::clean($active['partial']); }
            return ['session_id' => $state['session_id'] ?? '', 'active' => $active === [] ? null
                : array_intersect_key($active, array_flip(['request_id', 'scope', 'context_scope', 'context_label',
                    'status', 'message', 'job_id', 'question', 'partial', 'automatic']))];
        });
    }

    public function cancel(int $userId, bool $clear = false): array
    {
        $jobId = $this->store->transact($userId, function (array &$state) use ($clear): int {
            $this->normalizeConversation($state);
            $id = (int) ($state['active']['job_id'] ?? 0);
            $running = in_array($state['active']['status'] ?? '', ['running', 'cancelling'], true);
            if ($clear) { unset($state['conversations'], $state['active']['partial']); $state['active']['question'] = ''; }
            $state['active']['status'] = $running ? 'cancelling' : 'cancelled';
            $state['active']['message'] = $running ? '요청을 중지하고 있습니다. 추가 답변은 표시하지 않습니다.' : '요청을 취소했습니다.';
            $this->touch($state);
            return $id;
        });
        if ($jobId > 0) {
            $job = $this->query->find($jobId);
            if ($job !== null && $job->createdByUserId() === $userId && ! $job->isTerminal()) {
                $this->control->cancel($userId, $jobId);
            }
        }
        return $this->status($userId);
    }

    private function finish(int $userId, string $id, ?array $answer, ?string $error): void
    {
        $this->store->transact($userId, function (array &$state) use ($id, $answer, $error): void {
            $this->normalizeConversation($state);
            $active = $state['active'] ?? [];
            if (($active['request_id'] ?? '') !== $id || ! in_array($active['status'] ?? '', ['queued', 'running', 'cancelling'], true)) { return; }
            if (($active['status'] ?? '') === 'cancelling') { $state['active']['status'] = 'cancelled'; return; }
            $config = $this->settings->current();
            if (($active['automatic'] ?? false) ? (! $config->repeatEnabled || ! $config->autoGenerate)
                : (! $config->chatEnabled || ($active['restrict_problem_solutions'] ?? true) !== $config->restrictProblemSolutions)) {
                $answer = null; $error = '관리자가 학습 도움 정책을 변경해 답변을 중단했습니다.';
                unset($state['active']['partial']);
            }
            $this->touch($state, false);
            $state['active']['status'] = $answer === null ? 'failed' : 'completed';
            $state['active']['message'] = $error ?? (($answer['history_reduced'] ?? false)
                ? '대화가 길어 예전 대화 일부를 제외하고 답변했습니다. 현재 질문과 참고 자료는 유지했습니다.'
                : '답변이 도착했습니다.');
            if ($answer === null) { unset($state['active']['partial']); return; }
            $scope = $active['scope'];
            $history = $state['conversations'][$scope] ?? [];
            $metadata = ['context_scope' => $active['context_scope'] ?? '', 'context_label' => $active['context_label'] ?? '이전 대화'];
            if(isset($active['participationId'])){$metadata['participationId']=$active['participationId'];}
            $metadata['general_history_only'] = ($active['context_scope'] ?? '') === hash('sha256', '0:0:0')
                && ($active['context_label'] ?? '') === '일반 학습 질문';
            $history[] = ['role' => 'user', 'text' => $active['question']] + $metadata;
            $history[] = (isset($answer['text']) ? ['role' => 'assistant', 'text' => $answer['text']] : ['role' => 'assistant', 'answer' => $answer]) + $metadata;
            unset($state['active']['partial']);
            $state['conversations'][$scope] = array_slice($history, -120);
            $this->trimState($state);
        });
    }

    public function endSession(int $userId, string $reason = 'manual', ?string $loginBinding = null): void
    {
        $jobId = $this->store->rotate($userId, $reason, $loginBinding);
        if ($jobId > 0) {
            $job = $this->query->find($jobId);
            if ($job !== null && $job->createdByUserId() === $userId && ! $job->isTerminal()) { $this->control->cancel($userId, $jobId); }
        }
    }

    public function archives(int $userId): array
    {
        if($this->participation($userId)!==null){return ['archives'=>[]];}
        return ['archives' => $this->store->archives($userId)];
    }

    public function archived(int $userId, string $archiveId): array
    {
        if($this->participation($userId)!==null){throw new DomainException('평가 참여 중에는 이전 평가 밖의 보관 대화를 열 수 없습니다.',403);}
        $item = $this->store->archived($userId, $archiveId);
        if ($item === null) { throw new DomainException('보관된 대화를 찾을 수 없습니다.'); }
        $item['messages'] = $this->cleanMessages($item['messages'] ?? []);
        return ['archive' => $item];
    }

    private function normalizeConversation(array &$state): void
    {
        if (($state['conversation_version'] ?? 0) === 2) { return; }
        $history = [];
        foreach ($state['conversations'] ?? [] as $scope => $messages) {
            foreach ($messages as $message) {
                $history[] = $message + ['context_scope' => (string) $scope, 'context_label' => '이전 대화'];
            }
        }
        $state['conversations'] = [self::CONVERSATION_SCOPE => array_slice($history, -120)];
        if (isset($state['active'])) {
            $state['active']['context_scope'] ??= $state['active']['scope'] ?? '';
            $state['active']['context_label'] ??= '이전 대화';
            $state['active']['scope'] = self::CONVERSATION_SCOPE;
        }
        $state['conversation_version'] = 2;
    }

    private function contextLabel(array $context): string
    {
        if (($context['page']['resource_type'] ?? '') === 'guide') { return $context['page']['title']; }
        if (isset($context['page'])) { return '애드온 자료 ' . $context['page']['provider_key'] . ':' . $context['page']['resource_id']; }
        if ($context['problem_id'] <= 0) { return '일반 학습 질문'; }
        return '문제 ' . $context['problem_id'] . ($context['class_id'] > 0 ? ' · 수업 ' . $context['class_id'] : '');
    }

    private function cleanMessages(array $messages): array
    {
        foreach ($messages as $index => $message) {
            if (($message['role'] ?? '') === 'assistant' && is_string($message['text'] ?? null)) {
                $messages[$index]['text'] = ChatAnswerFilter::clean($message['text']);
                if (trim($messages[$index]['text']) === '') {
                    $messages[$index]['text'] = '이전 답변의 내부 검토 내용을 숨겼습니다. 다시 질문해 주세요.';
                }
            }
        }
        return $messages;
    }

    private function trimState(array &$state): void
    {
        foreach ($state['conversations'] ?? [] as $scope => $messages) {
            while ($messages !== [] && strlen(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 210000) {
                $messages = array_slice($messages, 2);
                $state['conversations'][$scope] = $messages;
            }
        }
    }

    private function referencesPastConversation(string $question): bool
    {
        return preg_match('/(?:이전|아까|앞서|방금|지난|위에서).{0,25}(?:대화|답변|설명|문제|코드|예시|예제)/u', $question) === 1;
    }

    private function screenUnavailableAnswer(array $context, string $question): ?string
    {
        if (str_contains($question, '```')) { return null; }
        if ($this->referencesPastConversation($question)) {
            return ($context['screen_context'] ?? '') === 'unavailable'
                ? '현재 화면 자료는 연결되지 않았습니다. 이전 대화는 대화창에 남아 있지만 이전 화면 자료를 이 질문에 사용하지 않습니다. 설명할 코드나 내용을 붙여 넣어 주세요.'
                : null;
        }
        if (preg_match('/\R\s*\S/u', $question) === 1) { return null; }
        if (($context['page']['resource_type']??'')==='guide' && preg_match('/(?:예시|예제|샘플)\s*코드|(?:화면|현재|여기).{0,15}(?:소스|실행 결과)/u',$question)===1) {
            return '이 화면은 기본 안내만 연결되어 있습니다. 현재 예제 코드나 실행 결과는 전달되지 않았습니다.';
        }
        if (($context['page']['resource_type']??'')==='workspace' && !($context['workspace_snapshot_included']??false)
            && preg_match('/(?:현재|지금|이|해당)\s*(?:화면|페이지|코드|회로|모델|설정|결과)|(?:왜|어디).{0,20}(?:오류|틀|안\s*돼)|(?:보이는|방금\s*실행)/u',$question)===1) {
            return '현재 학습 도구의 설명만 연결되어 있고 실제 코드·실습 상태는 포함되지 않았습니다. 대화 입력 옆의 현재 실습 상태 포함을 선택한 뒤 질문해 주세요. 포함하지 않은 실행 결과나 이미지를 보았다고 추측하지 않겠습니다.';
        }
        if (($context['screen_context'] ?? 'unavailable') !== 'unavailable') { return null; }
        $asksAboutScreen = preg_match('/(?:현재|지금|이|해당)\s*(?:화면|페이지|문제|코드)|(?:화면|페이지|본문).{0,30}(?:보|읽|설명|분석)|(?:예시|예제|샘플)\s*코드|(?:여기|여기에|보이는).{0,25}(?:코드|문제)/u', $question) === 1;
        return $asksAboutScreen
            ? '현재 화면의 본문·예시코드는 챗봇에 연결되지 않아 확인할 수 없습니다. 이전 대화의 다른 문제를 지금 화면으로 간주하지 않겠습니다. 설명이 필요한 코드나 문제 내용을 질문에 붙여 넣어 주세요. 보내주신 내용을 바탕으로 설명할 수 있습니다.'
            : null;
    }

    private function scope(array $context): string
    {
        if (isset($context['screen_policy_revision'])) {
            return hash('sha256', json_encode([$context['screen_policy_revision'],$context['screen_path'],$context['class_id'],$context['problem_id'],
                $context['submission_id'],$context['addon_context']??null,$context['page_hash']??null], JSON_THROW_ON_ERROR));
        }
        if (isset($context['addon_context'])) { return hash('sha256',json_encode($context['addon_context'],JSON_THROW_ON_ERROR)); }
        return hash('sha256', $context['problem_id'] . ':' . $context['class_id'] . ':' . $context['contest_id']);
    }

    private function contextHash(array $context): string
    {
        // Saved level changes do not invalidate an otherwise identical question.
        return hash('sha256', json_encode(array_intersect_key($context, array_flip([
            'problem_id', 'submission_id', 'class_id', 'contest_id', 'problem_hash', 'source_hash', 'result', 'draft_source', 'addon_context', 'page_hash','screen_path','screen_policy_revision','screen_denied',
        ])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function touch(array &$state, bool $activity = true): void
    {
        $state['session_id'] ??= bin2hex(random_bytes(16));
        $state['session_started_at'] ??= time();
        if ($activity || ! isset($state['expires_at'])) {
            $state['expires_at'] = time() + $this->settings->current()->historyMinutes * 60;
        }
    }

    public static function outputContract(): array
    {
        return ['json_schema' => ['type' => 'object', 'additionalProperties' => false,
            'required' => ['result_understanding', 'step_hints', 'review_question'], 'properties' => [
                'result_understanding' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                'step_hints' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5,
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000]],
                'review_question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
            ]]];
    }
}
