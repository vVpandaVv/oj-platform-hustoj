<?php

declare(strict_types=1);

// D-013 phase 2: groups (학급) stay inside schools.

use CodingPanda\OjPlatform\Modules\Groups\Application\GroupRepository;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupSaveCommand;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressGroupRepository;

require dirname(__DIR__) . '/Fixtures/d013-learning-scope.php';

/** Only the base repository contract, so the service's PHP fallback paths run. */
final class D013PlainGroups implements GroupRepository
{
    public function __construct(private readonly WordPressGroupRepository $inner)
    {
    }

    public function find(int $groupId): ?LearningGroup { return $this->inner->find($groupId); }
    public function visibleFor(int $userId): array { return $this->inner->visibleFor($userId); }
    public function managedBy(int $userId, bool $all): array { return $this->inner->managedBy($userId, $all); }
    public function memberUserIds(int $groupId, string $status = 'active'): array { return $this->inner->memberUserIds($groupId, $status); }
    public function managerUserIds(int $groupId): array { return $this->inner->managerUserIds($groupId); }
    public function activeGroupIdsForUser(int $userId): array { return $this->inner->activeGroupIdsForUser($userId); }
    public function managedGroupIdsForUser(int $userId): array { return $this->inner->managedGroupIdsForUser($userId); }
    public function activePerformanceGroupIdsForUser(int $userId): array { return $this->inner->activePerformanceGroupIdsForUser($userId); }
    public function isActiveMember(int $groupId, int $userId): bool { return $this->inner->isActiveMember($groupId, $userId); }
    public function membershipStatus(int $groupId, int $userId): ?string { return $this->inner->membershipStatus($groupId, $userId); }
    public function isActiveManager(int $groupId, int $userId): bool { return $this->inner->isActiveManager($groupId, $userId); }
    public function hasActivePerformanceGroup(int $userId): bool { return $this->inner->hasActivePerformanceGroup($userId); }
    public function saveAggregate(int $actorUserId, GroupSaveCommand $command, ?string $joinCodeHash): int { return $this->inner->saveAggregate($actorUserId, $command, $joinCodeHash); }
    public function setMembershipStatus(int $groupId, int $userId, string $status, int $actorUserId): void { $this->inner->setMembershipStatus($groupId, $userId, $status, $actorUserId); }
    public function setManager(int $groupId, int $userId, bool $enabled, int $actorUserId): void { $this->inner->setManager($groupId, $userId, $enabled, $actorUserId); }
    public function setDeleted(int $groupId, bool $deleted, int $actorUserId): void { $this->inner->setDeleted($groupId, $deleted, $actorUserId); }
}

const D013_A = 10;
const D013_B = 20;

// 1 site operator, 2 teacher A with oj_manage_groups, 3 teacher A, 4 school admin of B,
// 5 student A, 6 student B, 7 teacher in A and B, 8 default-school manager, 9 teacher B.
$logins = [1 => 'operator', 2 => 'leadA', 3 => 'teacherA', 4 => 'adminB', 5 => 'studentA', 6 => 'studentB', 7 => 'both', 8 => 'leadDefault', 9 => 'teacherB'];
$schoolMembers = [2 => [D013_A], 3 => [D013_A], 4 => [D013_B], 5 => [D013_A], 6 => [D013_B], 7 => [D013_A, D013_B], 9 => [D013_B]];
$capabilities = [
    2 => ['oj_manage_groups', 'oj_create_groups'],
    3 => ['oj_create_groups'],
    7 => ['oj_create_groups'],
    8 => ['oj_manage_groups', 'oj_create_groups'],
    9 => ['oj_create_groups'],
];

$fixture = static function () use ($logins, $schoolMembers, $capabilities): array {
    $pdo = d013Pdo();
    $insert = $pdo->prepare('INSERT INTO learning_groups (id, name, slug, description, visibility, owner_user_id, school_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ([
        [101, 'A 공개', 'a-public', '', 'public', 3, D013_A],
        [102, 'B 공개', 'b-public', '', 'public', 9, D013_B],
        [103, 'B 비공개', 'b-private', '', 'private', 9, D013_B],
        [104, '기본 코드', 'default-code', '', 'code', 8, null],
    ] as $row) {
        $insert->execute($row);
    }
    $repository = new WordPressGroupRepository(new D013Database($pdo));
    $users = new D013Users($logins);
    $schools = new D013Schools($schoolMembers, [4 => [D013_B]], [1]);

    return [$repository, $users, $schools, new D013Authorization($capabilities, [1])];
};

foreach (['sql' => false, 'fallback' => true] as $mode => $plain) {
    [$repository, $users, $schools, $permissions] = $fixture();
    $service = new GroupService(
        $plain ? new D013PlainGroups($repository) : $repository,
        $permissions,
        $users,
        $users,
        new D013Passwords(),
        new D013Submissions(),
        schools: $schools,
        schoolNames: static fn (): array => [0 => '기본 학교', D013_A => '한빛중', D013_B => '새빛고']
    );
    $label = '[' . $mode . '] ';

    // Public and code groups are open only inside their school.
    d013Check(d013Ids($service->visibleFor(5)) === [101], $label . 'A 학생은 A 학교 공개 그룹만 봐야 합니다.');
    d013Check(d013Ids($service->visibleFor(6)) === [102], $label . 'B 학생은 B 학교 공개 그룹만 봐야 합니다.');
    d013Check(d013Ids($service->visibleFor(99)) === [104], $label . '학교 없는 사용자는 기본 학교 그룹만 봐야 합니다.');
    d013Check(d013Ids($service->homeFor(5, 10, false)) === [101], $label . '홈에도 다른 학교 공개 그룹이 보이면 안 됩니다.');
    $service->findVisible(101, 5);
    d013Fails(static fn () => $service->findVisible(102, 5), '', $label . '다른 학교 공개 그룹 화면은 열 수 없어야 합니다.');
    d013Fails(static fn () => $service->membership(5, 102, 'join', 5), '다른 학교', $label . '다른 학교 그룹에는 참여할 수 없어야 합니다.');
    $service->membership(5, 101, 'join', 5);
    d013Check($repository->membershipStatus(101, 5) === 'pending', $label . '같은 학교 공개 그룹에는 참여 요청할 수 있어야 합니다.');

    // "Global" management means every group of my schools.
    d013Check(d013Ids($service->managedBy(1)) === [101, 102, 103, 104], $label . '사이트 운영자는 모든 학교 그룹을 관리합니다.');
    d013Check(d013Ids($service->managedBy(2)) === [101], $label . 'A 학교 전체 관리자는 A 학교 그룹만 관리합니다.');
    d013Check(d013Ids($service->managedBy(8)) === [104], $label . '기본 학교 관리자는 기본 학교 그룹만 관리합니다.');
    d013Check(d013Ids($service->managedBy(4)) === [102, 103], $label . 'B 학교 관리자는 권한 없이도 B 학교 그룹을 관리합니다.');
    d013Check(d013Ids($service->managedBy(3)) === [101], $label . '교사는 자기 그룹만 관리합니다.');
    d013Check(d013Ids($service->homeFor(4, 10, true)) === [102, 103], $label . '학교 관리자 홈에도 자기 학교 그룹이 보여야 합니다.');
    d013Check($service->managesWholeSchool(4) && $service->managesWholeSchool(2) && ! $service->managesWholeSchool(3), $label . '학교 전체 관리 여부를 알아야 합니다.');
    $groupB = $repository->find(103);
    d013Check(! $service->canManage(2, $groupB) && $service->canManage(4, $groupB) && $service->canArchive(4, $groupB), $label . '다른 학교 그룹은 관리할 수 없어야 합니다.');
    d013Check($service->relationOf(4, $groupB) === 'global_manager' && $service->relationOf(2, $groupB) === 'none', $label . '학교 관리자는 자기 학교에서만 전체 관리자입니다.');
    d013Fails(static fn () => $service->findManaged(103, 2), '', $label . '다른 학교 그룹 관리 화면은 열 수 없어야 합니다.');
    d013Check(! array_key_exists(102, $service->choicesFor(3)) && array_key_exists(101, $service->choicesFor(3)), $label . '그룹 선택지에 다른 학교 그룹이 없어야 합니다.');
    d013Check($service->canViewMemberSubmission(2, 'studentA') && ! $service->canViewMemberSubmission(2, 'studentB') && $service->canViewMemberSubmission(4, 'studentB'), $label . '학교 전체 관리자는 자기 학교 학생 제출만 봅니다.');

    // No managers from another school.
    d013Fails(static fn () => $service->manager(3, 101, 6, true), '다른 학교 사용자는 그룹 운영자로', $label . '다른 학교 사용자를 그룹 운영자로 지정할 수 없어야 합니다.');
    $service->manager(3, 101, 7, true);
    d013Check($repository->isActiveManager(101, 7), $label . '같은 학교 교사는 그룹 운영자가 될 수 있어야 합니다.');
    d013Fails(static fn () => $service->manager(2, 103, 6, true), '권한', $label . '다른 학교 그룹의 운영자를 지정할 수 없어야 합니다.');

    // New groups belong to one of the creator's schools.
    $command = static fn (string $slug, ?int $school): GroupSaveCommand => new GroupSaveCommand(0, '새 그룹', $slug, '', 'private', 'manual', true, null, 'normal', null, $school);
    $home = $service->save(7, $command('both-home', null));
    d013Check($repository->find($home)?->schoolId() === D013_A, $label . '학교를 고르지 않으면 첫 학교에 만들어야 합니다.');
    $chosen = $service->save(7, $command('both-b', D013_B));
    d013Check($repository->find($chosen)?->schoolId() === D013_B, $label . '여러 학교 교사는 고른 학교에 그룹을 만듭니다.');
    d013Fails(static fn () => $service->save(3, $command('a-to-b', D013_B)), '소속 학교', $label . '소속하지 않은 학교에는 그룹을 만들 수 없어야 합니다.');
    d013Fails(static fn () => $service->save(3, $command('a-bad', -1)), '소속 학교', $label . '잘못된 학교 값은 거부해야 합니다.');
    $default = $service->save(8, $command('default-new', null));
    d013Check($repository->find($default)?->schoolId() === null, $label . '기본 학교 그룹은 NULL로 저장합니다.');
    $service->save(7, new GroupSaveCommand($chosen, '이름 변경', 'both-b', '', 'public', 'manual', true, null, 'normal', null, D013_A));
    d013Check($repository->find($chosen)?->schoolId() === D013_B && $repository->find($chosen)?->name() === '이름 변경', $label . '수정해도 학교는 바뀌지 않아야 합니다.');
    d013Check($service->schoolChoicesFor(7) === [D013_A => '한빛중', D013_B => '새빛고'] && $service->schoolChoicesFor(3) === [], $label . '여러 학교 교사에게만 학교 선택지를 보여야 합니다.');

    // Accounts made for a group belong to the group's school.
    $imported = $service->importMember(9, 102, 1, 'newB' . $mode, 'new-b-' . $mode . '@example.test', '새 학생', 'Secret#1234');
    d013Check($imported['created'] && in_array([$imported['user_id'], D013_B, 9, false], $schools->placed, true), $label . '그룹에서 만든 학생 계정은 그룹 학교에 배정해야 합니다.');
    $service->importMember(9, 102, 2, 'studentA', '', '', '');
    d013Check(count($schools->placed) === 1, $label . '기존 계정은 학교를 바꾸지 않아야 합니다.');
}

// A site with only the default school behaves as before.
$pdo = d013Pdo();
$pdo->exec("INSERT INTO learning_groups (id, name, slug, description, visibility, owner_user_id, school_id) VALUES (1, '공개', 'p', '', 'public', 3, NULL), (2, '비공개', 'q', '', 'private', 3, NULL)");
$single = new GroupService(
    new WordPressGroupRepository(new D013Database($pdo)),
    new D013Authorization([2 => ['oj_manage_groups']], [1]),
    new D013Users($logins),
    new D013Users($logins),
    new D013Passwords(),
    new D013Submissions(),
    schools: new D013Schools([], [], [1])
);
d013Check(d013Ids($single->visibleFor(5)) === [1] && d013Ids($single->managedBy(2)) === [1, 2] && d013Ids($single->managedBy(1)) === [1, 2], '학교가 하나인 사이트는 전과 같아야 합니다.');
d013Check($single->schoolChoicesFor(2) === [], '학교가 하나면 학교 선택지를 보이지 않아야 합니다.');

echo "D-013 그룹 학교 범위 검사 통과: {$d013Checks}개 확인\n";
