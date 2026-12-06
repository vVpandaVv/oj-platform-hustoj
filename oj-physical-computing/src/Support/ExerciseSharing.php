<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;

/**
 * D-013 (Addon API 1.14): exercises are platform shared materials `exercise`.
 *
 * - A new exercise is registered with its creator, scope 학교 내부. Only the
 *   creator and co-editors edit, delete or review it; the configure (관리)
 *   capability no longer edits other teachers' exercises.
 * - Teacher lists (coEdited, visibleOthers, inAdministeredSchool): own + co-edited
 *   exercises, other teachers' visible exercises read-only, and a read-only school
 *   overview for school admins. Each method states its platform-call bound.
 * - Visibility to students and other teachers follows the scope; the
 *   exercise's own class/group audience still applies on top of it.
 * - Exercises from before the upgrade (not registered) keep the legacy rule:
 *   audience "site" acts as 사이트 공개 (classes/groups keep their audience),
 *   only the owner edits. The owner registers one with scope 사이트 공개
 *   when opening its sharing settings.
 *
 * Registration is known locally without a platform call per row (AGENTS.md):
 * every exercise id from the first registered one (option `SINCE`) on was
 * registered at creation, and older ids registered later are listed in
 * option `LEGACY`. A registered id the platform does not list for the viewer
 * is hidden (fail closed).
 */
final class ExerciseSharing
{
    public const ITEM_TYPE = 'exercise';
    public const SINCE = 'oj_physical_computing_shared_since';
    public const LEGACY = 'oj_physical_computing_shared_legacy';
    public const CONSOLE_PATH = '/oj-console/addons/oj-physical-computing';

    /** @var list<int>|null */
    private ?array $visible = null;
    /** @var list<int>|null */
    private ?array $administered = null;
    /** @var array<int, bool> owner id → belongs to an administered school */
    private array $members = [];

    /** @param list<int> $legacy */
    public function __construct(private readonly AddonSchoolGatewayV1 $schools, private readonly int $actor, private int $since = 0, private array $legacy = []) {}

    /** null on older platforms: the previous rules apply. */
    public static function current(): ?self
    {
        $schools = \OjPhysicalComputing\Core\Plugin::schools();
        if ($schools === null || !function_exists('get_option')) { return null; }
        $legacy = get_option(self::LEGACY, []);
        return new self($schools, function_exists('get_current_user_id') ? get_current_user_id() : 0, max(0, (int) get_option(self::SINCE, 0)),
            is_array($legacy) ? array_values(array_map('intval', $legacy)) : []);
    }

    public function schools(): AddonSchoolGatewayV1 { return $this->schools; }

    public function registered(int $id): bool
    {
        return ($this->since > 0 && $id >= $this->since) || in_array($id, $this->legacy, true);
    }

    /** @return list<int> registered exercise ids the actor may open */
    private function visibleIds(): array
    {
        if ($this->visible !== null) { return $this->visible; }
        $ids = [];
        try {
            for ($offset = 0; $offset < 5000; $offset += 500) {
                $page = $this->schools->visibleSharedIds($this->actor, self::ITEM_TYPE, 500, $offset);
                foreach ($page as $id) { $ids[] = (int) $id; }
                if (count($page) < 500) { break; }
            }
        } catch (\Throwable) { $ids = []; }
        return $this->visible = $ids;
    }

    /** Scope check only (the class/group audience is checked by the caller). */
    public function canView(int $id, int $ownerId): bool
    {
        if (!$this->registered($id)) { return true; }
        return in_array($id, $this->visibleIds(), true) || ($ownerId === $this->actor && $this->sharedItemMissing($id));
    }

    public function canEdit(int $id, int $ownerId): bool
    {
        if (!$this->registered($id)) { return $ownerId === $this->actor; }
        try {
            $edit = $this->schools->canEditShared($this->actor, self::ITEM_TYPE, $id);
        } catch (\Throwable) { return false; }
        // Registration failed at creation (platform error): the owner keeps the exercise until it is registered.
        return $edit === null ? $ownerId === $this->actor : $edit;
    }

    private function sharedItemMissing(int $id): bool
    {
        try { return $this->schools->sharedItem(self::ITEM_TYPE, $id) === null; } catch (\Throwable) { return false; }
    }

    /** @param list<array<string, mixed>> $rows rows with id and ownerId */
    public function filterVisible(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $this->canView((int) $row['id'], (int) ($row['ownerId'] ?? 0))));
    }

    /**
     * Exercises the actor co-edits, for the teacher list ("공동 편집").
     *
     * Bound: the visible ids come from the one cached visibleSharedIds read; rows are
     * loaded 50 ids per query; canEditShared runs only for visible rows the actor does
     * not own, newest first, at most $budget times (the page size + 1). When the budget
     * ends before the candidates do, `cut` is the lowest id checked: the page is
     * complete down to it and the next page continues below it; otherwise `cut` is 0.
     *
     * @param callable(list<int>): list<array<string, mixed>> $load unarchived rows by id
     * @return array{rows: list<array<string, mixed>>, cut: int}
     */
    public function coEdited(callable $load, int $beforeId, int $floor, int $budget): array
    {
        $found = []; $checked = 0; $last = 0;
        foreach (array_chunk($this->visibleBetween($beforeId, $floor), 50) as $chunk) {
            foreach ($this->newestFirst($load($chunk)) as $row) {
                if ((int) $row['ownerId'] === $this->actor) { continue; }
                if ($checked >= $budget) { return ['rows' => $found, 'cut' => $last]; }
                ++$checked; $last = (int) $row['id'];
                if ($this->canEdit($last, (int) $row['ownerId'])) { $found[] = $row; }
            }
        }
        return ['rows' => $found, 'cut' => 0];
    }

    /**
     * Visible exercises of other teachers ("학교 공유 문제": 학교 내부 of the actor's schools
     * and 사이트 공개), read-only. No platform call beyond the cached visible ids.
     *
     * @param callable(list<int>): list<array<string, mixed>> $load
     * @param callable(array<string, mixed>): bool $keep
     * @return list<array<string, mixed>> at most $count rows, newest first
     */
    public function visibleOthers(callable $load, int $beforeId, int $count, callable $keep): array
    {
        $rows = [];
        foreach (array_chunk($this->visibleBetween($beforeId, 0), 50) as $chunk) {
            foreach ($this->newestFirst($load($chunk)) as $row) {
                if ((int) $row['ownerId'] === $this->actor || !$keep($row)) { continue; }
                $rows[] = $row;
                if (count($rows) >= $count) { return $rows; }
            }
        }
        return $rows;
    }

    /** @return list<int> schools the actor administers (empty for teachers and on failure) */
    public function administeredSchools(): array
    {
        if ($this->administered !== null) { return $this->administered; }
        $keys = [];
        try {
            foreach ($this->schools->schoolKeysOf($this->actor) as $key) { if ($this->schools->isSchoolAdmin($this->actor, (int) $key)) { $keys[] = (int) $key; } }
        } catch (\Throwable) { $keys = []; }
        return $this->administered = $keys;
    }

    /**
     * "학교 전체 문제" membership: the owner belongs to a school the actor administers, and a
     * registered exercise is also visible to the actor (나만 items stay with their creator).
     * One belongsTo call per distinct owner and school, cached for the request.
     */
    public function inAdministeredSchool(int $id, int $ownerId): bool
    {
        if ($ownerId < 1 || ($this->registered($id) && !in_array($id, $this->visibleIds(), true))) { return false; }
        if (!array_key_exists($ownerId, $this->members)) {
            $member = false;
            try { foreach ($this->administeredSchools() as $key) { if ($this->schools->belongsTo($ownerId, $key)) { $member = true; break; } } }
            catch (\Throwable) { $member = false; }
            $this->members[$ownerId] = $member;
        }
        return $this->members[$ownerId];
    }

    /** @return list<int> visible ids with $floor < id < $beforeId (0 = no bound), newest first */
    private function visibleBetween(int $beforeId, int $floor): array
    {
        $ids = array_values(array_filter($this->visibleIds(), static fn (int $id): bool => ($beforeId < 1 || $id < $beforeId) && $id > $floor));
        rsort($ids);
        return $ids;
    }

    private function newestFirst(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        return $rows;
    }

    public function registerNew(int $id): void
    {
        if ($id < 1 || $this->actor < 1) { return; }
        try { $this->schools->registerShared($this->actor, self::ITEM_TYPE, $id); } catch (\Throwable) { /* owner-only until registered */ }
        if ($this->since < 1 && function_exists('add_option')) {
            // The first registration fixes the boundary: older ids are legacy exercises.
            add_option(self::SINCE, $id, '', false);
            $this->since = max(0, (int) get_option(self::SINCE, $id));
        }
    }

    public function forget(int $id): void
    {
        if (!$this->registered($id)) { return; }
        try { $this->schools->forgetShared(self::ITEM_TYPE, $id); } catch (\Throwable) { /* the exercise is archived */ }
    }

    /**
     * The platform "공개 범위 · 편집 권한" panel. The owner registers a legacy exercise here
     * (audience "site" → 사이트 공개, class/group audience → 학교 내부 with the audience kept).
     */
    public function panel(int $id, int $ownerId, string $audienceMode, string $returnPath): string
    {
        if (!$this->registered($id)) {
            if ($ownerId !== $this->actor) { throw new OperationError('access_denied', 403, '문제를 만든 교사만 공유 설정을 시작할 수 있습니다.'); }
            try { $this->schools->registerShared($this->actor, self::ITEM_TYPE, $id, $audienceMode === 'site' ? 'site' : 'school'); }
            catch (\Throwable $e) { throw $this->failure($e); }
            if (function_exists('update_option')) {
                $legacy = get_option(self::LEGACY, []); $legacy = is_array($legacy) ? array_map('intval', $legacy) : [];
                if (!in_array($id, $legacy, true)) { $legacy[] = $id; update_option(self::LEGACY, array_values($legacy), false); }
            }
            $this->legacy[] = $id;
        } elseif (!$this->canView($id, $ownerId)) {
            throw new OperationError('not_found', 404, '문제를 찾을 수 없습니다.');
        }
        try { return $this->schools->sharingPanelHtml($this->actor, self::ITEM_TYPE, $id, $returnPath); }
        catch (\Throwable $e) { throw $this->failure($e); }
    }

    private function failure(\Throwable $e): OperationError
    {
        $message = $e instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1 && $e->problem()->code() === 'addon_access_denied'
            ? $e->getMessage() : '공유 설정을 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.';
        return new OperationError('sharing_unavailable', 409, $message);
    }
}
