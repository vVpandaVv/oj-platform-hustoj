<?php

declare(strict_types=1);

// D-013 phase 2: classes (수업) stay inside schools.

use CodingPanda\OjPlatform\Modules\Classes\Application\ClassRepository;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassSaveCommand;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassStaffPolicy;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;
use CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassRepository;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupSchoolLookup;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressGroupRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAccessContext;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionCodePolicy;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionProblem;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionProblemProvider;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Selection\ChoiceProvider;
use CodingPanda\OjPlatform\Shared\Selection\GroupMembershipProvider;

require dirname(__DIR__) . '/Fixtures/d013-learning-scope.php';

final class D013Clock implements Clock
{
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-11-25 09:00:00'); }
}

final class D013Problems implements SubmissionProblemProvider
{
    public function findVisible(int $userId, int $problemId, ?ProblemAccessContext $context = null): ?SubmissionProblem { return null; }
    public function findVisibleMany(int $userId, array $problemIds, ?ProblemAccessContext $context = null): array { return []; }
    public function listVisible(string $keyword = '', int $limit = 100): array { return []; }
    public function codePolicy(int $userId, int $problemId, ?ProblemAccessContext $context = null): SubmissionCodePolicy { throw new LogicException(); }
}

/** Stands in for the kernel's group bridge. */
final class D013GroupChoices implements ChoiceProvider, GroupMembershipProvider, GroupSchoolLookup
{
    public function __construct(private readonly GroupService $groups)
    {
    }

    public function isAvailable(): bool { return true; }
    public function choicesFor(int $userId, array $includedIds = []): array { return $this->groups->choicesFor($userId, $includedIds); }
    public function activeGroupIdsForUser(int $userId): array { return $this->groups->activeGroupIdsForUser($userId); }
    public function activeUserIdsForGroups(array $groupIds): array { return $this->groups->activeUserIdsForGroups($groupIds); }
    public function schoolKeyOfGroup(int $groupId): ?int { return $this->groups->schoolKeyOfGroup($groupId); }
}

/** Only the base repository contract, so the service's PHP fallback paths run. */
final class D013PlainClasses implements ClassRepository
{
    public function __construct(private readonly WordPressClassRepository $inner)
    {
    }

    public function find(int $classId): ?LearningClass { return $this->inner->find($classId); }
    public function visibleFor(int $userId): array { return $this->inner->visibleFor($userId); }
    public function invitedFor(int $userId): array { return $this->inner->invitedFor($userId); }
    public function linkedToGroups(array $groupIds): array { return $this->inner->linkedToGroups($groupIds); }
    public function managedBy(int $userId, bool $all): array { return $this->inner->managedBy($userId, $all); }
    public function problems(int $classId): array { return $this->inner->problems($classId); }
    public function hasVisibleProblem(int $classId): bool { return $this->inner->hasVisibleProblem($classId); }
    public function participantUserIds(int $classId, string $status = 'active'): array { return $this->inner->participantUserIds($classId, $status); }
    public function participantApprovedAtMap(int $classId): array { return $this->inner->participantApprovedAtMap($classId); }
    public function instructorUserIds(int $classId): array { return $this->inner->instructorUserIds($classId); }
    public function groupIds(int $classId): array { return $this->inner->groupIds($classId); }
    public function isActiveParticipant(int $classId, int $userId): bool { return $this->inner->isActiveParticipant($classId, $userId); }
    public function enrollmentStatus(int $classId, int $userId): ?string { return $this->inner->enrollmentStatus($classId, $userId); }
    public function isActiveInstructor(int $classId, int $userId): bool { return $this->inner->isActiveInstructor($classId, $userId); }
    public function saveAggregate(int $actorUserId, ClassSaveCommand $command, ?string $passwordHash): int { return $this->inner->saveAggregate($actorUserId, $command, $passwordHash); }
    public function setEnrollmentStatus(int $classId, int $userId, string $status, int $actorUserId): void { $this->inner->setEnrollmentStatus($classId, $userId, $status, $actorUserId); }
    public function transitionEnrollmentStatus(int $classId, int $userId, ?string $expectedStatus, string $status, int $actorUserId): bool
    {
        return $this->inner->transitionEnrollmentStatus($classId, $userId, $expectedStatus, $status, $actorUserId);
    }
    public function setDeleted(int $classId, bool $deleted, int $actorUserId): void { $this->inner->setDeleted($classId, $deleted, $actorUserId); }
}

const D013_A = 10;
const D013_B = 20;

// 1 site operator, 2 teacher A with oj_manage_classes, 3 teacher A, 4 school admin of B,
// 5 student A, 6 student B, 7 teacher in A and B, 8 default-school teacher, 9 teacher B.
$logins = [1 => 'operator', 2 => 'leadA', 3 => 'teacherA', 4 => 'adminB', 5 => 'studentA', 6 => 'studentB', 7 => 'both', 8 => 'teacherDefault', 9 => 'teacherB'];
$schoolMembers = [2 => [D013_A], 3 => [D013_A], 4 => [D013_B], 5 => [D013_A], 6 => [D013_B], 7 => [D013_A, D013_B], 9 => [D013_B]];
$capabilities = [
    2 => ['oj_manage_classes', 'oj_create_classes'],
    3 => ['oj_create_classes', 'oj_create_groups'],
    7 => ['oj_create_classes'],
    8 => ['oj_create_classes'],
    9 => ['oj_create_classes'],
];
$classNames = static fn (): array => [0 => '기본 학교', D013_A => '한빛중', D013_B => '새빛고'];

$build = static function (bool $plain, ?D013Schools $schools = null, ?SubmissionProblemProvider $problemDirectory = null) use ($logins, $schoolMembers, $capabilities, $classNames): array {
    $pdo = d013Pdo();
    $pdo->exec("INSERT INTO learning_groups (id, name, slug, description, visibility, owner_user_id, school_id) VALUES"
        . " (101, 'A 학급', 'a-group', '', 'private', 3, " . D013_A . "),"
        . " (102, 'B 학급', 'b-group', '', 'public', 9, " . D013_B . ')');
    $pdo->exec("INSERT INTO group_memberships (group_id, user_id, status) VALUES (101, 5, 'active')");
    $pdo->exec('INSERT INTO group_managers (group_id, user_id, granted_by_user_id) VALUES (101, 7, 3)');
    $insert = $pdo->prepare('INSERT INTO classes (id, name, slug, description, visibility, owner_user_id, school_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ([
        [201, 'A 공개', 'a-public', '', 'public', 3, D013_A],
        [202, 'B 공개', 'b-public', '', 'public', 9, D013_B],
        [203, 'B 비밀번호', 'b-password', '', 'password', 9, D013_B],
        [204, '기본 공개', 'default-public', '', 'public', 8, null],
        [205, 'A 학급 수업', 'a-group-only', '', 'group_only', 3, D013_A],
    ] as $row) {
        $insert->execute($row);
    }
    $pdo->exec('INSERT INTO class_group_links (class_id, group_id, created_by_user_id) VALUES (205, 101, 3)');
    // A co-instructor from another school saved before schools existed.
    $pdo->exec("INSERT INTO class_instructors (class_id, user_id, status, granted_by_user_id) VALUES (201, 9, 'active', 3)");
    $database = new D013Database($pdo);
    $users = new D013Users($logins);
    $schools ??= new D013Schools($schoolMembers, [4 => [D013_B]], [1]);
    $permissions = new D013Authorization($capabilities, [1]);
    $groups = new GroupService(new WordPressGroupRepository($database), $permissions, $users, $users, new D013Passwords(), new D013Submissions(), schools: $schools);
    $repository = new WordPressClassRepository($database, new D013Clock());
    $classes = $plain ? new D013PlainClasses($repository) : $repository;
    $service = new ClassService(
        $classes,
        new ClassStaffPolicy($classes, $permissions, $schools),
        $users,
        $problemDirectory ?? new D013Problems(),
        new D013Submissions(),
        new D013GroupChoices($groups),
        new D013Clock(),
        null,
        $classNames
    );

    return [$service, $repository, $pdo];
};

$command = static fn (int $id, string $slug, array $instructors, array $groups, ?int $school = null, string $visibility = 'private'): ClassSaveCommand =>
    new ClassSaveCommand($id, '수업 ' . $slug, $slug, '', $visibility, 'private', true, null, null, null, null, $instructors, $groups, [], [], false, $school);

foreach (['sql' => false, 'fallback' => true] as $mode => $plain) {
    [$service, $repository] = $build($plain);
    $label = '[' . $mode . '] ';

    // Public and password classes are open only inside their school.
    d013Check(d013Ids($service->visibleFor(5)) === [201, 205], $label . 'A 학생은 A 학교 공개 수업과 학급 수업만 봐야 합니다.');
    d013Check(d013Ids($service->visibleFor(6)) === [202, 203], $label . 'B 학생은 B 학교 공개·비밀번호 수업만 봐야 합니다.');
    d013Check(d013Ids($service->visibleFor(99)) === [204], $label . '학교 없는 사용자는 기본 학교 공개 수업만 봐야 합니다.');
    d013Check(d013Ids($service->homeFor(5, '2026-11-25 09:00:00', 10, false)) === [201, 205], $label . '홈에도 다른 학교 수업이 보이면 안 됩니다.');
    d013Check(d013Ids($service->visibleFor(9)) === [201, 202, 203], $label . '공동 강사로 남은 수업은 학교가 달라도 보여야 합니다.');
    $service->findVisible(201, 5);
    d013Fails(static fn () => $service->findVisible(202, 5), '', $label . '다른 학교 공개 수업 화면은 열 수 없어야 합니다.');
    d013Fails(static fn () => $service->membership(5, 202, 'request', 5), '다른 학교', $label . '다른 학교 수업에는 참여할 수 없어야 합니다.');
    $service->membership(5, 201, 'request', 5);
    d013Check($repository->enrollmentStatus(201, 5) === 'active', $label . '같은 학교 공개 수업에는 참여할 수 있어야 합니다.');

    // "Global" management means every class of my schools.
    d013Check(d013Ids($service->managedBy(1)) === [201, 202, 203, 204, 205], $label . '사이트 운영자는 모든 수업을 관리합니다.');
    d013Check(d013Ids($service->managedBy(2)) === [201, 205], $label . 'A 학교 전체 관리자는 A 학교 수업만 관리합니다.');
    d013Check(d013Ids($service->managedBy(4)) === [202, 203], $label . 'B 학교 관리자는 권한 없이도 B 학교 수업을 관리합니다.');
    d013Check(d013Ids($service->managedBy(9)) === [201, 202, 203], $label . '교사는 자기 수업과 맡은 수업만 관리합니다.');
    d013Check(d013Ids($service->homeFor(2, '2026-11-25 09:00:00', 10, true)) === [201, 205], $label . '학교 전체 관리자 홈은 자기 학교 수업만 보여야 합니다.');
    $classB = $repository->find(202);
    d013Check(! $service->canManage(2, $classB) && $service->canChangeSettings(4, $classB) && $service->canArchive(4, $classB), $label . '다른 학교 수업은 관리할 수 없어야 합니다.');
    d013Check($service->relationOf(4, $classB) === 'global_manager' && $service->relationOf(2, $classB) === 'none', $label . '학교 관리자는 자기 학교에서만 전체 관리자입니다.');
    d013Check(! $service->canViewSubmission(2, 202) && $service->canViewSubmission(4, 202), $label . '다른 학교 수업 제출은 볼 수 없어야 합니다.');
    d013Check($service->managesWholeSchool(4) && ! $service->managesWholeSchool(3), $label . '학교 전체 관리 여부를 알아야 합니다.');

    // New classes belong to one of the creator's schools; staff and groups come from that school.
    $home = $service->save(7, $command(0, 'both-home', [], []));
    d013Check($repository->find($home)?->schoolId() === D013_A, $label . '학교를 고르지 않으면 첫 학교에 만들어야 합니다.');
    d013Fails(static fn () => $service->save(7, $command(0, 'both-b-bad', [3], [], D013_B)), '다른 학교 사용자는 공동 강사로', $label . '다른 학교 교사는 공동 강사가 될 수 없어야 합니다.');
    d013Fails(static fn () => $service->save(7, $command(0, 'both-b-group', [], [101], D013_B)), '다른 학교의 그룹', $label . '다른 학교 그룹은 연결할 수 없어야 합니다.');
    $classInB = $service->save(7, $command(0, 'both-b', [9], [102], D013_B));
    d013Check($repository->find($classInB)?->schoolId() === D013_B && $repository->groupIds($classInB) === [102], $label . '같은 학교 교사와 그룹은 지정할 수 있어야 합니다.');
    d013Fails(static fn () => $service->save(3, $command(0, 'a-to-b', [], [], D013_B)), '소속 학교', $label . '소속하지 않은 학교에는 수업을 만들 수 없어야 합니다.');
    d013Fails(static fn () => $service->save(3, $command(0, 'a-bad', [], [], -1)), '소속 학교', $label . '잘못된 학교 값은 거부해야 합니다.');
    d013Check($repository->find($service->save(8, $command(0, 'default-new', [], [])))?->schoolId() === null, $label . '기본 학교 수업은 NULL로 저장합니다.');

    // Editing keeps the school and earlier co-instructors, but adds no one from another school.
    $service->save(3, $command(201, 'a-public', [9], [], D013_B, 'public'));
    d013Check($repository->find(201)?->schoolId() === D013_A, $label . '수정해도 학교는 바뀌지 않아야 합니다.');
    d013Fails(static fn () => $service->save(3, $command(201, 'a-public', [9, 6], [], null, 'public')), '공동 강사', $label . '수정할 때도 다른 학교 사용자는 추가할 수 없어야 합니다.');
    d013Check($service->schoolChoicesFor(7) === [D013_A => '한빛중', D013_B => '새빛고'] && $service->schoolChoicesFor(3) === [], $label . '여러 학교 교사에게만 학교 선택지를 보여야 합니다.');
}

// A site with only the default school behaves as before.
[$single, , $singlePdo] = $build(false, new D013Schools([], [], [1]));
$singlePdo->exec('UPDATE classes SET school_id = NULL');
$singlePdo->exec('UPDATE learning_groups SET school_id = NULL');
d013Check(d013Ids($single->visibleFor(5)) === [201, 202, 203, 204, 205], '학교가 하나인 사이트는 모든 공개 수업을 보여야 합니다.');
d013Check(d013Ids($single->managedBy(2)) === [201, 202, 203, 204, 205], '학교가 하나인 사이트의 전체 관리자는 모든 수업을 관리합니다.');
d013Check($single->schoolChoicesFor(7) === [], '학교가 하나면 학교 선택지를 보이지 않아야 합니다.');

echo "D-013 수업 학교 범위 검사 통과: {$d013Checks}개 확인\n";
