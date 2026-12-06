<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use Closure;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\CustomRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;

/**
 * D-014 역할과 권한: tabs 운영 역할 (custom roles, 학생, 사이트 운영자 and the
 * addon permission table), 기본 업무 역할 (the 17 locked job roles) and
 * 추천 견본. Only site operators change role definitions; role managers see
 * the lists and assign roles from each user's page.
 */
final class RoleListPageHandler implements RouteHandler
{
    private const TABS = ['custom' => '운영 역할', 'builtin' => '기본 업무 역할', 'templates' => '추천 견본'];
    private const NOTICE_USERS = 20;

    /**
     * @param DefinitionRegistry<RoleDefinition> $builtInRoles
     * @param (Closure(int): string)|null $schoolNamesOf user id → school names
     */
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CustomRoleService $roles,
        private readonly BuiltInRoleAddonCleanup $cleanup,
        private readonly DefinitionRegistry $builtInRoles,
        private readonly RoleStore $store,
        private readonly AddonCapabilityAssignmentGateway $addonAssignments,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly CurrentAccountProvider $accounts,
        private readonly Authorization $permissions,
        private readonly WordPressUserGateway $users,
        private readonly ?Closure $schoolNamesOf = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        $operator = $this->roles->isOperator($actor);
        $tab = $request->queryString('tab');
        if (! isset(self::TABS[$tab])) {
            $tab = 'custom';
        }
        $customRoles = $this->roles->customRoles();
        $templates = $this->roles->templates();
        $counts = [
            'custom' => count($customRoles) + 2,
            'builtin' => count($this->builtInRoleDefinitions()),
            'templates' => count($templates) + 2,
        ];

        $actions = '';
        if ($operator) {
            $actions .= '<a class="ojp-button ojp-button--primary" href="/oj-console/roles/edit">새 역할</a>';
        }
        if ($this->permissions->can($actor, 'oj_manage_roles')) {
            $actions .= '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
                . $this->security->hiddenFields('oj_console_sync_role_presets')
                . '<button class="ojp-button" type="submit">역할 동기화</button></form>';
        }
        $header = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">사용자</p>'
            . '<h1>역할과 권한</h1><p>역할은 직무, 권한은 기능입니다. 한 사람이 역할 여러 개를 가질 수 있고, 학교 소속이 그 범위를 정합니다.</p></div>'
            . ($actions !== '' ? '<div class="ojp-heading-actions">' . $actions . '</div>' : '')
            . '</header>';

        $nav = '<nav class="ojp-tabs ojp-role-tabs" aria-label="역할 보기">';
        foreach (self::TABS as $key => $label) {
            $current = $key === $tab;
            $nav .= '<a class="ojp-tab' . ($current ? ' is-active' : '') . '" href="/oj-console/roles?tab=' . $key . '"'
                . ($current ? ' aria-current="page"' : '') . '>' . $label
                . ' <span class="ojp-role-tabs__count">' . $counts[$key] . '</span></a>';
        }
        $nav .= '</nav>';

        $body = match ($tab) {
            'builtin' => $this->renderBuiltIn(),
            'templates' => $this->renderTemplates($templates, $operator),
            default => $this->renderCustom($customRoles, $operator)
                . ($operator ? $this->renderAddonCapabilitySection($request->queryString('role'))
                    : '<div class="ojp-notice ojp-notice--info" role="status"><p>역할 만들기·고치기와 애드온 권한은 사이트 운영자만 바꿉니다.'
                        . ' 사람에게 역할을 주려면 사용자 목록에서 그 사람의 역할 화면을 여세요.</p></div>'),
        };

        return $this->pages->respond(
            '역할과 권한',
            $header . $this->renderLeftoverNotice($operator) . $nav . $body,
            'users.roles',
            $request
        );
    }

    /** @param list<CustomRole> $customRoles */
    private function renderCustom(array $customRoles, bool $operator): string
    {
        $rows = '';
        foreach ($customRoles as $role) {
            $levels = array_filter($role->addonLevels(), static fn (array $l): bool => $l['participate'] || $l['teacher'] !== 'none');
            $name = $operator
                ? '<a class="ojp-table-title" href="/oj-console/roles/edit?role=' . rawurlencode($role->key()) . '">' . $this->escape($role->label()) . '</a>'
                : $this->escape($role->label());
            $rows .= '<tr><th scope="row">' . $name . '</th>'
                . '<td>' . $this->escape($role->description()) . '</td>'
                . '<td>' . (count($role->ojCapabilities()) + count($levels)) . '</td>'
                . '<td>' . $this->store->countHolders($role->key()) . '명</td>'
                . '<td>' . $this->scopeTag($this->reachOf($role)) . '</td></tr>';
        }
        foreach (['subscriber' => ['학생', '학습자(subscriber) · 수업용 애드온 참여'], 'administrator' => ['사이트 운영자', '관리자(administrator) · 전체 설정, 학교 관리, 역할 만들기, 애드온 관리']] as $key => [$label, $description]) {
            $rows .= '<tr><th scope="row">' . ($operator
                    ? '<a class="ojp-table-title" href="/oj-console/roles?role=' . $key . '#addon-capabilities">' . $label . '</a>'
                    : $label)
                . ' <span class="ojp-status-badge">고정</span></th>'
                . '<td>' . $description . '</td><td>' . ($key === 'administrator' ? '전체' : '애드온 참여') . '</td>'
                . '<td>' . $this->store->countHolders($key) . '명</td>'
                . '<td>' . $this->scopeTag($key === 'administrator' ? CustomRoleService::SCOPE_SITE : CustomRoleService::SCOPE_SCHOOL) . '</td></tr>';
        }
        $empty = $customRoles === []
            ? '<p class="ojp-muted">아직 만든 역할이 없습니다. ' . ($operator ? '<a class="ojp-action-link" href="/oj-console/roles?tab=templates">추천 견본</a>으로 교사 역할부터 만들어 보세요.' : '') . '</p>'
            : '';

        return '<section class="ojp-section" aria-labelledby="custom-roles"><div class="ojp-section-heading"><div><h2 id="custom-roles">운영 역할</h2>'
            . '<p>사이트 운영자가 필요한 권한만 담아 만든 역할입니다. 범위는 권한이 미치는 곳입니다.</p></div>'
            . ($operator ? '<a class="ojp-button ojp-button--tinted" href="/oj-console/roles/migrate">한 번에 정리해 옮기기</a>' : '')
            . '</div>'
            . $empty
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th scope="col">역할</th><th scope="col">설명</th>'
            . '<th scope="col">권한</th><th scope="col">사람</th><th scope="col">범위</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }

    private function renderBuiltIn(): string
    {
        $leftover = [];
        foreach ($this->cleanup->leftovers() as $item) {
            $leftover[$item['role']] = true;
        }
        $rows = '';
        foreach ($this->builtInRoleDefinitions() as $role) {
            $rows .= '<tr><th scope="row">' . $this->escape($role->label()) . '</th><td><code>' . $this->escape($role->key()) . '</code></td>'
                . '<td>' . count($role->capabilities()) . '</td><td>' . $this->store->countHolders($role->key()) . '명</td>'
                . '<td><span class="ojp-status-badge" aria-label="잠금">잠금</span>'
                . (isset($leftover[$role->key()]) ? ' <span class="ojp-status-badge ojp-status-badge--warning">애드온 권한 남음</span>' : '')
                . '</td></tr>';
        }

        return '<section class="ojp-section" aria-labelledby="builtin-roles"><div class="ojp-section-heading"><div><h2 id="builtin-roles">기본 업무 역할</h2>'
            . '<p>OJ 업무 역할은 원래 뜻 그대로 잠겨 있습니다. 권한을 붙이거나 뗄 수 없고 사람에게 배정만 합니다.'
            . ' 애드온 권한이 필요하면 운영 역할을 새로 만드세요.</p></div></div>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th scope="col">역할</th><th scope="col">키</th>'
            . '<th scope="col">권한</th><th scope="col">사람</th><th scope="col">상태</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }

    /** @param array<string, array{label: string, description: string}> $templates */
    private function renderTemplates(array $templates, bool $operator): string
    {
        $cards = '';
        foreach ($templates as $key => $template) {
            $draft = $this->roles->templateDraft($key);
            $levels = array_filter($draft['addons'] ?? [], static fn (array $l): bool => $l['participate'] || $l['teacher'] !== 'none');
            $cards .= '<li class="ojp-role-card"><div><h3>' . $this->escape($template['label']) . '</h3>'
                . '<p>' . $this->escape($template['description']) . '</p>'
                . '<p class="ojp-role-card__meta">권한 ' . (count($draft['capabilities'] ?? []) + count($levels)) . ' · ' . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . '</p></div>'
                . ($operator ? '<a class="ojp-button ojp-button--tinted" href="/oj-console/roles/edit?template=' . rawurlencode($key) . '">이 견본으로 시작</a>' : '')
                . '</li>';
        }
        foreach ([
            'subscriber' => ['학생', 'WordPress 학습자(subscriber)를 그대로 학생 역할로 씁니다. 수업용 애드온은 참여 단계만 받습니다.', CustomRoleService::SCOPE_SCHOOL],
            'administrator' => ['사이트 운영자', '관리자(administrator)입니다. 전체 설정, 학교 관리, 역할 만들기, 애드온 관리 단계를 맡습니다.', CustomRoleService::SCOPE_SITE],
        ] as $key => [$label, $description, $scope]) {
            $cards .= '<li class="ojp-role-card"><div><h3>' . $label . ' <span class="ojp-status-badge">고정</span></h3><p>' . $description . '</p>'
                . '<p class="ojp-role-card__meta">' . $this->scopeTag($scope) . '</p></div>'
                . ($operator ? '<a class="ojp-button" href="/oj-console/roles?role=' . $key . '#addon-capabilities">애드온 단계 보기</a>' : '')
                . '</li>';
        }

        return '<section class="ojp-section" aria-labelledby="role-templates"><div class="ojp-section-heading"><div><h2 id="role-templates">추천 견본</h2>'
            . '<p>견본으로 시작하면 편집 화면이 미리 채워집니다. 저장하기 전에는 아무것도 만들어지지 않습니다.</p></div></div>'
            . '<ul class="ojp-role-cards">' . $cards . '</ul></section>';
    }

    /**
     * D-014: built-in roles that still carry addon capabilities, who holds
     * them, and the operator's 정리 button.
     */
    private function renderLeftoverNotice(bool $operator): string
    {
        $leftovers = $this->cleanup->leftovers();
        if ($leftovers === []) {
            return '';
        }
        $groups = [...$this->roles->addonGroups(), ...$this->roles->inactiveAddonGroups()];
        $items = '';
        foreach ($leftovers as $leftover) {
            $users = '';
            if ($leftover['holders'] > 0) {
                $names = [];
                foreach ($this->users->findMany($this->store->holderIds($leftover['role'], self::NOTICE_USERS)) as $identity) {
                    $school = $this->schoolNamesOf !== null ? ($this->schoolNamesOf)($identity->userId()) : '';
                    $names[] = '<a class="ojp-action-link" href="/oj-console/users/' . $identity->userId() . '/roles">' . $this->escape($identity->displayName()) . '</a>'
                        . ' (' . $this->escape($identity->userLogin()) . ($school !== '' ? ' · ' . $this->escape($school) : '') . ')';
                }
                $more = $leftover['holders'] - count($names);
                $users = '<br>담당자 ' . $leftover['holders'] . '명: ' . implode(', ', $names) . ($more > 0 ? ' 외 ' . $more . '명' : '');
            } else {
                $users = '<br>담당자 없음';
            }
            $items .= '<li><strong>' . $this->escape($leftover['label']) . '</strong> · '
                . $this->escape($this->describeAddonCapabilities($leftover['capabilities'], $groups)) . $users . '</li>';
        }

        return '<div class="ojp-notice ojp-notice--warning ojp-role-leftovers" role="status">'
            . '<p><strong>애드온 권한이 남아 있는 기본 업무 역할 ' . count($leftovers) . '개</strong></p>'
            . '<p>기본 업무 역할은 원래 OJ 권한만 가집니다. 아래 사람들에게 먼저 알맞은 운영 역할(예: 추천 견본의 교사)을 준 다음 정리하세요.'
            . ' 정리하면 기본 업무 역할에서 애드온 권한을 모두 빼고 변경 기록에 남깁니다.</p>'
            . '<ul>' . $items . '</ul>'
            . ($operator
                ? '<p>사람마다 알맞은 운영 역할을 미리 보고 한 번에 옮기려면 <a href="/oj-console/roles/migrate">한 번에 정리해 옮기기</a>를 쓰세요.'
                    . ' 적용하기 전에는 아무것도 바뀌지 않고, 적용하면 이 정리도 함께 합니다.</p>'
                    . '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
                    . $this->security->hiddenFields('oj_cleanup_builtin_role_addons')
                    . '<button class="ojp-button ojp-button--danger" type="submit"'
                    . ' data-ojp-confirm="기본 업무 역할 ' . count($leftovers) . '개에서 애드온 권한을 모두 뺄까요? 위 사람들은 다른 역할로 받은 애드온 권한만 남습니다.">정리</button></form>'
                : '<p>정리는 사이트 운영자만 할 수 있습니다.</p>')
            . '</div>';
    }

    /**
     * @param list<string> $capabilities
     * @param list<AddonPermissionGroup> $groups
     */
    private function describeAddonCapabilities(array $capabilities, array $groups): string
    {
        $parts = [];
        $named = [];
        foreach ($groups as $group) {
            $levels = [];
            foreach ([AddonPermissionGroup::PARTICIPATE => '참여', AddonPermissionGroup::OPERATE => '운영', AddonPermissionGroup::ADMIN => '관리'] as $level => $label) {
                $held = array_intersect($group->capabilities($level), $capabilities);
                if ($held !== []) {
                    $levels[] = $label;
                    foreach ($held as $capability) {
                        $named[$capability] = true;
                    }
                }
            }
            if ($levels !== []) {
                $parts[] = $group->label() . ' ' . implode('·', $levels);
            }
        }
        $unknown = count(array_diff($capabilities, array_keys($named)));
        if ($unknown > 0) {
            $parts[] = '지워진 애드온 권한 ' . $unknown . '개';
        }

        return implode(', ', $parts);
    }

    /**
     * D-012/D-014: the addon permission table for administrator, subscriber
     * and custom roles. Built-in job roles are not offered.
     */
    private function renderAddonCapabilitySection(string $selectedRole): string
    {
        $groups = $this->roles->addonGroups();
        if ($groups === []) {
            return '';
        }

        $roleColumns = $this->roles->addonPickerRoles();
        if (! isset($roleColumns[$selectedRole])) {
            $selectedRole = (string) array_key_first($roleColumns);
        }
        $consoleRole = $selectedRole !== 'subscriber';

        $options = '';
        foreach ($roleColumns as $key => $label) {
            $options .= '<option value="' . $this->escape($key) . '"' . ($key === $selectedRole ? ' selected' : '') . '>'
                . $this->escape($label) . '</option>';
        }
        $picker = '<form class="ojp-addon-permission-role" method="get" action="/oj-console/roles">'
            . '<label class="ojp-field"><span>역할</span><select class="ojp-select" name="role">' . $options . '</select></label>'
            . '<button class="ojp-button ojp-button--tinted" type="submit">이 역할 보기</button></form>';

        $rows = '';
        foreach ($groups as $group) {
            $held = [];
            foreach ($group->allCapabilities() as $capability) {
                if (in_array($selectedRole, $this->addonAssignments->rolesGrantedTo($capability), true)) {
                    $held[] = $capability;
                }
            }
            $levels = $this->roles->levelsHeld($group, $held);
            $participate = $group->has(AddonPermissionGroup::PARTICIPATE);

            $key = $this->escape($group->key());
            $participateCell = $participate
                ? '<label class="ojp-check"><input type="checkbox" name="participate[' . $key . ']" value="1"'
                    . ($levels['participate'] ? ' checked' : '') . '><span>참여</span></label>'
                : '<span class="ojp-muted">없음</span>';

            $teacherCell = '<span class="ojp-muted">콘솔을 쓰지 않는 역할</span>';
            if ($consoleRole && ($group->has(AddonPermissionGroup::OPERATE) || $group->has(AddonPermissionGroup::ADMIN))) {
                $teacherCell = $this->teacherSelect($group, $levels['teacher']);
            } elseif ($consoleRole) {
                $teacherCell = '<span class="ojp-muted">없음</span>';
            }

            $rows .= '<tr><th scope="row">' . $this->escape($group->label())
                . ($levels['partial'] ? ' <span class="ojp-status-badge ojp-status-badge--warning">일부만 부여됨</span>' : '')
                . '</th><td data-label="학생 기능">' . $participateCell . '</td><td data-label="교사 기능">' . $teacherCell . '</td></tr>';
        }

        return '<section class="ojp-section" aria-labelledby="addon-capabilities">'
            . '<div class="ojp-section-heading"><div><h2 id="addon-capabilities">애드온 권한</h2>'
            . '<p>애드온 권한은 여기와 역할 편집 화면에서 준 것만 유효합니다. 사이트 관리자도 자동으로 받지 않으며,'
            . ' 새로 설치한 애드온은 모든 역할이 "없음"으로 시작합니다. 기본 업무 역할에는 줄 수 없습니다.'
            . ' 참여는 학생 화면(' . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . '), 운영은 교사 화면('
            . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . '), 관리는 설정과 사이트 전체 작업(' . $this->scopeTag(CustomRoleService::SCOPE_SITE) . ')을 엽니다.</p></div></div>'
            . $picker
            . '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_save_addon_capability_assignments')
            . '<input type="hidden" name="role" value="' . $this->escape($selectedRole) . '">'
            . '<div class="ojp-table-wrap"><table class="ojp-table ojp-role-addon-table"><thead><tr>'
            . '<th scope="col">애드온</th><th scope="col">학생 기능</th><th scope="col">교사 기능</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<div class="ojp-command-group">'
            . '<button class="ojp-button ojp-button--primary" type="submit">'
            . $this->escape($roleColumns[$selectedRole]) . ' 권한 저장</button>'
            . '</div></form>'
            . $this->renderOutsideGrants()
            . '</section>';
    }

    private function teacherSelect(AddonPermissionGroup $group, string $selected): string
    {
        $choices = ['none' => '없음'];
        if ($group->has(AddonPermissionGroup::OPERATE)) {
            $choices[AddonPermissionGroup::OPERATE] = '운영';
        }
        if ($group->has(AddonPermissionGroup::ADMIN)) {
            $choices[AddonPermissionGroup::ADMIN] = '관리 (운영 포함)';
        }
        $html = '<select class="ojp-select" name="teacher[' . $this->escape($group->key()) . ']" aria-label="'
            . $this->escape($group->label()) . ' 교사 기능">';
        foreach ($choices as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($value === $selected ? ' selected' : '') . '>' . $label . '</option>';
        }

        return $html . '</select>';
    }

    private function renderOutsideGrants(): string
    {
        $outside = $this->addonAssignments->grantsOutsideScreen(
            $this->roles->managedRoleKeys(),
            $this->roles->registeredAddonCapabilities()
        );
        if ($outside === []) {
            return '';
        }
        $reasons = [
            'unlisted_role' => '이 화면에 없는 역할',
            'user' => '사용자 개별 부여',
            'orphan' => '지워졌거나 알 수 없는 애드온',
        ];
        $items = '';
        foreach ($outside as $grant) {
            $items .= '<li><strong>' . $this->escape($grant['targetLabel']) . '</strong> · <code>'
                . $this->escape($grant['capability']) . '</code> · '
                . $this->escape($reasons[$grant['reason']] ?? $grant['reason']) . '</li>';
        }

        return '<div class="ojp-notice ojp-notice--warning" role="status">'
            . '<p><strong>화면 밖에서 부여된 애드온 권한 ' . count($outside) . '건</strong></p>'
            . '<p>이 화면에서 관리할 수 없는 권한입니다. 정리하면 모두 회수합니다.'
            . ' 꺼 둔 애드온의 권한은 여기에 나오지 않고 그대로 남습니다.</p>'
            . '<ul>' . $items . '</ul>'
            . '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_cleanup_addon_capability_grants')
            . '<button class="ojp-button ojp-button--danger" type="submit"'
            . ' data-ojp-confirm="화면 밖 애드온 권한 ' . count($outside) . '건을 회수할까요?">모두 회수</button>'
            . '</form></div>';
    }

    private function reachOf(CustomRole $role): string
    {
        foreach ($this->roles->selectableCapabilities() as $definition) {
            if (in_array($definition->key(), $role->ojCapabilities(), true) && $this->roles->scopeOf($definition) === CustomRoleService::SCOPE_SITE) {
                return CustomRoleService::SCOPE_SITE;
            }
        }
        foreach ($role->addonLevels() as $levels) {
            if ($levels['teacher'] === AddonPermissionGroup::ADMIN) {
                return CustomRoleService::SCOPE_SITE;
            }
        }

        return CustomRoleService::SCOPE_SCHOOL;
    }

    /** @return list<RoleDefinition> */
    private function builtInRoleDefinitions(): array
    {
        return array_values(array_filter($this->builtInRoles->all(), static fn ($role): bool => $role instanceof RoleDefinition));
    }

    private function scopeTag(string $scope): string
    {
        return $scope === CustomRoleService::SCOPE_SCHOOL
            ? '<span class="ojp-scope-tag ojp-scope-tag--school">학교</span>'
            : '<span class="ojp-scope-tag ojp-scope-tag--site">사이트 전체</span>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
