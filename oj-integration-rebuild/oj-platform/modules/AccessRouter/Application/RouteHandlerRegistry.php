<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AccessRouter\Application;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandlerCollection;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use Closure;
use InvalidArgumentException;

final class RouteHandlerRegistry implements RouteHandlerCollection
{
    /**
     * @var array<string, RouteHandler>
     */
    private array $handlers = [];

    public function register(string $routeName, RouteHandler $handler): void
    {
        if (preg_match('/^[a-z][a-z0-9_.-]*$/', $routeName) !== 1) {
            throw new InvalidArgumentException('Route Handler 키 형식이 올바르지 않습니다.');
        }

        if (isset($this->handlers[$routeName])) {
            throw new InvalidArgumentException(sprintf(
                'Route Handler가 중복 등록되었습니다: %s',
                $routeName
            ));
        }

        $this->handlers[$routeName] = $handler;
    }

    public function find(string $routeName): ?RouteHandler
    {
        return $this->handlers[$routeName] ?? null;
    }

    /** @param Closure():RouteHandler $factory */
    public function registerLazy(string $routeName, Closure $factory): void
    {
        $this->register($routeName, new class($factory) implements RouteHandler {
            public function __construct(private readonly Closure $factory) {}

            public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
            {
                return ($this->factory)()->handle($route, $request);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_keys($this->handlers);
        sort($keys);

        return $keys;
    }
}
