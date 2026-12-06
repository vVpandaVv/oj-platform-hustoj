<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{RouteHandler,RouteMatch,HttpRequest,HttpResponse,ActionSecurity,ActionUrlProvider};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\{ProblemAccessPolicy,ProblemCategoryService};
use CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml;

final class ProblemCategoriesPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly ProblemAccessPolicy $access,
        private readonly ProblemCategoryService $categories,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly ProblemHtml $html
    ) {}

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        if (! $this->access->canManageCategories($actor)) {
            return $this->pages->respond('문제 카테고리', '<h1>카테고리를 관리할 권한이 없습니다.</h1>', 'problems.categories', $request, 403);
        }
        $tree = $this->categories->tree();
        $revision = $tree->revision();
        $parents = '<option value="">상위 없음 (1단계)</option>';
        $forms = '';
        $rows = '';
        foreach ($tree->all() as $category) {
            $start = $category->start();
            if ($category->parentStart() === null) {
                $parents .= '<option value="' . $start . '">' . $this->html->escape($category->label())
                    . ' (' . $this->html->escape($category->rangeLabel()) . ')</option>';
            }
            $formId = 'ojp-category-' . $start;
            $forms .= $this->formStart($revision, $formId)
                . '<input type="hidden" name="category_start" value="' . $start . '">'
                . '<input type="hidden" name="category_parent" value="' . ($category->parentStart() ?? '') . '"></form>';
            $rows .= '<tr><td><input class="ojp-input" name="category_label" form="' . $formId
                . '" aria-label="' . $start . '번 카테고리 이름" maxlength="191" required value="'
                . $this->html->escape($category->label()) . '"></td><td>'
                . $this->html->escape($category->parentStart() === null ? '1단계' : '2단계 · ' . $tree->find($category->parentStart())->label())
                . '</td><td data-label="시작 번호 묶음"><input class="ojp-input" name="category_starts" form="' . $formId
                . '" aria-label="' . $start . '번 카테고리 시작 번호 묶음" required maxlength="4096" value="'
                . $this->html->escape(implode(', ', $category->starts())) . '">'
                . '<span class="ojp-table-subvalue">' . $this->html->escape($category->rangeLabel())
                . '</span></td><td><div class="ojp-command-group">'
                . '<button class="ojp-button ojp-button--small" form="' . $formId . '" name="operation" value="save">저장</button>'
                . '<button class="ojp-button ojp-button--small ojp-button--danger" form="' . $formId
                . '" name="operation" value="delete" formnovalidate>분류 삭제</button></div></td></tr>';
        }
        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">문제</p><h1>카테고리</h1></div>'
            . '<span class="ojp-status-badge ojp-status-badge--neutral">' . count($tree->all()) . '개</span></header>'
            . '<section class="ojp-form-section"><h2>카테고리 추가</h2>' . $this->formStart($revision)
            . '<input type="hidden" name="operation" value="create"><div class="ojp-form-grid">'
            . '<label class="ojp-field"><span class="ojp-label">이름</span><input class="ojp-input" name="category_label" maxlength="191" required></label>'
            . '<label class="ojp-field"><span class="ojp-label">시작 번호 묶음</span><input class="ojp-input" type="text" name="category_starts" maxlength="4096" placeholder="1100, 1200" required></label>'
            . '<label class="ojp-field"><span class="ojp-label">상위 카테고리</span><select class="ojp-select" name="category_parent">' . $parents . '</select></label>'
            . '</div><p class="ojp-form-note">1000 → 1000~1999 · 1100, 1200 → 1100~1299 · 1100, 1300 → 1100~1199, 1300~1399</p>'
            . '<button class="ojp-button ojp-button--primary" type="submit">추가</button></form></section>'
            . $forms . '<h2>등록된 카테고리</h2><div class="ojp-table-wrap"><table class="ojp-table ojp-table--categories"><thead><tr><th>이름</th><th>단계 · 상위</th>'
            . '<th>시작 번호 · 범위</th><th>작업</th></tr></thead><tbody>'
            . ($rows === '' ? '<tr><td colspan="4">등록된 카테고리가 없습니다.</td></tr>' : $rows) . '</tbody></table></div>'
            . '<p class="ojp-form-note">범위 수정·분류 삭제는 문제 번호와 제출을 바꾸지 않습니다. 번호 이동은 문제 번호 변경에서 처리합니다.</p>';
        return $this->pages->respond('문제 카테고리', $content, 'problems.categories', $request);
    }

    private function formStart(string $revision, string $id = ''): string
    {
        return '<form method="post"' . ($id === '' ? '' : ' id="' . $id . '"') . ' action="'
            . $this->html->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_problem_category_save')
            . '<input type="hidden" name="category_revision" value="' . $this->html->escape($revision) . '">';
    }
}
