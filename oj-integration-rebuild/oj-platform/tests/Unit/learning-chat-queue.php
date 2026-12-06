<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Jobs\Infrastructure\WordPress\WordPressJobQueue;
use CodingPanda\OjPlatform\Modules\Jobs\Infrastructure\WordPress\WordPressJobWakeup;
use CodingPanda\OjPlatform\Modules\Jobs\Infrastructure\WordPress\LearningChatWakeup;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWakeup;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobQueueReadiness;

require __DIR__ . '/jobs-wakeup.php';
$beforeChatQueue = $assertions;
$sqlDb = new class {
    public array $sql = [];
    public string $last_error = '';
    public function get_var(string $sql): mixed { $this->sql[] = $sql; return null; }
    public function get_results(string $sql): array { $this->sql[] = $sql; return []; }
    public function prepare(string $sql, mixed ...$args): string { return $sql; }
    public function insert(): bool { return true; }
    public function update(): bool { return true; }
    public function query(): int { return 0; }
    public function get_row(): mixed { return null; }
};
foreach ([true => "= 'learning_chat_generate'", false => "<> 'learning_chat_generate'"] as $lane => $condition) {
    $sqlDb->sql = [];
    $isolated = new WordPressJobQueue($sqlDb, (bool) $lane);
    $isolated->hasReadyItems();
    $isolated->claim('chat-test', 300);
    $selectionSql = array_values(array_filter($sqlDb->sql, static fn (string $sql): bool => str_contains($sql, 'i.attempt_count < i.max_attempts')));
    jobsSame(2, count($selectionSql), 'Readiness and claim both use lane selection.');
    foreach ($selectionSql as $sql) {
        jobsAssert(str_contains($sql, $condition), 'Only the intended job type can enter a lane.');
        jobsAssert(str_contains($sql, 'ORDER BY i.available_at ASC, i.id ASC'), 'FIFO order is stable within each lane.');
    }
}
$backgroundSignal = new class implements JobWakeup { public int $calls = 0; public function wake(): void { ++$this->calls; } };
$chatSignal = new class implements JobWakeup { public int $calls = 0; public function wake(): void { ++$this->calls; } };
$onlyChatReady = new class implements JobQueueReadiness { public function hasReadyItems(): bool { return true; } };
$noBackground = new class implements JobQueueReadiness { public function hasReadyItems(): bool { return false; } };
(new LearningChatWakeup($backgroundSignal, $chatSignal, $onlyChatReady, $noBackground))->wake();
jobsSame(1, $chatSignal->calls, 'Enqueue signals chat immediately.');
jobsSame(0, $backgroundSignal->calls, 'Chat alone cannot spawn an idle batch worker.');
$chatDb = new WakeDatabase();
$chatWake = new WordPressJobWakeup($chatDb, $errors, '_chat');
$chatWake->wake();
$signalBody = $GLOBALS['wake_http'][array_key_last($GLOBALS['wake_http'])][1]['body'];
jobsSame('oj_platform_run_jobs_chat', $signalBody['action'], 'The chat ticket targets the dedicated endpoint.');
jobsSame(true, $chatWake->consume($signalBody['ticket']), 'The dedicated ticket is consumed once.');
jobsSame(false, $chatWake->consume($signalBody['ticket']), 'Dedicated ticket replay is rejected.');
echo 'Learning chat queue: ' . ($assertions - $beforeChatQueue) . " checks passed.\n";
