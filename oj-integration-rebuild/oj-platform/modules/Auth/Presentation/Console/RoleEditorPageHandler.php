<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use Closure;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;

/**
 * D-014 화면 2: make or change one custom role — name and description, OJ
 * capabilities grouped by feature with where each applies (학교 / 사이트
 * 전체), per addon 참여 and a teacher level, and who holds the role.
 * `?template=` starts from a recommended template; nothing is stored until
 * the operator saves.
 */
final class RoleEditorPageHandler implements RouteHandler
{
    private const HOLDERS_SHOWN = 30;

    /**
     * @param (Closure(string): bool)|null $featureEnabled platform feature key → on
     * @param (Closure(int): string)|null $schoolNamesOf user id → school names
     */
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CustomRoleService $roles,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly WordPressUserGateway $users,
        private readonly ?Closure $featureEnabled = null,
        private readonly ?Closure $schoolNamesOf = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $back = '<a class="ojp-back-link" href="/oj-console/roles">‹ 역할과 권한</a>';
        $roleKey = $request->queryString('role');
        $templateKey = $request->queryString('template');

        if ($roleKey !== '' && ($this->roles->isBuiltIn($roleKey) || in_array($roleKey, ['administrator', 'subscriber'], true))) {
            return $this->pages->respond('역할 편집', '<header class="ojp-page-header"><div>' . $back
                . '<h1>바꿀 수 없는 역할입니다</h1><p>기본 업무 역할과 학생·사이트 운영자 역할은 이 화면에서 고치지 않습니다.'
                . ' 학생·사이트 운영자의 애드온 단계는 역할과 권한 화면에서 고릅니다.</p></div></header>', 'users.roles', $request, 403);
        }

        $role = $roleKey !== '' ? $this->roles->find($roleKey) : null;
        if ($roleKey !== '' && $role === null) {
            return $this->pages->respond('역할 편집', '<header class="ojp-page-header"><div>' . $back
                . '<h1>역할을 찾지 못했습니다</h1></div></header>', 'users.roles', $request, 404);
        }
        $draft = $role === null && $templateKey !== '' ? $this->roles->templateDraft($templateKey) : null;
        if ($role === null && $templateKey !== '' && $draft === null) {
            $templateKey = '';
        }

        $label = $role?->label() ?? ($draft['label'] ?? '');
        $description = $role?->description() ?? ($draft['description'] ?? '');
        $chosen = array_fill_keys($role?->ojCapabilities() ?? ($draft['capabilities'] ?? []), true);
        $addonLevels = $role?->addonLevels() ?? ($draft['addons'] ?? []);

        $eyebrow = $role !== null ? '운영 역할' : ($draft !== null ? '견본으로 새 역할: ' . $draft['label'] : '새 역할');
        $header = '<header class="ojp-page-header"><div>' . $back
            . '<p class="ojp-eyebrow">' . $this->escape($eyebrow) . '</p>'
            . '<h1>' . $this->escape($role?->label() ?? '새 역할') . '</h1>'
            . ($draft !== null ? '<p>견본 내용으로 채웠습니다. 저장하기 전에는 아무것도 만들어지지 않습니다.</p>' : '')
            . '</div><div class="ojp-heading-actions"><button class="ojp-button ojp-button--primary" type="submit" form="role-editor-form">'
            . ($role !== null ? '저장' : '역할 만들기') . '</button></div></header>';

        $form = '<form id="role-editor-form" class="ojp-role-editor" method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_save_custom_role')
            . '<input type="hidden" name="role" value="' . $this->escape($role?->key() ?? '') . '">'
            . '<input type="hidden" name="template" value="' . $this->escape($role === null ? $templateKey : '') . '">'
            . $this->renderBasics($label, $description)
            . $this->renderCapabilities($chosen)
            . $this->renderAddons($addonLevels, $role?->capabilities() ?? [])
            . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">'
            . ($role !== null ? '저장' : '역할 만들기') . '</button>'
            . '<a class="ojp-button" href="/oj-console/roles">취소</a></div>'
            . '</form>';

        $holders = $role !== null ? $this->renderHolders($role->key()) : '';

        return $this->pages->respond($role?->label() ?? '새 역할', $header . $form . $holders, 'users.roles', $request);
    }

    private function renderBasics(string $label, string $description): string
    {
        return '<section class="ojp-section" aria-labelledby="role-basics"><div class="ojp-section-heading"><div><h2 id="role-basics">이름·설명</h2></div></div>'
            . '<label class="ojp-field"><span>이름</span><input class="ojp-input" name="label" maxlength="60" required value="' . $this->escape($label) . '"></label>'
            . '<label class="ojp-field"><span>설명</span><input class="ojp-input" name="description" maxlength="200" value="' . $this->escape($description) . '"'
            . ' placeholder="이 역할이 맡는 일을 짧게 적습니다"></label></section>';
    }

    /** @param array<string, true> $chosen */
    private function renderCapabilities(array $chosen): string
    {
        $groups = '';
        foreach ($this->roles->capabilityGroups() as $group) {
            $off = $this->featureEnabled !== null && ! ($this->featureEnabled)($group['key']);
            $checks = '';
            $selected = 0;
            foreach ($group['capabilities'] as $item) {
                $definition = $item['definition'];
                $isChosen = isset($chosen[$definition->key()]);
                $selected += $isChosen ? 1 : 0;
                $risk = match ($definition->risk()) {
                    'destructive' => '<span class="ojp-risk-tag ojp-risk-tag--destructive">되돌릴 수 없음</span>',
                    'sensitive' => '<span class="ojp-risk-tag">민감</span>',
                    default => '',
                };
                $scope = $item['scope'] !== $group['scope'] ? ' ' . $this->scopeTag($item['scope']) : '';
                $checks .= '<label class="ojp-check' . ($definition->risk() === 'destructive' ? ' ojp-check--danger' : '') . '">'
                    . '<input type="checkbox" name="capabilities[]" value="' . $this->escape($definition->key()) . '"' . ($isChosen ? ' checked' : '') . '>'
                    . '<span><strong>' . $this->escape($definition->label()) . '</strong>'
                    . ($risk . $scope !== '' ? '<small>' . $risk . $scope . '</small>' : '') . '</span></label>';
            }
            $id = 'role-group-' . $this->escape($group['key']);
            $groups .= '<details class="ojp-disclosure ojp-role-group' . ($off ? ' is-off' : '') . '"' . ($selected > 0 ? ' open' : '') . '>'
                . '<summary><span class="ojp-role-group__name" id="' . $id . '">' . $this->escape($group['label']) . '</span> '
                . $this->scopeTag($group['scope'])
                . ($off ? ' <span class="ojp-off-tag" title="이 기능이 꺼져 있어 권한이 지금은 효과가 없습니다">꺼짐</span>' : '')
                . ' <span class="ojp-role-group__count">' . $selected . '/' . count($group['capabilities']) . '</span></summary>'
                . '<div class="ojp-check-grid" role="group" aria-labelledby="' . $id . '">' . $checks . '</div></details>';
        }

        return '<section class="ojp-section" aria-labelledby="role-capabilities"><div class="ojp-section-heading"><div><h2 id="role-capabilities">OJ 기능</h2>'
            . '<p>묶음을 펼쳐 세부 권한을 고릅니다. 콘솔 접근은 OJ 기능이나 운영·관리 단계가 하나라도 있으면 자동으로 포함됩니다.'
            . ' 학교와 학교 관리자 관리는 역할에 넣을 수 없습니다(사이트 운영자는 관리자 역할로 둡니다).'
            . ' 꺼진 기능의 권한은 저장되지만 기능을 켤 때까지 효과가 없습니다.</p></div></div>'
            . $groups . '</section>';
    }

    /**
     * @param array<string, array{participate: bool, teacher: string}> $levels
     * @param list<string> $held the role's current capabilities
     */
    private function renderAddons(array $levels, array $held): string
    {
        $rows = '';
        foreach ($this->roles->addonGroups() as $group) {
            $key = $this->escape($group->key());
            $current = $levels[$group->key()] ?? ['participate' => false, 'teacher' => 'none'];
            $participate = $group->has(AddonPermissionGroup::PARTICIPATE)
                ? '<label class="ojp-check"><input type="checkbox" name="participate[' . $key . ']" value="1"' . ($current['participate'] ? ' checked' : '') . '>'
                    . '<span>참여 ' . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . '</span></label>'
                : '<span class="ojp-muted">없음</span>';
            $teacher = '<span class="ojp-muted">없음</span>';
            if ($group->has(AddonPermissionGroup::OPERATE) || $group->has(AddonPermissionGroup::ADMIN)) {
                $choices = ['none' => '없음'];
                if ($group->has(AddonPermissionGroup::OPERATE)) {
                    $choices[AddonPermissionGroup::OPERATE] = '운영 (학교)';
                }
                if ($group->has(AddonPermissionGroup::ADMIN)) {
                    $choices[AddonPermissionGroup::ADMIN] = '관리 (운영 포함, 사이트 전체)';
                }
                $teacher = '<select class="ojp-select" name="teacher[' . $key . ']" aria-label="' . $this->escape($group->label()) . ' 교사 기능">';
                foreach ($choices as $value => $label) {
                    $teacher .= '<option value="' . $value . '"' . ($value === $current['teacher'] ? ' selected' : '') . '>' . $label . '</option>';
                }
                $teacher .= '</select>';
            }
            $rows .= '<tr><th scope="row">' . $this->escape($group->label()) . '</th><td data-label="학생 기능">' . $participate . '</td><td data-label="교사 기능">' . $teacher . '</td></tr>';
        }
        foreach ($this->roles->inactiveAddonGroups() as $group) {
            $current = $this->roles->levelsHeld($group, $held);
            $teacher = match ($current['teacher']) {
                AddonPermissionGroup::ADMIN => '관리',
                AddonPermissionGroup::OPERATE => '운영',
                default => '없음',
            };
            $rows .= '<tr class="is-off"><th scope="row">' . $this->escape($group->label())
                . ' <span class="ojp-off-tag" title="애드온이 꺼져 있어 권한이 지금은 효과가 없습니다">꺼짐</span></th>'
                . '<td data-label="학생 기능">' . ($current['participate'] ? '참여' : '<span class="ojp-muted">없음</span>') . '</td>'
                . '<td data-label="교사 기능">' . $teacher . '</td></tr>';
        }
        if ($rows === '') {
            return '<section class="ojp-section" aria-labelledby="role-addons"><div class="ojp-section-heading"><div><h2 id="role-addons">애드온</h2>'
                . '<p>설치된 애드온이 없습니다.</p></div></div></section>';
        }

        return '<section class="ojp-section" aria-labelledby="role-addons"><div class="ojp-section-heading"><div><h2 id="role-addons">애드온</h2>'
            . '<p>단계: 없음 · 참여(학생 화면, ' . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . ') · 운영(교사 화면, '
            . $this->scopeTag(CustomRoleService::SCOPE_SCHOOL) . ') · 관리(설정과 사이트 전체 작업, ' . $this->scopeTag(CustomRoleService::SCOPE_SITE) . ').'
            . ' 꺼 둔 애드온의 권한은 저장해도 그대로 남고, 애드온을 다시 켜면 효과가 돌아옵니다.</p></div></div>'
            . '<div class="ojp-table-wrap"><table class="ojp-table ojp-role-addon-table"><thead><tr><th scope="col">애드온</th><th scope="col">학생 기능</th>'
            . '<th scope="col">교사 기능</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }

    private function renderHolders(string $roleKey): string
    {
        $holders = $this->roles->holders($roleKey, self::HOLDERS_SHOWN);
        $items = '';
        foreach ($this->users->findMany($holders['ids']) as $identity) {
            $school = $this->schoolNamesOf !== null ? ($this->schoolNamesOf)($identity->userId()) : '';
            $items .= '<li><a class="ojp-table-title" href="/oj-console/users/' . $identity->userId() . '/roles">' . $this->escape($identity->displayName()) . '</a>'
                . ' <span class="ojp-muted">' . $this->escape($identity->userLogin()) . ($school !== '' ? ' · ' . $this->escape($school) : '') . '</span></li>';
        }
        $more = $holders['count'] - count($holders['ids']);
        $list = $items === '' ? '<p class="ojp-muted">아직 이 역할을 가진 사람이 없습니다.</p>'
            : '<ul class="ojp-role-holders">' . $items . '</ul>' . ($more > 0 ? '<p class="ojp-muted">외 ' . $more . '명</p>' : '');

        $delete = $holders['count'] > 0
            ? '<p class="ojp-muted">이 역할을 가진 사람이 ' . $holders['count'] . '명 있어 지울 수 없습니다. 먼저 그 사람들의 역할을 바꾸세요.</p>'
            : '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
                . $this->security->hiddenFields('oj_delete_custom_role')
                . '<input type="hidden" name="role" value="' . $this->escape($roleKey) . '">'
                . '<button class="ojp-button ojp-button--danger" type="submit" data-ojp-confirm="이 역할을 지울까요? 되돌릴 수 없습니다.">역할 지우기</button></form>';

        return '<section class="ojp-section" aria-labelledby="role-holders"><div class="ojp-section-heading"><div><h2 id="role-holders">이 역할을 가진 사람 '
            . $holders['count'] . '명</h2><p>사람 배정은 <a href="/oj-console/users">사용자</a>에서 각 사람의 역할 화면으로 합니다.'
            . ' 역할 관리자는 자기 학교 사람에게만 배정합니다.</p></div></div>'
            . $list . '<div class="ojp-command-group">' . $delete . '</div></section>';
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
