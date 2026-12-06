<?php
declare(strict_types=1);

// D-013 phase 6b: in-memory AddonSchoolGatewayV1 for addon tests. Loads the
// platform's public V1 API classes from the sibling oj-platform checkout.

use CodingPanda\OjPlatform\AddonApi\V1 as Api;

if (! function_exists('edu_games_school_api_autoload')) {
    function edu_games_school_api_autoload(string $platform): void {
        spl_autoload_register(static function (string $class) use ($platform): void {
            $prefix = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
            if (str_starts_with($class, $prefix)) {
                $file = $platform . '/src/AddonApi/V1/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
    }
}

edu_games_school_api_autoload($GLOBALS['edu_games_platform'] ?? dirname(__DIR__, 3) . '/oj-integration-rebuild/oj-platform');

/**
 * School 5: admin 7, teachers 11 and 12, student 30. Teacher 13 belongs to
 * schools 5 and 6. School 6: teacher 20, student 40.
 */
class Edu_Games_Fake_School_Gateway implements Api\AddonSchoolGatewayV1 {
    public array $members = array(7 => array(5), 11 => array(5), 12 => array(5), 13 => array(5, 6), 30 => array(5), 20 => array(6), 40 => array(6));
    public array $admins = array(7 => array(5));
    public array $defaults = array();
    public array $variants = array();
    public array $siteChanges = array();

    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? array(0); }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->admins[$userId] ?? array(), true); }
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolName(int $schoolKey): string { return array(5 => '한빛중', 6 => '새솔고')[$schoolKey] ?? ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void {
        if ($sensitive || $before !== $after) {
            $this->siteChanges[] = compact('actorUserId', 'key', 'label', 'before', 'after', 'sensitive');
        }
    }
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void {}
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): Api\AddonSchoolDefaultV1 {
        $row = $this->defaults["$key|$schoolKey"] ?? null;
        return new Api\AddonSchoolDefaultV1($row['revision'] ?? 0, $row === null ? $builtIn : $row['value']);
    }
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): Api\AddonTeacherDefaultV1 {
        $school = $this->schoolDefault($key, $schoolKey, $builtIn);
        $own = $this->variants["$key|$schoolKey|$userId"] ?? null;
        return new Api\AddonTeacherDefaultV1($school->value(), $school->revision(), $own['value'] ?? null, $own !== null, (bool) ($own['active'] ?? false), $own['base'] ?? 0, array());
    }
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int {
        if (! $this->isSchoolAdmin($actorUserId, $schoolKey)) {
            throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1('addon_access_denied', '학교 관리자만 학교 기본값을 바꿀 수 있습니다.', 'edu-games-test', false));
        }
        $revision = ($this->defaults["$key|$schoolKey"]['revision'] ?? 0) + 1;
        $this->defaults["$key|$schoolKey"] = array('revision' => $revision, 'value' => $value);
        return $revision;
    }
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void {
        if (! $this->belongsTo($actorUserId, $schoolKey)) {
            throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1('addon_access_denied', '이 학교 소속이 아닙니다.', 'edu-games-test', false));
        }
        $this->variants["$key|$schoolKey|$actorUserId"] = array('value' => $value, 'active' => true, 'base' => $this->defaults["$key|$schoolKey"]['revision'] ?? 0);
    }
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void { $this->variants["$key|$schoolKey|$actorUserId"]['active'] = false; }
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void { $this->variants["$key|$schoolKey|$actorUserId"]['active'] = true; }
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array { return array(); }
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string {
        return $this->belongsTo($userId, $schoolKey) ? '<div class="ojp-fork-banner" data-test-return="' . $returnPath . '"></div>' : '';
    }
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): Api\AddonSharedItemV1 { throw new LogicException('unused'); }
    public function sharedItem(string $itemType, int $itemId): ?Api\AddonSharedItemV1 { return null; }
    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return array(); }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string { return ''; }
    public function forgetShared(string $itemType, int $itemId): void {}
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
}

/** Same school, plus the optional learner-teacher extra (student 30: teachers 11 and 12; 20 is in another school). */
class Edu_Games_Fake_School_Gateway_With_Teachers extends Edu_Games_Fake_School_Gateway implements Api\AddonLearnerTeachersV1 {
    public array $teachersOf = array(30 => array(11, 12, 20));
    public function learnerTeacherIds(int $learnerUserId): array { return $this->teachersOf[$learnerUserId] ?? array(); }
}
