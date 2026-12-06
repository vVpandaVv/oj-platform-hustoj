<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

use CodingPanda\OjPlatform\Ui\View\AssessmentPhases;

final class ClassAssessmentReceipts
{
    public static function phases(string $base, string $phase, bool $assigned, int $deployment = 0): string
    {
        // D-017 standard rail: 평가 기준·배포 → 제출 현황 → 평가 → 보고서. The chosen deployment (판) follows the teacher.
        $carry = $deployment > 0 ? '&deployment='.$deployment : '';
        $links = ['평가 기준·배포'=>$base.'criteria'];
        if ($assigned) {
            $links += ['제출 현황'=>$base.'receipts'.$carry,'평가'=>$base.'grading'.$carry.'#assessment-grades',
                '보고서'=>$base.'report'.$carry.'#assessment-report'];
        }
        return AssessmentPhases::nav($links, ['overview'=>'평가 기준·배포','criteria'=>'평가 기준·배포',
            'receipts'=>'제출 현황','grading'=>'평가','report'=>'보고서'][$phase]);
    }

    public const FILTERS = ['all'=>'전체','submitted'=>'제출','none'=>'미제출','check'=>'확인 필요'];

    /**
     * 제출 현황: 배포본 선택 + 이름 검색 + 제출 여부, then 학생 | 배포본 | 제출 여부 | 제출 시각 | 원문.
     *
     * @param array{deployment?:int,q?:string,filter?:string,className?:string,classId?:int} $view
     */
    public static function render(array $state, string $base, bool $overview, bool $onlyReceived, int $selected, callable $source, array $view = []): string
    {
        $rows = $state['rows'];
        $deployment = (int) ($view['deployment'] ?? 0);
        $filter = isset(self::FILTERS[$view['filter'] ?? '']) ? (string) $view['filter'] : ($onlyReceived ? 'submitted' : 'all');
        $query = mb_strtolower(trim((string) ($view['q'] ?? '')), 'UTF-8');
        $unverifiedStatus = ['이전 배포판 확인 필요','참여 자격 확인 필요','계정 확인 필요','문제 제공 여부 확인'];
        $kind = static fn(array $r): string => !empty($r['receipts']) ? 'submitted' : (in_array($r['status'], $unverifiedStatus, true) ? 'check' : 'none');
        $scoped = array_filter($rows, static fn(array $r): bool => $deployment === 0 || (int) $r['version'] === $deployment);
        $counts = ['submitted'=>0,'none'=>0,'check'=>0];
        foreach ($scoped as $r) { ++$counts[$kind($r)]; }
        if ($overview) {
            $html = '<section class="ojp-section"><h2>개요</h2><p>대상 '.count($rows).'명 · 제출 '.$counts['submitted'].'명</p>';
            if (empty($state['definition'])) { return $html.'<p>아직 저장한 평가 기준이 없습니다.</p></section>'; }
            return $html.'</section>';
        }
        $carry = ($deployment > 0 ? '&amp;deployment='.$deployment : '').($filter !== 'all' ? '&amp;filter='.$filter : '')
            .($query !== '' ? '&amp;q='.rawurlencode((string) $view['q']) : '');
        $html = '<section class="ojp-section ojp-assessment-receipt" id="assessment-receipts"><h2>제출 현황</h2>';
        if (isset($view['classId'])) {
            $html .= ClassAssessmentView::deploymentFilter((int) $view['classId'], 'receipts', $state['deployments'] ?? [], (string) ($view['className'] ?? ''),
                ['deployment'=>$deployment,'q'=>(string) ($view['q'] ?? ''),'filter'=>$filter], self::FILTERS);
        }
        $body = '';
        $shown = 0;
        foreach ($scoped as $student=>$row) {
            $records = $row['receipts'] ?? [];
            if ($filter !== 'all' && $kind($row) !== $filter) { continue; }
            if ($query !== '' && !str_contains(mb_strtolower((string) $row['name'], 'UTF-8'), $query)) { continue; }
            ++$shown;
            $latest = $records ? max(array_column($records, 'at')) : '';
            $body .= '<tr id="assessment-learner-'.(int)$student.'"><th scope="row">'.self::e($row['name']).'</th><td>'.(int)$row['version']
                .'판</td><td>'.($records ? '제출 ('.count($records).'건)' : ($kind($row) === 'check' ? '확인 필요' : '미제출')).'</td><td>'
                .($latest !== '' ? self::e($latest).' UTC' : '-').'</td><td>';
            if ($records) {
                $body .= '<details'.(isset($records[$selected])?' open':'').'><summary>열기 ('.count($records).'건)</summary><ul>';
                foreach ($records as $sid=>$record) {
                    $body .= '<li>문제 #'.(int)$record['problem'].' · '.self::e($record['at']).' UTC · <a class="ojp-action-link" href="'
                        .$base.'receipts'.$carry.'&amp;submission='.(int)$sid.'#assessment-learner-'.(int)$student.'">제출 #'.(int)$sid.' 보기</a>';
                    if ($selected === $sid) {
                        $code = $source($sid,$record);
                        $body .= $code === null ? '<p>현재 권한이나 기록 상태로는 제출 코드를 표시할 수 없습니다.</p>'
                            : '<pre><code>'.self::e($code).'</code></pre>';
                    }
                    $body .= '</li>';
                }
                $body .= '</ul></details>';
            } else {
                $body .= '-';
            }
            $body .= '</td></tr>';
        }
        return $html.'<p>전체 '.count($scoped).'명 · 제출 '.$counts['submitted'].'명 · 미제출 '.$counts['none'].'명 · 확인 필요 '.$counts['check'].'명 · 표시 '.$shown.'명</p>'
            .'<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>학생</th><th>배포본</th><th>제출 여부</th><th>제출 시각</th><th>원문</th></tr></thead><tbody>'
            .$body.($shown ? '' : '<tr><td colspan="5">표시할 학생이 없습니다.</td></tr>').'</tbody></table></div>'
            .'<p>제출은 인정 기간 안에 이 수업에서 낸 기록입니다. 점수는 평가 단계에서 계산·승인합니다.</p></section>';
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
