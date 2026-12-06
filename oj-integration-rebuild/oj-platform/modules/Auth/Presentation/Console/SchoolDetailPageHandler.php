<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolRoleGrantService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;

/** D-013: one school — its name, school admins, teachers and students. */
final class SchoolDetailPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly SchoolService $schools,
        private readonly WordPressUserGateway $users,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly ?SchoolRoleGrantService $roleGrants = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $schoolId = (int) ($route->parameters()['school_id'] ?? -1);
        $school = $schoolId >= 0 ? $this->schools->find($schoolId) : null;
        if ($school === null) {
            return $this->pages->respond('학교', '<header class="ojp-page-header"><div><a class="ojp-back-link" href="/oj-console/schools">‹ 학교</a>'
                . '<h1>학교를 찾지 못했습니다</h1></div></header>', 'users.schools', $request, 404);
        }
        $saved = $school->id() > 0;
        $action = $this->escape($this->actionUrls->actionUrl());

        $header = '<header class="ojp-page-header"><div><a class="ojp-back-link" href="/oj-console/schools">‹ 학교</a>'
            . '<p class="ojp-eyebrow">' . ($school->isDefault() ? '기본 학교' : '학교') . '</p>'
            . '<h1>' . $this->escape($school->name()) . '</h1>'
            . ($school->isDefault() ? '<p>어느 학교에도 배정되지 않은 사용자는 모두 이 학교에 속합니다.</p>' : '')
            . '</div></header>';

        $settings = '<section class="ojp-section" aria-labelledby="school-settings"><div class="ojp-section-heading"><div><h2 id="school-settings">학교 정보</h2></div></div>'
            . '<form method="post" action="' . $action . '">' . $this->security->hiddenFields('oj_school_save')
            . '<input type="hidden" name="school_id" value="' . ($saved ? $school->id() : -1) . '">'
            . '<label class="ojp-field"><span>학교 이름</span><input class="ojp-input" name="name" maxlength="200" required value="' . $this->escape($school->name()) . '"></label>'
            . ($school->isDefault() ? '<input type="hidden" name="status" value="active">'
                : '<label class="ojp-field"><span>상태</span><select class="ojp-select" name="status">'
                    . '<option value="active"' . ($school->isActive() ? ' selected' : '') . '>운영 중</option>'
                    . '<option value="closed"' . ($school->isActive() ? '' : ' selected') . '>닫힘</option></select></label>')
            . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">저장</button></div></form></section>';

        if (! $saved) {
            $members = '<div class="ojp-notice ojp-notice--info" role="status"><p>기본 학교 이름을 한 번 저장하면 학교 관리자와 교사를 배정할 수 있습니다.</p></div>';
        } else {
            $rows = '';
            $list = $this->schools->members($school->id());
            $identities = [];
            foreach ($this->users->findMany(array_map(static fn ($m) => $m->userId(), $list)) as $identity) {
                $identities[$identity->userId()] = $identity;
            }
            foreach ($list as $member) {
                $identity = $identities[$member->userId()] ?? null;
                $rows .= '<tr><td><label class="ojp-check"><input type="checkbox" name="user_ids[]" value="' . $member->userId() . '"><span>'
                    . $this->escape($identity?->displayName() ?? ('#' . $member->userId())) . '</span></label></td><td><code>'
                    . $this->escape($identity?->userLogin() ?? '') . '</code></td><td>' . $member->role()->label() . '</td></tr>';
            }
            $roleOptions = '';
            foreach (SchoolRole::cases() as $role) {
                $roleOptions .= '<option value="' . $role->value . '"' . ($role === SchoolRole::Teacher ? ' selected' : '') . '>' . $role->label() . '</option>';
            }
            $members = '<section class="ojp-section" aria-labelledby="school-members"><div class="ojp-section-heading"><div><h2 id="school-members">구성원</h2>'
                . '<p>학교 관리자는 사이트 운영자만 지정합니다. 학교 관리자로 지정하면 콘솔과 이 학교 사용자 관리(목록·추가·수정·비밀번호 재설정·가입 승인)가 열립니다. 수업·그룹·대회·문제와 애드온 권한은 역할(예: 학교 운영 담당)로 줍니다. 학생은 한 학교에만 속하므로, 학생으로 배정하면 다른 학교 소속에서 빠집니다.</p></div></div>'
                . '<form method="post" action="' . $action . '">' . $this->security->hiddenFields('oj_school_members_save')
                . '<input type="hidden" name="school_id" value="' . $school->id() . '"><input type="hidden" name="operation" value="assign">'
                . '<label class="ojp-field"><span>사용자 아이디 (한 줄에 하나)</span><textarea class="ojp-textarea" name="logins" rows="4" required></textarea></label>'
                . '<label class="ojp-field"><span>역할</span><select class="ojp-select" name="role">' . $roleOptions . '</select></label>'
                . $this->renderRoleGrant()
                . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">배정</button></div></form>'
                . ($rows === '' ? '<p class="ojp-empty-state">아직 배정된 사람이 없습니다.</p>'
                    : '<form method="post" action="' . $action . '">' . $this->security->hiddenFields('oj_school_members_save')
                        . '<input type="hidden" name="school_id" value="' . $school->id() . '"><input type="hidden" name="operation" value="remove">'
                        . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th scope="col">이름</th><th scope="col">아이디</th><th scope="col">역할</th></tr></thead>'
                        . '<tbody>' . $rows . '</tbody></table></div>'
                        . '<p class="ojp-muted">학교에서 빼도 역할은 그대로 남습니다. 다른 학교에도 속할 수 있기 때문입니다. 역할은 사용자의 역할 화면에서 뺍니다.</p>'
                        . '<div class="ojp-command-group"><button class="ojp-button ojp-button--danger" type="submit"'
                        . ' data-ojp-confirm="고른 사람을 이 학교에서 뺄까요? 학생은 기본 학교로 돌아갑니다. 역할은 그대로 남습니다.">고른 사람 빼기</button></div></form>')
                . '</section>';
        }

        return $this->pages->respond($school->name(), $header . $settings . $members, 'users.schools', $request);
    }

    /**
     * D-014: "역할도 함께 부여" for teacher and school admin assignments,
     * checked by default with the role made from the matching template.
     */
    private function renderRoleGrant(): string
    {
        if ($this->roleGrants === null) {
            return '';
        }
        $choices = $this->roleGrants->roleChoices();
        $rows = '';
        foreach ([SchoolRole::Teacher, SchoolRole::Admin] as $role) {
            $name = 'grant_' . $role->value;
            $label = $role === SchoolRole::Admin ? '학교 관리자로 배정할 때' : '교사로 배정할 때';
            $default = $this->roleGrants->defaultRoleFor($role);
            if ($default === null) {
                $template = (string) $this->roleGrants->templateKeyFor($role);
                $rows .= '<div class="ojp-school-role-grant__row"><label class="ojp-check"><input type="checkbox" name="' . $name . '" value="1" disabled>'
                    . '<span>' . $this->escape($label) . '</span></label>'
                    . '<span class="ojp-muted">' . $this->escape($this->roleGrants->templateLabelFor($role)) . ' 견본으로 만든 역할이 없습니다.</span>'
                    . '<a class="ojp-action-link" href="/oj-console/roles/edit?template=' . rawurlencode($template) . '">견본으로 역할 만들기</a></div>';
                continue;
            }
            $options = '';
            foreach ($choices as $key => $choice) {
                $options .= '<option value="' . $this->escape($key) . '"' . ($key === $default ? ' selected' : '') . '>' . $this->escape($choice) . '</option>';
            }
            $rows .= '<div class="ojp-school-role-grant__row"><label class="ojp-check"><input type="checkbox" name="' . $name . '" value="1" checked>'
                . '<span>' . $this->escape($label) . '</span></label>'
                . '<select class="ojp-select" name="' . $name . '_role" aria-label="' . $this->escape($label) . ' 함께 줄 역할">' . $options . '</select></div>';
        }

        return '<fieldset class="ojp-school-role-grant"><legend>역할도 함께 부여</legend>'
            . '<p class="ojp-muted">교사·학교 관리자로 배정하면서 운영 역할을 함께 줍니다. 그 사람의 다른 역할은 그대로 둡니다. 학생은 학습자 역할 그대로이고 역할을 주지 않습니다.</p>'
            . $rows . '</fieldset>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
