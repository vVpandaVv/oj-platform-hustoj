<?php

declare(strict_types=1);

// D-013 phase 5: problem school + sharing scope, judge defunct handling,
// creator-only editing of problem books and quiz bank questions.

use CodingPanda\OjPlatform\Kernel\Integration\Learning\PlatformMaterialSharing;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ContentSharingRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Modules\Problems\Application\PlatformContentShares;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAccessPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAssignmentService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemBookService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemContextAccessRegistry;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBankService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizKeyFactory;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ScopedProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAiAvailability;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAssignmentRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemBookRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemListGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemMetadataRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemShareRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizBankRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\CollaboratorRole;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\PersonalProblemBookItem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemAssignment;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBook;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBookVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemMetadata;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemSearch;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemStatistics;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizBankQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Judge\MysqliProblemGateway;

require_once dirname(__DIR__) . '/Fixtures/d013-learning-scope.php';

// People. School 5: admin 7, teachers 11 and 12, student 30. School 6: teacher 20,
// student 40. Default school: teacher 50. Site operator 1.
$schools = new D013Schools(
    [7 => [5], 11 => [5], 12 => [5], 30 => [5], 20 => [6], 40 => [6]],
    [7 => [5]],
    [1]
);
$teacherCaps = ['oj_create_problems', 'oj_edit_problems', 'oj_manage_problems', 'oj_view_hidden_problems', 'oj_manage_problem_books', 'oj_manage_quizzes'];
$permissions = new D013Authorization([
    11 => ['oj_create_problems', 'oj_manage_problem_books', 'oj_manage_quizzes'],
    12 => $teacherCaps,
    20 => $teacherCaps,
    50 => $teacherCaps,
]);

final class D013ProblemAssignments implements ProblemAssignmentRepository
{
    /** @var array<int, int> */
    public array $owners = [];
    /** @var array<int, array<int, CollaboratorRole>> */
    public array $collaborators = [];

    public function find(ProblemId $problemId): ProblemAssignment
    {
        return new ProblemAssignment($problemId, $this->owners[$problemId->value()] ?? null, $this->collaborators[$problemId->value()] ?? []);
    }
    public function assignOwner(ProblemId $problemId, int $ownerUserId, int $actorUserId): void { $this->owners[$problemId->value()] = $ownerUserId; }
    public function grant(ProblemId $problemId, int $userId, CollaboratorRole $role, int $actorUserId): void { $this->collaborators[$problemId->value()][$userId] = $role; }
    public function revoke(ProblemId $problemId, int $userId): void { unset($this->collaborators[$problemId->value()][$userId]); }
    public function problemIdsForUser(int $userId): array
    {
        $ids = array_keys(array_filter($this->owners, static fn (int $owner): bool => $owner === $userId));
        foreach ($this->collaborators as $problemId => $roles) {
            if (isset($roles[$userId])) {
                $ids[] = $problemId;
            }
        }
        sort($ids);

        return array_values(array_unique($ids));
    }
}

final class D013ProblemShares implements ProblemShareRepository
{
    /** @var array<int, ProblemShare> */
    public array $rows = [];

    public function __construct(private readonly D013ProblemAssignments $assignments)
    {
    }

    public function find(ProblemId $problemId): ProblemShare { return $this->rows[$problemId->value()] ?? ProblemShare::legacy($problemId); }
    public function findMany(array $problemIds): array
    {
        $found = [];
        foreach ($problemIds as $id) {
            $found[$id] = $this->find(new ProblemId($id));
        }

        return $found;
    }
    public function save(ProblemId $problemId, ?int $storedSchoolId, string $scope, bool $published, int $actorUserId): void
    {
        $this->rows[$problemId->value()] = new ProblemShare($problemId, $storedSchoolId, $scope, $published);
    }
    public function setPublished(ProblemId $problemId, bool $published): void
    {
        $row = $this->find($problemId);
        if ($row->isScoped()) {
            $this->rows[$problemId->value()] = new ProblemShare($problemId, $row->storedSchoolId(), $row->scope(ProblemVisibility::Archived), $published);
        }
    }
    public function publishedHiddenIds(): array
    {
        return array_values(array_keys(array_filter(
            $this->rows,
            static fn (ProblemShare $row): bool => $row->isScoped()
                && $row->visibility(ProblemVisibility::Archived) === ProblemVisibility::Published
                && $row->scope(ProblemVisibility::Archived) !== ProblemShare::SITE
        )));
    }
    public function visiblePublishedHiddenIds(int $userId, array $memberSchoolKeys, array $managedSchoolKeys): array
    {
        $own = $this->assignments->problemIdsForUser($userId);

        return array_values(array_filter($this->publishedHiddenIds(), function (int $id) use ($userId, $own, $memberSchoolKeys, $managedSchoolKeys): bool {
            $row = $this->rows[$id];
            $school = (int) $row->storedSchoolId();

            return in_array($id, $own, true)
                || ($row->scope(ProblemVisibility::Archived) === ProblemShare::SCHOOL && in_array($school, $memberSchoolKeys, true))
                || in_array($school, $managedSchoolKeys, true);
        }));
    }
    public function idsOutsideSchools(array $schoolKeys): array
    {
        return array_values(array_keys(array_filter($this->rows, static fn (ProblemShare $row): bool => ! in_array((int) $row->storedSchoolId(), $schoolKeys, true))));
    }
    public function idsInSchools(array $schoolKeys): array
    {
        return array_values(array_keys(array_filter($this->rows, static fn (ProblemShare $row): bool => in_array((int) $row->storedSchoolId(), $schoolKeys, true))));
    }
}

/** The judge DB: only knows defunct. */
final class D013JudgeProblems implements ProblemGateway, ProblemListGateway
{
    /** @var array<int, JudgeProblem> */
    public array $items = [];
    /** @var list<string> */
    public array $writes = [];
    public ?ProblemSearch $lastSearch = null;

    public function add(int $id, ProblemVisibility $visibility): void
    {
        $this->items[$id] = d013Problem($id, $visibility);
    }
    public function search(ProblemSearch $search): array
    {
        $this->lastSearch = $search;
        $hidden = $search->publishedHiddenIds() ?? [];

        return array_values(array_filter($this->items, static function (JudgeProblem $problem) use ($search, $hidden): bool {
            $id = $problem->id()->value();
            if ($search->problemIds() !== null && ! in_array($id, $search->problemIds(), true)) {
                return false;
            }
            if (in_array($id, $search->excludedProblemIds(), true)) {
                return false;
            }

            return match ($search->visibility()) {
                null => true,
                ProblemVisibility::Published => $problem->visibility() === ProblemVisibility::Published || in_array($id, $hidden, true),
                ProblemVisibility::Archived => $problem->visibility() === ProblemVisibility::Archived && ! in_array($id, $hidden, true),
            };
        }));
    }
    public function searchList(ProblemSearch $search): array { return $this->search($search); }
    public function count(ProblemSearch $search): int { return count($this->search($search)); }
    public function find(ProblemId $problemId): ?JudgeProblem { return $this->items[$problemId->value()] ?? null; }
    public function findMany(array $problemIds): array
    {
        return array_values(array_filter(array_map(fn (ProblemId $id): ?JudgeProblem => $this->find($id), $problemIds)));
    }
    public function nextId(): ProblemId { return new ProblemId(max(array_keys($this->items)) + 1); }
    public function createNext(ProblemDraft $draft): ProblemId
    {
        $id = $this->nextId();
        $this->create($id, $draft);

        return $id;
    }
    public function create(ProblemId $problemId, ProblemDraft $draft): void { $this->items[$problemId->value()] = d013Problem($problemId->value(), $draft->visibility()); }
    public function update(ProblemId $problemId, ProblemDraft $draft): void
    {
        $this->writes[] = 'update:' . $problemId->value() . ':' . $draft->visibility()->judgeDefunct();
        $this->items[$problemId->value()] = d013Problem($problemId->value(), $draft->visibility());
    }
    public function archive(ProblemId $problemId, bool $archived): void
    {
        $this->writes[] = 'defunct:' . $problemId->value() . ':' . ($archived ? 'Y' : 'N');
        $this->items[$problemId->value()] = d013Problem($problemId->value(), $archived ? ProblemVisibility::Archived : ProblemVisibility::Published);
    }
    public function statistics(ProblemId $problemId): ProblemStatistics { return new ProblemStatistics($problemId, 0, 0, []); }
    public function ranking(ProblemId $problemId, int $limit = 100): array { return []; }
    public function availableColumns(): array { return []; }
}

final class D013NoMetadata implements ProblemMetadataRepository
{
    public function find(ProblemId $problemId): ?ProblemMetadata { return null; }
    public function findMany(array $problemIds): array { return []; }
    public function save(ProblemMetadata $metadata): void {}
    public function move(ProblemId $from, ProblemId $to): void {}
}

function d013Problem(int $id, ProblemVisibility $visibility): JudgeProblem
{
    return new JudgeProblem(new ProblemId($id), '문제 ' . $id, '', '', '', '', '', '', '', 1, 128, false, $visibility, 0, 0, '', '', '', '', null);
}

function d013Draft(ProblemVisibility $visibility): ProblemDraft
{
    return new ProblemDraft('문제', '설명', '입력', '출력', '1', '1', '', '', 1, 128, false, $visibility, '', '', '', '', null);
}

$assignments = new D013ProblemAssignments();
$shares = new D013ProblemShares($assignments);
$judge = new D013JudgeProblems();
$ai = new class implements ProblemAiAvailability {
    public function isAvailable(string $taskType): bool { return false; }
};
$access = new ProblemAccessPolicy($permissions, $assignments, $ai, new ProblemContextAccessRegistry(), $schools, $shares);
$gateway = new ScopedProblemGateway($judge, $shares);

// 1000 legacy published, 1001 legacy hidden (owner 50), 1002 school 5 학교 내부 published (owner 11),
// 1003 school 5 나만 published (owner 11), 1004 school 5 사이트 공개 published (owner 11).
$judge->add(1000, ProblemVisibility::Published);
$judge->add(1001, ProblemVisibility::Archived);
$assignments->owners[1001] = 50;
foreach ([1002 => ProblemShare::SCHOOL, 1003 => ProblemShare::PRIVATE, 1004 => ProblemShare::SITE] as $id => $scope) {
    $judge->add($id, ProblemVisibility::Archived);
    $assignments->owners[$id] = 11;
    $gateway->applyScope(new ProblemId($id), 5, $scope, 11, true);
}
d013Check($judge->items[1002]->visibility() === ProblemVisibility::Archived && $judge->items[1003]->visibility() === ProblemVisibility::Archived,
    '학교 내부·나만 문제는 채점 DB에 숨김(defunct=Y)으로 저장해야 합니다.');
d013Check($judge->items[1004]->visibility() === ProblemVisibility::Published, '사이트 공개 문제만 채점 DB에서 공개(defunct=N)입니다.');
d013Check($gateway->find(new ProblemId(1002))->visibility() === ProblemVisibility::Published
    && $gateway->find(new ProblemId(1001))->visibility() === ProblemVisibility::Archived,
    '플랫폼은 실제 게시 상태를 보여 주고, 옛 문제는 채점 DB 상태를 그대로 씁니다.');

$view = static fn (int $user, int $id): bool => $access->canView($user, new ProblemId($id), $gateway->find(new ProblemId($id))->visibility());
// Legacy problems behave as before.
d013Check($view(40, 1000) && $view(30, 1000), '옛 공개 문제는 모든 학교에 사이트 공개로 보입니다.');
d013Check($view(50, 1001) && ! $view(30, 1001) && $view(1, 1001), '옛 숨김 문제는 나만(소유자)과 관리 권한자만 봅니다.');
d013Check(! $view(20, 1001), '숨김 문제 열람 권한도 자기 학교 문제에만 적용됩니다.');
// 학교 내부.
d013Check($view(30, 1002) && ! $view(40, 1002), '학교 내부 문제는 같은 학교만 봅니다.');
d013Check(! $view(20, 1002) && $view(12, 1002) && $view(7, 1002), '다른 학교 관리 권한은 닿지 않고, 같은 학교 관리자와 학교 관리자는 봅니다.');
// 나만.
d013Check(! $view(30, 1003) && $view(11, 1003) && $view(12, 1003), '나만 문제는 학생에게 보이지 않습니다.');
d013Check($view(40, 1004), '사이트 공개 문제는 다른 학교도 봅니다.');

// Edit rules.
$id1002 = new ProblemId(1002);
d013Check($access->canEdit(11, $id1002) && $access->canEdit(12, $id1002) && ! $access->canEdit(20, $id1002),
    '전체 문제 수정 권한은 자기 학교 문제에만 적용됩니다.');
d013Check(! $access->canEdit(7, $id1002) && $access->canTransferOwnership(7, $id1002) && ! $access->canTransferOwnership(20, $id1002),
    '학교 관리자는 문제를 고치지 않고 소유권만 넘깁니다.');
d013Check($access->canEdit(50, new ProblemId(1000)) && ! $access->canEdit(20, new ProblemId(1000)),
    '옛 문제는 기본 학교 문제로서 기본 학교의 관리 권한으로 고칩니다.');
d013Check(! $access->canArchive(20, $id1002) && ! $access->canManageAssignments(20, $id1002) && $access->canManageAssignments(12, $id1002),
    '보관·담당자 관리도 학교 안으로 좁힙니다.');
d013Check($access->canChangeScope(11, $id1002) && ! $access->canChangeScope(12, $id1002), '공개 범위는 소유자만 바꿉니다.');

// List visibility.
d013Check($access->visibleHiddenPublishedIds(30) === [1002] && $access->visibleHiddenPublishedIds(40) === [],
    '목록에는 우리 학교의 학교 내부 문제만 더해집니다.');
d013Check($access->visibleHiddenPublishedIds(12) === [1002, 1003] && $access->visibleHiddenPublishedIds(1) === [1002, 1003],
    '학교 관리 권한자와 사이트 운영자는 학교의 숨김 게시 문제를 모두 봅니다.');
d013Check($access->managedScope(12) === [[1002, 1003, 1004], []], '학교 관리자는 자기 학교 문제만 관리 목록에 봅니다.');
d013Check($access->managedScope(50) === [null, [1002, 1003, 1004]], '기본 학교 관리자는 다른 학교 문제를 뺀 전체를 봅니다.');
d013Check($access->managedScope(11) === [[1002, 1003, 1004], []], '전체 관리 권한이 없으면 내 문제만 봅니다.');

$catalog = new ProblemCatalogService($gateway, new D013NoMetadata(), $assignments, $access, $permissions);
$ids = static fn (array $problems): array => array_map(static fn (JudgeProblem $problem): int => $problem->id()->value(), $problems);
d013Check($ids($catalog->publicPage('', 50, 0, null, 30)) === [1000, 1002, 1004], '학생 문제 목록: 사이트 공개 + 우리 학교 학교 내부.');
d013Check($ids($catalog->publicPage('', 50, 0, null, 40)) === [1000, 1004] && $catalog->publicCount('', null, 40) === 2, '다른 학교 학생에게는 사이트 공개만 보입니다.');
d013Check($ids($catalog->publicPage('', 50, 0)) === [1000, 1004], '로그인하지 않은 목록은 사이트 공개만 보입니다.');
d013Check($ids($catalog->managedPage(12, '', ProblemVisibility::Published, 50, 0)) === [1002, 1003, 1004],
    '관리 목록의 공개 상태 필터는 플랫폼 게시 상태를 따릅니다.');
d013Check($ids($catalog->managedPage(50, '', ProblemVisibility::Archived, 50, 0)) === [1001], '보관 필터에 숨김 게시 문제가 섞이지 않습니다.');
d013Check(array_keys($catalog->findVisibleMany(40, [new ProblemId(1002), new ProblemId(1004)])) === [1004], '여러 문제 확인도 같은 규칙입니다.');

// Judge defunct follows publish state and scope through one gateway.
$judge->writes = [];
$gateway->archive($id1002, true);
$gateway->archive($id1002, false);
$gateway->archive(new ProblemId(1004), true);
$gateway->archive(new ProblemId(1004), false);
$gateway->archive(new ProblemId(1000), true);
$gateway->archive(new ProblemId(1000), false);
d013Check($judge->writes === ['defunct:1002:Y', 'defunct:1002:Y', 'defunct:1004:Y', 'defunct:1004:N', 'defunct:1000:Y', 'defunct:1000:N'],
    '게시해도 학교 내부 문제는 채점 DB에서 숨김을 유지하고, 사이트 공개·옛 문제만 공개로 씁니다.');
d013Check($gateway->find($id1002)->visibility() === ProblemVisibility::Published && $shares->find(new ProblemId(1000))->isScoped() === false,
    '게시 상태는 플랫폼에 남고 옛 문제는 지연 이전 전까지 그대로 둡니다.');
$judge->writes = [];
$gateway->update(new ProblemId(1003), d013Draft(ProblemVisibility::Published));
$gateway->update(new ProblemId(1004), d013Draft(ProblemVisibility::Archived));
d013Check($judge->writes === ['update:1003:Y', 'update:1004:Y'] && $gateway->find(new ProblemId(1003))->visibility() === ProblemVisibility::Published,
    '문제 원문 저장도 공개 범위에 맞춰 defunct를 씁니다.');
$judge->writes = [];
$gateway->applyScope($id1002, 5, ProblemShare::SITE, 11);
$gateway->applyScope($id1002, 5, ProblemShare::SCHOOL, 11);
d013Check($judge->writes === ['defunct:1002:N', 'defunct:1002:Y'], '공개 범위를 바꾸면 채점 DB 공개 여부도 바뀝니다.');
d013Fails(static fn () => $gateway->applyScope($id1002, 5, 'everyone', 11), '공개 범위', '세 공개 범위만 받습니다.');
$judge->lastSearch = null;
$gateway->search(new ProblemSearch('', ProblemVisibility::Published));
d013Check($judge->lastSearch?->publishedHiddenIds() === [1002, 1003], '관리 검색은 숨김 게시 문제를 채점 DB 검색에 넘깁니다.');

// SQL built by the judge gateway.
$mysqli = (new ReflectionClass(MysqliProblemGateway::class))->newInstanceWithoutConstructor();
$where = (new ReflectionMethod(MysqliProblemGateway::class, 'where'));
[$published] = $where->invoke($mysqli, (new ProblemSearch('', ProblemVisibility::Published))->withPublishedHiddenIds([1002, 1003]));
[$archived] = $where->invoke($mysqli, (new ProblemSearch('', ProblemVisibility::Archived))->withPublishedHiddenIds([1002]));
[$excluded, , $values] = $where->invoke($mysqli, new ProblemSearch('', null, 50, 0, null, null, null, null, [7, 8]));
d013Check(str_contains($published, '(`defunct` = ? OR `problem_id` IN (?, ?))') && str_contains($archived, '(`defunct` = ? AND NOT `problem_id` IN (?))'),
    '채점 DB 검색은 숨김 게시 문제를 SQL 조건으로 처리합니다.');
d013Check(str_contains($excluded, '`problem_id` NOT IN (?, ?)') && $values === [7, 8], '다른 학교 문제는 SQL에서 뺍니다.');
[$plain] = $where->invoke($mysqli, new ProblemSearch('', ProblemVisibility::Published));
d013Check($plain === ' WHERE `defunct` = ?', '학교 문제가 없으면 예전과 같은 SQL입니다.');

// Collaborators and ownership transfer.
$users = new D013Users([7 => 'admin7', 11 => 't11', 12 => 't12', 20 => 't20', 50 => 't50']);
$assignmentService = new ProblemAssignmentService($gateway, $assignments, $access, $users);
d013Fails(static fn () => $assignmentService->grant(11, $id1002, 't20', CollaboratorRole::Editor), '문제가 속한 학교', '다른 학교 교사는 공동 담당자가 될 수 없습니다.');
$assignmentService->grant(11, $id1002, 't12', CollaboratorRole::Editor);
d013Check($access->canEdit(12, $id1002), '같은 학교 공동 담당자를 지정합니다.');
d013Check($assignmentService->view(7, $id1002)['can_transfer'] === true, '학교 관리자는 담당자 화면에서 소유권 이전을 봅니다.');
d013Fails(static fn () => $assignmentService->assignOwner(7, $id1002, 't20', true), '문제가 속한 학교', '다른 학교 교사에게 넘길 수 없습니다.');
d013Fails(static fn () => $assignmentService->assignOwner(20, $id1002, 't20', true), '권한', '다른 학교 교사는 소유권을 넘길 수 없습니다.');
d013Fails(static fn () => $assignmentService->grant(7, $id1002, 't12', CollaboratorRole::Editor), '권한', '학교 관리자는 공동 담당자를 지정하지 않습니다.');
$assignmentService->assignOwner(7, $id1002, 't12', true);
d013Check($assignments->owners[1002] === 12 && $access->canChangeScope(12, $id1002) && ! $access->canChangeScope(11, $id1002),
    '학교 관리자가 같은 학교 교사에게 소유권을 넘깁니다.');

// Shared materials: problem books and quiz bank questions.
$contentRepo = new class implements ContentSharingRepository {
    public array $shares = [];
    public array $editors = [];
    private function key(string $o, string $t, int $i): string { return "$o|$t|$i"; }
    public function find(string $owner, string $itemType, int $itemId): ?ContentShare { return $this->shares[$this->key($owner, $itemType, $itemId)] ?? null; }
    public function save(ContentShare $share): void { $this->shares[$this->key($share->owner(), $share->itemType(), $share->itemId())] = $share; }
    public function delete(string $owner, string $itemType, int $itemId): void { unset($this->shares[$this->key($owner, $itemType, $itemId)]); }
    public function editors(string $owner, string $itemType, int $itemId): array { return array_values($this->editors[$this->key($owner, $itemType, $itemId)] ?? []); }
    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void { $this->editors[$this->key($owner, $itemType, $itemId)][$userId] = $userId; }
    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void { unset($this->editors[$this->key($owner, $itemType, $itemId)][$userId]); }
    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array { return []; }
    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array { return []; }
};
$contentSharing = new ContentSharingService($contentRepo, $schools);
$panel = (new ReflectionClass(ContentSharingPanel::class))->newInstanceWithoutConstructor();
$platformShares = new PlatformContentShares(new PlatformMaterialSharing($contentSharing, $panel, $schools));

$bookRepo = new class implements ProblemBookRepository {
    /** @var array<int, ProblemBook> */
    public array $books = [];
    public function publicBooks(): array { return array_values(array_filter($this->books, static fn (ProblemBook $b): bool => $b->visibility() === ProblemBookVisibility::Members)); }
    public function managedBooks(): array { return array_values($this->books); }
    public function find(int $bookId): ?ProblemBook { return $this->books[$bookId] ?? null; }
    public function save(?int $bookId, ?int $parentId, string $name, string $slug, string $description, ProblemBookVisibility $visibility, int $sortOrder, array $problemIds, int $actorUserId): ProblemBook
    {
        $id = $bookId ?? (max(array_merge([0], array_keys($this->books))) + 1);
        $creator = isset($this->books[$id]) ? $this->books[$id]->createdByUserId() : $actorUserId;

        return $this->books[$id] = new ProblemBook($id, $parentId, $name, $slug, $description, $visibility, $sortOrder, $creator, '', '', $problemIds);
    }
    public function delete(int $bookId): void { unset($this->books[$bookId]); }
    public function personalItems(int $userId): array { return []; }
    public function hasPersonalItem(int $userId, ProblemId $problemId): bool { return false; }
    public function addPersonalItem(int $userId, ProblemId $problemId, string $note): void {}
    public function removePersonalItem(int $userId, ProblemId $problemId): void {}
};
$bookRepo->books[1] = new ProblemBook(1, null, '옛 문제집', 'legacy', '', ProblemBookVisibility::Members, 0, 50, '', '', []);
$books = new ProblemBookService($bookRepo, $catalog, $permissions, $platformShares);
$bookNames = static fn (array $view): array => array_map(static fn (array $entry): string => $entry['book']->name(), $view['public']);
d013Check($bookNames($books->publicView(40)) === ['옛 문제집'], '옛 공개 문제집은 사이트 공개로 보입니다.');
$schoolBook = $books->save(12, null, null, '우리 학교 문제집', 'school-book', '', ProblemBookVisibility::Members, 0, []);
$stored = $contentSharing->find('platform', 'problem_book', $schoolBook->id());
d013Check($stored !== null && $stored->scope() === ContentShare::SCHOOL && $stored->schoolKey() === 5, '새 문제집은 만든 교사의 학교, 학교 내부로 등록합니다.');
d013Check($bookNames($books->publicView(30)) === ['옛 문제집', '우리 학교 문제집'] && $bookNames($books->publicView(40)) === ['옛 문제집'],
    '학교 내부 문제집은 그 학교에만 보입니다.');
d013Check(count($books->managedView(20, null)['books']) === 1, '다른 학교 관리 화면에도 학교 내부 문제집이 보이지 않습니다.');
d013Fails(static fn () => $books->save(11, $schoolBook->id(), null, '바꾼 이름', 'school-book', '', ProblemBookVisibility::Members, 0, []),
    '만든 사람과 공동 편집자', '문제집 관리 권한만으로 남의 문제집을 고칠 수 없습니다.');
d013Fails(static fn () => $books->delete(11, $schoolBook->id()), '만든 사람과 공동 편집자', '남의 문제집을 지울 수 없습니다.');
$selected = $books->managedView(11, $schoolBook->id());
d013Check($selected['can_edit'] === false && $selected['problems'] === [] && $selected['share']?->scope() === 'school', '편집 권한이 없으면 보기 전용입니다.');
$contentSharing->addEditor(12, $contentSharing->find('platform', 'problem_book', $schoolBook->id()), 11);
$books->save(11, $schoolBook->id(), null, '함께 고친 문제집', 'school-book', '', ProblemBookVisibility::Members, 0, []);
d013Check($bookRepo->books[$schoolBook->id()]->name() === '함께 고친 문제집', '공동 편집자는 고칠 수 있습니다.');
d013Fails(static fn () => $books->save(12, 1, null, '옛 문제집', 'legacy', '', ProblemBookVisibility::Members, 0, []), '만든 사람과 공동 편집자', '옛 문제집도 만든 사람만 고칩니다.');
d013Check($contentSharing->find('platform', 'problem_book', 1) === null, '옛 자료는 부팅이나 조회만으로 공유 행을 쓰지 않습니다.');
$books->save(50, 1, null, '옛 문제집', 'legacy', '', ProblemBookVisibility::Members, 0, []);
d013Check($contentSharing->find('platform', 'problem_book', 1)?->scope() === ContentShare::SITE, '옛 문제집은 처음 고칠 때 사이트 공개로 기록합니다.');
$books->delete(12, $schoolBook->id());
d013Check($contentSharing->find('platform', 'problem_book', $schoolBook->id()) === null, '문제집을 지우면 공유 행도 지웁니다.');

$bankRepo = new class implements QuizBankRepository {
    /** @var array<int, QuizBankQuestion> */
    public array $items = [];
    public function find(int $id): ?QuizBankQuestion { return $this->items[$id] ?? null; }
    public function search(string $keyword): array { return array_values(array_reverse($this->items, true)); }
    public function save(?int $id, QuizQuestion $question, int $actorUserId): QuizBankQuestion
    {
        $id ??= max(array_merge([0], array_keys($this->items))) + 1;
        $creator = isset($this->items[$id]) ? $this->items[$id]->createdByUserId() : $actorUserId;

        return $this->items[$id] = new QuizBankQuestion($id, $question, $creator, '');
    }
    public function delete(int $id): void { unset($this->items[$id]); }
    public function usageCount(int $id): int { return 0; }
};
$question = (new ReflectionClass(QuizQuestion::class))->newInstanceWithoutConstructor();
$bankRepo->items[1] = new QuizBankQuestion(1, $question, 50, '');
$bank = new QuizBankService($bankRepo, $permissions, (new ReflectionClass(QuizService::class))->newInstanceWithoutConstructor(), new QuizKeyFactory(), $platformShares);
$bankIds = static fn (array $items): array => array_map(static fn (QuizBankQuestion $item): int => $item->id(), $items);
$mine = $bank->save(12, null, $question);
d013Check($contentSharing->find('platform', 'quiz_bank_question', $mine->id())?->schoolKey() === 5, '새 문항은 학교 내부로 등록합니다.');
d013Check($bankIds($bank->list(11, '')) === [$mine->id(), 1] && $bankIds($bank->list(20, '')) === [1], '문항 은행 목록은 공개 범위 안의 문항만 보입니다.');
d013Fails(static fn () => $bank->find(20, $mine->id()), '찾을 수 없습니다', '다른 학교 문항은 열 수 없습니다.');
d013Fails(static fn () => $bank->save(11, $mine->id(), $question), '만든 사람과 공동 편집자', '문항은 만든 사람만 고칩니다.');
d013Fails(static fn () => $bank->delete(11, $mine->id()), '만든 사람과 공동 편집자', '문항은 만든 사람만 지웁니다.');
d013Fails(static fn () => $bank->save(12, 1, $question), '만든 사람과 공동 편집자', '옛 문항도 만든 사람만 고칩니다.');
d013Check($bank->canEdit(50, $bankRepo->items[1]) && ! $bank->canEdit(12, $bankRepo->items[1]), '옛 문항은 작성자가 고칩니다.');
$bank->delete(12, $mine->id());
d013Check($bankRepo->find($mine->id()) === null && $contentSharing->find('platform', 'quiz_bank_question', $mine->id()) === null, '만든 사람은 지울 수 있습니다.');

// Without a school scope (tests, old wiring) the policy keeps the old rules.
$plain = new ProblemAccessPolicy($permissions, $assignments, $ai, new ProblemContextAccessRegistry());
d013Check($plain->canEdit(20, $id1002) && $plain->canView(40, $id1002, ProblemVisibility::Published) && $plain->visibleHiddenPublishedIds(30) === [],
    '학교 범위가 연결되지 않으면 예전 권한 규칙을 그대로 씁니다.');

echo "D-013 문제 공유 범위 검사 통과: {$d013Checks}개 확인\n";
