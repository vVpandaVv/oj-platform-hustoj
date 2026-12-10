<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use DomainException;

final class AiManagerSigner
{
    public function __construct(private readonly AiManagerSettingsService $settings, private readonly AiManagerRequestScope $scope,
        private readonly AiManagerTaskCatalog $catalog = new AiManagerTaskCatalog()) {}

    public function usesProfile(AiProviderProfile $profile): bool { return $this->settings->signingConfig($profile) !== null; }

    public function catalogPayload(AiProviderProfile $profile): ?array
    {
        $config = $this->settings->signingConfig($profile);
        return $config === null ? null : $this->catalog->payload($config['task_map']);
    }

    public function catalogCacheKey(AiProviderProfile $profile): string
    {
        return hash('sha256', $this->settings->fingerprint() . '|' . $profile->baseUrl() . '|' . hash('sha256', $profile->secret()));
    }

    public function prepareBody(AiProviderProfile $profile, string $path, array $body): array
    {
        if (!$this->usesProfile($profile) || $path !== '/v1/chat/completions' || ($body['response_format'] ?? null) !== ['type' => 'json_object']) { return $body; }
        $schema = \CodingPanda\OjPlatform\Modules\Settings\Domain\AiStructuredOutput::fromInput($this->scope->request()->input());
        if ($schema !== null) {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'oj_assessment', 'strict' => true, 'schema' => $schema]];
        }
        return $body;
    }

    public function headers(AiProviderProfile $profile, string $path, string $body, array $headers): array
    {
        $config = $this->settings->signingConfig($profile);
        if ($config === null) { return $headers; }
        if (!in_array($path, ['/v1/chat/completions', '/api/chat', '/v1/connection-test', '/v1/task-catalog'], true)) {
            throw new DomainException('이 AI Manager 서명 경로는 허용하지 않습니다.');
        }
        $facts = $this->scope->facts();
        $courses = $facts['course_ids'] ?? null;
        if (!in_array($facts['role'] ?? null, ['student', 'teacher', 'staff'], true) || !is_array($courses) || !array_is_list($courses) || count($courses) > 64) {
            throw new DomainException('AI Manager에 전달할 현재 역할·수업 범위를 확인하세요.');
        }
        foreach ($courses as $course) {
            if (!is_string($course) || preg_match('/^(?:class|group):[1-9][0-9]*$/D', $course) !== 1) { throw new DomainException('AI Manager 수업 범위 형식이 올바르지 않습니다.'); }
        }
        $payload = $this->catalog->payload($config['task_map']);
        $descriptor = $path === '/v1/task-catalog' ? null : $this->catalog->descriptor($this->scope->request(), $config['task_map']);
        $operation = $descriptor['operation'] ?? '';
        $now = time();
        $claims = ['v' => 2, 'iss' => $config['issuer'], 'aud' => 'oj-ai-manager',
            'sub' => hash_hmac('sha256', 'oj-user:' . $facts['actor_id'], $config['subject_key']),
            'role' => $facts['role'], 'course_ids' => array_values(array_unique($courses)),
            'task' => $descriptor['id'] ?? 'catalog_sync', 'task_category' => $descriptor['category'] ?? 'catalog_sync',
            'task_contract' => $descriptor['contract_hash'] ?? $payload['catalog_hash'],
            'catalog_hash' => $payload['catalog_hash'], 'operation' => $operation,
            'iat' => $now, 'exp' => $now + 300, 'jti' => AiManagerSettingsService::b64url(random_bytes(18)),
            'method' => 'POST', 'path' => $path, 'body_sha256' => hash('sha256', $body), 'client_key_id' => $config['client_key_id']];
        $encoded = AiManagerSettingsService::b64url(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $headers['X-OJ-Delegation'] = $encoded . '.' . AiManagerSettingsService::b64url(sodium_crypto_sign_detached('ojai-delegation-v2.' . $encoded, $config['private']));
        return $headers;
    }
}
