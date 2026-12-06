<?php

declare(strict_types=1);

// D-013 phase 2: shared in-memory fakes for the group and class school-scope tests.

use CodingPanda\OjPlatform\Modules\Auth\Contract\AuthorizedPasswordResetter;
use CodingPanda\OjPlatform\Modules\Auth\Contract\LearnerAccountProvisioner;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionQuery;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);

$d013Checks = 0;
function d013Check(bool $condition, string $message): void
{
    global $d013Checks;
    ++$d013Checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function d013Fails(callable $action, string $expected, string $message): void
{
    global $d013Checks;
    ++$d013Checks;
    try {
        $action();
    } catch (DomainException $error) {
        if ($expected !== '' && ! str_contains($error->getMessage(), $expected)) {
            throw new RuntimeException($message . ' (다른 오류: ' . $error->getMessage() . ')');
        }

        return;
    }
    throw new RuntimeException($message);
}

/** @param list<object> $items */
function d013Ids(array $items): array
{
    $ids = array_map(static fn (object $item): int => $item->id(), $items);
    sort($ids);

    return $ids;
}

/** Runs the production SQL against SQLite (placeholders %d/%s become ?). */
final class D013Database implements ApplicationDatabase
{
    public function __construct(public PDO $pdo)
    {
    }

    public function rows(string $sql, array $values = []): array
    {
        if (substr_count($sql, '%d') + substr_count($sql, '%s') !== count($values)) {
            throw new LogicException('SQL 자리표시자와 값의 수가 다릅니다: ' . $sql);
        }
        $statement = $this->pdo->prepare(preg_replace('/%[ds]/', '?', $sql));
        $statement->execute($values);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function row(string $sql, array $values = []): ?array
    {
        return $this->rows($sql, $values)[0] ?? null;
    }

    public function value(string $sql, array $values = []): mixed
    {
        $row = $this->row($sql, $values);

        return $row === null ? null : array_values($row)[0];
    }

    public function insert(string $table, array $data, array $formats = []): int
    {
        $columns = array_keys($data);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute(array_values($data));

        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, array $where, array $formats = [], array $whereFormats = []): int
    {
        $sets = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($data)));
        $conditions = implode(' AND ', array_map(static fn (string $column): string => $column . ' IS ?', array_keys($where)));
        $statement = $this->pdo->prepare('UPDATE ' . $table . ' SET ' . $sets . ' WHERE ' . $conditions);
        $statement->execute(array_merge(array_values($data), array_values($where)));

        return $statement->rowCount();
    }

    public function delete(string $table, array $where, array $whereFormats = []): int
    {
        $conditions = implode(' AND ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($where)));
        $statement = $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $conditions);
        $statement->execute(array_values($where));

        return $statement->rowCount();
    }

    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
}

/** Schools by user: key 0 is the default school. */
final class D013Schools implements SchoolScope
{
    /** @var list<array{int, int, int, bool}> */
    public array $placed = [];

    /**
     * @param array<int, list<int>> $members user => school keys (missing = default school)
     * @param array<int, list<int>> $admins user => administered school keys
     * @param list<int> $operators
     */
    public function __construct(
        public array $members = [],
        public array $admins = [],
        public array $operators = []
    ) {
    }

    public function isSiteOperator(int $userId): bool { return in_array($userId, $this->operators, true); }
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [self::DEFAULT_SCHOOL]; }
    public function adminSchoolKeysOf(int $userId): array { return $this->admins[$userId] ?? []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool
    {
        return $this->isSiteOperator($userId) || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true);
    }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $this->isSiteOperator($userId) ? null : array_values(array_unique(array_merge($this->schoolKeysOf($userId), $this->adminSchoolKeysOf($userId)))); }
    public function shareSchool(int $userId, int $otherUserId): bool
    {
        return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== [];
    }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId === null || $storedSchoolId <= 0 ? self::DEFAULT_SCHOOL : $storedSchoolId; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === self::DEFAULT_SCHOOL ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void
    {
        $this->placed[] = [$userId, $schoolKey, $actorUserId, $asTeacher];
        if ($schoolKey !== self::DEFAULT_SCHOOL) {
            $this->members[$userId] = [$schoolKey];
        }
    }
}

final class D013Authorization implements Authorization
{
    /** @param array<int, list<string>> $capabilities */
    public function __construct(public array $capabilities = [], public array $superAdmins = [])
    {
    }

    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool
    {
        return in_array($userId, $this->superAdmins, true)
            || in_array($capability, $this->capabilities[$userId] ?? [], true);
    }

    public function canAny(int $userId, array $capabilities): bool
    {
        foreach ($capabilities as $capability) {
            if ($this->can($userId, $capability)) {
                return true;
            }
        }

        return false;
    }

    public function isSuperAdmin(int $userId): bool { return in_array($userId, $this->superAdmins, true); }
}

final class D013Users implements WordPressUserGateway, LearnerAccountProvisioner
{
    /** @var array<int, UserIdentity> */
    public array $items = [];

    /** @param array<int, string> $logins */
    public function __construct(array $logins)
    {
        foreach ($logins as $id => $login) {
            $this->items[$id] = new UserIdentity($id, $login, $login . '@example.test', $login);
        }
    }

    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity { return $this->items[$userId] ?? null; }
    public function findByLogin(string $userLogin): ?UserIdentity
    {
        foreach ($this->items as $item) {
            if ($item->userLogin() === $userLogin) {
                return $item;
            }
        }

        return null;
    }
    public function findByEmail(string $email): ?UserIdentity { return null; }
    public function verifyCredentials(string $userLogin, string $password): ?UserIdentity { return null; }
    public function establishSession(int $userId, bool $remember): void {}
    public function createUser(string $userLogin, string $email, string $password, string $displayName, string $role): UserIdentity
    {
        $identity = new UserIdentity(max(array_keys($this->items)) + 1, $userLogin, $email, $displayName, [$role]);

        return $this->items[$identity->userId()] = $identity;
    }
    public function updateUser(int $userId, string $email, string $displayName): UserIdentity { return $this->items[$userId]; }
    public function setRoles(int $userId, array $roles): void {}
    public function setPassword(int $userId, string $password): void {}
    public function invalidateSessions(int $userId): void {}
    public function requestPasswordReset(string $userLogin): void {}
    public function resetPasswordWithKey(string $userLogin, string $resetKey, string $newPassword): void {}
    public function deleteUser(int $userId): void { unset($this->items[$userId]); }
    public function findMany(array $userIds): array
    {
        return array_values(array_filter(array_map(fn (int $id): ?UserIdentity => $this->items[$id] ?? null, $userIds)));
    }
    public function provisionLearner(string $userLogin, string $email, string $password, string $displayName): UserIdentity
    {
        return $this->createUser($userLogin, $email, $password, $displayName, 'subscriber');
    }
}

final class D013Passwords implements AuthorizedPasswordResetter
{
    public function resetAuthorized(int $actorUserId, array $targetUserIds, string $scope = 'authorized', ?string $customPassword = null, bool $confirmWeakPassword = false): array
    {
        return [];
    }
}

final class D013Submissions implements SubmissionProjectionProvider
{
    public function byIds(int $actorUserId, string $actorUserLogin, array $submissionIds): array { return []; }
    public function search(int $actorUserId, string $actorUserLogin, SubmissionProjectionQuery $query): array { return []; }
    public function report(SubmissionProjectionQuery $query): array { return []; }
    public function searchAll(int $actorUserId, string $actorUserLogin, SubmissionProjectionQuery $query): array { return []; }
    public function reportAll(SubmissionProjectionQuery $query): array { return []; }
}

/** Platform tables used by the group and class repositories, as SQLite. */
function d013Pdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE learning_groups(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT, description TEXT,'
        . " visibility TEXT, approval_mode TEXT DEFAULT 'manual', enabled INTEGER DEFAULT 1, blockly_profile_key TEXT,"
        . " evaluation_mode TEXT DEFAULT 'normal', evaluation_mode_changed_by_user_id INTEGER, evaluation_mode_changed_at TEXT,"
        . ' join_code_hash TEXT, owner_user_id INTEGER, school_id INTEGER, created_at TEXT, updated_at TEXT,'
        . ' deleted_at TEXT, deleted_by_user_id INTEGER)');
    $pdo->exec('CREATE TABLE group_managers(id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER,'
        . ' granted_by_user_id INTEGER, granted_at TEXT, revoked_at TEXT)');
    $pdo->exec('CREATE TABLE group_memberships(id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER,'
        . ' status TEXT, requested_at TEXT, approved_at TEXT, approved_by_user_id INTEGER, rejected_at TEXT,'
        . ' rejected_by_user_id INTEGER, left_at TEXT, removed_at TEXT, removed_by_user_id INTEGER)');
    $pdo->exec('CREATE TABLE classes(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT, description TEXT,'
        . " visibility TEXT, approval_required INTEGER DEFAULT 0, progress_visibility TEXT DEFAULT 'private',"
        . ' enabled INTEGER DEFAULT 1, starts_at TEXT, ends_at TEXT, password_hash TEXT, blockly_profile_key TEXT,'
        . ' owner_user_id INTEGER, school_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT, deleted_by_user_id INTEGER)');
    $pdo->exec("CREATE TABLE class_instructors(id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, user_id INTEGER,"
        . " role TEXT DEFAULT 'co_instructor', status TEXT DEFAULT 'active', granted_by_user_id INTEGER, granted_at TEXT,"
        . ' revoked_at TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE class_enrollments(id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, user_id INTEGER,'
        . ' status TEXT, requested_at TEXT, invited_at TEXT, invited_by_user_id INTEGER, approved_at TEXT,'
        . ' approved_by_user_id INTEGER, rejected_at TEXT, rejected_by_user_id INTEGER, left_at TEXT, removed_at TEXT,'
        . ' removed_by_user_id INTEGER, reactivated_at TEXT, reactivated_by_user_id INTEGER)');
    $pdo->exec('CREATE TABLE class_group_links(id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, group_id INTEGER,'
        . ' created_by_user_id INTEGER, created_at TEXT)');
    $pdo->exec('CREATE TABLE class_problem_links(id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, problem_id INTEGER,'
        . ' sort_order INTEGER DEFAULT 0, is_visible INTEGER DEFAULT 1, available_from TEXT, available_until TEXT,'
        . ' created_by_user_id INTEGER, created_at TEXT, updated_at TEXT)');

    return $pdo;
}
