<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__, 2));

use CodingPanda\OjPlatform\Modules\AI\Presentation\Action\LearningChatStream;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) { throw new RuntimeException($message); }
};
$session = str_repeat('a', 32);
$request = str_repeat('b', 64);
$time = 0.0;
$fullReads = 0;
$reads = 0;
$clock = static function () use (&$time): float { return $time; };
$reader = static function (bool $full) use (&$reads, &$fullReads, &$time, $session, $request): array {
    ++$reads;
    if ($full) { ++$fullReads; }
    $state = ['session_id' => $session, 'active' => ['request_id' => $request, 'status' => $time >= .3 ? 'completed' : 'running',
        'partial' => $time >= .2 ? '실시간 답변' : '실시간']];
    if ($full) { $state['messages'] = [['role' => 'assistant', 'text' => '최종 답변']]; }
    return $state;
};
$stream = new LearningChatStream($reader, $clock, static function () use (&$time): void { $time += .1; });
$events = array_map(static fn (string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR), iterator_to_array($stream->frames($session, $request), false));
$check($events[0]['event'] === 'state' && $events[0]['value']['active']['status'] === 'running', 'First state is delivered before completion.');
$check(count($events) === 3 && $events[1]['event'] === 'progress' && $events[1]['value']['active']['partial'] === '실시간 답변', 'Only changed progress is emitted.');
$check(! isset($events[1]['value']['messages']), 'Progress frames do not resend the complete history.');
$check(end($events)['value']['active']['status'] === 'completed' && isset(end($events)['value']['messages']), 'Completion carries durable history.');
$check($fullReads === 2 && $reads === 5, 'Frequent progress reads do not trigger job SQL queries.');

foreach (['session_id', 'request_id'] as $changed) {
    $stream = new LearningChatStream(static fn (bool $full): array => ['session_id' => $changed === 'session_id' ? 'other' : $session,
        'active' => ['request_id' => $changed === 'request_id' ? 'other' : $request, 'status' => 'running']], $clock);
    $events = iterator_to_array($stream->frames($session, $request), false);
    $check(count($events) === 1 && json_decode($events[0], true)['event'] === 'reset', 'Changed session/request ends the old connection without history.');
}
$time = 0;
$fullReads = 0;
$stream = new LearningChatStream(static function (bool $full) use (&$fullReads, $session, $request): array {
    if ($full) { ++$fullReads; }
    return ['session_id' => $session, 'active' => ['request_id' => $request, 'status' => 'queued']];
}, $clock, static function () use (&$time): void { $time += .1; });
$events = iterator_to_array($stream->frames($session, $request), false);
$check($time >= 15 && $time < 15.2 && json_decode(end($events), true)['event'] === 'reconnect', 'Connections release the PHP worker after 15 seconds.');
$check($fullReads <= 8, 'Full status/SQL queries are bounded to one per two seconds.');
$response = HttpResponse::eventStream(static fn (): iterable => ['first\n', 'second\n']);
$check($response->status() === 200 && $response->body() === '', 'Existing string responses remain distinct from lazy streaming.');
$check($response->headers()['X-Accel-Buffering'] === 'no' && str_contains($response->headers()['Cache-Control'], 'no-transform'), 'Proxy buffering and caching are disabled.');
$check(iterator_to_array((function () use ($response): Generator { yield from $response->chunks(); })(), false) === ['first\n', 'second\n'], 'Emitter can consume incremental chunks.');
$check(HttpResponse::html('ok')->chunks() === null, 'Ordinary pages retain the original response path.');
$line = LearningChatStream::frame('progress', ['text' => "한글\n<script>alert(1)</script>"]);
$check(substr_count($line, "\n") === 1 && json_decode($line, true)['value']['text'] === "한글\n<script>alert(1)</script>", 'JSON framing preserves UTF-8 and embedded newlines without injecting extra frames.');
echo "Learning chat stream: {$checks} checks passed.\n";
