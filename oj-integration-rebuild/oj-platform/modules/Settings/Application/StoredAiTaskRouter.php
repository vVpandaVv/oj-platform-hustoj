<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Modules\Settings\Contract\AiEndpointPolicy;
use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use CodingPanda\OjPlatform\Modules\Settings\Contract\StructuredAiProviderClient;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiStructuredOutput;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiEndpointAddress;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskResponse;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRouter;
use DomainException;
use Throwable;

final class StoredAiTaskRouter implements AiTaskRouter, \CodingPanda\OjPlatform\Shared\Ai\TextAiTaskRouter, \CodingPanda\OjPlatform\Shared\Ai\DestinationGuardedAiTaskRouter
{
    public function __construct(
        private readonly AiProviderCatalog $catalog,
        private readonly AiProviderSettingsService $providers,
        private readonly AiTaskRoutingService $routing,
        private readonly AiProviderClientRegistry $clients,
        private readonly AiEndpointPolicy $endpoints,
        private readonly AiTaskPromptFactory $prompts,
        private readonly ?AiUsageRecorder $usage = null,
        private readonly ?AiManagerRequestScope $managerScope = null,
        private readonly ?AiManagerSettingsService $managerSettings = null
    ) {
    }

    public function canRoute(
        string $taskType,
        bool $requiresSubmissionSource = false
    ): bool {
        try {
            $requiresSubmissionSource = $requiresSubmissionSource
                || $this->catalog->requiresSubmissionSource($taskType);
            $assignment = $this->routing->find($taskType);
            if (! $assignment instanceof AiTaskAssignment) {
                return false;
            }
            $profile = $this->providers->find($assignment->primaryProfileKey());
            if (
                ! $profile instanceof AiProviderProfile
                || ! $profile->allowsTask($taskType)
                || ($requiresSubmissionSource && ! $profile->allowsSubmissionSource())
            ) {
                return false;
            }
            $fallbackKey = $assignment->fallbackProfileKey();
            if ($fallbackKey === null) {
                return true;
            }
            $fallback = $this->providers->find($fallbackKey);

            return $fallback instanceof AiProviderProfile
                && $fallback->allowsTask($taskType)
                && (! $requiresSubmissionSource || $fallback->allowsSubmissionSource());
        } catch (Throwable) {
            return false;
        }
    }

    public function snapshot(
        string $taskType,
        bool $requiresSubmissionSource = false
    ): AiTaskAssignmentSnapshot {
        $requiresSubmissionSource = $requiresSubmissionSource
            || $this->catalog->requiresSubmissionSource($taskType);
        $assignment = $this->routing->find($taskType);
        if (! $assignment instanceof AiTaskAssignment) {
            throw new DomainException('AI 작업에 연결 프로필이 배정되지 않았습니다.');
        }
        $primary = $this->requiredProfile(
            $assignment->primaryProfileKey(),
            $taskType,
            $requiresSubmissionSource
        );
        $fallback = $assignment->fallbackProfileKey() !== null
            ? $this->requiredProfile(
                $assignment->fallbackProfileKey(),
                $taskType,
                $requiresSubmissionSource
            )
            : null;

        return new AiTaskAssignmentSnapshot(
            $taskType,
            $this->routing->snapshot()->revision(),
            $primary->key(),
            $fallback?->key(),
            $this->assignmentFingerprint($assignment, $primary, $fallback)
        );
    }

    public function execute(
        AiTaskAssignmentSnapshot $assignment,
        AiTaskRequest $request
    ): AiTaskResponse {
        return $this->executeRequest($assignment, $request);
    }

    public function executeText(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $onDelta): AiTaskResponse
    {
        if ($request->taskType() !== 'learning_chat' || $request->contractVersion() !== 'learning-chat-v2') {
            throw new DomainException('텍스트 채팅 작업 계약이 올바르지 않습니다.');
        }
        return $this->executeRequest($assignment, $request, $onDelta);
    }

    public function routingDestination(AiTaskAssignmentSnapshot $assignment): array
    {
        $requires=$this->catalog->requiresSubmissionSource($assignment->taskType());
        $profile=$this->requiredProfile($assignment->primaryProfileKey(),$assignment->taskType(),$requires);
        $result=$this->destination($assignment,$profile,'primary');
        if($assignment->fallbackProfileKey()!==null){$fallback=$this->requiredProfile($assignment->fallbackProfileKey(),$assignment->taskType(),$requires);$result['fallback_destination']=$this->destination($assignment,$fallback,'fallback');}
        return $result;
    }

    public function executeGuarded(AiTaskAssignmentSnapshot $assignment,AiTaskRequest $request,callable $authorize): AiTaskResponse
    {
        return $this->executeRequest($assignment,$request,null,$authorize);
    }

    private function destination(AiTaskAssignmentSnapshot $assignment,AiProviderProfile $profile,string $role):array
    {
        return ['task_key'=>$assignment->taskType(),'provider_key'=>$profile->providerKey(),'model_key'=>$profile->model(),
            'profile_fingerprint'=>$assignment->profileFingerprint(),'profile_key'=>$profile->key(),
            'routing_revision'=>$assignment->routingRevision(),'role'=>$role];
    }

    private function consent(?callable $authorize,array $destination,bool $dispatched):void
    {
        if($authorize===null){return;}
        try { $allowed=$authorize($destination); }
        catch (\Throwable $error) { throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied($error instanceof DomainException?$error->getMessage():'AI 전송 동의를 확인하지 못했습니다.',$dispatched); }
        if($allowed!==true){throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied('이 AI 작업과 실제 전송 대상에 대한 교사 동의가 필요합니다.',$dispatched);}
    }

    private function executeRequest(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, ?callable $onDelta = null, ?callable $authorize = null): AiTaskResponse
    {
        if ($request->taskType() === 'learning_chat' && $request->contractVersion() !== 'learning-chat-v2') {
            throw new DomainException('이전 채팅 계약입니다. 현재 설정으로 새 질문을 등록해 주세요.');
        }
        $emitted = false;
        $deliver = $onDelta === null ? null : static function (string $text) use ($onDelta, &$emitted): void {
            $emitted = true; $onDelta($text);
        };
        if ($request->taskType() !== $assignment->taskType()) {
            throw new DomainException('AI 작업 요청과 배정이 일치하지 않습니다.');
        }
        $current = $this->routing->findAtRevision(
            $assignment->taskType(),
            $assignment->routingRevision()
        );
        if (! $current instanceof AiTaskAssignment) {
            throw new DomainException('AI 작업 배정이 제거되었습니다.');
        }
        if (
            $current->primaryProfileKey() !== $assignment->primaryProfileKey()
            || $current->fallbackProfileKey() !== $assignment->fallbackProfileKey()
        ) {
            throw new DomainException(
                'AI 작업 배정이 작업 등록 시점과 달라졌습니다. '
                . '현재 설정으로 새 작업을 등록해 주세요.'
            );
        }
        $requiresSubmissionSource = $this->catalog->requiresSubmissionSource($assignment->taskType());
        $primary = $this->requiredProfile(
            $assignment->primaryProfileKey(),
            $assignment->taskType(),
            $requiresSubmissionSource
        );
        $fallback = $assignment->fallbackProfileKey() !== null
            ? $this->requiredProfile(
                $assignment->fallbackProfileKey(),
                $assignment->taskType(),
                $requiresSubmissionSource
            )
            : null;
        $fingerprint = $this->assignmentFingerprint($current, $primary, $fallback);
        if (! hash_equals($assignment->profileFingerprint(), $fingerprint)) {
            throw new DomainException(
                'AI 연결 프로필이 작업 등록 시점과 달라졌습니다. '
                . '현재 설정으로 새 작업을 등록해 주세요.'
            );
        }
        try {
            $destination=$this->destination($assignment,$primary,'primary');
            $this->consent($authorize,$destination,false);
            $result=$this->executeProfile(
                $primary,
                $request,
                $current->maxOutputTokens(),
                $fingerprint,
                $current->ollamaOptions(),
                $current->stream(),
                $deliver
            );
            $this->consent($authorize,$destination,true);
            return $result;
        } catch (AiProviderException $error) {
            if (
                $emitted || ! $error->isTransient()
                || $fallback === null
                || $current->fallbackPolicy() !== 'transient_only'
            ) {
                throw $error;
            }

            $destination=$this->destination($assignment,$fallback,'fallback');
            $this->consent($authorize,$destination,true);
            $result=$this->executeProfile(
                $fallback,
                $request,
                $current->maxOutputTokens(),
                $fingerprint,
                $current->ollamaOptions(),
                $current->stream(),
                $deliver
            );
            $this->consent($authorize,$destination,true);
            return $result;
        }
    }

    private function executeProfile(
        AiProviderProfile $profile,
        AiTaskRequest $request,
        int $maxOutputTokens,
        string $assignmentFingerprint,
        array $ollamaOptions,
        bool $stream = false,
        ?callable $onDelta = null
    ): AiTaskResponse {
        $managerFingerprint = $this->managerSettings !== null && $this->managerSettings->matches($profile)
            ? $this->managerSettings->fingerprint() : null;
        $definition = $this->catalog->get($profile->providerKey());
        $endpoint = $this->endpoints->validate($definition, $profile->baseUrl());
        $currentIps = AiEndpointAddress::canonicalList($endpoint->resolvedIps());
        $storedIps = AiEndpointAddress::canonicalList($profile->resolvedIps());
        sort($currentIps);
        sort($storedIps);
        if ($currentIps !== $storedIps) {
            throw new DomainException('AI 서버 주소가 후보 검사 시점과 달라졌습니다.');
        }
        $client = $this->clients->get($definition->adapterKey());
        $messages = $this->prompts->messages($request);
        if ($request->taskType() === 'learning_chat' && $request->contractVersion() === 'learning-chat-v2') {
            if (! $client instanceof \CodingPanda\OjPlatform\Modules\Settings\Contract\TextAiProviderClient) {
                throw new DomainException('선택한 AI 연결은 텍스트 채팅을 지원하지 않습니다.');
            }
            $bounded = (new LearningChatPromptBudget())->prepare($this->prompts, $request, $maxOutputTokens,
                $definition->adapterKey() === 'ollama'
                    ? ($ollamaOptions['num_ctx'] ?? LearningChatPromptBudget::UNSET_OLLAMA_CONTEXT) : null);
            $messages = $bounded['messages'];
            $generateText = fn (): array => $client->generateText($profile, $messages, $maxOutputTokens,
                $definition->adapterKey() === 'ollama' ? $ollamaOptions : [],
                $stream ? ($onDelta ?? static function (string $text): void {}) : null);
            $generate = fn (): array => $this->usage !== null ? $this->usage->withTask($request->taskType(), false, $generateText) : $generateText();
            $output = $this->managerScope !== null ? $this->managerScope->run($request, $generate) : $generate();
            $this->assertManagerUnchanged($managerFingerprint);
            if ($bounded['history_reduced']) { $output['history_reduced'] = true; }
            return new AiTaskResponse($output, $profile->key(), $profile->providerKey(), $profile->model(), $assignmentFingerprint);
        }
        $schema = AiStructuredOutput::fromInput($request->input());
        $options = $definition->adapterKey() === 'ollama' ? $ollamaOptions : [];
        if ($stream && ($definition->adapterKey() !== 'ollama'
            || ! $client instanceof \CodingPanda\OjPlatform\Modules\Settings\Contract\StreamedAiProviderClient)) {
            throw new DomainException('스트리밍 수신은 Ollama 챗봇 작업에서만 사용할 수 있습니다.');
        }
        $generate = fn (): array => $stream
            ? $client->generateStreamed($profile, $messages, $maxOutputTokens, $schema, $options)
            : ($client instanceof StructuredAiProviderClient
            ? $client->generateStructured($profile, $messages, $maxOutputTokens, $schema, $options)
            : $client->generate($profile, $messages, $maxOutputTokens));
        $invoke = fn (): array => $this->usage !== null
            ? $this->usage->withTask($request->taskType(), false, $generate) : $generate();
        $output = $this->managerScope !== null ? $this->managerScope->run($request, $invoke) : $invoke();
        $this->assertManagerUnchanged($managerFingerprint);

        return new AiTaskResponse(
            $output,
            $profile->key(),
            $profile->providerKey(),
            $profile->model(),
            $assignmentFingerprint
        );
    }

    private function requiredProfile(
        string $profileKey,
        string $taskType,
        bool $requiresSubmissionSource
    ): AiProviderProfile {
        $profile = $this->providers->find($profileKey);
        if (
            ! $profile instanceof AiProviderProfile
            || ! $profile->allowsTask($taskType)
            || ($requiresSubmissionSource && ! $profile->allowsSubmissionSource())
        ) {
            throw new DomainException('AI 연결 프로필이 현재 작업을 허용하지 않습니다.');
        }

        return $profile;
    }

    private function assertManagerUnchanged(?string $expected): void
    {
        if ($expected !== null && $expected !== $this->managerSettings?->fingerprint()) {
            throw new DomainException('AI 응답 중 서명 설정이 변경되어 결과를 적용하지 않았습니다. 최신 설정으로 다시 요청하세요.');
        }
    }

    private function assignmentFingerprint(
        AiTaskAssignment $assignment,
        AiProviderProfile $primary,
        ?AiProviderProfile $fallback
    ): string {
        $parts = [
            $assignment->taskType(),
            $primary->fingerprint(),
            $fallback?->fingerprint() ?? '',
            (string) $assignment->maxOutputTokens(),
            $assignment->fallbackPolicy(),
            $this->catalog->taskContractFingerprint($assignment->taskType()),
        ];
        if ($assignment->ollamaOptions() !== []) {
            $parts[] = json_encode($assignment->ollamaOptions(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        if ($assignment->stream()) { $parts[] = 'stream:1'; }
        if ($this->managerSettings !== null && ($this->managerSettings->matches($primary)
            || ($fallback !== null && $this->managerSettings->matches($fallback)))) {
            $parts[] = 'ai-manager:' . $this->managerSettings->fingerprint();
        }
        return hash('sha256', implode('|', $parts));
    }
}
