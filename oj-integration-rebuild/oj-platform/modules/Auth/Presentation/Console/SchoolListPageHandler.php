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
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;

/** D-013: 사용자 › 학교 — the schools on this site, for site operators. */
final class SchoolListPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly SchoolService $schools,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $counts = $this->schools->memberCounts();
        $rows = '';
        foreach ($this->schools->list() as $school) {
            $count = $counts[$school->id()] ?? [];
            $rows .= '<tr><th scope="row"><a class="ojp-table-title" href="/oj-console/schools/' . $school->id() . '">' . $this->escape($school->name()) . '</a>'
                . ($school->isDefault() ? ' <span class="ojp-status-badge ojp-status-badge--neutral">기본 학교</span>' : '')
                . ($school->isActive() ? '' : ' <span class="ojp-status-badge ojp-status-badge--warning">닫힘</span>')
                . '</th><td>' . (int) ($count['admin'] ?? 0) . '명</td><td>' . (int) ($count['teacher'] ?? 0) . '명</td><td>'
                . ($school->isDefault() ? '배정되지 않은 학생 모두' : (int) ($count['student'] ?? 0) . '명') . '</td></tr>';
        }

        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">사용자</p><h1>학교</h1>'
            . '<p>한 사이트를 여러 학교가 함께 씁니다. 학교를 만들고 학교 관리자·교사·학생을 배정합니다.'
            . ' 어느 학교에도 배정되지 않은 사용자는 기본 학교에 속합니다.</p></div></header>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th scope="col">학교</th><th scope="col">학교 관리자</th>'
            . '<th scope="col">교사</th><th scope="col">학생</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<section class="ojp-section" aria-labelledby="school-new"><div class="ojp-section-heading"><div><h2 id="school-new">학교 추가</h2></div></div>'
            . '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_school_save')
            . '<input type="hidden" name="school_id" value="0">'
            . '<label class="ojp-field"><span>학교 이름</span><input class="ojp-input" name="name" maxlength="200" required></label>'
            . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">학교 추가</button></div>'
            . '</form></section>';

        return $this->pages->respond('학교', $content, 'users.schools', $request);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
