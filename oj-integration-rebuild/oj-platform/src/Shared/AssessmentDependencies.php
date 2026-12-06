<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared;

use DomainException;

/** A provider owns its native record, permissions and private files even when nested in a class. */
final class AssessmentDependencies
{
    private array $providers;
    private int $bytes = 0;
    public function __construct()
    {
        $this->providers = apply_filters('oj_assessment_share_providers_v2', []);
    }

    public function export(int $actor, string $kind, string $ref, int $slot, array &$files): array
    {
        $provider = $this->providers[$kind] ?? null;
        if (!is_callable($provider['export'] ?? null)) {
            throw new DomainException('공유할 수 없는 필수 활동이 있습니다. ' . $kind);
        }
        $item = $provider['export']($actor, $ref);
        foreach ($item['files'] as $name => $bytes) {
            $this->bytes += strlen($bytes);
            if ($this->bytes > 33554432 || count($files) >= 2046) { throw new DomainException('연결된 원본이 공유 파일의 크기 제한을 초과합니다.'); }
            $files['items/'.$slot.'/'.$name] = $bytes;
        }
        return ['kind'=>$kind, 'definition'=>$item['definition']];
    }

    public function exportActivity(int $actor, string $workspace, string $ref, int $slot, array &$files): array
    {
        foreach ($this->providers as $kind => $provider) {
            if (($provider['workspace_provider'] ?? null) !== $workspace || !is_callable($provider['from_workspace'] ?? null)
                || !is_callable($provider['to_workspace'] ?? null)) { continue; }
            if (in_array($ref,$provider['static_workspace_refs'] ?? [],true)) {
                return ['kind'=>$kind,'static_ref'=>$ref];
            }
            $source = $provider['from_workspace']($actor, $ref);
            if (is_string($source) && $source !== '') { return $this->export($actor, $kind, $source, $slot, $files); }
        }
        throw new DomainException('연결된 활동의 공유 가능한 원본을 찾을 수 없습니다. ' . $workspace);
    }

    public function restoreActivity(int $actor, array $item, int $slot, array $files): array
    {
        $kind = $item['kind'] ?? '';
        $provider = $this->providers[$kind] ?? [];
        if (!is_string($provider['workspace_provider'] ?? null) || !is_callable($provider['to_workspace'] ?? null)) {
            throw new DomainException('이 사이트에서 연결된 활동의 수업 참조를 만들 수 없습니다.');
        }
        if (isset($item['static_ref'])) {
            if (!in_array($item['static_ref'],$provider['static_workspace_refs'] ?? [],true)
                || !$provider['can_import']($actor)) { throw new DomainException('고정 실습 화면을 연결할 수 없습니다.'); }
            return ['provider'=>$provider['workspace_provider'],'ref'=>$item['static_ref']];
        }
        $result = $this->restore($actor, $kind, $item, $slot, $files);
        $ref = $provider['to_workspace']($actor, $result);
        if (!is_string($ref) || $ref === '') { throw new DomainException('복원한 수업 활동 참조가 없습니다.'); }
        return ['provider'=>$provider['workspace_provider'],'ref'=>$ref];
    }

    public function restore(int $actor, string $kind, array $item, int $slot, array $files): array
    {
        $provider = $this->providers[$kind] ?? null;
        if (($item['kind'] ?? null) !== $kind || !is_callable($provider['can_import'] ?? null)
            || !$provider['can_import']($actor) || !is_callable($provider['import'] ?? null)) {
            throw new DomainException('이 사이트에서 필수 활동을 가져올 수 없습니다. ' . $kind);
        }
        $local = [];
        $prefix = 'items/'.$slot.'/';
        foreach ($files as $name => $bytes) {
            if (str_starts_with($name, $prefix)) { $local[substr($name, strlen($prefix))] = $bytes; }
        }
        return $provider['import']($actor, $item['definition'], $local);
    }

    public static function list(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 500) {
            throw new DomainException('연결된 평가 목록을 확인해 주세요.');
        }
        return $items;
    }
}
