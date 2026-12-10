<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation;

use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Modules\Groups\Application\GradebookLayoutService;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity, ActionUrlProvider};

final class WorkspaceAssessmentView
{
    public function __construct(public readonly GroupAssessmentReader $feed,
        private readonly ?GradebookLayoutService $layouts = null,
        private readonly ?ActionUrlProvider $urls = null,
        private readonly ?ActionSecurity $security = null) {}

    private function configured(array $data): array
    {
        return $this->layouts !== null && isset($data['matrixActor'], $data['matrixGroup']) && !isset($data['gradebookLayout'])
            ? $this->layouts->apply($data['matrixActor'], $data['matrixGroup'], $data) : $data;
    }

    public function studentToday(int $actor): string
    {
        $page = $this->feed->studentToday($actor);
        if (!$page['enabled']) { return ''; }
        $rows = '';
        foreach ($page['rows'] as $r) { $rows .= self::taskCard($r); }
        // D-015 S1: every addon's pending work in the same card, one main action each.
        return '<section class="ojp-section"><h2>오늘 할 일</h2><p>그룹에 배포된 평가·제출 일정 · 도구별 첫 페이지에서 최대 6건</p>'.self::warnings($page)
            .($rows ? '<ul class="ojp-task-cards" aria-label="오늘 할 일">'.$rows.'</ul>' : ($page['warnings'] ? '' : '<p>미리보기에 남은 제출 활동이 없습니다.</p>'))
            .'<a class="ojp-action-link" href="/groups?assessment_view=all">내 평가 활동 모두 보기</a></section>';
    }

    public function report(array $data, bool $teacher, int $page, string $base, bool $excel = false): string
    {
        if (!$data['enabled']) { return ''; }
        if ($teacher) { $data = $this->configured($data); }
        $rows = '';
        foreach ($data['rows'] as $r) {
            if (!$teacher) {
                $rows .= self::taskCard($r, (($r['state']==='published' && $r['score']!=='')
                        ? '<strong>'.self::e($r['score'].($r['max']===''?'':' / '.$r['max'])).'점</strong>' : '')
                    .($r['state']==='submitted' ? '<span>결과 미공개</span>' : '')
                    .($r['state']==='published' && $r['rubric']!=='' ? '<p>'.self::e($r['rubric']).'</p>' : '')
                    .($r['metrics']!=='' ? '<p>'.self::e($r['metrics']).'</p>' : ''));
                continue;
            }
            $rows .= '<tr id="'.AssessmentMatrixView::detailId($r).'">';
            foreach (self::cells($r, true) as $key=>$value) {
                $cell = self::e($value);
                if ($key === '원본') { $cell = '<a class="ojp-action-link" href="'.$cell.'">원본 열기</a>'; }
                if ($key === '그룹' && !isset($data['matrixRoster'])) {
                    $cell = '<a class="ojp-table-title" href="/oj-console/groups/'.$r['group_id'].'/gradebook#assessment-matrix">'.$cell.'</a>';
                }
                $rows .= '<td>'.$cell.'</td>';
            }
            $rows .= '</tr>';
        }
        $headers = self::headers($teacher);
        $join = str_contains($base, '?') ? '&' : '?';
        $size = $data['matrixRoster']['size'] ?? GroupAssessmentReader::MATRIX_STUDENTS;
        $link = static fn(int $n): string => self::e($base.$join.'assessment_page='.$n
            .($size === GroupAssessmentReader::MATRIX_STUDENTS ? '' : '&matrix_size='.$size));
        $navigation = ($page > 0 ? '<a class="ojp-action-link" href="'.$link($page-1).'">이전 평가 목록</a> ' : '')
            .($data['more'] ? '<a class="ojp-action-link" href="'.$link($page+1).'">다음 평가 목록</a>' : '');
        $table = !$rows ? ($data['warnings'] ? '' : (!empty($data['matrixColumns'])
            ? '<p>선택한 평가의 학생별 평가 기록은 아직 없습니다.</p>' : '<p>이 페이지에 표시할 평가 활동이 없습니다.</p>'))
            : (!$teacher ? self::taskFilter().'<ul class="ojp-task-cards" aria-label="내 평가 기록" data-ojp-task-list>'.$rows.'</ul>'
                .'<p class="ojp-task-empty" hidden data-ojp-task-empty>이 구분에 해당하는 활동이 없습니다.</p>' : '<div class="ojp-table-wrap"><table class="ojp-table"><caption>'
                .($excel ? 'Excel 미리보기 · 현재 페이지' : ($teacher ? '그룹 평가 기록' : '내 평가 기록'))
                .'</caption><thead><tr><th>'.implode('</th><th>', $headers).'</th></tr></thead><tbody>'.$rows.'</tbody></table></div>');
        $download = $teacher && $excel && $rows && !$data['warnings']
            ? '<a class="ojp-button" href="'.$link($page).'&amp;assessment_excel=1">성적표 내려받기 (Excel용 CSV)</a>' : '';
        $configure = $teacher && isset($data['gradebookLayout'], $data['matrixGroup']) && $this->urls !== null && $this->security !== null
            ? GradebookLayoutView::render($data['gradebookLayout'], $data['matrixGroup'], $this->urls->actionUrl(), $this->security->hiddenFields('oj_group_assessment')) : '';
        $matrix = $teacher && isset($data['matrixRoster'])
            ? AssessmentMatrixView::render($data['rows'], $data['matrixRoster'], $base, $download, $data['matrixColumnOrder'] ?? [], $configure, $data['matrixColumns'] ?? null) : '';
        return '<section class="ojp-section" id="assessment-gradebook"><h2>'.($teacher ? '그룹 평가 성적표' : '내 평가 활동').'</h2>'
            .($data['more'] || $page > 0 ? '<p>도구별 '.($page + 1).'페이지 · '.(isset($data['matrixRoster'])
                ? '배포한 평가 단위로 나누어 표시합니다.' : '이 페이지 안에서 평가 상태와 마감순으로 표시합니다.').'</p>' : '')
            .self::warnings($data)
            .($matrix !== '' ? $matrix : $download)
            .($teacher && $excel && $rows ? '<details class="ojp-assessment-export"><summary>평가 상세 · Excel 미리보기</summary>'.$table.'</details>' : $table)
            .($navigation ? '<nav aria-label="평가 목록 페이지">'.$navigation.'</nav>' : '').'</section>';
    }

    private static function headers(bool $teacher): array
    {
        return array_merge(['그룹'], $teacher ? ['학생'] : [], ['도구','활동','상태','할 일','마감','점수','만점','평가 기준','측정값','원본']);
    }

    public function submissionStatus(array $pageData, int $page, string $path): string
    {
        if (!$pageData['enabled']) { return ''; }
        $rows = '';
        foreach ($pageData['rows'] as $r) {
            $rows .= '<tr><th scope="row">'.self::e($r['student']).'</th><td>'.self::e($r['title'])
                .'<span class="ojp-table-subvalue">'.self::e($r['provider']).'</span></td><td>'.self::e($r['label'])
                .'</td><td>'.self::e($r['deadline']).'</td></tr>';
        }
        $href = static fn(int $p): string => self::e($path.'?assessment_page='.$p.'#group-submission-status');
        return '<section class="ojp-section" id="group-submission-status"><h2>평가 활동 제출 현황</h2>'
            .self::warnings($pageData).($rows === '' ? '<p>이 페이지에 확인된 제출 기록이 없습니다.</p>' :
                '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>학생</th><th>활동</th><th>상태</th><th>마감</th></tr></thead><tbody>'.$rows.'</tbody></table></div>')
            .($page > 0 ? '<a class="ojp-action-link" href="'.$href($page-1).'">이전 제출 목록</a> ' : '')
            .($pageData['more'] ? '<a class="ojp-action-link" href="'.$href($page+1).'">다음 제출 목록</a>' : '').'</section>';
    }

    private static function cells(array $r, bool $teacher): array
    {
        $score = $r['score'];
        if ($score === '') {
            $score = match ($r['state']) {
                'unavailable' => '조회 불가', 'not_started','not_submitted' => '미제출',
                'submitted' => $teacher ? '미확정' : '미공개', default => '미기록',
            };
        }
        return array_combine(self::headers($teacher), array_merge([$r['group']], $teacher ? [$r['student']] : [],
            [$r['provider'], $r['title'], $r['label'], $r['task'], $r['deadline'], $score, $r['max'], $r['rubric'], $r['metrics'], $r['url']]));
    }

    /** Export only the same already-authorized page displayed in the preview. */
    public function excel(array $data): string
    {
        $data = $this->configured($data);
        if (!$data['enabled'] || $data['warnings']) { throw new \DomainException('일부 평가를 확인할 수 없어 내려받지 않았습니다.'); }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, self::headers(true), ',', '"', '', "\r\n");
        foreach ($data['rows'] as $r) {
            $record = array_map(static fn(string $v): string =>
                preg_match('/^\s*[=+@-]|^[\t\r\n]/u', $v) ? "'".$v : $v, self::cells($r, true));
            fputcsv($stream, $record, ',', '"', '', "\r\n");
        }
        rewind($stream);
        $body = stream_get_contents($stream);
        fclose($stream);
        return $body;
    }

    /** D-015 S1 card: status, title, group and deadline, then one main action. */
    private static function taskCard(array $r, string $extra = ''): string
    {
        $state = $r['state'];
        $closed = str_starts_with($r['deadline'], '마감됨');
        $group = match ($state) { 'submitted' => 'submitted', 'published' => 'result', default => 'todo' };
        $tone = match (true) {
            $state === 'published' => 'success',
            $state === 'unavailable' || $state === 'submitted' => '',
            $closed => 'danger',
            str_starts_with($r['deadline'], '오늘 마감') => 'warning',
            default => 'info',
        };
        $action = match (true) {
            $state === 'unavailable' => '',
            $state === 'published' => '내 결과 보기',
            $state === 'submitted' || $closed => '열기',
            $state === 'not_submitted' => '이어서 하기',
            default => '시작하기',
        };
        $status = $state === 'published' || $state === 'submitted' ? $r['label'] : $r['task'];
        return '<li class="ojp-task-card" data-ojp-task-state="'.$group.'">'
            .'<span class="ojp-badge'.($tone !== '' ? ' ojp-badge--'.$tone : '').'">'.self::e($r['provider'].' · '.$status).'</span>'
            .'<h3>'.self::e($r['title']).'</h3>'
            .'<p>'.self::e($r['group'].' · '.$r['deadline']).'</p>'
            .($extra !== '' ? '<div class="ojp-task-card__result">'.$extra.'</div>' : '')
            .($action !== '' ? '<div class="ojp-task-card__foot"><a class="ojp-button ojp-button--small'.($state === 'submitted' || $state === 'published' ? '' : ' ojp-button--primary')
                .'" href="'.self::e($r['url']).'">'.self::e($action).'<span class="ojp-sr-only">: '.self::e($r['title']).'</span></a></div>' : '')
            .'</li>';
    }

    /** Filter chips stay hidden until the console script can show them, so the full list works without it. */
    private static function taskFilter(): string
    {
        $chips = '';
        foreach (['todo'=>'할 일','submitted'=>'제출함','result'=>'결과','all'=>'전체'] as $key=>$label) {
            $chips .= '<button type="button" class="ojp-task-filter__chip" data-ojp-task-filter="'.$key.'" aria-pressed="false">'
                .$label.' <span data-ojp-task-count></span></button>';
        }
        return '<div class="ojp-task-filter" role="group" aria-label="활동 구분" hidden data-ojp-task-filters>'.$chips.'</div>';
    }

    private static function warnings(array $data): string
    {
        return $data['warnings'] ? '<p class="ojp-notice ojp-notice--warning">조회 불가: '
            .self::e(implode(', ', $data['warnings'])).'. 미제출이나 0점으로 집계하지 않았습니다.</p>' : '';
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
