<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Addon\AddonCorrelationIdFactory;
use CodingPanda\OjPlatform\Kernel\Addon\RealAddonContextGateway;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus, CurrentAccount, CurrentAccountProvider};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Classes\Contract\ClassContextAccess;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\{WordPressGroupRepository, WordPressVisibleGroupLabelsHookHandler};
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

require_once __DIR__ . '/d013-learning-scope.php';

/** Real repository SQL, with read/write counts at the ApplicationDatabase boundary. */
final class VisibleLabelsDatabase implements ApplicationDatabase
{
    public int $reads = 0;
    public int $writes = 0;
    public bool $failReads = false;
    private readonly D013Database $inner;

    public function __construct(public readonly PDO $pdo) { $this->inner = new D013Database($pdo); }
    public function rows(string $sql, array $values = []): array
    {
        ++$this->reads;
        if ($this->failReads) { throw new RuntimeException('조회 실패 fixture'); }
        return $this->inner->rows($sql, $values);
    }
    public function row(string $sql, array $values = []): ?array { return $this->rows($sql, $values)[0] ?? null; }
    public function value(string $sql, array $values = []): mixed { $row = $this->row($sql, $values); return $row === null ? null : array_values($row)[0]; }
    public function insert(string $table, array $data, array $formats = []): int { ++$this->writes; return $this->inner->insert($table, $data, $formats); }
    public function update(string $table, array $data, array $where, array $formats = [], array $whereFormats = []): int { ++$this->writes; return $this->inner->update($table, $data, $where, $formats, $whereFormats); }
    public function delete(string $table, array $where, array $whereFormats = []): int { ++$this->writes; return $this->inner->delete($table, $where, $whereFormats); }
    public function beginTransaction(): void { ++$this->writes; $this->inner->beginTransaction(); }
    public function commit(): void { ++$this->writes; $this->inner->commit(); }
    public function rollBack(): void { ++$this->writes; $this->inner->rollBack(); }
}

final class VisibleLabelsAccounts implements CurrentAccountProvider
{
    public bool $fail = false;
    public CurrentAccount $account;

    public function __construct(private readonly D013Users $users) { $this->select(5); }
    public function select(int $id, AccessStatus $status = AccessStatus::Active, bool $passwordReset = false): void
    {
        $this->account = new CurrentAccount($this->users->findById($id), $id < 1 ? null : new UserProfile($id, null, null, $status, $passwordReset));
    }
    public function current(): CurrentAccount
    {
        if ($this->fail) { throw new RuntimeException('계정 확인 실패 fixture'); }
        return $this->account;
    }
}

/** Reusable by addon consumers: no global WordPress shim is installed here. */
function visibleGroupLabelsFixture(): array
{
    $pdo = d013Pdo();
    $insert = $pdo->prepare('INSERT INTO learning_groups (id,name,slug,description,visibility,owner_user_id,school_id,enabled,deleted_at,join_code_hash) VALUES (?,?,?,?,?,?,?,?,?,?)');
    foreach ([
        [101, 'A 공개 학급', 'public-code-must-not-leak', '내부 설명', 'public', 3, 10, 1, null, 'secret-hash'],
        [102, 'A 코드 학급', 'code-secret', '', 'code', 3, 10, 1, null, 'secret-hash'],
        [103, 'A 가입 비공개', 'member-private', '', 'private', 3, 10, 1, null, null],
        [104, 'A 미가입 비공개', 'nonmember-private', '', 'private', 3, 10, 1, null, null],
        [105, 'B 다른 학교 공개', 'other-school', '', 'public', 9, 20, 1, null, null],
        [106, '내 비공개 그룹', 'own-private', '', 'private', 5, 10, 1, null, null],
        [107, '비활성 그룹', 'disabled', '', 'public', 3, 10, 0, null, null],
        [108, '삭제 그룹', 'deleted', '', 'public', 3, 10, 1, '2026-12-04 09:00:00', null],
        [109, " <b> </b>\t", 'empty-name', '', 'public', 3, 10, 1, null, null],
        [110, str_repeat('긴그룹명', 50), 'long-name', '', 'public', 3, 10, 1, null, null],
        [111, " <b>한빛</b>\t학급\n 이름 ", 'normalized', '', 'public', 3, 10, 1, null, null],
        [112, '신청 대기 비공개', 'pending-private', '', 'private', 3, 10, 1, null, null],
        [113, 'B 비공개', 'other-private', '', 'private', 9, 20, 1, null, null],
        [114, '관리자 소유 비공개', 'admin-private', '', 'private', 4, 20, 1, null, null],
        [115, '교사 운영 비공개', 'manager-private', '', 'private', 9, 10, 1, null, null],
    ] as $row) { $insert->execute($row); }
    $pdo->exec("INSERT INTO group_memberships (group_id,user_id,status) VALUES (103,5,'active'), (112,5,'pending'), (101,6,'removed')");
    $pdo->exec('INSERT INTO group_managers (group_id,user_id) VALUES (115,7)');
    $database = new VisibleLabelsDatabase($pdo);
    $repository = new WordPressGroupRepository($database);
    $users = new D013Users([1=>'operator', 3=>'teacherA', 4=>'adminB', 5=>'studentA', 6=>'studentB', 7=>'managerA', 9=>'teacherB']);
    $schools = new D013Schools([3=>[10], 4=>[20], 5=>[10], 6=>[20], 7=>[10], 9=>[20]], [4=>[20]], [1]);
    $permissions = new D013Authorization([3=>['oj_create_groups'], 7=>['oj_create_groups']], [1]);
    $groups = new GroupService($repository, $permissions, $users, $users, new D013Passwords(), new D013Submissions(), schools: $schools);
    $accounts = new VisibleLabelsAccounts($users);
    $handler = new WordPressVisibleGroupLabelsHookHandler($groups, $accounts, require dirname(__DIR__, 2) . '/config/groups-hooks.php');
    $classes = new class implements ClassContextAccess {
        public function findById(int $classId): ?LearningClass { return null; }
        public function canManage(int $userId, LearningClass $class): bool { return false; }
        public function managedBy(int $userId): array { return []; }
        public function learningBy(int $userId): array { return []; }
        public function activeLearnerUserIds(int $classId): array { return []; }
        public function isActiveParticipant(int $classId, int $userId): bool { return false; }
        public function isActiveLearner(int $classId, int $userId): bool { return false; }
        public function relationOf(int $userId, LearningClass $class): string { return 'none'; }
    };
    $gateway = new RealAddonContextGateway('edu-games', $classes, $groups, $users, new AddonCorrelationIdFactory());

    return compact('pdo', 'database', 'repository', 'users', 'schools', 'permissions', 'groups', 'accounts', 'handler', 'gateway');
}
