<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Modules\Settings\Contract\{SecretReference, SecretVault, SettingsManager, SettingsSnapshot};
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use DomainException;

/** Keys never leave SecretVault through the public status representation. */
final class AiManagerSettingsService
{
    public function __construct(private readonly SettingsManager $settings, private readonly SecretVault $vault) {}

    public function snapshot(): SettingsSnapshot { return $this->settings->read('ai_manager'); }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(['task-catalog-v1/delegation-v2', $this->snapshot()->revision(), $this->publicStatus()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function value(): ?array
    {
        $reference = $this->snapshot()->value();
        if ($reference === null) { return null; }
        if (!$reference instanceof SecretReference) { throw new DomainException('AI Manager 비밀 설정 참조를 확인하세요.'); }
        $value = $this->vault->reveal($reference);
        if (!is_array($value) || ($value['version'] ?? null) !== 1) { throw new DomainException('AI Manager 설정을 해석할 수 없습니다.'); }
        return $value;
    }

    public function publicStatus(): array
    {
        $value = $this->value();
        if ($value === null) { return ['enabled' => false, 'origin' => '', 'issuer' => '', 'client_key_id' => '', 'public_key' => '', 'task_map' => []]; }
        self::requireSodium();
        $private = self::secret($value['private_key_base64'] ?? '', 64);
        $public = array_intersect_key($value, array_flip(['enabled', 'origin', 'issuer', 'client_key_id']));
        $public['task_map'] = $value['task_map'];
        return $public + ['public_key' => self::b64url(sodium_crypto_sign_publickey_from_secretkey($private))];
    }

    public function matches(AiProviderProfile $profile): bool
    {
        $value = $this->value();
        return ($value['enabled'] ?? false) === true && $this->sameOrigin($profile, $value['origin']);
    }

    public function signingConfig(AiProviderProfile $profile): ?array
    {
        $value = $this->value();
        if (($value['enabled'] ?? false) !== true || !$this->sameOrigin($profile, $value['origin'])) {
            if (str_starts_with($profile->secret(), 'ojai_')) { throw new DomainException('이 AI Manager 연결의 서명 설정을 먼저 저장하세요.'); }
            return null;
        }
        if (!str_starts_with($profile->secret(), 'ojai_' . $value['client_key_id'] . '.')) {
            throw new DomainException('AI Manager 연결 키 ID와 프로필 API 비밀값이 일치하지 않습니다.');
        }
        self::requireSodium();
        $value['private'] = self::secret($value['private_key_base64'] ?? '', 64);
        $value['subject_key'] = self::secret($value['subject_key_base64'] ?? '', 32);
        return $value;
    }

    public function save(array $input, int $expectedRevision, ?array $legacy = null): SettingsSnapshot
    {
        self::requireSodium();
        $snapshot = $this->snapshot();
        if ($snapshot->revision() !== $expectedRevision) { throw new DomainException('AI Manager 설정이 다른 요청에서 변경되었습니다.'); }
        $old = $this->value();
        if ($legacy !== null && $old !== null) { throw new DomainException('이미 서명 키가 있습니다. 기존 키를 덮어쓰지 않습니다.'); }
        $issuer = $input['issuer'] ?? '';
        $client = $input['client_key_id'] ?? '';
        if (!is_string($issuer) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,100}$/D', $issuer) !== 1
            || !is_string($client) || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $client) !== 1) {
            throw new DomainException('AI Manager 서명자 이름과 연결 키 ID를 확인하세요.');
        }
        $map = $input['task_map'] ?? [];
        if (is_array($map)) { $map = array_replace($old['task_map'] ?? [], $map); }
        if (!is_array($map) || count($map) > 512) { throw new DomainException('AI Manager 업무 매핑 형식을 확인하세요.'); }
        foreach ($map as $key => $task) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_.:-]{0,240}$/D', $key) !== 1 || !in_array($task, ['', 'auto', ...AiManagerTaskMap::TASKS], true)) {
                throw new DomainException('AI Manager 업무 매핑을 확인하세요.');
            }
        }
        $private = $old['private_key_base64'] ?? ($legacy['private_key_base64'] ?? base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        $decoded = self::secret($private, 64);
        $derived = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(substr($decoded, 0, 32)));
        if (!hash_equals($derived, $decoded)) { throw new DomainException('Ed25519 서명 키의 공개키·개인키 조합을 확인하세요.'); }
        $value = ['version' => 1, 'enabled' => ($input['enabled'] ?? false) === true, 'origin' => self::origin((string) ($input['origin'] ?? '')),
            'issuer' => $issuer, 'client_key_id' => $client, 'private_key_base64' => $private,
            'subject_key_base64' => $old['subject_key_base64'] ?? base64_encode($legacy !== null ? substr($decoded, 0, 32) : random_bytes(32)), 'task_map' => $map];
        $reference = $this->vault->store($value);
        try { $saved = $this->settings->save('ai_manager', $reference, $expectedRevision); }
        catch (\Throwable $error) { $this->vault->discard($reference); throw $error; }
        if ($snapshot->value() instanceof SecretReference) { $this->vault->discard($snapshot->value()); }
        return $saved;
    }

    public function importLegacy(int $expectedRevision): SettingsSnapshot
    {
        $path = defined('OJAI_BRIDGE_CONFIG') ? (string) constant('OJAI_BRIDGE_CONFIG') : '/etc/oj-ai-manager/bridge.json';
        if (!is_file($path) || is_link($path) || !is_readable($path) || filesize($path) > 32768
            || (DIRECTORY_SEPARATOR !== '\\' && (fileperms($path) & 0077) !== 0)) { throw new DomainException('기존 bridge.json의 경로·소유 권한을 확인하세요.'); }
        try { $value = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new DomainException('기존 서명 설정을 읽지 못했습니다.'); }
        if (!is_array($value) || ($value['version'] ?? null) !== 1) { throw new DomainException('기존 서명 설정의 판을 확인하세요.'); }
        return $this->save($value + ['enabled' => true], $expectedRevision, $value);
    }

    private static function secret(mixed $value, int $length): string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;
        if (!is_string($bytes) || strlen($bytes) !== $length) { throw new DomainException('AI Manager 비밀 키 형식을 확인하세요.'); }
        return $bytes;
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) { throw new DomainException('AI Manager 서명에는 PHP sodium 확장이 필요합니다.'); }
    }

    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) { throw new DomainException('AI Manager 주소는 경로 없는 HTTPS 원점으로 입력하세요.'); }
        return 'https://' . strtolower($parts['host']) . (isset($parts['port']) && $parts['port'] !== 443 ? ':' . $parts['port'] : '');
    }

    private function sameOrigin(AiProviderProfile $profile, string $origin): bool
    {
        try { return self::origin($profile->baseUrl()) === $origin; }
        catch (DomainException) { return false; }
    }

    public static function b64url(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
}
