<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use Closure;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftStore;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;
use DomainException;
use InvalidArgumentException;

/**
 * D-014 화면 4 "한 번에 정리해 옮기기": a site operator moves people from the
 * built-in job roles (and the addon capabilities left on them) to operator
 * roles made from the 교사 / 학교 운영 담당 templates. Nothing changes until
 * apply(); the operator's choices are kept in an owner-bound form draft and
 * every plan is recomputed from current data, never from posted capability
 * lists. No transition roles are ever created.
 *
 * Plan for one person: add the chosen operator role, remove the built-in job
 * roles it fully covers, keep (or, if the operator says so, drop) the ones
 * it does not cover. Addon capabilities always leave the built-in roles
 * (BuiltInRoleAddonCleanup after the role changes).
 */
final class RoleMigrationService
{
    /**
     * WordPress capabilities that built-in job roles carry but the platform
     * never checks (the console has no WordPress media upload). They neither
     * block a built-in role from being covered nor count as lost.
     */
    private const IGNORED_WORDPRESS_CAPABILITIES = ['read', 'upload_files'];

    public const OPERATOR_CAPABILITY = 'oj_manage_schools';
    public const TEMPLATE_TEACHER = 'teacher';
    public const TEMPLATE_SCHOOL_OPERATOR = 'school_operator';
    public const PAGE_SIZE = 50;
    public const CHOICE_RECOMMENDED = 'recommended';
    public const CHOICE_NONE = 'none';

    private const DRAFT_TYPE = 'role_migration_plan';
    private const RESULT_TYPE = 'role_migration_result';
    private const TARGET_TYPE = 'role_migration';
    private const TTL_SECONDS = 21600;
    private const MAX_PEOPLE = 100000;
    private const ADDON_PREFIX = 'oj_addon_';
    /** Built-in job roles that mean teaching work (수업·그룹·대회·문제). */
    private const TEACHING_ROLES = ['oj_class_manager', 'oj_group_manager', 'oj_contest_manager', 'oj_problem_manager', 'oj_testcase_manager'];

    /** @var array<string, list<string>> */
    private array $capabilityCache = [];
    /** @var array<string, string>|null */
    private ?array $capabilityLabels = null;
    /** @var array<int, list<array{school: int, role: SchoolRole}>>|null */
    private ?array $membershipMap = null;

    /**
     * @param DefinitionRegistry<RoleDefinition> $builtInRoles
     * @param DefinitionRegistry<CapabilityDefinition> $capabilities
     * @param list<string> $schoolAdminCapabilities what a school admin appointment implies
     * @param (Closure(int): list<string>)|null $directCapabilitiesOf capabilities given to one user, not through a role
     */
    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly RoleStore $store,
        private readonly DefinitionRegistry $builtInRoles,
        private readonly DefinitionRegistry $capabilities,
        private readonly WordPressUserGateway $users,
        private readonly SchoolService $schools,
        private readonly Authorization $permissions,
        private readonly UserRoleService $assignments,
        private readonly BuiltInRoleAddonCleanup $cleanup,
        private readonly SchoolRoleGrantService $grants,
        private readonly FormDraftStore $drafts,
        private readonly ?ChangeLogService $changes = null,
        private readonly array $schoolAdminCapabilities = SchoolAdminCapabilities::IMPLIED,
        private readonly ?Closure $directCapabilitiesOf = null
    ) {
    }

    public function isOperator(int $userId): bool
    {
        return $userId > 0 && $this->permissions->can($userId, self::OPERATOR_CAPABILITY);
    }

    /**
     * Step 1: the two recommended templates and the operator role made from
     * each (the most recently updated one when several).
     *
     * @return array<string, array{label: string, description: string, role: ?string, roleLabel: string}>
     */
    public function templateStatus(): array
    {
        $templates = $this->roles->templates();
        $status = [];
        foreach ([self::TEMPLATE_TEACHER => SchoolRole::Teacher, self::TEMPLATE_SCHOOL_OPERATOR => SchoolRole::Admin] as $key => $schoolRole) {
            if (! isset($templates[$key])) {
                continue;
            }
            $role = $this->grants->defaultRoleFor($schoolRole);
            $status[$key] = [
                'label' => $templates[$key]['label'],
                'description' => $templates[$key]['description'],
                'role' => $role,
                'roleLabel' => $role !== null ? ($this->roles->customRoleLabels()[$role] ?? $role) : '',
            ];
        }

        return $status;
    }

    /**
     * 견본으로 만들기: creates the template's role with its default name and
     * capabilities (CustomRoleService records it). Refused when one exists.
     */
    public function createTemplateRole(int $actorUserId, string $templateKey): string
    {
        $this->assertOperator($actorUserId);
        $status = $this->templateStatus();
        if (! isset($status[$templateKey])) {
            throw new DomainException('만들 견본을 다시 고르세요.');
        }
        if ($status[$templateKey]['role'] !== null) {
            throw new DomainException('이 견본으로 만든 역할이 이미 있습니다: ' . $status[$templateKey]['roleLabel']);
        }
        $draft = $this->roles->templateDraft($templateKey);
        if ($draft === null) {
            throw new DomainException('견본을 찾지 못했습니다.');
        }
        $participate = [];
        $teacher = [];
        foreach ($draft['addons'] as $addon => $levels) {
            $participate[$addon] = $levels['participate'];
            $teacher[$addon] = $levels['teacher'];
        }

        return $this->roles->save($actorUserId, '', $draft['label'], $draft['description'], $draft['capabilities'], $participate, $teacher, $templateKey);
    }

    /** @return array<string, mixed> a fresh plan */
    public function newPlan(): array
    {
        return ['skip' => [], 'choices' => [], 'drops' => [], 'accepted' => false, 'snapshot' => null, 'reached' => 1];
    }

    /** @return array<string, mixed>|null the operator's plan, null when missing, expired or someone else's */
    public function loadPlan(string $reference, int $actorUserId): ?array
    {
        $payload = $this->findDraft($reference, $actorUserId, self::DRAFT_TYPE);

        return $payload === null ? null : $this->normalizePlan($payload);
    }

    /**
     * Stores the plan under a new reference and discards the old one.
     *
     * @param array<string, mixed> $plan
     */
    public function savePlan(int $actorUserId, string $previousReference, array $plan): string
    {
        $this->assertOperator($actorUserId);
        $reference = $this->drafts->store(self::DRAFT_TYPE, $actorUserId, self::TARGET_TYPE, 'operator-' . $actorUserId, $this->normalizePlan($plan), self::TTL_SECONDS);
        $this->discard($previousReference, $actorUserId);

        return $reference->value();
    }

    /** @return array<string, mixed>|null */
    public function loadResult(string $reference, int $actorUserId): ?array
    {
        return $this->findDraft($reference, $actorUserId, self::RESULT_TYPE);
    }

    /**
     * Step 1 may be left only when both template roles exist or the operator
     * skips the missing one.
     *
     * @param array<string, mixed> $plan
     * @return list<string> labels of templates still missing
     */
    public function missingTemplates(array $plan): array
    {
        $missing = [];
        foreach ($this->templateStatus() as $key => $status) {
            if ($status['role'] === null && empty($plan['skip'][$key])) {
                $missing[] = $status['label'];
            }
        }

        return $missing;
    }

    /** @return array{ids: list<int>, operators: list<UserIdentity>} people to look at (sorted by id) and site operators kept as they are */
    public function candidates(): array
    {
        // Every listing starts from current data (roles, capabilities, memberships).
        $this->capabilityCache = [];
        $this->membershipMap = null;
        $ids = [];
        $roleKeys = array_keys($this->roles->customRoleLabels());
        foreach ($this->builtInRoles->all() as $role) {
            if ($role instanceof RoleDefinition) {
                $roleKeys[] = $role->key();
            }
        }
        foreach (array_unique($roleKeys) as $roleKey) {
            foreach ($this->store->holderIds($roleKey, self::MAX_PEOPLE) as $id) {
                $ids[$id] = true;
            }
        }
        foreach ($this->memberships() as $userId => $rows) {
            foreach ($rows as $row) {
                if ($row['role'] !== SchoolRole::Student) {
                    $ids[$userId] = true;
                }
            }
        }
        $people = [];
        $operators = [];
        foreach ($this->users->findMany(array_keys($ids)) as $identity) {
            if ($this->isSiteOperatorAccount($identity)) {
                $operators[] = $identity;
            } else {
                $people[] = $identity->userId();
            }
        }
        sort($people, SORT_NUMERIC);
        usort($operators, static fn (UserIdentity $a, UserIdentity $b): int => $a->userId() <=> $b->userId());

        return ['ids' => $people, 'operators' => $operators];
    }

    /**
     * Plans for the given people (in the given order), read after candidates().
     *
     * @param list<int> $userIds
     * @param array<string, mixed> $plan
     * @return list<array<string, mixed>>
     */
    public function plansFor(array $userIds, array $plan): array
    {
        $plan = $this->normalizePlan($plan);
        $targets = $this->templateTargets($plan);
        $byId = [];
        foreach ($this->users->findMany($userIds) as $identity) {
            $byId[$identity->userId()] = $identity;
        }
        $plans = [];
        foreach ($userIds as $userId) {
            if (isset($byId[$userId])) {
                $plans[] = $this->planPerson($byId[$userId], $plan, $targets);
            }
        }

        return $plans;
    }

    /**
     * @param array<string, mixed> $plan
     * @return list<array<string, mixed>>
     */
    public function allPlans(array $plan): array
    {
        return $this->plansFor($this->candidates()['ids'], $plan);
    }

    /**
     * @param list<array<string, mixed>> $plans
     * @return array{people: int, changed: int, rolesAdded: int, rolesRemoved: int, lost: int, gained: int, losing: int}
     */
    public function summarize(array $plans): array
    {
        $summary = ['people' => count($plans), 'changed' => 0, 'rolesAdded' => 0, 'rolesRemoved' => 0, 'lost' => 0, 'gained' => 0, 'losing' => 0];
        foreach ($plans as $person) {
            if (! $person['changed']) {
                continue;
            }
            ++$summary['changed'];
            $summary['rolesAdded'] += count($person['added']);
            $summary['rolesRemoved'] += count($person['removed']);
            $summary['lost'] += count($person['lost']);
            $summary['gained'] += count($person['gained']);
            $summary['losing'] += $person['lost'] !== [] ? 1 : 0;
        }

        return $summary;
    }

    /**
     * Step 3 "확인 필요": people whose plan changes something and who keep a
     * built-in role the chosen role does not cover or lose a capability.
     *
     * @param list<array<string, mixed>> $plans
     * @return list<array<string, mixed>>
     */
    public function needingConfirmation(array $plans): array
    {
        return array_values(array_filter(
            $plans,
            static fn (array $person): bool => $person['changed'] && ($person['uncovered'] !== [] || $person['lost'] !== [])
        ));
    }

    /** Built-in roles that still carry addon capabilities (cleaned up on apply). */
    public function leftoverRoleCount(): int
    {
        return count($this->cleanup->leftovers());
    }

    /**
     * What the operator confirmed: one fingerprint per person.
     *
     * @param list<array<string, mixed>> $plans
     * @return array<string, string>
     */
    public function snapshot(array $plans): array
    {
        $snapshot = [];
        foreach ($plans as $person) {
            $snapshot[(string) $person['userId']] = $person['fingerprint'];
        }

        return $snapshot;
    }

    /**
     * People whose plan differs from the confirmed snapshot (changed, new or
     * no longer in the list).
     *
     * @param array<string, mixed> $plan
     * @param list<array<string, mixed>> $plans
     * @return list<string> "이름 (아이디)"
     */
    public function changedSinceSnapshot(array $plan, array $plans): array
    {
        $snapshot = is_array($plan['snapshot'] ?? null) ? $plan['snapshot'] : null;
        if ($snapshot === null) {
            return [];
        }
        $changed = [];
        $seen = [];
        foreach ($plans as $person) {
            $key = (string) $person['userId'];
            $seen[$key] = true;
            if (($snapshot[$key] ?? null) !== $person['fingerprint']) {
                $changed[] = $person['name'] . ' (' . $person['login'] . ')' . (isset($snapshot[$key]) ? '' : ' · 새로 대상이 됨');
            }
        }
        $gone = array_diff(array_keys($snapshot), array_keys($seen));
        if ($gone !== []) {
            foreach ($this->users->findMany(array_map('intval', $gone)) as $identity) {
                $changed[] = $identity->displayName() . ' (' . $identity->userLogin() . ') · 대상에서 빠짐';
            }
            if (count($changed) < count($gone)) {
                $changed[] = '지워진 계정 ' . (count($gone) - count($changed)) . '명';
            }
        }

        return $changed;
    }

    /**
     * Applies the stored plan in one go. Everything is recomputed; when the
     * result differs from what the operator confirmed, nothing is applied.
     *
     * @return array{status: string, changed: list<string>, result: ?string}
     */
    public function apply(int $actorUserId, string $reference): array
    {
        $this->assertOperator($actorUserId);
        $plan = $this->loadPlan($reference, $actorUserId);
        if ($plan === null) {
            throw new DomainException('정리해 옮기기 계획이 만료되었습니다. 처음부터 다시 확인하세요.');
        }
        if (! is_array($plan['snapshot'])) {
            throw new DomainException('3단계 확인을 마친 뒤 적용할 수 있습니다.');
        }
        if ($this->missingTemplates($plan) !== []) {
            throw new DomainException('1단계에서 추천 역할을 만들거나 건너뛰기를 다시 고르세요.');
        }
        $plans = $this->allPlans($plan);
        $changed = $this->changedSinceSnapshot($plan, $plans);
        if ($changed !== []) {
            return ['status' => 'changed', 'changed' => $changed, 'result' => null];
        }
        $summary = $this->summarize($plans);
        if ($summary['losing'] > 0 && ! $plan['accepted']) {
            throw new DomainException('잃는 권한을 3단계에서 확인해 주세요.');
        }

        $applied = [];
        $refused = [];
        foreach ($plans as $person) {
            if (! $person['changed']) {
                continue;
            }
            if ($person['rolesBefore'] !== $person['rolesAfter']) {
                try {
                    $this->assignments->assign($actorUserId, $person['userId'], $this->ownedRoles($person['rolesAfter']));
                } catch (DomainException) {
                    $refused[] = $person['name'] . ' (' . $person['login'] . ')';
                    continue;
                }
            }
            $applied[] = $person;
        }
        $cleaned = $this->cleanup->strip($actorUserId, false)['stripped'];

        $totals = ['changed' => 0, 'rolesAdded' => 0, 'rolesRemoved' => 0, 'lost' => 0, 'gained' => 0];
        foreach ($applied as $person) {
            ++$totals['changed'];
            $totals['rolesAdded'] += count($person['added']);
            $totals['rolesRemoved'] += count($person['removed']);
            $totals['lost'] += count($person['lost']);
            $totals['gained'] += count($person['gained']);
            $this->changes?->recordSiteQuietly(
                $actorUserId,
                CustomRoleService::CHANGE_SOURCE,
                'user-roles:' . $person['userId'],
                $person['name'] . ' (' . $person['login'] . ') 역할 정리해 옮기기',
                ['역할' => $person['roleLabelsBefore']],
                ['역할' => $person['roleLabelsAfter'], '잃은 권한' => $person['lostLabels'], '새 권한' => $person['gainedLabels']]
            );
        }
        $this->changes?->recordSite(
            $actorUserId,
            CustomRoleService::CHANGE_SOURCE,
            'role-migration',
            '역할 정리해 옮기기 적용',
            null,
            [
                '바뀐 사람' => $totals['changed'],
                '더한 역할' => $totals['rolesAdded'],
                '뺀 역할' => $totals['rolesRemoved'],
                '잃은 권한' => $totals['lost'],
                '새 권한' => $totals['gained'],
                '애드온 권한을 정리한 기본 역할' => count($cleaned),
                '바꾸지 못한 사람' => $refused,
            ]
        );
        $this->discard($reference, $actorUserId);
        $result = $this->drafts->store(self::RESULT_TYPE, $actorUserId, self::TARGET_TYPE, 'operator-' . $actorUserId, $totals + [
            'cleaned' => count($cleaned),
            'refused' => $refused,
        ], self::TTL_SECONDS);

        return ['status' => 'applied', 'changed' => [], 'result' => $result->value()];
    }

    /**
     * Role label for display (built-in, custom, 관리자, 학습자).
     */
    public function roleLabel(string $roleKey): string
    {
        $builtIn = $this->builtInRoles->find($roleKey);
        if ($builtIn instanceof RoleDefinition) {
            return $builtIn->label();
        }

        return match ($roleKey) {
            'administrator' => '관리자',
            'subscriber' => '학습자',
            default => $this->roles->customRoleLabels()[$roleKey] ?? $this->store->label($roleKey) ?? $roleKey,
        };
    }

    /** @return array<string, string> operator roles the operator may pick */
    public function roleChoices(): array
    {
        return $this->roles->customRoleLabels();
    }

    /**
     * @param array<string, mixed> $plan
     * @param array{teacher: ?string, school_operator: ?string} $targets
     * @return array<string, mixed>
     */
    private function planPerson(UserIdentity $identity, array $plan, array $targets): array
    {
        $userId = $identity->userId();
        $rolesBefore = $this->sortedUnique($identity->roles());
        $memberships = $this->memberships()[$userId] ?? [];
        $admin = [];
        $teacher = [];
        $schoolLabels = [];
        foreach ($memberships as $row) {
            $name = $this->schools->find($row['school'])?->name() ?? ('학교 #' . $row['school']);
            $schoolLabels[] = $name . ' (' . ($row['role'] === SchoolRole::Admin ? '관리자' : $row['role']->label()) . ')';
            if ($row['role'] === SchoolRole::Admin) {
                $admin[] = $name;
            } elseif ($row['role'] === SchoolRole::Teacher) {
                $teacher[] = $name;
            }
        }
        $teachingRoles = array_values(array_intersect(self::TEACHING_ROLES, $rolesBefore));

        $recommended = '';
        $reason = '';
        if ($admin !== [] && $targets[self::TEMPLATE_SCHOOL_OPERATOR] !== null) {
            $recommended = $targets[self::TEMPLATE_SCHOOL_OPERATOR];
            $reason = '학교 관리자: ' . implode(', ', $admin);
        } elseif (($admin !== [] || $teacher !== [] || $teachingRoles !== []) && $targets[self::TEMPLATE_TEACHER] !== null) {
            $recommended = $targets[self::TEMPLATE_TEACHER];
            $reason = $teacher !== [] || $admin !== []
                ? '학교 교사: ' . implode(', ', array_merge($admin, $teacher))
                : '수업·그룹·대회·문제 역할: ' . implode(', ', array_map(fn (string $r): string => $this->roleLabel($r), $teachingRoles));
        }

        $choice = (string) ($plan['choices'][(string) $userId] ?? self::CHOICE_RECOMMENDED);
        $custom = $this->roles->customRoleLabels();
        if ($choice !== self::CHOICE_NONE && $choice !== self::CHOICE_RECOMMENDED && ! isset($custom[$choice])) {
            $choice = self::CHOICE_RECOMMENDED;
        }
        $target = match ($choice) {
            self::CHOICE_RECOMMENDED => $recommended,
            self::CHOICE_NONE => '',
            default => $choice,
        };

        $covered = [];
        $uncovered = [];
        if ($target !== '') {
            $targetCapabilities = array_fill_keys($this->roleCapabilities($target, false), true);
            foreach ($rolesBefore as $roleKey) {
                $definition = $this->builtInRoles->find($roleKey);
                if (! $definition instanceof RoleDefinition) {
                    continue;
                }
                $missing = array_filter(
                    $definition->capabilities(),
                    static fn (string $capability): bool => ! in_array($capability, self::IGNORED_WORDPRESS_CAPABILITIES, true)
                        && ! isset($targetCapabilities[$capability])
                );
                if ($missing === []) {
                    $covered[] = $roleKey;
                } else {
                    $uncovered[] = $roleKey;
                }
            }
        }
        $wantedDrops = is_array($plan['drops'][(string) $userId] ?? null) ? $plan['drops'][(string) $userId] : [];
        $drops = array_values(array_intersect($uncovered, array_map('strval', $wantedDrops)));
        $rolesAfter = array_values(array_diff($rolesBefore, $covered, $drops));
        if ($target !== '' && ! in_array($target, $rolesAfter, true)) {
            $rolesAfter[] = $target;
        }
        $rolesAfter = $this->sortedUnique($rolesAfter);

        $before = $this->effective($userId, $rolesBefore, $admin !== [], false);
        $after = $this->effective($userId, $rolesAfter, $admin !== [], true);
        $lost = array_values(array_diff($before, $after));
        $gained = array_values(array_diff($after, $before));
        sort($lost, SORT_STRING);
        sort($gained, SORT_STRING);
        $added = array_values(array_diff($rolesAfter, $rolesBefore));
        $removed = array_values(array_diff($rolesBefore, $rolesAfter));
        $lostAddon = array_values(array_filter($lost, static fn (string $c): bool => str_starts_with($c, self::ADDON_PREFIX)));

        return [
            'userId' => $userId,
            'login' => $identity->userLogin(),
            'name' => $identity->displayName(),
            'schools' => $schoolLabels,
            'rolesBefore' => $rolesBefore,
            'rolesAfter' => $rolesAfter,
            'roleLabelsBefore' => $this->labels($rolesBefore),
            'roleLabelsAfter' => $this->labels($rolesAfter),
            'recommended' => $recommended,
            'recommendedLabel' => $recommended !== '' ? $this->roleLabel($recommended) : '',
            'reason' => $reason,
            'choice' => $choice,
            'target' => $target,
            'targetLabel' => $target !== '' ? $this->roleLabel($target) : '',
            'covered' => $covered,
            'uncovered' => $uncovered,
            'drops' => $drops,
            'added' => $added,
            'removed' => $removed,
            'lost' => $lost,
            'gained' => $gained,
            'lostLabels' => $this->capabilityLabels($lost),
            'gainedLabels' => $this->capabilityLabels($gained),
            'lostAddon' => $this->capabilityLabels($lostAddon),
            'changed' => $added !== [] || $removed !== [] || $lost !== [] || $gained !== [],
            'fingerprint' => hash('sha256', json_encode([$rolesBefore, $schoolLabels, $target, $rolesAfter, $lost, $gained], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Everything the person can do through roles, a school admin appointment
     * and single-user grants. $afterCleanup: built-in roles without addon
     * capabilities, as BuiltInRoleAddonCleanup leaves them.
     *
     * @param list<string> $roleKeys
     * @return list<string>
     */
    private function effective(int $userId, array $roleKeys, bool $schoolAdmin, bool $afterCleanup): array
    {
        $capabilities = [];
        foreach ($roleKeys as $roleKey) {
            foreach ($this->roleCapabilities($roleKey, $afterCleanup) as $capability) {
                $capabilities[$capability] = true;
            }
        }
        if ($schoolAdmin) {
            foreach ($this->schoolAdminCapabilities as $capability) {
                $capabilities[$capability] = true;
            }
        }
        foreach ($this->directCapabilitiesOf !== null ? ($this->directCapabilitiesOf)($userId) : [] as $capability) {
            $capabilities[(string) $capability] = true;
        }
        foreach (self::IGNORED_WORDPRESS_CAPABILITIES as $ignored) {
            unset($capabilities[$ignored]);
        }
        $list = array_keys($capabilities);
        sort($list, SORT_STRING);

        return array_map('strval', $list);
    }

    /** @return list<string> */
    private function roleCapabilities(string $roleKey, bool $afterCleanup): array
    {
        $cacheKey = $roleKey . ($afterCleanup ? '#after' : '');
        if (! isset($this->capabilityCache[$cacheKey])) {
            $capabilities = $this->store->capabilities($roleKey) ?? [];
            if ($afterCleanup && $this->builtInRoles->find($roleKey) instanceof RoleDefinition) {
                $capabilities = array_values(array_filter($capabilities, static fn (string $c): bool => ! str_starts_with($c, self::ADDON_PREFIX)));
            }
            $this->capabilityCache[$cacheKey] = $capabilities;
        }

        return $this->capabilityCache[$cacheKey];
    }

    /**
     * Readable names: OJ capabilities by their label, addon capabilities as
     * "애드온 단계", the rest by key.
     *
     * @param list<string> $capabilities
     * @return list<string>
     */
    private function capabilityLabels(array $capabilities): array
    {
        if ($this->capabilityLabels === null) {
            $this->capabilityLabels = ['upload_files' => '파일 올리기'];
            foreach ($this->capabilities->all() as $definition) {
                if ($definition instanceof CapabilityDefinition) {
                    $this->capabilityLabels[$definition->key()] = $definition->label();
                }
            }
            foreach ([...$this->roles->addonGroups(), ...$this->roles->inactiveAddonGroups()] as $group) {
                foreach ([AddonPermissionGroup::PARTICIPATE => '참여', AddonPermissionGroup::OPERATE => '운영', AddonPermissionGroup::ADMIN => '관리'] as $level => $label) {
                    foreach ($group->capabilities($level) as $capability) {
                        $this->capabilityLabels[$capability] = $group->label() . ' ' . $label;
                    }
                }
            }
        }
        $labels = [];
        foreach ($capabilities as $capability) {
            $labels[] = $this->capabilityLabels[$capability]
                ?? (str_starts_with($capability, self::ADDON_PREFIX) ? '지워진 애드온 권한 ' . $capability : $capability);
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param list<string> $roleKeys
     * @return list<string>
     */
    private function labels(array $roleKeys): array
    {
        return array_map(fn (string $key): string => $this->roleLabel($key), $roleKeys);
    }

    /**
     * Roles the platform owns (built-in and custom); UserRoleService keeps the rest.
     *
     * @param list<string> $roleKeys
     * @return list<string>
     */
    private function ownedRoles(array $roleKeys): array
    {
        $custom = $this->roles->customRoleLabels();

        return array_values(array_filter(
            $roleKeys,
            fn (string $key): bool => isset($custom[$key]) || $this->builtInRoles->find($key) instanceof RoleDefinition
        ));
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{teacher: ?string, school_operator: ?string}
     */
    private function templateTargets(array $plan): array
    {
        $status = $this->templateStatus();
        $targets = [self::TEMPLATE_TEACHER => null, self::TEMPLATE_SCHOOL_OPERATOR => null];
        foreach ($targets as $key => $unused) {
            if (empty($plan['skip'][$key])) {
                $targets[$key] = $status[$key]['role'] ?? null;
            }
        }

        return $targets;
    }

    /** @return array<int, list<array{school: int, role: SchoolRole}>> */
    private function memberships(): array
    {
        if ($this->membershipMap === null) {
            $this->membershipMap = [];
            foreach ($this->schools->list() as $school) {
                if ($school->id() < 1) {
                    continue;
                }
                foreach ($this->schools->members($school->id(), self::MAX_PEOPLE, 0) as $member) {
                    $this->membershipMap[$member->userId()][] = ['school' => $member->schoolId(), 'role' => $member->role()];
                }
            }
        }

        return $this->membershipMap;
    }

    private function isSiteOperatorAccount(UserIdentity $identity): bool
    {
        return in_array('administrator', $identity->roles(), true)
            || $this->permissions->isSuperAdmin($identity->userId())
            || $this->permissions->can($identity->userId(), self::OPERATOR_CAPABILITY);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function normalizePlan(array $plan): array
    {
        $skip = [];
        foreach ([self::TEMPLATE_TEACHER, self::TEMPLATE_SCHOOL_OPERATOR] as $key) {
            if (! empty($plan['skip'][$key])) {
                $skip[$key] = true;
            }
        }
        $choices = [];
        foreach (is_array($plan['choices'] ?? null) ? $plan['choices'] : [] as $userId => $choice) {
            if ((int) $userId > 0 && is_string($choice) && preg_match('/^[a-z0-9_]{1,64}$/', $choice) === 1) {
                $choices[(string) (int) $userId] = $choice;
            }
        }
        $drops = [];
        foreach (is_array($plan['drops'] ?? null) ? $plan['drops'] : [] as $userId => $roles) {
            if ((int) $userId > 0 && is_array($roles)) {
                $list = array_values(array_unique(array_filter(array_map('strval', $roles), static fn (string $r): bool => preg_match('/^[a-z0-9_]{1,64}$/', $r) === 1)));
                if ($list !== []) {
                    $drops[(string) (int) $userId] = $list;
                }
            }
        }
        $snapshot = null;
        if (is_array($plan['snapshot'] ?? null)) {
            $snapshot = [];
            foreach ($plan['snapshot'] as $userId => $hash) {
                if ((int) $userId > 0 && is_string($hash)) {
                    $snapshot[(string) (int) $userId] = $hash;
                }
            }
        }

        return [
            'skip' => $skip,
            'choices' => $choices,
            'drops' => $drops,
            'accepted' => ! empty($plan['accepted']),
            'snapshot' => $snapshot,
            'reached' => max(1, min(4, (int) ($plan['reached'] ?? 1))),
        ];
    }

    /** @return array<string, mixed>|null the draft's payload */
    private function findDraft(string $reference, int $actorUserId, string $type): ?array
    {
        if ($reference === '' || $actorUserId < 1) {
            return null;
        }
        try {
            $draft = $this->drafts->find(new FormDraftReference($reference), $actorUserId);
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($draft === null || $draft->draftType() !== $type || $draft->targetType() !== self::TARGET_TYPE || $draft->ownerUserId() !== $actorUserId) {
            return null;
        }

        return $draft->payload();
    }

    private function discard(string $reference, int $actorUserId): void
    {
        if ($reference === '') {
            return;
        }
        try {
            $this->drafts->discard(new FormDraftReference($reference), $actorUserId);
        } catch (InvalidArgumentException) {
        }
    }

    private function assertOperator(int $actorUserId): void
    {
        if (! $this->isOperator($actorUserId)) {
            throw new DomainException('정리해 옮기기는 사이트 운영자만 할 수 있습니다.');
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sortedUnique(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        sort($values, SORT_STRING);

        return $values;
    }
}
