<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AccessRouter\Application;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use Closure;
use InvalidArgumentException;

final class ActionHandlerRegistry
{
    /**
     * @var array<string, ActionHandler>
     */
    private array $handlers = [];

    public function register(string $actionKey, ActionHandler $handler): void
    {
        if (preg_match('/^oj_[a-z0-9_]+$/', $actionKey) !== 1) {
            throw new InvalidArgumentException('Action Handler 키 형식이 올바르지 않습니다.');
        }

        if (isset($this->handlers[$actionKey])) {
            throw new InvalidArgumentException(sprintf(
                'Action Handler가 중복 등록되었습니다: %s',
                $actionKey
            ));
        }

        $this->handlers[$actionKey] = $handler;
    }

    public function find(string $actionKey): ?ActionHandler
    {
        return $this->handlers[$actionKey] ?? null;
    }

    /** @param Closure():ActionHandler $factory */
    public function registerLazy(string $actionKey, Closure $factory): void
    {
        $this->register($actionKey, new class($factory) implements ActionHandler {
            public function __construct(private readonly Closure $factory) {}

            public function handle(HttpRequest $request): HttpResponse
            {
                return ($this->factory)()->handle($request);
            }
        });
    }

    /**
     * @return array<string, ActionHandler>
     */
    public function all(): array
    {
        ksort($this->handlers);

        return $this->handlers;
    }
}
