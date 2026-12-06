<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Route;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\JudgeDb\Contract\JudgeDatabaseNotConfigured;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemMetadata;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;

final class ProblemListPageHandler implements RouteHandler
{
    public function __construct(
        private readonly PageResponder $pages,
        private readonly ProblemCatalogService $catalog,
        private readonly ProblemHtml $html,
        private readonly PaginationView $pagination,
        private readonly ?\CodingPanda\OjPlatform\Modules\PublicUi\Contract\NativeLearningCatalog $nativeLearning = null,
        private readonly ?\CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemCategoryView $categories = null,
        private readonly ?\CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider $accounts = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $showProgramming = $this->nativeLearning?->showsProgramming($request) ?? true;
        $hasNative = $this->nativeLearning?->hasProviders() ?? false;
        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">문제</p>'
            . '<h1>문제 목록</h1><p>주제와 난이도를 확인하고 풀 문제를 선택합니다.</p></div></header>'
            . ($this->nativeLearning?->problemFilters($request) ?? '')
            . ($this->nativeLearning?->problems($request) ?? '');
        if (!$showProgramming) {
            return $this->pages->authenticated('문제 목록', $content, $request);
        }
        $keyword = trim($request->queryString('q'));
        $category = $this->categories?->tree()->find((int) $request->queryString('category'));
        $page = max(1, (int) $request->queryString('page', '1'));
        $limit = 50;
        $offset = ($page - 1) * $limit;
        $viewerUserId = $this->accounts?->current()->identity()?->userId() ?? 0;
        try {
            $problems = $this->catalog->publicPage($keyword, $limit, $offset, $category, $viewerUserId);
            $total = $this->catalog->publicCount($keyword, $category, $viewerUserId);
        } catch (JudgeDatabaseNotConfigured) {
            return $this->pages->authenticated('문제 목록', $content
                . '<section class="ojp-section"><h2>프로그래밍 문제</h2>'
                . '<p>채점 DB가 아직 설정되지 않아 프로그래밍 문제를 표시할 수 없습니다.</p></section>', $request);
        }
        $metadata = $this->catalog->metadataMany(array_map(
            static fn (JudgeProblem $problem): ProblemId => $problem->id(),
            $problems
        ));

        $content .= ($hasNative ? '<h2>프로그래밍 문제</h2><p class="ojp-muted">프로그래밍 문제 ' . number_format($total) . '개</p>' : '')
            . '<form class="ojp-filter-bar" method="get" action="/problems">'
            . ($request->queryString('type') === 'programming' ? '<input type="hidden" name="type" value="programming">' : '')
            . '<div class="ojp-filter-bar__primary"><label class="ojp-field">'
            . '<span class="ojp-label">검색</span>'
            . '<input class="ojp-input" type="search" name="q" value="'
            . $this->html->escape($keyword)
            . '" placeholder="문제 번호 또는 제목"></label>'
            . ($this->categories?->tree()->all() ? $this->categories->selector('category', '카테고리', $category?->start()) : '')
            . '</div>'
            . '<button class="ojp-button" type="submit">검색</button></form>'
            . $this->table($problems, $metadata)
            . $this->pagination->links(
                $page,
                max(1, (int) ceil($total / $limit)),
                '/problems',
                array_filter(['q' => $keyword, 'type' => $request->queryString('type'), 'category' => (string) ($category?->start() ?? '')], static fn(string $value): bool => $value !== '')
            );

        return $this->pages->authenticated('문제 목록', $content, $request);
    }

    /**
     * @param list<JudgeProblem> $problems
     * @param array<int, ProblemMetadata> $metadata
     */
    private function table(array $problems, array $metadata): string
    {
        $rows = '';
        foreach ($problems as $problem) {
            $problemId = $problem->id()->value();
            $rows .= '<tr><td class="ojp-cell-nowrap ojp-cell-problem-id"><a class="ojp-table-link" href="/problems/'
                . $problemId . '">' . $problemId . '</a></td>'
                . '<td class="ojp-cell-problem-title"><span class="ojp-table-title"><a class="ojp-table-link" href="/problems/'
                . $problemId . '">' . $this->html->escape($problem->title()) . '</a>'
                . $this->html->specialJudgeBadge($problem->specialJudge())
                . '</span>' . ($this->categories?->badge($problemId) ?? '') . '</td>'
                . '<td class="ojp-cell-nowrap ojp-cell-problem-difficulty">'
                . $this->html->difficulty($metadata[$problemId] ?? null) . '</td>'
                . '<td class="ojp-cell-topics ojp-cell-problem-topics">'
                . $this->html->topicBadges($metadata[$problemId] ?? null) . '</td>'
                . '<td class="ojp-cell-nowrap ojp-cell-problem-stats">' . number_format($problem->accepted()) . ' / '
                . number_format($problem->submitted())
                . '<span class="ojp-table-subvalue">' . $problem->passRate() . '%</span></td>'
                . '<td class="ojp-cell-nowrap ojp-cell-problem-action"><a class="ojp-button ojp-button--small" href="/problems/'
                . $problemId . '">열기</a></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="6">조건에 맞는 문제가 없습니다.</td></tr>';
        }

        return '<div class="ojp-table-wrap"><table class="ojp-table ojp-table--problems ojp-table--problem-list">'
            . '<thead><tr><th class="ojp-cell-problem-id">번호</th><th class="ojp-cell-problem-title">제목</th><th class="ojp-cell-problem-difficulty">난이도</th>'
            . '<th class="ojp-cell-problem-topics">주제</th><th class="ojp-cell-problem-stats">정답 / 제출</th><th class="ojp-cell-problem-action">작업</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div>';
    }

}
