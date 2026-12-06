<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation;

use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;

/** A window onto the learners and deployments of one managed group. */
final class AssessmentMatrixView
{
    public static function detailId(array $r): string
    {
        return 'assessment-record-'.$r['group_id'].'-'.$r['student_id'].'-'
            .hash('sha256', self::activity($r));
    }

    private static function activity(array $r): string { return $r['provider_id'].'|'.$r['ref']; }

    public static function render(array $rows, array $roster, string $base, string $download = ''): string
    {
        $columns = $labelCounts = [];
        foreach ($rows as $r) {
            $key = self::activity($r);
            if (!isset($columns[$key])) {
                $columns[$key] = ['title'=>$r['title'], 'provider'=>$r['provider'], 'deadline'=>$r['deadline']];
                $labelCounts[$r['provider']][$r['title']] = 1 + ($labelCounts[$r['provider']][$r['title']] ?? 0);
            }
            if ($columns[$key]['deadline'] !== $r['deadline']) { $columns[$key]['deadline'] = '학생별 마감'; }
        }
        if (!$columns || !$roster['students']) { return ''; }
        ksort($columns, SORT_STRING);
        // Keep the cell index bounded to the current roster page, across all activities.
        $cells = [];
        foreach ($rows as $r) {
            $key = self::activity($r);
            if (isset($roster['students'][$r['student_id']])) { $cells[$r['student_id']][$key] = $r; }
        }
        $header = '<th scope="col">학생</th>';
        $choices = '';
        foreach ($columns as $key=>$c) {
            $identifier = $labelCounts[$c['provider']][$c['title']] > 1 ? ' · '.str_replace('|', ':', $key) : '';
            $id = 'assessment-column-'.hash('sha256', $key);
            $choices .= '<a class="ojp-menu-item" href="#'.$id.'">'.self::e($c['title'].' · '.$c['provider'].$identifier).'</a>';
            $header .= '<th scope="col" tabindex="-1" id="'.$id.'"><p>'.self::e($c['title']).'<span class="ojp-table-subvalue">'
                .self::e($c['provider'].$identifier.' · '.$c['deadline']).'</span></p></th>';
        }
        $body = '';
        foreach ($roster['students'] as $sid=>$name) {
            $body .= '<tr><th scope="row"><p>'.self::e($name).'</p></th>';
            foreach ($columns as $key=>$_) {
                $r = $cells[$sid][$key] ?? null;
                if ($r === null) { $body .= '<td>평가 대상 기록 없음</td>'; continue; }
                $score = $r['score'] === '' ? '' : ' · '.$r['score'].($r['max'] === '' ? '' : '/'.$r['max']).'점';
                $body .= '<td>'.self::e($r['label'].$score).'<span class="ojp-table-subvalue"><a class="ojp-action-link" href="'
                    .self::e($r['url']).'">원본</a>'
                    .($r['rubric'] !== '' || $r['metrics'] !== '' ? ' · <a class="ojp-action-link" href="#'.self::detailId($r).'">평가 상세</a>' : '')
                    .'</span></td>';
            }
            $body .= '</tr>';
        }
        $rp = $roster['page'];
        $size = $roster['size'];
        $start = $rp * $size;
        $lastRow = intdiv($roster['total']-1, $size);
        $link = static function (string $label, int $row) use ($base,$size): string {
            $url = $base.(str_contains($base,'?') ? '&' : '?').http_build_query([
                'matrix_students'=>$row,
            ] + ($size === GroupAssessmentReader::MATRIX_STUDENTS ? [] : ['matrix_size'=>$size])).'#assessment-matrix';
            return '<a class="ojp-action-link" href="'.self::e($url).'">'.$label.'</a>';
        };
        $links = [];
        if ($rp > 0) { $links[] = $link('이전 학생', $rp-1); }
        if ($rp < $lastRow) { $links[] = $link('다음 학생', $rp+1); }
        $range = '활성 학생 '.($start+1).'~'.($start+count($roster['students'])).'/'.$roster['total'].'명 · 평가 '.count($columns).'개';
        $options = '';
        foreach (GroupAssessmentReader::MATRIX_STUDENT_SIZES as $choice) {
            $options .= '<option value="'.$choice.'"'.($choice === $size ? ' selected' : '').'>'.$choice.'명</option>';
        }
        $picker = '<form class="ojp-control-row ojp-matrix-filter" method="get" action="'.self::e($base).'#assessment-matrix">'
            .'<label class="ojp-control-row">페이지당 학생 수 <select class="ojp-select" name="matrix_size">'.$options.'</select></label> '
            .'<button class="ojp-button" type="submit">적용</button></form>';
        return '<section id="assessment-matrix"><h3>학생별 평가 현황</h3><div class="ojp-matrix-tools">'
            .'<details class="ojp-workbar-switch"><summary>평가 열로 이동</summary><nav aria-label="현재 표의 평가 열">'.$choices.'</nav></details>'
            .$picker.'<span>'.$range.'</span>'.$download.'</div>'
            .'<div class="ojp-table-wrap" tabindex="0" role="region" aria-label="학생별 평가 상태와 점수"><table class="ojp-table"><caption>학생별 평가 상태와 점수</caption><thead><tr>'
            .$header.'</tr></thead><tbody>'.$body.'</tbody></table></div>'
            .($links ? '<nav aria-label="학생별 평가 표 범위">'.implode(' · ', $links).'</nav>' : '').'</section>';
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
