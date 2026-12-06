<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Infrastructure\Filesystem;

use CodingPanda\OjPlatform\Modules\AI\Contract\LearningAssistanceStore;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\PrivateDataRootProvider;
use RuntimeException;

final class PrivateLearningAssistanceStore implements LearningAssistanceStore
{
    public function __construct(private readonly PrivateDataRootProvider $roots) {}

    public function transact(int $userId, callable $work): mixed
    {
        $path = $this->path($userId);
        if (is_link($path)) { throw new RuntimeException('학습 도움 저장 경로가 올바르지 않습니다.'); }
        $handle = fopen($path, 'c+');
        if ($handle === false) { throw new RuntimeException('학습 도움 저장소를 열지 못했습니다.'); }
        try {
            if (! flock($handle, LOCK_EX)) { throw new RuntimeException('학습 도움 저장소 잠금에 실패했습니다.'); }
            rewind($handle);
            $raw = stream_get_contents($handle, 262145);
            if ($raw === false || strlen($raw) > 262144) { throw new RuntimeException('학습 도움 저장 한도를 초과했습니다.'); }
            $state = $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($state)) { throw new RuntimeException('학습 도움 저장 형식이 올바르지 않습니다.'); }
            if ((int) ($state['expires_at'] ?? 0) <= time() && $state !== []) {
                $this->archiveState($userId, $state, 'inactive');
                $binding = $state['login_binding'] ?? null;
                $state = is_string($binding) ? ['login_binding' => $binding] : [];
            }
            $result = $work($state);
            $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > 262144) { throw new RuntimeException('대화 보관 한도를 초과했습니다. 새 대화를 시작해 주세요.'); }
            if ($json !== $raw) {
            if ($json !== $raw) {
                rewind($handle);
                if (! ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                    throw new RuntimeException('학습 도움을 저장하지 못했습니다.');
                }
                }
                @chmod($path, 0600);
            }
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function erase(int $userId): void
    {
        $this->transact($userId, function (array &$state) use ($userId): void {
            $state = [];
            $this->archiveData($userId, static function (array &$items): void { $items = []; });
        });
    }

    public function exists(int $userId): bool
    {
        return $this->transact($userId, static fn (array &$state): bool => isset($state['conversations']) || isset($state['active']))
            || $this->archives($userId) !== [];
    }

    public function rotate(int $userId, string $reason, ?string $loginBinding = null): int
    {
        if (! in_array($reason, ['logout', 'login', 'manual'], true)
            || ($loginBinding !== null && preg_match('/^[a-f0-9]{64}$/D', $loginBinding) !== 1)) {
            throw new RuntimeException('대화 세션 요청이 올바르지 않습니다.');
        }
        return $this->transact($userId, function (array &$state) use ($userId, $reason, $loginBinding): int {
            if ($reason === 'login' && $loginBinding !== null && ($state['login_binding'] ?? null) === $loginBinding) { return 0; }
            $jobId = (int) ($state['active']['job_id'] ?? 0);
            $this->archiveState($userId, $state, $reason);
            $binding = $loginBinding ?? $state['login_binding'] ?? null;
            $state = is_string($binding) ? ['login_binding' => $binding] : [];
            return $jobId;
        });
    }

    public function archives(int $userId): array
    {
        return $this->archiveData($userId, static fn (array &$items): array => array_map(
            static fn (array $item): array => array_intersect_key($item, array_flip(['id', 'started_at', 'ended_at', 'reason'])),
            array_reverse($items)));
    }

    public function archived(int $userId, string $archiveId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $archiveId) !== 1) { return null; }
        return $this->archiveData($userId, static function (array &$items) use ($archiveId): ?array {
            foreach ($items as $item) { if ($item['id'] === $archiveId) { return $item; } }
            return null;
        });
    }

    private function archiveState(int $userId, array $state, string $reason): void
    {
        $messages = [];
        foreach ($state['conversations'] ?? [] as $history) { array_push($messages, ...$history); }
        $active = $state['active'] ?? [];
        if (in_array($active['status'] ?? '', ['queued', 'running', 'cancelling', 'failed'], true) && ! empty($active['question'])) {
            $messages[] = ['role' => 'user', 'text' => $active['question']];
            if (! empty($active['partial'])) { $messages[] = ['role' => 'assistant', 'text' => $active['partial']]; }
        }
        if ($messages === []) { return; }
        $sessionId = (string) ($state['session_id'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1) {
            $sessionId = substr(hash('sha256', json_encode([$messages, $active['request_id'] ?? ''], JSON_THROW_ON_ERROR)), 0, 32);
        }
        $item = ['id' => $sessionId, 'started_at' => (int) ($state['session_started_at'] ?? time()),
            'ended_at' => time(), 'reason' => $reason, 'messages' => array_slice($messages, -120)];
        $this->archiveData($userId, static function (array &$items) use ($item): void {
            foreach ($items as $existing) { if ($existing['id'] === $item['id']) { return; } }
            $items[] = $item;
        });
    }

    private function archiveData(int $userId, callable $work): mixed
    {
        $this->path($userId);
        $path = $this->directory() . '/archive-user-' . $userId . '.json';
        if (is_link($path)) { throw new RuntimeException('대화 보관 경로가 올바르지 않습니다.'); }
        $handle = fopen($path, 'c+');
        if ($handle === false) { throw new RuntimeException('대화 보관함을 열지 못했습니다.'); }
        try {
            if (! flock($handle, LOCK_EX)) { throw new RuntimeException('대화 보관함을 잠그지 못했습니다.'); }
            $raw = stream_get_contents($handle, 2097153);
            if ($raw === false || strlen($raw) > 2097152) { throw new RuntimeException('대화 보관 한도를 초과했습니다.'); }
            $items = $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($items)) { throw new RuntimeException('대화 보관 형식이 올바르지 않습니다.'); }
            $items = array_values(array_filter($items, static fn (array $item): bool => (int) ($item['ended_at'] ?? 0) > time() - 2592000));
            $items = array_slice($items, -10);
            $result = $work($items);
            $items = array_slice($items, -10);
            do {
                $json = json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (strlen($json) <= 2097152) { break; }
                array_shift($items);
            } while ($items !== []);
            rewind($handle);
            if (! ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) { throw new RuntimeException('대화 보관함을 저장하지 못했습니다.'); }
            @chmod($path, 0600);
            return $result;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    public function purgeExpired(int $limit = 100): void
    {
        $directory = $this->directory();
        $cursorPath = $directory . '/purge-cursor';
        if (is_link($cursorPath)) { throw new RuntimeException('정리 경로가 올바르지 않습니다.'); }
        $cursor = fopen($cursorPath, 'c+');
        if ($cursor === false) { throw new RuntimeException('정리 상태를 열지 못했습니다.'); }
        try {
            if (! flock($cursor, LOCK_EX | LOCK_NB)) { return; }
            $after = (int) stream_get_contents($cursor, 32);
            $ids = [];
            foreach (new \DirectoryIterator($directory) as $file) {
                if ($file->isFile() && ! $file->isLink() && preg_match('/^user-([1-9][0-9]*)\.json$/D', $file->getFilename(), $match)) {
                    $ids[] = (int) $match[1];
                }
            }
            sort($ids, SORT_NUMERIC);
            $next = array_values(array_filter($ids, static fn (int $id): bool => $id > $after));
            if ($next === []) { $next = $ids; }
            $last = 0;
            foreach (array_slice($next, 0, max(1, min(1000, $limit))) as $id) {
                $this->transact($id, static function (array &$state): void {});
                $this->archives($id);
                $last = $id;
            }
            rewind($cursor);
            if (! ftruncate($cursor, 0) || fwrite($cursor, (string) $last) === false) { throw new RuntimeException('정리 상태를 저장하지 못했습니다.'); }
            @chmod($cursorPath, 0600);
        } finally { flock($cursor, LOCK_UN); fclose($cursor); }
    }

    private function path(int $userId): string
    {
        if ($userId < 1) { throw new RuntimeException('학습 도움 사용자 번호가 올바르지 않습니다.'); }
        return $this->directory() . '/user-' . $userId . '.json';
    }

    private function directory(): string
    {
        $directory = rtrim($this->roots->root(), '/\\') . '/learning-assistance';
        if (is_link($directory) || (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new RuntimeException('학습 도움 비공개 저장소를 만들지 못했습니다.');
        }
        return $directory;
    }
}
