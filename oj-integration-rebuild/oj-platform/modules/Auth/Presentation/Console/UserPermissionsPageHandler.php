<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserDirectoryService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserPermissionSourceService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;

/**
 * D-014 화면 3: 사용자 상세 › 권한 — every capability the person actually
 * has, where it comes from and where it applies. Read-only; reachable for
 * people the actor may manage (same rule as the user detail page).
 */
final class UserPermissionsPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly UserDirectoryService $directory,
        private readonly CurrentAccountProvider $accounts,
        private readonly Authorization $permissions,
        private readonly UserPermissionSourceService $sources
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $value = $route->parameters()['user_id'] ?? '';
        $userId = preg_match('/^\d+$/', $value) === 1 ? (int) $value : 0;
        $actorUserId = $this->accounts->current()->identity()?->userId() ?? 0;
        $managed = $this->directory->findFor($actorUserId, $userId);
        if ($managed === null) {
            return $this->pages->respond(
                '사용자 없음',
                '<div class="ojp-empty-state"><p>사용자를 찾을 수 없습니다.</p></div>',
                'users.index',
                $request,
                404
            );
        }
        $identity = $managed->identity();
        $view = $this->sources->describe($identity);

        $back = $this->permissions->can($actorUserId, 'oj_manage_users')
            ? '<a class="ojp-back-link" href="/oj-console/users/' . $userId . '">‹ ' . $this->escape($identity->displayName()) . '</a>'
            : '<a class="ojp-back-link" href="/oj-console/users">‹ 사용자 목록</a>';
        $commands = $this->permissions->can($actorUserId, 'oj_manage_roles')
            ? '<div class="ojp-heading-actions"><a class="ojp-button" href="/oj-console/users/' . $userId . '/roles">역할 바꾸기</a></div>'
            : '';
        $schools = [];
        foreach ($view['schools'] as $school) {
            $schools[] = $this->escape($school['name']) . ($school['role'] !== '' ? ' (' . $this->escape($school['role']) . ')' : '');
        }
        $header = '<header class="ojp-page-header"><div>' . $back
            . '<p class="ojp-eyebrow">사용자 › 권한</p><h1>' . $this->escape($identity->displayName()) . '</h1>'
            . '<p>역할: ' . ($view['roles'] === [] ? '없음' : $this->escape(implode(', ', $view['roles'])))
            . ' · 학교: ' . implode(', ', $schools) . '</p></div>' . $commands . '</header>';

        $intro = '<p class="ojp-muted">같은 권한이 여러 역할에서 오면 모두 표시합니다. 역할을 하나 빼도 권한이 남는 이유를 여기서 확인합니다.'
            . ' 범위가 학교인 권한은 표시한 학교 안에서만 쓰입니다. 꺼진 기능·애드온의 권한은 꺼짐으로 표시하며 지금은 효과가 없습니다.</p>';

        $sections = '';
        foreach ($view['groups'] as $index => $group) {
            $rows = '';
            foreach ($group['rows'] as $row) {
                $risk = match ($row['risk']) {
                    'destructive' => ' <span class="ojp-risk-tag ojp-risk-tag--destructive">되돌릴 수 없음</span>',
                    'sensitive' => ' <span class="ojp-risk-tag">민감</span>',
                    default => '',
                };
                $rows .= $this->row($row['label'], $risk, $row['sources'], $row['scope'], $row['where']);
            }
            $sections .= $this->table('user-permission-group-' . $index, $group['label'], $group['off'], $rows);
        }
        foreach ($view['addons'] as $index => $addon) {
            $rows = '';
            foreach ($addon['rows'] as $row) {
                $rows .= $this->row(
                    $addon['label'] . ' ' . $row['label'],
                    $row['partial'] ? ' <span class="ojp-risk-tag" title="이 단계의 권한 중 일부만 있습니다">일부만</span>' : '',
                    $row['sources'],
                    $row['scope'],
                    $row['where']
                );
            }
            $sections .= $this->table('user-permission-addon-' . $index, '애드온 · ' . $addon['label'], $addon['off'], $rows);
        }
        if ($sections === '') {
            $sections = '<div class="ojp-empty-state"><p>콘솔·관리 권한이 없습니다. 학생 화면만 씁니다.</p></div>';
        }

        $response = $this->pages->respond(
            $identity->displayName() . ' 권한',
            $header . '<section class="ojp-section" aria-label="실제 권한">' . $intro . $sections . '</section>',
            'users.index',
            $request
        );

        return new HttpResponse($response->status(), array_replace($response->headers(), [
            'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow',
        ]), $response->body());
    }

    /** @param list<string> $sources */
    private function row(string $label, string $tagsHtml, array $sources, string $scope, string $where): string
    {
        $sourceItems = '';
        foreach ($sources as $source) {
            $sourceItems .= '<li>' . $this->escape($source) . '</li>';
        }

        return '<tr><th scope="row">' . $this->escape($label) . $tagsHtml . '</th>'
            . '<td data-label="어디서 왔나"><ul class="ojp-permission-sources">' . $sourceItems . '</ul></td>'
            . '<td data-label="범위">' . $this->scopeTag($scope) . ' <span class="ojp-permission-where">' . $this->escape($where) . '</span></td></tr>';
    }

    private function table(string $id, string $label, bool $off, string $rows): string
    {
        return '<div class="ojp-user-permission-group' . ($off ? ' is-off' : '') . '"><h2 id="' . $id . '">' . $this->escape($label)
            . ($off ? ' <span class="ojp-off-tag" title="꺼져 있어 지금은 효과가 없습니다">꺼짐</span>' : '') . '</h2>'
            . '<div class="ojp-table-wrap"><table class="ojp-table ojp-role-addon-table ojp-user-permission-table" aria-labelledby="' . $id . '">'
            . '<thead><tr><th scope="col">권한</th><th scope="col">어디서 왔나</th><th scope="col">범위</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div></div>';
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
