<?php

declare(strict_types=1);

require __DIR__ . '/learning-chat.php';
$sessionChecks = 0;
function sessionCheck(bool $value, string $message): void
{
    global $sessionChecks;
    ++$sessionChecks;
    if (! $value) { throw new RuntimeException($message); }
}
mkdir($dir, 0700, true);
$seedSession = static function (string $text, int $expires = 3600, int $turns = 1) use ($private, $uid): string {
    $id = bin2hex(random_bytes(16));
    $private->transact($uid, static function (array &$state) use ($id, $text, $expires, $turns): void {
        $messages = [];
        for ($i = 0; $i < $turns; ++$i) {
            $messages[] = ['role' => 'user', 'text' => '질문 ' . $i];
            $messages[] = ['role' => 'assistant', 'text' => $text];
        }
        $state = ['session_id' => $id, 'session_started_at' => time() - 100, 'expires_at' => time() + $expires,
            'conversation_version' => 2, 'conversations' => ['site' => $messages]];
    });
    return $id;
};
try {
    $old = $seedSession('로그아웃 전 답변');
    $chatService->endSession($uid, 'logout');
    $new = $chatService->bootstrap($uid, 'chat-student', []);
    sessionCheck($new['session_id'] !== $old && $new['messages'] === [], 'Logout starts a fresh conversation rather than reusing old turns.');
    $archives = $private->archives($uid);
    sessionCheck(count($archives) === 1 && $archives[0]['reason'] === 'logout', 'Logout archives a nonempty session.');
    sessionCheck($private->archived($uid, $old)['messages'][1]['text'] === '로그아웃 전 답변', 'Archived messages remain readable by their owner.');
    sessionCheck($private->archived($uid + 1, $old) === null && $private->archived($uid, '../user-1') === null, 'Archive lookup rejects other users and path-like identifiers.');
    $idle = $seedSession('유휴 전 답변', -1);
    $new = $chatService->status($uid);
    sessionCheck($new['session_id'] !== $idle && $new['messages'] === [], 'Inactivity rotates the active dialogue.');
    sessionCheck($private->archived($uid, $idle)['reason'] === 'inactive', 'Expired sessions are archived before state is reset.');
    $chatService->status($uid);
    sessionCheck(count($private->archives($uid)) === 2, 'Repeated status checks do not duplicate archived sessions.');
    $private->transact($uid, static function (array &$state): void { $state['expires_at'] = time() + 120; });
    $expiry = $private->transact($uid, static fn (array &$state): int => $state['expires_at']);
    $chatService->status($uid);
    sessionCheck($private->transact($uid, static fn (array &$state): int => $state['expires_at']) === $expiry, 'Passive polling does not keep an unused conversation alive.');
    $chatService->bootstrap($uid, 'chat-student', []);
    sessionCheck($private->transact($uid, static fn (array &$state): int => $state['expires_at']) > $expiry, 'Opening the current dialogue counts as activity.');
    $chatService->endSession($uid, 'login', str_repeat('a', 64));
    $private->transact($uid, static function (array &$state): void {
        $state['expires_at'] = time() + 3600; $state['session_id'] = str_repeat('b', 32);
        $state['conversations'] = ['site' => [['role' => 'user', 'text' => '새 로그인 질문'], ['role' => 'assistant', 'text' => '새 로그인 답변']]];
    });
    $chatService->endSession($uid, 'login', str_repeat('a', 64));
    sessionCheck($chatService->status($uid)['messages'] !== [], 'Refreshing the same authentication session does not archive an active chat.');
    $chatService->endSession($uid, 'login', str_repeat('c', 64));
    sessionCheck($chatService->status($uid)['messages'] === [] && $private->archived($uid, str_repeat('b', 32))['reason'] === 'login', 'A new authentication session archives the old dialogue.');
    $chatRouter->customText = '새 세션의 답변'; $chatRouter->onExecute = null;
    $chatService->send($uid, 'chat-student', [], '새 질문', str_repeat('8', 64));
    $chatService->run($uid, $chatJobs->calls[array_key_last($chatJobs->calls)]['targets'][0]->payload());
    sessionCheck($chatRouter->input['conversation'] === [], 'Archived history is never automatically sent to the AI in a new session.');
    $chatService->endSession($uid);
    sessionCheck($chatService->status($uid)['messages'] === [], 'Manual new-chat action archives and clears the current session.');
    $chatRouter->onExecute = static function () use ($chatService, $uid): void { $chatService->endSession($uid, 'logout'); };
    $chatService->send($uid, 'chat-student', [], '종료 도중의 질문', str_repeat('7', 64));
    $chatService->run($uid, $chatJobs->calls[array_key_last($chatJobs->calls)]['targets'][0]->payload());
    sessionCheck($chatService->status($uid)['messages'] === [], 'A late AI reply cannot enter the next conversation after logout.');
    $chatRouter->onExecute = null;
    for ($i = 0; $i < 12; ++$i) { $seedSession('세션 ' . $i); $private->rotate($uid, 'manual'); }
    sessionCheck(count($private->archives($uid)) === 10, 'Archive count is capped at ten per user.');
    $archivePath = $dir . '/learning-assistance/archive-user-' . $uid . '.json';
    $items = json_decode(file_get_contents($archivePath), true, 64, JSON_THROW_ON_ERROR);
    $items[0]['ended_at'] = time() - 2592001;
    file_put_contents($archivePath, json_encode($items, JSON_THROW_ON_ERROR));
    sessionCheck(count($private->archives($uid)) === 9, 'Archives older than thirty days are pruned.');
    for ($i = 0; $i < 10; ++$i) { $seedSession(str_repeat('a', 48000), 3600, 5); $private->rotate($uid, 'manual'); }
    sessionCheck(filesize($archivePath) <= 2097152 && count($private->archives($uid)) < 10, 'Aggregate archive bytes are bounded independently of count.');
    sessionCheck($private->exists($uid), 'Account-erasure verification detects archived data even without active dialogue.');
    $private->erase($uid);
    sessionCheck(! $private->exists($uid) && $private->archives($uid) === [], 'Account erasure removes active and archived messages.');
    $configStore->value = (new \CodingPanda\OjPlatform\Modules\AI\Domain\LearningAssistanceSettings(true, true, true))->toArray();
    $chatService->bootstrap($uid, 'chat-student', ['submission_id' => 503]);
    $firstAutomatic = $chatJobs->calls[array_key_last($chatJobs->calls)]['targets'][0]->payload()['request_id'];
    $chatService->endSession($uid, 'logout');
    $chatService->bootstrap($uid, 'chat-student', ['submission_id' => 503]);
    $nextAutomatic = $chatJobs->calls[array_key_last($chatJobs->calls)]['targets'][0]->payload()['request_id'];
    sessionCheck($firstAutomatic !== $nextAutomatic, 'Automatic-feedback deduplication stays within the chat session, not across logins.');
} finally {
    foreach (glob($dir . '/learning-assistance/*') ?: [] as $file) { unlink($file); }
    rmdir($dir . '/learning-assistance'); rmdir($dir);
}
echo "Learning chat sessions: {$sessionChecks} checks passed (logout/login, inactivity, isolation, limits and erasure).\n";
