<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use DomainException;

/** Request metadata is supplied by trusted server code, never by prompt fields. */
final class AiManagerRequestScope
{
    private ?\Closure $resolver = null;
    private ?AiTaskRequest $request = null;

    public function configure(callable $resolver): void
    {
        if ($this->resolver !== null || $this->request !== null) {
            throw new \LogicException('AI Manager 요청자 해석기는 한 번만 등록할 수 있습니다.');
        }
        $this->resolver = \Closure::fromCallable($resolver);
    }

    public function run(AiTaskRequest $request, callable $operation): mixed
    {
        $previous = $this->request;
        $this->request = $request;
        try { return $operation(); }
        finally { $this->request = $previous; }
    }

    public function request(): AiTaskRequest
    {
        return $this->request ?? throw new DomainException('AI Manager 요청의 업무 문맥이 없습니다.');
    }

    public function facts(): array
    {
        if ($this->resolver === null) {
            throw new DomainException('AI Manager 요청자 권한 해석기가 준비되지 않았습니다.');
        }
        $actor = $this->request()->actorUserId();
        $facts = ($this->resolver)($actor);
        if (!is_array($facts) || !is_int($facts['actor_id'] ?? null) || $facts['actor_id'] < 1
            || ($actor !== null && $actor !== $facts['actor_id'])) {
            throw new DomainException('AI Manager 요청자와 현재 계정이 일치하지 않습니다.');
        }
        return $facts;
    }
}
