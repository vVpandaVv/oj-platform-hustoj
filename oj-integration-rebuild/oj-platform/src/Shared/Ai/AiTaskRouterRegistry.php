<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Ai;

use DomainException;
use LogicException;

final class AiTaskRouterRegistry implements DestinationGuardedAiTaskRouter, TextAiTaskRouter
{
    private ?AiTaskRouter $router = null;
    private ?\Closure $executionGuard=null;
    public function attachExecutionGuard(callable $guard):void
    {if($this->executionGuard!==null){throw new LogicException('AI execution guard already attached.');}$this->executionGuard=\Closure::fromCallable($guard);}
    private function authorizeExecution(AiTaskRequest $request):void{if($this->executionGuard!==null){($this->executionGuard)($request);}}

    public function register(AiTaskRouter $router): void
    {
        if ($router === $this || $this->router !== null) {
            throw new LogicException('공통 AI 작업 라우터는 하나만 등록할 수 있습니다.');
        }
        $this->router = $router;
    }

    public function canRoute(
        string $taskType,
        bool $requiresSubmissionSource = false
    ): bool {
        return $this->router?->canRoute(
            $taskType,
            $requiresSubmissionSource
        ) ?? false;
    }

    public function snapshot(
        string $taskType,
        bool $requiresSubmissionSource = false
    ): AiTaskAssignmentSnapshot {
        return $this->requiredRouter()->snapshot(
            $taskType,
            $requiresSubmissionSource
        );
    }

    public function execute(
        AiTaskAssignmentSnapshot $assignment,
        AiTaskRequest $request
    ): AiTaskResponse {
        $this->authorizeExecution($request);
        return $this->requiredRouter()->execute($assignment, $request);
    }

    public function isConfigured(): bool
    {
        return $this->router !== null;
    }

    public function routingDestination(AiTaskAssignmentSnapshot $assignment): array
    {
        return $this->requiredGuardedRouter()->routingDestination($assignment);
    }

    public function executeGuarded(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $authorize): AiTaskResponse
    {
        $this->authorizeExecution($request);
        return $this->requiredGuardedRouter()->executeGuarded($assignment, $request, $authorize);
    }

    private function requiredGuardedRouter(): DestinationGuardedAiTaskRouter
    {
        $router = $this->requiredRouter();
        if (!$router instanceof DestinationGuardedAiTaskRouter) {
            throw new AiDestinationDenied('이 AI 연결은 전송 대상과 동의 확인을 지원하지 않습니다. AI 연결 설정을 확인하세요.');
        }
        return $router;
    }

    public function executeText(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $onDelta): AiTaskResponse
    {
        $this->authorizeExecution($request);
        $router = $this->requiredRouter();
        if (! $router instanceof TextAiTaskRouter) { throw new DomainException('AI 라우터가 텍스트 채팅을 지원하지 않습니다.'); }
        return $router->executeText($assignment, $request, $onDelta);
    }

    private function requiredRouter(): AiTaskRouter
    {
        if ($this->router === null) {
            throw new DomainException(
                'AI 연결 프로필과 작업별 배정을 먼저 설정해 주세요.'
            );
        }

        return $this->router;
    }
}
