<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ContentSharingRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$fails = static function (callable $action, string $message) use (&$checks): void {
    ++$checks;
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
};

$repo = new class implements ContentSharingRepository {
    public array $shares = [];
    public array $editors = [];
    private function id(string $o, string $t, int $i): string { return "$o|$t|$i"; }
    public function find(string $owner, string $itemType, int $itemId): ?ContentShare { return $this->shares[$this->id($owner, $itemType, $itemId)] ?? null; }
    public function save(ContentShare $share): void { $this->shares[$this->id($share->owner(), $share->itemType(), $share->itemId())] = $share; }
    public function delete(string $owner, string $itemType, int $itemId): void { unset($this->shares[$this->id($owner, $itemType, $itemId)], $this->editors[$this->id($owner, $itemType, $itemId)]); }
    public function editors(string $owner, string $itemType, int $itemId): array { return array_values($this->editors[$this->id($owner, $itemType, $itemId)] ?? []); }
    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void { $this->editors[$this->id($owner, $itemType, $itemId)][$userId] = $userId; }
    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void { unset($this->editors[$this->id($owner, $itemType, $itemId)][$userId]); }
    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array
    {
        $ids = [];
        foreach ($this->shares as $s) {
            if ($s->owner() !== $owner || $s->itemType() !== $itemType) { continue; }
            if ($s->creatorUserId() === $userId || in_array($userId, $this->editors($owner, $itemType, $s->itemId()), true)
                || $s->scope() === 'site' || ($s->scope() === 'school' && in_array($s->schoolKey(), $schoolKeys, true))) { $ids[] = $s->itemId(); }
        }
        rsort($ids);
        return $ids;
    }
    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array
    { return array_values(array_filter($this->shares, static fn ($s) => $s->creatorUserId() === $userId && $s->schoolKey() === $schoolKey)); }
};
// School 5: admin 7, teachers 11, 12, student 30. School 6: teacher 20, student 40.
$scope = new class implements SchoolScope {
    private array $schools = [7 => [5], 11 => [5], 12 => [5], 30 => [5], 20 => [6], 40 => [6]];
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { return $this->schools[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return $userId === 7 ? [5] : []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1 || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return null; }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return (int) $storedSchoolId; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey ?: null; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
};
$sharing = new ContentSharingService($repo, $scope);
$O = 'addon:oj_code_lab';
$T = 'template';

// New material: creator's school, default 학교 내부.
$share = $sharing->register(11, $O, $T, 100);
$check($share->schoolKey() === 5 && $share->scope() === ContentShare::SCHOOL, '새 자료는 만든 사람의 학교, 학교 내부로 시작합니다.');
$check($sharing->register(12, $O, $T, 100)->creatorUserId() === 11, '이미 등록된 자료는 다시 등록해도 바뀌지 않습니다.');
$fails(static fn () => $sharing->register(20, $O, $T, 101, null, 5), '다른 학교에 자료를 만들 수 없습니다.');

// Who sees / edits.
$check($sharing->canView(12, $share) && $sharing->canView(30, $share) && ! $sharing->canView(20, $share), '학교 내부 자료는 같은 학교만 봅니다.');
$check($sharing->canEdit(11, $share) && ! $sharing->canEdit(12, $share) && ! $sharing->canEdit(7, $share), '만든 사람만 고칩니다(학교 관리자도 내용은 못 고칩니다).');
$check($sharing->canView(7, $share), '학교 관리자는 자기 학교 자료를 볼 수 있습니다.');

// Co-editors: creator only, same school only.
$fails(static fn () => $sharing->addEditor(12, $share, 12), '만든 사람만 공동 편집자를 지정합니다.');
$fails(static fn () => $sharing->addEditor(11, $share, 20), '다른 학교 교사는 공동 편집자가 될 수 없습니다.');
$sharing->addEditor(11, $share, 12);
$check($sharing->canEdit(12, $share) && $sharing->editors($share) === [12], '공동 편집자는 고칠 수 있습니다.');
$fails(static fn () => $sharing->setScope(12, $share, 'site'), '공동 편집자는 공개 범위를 바꿀 수 없습니다.');

// Scopes.
$private = $sharing->setScope(11, $share, ContentShare::PRIVATE);
$check(! $sharing->canView(30, $private) && $sharing->canView(12, $private), '나만: 만든 사람과 공동 편집자만 봅니다.');
$site = $sharing->setScope(11, $private, ContentShare::SITE);
$check($sharing->canView(40, $site) && ! $sharing->canEdit(40, $site), '사이트 공개: 다른 학교도 보지만 고치지는 못합니다.');
$fails(static fn () => $sharing->setScope(11, $site, 'everyone'), '정해진 세 공개 범위만 받습니다.');

// Listing.
$sharing->register(20, $O, $T, 200);
$sharing->register(12, $O, $T, 300, ContentShare::PRIVATE);
$check($sharing->visibleItemIds(30, $O, $T) === [100], '학생에게는 사이트 공개와 우리 학교 자료만 보입니다.');
$check($sharing->visibleItemIds(12, $O, $T) === [300, 100], '내 비공개 자료와 공유 자료가 보입니다.');
$check($sharing->visibleItemIds(20, $O, $T) === [200, 100], '다른 학교는 자기 학교와 사이트 공개만 봅니다.');

// Ownership transfer by the school admin.
$fails(static fn () => $sharing->transfer(11, $site, 12), '교사는 소유권을 넘길 수 없습니다.');
$fails(static fn () => $sharing->transfer(7, $site, 20), '다른 학교 교사에게 넘길 수 없습니다.');
$moved = $sharing->transfer(7, $site, 12);
$check($moved->creatorUserId() === 12 && $sharing->editors($moved) === [] && $sharing->canEdit(12, $moved) && ! $sharing->canEdit(11, $moved),
    '소유권을 넘기면 새 사람이 만든 사람이 되고 이전 사람은 고칠 수 없습니다.');
$sharing->register(11, $O, $T, 400);
$sharing->register(11, $O, $T, 401);
$check($sharing->transferAll(7, 5, 11, 12) === 2 && $sharing->find($O, $T, 401)->creatorUserId() === 12, '떠나는 교사의 자료를 한 번에 넘깁니다.');

echo "D-013 공유 자료 검사 통과: {$checks}개 확인\n";
