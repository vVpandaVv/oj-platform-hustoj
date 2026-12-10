<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\AiHttpJson;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use DomainException;

final class AiManagerDiagnostics
{
    public function __construct(private readonly AiManagerSettingsService $settings,
        private readonly AiManagerRequestScope $scope, private readonly AiHttpJson $http,
        private readonly AiManagerTaskCatalog $catalog = new AiManagerTaskCatalog()) {}

    /** A signed receipt is not an inference or image-quality test. */
    public function negotiate(AiProviderProfile $profile, AiTaskRequest $request): ?array
    {
        if ($this->settings->signingConfig($profile) === null) { return null; }
        $fingerprint = $this->bindingFingerprint();
        $public = $this->settings->publicStatus();
        $descriptor = $this->catalog->descriptor($request, $public['task_map']);
        $catalogHash = $this->catalog->payload($public['task_map'])['catalog_hash'];
        $nonce = AiManagerSettingsService::b64url(random_bytes(24));
        $reply = $this->scope->run($request, fn (): array => $this->http->post($profile, '/v1/connection-test', ['nonce' => $nonce, 'model' => $profile->model()]));
        if (!hash_equals($fingerprint, $this->bindingFingerprint())) { throw new DomainException('연결 검사 중 AI Manager 설정·업무 목록이 변경되었습니다. 다시 검사하세요.'); }
        if (($reply['connected'] ?? null) !== true || ($reply['generation_performed'] ?? null) !== false
            || ($reply['nonce'] ?? null) !== $nonce || ($reply['issuer'] ?? null) !== $public['issuer']
            || !in_array($reply['role'] ?? null, ['student', 'teacher', 'staff'], true)
            || ($reply['task'] ?? null) !== AiManagerTaskMap::key($request)
            || ($reply['task_category'] ?? null) !== $descriptor['category']
            || ($reply['task_contract'] ?? null) !== $descriptor['contract_hash']
            || ($reply['catalog_hash'] ?? null) !== $catalogHash
            || ($reply['operation'] ?? null) !== $descriptor['operation']
            || ($reply['task_catalog_protocol'] ?? null) !== 1) {
            throw new DomainException('AI Manager 서명 연결 응답이 요청과 일치하지 않습니다.');
        }
        $caps = $reply['capabilities'] ?? null;
        if (!is_array($caps) || ($caps['protocol_version'] ?? null) !== 1
            || !is_int($caps['max_output_tokens'] ?? null) || $caps['max_output_tokens'] < 1 || $caps['max_output_tokens'] > 131072
            || ($caps['model'] ?? null) !== $profile->model() || ($caps['model_limits_applied'] ?? null) !== true
            || ($caps['runtime_limits_applied'] ?? null) !== true
            || !is_int($caps['configured_context_tokens'] ?? null) || $caps['configured_context_tokens'] < 2048
            || !is_int($caps['max_context_tokens'] ?? null) || $caps['max_context_tokens'] < 2048 || $caps['max_context_tokens'] > 2097152) {
            throw new DomainException('AI Manager 기능 협상 응답이 없습니다. 서버를 지원 버전으로 업데이트하세요.');
        }
        if (($caps['configuration_compatible'] ?? false) !== true || $caps['configured_context_tokens'] > $caps['max_context_tokens']
            || $caps['max_output_tokens'] >= $caps['configured_context_tokens']) {
            throw new DomainException('AI Manager 모델의 저장된 문맥 크기가 현재 역할·실행기 한도를 넘습니다. 모델 문맥 설정을 확인하세요.');
        }
        return ['signature_verified' => true, 'role' => $reply['role'] ?? '', 'task' => $reply['task'],
            'generation_verified' => false, 'binding_fingerprint' => $fingerprint, 'capabilities' => $caps];
    }

    public function bindingFingerprint(): string
    {
        return hash('sha256', $this->settings->fingerprint() . '|' . $this->catalog->payload($this->settings->publicStatus()['task_map'])['catalog_hash']);
    }
}
