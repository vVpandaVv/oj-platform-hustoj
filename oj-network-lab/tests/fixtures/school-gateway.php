<?php
declare(strict_types=1);
// In-memory Addon API 1.14 school gateway for addon tests (D-013 phase 6b).
// Requires the platform autoloader. Members/admins are plain arrays set by the test.

use CodingPanda\OjPlatform\AddonApi\V1 as SchoolApi;

if (!class_exists('FakeSchoolGateway', false)) {
    final class FakeSchoolGateway implements SchoolApi\AddonSchoolGatewayV1
    {
        /** @var array<int, list<int>> */ public array $members = [];
        /** @var array<int, list<int>> */ public array $admins = [];
        /** @var list<int> */ public array $operators = [];
        /** @var list<array{actor: int, key: string, label: string, before: mixed, after: mixed, sensitive: bool}> */ public array $siteChanges = [];
        /** @var list<array> */ public array $schoolChanges = [];
        /** @var array<string, array<int, array{0: int, 1: mixed}>> */ public array $defaults = [];
        /** @var array<string, array<int, array<int, array{value: mixed, using: bool, base: int}>>> */ public array $own = [];
        /** @var array<string, array<int, array{school: int, creator: int, scope: string, editors: list<int>}>> */ public array $shared = [];
        /** @var list<string> */ public array $forgotten = [];

        public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [0]; }
        public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
        public function isSchoolAdmin(int $userId, int $schoolKey): bool { return $this->isSiteOperator($userId) || in_array($schoolKey, $this->admins[$userId] ?? [], true); }
        public function isSiteOperator(int $userId): bool { return in_array($userId, $this->operators, true); }
        public function schoolName(int $schoolKey): string { return '학교 ' . $schoolKey; }
        public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && in_array($schoolKey, $this->schoolKeysOf($userId), true); }
        public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void
        {
            if ($before === $after) { return; }
            $this->siteChanges[] = ['actor' => $actorUserId, 'key' => $key, 'label' => $label, 'before' => $sensitive ? null : $before, 'after' => $sensitive ? null : $after, 'sensitive' => $sensitive];
        }
        public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void { $this->schoolChanges[] = [$actorUserId, $schoolKey, $key, $label, $before, $after]; }
        public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): SchoolApi\AddonSchoolDefaultV1
        {
            [$revision, $value] = $this->defaults[$key][$schoolKey] ?? [0, $builtIn];
            return new SchoolApi\AddonSchoolDefaultV1($revision, $value);
        }
        public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): SchoolApi\AddonTeacherDefaultV1
        {
            $school = $this->schoolDefault($key, $schoolKey, $builtIn); $own = $this->own[$key][$schoolKey][$userId] ?? null;
            $changed = [];
            if ($own !== null) {
                $a = is_array($own['value']) ? $own['value'] : ['*' => $own['value']]; $b = is_array($school->value()) ? $school->value() : ['*' => $school->value()];
                foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) { if (($a[$k] ?? null) !== ($b[$k] ?? null)) { $changed[] = (string) $k; } }
            }
            return new SchoolApi\AddonTeacherDefaultV1($school->value(), $school->revision(), $own['value'] ?? null, $own !== null, $own['using'] ?? false, $own['base'] ?? 0, $changed, $own !== null ? '2026-11-25 09:00:00' : '');
        }
        public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int
        {
            if (!$this->isSchoolAdmin($actorUserId, $schoolKey)) { throw $this->denied('학교 관리자만 학교 기본값을 바꿀 수 있습니다.'); }
            $revision = ($this->defaults[$key][$schoolKey][0] ?? 0) + 1; $this->defaults[$key][$schoolKey] = [$revision, $value];
            return $revision;
        }
        public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void
        {
            if (!$this->belongsTo($actorUserId, $schoolKey)) { throw $this->denied('이 학교 소속이 아닙니다.'); }
            $current = $this->own[$key][$schoolKey][$actorUserId] ?? null;
            $base = $current !== null && $current['using'] ? $current['base'] : ($this->defaults[$key][$schoolKey][0] ?? 0);
            $this->own[$key][$schoolKey][$actorUserId] = ['value' => $value, 'using' => true, 'base' => $base];
        }
        public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void { if (isset($this->own[$key][$schoolKey][$actorUserId])) { $this->own[$key][$schoolKey][$actorUserId]['using'] = false; } }
        public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void { if (isset($this->own[$key][$schoolKey][$actorUserId])) { $this->own[$key][$schoolKey][$actorUserId]['using'] = true; } }
        public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array
        {
            if (!$this->isSchoolAdmin($actorUserId, $schoolKey)) { throw $this->denied('학교 관리자만 볼 수 있습니다.'); }
            $rows = [];
            foreach ($this->own[$key][$schoolKey] ?? [] as $user => $own) { if ($own['using']) { $rows[] = ['userId' => $user, 'baseRevision' => $own['base'], 'changedKeys' => [], 'updatedAt' => '']; } }
            return $rows;
        }
        public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string
        {
            if (!$this->belongsTo($userId, $schoolKey)) { return ''; }
            $state = $this->teacherDefault($key, $userId, $schoolKey, $builtIn);
            return '<div class="ojp-fork-banner" role="status" data-fake-banner="' . $key . '">' . ($state->usingOwn() ? '내 버전 사용 중' : '학교 기본값 v' . $state->schoolRevision() . '를 따르는 중') . '</div>';
        }
        public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): SchoolApi\AddonSharedItemV1
        {
            if (!isset($this->shared[$itemType][$itemId])) {
                $school = $schoolKey ?? $this->homeSchoolKey($creatorUserId);
                if (!$this->belongsTo($creatorUserId, $school)) { throw $this->denied('소속 학교가 아닙니다.'); }
                $this->shared[$itemType][$itemId] = ['school' => $school, 'creator' => $creatorUserId, 'scope' => $scope ?? 'school', 'editors' => []];
            }
            return $this->sharedItem($itemType, $itemId);
        }
        public function sharedItem(string $itemType, int $itemId): ?SchoolApi\AddonSharedItemV1
        {
            $row = $this->shared[$itemType][$itemId] ?? null;
            return $row === null ? null : new SchoolApi\AddonSharedItemV1($itemType, $itemId, $row['school'], $row['creator'], $row['scope']);
        }
        public function canViewShared(int $userId, string $itemType, int $itemId): ?bool
        {
            $row = $this->shared[$itemType][$itemId] ?? null;
            if ($row === null) { return null; }
            if ($row['scope'] === 'site') { return true; }
            if ($userId < 1) { return false; }
            if ($row['creator'] === $userId || in_array($userId, $row['editors'], true)) { return true; }
            return $row['scope'] === 'school' && ($this->belongsTo($userId, $row['school']) || $this->isSchoolAdmin($userId, $row['school']));
        }
        public function canEditShared(int $userId, string $itemType, int $itemId): ?bool
        {
            $row = $this->shared[$itemType][$itemId] ?? null;
            if ($row === null) { return null; }
            return $userId > 0 && ($row['creator'] === $userId || in_array($userId, $row['editors'], true));
        }
        public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array
        {
            if ($userId < 1) { return []; }
            $ids = array_values(array_filter(array_keys($this->shared[$itemType] ?? []), fn (int $id): bool => $this->canViewShared($userId, $itemType, $id) === true));
            rsort($ids);
            return array_slice($ids, $offset, $limit);
        }
        public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string
        {
            return isset($this->shared[$itemType][$itemId]) ? '<section data-fake-sharing="' . $itemType . ':' . $itemId . '"></section>' : '';
        }
        public function forgetShared(string $itemType, int $itemId): void { unset($this->shared[$itemType][$itemId]); $this->forgotten[] = $itemType . ':' . $itemId; }
        public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void
        {
            if (!isset($this->shared[$itemType][$itemId])) { throw $this->denied('등록되지 않은 자료입니다.'); }
            $this->shared[$itemType][$itemId]['creator'] = $newCreatorUserId;
        }
        private function denied(string $message): SchoolApi\AddonSchoolExceptionV1
        {
            return new SchoolApi\AddonSchoolExceptionV1(new SchoolApi\AddonApiProblemV1('addon_access_denied', $message, 'test-school', false));
        }
    }
}
