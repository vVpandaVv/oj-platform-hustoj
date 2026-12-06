<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Presentation\Action;

use Closure;
use Generator;

final class LearningChatStream
{
    /** @param Closure(bool): array $read */
    public function __construct(private readonly Closure $read,
        private readonly ?Closure $now = null, private readonly ?Closure $pause = null) {}

    /** @return Generator<string> */
    public function frames(string $sessionId, string $requestId): Generator
    {
        $clock = $this->now ?? static fn (): float => microtime(true);
        $pause = $this->pause ?? static fn (): mixed => usleep(100000);
        $deadline = $clock() + 15;
        $nextFull = 0.0;
        $signature = '';
        while ($clock() < $deadline) {
            $full = $clock() >= $nextFull;
            $value = ($this->read)($full);
            if (($value['session_id'] ?? '') !== $sessionId || ($value['active']['request_id'] ?? '') !== $requestId) {
                yield self::frame('reset', []);
                return;
            }
            $current = json_encode($value['active'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $pending = in_array($value['active']['status'] ?? '', ['queued', 'running', 'cancelling'], true);
            if ($full || $current !== $signature || ! $pending) {
                if (! $pending && ! $full) {
                    $value = ($this->read)(true); $full = true;
                    if (($value['session_id'] ?? '') !== $sessionId || ($value['active']['request_id'] ?? '') !== $requestId) {
                        yield self::frame('reset', []);
                        return;
                    }
                }
                yield self::frame($full ? 'state' : 'progress', $value);
                $signature = $current;
            }
            if (! $pending) { return; }
            if ($full) { $nextFull = $clock() + 2; }
            $pause();
        }
        yield self::frame('reconnect', []);
    }

    public static function frame(string $event, array $value): string
    {
        return json_encode(['event' => $event, 'value' => $value],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
