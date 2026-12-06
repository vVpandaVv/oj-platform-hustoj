<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassReport;

final class ClassAssessmentView
{
    private const GRADING_FILTERS = ['all'=>'전체','pending'=>'점수 미승인','approved'=>'점수 승인','none'=>'점수 없음'];
    private const REPORT_FILTERS = ['all'=>'전체','unpublished'=>'미공개','published'=>'공개','stale'=>'공개 후 수정'];

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function catalogue(array $state,array $titles): array
    {
        $problems=[];
        foreach ($state['editorWindows'] as $pid=>$window) { $problems[] = ['id'=>$pid,'title'=>$titles[$pid] ?? ('#'.$pid)]+$window; }
        return ['problems'=>$problems,'courseCount'=>$state['courseCount'],'visibleCount'=>$state['visibleCount'] ?? count($problems),
            'bundles'=>$state['bundles'] ?? []];
    }

    /**
     * D-017 standard steps: 평가 기준·배포 → 제출 현황 → 평가(점수) → 보고서(피드백·특기사항·공개·출력).
     *
     * @param array{deployment?:int,q?:string,filter?:string,student?:int,style?:string} $view
     */
    public static function teacher(ClassReport $report, array $state, string $url, string $nonce, string $asset, string $phase = '', string $reportAsset = '', array $view = []): string
    {
        $style = isset($view['style']) && $view['style'] !== '' ? '<link rel="stylesheet" href="'.self::e($view['style']).'">' : '';
        if ($phase === 'report') {
            if (is_array($view['workflow']??null)) return $style.self::workflowReport($report,$state,$url,$nonce,$reportAsset,$view);
            $notice=!empty($view['workflowNotice'])?'<p class="ojp-notice ojp-notice--warning" role="status">'.self::e($view['workflowNotice']).'</p>':'';
            return $style.$notice.self::reportPhase($report, $state, $url, $nonce, $reportAsset, $view);
        }
        if ($phase === 'grading') { return $style.self::gradingPhase($report, $state, $url, $nonce, $reportAsset, $view); }
        $id = $report->class()->id();
        if ($phase !== 'criteria') { return self::entry($id, $state); }
        $hidden = $nonce.'<input type="hidden" name="class_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$state['revision'].'">';
        $titles = [];
        foreach ($report->problems() as $problem) { $titles[$problem->problemId()] = $problem->title(); }
        $config = self::e(json_encode(self::catalogue($state,$titles)+['rubricSources'=>$state['rubricSources'] ?? ['classes'=>'내 수업 루브릭'],
            'definition'=>$state['definition'] ?? null],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $html = $style.self::deployments($report, $state)
            .'<section class="ojp-section"><details id="assessment-criteria"'.(!$state['rows'] || ($view['edit'] ?? false) ? ' open' : '').'><summary>평가 기준과 문제 배정</summary>'
            .'<form class="ojp-rubric-form" data-class-rubric="'.$config.'" method="post" action="'.self::e($url).'">'.$hidden
            .'<div class="ojp-rubric-fields"><label class="ojp-field">평가 범위 <select class="ojp-select" data-mode><option value="whole">전체 문제 기준</option><option value="grouped">기준별 루브릭</option></select></label>'
            .'<label class="ojp-field">평가 만점 (선택) <input class="ojp-input" data-maximum type="number" min="0" step="1" value="'.self::e($state['definition']['maximum'] ?? '').'"></label></div>'
            .'<p>각 기준의 해결 개수 구간과 정수 점수를 입력하세요.</p><div data-library></div><div data-criteria></div>'
            .'<button class="ojp-button" type="button" data-add>평가 기준 추가</button><h3>문제 배정</h3><div data-bundles></div><div data-problems></div>'
            .'<div class="ojp-rubric-fields"><label class="ojp-field">인정 시작 <input class="ojp-input" type="datetime-local" name="start" value="'.self::e($state['start'] ?? '').'"></label>'
            .'<label class="ojp-field">인정 마감 <input class="ojp-input" type="datetime-local" name="end" value="'.self::e($state['end'] ?? '').'"></label></div>'
            .'<p>기간을 비우면 수업과 문제의 게시 기간을 사용합니다.</p><p><span data-inventory></span> · <span data-count></span></p>'
            .'<button class="ojp-button" type="button" data-refresh>작업본 문제 목록 새로고침</button>'
            .'<label class="ojp-field">마감 후 미응시 점수 (선택) <input class="ojp-input" type="number" step="1" min="0" name="absence" value="'.self::e($state['definition']['absenceScore']??'').'"></label>'
            .self::correctionFields($state['rows'])
            .'<details><summary>해결 수별 점수 미리보기</summary><div data-preview></div></details>'
            .'<input type="hidden" name="definition">'
            .'<p data-feedback aria-live="polite"></p><div class="ojp-command-group"><button class="ojp-button" disabled data-submit name="operation" value="save">작업본 저장</button> '
            .'<button class="ojp-button ojp-button--primary" disabled data-submit name="operation" value="deploy">현재 수업에 배포</button></div>'
            .'<noscript>평가 편집에는 자바스크립트가 필요합니다.</noscript></form></details>'
            .'<script src="'.self::e($asset).'" defer></script>';
        return $html.self::history($id,$state).'</section>';
    }

    /** 학습 현황 page: a short entry into the assessment steps instead of a second grading table. */
    private static function entry(int $id, array $state): string
    {
        $base = '/oj-console/classes/'.$id.'/progress?assessment=';
        $html = '<section class="ojp-section" id="assessment-grades"><h2><a class="ojp-table-title" href="'.$base.'criteria">문제 풀이 평가</a></h2>';
        if (!$state['rows']) { return $html.'<p>아직 배포한 평가가 없습니다. <a href="'.$base.'criteria">평가 기준·배포</a>에서 기준을 정하고 배포하세요.</p></section>'; }
        $approved = count(array_filter($state['rows'], [ClassProblemAssessment::class, 'scoreApproved']));
        $published = count(array_filter($state['rows'], static fn(array $r): bool => ($r['published'] ?? null) !== null));
        return $html.'<p>대상 '.count($state['rows']).'명 · 점수 승인 '.$approved.'명 · 공개 '.$published.'명</p>'
            .'<div class="ojp-command-group"><a class="ojp-button" href="'.$base.'receipts">제출 현황</a>'
            .'<a class="ojp-button" href="'.$base.'grading#assessment-grades">평가</a>'
            .'<a class="ojp-button" href="'.$base.'report#assessment-report">보고서</a></div></section>';
    }

    /** 배포 단계: every assigned version (판) of this class assessment in one table. */
    private static function deployments(ClassReport $report, array $state): string
    {
        $id = $report->class()->id();
        $base = '/oj-console/classes/'.$id.'/progress?assessment=';
        $deployments = $state['deployments'] ?? [];
        $html = '<section class="ojp-section" id="assessment-deployments"><div class="ojp-class-assessment__head"><div class="ojp-class-assessment__title"><h2>배포</h2>'
            .'<p>조회된 배포 '.count($deployments).'건</p></div><div class="ojp-command-group">'
            .'<a class="ojp-button" href="'.$base.'criteria">새로고침</a>'
            .'<a class="ojp-button ojp-button--primary" href="'.$base.'criteria&amp;edit=1#assessment-criteria">새 배포</a></div></div>';
        if (!$deployments) { return $html.'<p>아직 배포한 평가가 없습니다. 아래에서 평가 기준과 문제를 정한 뒤 현재 수업에 배포하세요.</p></section>'; }
        $byVersion = [];
        foreach ($state['rows'] as $row) { $byVersion[(int) $row['version']][] = $row; }
        $now = $state['today'] ?? '';
        $html .= '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>활동(판)</th><th>배포 대상</th><th>상태</th><th>대상</th><th>제출</th><th>일정</th><th>작업</th></tr></thead><tbody>';
        foreach ($deployments as $version=>$deployment) {
            $rows = $byVersion[$version] ?? [];
            $submitted = count(array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['채점 가능','채점 중'], true)));
            $current = !empty($state['active']) && (int) $version === (int) $state['revision'];
            $start = substr((string) $deployment['start'], 0, 10);
            $end = substr((string) $deployment['end'], 0, 10);
            $status = $deployment['legacy'] ? '이전 배포판 확인 필요' : (!$current ? '이전 판'
                : ($start !== '' && $now !== '' && $start > $now ? '예약' : ($end !== '' && $now !== '' && $end < $now ? '종료' : '진행')));
            $html .= '<tr><th scope="row">문제 풀이 평가 ('.(int) $version.'판)</th><td>'.self::e($report->class()->name()).'</td><td>'.self::e($status).'</td>'
                .'<td>'.(int) $deployment['students'].'명</td><td>'.$submitted.' / '.(int) $deployment['students'].'</td>'
                .'<td>'.self::e(($deployment['start'] ?: '수업·문제 시작').' ~ '.($deployment['end'] ?: '수업·문제 마감')).'</td>'
                .'<td><div class="ojp-command-group"><a class="ojp-button" href="'.$base.'receipts&amp;deployment='.(int) $version.'">제출 현황</a>'
                .'<a class="ojp-button" href="'.$base.'grading&amp;deployment='.(int) $version.'#assessment-grades">평가</a></div></td></tr>';
        }
        return $html.'</tbody></table></div><p>같은 수업에 다시 배포하면 새 판이 됩니다. 이미 배포한 기준을 고칠 때는 정정 사유를 적고 적용할 학생을 고르세요.</p></section>';
    }

    private static function correctionFields(array $rows): string
    {
        if (!$rows) { return ''; }
        $html = '<fieldset><legend>배포한 평가 정정</legend><label class="ojp-field">정정 사유 <textarea class="ojp-textarea" name="correction_reason" maxlength="500"></textarea></label>'
            .'<label class="ojp-check"><input type="radio" name="correction_scope" value="all" checked> 현재 수업 학생 전체에 새 판 적용</label> '
            .'<label class="ojp-check"><input type="radio" name="correction_scope" value="selected"> 선택한 학생에게만 새 판 적용</label><div class="ojp-control-row">';
        foreach ($rows as $student=>$row) {
            $html .= '<label class="ojp-check"><input type="checkbox" name="correction_students[]" value="'.(int)$student.'"> '.self::e($row['name']).'</label> ';
        }
        return $html.'</div><p>선택하지 않은 학생은 기존 배포판을 사용합니다. 새 점수는 교사가 확정하고 공개한 뒤 표시됩니다.</p></fieldset>';
    }

    private static function history(int $id, array $state): string
    {
        if (!$state['history'] && !$state['historyPage']) { return ''; }
        $labels=['version'=>'배포판 저장','assign'=>'학생 배정','confirm'=>'점수 승인','publish'=>'결과 공개',
            'feedback'=>'피드백 저장','feedback_approve'=>'피드백 승인','note'=>'특기사항 저장','note_approve'=>'특기사항 승인'];
        $path='/oj-console/classes/'.$id.'/progress?assessment=criteria';
        $filter=$state['historyStudent'];
        $link=static fn(int $page,int $student): string=>$path.'&amp;assessment_history_page='.$page.'&amp;assessment_student='.$student.'#assessment-history';
        $html='<details class="ojp-section" id="assessment-history"'.($filter || $state['historyPage'] ? ' open' : '').'><summary>배포 및 점수 정정 이력</summary>';
        if ($filter) { $html.='<p><a class="ojp-action-link" href="'.$link(0,0).'">전체 학생 이력</a></p>'; }
        $html.='<ol>';
        foreach ($state['history'] as $entry) {
            $student=(int)$entry['user_id'];
            $html.='<li>'.self::e($entry['created_at']).' UTC · '.(int)$entry['assessment_revision'].'판 · '.self::e($labels[$entry['event']]??'기록');
            if ($student) {
                $html.=' · <a class="ojp-action-link" href="'.$link(0,$student).'">'.self::e($state['rows'][$student]['name']??('#'.$student)).'</a>';
            }
            $payload=json_decode($entry['payload'],true,512,JSON_THROW_ON_ERROR);
            if (isset($payload['previous_version']) && $payload['previous_version']>0) { $html.=' (이전 '.$payload['previous_version'].'판)'; }
            if (isset($payload['total'])) { $html.=' · '.$payload['total'].' / '.$payload['maximum'].'점'; }
            if (!empty($payload['notesIncluded'])) { $html.=' · 특기사항 포함'; }
            if ($entry['reason']!=='') { $html.=' · '.self::e($entry['reason']); }
            if ((int)$entry['actor_id']>0) { $html.=' · 처리 교사 #'.(int)$entry['actor_id']; }
            $html.='</li>';
        }
        $html.='</ol>';
        if ($state['historyPage']>0) { $html.='<a class="ojp-action-link" href="'.$link($state['historyPage']-1,$filter).'">이전 기록 페이지</a> '; }
        if ($state['moreHistory']) { $html.='<a class="ojp-action-link" href="'.$link($state['historyPage']+1,$filter).'">다음 기록 페이지</a>'; }
        return $html.'</details>';
    }

    public static function student(array $state): string
    {
        if (!$state || (!$state['definition'] && !$state['published'])) { return ''; }
        $html = '<section class="ojp-section"><h2>내 문제 풀이 평가</h2>';
        if($state['definition']) {
            $html.='<p>배포 '.$state['version'].'판 · 인정 기간 '.self::e($state['start']?:'수업·문제 시작').' ~ '.self::e($state['end']?:'수업·문제 마감').'</p>';
            if(isset($state['definition']['absenceScore']))$html.='<p>마감 후 미응시 '.$state['definition']['absenceScore'].'점</p>';
        }
        foreach ($state['definition']['criteria'] ?? [] as $criterion) {
            $html .= '<details><summary>'.self::e($criterion['name']).' · '.count($criterion['problems']).'문제</summary><p>대상 문제 '
                .implode(', ', $criterion['problems']).'</p><ul>';
            foreach ($criterion['levels'] as $level) {
                $html .= '<li>'.self::e($level['label']).' '.$level['min'].'~'.$level['max'].'개 · '.$level['score'].'점</li>';
            }
            $html .= '</ul></details>';
        }
        if(($state['workflowManaged']??false)===true){
            $snapshot=$state['workflowPublication']??null;
            $html.=ClassPublicationView::render($snapshot);
            if(is_array($snapshot)&&isset($snapshot['report']['body'])) {
                $context=$snapshot['context']??[];
                if(($context['source']??null)==='core-classes'
                    && preg_match('/^[1-9][0-9]*$/D',(string)($context['evaluation']??''))
                    && preg_match('/^[1-9][0-9]*$/D',(string)($context['assignment']??''))
                    && is_int($context['student']??null)&&$context['student']>0) {
                    $html.='<p><a class="ojp-button" href="'.self::e('/assessments/result?'.http_build_query(array_intersect_key($context,array_flip(['source','evaluation','assignment','student'])))).'">공개 보고서 보기·PDF 다운로드</a></p>';
                }
                if(($snapshot['report']['includeSubmission']??false)===true&&is_array($snapshot['report']['submissionSnapshot']['payload']??null)) {
                    $html.='<details><summary>이 보고서에 포함한 내 제출물</summary><pre>'.self::e(json_encode($snapshot['report']['submissionSnapshot']['payload'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre></details>';
                }
            }
            return $html.'</section>';
        }
        $html .= $state['published'] ? self::result($state['published']) : '<p>점수 공개 전</p>';
        if ($state['published'] && !empty($state['feedback'])) {
            foreach (ClassProblemAssessment::FEEDBACK_FIELDS as $key=>$label) {
                $html .= self::sheetSection($label, (string) ($state['feedback'][$key] ?? ''));
            }
        }
        // D-017: only an approved 특기사항 that the teacher chose to include when publishing.
        if ($state['published'] && is_string($state['note'] ?? null) && $state['note'] !== '') {
            $html .= self::sheetSection('특기사항', $state['note']);
        }
        return $html.'</section>';
    }

    /** D-016 toolbar: one form per step; checked students or, when none, every student on the screen. */
    private static function bulkBar(int $id, string $url, string $nonce, string $formId, string $return, string $buttons, array $rows, array $view = []): string
    {
        $html = '<form id="'.$formId.'" method="post" action="'.self::e($url).'">'.$nonce
            .'<input type="hidden" name="class_id" value="'.$id.'">'.self::returnFields($return, $view, 0);
        foreach ($rows as $student=>$row) {
            $html .= '<input type="hidden" name="expect['.(int) $student.']" value="'.self::e(ClassProblemAssessment::bulkToken($row)).'">';
        }
        return $html.'<div class="ojp-bulk-approve" role="toolbar" aria-label="일괄 처리">'.$buttons
            .'<span class="ojp-bulk-approve__count" data-bulk-count>선택 0명 / 전체 '.count($rows).'명</span></div></form>';
    }

    private static function returnFields(string $return, array $view, int $student): string
    {
        return '<input type="hidden" name="return_phase" value="'.self::e($return).'">'
            .'<input type="hidden" name="return_deployment" value="'.(int) ($view['deployment'] ?? 0).'">'
            .'<input type="hidden" name="return_student" value="'.($student > 0 ? $student : (int) ($view['student'] ?? 0)).'">'
            .'<input type="hidden" name="return_filter" value="'.self::e($view['filter'] ?? '').'">';
    }

    private static function pick(string $formId, int $student, array $row): string
    {
        $attributes = '';
        if (isset($row['workSnapshot'])) { $attributes .= ' data-report-snapshot="'.self::e($row['workSnapshot']).'"'; }
        foreach (['confirm','feedback_approve','note_approve','publish'] as $operation) {
            $reason = ClassProblemAssessment::bulkSkipReason($operation, $row);
            if ($reason !== '') { $attributes .= ' data-skip-'.$operation.'="'.self::e($reason).'"'; }
        }
        $withNotes = ClassProblemAssessment::bulkSkipReason('publish', $row, ['notes'=>true]);
        if ($withNotes !== '') { $attributes .= ' data-skip-publish-notes="'.self::e($withNotes).'"'; }
        if (ClassProblemAssessment::feedbackApproved($row)) { $attributes .= ' data-feedback-approved'; }
        if (ClassProblemAssessment::noteApproved($row)) { $attributes .= ' data-note-approved'; }
        if (!empty($row['result']) || $row['confirmed'] !== null || $row['published'] !== null) { $attributes .= ' data-print-default'; }
        return '<input type="checkbox" form="'.$formId.'" name="students[]" value="'.$student.'" data-report-pick'
            .$attributes.' aria-label="'.self::e($row['name']).' 선택">';
    }

    private static function savedTotal(?string $snapshot): ?string
    {
        if ($snapshot === null) { return null; }
        $saved = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        return $saved['result']['total'].'점'.(isset($saved['feedback']) ? ' · 피드백 포함' : '').(isset($saved['note']) ? ' · 특기사항 포함' : '');
    }

    /** @return array{score:string,feedback:string,note:string,published:string} */
    private static function stateLabels(array $row): array
    {
        $confirmed = self::savedTotal($row['confirmed']);
        $published = self::savedTotal($row['published']);
        $feedback = $row['feedback'];
        return [
            'score'=>ClassProblemAssessment::scoreApproved($row) ? '점수 승인 '.$confirmed
                : ($confirmed !== null ? '이전 승인 '.$confirmed.' (다시 승인 필요)' : (empty($row['result']) ? '점수 없음' : '점수 제안 (승인 전)')),
            'feedback'=>ClassProblemAssessment::feedbackApproved($row) ? '피드백 승인'
                : (ClassProblemAssessment::hasFeedback($feedback) ? '피드백 작성됨 (승인 전)' : '피드백 없음'),
            'note'=>['none'=>'특기사항 없음','draft'=>'특기사항 초안','approved'=>'특기사항 승인','recheck'=>'특기사항 재확인 필요'][ClassProblemAssessment::noteState($row)],
            'published'=>$published === null ? '비공개'
                : '공개 '.$published.(ClassProblemAssessment::publishedCurrent($row) ? '' : ' (이전 결과)'),
        ];
    }

    /** @return list<array{0:string,1:string}> label and tone of the badges shown in a student card */
    private static function badges(array $row, bool $report): array
    {
        $score = ClassProblemAssessment::scoreApproved($row) ? ['점수 승인','success']
            : (empty($row['result']) ? [(string) $row['status'],'neutral'] : ['점수 미승인','warning']);
        if (!$report) { return [$score]; }
        $feedback = ClassProblemAssessment::feedbackApproved($row) ? ['피드백 승인','success']
            : (ClassProblemAssessment::hasFeedback($row['feedback']) ? ['피드백 초안','info'] : ['피드백 없음','neutral']);
        $note = ['none'=>['특기사항 없음','neutral'],'draft'=>['특기사항 초안','info'],'approved'=>['특기사항 승인','success'],
            'recheck'=>['특기사항 재확인 필요','warning']][ClassProblemAssessment::noteState($row)];
        $published = ($row['published'] ?? null) === null ? ['미공개','neutral']
            : (ClassProblemAssessment::publishedCurrent($row) ? ['공개','success'] : ['공개 후 수정','warning']);
        return [$score, $feedback, $note, $published];
    }

    private static function badge(array $badge): string
    {
        return '<span class="ojp-badge'.($badge[1] !== 'neutral' ? ' ojp-badge--'.$badge[1] : '').'">'.self::e($badge[0]).'</span>';
    }

    /** Rows of the chosen deployment, name search and status filter, in roster order. */
    private static function visibleRows(array $rows, array $view, bool $report): array
    {
        $deployment = (int) ($view['deployment'] ?? 0);
        $query = mb_strtolower(trim((string) ($view['q'] ?? '')), 'UTF-8');
        $filter = (string) ($view['filter'] ?? 'all');
        return array_filter($rows, static function (array $row) use ($deployment, $query, $filter, $report): bool {
            if ($deployment > 0 && (int) $row['version'] !== $deployment) { return false; }
            if ($query !== '' && !str_contains(mb_strtolower((string) $row['name'], 'UTF-8'), $query)) { return false; }
            $approved = ClassProblemAssessment::scoreApproved($row);
            return match ($report ? 'r-'.$filter : 'g-'.$filter) {
                'g-pending' => !empty($row['result']) && !$approved,
                'g-approved' => $approved,
                'g-none' => empty($row['result']),
                'r-unpublished' => ($row['published'] ?? null) === null,
                'r-published' => ($row['published'] ?? null) !== null && ClassProblemAssessment::publishedCurrent($row),
                'r-stale' => ($row['published'] ?? null) !== null && !ClassProblemAssessment::publishedCurrent($row),
                default => true,
            };
        });
    }

    /** 배포본 선택 줄, shared by 제출 현황, 평가 and 보고서 so the chosen deployment follows the teacher. */
    public static function deploymentFilter(int $id, string $phase, array $deployments, string $className, array $view, array $filters): string
    {
        $html = '<form class="ojp-filter-bar ojp-class-assessment__filters" method="get" action="/oj-console/classes/'.$id.'/progress" role="search" aria-label="배포본과 학생 찾기">'
            .'<input type="hidden" name="assessment" value="'.self::e($phase).'">'
            .'<label class="ojp-field">배포본 <select class="ojp-select" name="deployment"><option value="0">전체 배포본</option>';
        foreach ($deployments as $version=>$deployment) {
            $html .= '<option value="'.(int) $version.'"'.((int) ($view['deployment'] ?? 0) === (int) $version ? ' selected' : '').'>'
                .self::e($className.' · 문제 풀이 평가 ('.(int) $version.'판) · '.(int) $deployment['students'].'명').'</option>';
        }
        $html .= '</select></label><label class="ojp-field">학생 이름 <input class="ojp-input" type="search" name="q" value="'.self::e($view['q'] ?? '').'"></label>'
            .'<label class="ojp-field">상태 <select class="ojp-select" name="filter">';
        foreach ($filters as $value=>$label) {
            $html .= '<option value="'.self::e($value).'"'.(($view['filter'] ?? 'all') === $value ? ' selected' : '').'>'.self::e($label).'</option>';
        }
        return $html.'</select></label><button class="ojp-button" type="submit">새로고침</button></form>';
    }

    private static function link(int $id, string $phase, array $view, int $student): string
    {
        $query = ['assessment'=>$phase];
        if ((int) ($view['deployment'] ?? 0) > 0) { $query['deployment'] = (int) $view['deployment']; }
        if (($view['q'] ?? '') !== '') { $query['q'] = (string) $view['q']; }
        if (($view['filter'] ?? 'all') !== 'all') { $query['filter'] = (string) $view['filter']; }
        $query['student'] = $student;
        return '/oj-console/classes/'.$id.'/progress?'.http_build_query($query, '', '&').($phase === 'grading' ? '#assessment-grades' : '#assessment-report');
    }

    /** Left student list with checkboxes; the selected card opens in the right panel. */
    private static function learnerList(int $id, string $phase, string $formId, array $rows, int $selected, array $view): string
    {
        $html = '<ul class="ojp-class-assessment__list" aria-label="학생 목록">';
        foreach ($rows as $student=>$row) {
            $result = $row['result'] ?? null;
            $html .= '<li'.((int) $student === $selected ? ' aria-current="true"' : '').'>'.self::pick($formId, (int) $student, $row)
                .'<a class="ojp-class-assessment__name" href="'.self::e(self::link($id, $phase, $view, (int) $student)).'">'.self::e($row['name'])
                .' <small>'.(int) $row['version'].'판 · '.($result ? (int) $result['total'].' / '.(int) $result['maximum'].'점' : self::e($row['status'])).'</small></a>'
                .'<span class="ojp-class-assessment__badges">';
            foreach (self::badges($row, $phase === 'report') as $badge) { $html .= self::badge($badge); }
            $html .= '</span></li>';
        }
        return $html.'</ul>';
    }

    /** @return array{0:?int,1:?int} previous and next student in the visible list */
    private static function neighbours(array $rows, int $selected): array
    {
        $ids = array_map('intval', array_keys($rows));
        $at = array_search($selected, $ids, true);
        if ($at === false) { return [null, null]; }
        return [$ids[$at - 1] ?? null, $ids[$at + 1] ?? null];
    }

    private static function stepper(int $id, string $phase, array $view, array $rows, int $selected): string
    {
        [$previous, $next] = self::neighbours($rows, $selected);
        return '<div class="ojp-command-group">'
            .($previous !== null ? '<a class="ojp-button" href="'.self::e(self::link($id, $phase, $view, $previous)).'">이전 학생</a>' : '<span class="ojp-button" aria-disabled="true">이전 학생</span>')
            .($next !== null ? '<a class="ojp-button" href="'.self::e(self::link($id, $phase, $view, $next)).'">다음 학생</a>' : '<span class="ojp-button" aria-disabled="true">다음 학생</span>')
            .'</div>';
    }

    private static function selectedStudent(array $rows, array $view): int
    {
        $wanted = (int) ($view['student'] ?? 0);
        if ($wanted > 0 && isset($rows[$wanted])) { return $wanted; }
        $first = array_key_first($rows);
        return $first === null ? 0 : (int) $first;
    }

    private static function heading(string $title, string $summary, string $bar): string
    {
        return '<div class="ojp-class-assessment__head"><div class="ojp-class-assessment__title"><h2>'.self::e($title).'</h2><p>'.self::e($summary).'</p></div>'.$bar.'</div>';
    }

    /** D-017 평가 step: scores only. Feedback and 특기사항 are written in the 보고서 step. */
    private static function gradingPhase(ClassReport $report, array $state, string $url, string $nonce, string $asset, array $view): string
    {
        return ClassTeacherGradeView::render($report,$state,$url,$nonce,$asset,$view);
    }

    /** Legacy automatic-score presentation retained for old exported report fixtures. */
    private static function legacyGradingPhase(ClassReport $report, array $state, string $url, string $nonce, string $asset, array $view): string
    {
        $id = $report->class()->id();
        $class = $report->class()->name();
        $html = '<section class="ojp-section ojp-class-assessment" id="assessment-grades">';
        if (!$state['rows']) { return $html.'<h2>학생 제출 평가</h2><p>배정된 학생이 없습니다.</p></section>'; }
        $view['filter'] = isset(self::GRADING_FILTERS[$view['filter'] ?? '']) ? $view['filter'] : 'all';
        $rows = self::visibleRows($state['rows'], $view, false);
        $submitted = count(array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['채점 가능','채점 중'], true)));
        $csv = '/oj-console/classes/'.$id.'/progress?'.http_build_query(['assessment'=>'grading','download'=>'csv']
            + ((int) ($view['deployment'] ?? 0) > 0 ? ['deployment'=>(int) $view['deployment']] : []), '', '&');
        $html .= self::deploymentFilter($id, 'grading', $state['deployments'] ?? [], $class, $view, self::GRADING_FILTERS)
            .'<div data-ojp-report>'
            .self::heading('학생 제출 평가', $class.' · 전체 '.count($rows).'명 · 제출 '.$submitted.'명',
                self::bulkBar($id, $url, $nonce, 'class-assessment-grading', 'grading',
                    '<button class="ojp-button ojp-button--primary" name="operation" value="bulk_confirm" data-bulk-op="confirm">점수 일괄 승인</button>'
                    .'<a class="ojp-button" href="'.self::e($csv).'">점수 다운로드(CSV)</a>'
                    .'<a class="ojp-button" href="'.self::e(self::link($id, 'grading', $view, 0)).'">새로고침</a>', $rows, $view));
        if (!$rows) { return $html.'<p>조건에 맞는 학생이 없습니다.</p></div></section>'; }
        $selected = self::selectedStudent($rows, $view);
        $row = $rows[$selected];
        $result = $row['result'];
        $version = (int) $row['version'];
        $html .= '<p>체크한 학생이 있으면 그 학생만, 없으면 목록의 학생 전체를 처리합니다. 점수는 제출 기록과 루브릭으로 계산되고, 교사가 승인해야 확정됩니다.</p>'
            .'<div class="ojp-class-assessment__split">'.self::learnerList($id, 'grading', 'class-assessment-grading', $rows, $selected, $view)
            .'<div class="ojp-class-assessment__panel" aria-label="선택한 학생"><div class="ojp-class-assessment__head"><div class="ojp-class-assessment__title"><h3>'
            .self::e($row['name']).' · '.$version.'판</h3><p>'.self::e(self::stateLabels($row)['score']).'</p></div>'.self::stepper($id, 'grading', $view, $rows, $selected).'</div>'
            .'<section class="ojp-class-assessment__section"><h4>제출과 점수</h4>'.($result ? self::result($result) : '<p>'.self::e($row['status']).'</p>');
        if ($result) {
            $html .= '<form method="post" action="'.self::e($url).'">'.$nonce
                .'<input type="hidden" name="class_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$version.'">'
                .'<input type="hidden" name="student" value="'.$selected.'"><input type="hidden" name="result_revision" value="'.(int) $row['revision'].'">'
                .'<input type="hidden" name="fingerprint" value="'.ClassProblemAssessment::fingerprint($version, $result).'">'
                .self::returnFields('grading', $view, $selected)
                .'<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" name="operation" value="confirm"'
                .(ClassProblemAssessment::scoreApproved($row) ? ' disabled' : '').'>'.(ClassProblemAssessment::scoreApproved($row) ? '점수 승인됨' : '점수 승인').'</button>'
                .'<a class="ojp-button" href="'.self::e(self::link($id, 'report', $view, $selected)).'">보고서 단계에서 피드백·특기사항 쓰기</a></div></form>';
        }
        $html .= '<p><a class="ojp-action-link" href="/oj-console/classes/'.$id.'/progress?assessment=receipts&amp;deployment='.$version.'#assessment-learner-'.$selected.'">제출 원문 보기</a></p></section></div></div>';
        return $html.'</div>'.($asset !== '' ? '<script src="'.self::e($asset).'" defer></script>' : '').'</section>';
    }

    /** 결과 공개 확인 창: score scope, approved feedback and the opt-in "특기사항도 공개". */
    private static function publishDialog(string $dialogId, string $formId, string $title, string $submit): string
    {
        $field = static fn(string $name, string $extra): string => ' form="'.$formId.'" name="'.$name.'"'.$extra;
        return '<dialog class="ojp-side-sheet" id="'.$dialogId.'" aria-labelledby="'.$dialogId.'-title" data-publish-dialog="'.$formId.'">'
            .'<div class="ojp-side-sheet__head"><h2 id="'.$dialogId.'-title">'.self::e($title).'</h2>'
            .'<button class="ojp-button" type="button" data-ojp-dialog-close>닫기</button></div><div class="ojp-side-sheet__body">'
            .'<p data-publish-summary aria-live="polite">점수를 승인한 학생만 공개합니다. 점수 미승인 학생은 건너뜁니다.</p>'
            .'<input type="hidden"'.$field('publish_options', ' value="1"').'>'
            .'<fieldset class="ojp-fieldset"><legend>점수 공개 범위</legend>'
            .'<label class="ojp-check"><input type="radio"'.$field('publish_scope', ' value="criteria" checked').'> 총점과 기준별 점수</label>'
            .'<label class="ojp-check"><input type="radio"'.$field('publish_scope', ' value="total"').'> 총점만</label></fieldset>'
            .'<label class="ojp-check"><input type="checkbox"'.$field('publish_feedback', ' value="1" checked').'> 피드백 공개 (승인된 학생만)</label>'
            .'<label class="ojp-check"><input type="checkbox"'.$field('publish_notes', ' value="1" data-publish-notes').'> 특기사항도 공개 (승인된 학생만)</label>'
            .'<p>특기사항은 이 칸을 켠 공개에만 포함됩니다. 공개 뒤 피드백이나 특기사항을 고치거나 승인하면 다시 공개해야 학생 화면에 반영됩니다.</p></div>'
            .'<div class="ojp-side-sheet__foot"><button class="ojp-button" type="button" data-ojp-dialog-close>취소</button>'
            .$submit.'</div></dialog>';
    }

    /** Shared documents stay inside the original report step and use the native, frozen deployment. */
    private static function workflowReport(ClassReport $report,array $state,string $url,string $nonce,string $asset,array $view):string
    {
        $connection=$view['workflow'];$data=$connection['state'];$context=$data['context'];$id=$report->class()->id();$version=(int)$context['assignment'];
        $return='/oj-console/classes/'.$id.'/progress?assessment=report&deployment='.$version;
        $assets=$connection['assets'];
        $initial=json_encode(['actor'=>$connection['actor'],'state'=>$data,'step'=>'report',
            'workbenchUrl'=>$return,'resultUrl'=>'/assessments/result','assets'=>['pdfScript'=>$assets['pdf']]],
            JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);
        $choices='';
        foreach($state['deployments']??[] as $number=>$deployment) {
            $choices.='<option value="'.(int)$number.'"'.((int)$number===$version?' selected':'').'>'.(int)$number.'판 · '.(int)$deployment['students'].'명</option>';
        }
        if($choices==='')$choices='<option value="'.$version.'">'.$version.'판</option>';
        $html='<section id="assessment-report" data-class-workflow-documents><form class="ojp-filter-bar" method="get" action="/oj-console/classes/'.$id.'/progress">'
            .'<input type="hidden" name="assessment" value="report"><label class="ojp-field">평가 배포판 <select class="ojp-select" name="deployment">'.$choices.'</select></label>'
            .'<button class="ojp-button" type="submit">배포판 보기</button>'
            .'<a class="ojp-button" href="'.self::e('/oj-console/classes/'.$id.'/progress?assessment=grading&deployment='.$version.'&student='.$context['student']).'">이 학생 원래 루브릭으로 채점</a></form>'
            .'<link rel="stylesheet" href="'.self::e($assets['css']).'">'
            .'<section class="ojp-af" data-af-root data-class-workflow-source="core-classes">'
            .'<header class="ojp-af__heading"><div><h2>'.self::e($report->class()->name().' · 평가 문서').'</h2><p data-af-summary></p></div><button type="button" class="ojp-button" data-af-save-next>저장 후 다음 학생</button></header>'
            .'<form hidden data-af-transport action="'.self::e($connection['actionUrl']).'">'.$connection['nonce'].'</form>'
            .'<div class="ojp-af__toolbar"><button class="ojp-button" type="button" data-af-roster-toggle aria-expanded="true" aria-controls="class-document-roster">학생 명단 접기</button>'
            .'<nav class="ojp-tabs" aria-label="평가 문서 작업"><button class="ojp-button" type="button" data-af-step="feedback">피드백</button><button class="ojp-button" type="button" data-af-step="note">특기사항</button><button class="ojp-button" type="button" data-af-step="report">보고서</button><button class="ojp-button" type="button" data-af-step="publication">공개</button></nav></div>'
            .'<p data-af-status class="ojp-notice" role="status" aria-live="polite"></p>'
            .'<div class="ojp-af__mobile" role="group" aria-label="평가 영역"><button type="button" class="ojp-button" data-af-pane="roster">학생</button><button type="button" class="ojp-button" data-af-pane="evidence">제출·근거</button><button type="button" class="ojp-button" data-af-pane="review">루브릭·문서</button></div>'
            .'<div class="ojp-af__body"><aside id="class-document-roster" class="ojp-af__roster" data-af-roster aria-label="이 배포판 학생 명단"></aside><section class="ojp-af__evidence" data-af-evidence aria-label="현재 학생의 원본 평가 근거"></section><section class="ojp-af__review" data-af-review aria-label="독립 평가 문서"></section></div>'
            .'<section class="ojp-af__batch" data-af-batch aria-label="선택 학생 일괄 문서 작업"></section>'
            .'<script type="application/json" data-af-initial>'.$initial.'</script><noscript><p>공통 문서 작업에는 JavaScript가 필요합니다. 원래 기록과 출력은 아래에 보존되어 있습니다.</p></noscript></section>';
        $legacyView=$view;unset($legacyView['workflow']);$legacyView['workflowPrimary']=true;
        $legacy=self::reportPhase($report,$state,$url,$nonce,$asset,$legacyView);
        $legacy=preg_replace('/id="assessment-report"/','id="assessment-report-legacy"',$legacy,1);
        return $html.'<details class="ojp-section" data-class-legacy-documents><summary>기존 수기 문구·공개 이력·학생별 출력</summary>'.$legacy.'</details></section>'
            .'<script src="'.self::e($assets['js']).'" defer></script>';
    }

    /** D-017 보고서 step: feedback, 특기사항, publication and printing per student. */
    private static function reportPhase(ClassReport $report, array $state, string $url, string $nonce, string $asset, array $view): string
    {
        $id = $report->class()->id();
        $class = $report->class()->name();
        $html = '<section class="ojp-section ojp-class-assessment" id="assessment-report">';
        if (!$state['rows']) { return $html.'<h2>보고서</h2><p>배정된 학생이 없습니다.</p></section>'; }
        $view['filter'] = isset(self::REPORT_FILTERS[$view['filter'] ?? '']) ? $view['filter'] : 'all';
        $rows = self::visibleRows($state['rows'], $view, true);
        $published = count(array_filter($rows, static fn(array $r): bool => ($r['published'] ?? null) !== null));
        $html .= self::deploymentFilter($id, 'report', $state['deployments'] ?? [], $class, $view, self::REPORT_FILTERS)
            .'<div data-ojp-report data-report-work-source="/oj-console/classes/'.$id.'/progress?assessment=report&amp;student_work=1" data-report-title="'.self::e($class.' 문제 풀이 평가 학생별 보고서').'">'
            .self::heading('보고서', $class.' · 전체 '.count($rows).'명 · 공개 '.$published.'명',
                self::bulkBar($id, $url, $nonce, 'class-assessment-report', 'report',
                    '<button class="ojp-button" name="operation" value="bulk_feedback_approve" data-bulk-op="feedback_approve">피드백 일괄 승인</button>'
                    .'<button class="ojp-button" name="operation" value="bulk_note_approve" data-bulk-op="note_approve">특기사항 일괄 승인</button>'
                    .'<button class="ojp-button ojp-button--primary" type="button" data-ojp-dialog-open="class-assessment-publish-bulk">결과 일괄 공개</button>'
                    .'<button class="ojp-button" type="button" data-report-print>학생별 보고서 출력</button>'
                    .'<label class="ojp-check"><input type="checkbox" data-report-include-work> 학생 작성 내용 포함</label>', $rows, $view))
            .self::publishDialog('class-assessment-publish-bulk', 'class-assessment-report', '결과 일괄 공개',
                '<button class="ojp-button ojp-button--primary" form="class-assessment-report" name="operation" value="bulk_publish">공개</button>')
            .'<p>피드백·특기사항 승인과 결과 공개는 점수를 승인한 학생만 할 수 있습니다. 보고서 출력은 체크한 학생, 체크하지 않으면 평가 기록이 있는 학생 전체를 한 장씩 인쇄합니다.</p>';
        $sheets = '';
        foreach ($rows as $student=>$row) {
            $sheets .= '<template data-report-sheet="'.(int) $student.'">'.self::sheet($class, $row, (string) ($state['today'] ?? '')).'</template>';
        }
        if (!$rows) { return $html.'<p>조건에 맞는 학생이 없습니다.</p></div></section>'; }
        $selected = self::selectedStudent($rows, $view);
        $html .= '<div class="ojp-class-assessment__split">'.self::learnerList($id, 'report', 'class-assessment-report', $rows, $selected, $view)
            .self::reportPanel($id, $rows[$selected], $selected, $url, $nonce, $view, $rows).'</div>';
        return $html.$sheets.'</div>'.($asset !== '' ? '<script src="'.self::e($asset).'" defer></script>' : '').'</section>';
    }

    private static function reportPanel(int $id, array $row, int $student, string $url, string $nonce, array $view, array $rows): string
    {
        $version = (int) $row['version'];
        $approvedScore = ClassProblemAssessment::scoreApproved($row);
        $labels = self::stateLabels($row);
        $common = $nonce.'<input type="hidden" name="class_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$version.'">'
            .'<input type="hidden" name="student" value="'.$student.'"><input type="hidden" name="result_revision" value="'.(int) $row['revision'].'">'
            .self::returnFields('report', $view, $student);
        $html = '<div class="ojp-class-assessment__panel" aria-label="선택한 학생"><div class="ojp-class-assessment__head"><div class="ojp-class-assessment__title"><h3>'
            .self::e($row['name']).' · '.$version.'판</h3><p>'.self::e($labels['score'].' · '.$labels['published']).'</p></div>'
            .self::stepper($id, 'report', $view, $rows, $student).'</div>';
        if (!$approvedScore) {
            $html .= '<p class="ojp-class-assessment__notice">점수를 승인한 뒤 피드백·특기사항을 승인하고 결과를 공개할 수 있습니다. 초안은 지금 저장할 수 있습니다. '
                .'<a class="ojp-action-link" href="'.self::e(self::link($id, 'grading', $view, $student)).'">평가 단계로 이동</a></p>';
        }
        $html .= '<section class="ojp-class-assessment__section" aria-labelledby="assessment-feedback-'.$student.'"><h4 id="assessment-feedback-'.$student.'">피드백 <small>'
            .self::e($labels['feedback']).'</small></h4><form method="post" action="'.self::e($url).'">'.$common.'<div class="ojp-class-assessment__fields">';
        foreach (ClassProblemAssessment::FEEDBACK_FIELDS as $key=>$label) {
            $html .= '<label class="ojp-field">'.$label.' <textarea class="ojp-textarea" name="feedback_'.$key.'" rows="3" maxlength="4000">'
                .self::e($row['feedback'][$key]).'</textarea></label>';
        }
        $html .= '</div><p>학생에게 직접 하는 말로 씁니다. 내용을 고치면 피드백 승인이 해제됩니다.</p>'
            .'<div class="ojp-command-group"><button class="ojp-button" name="operation" value="feedback">저장</button>'
            .'<button class="ojp-button" name="operation" value="feedback_approve"'.($approvedScore ? '' : ' disabled').'>피드백 승인</button></div></form></section>';
        $note = $row['note'];
        $guide = '';
        foreach (ClassProblemAssessment::NOTE_GUIDE as $line) { $guide .= '<li>'.self::e($line).'</li>'; }
        $html .= '<section class="ojp-class-assessment__section" aria-labelledby="assessment-note-'.$student.'"><h4 id="assessment-note-'.$student.'">특기사항 <small>'
            .self::e($labels['note']).'</small></h4><form method="post" action="'.self::e($url).'">'.$common
            .'<label class="ojp-field">교사 관찰·평가 근거 (선택: 성취기준) <textarea class="ojp-textarea" name="note_basis" rows="3" maxlength="4000">'
            .self::e($note['basis']).'</textarea></label>'
            .'<label class="ojp-field">특기사항 (500자 이내) <textarea class="ojp-textarea" name="note_text" rows="4" maxlength="'.ClassProblemAssessment::NOTE_LIMIT.'">'
            .self::e($note['text']).'</textarea></label><p>현재 '.mb_strlen($note['text'], 'UTF-8').'자 / '.ClassProblemAssessment::NOTE_LIMIT.'자</p>'
            .'<details><summary>특기사항 작성 방법</summary><ul>'.$guide.'</ul></details>'
            .'<p>문장을 고치면 특기사항 승인이 해제되고, 근거만 바꾸면 재확인 필요로 표시됩니다. '
            .(!empty($view['workflowPrimary'])?'기존 수기 기록입니다. 새 문서의 AI·직접 작성, 승인과 공개는 위 평가 문서에서 이어갑니다.':'이 영역은 교사가 직접 작성하는 기존 수기 기록입니다.').'</p>'
            .'<div class="ojp-command-group"><button class="ojp-button" name="operation" value="note">저장</button>'
            .'<button class="ojp-button" name="operation" value="note_approve"'.($approvedScore ? '' : ' disabled').'>특기사항 승인</button></div></form></section>';
        $result = $row['result'] ?? null;
        if ($result) {
            $dialog = 'class-assessment-publish-'.$student;
            $form = 'class-assessment-publish-form-'.$student;
            $html .= '<section class="ojp-class-assessment__section"><h4>결과 공개</h4><p>'.self::e($labels['published']).'</p>'
                .'<form id="'.$form.'" method="post" action="'.self::e($url).'">'.$common
                .'<input type="hidden" name="fingerprint" value="'.ClassProblemAssessment::fingerprint($version, $result).'"></form>'
                .'<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="button" data-ojp-dialog-open="'.$dialog.'"'
                .($approvedScore ? '' : ' disabled').'>결과 공개 (이 학생만)</button></div>'
                .self::publishDialog($dialog, $form, $row['name'].' 결과 공개',
                    '<button class="ojp-button ojp-button--primary" form="'.$form.'" name="operation" value="publish">공개</button>')
                .'</section>';
        }
        return $html.'</div>';
    }

    /** One printed page. Teacher copies include unapproved content; the footer states what is approved and public. */
    public static function sheet(string $class, array $row, string $today): string
    {
        $result = $row['result'] ?? null;
        if (!$result && ($row['confirmed'] ?? null) !== null) { $result = json_decode($row['confirmed'], true, 512, JSON_THROW_ON_ERROR)['result']; }
        $html = '<article class="ojp-report-sheet"><header class="ojp-report-sheet__head"><div><p class="ojp-report-sheet__meta">문제 풀이 평가 · '
            .self::e($class).'</p><h2>'.self::e($class).' 문제 풀이 평가 ('.(int) $row['version'].'판)</h2></div>'
            .'<div class="ojp-report-sheet__student">'.self::e($row['name']).'</div></header>';
        $html .= $result
            ? '<div class="ojp-report-sheet__score"><span>점수</span><strong>'.(int) $result['total'].' / '.(int) $result['maximum'].'</strong></div>'
            : '<div class="ojp-report-sheet__score"><span>결과</span><strong>'.self::e($row['status']).'</strong></div>';
        if ($result && $result['criteria']) {
            $html .= '<table><thead><tr><th>평가 기준</th><th>수준</th><th>점수</th></tr></thead><tbody>';
            foreach ($result['criteria'] as $criterion) {
                $level = $criterion['level'];
                $html .= '<tr><td>'.self::e($criterion['name']).'</td><td>'.self::e(trim($level['label'].' '.$criterion['solved'].'/'.$criterion['count'].'개 해결'))
                    .'</td><td>'.(int) $level['score'].' / '.(int) $criterion['maximum'].'</td></tr>';
            }
            $html .= '</tbody></table>';
        } elseif ($result && isset($result['exception'])) {
            $html .= '<p>'.self::e($result['exception']).' 루브릭 배점</p>';
        }
        foreach (ClassProblemAssessment::FEEDBACK_FIELDS as $key=>$label) {
            $html .= self::sheetSection($label, (string) ($row['feedback'][$key] ?? ''));
        }
        $html .= self::sheetSection('특기사항', (string) ($row['note']['text'] ?? ''));
        $published = $row['published'] ?? null;
        $status = (ClassProblemAssessment::scoreApproved($row) ? '점수 승인' : '점수 미승인').' · '
            .(ClassProblemAssessment::feedbackApproved($row) ? '피드백 승인' : '피드백 미승인').' · '
            .(ClassProblemAssessment::noteApproved($row) ? '특기사항 승인' : (ClassProblemAssessment::noteState($row) === 'recheck' ? '특기사항 재확인 필요' : '특기사항 미승인')).' · '
            .($published === null ? '비공개' : (ClassProblemAssessment::publishedCurrent($row) ? '공개됨' : '이전 결과 공개됨')
                .' (특기사항 '.(ClassProblemAssessment::storedPublishOptions($published)['notes'] ? '공개 포함' : '공개 미포함').')');
        return $html.'<footer class="ojp-report-sheet__foot"><span>작성일 '.self::e($today).'</span><span>'.self::e($status).'</span></footer></article>';
    }

    private static function sheetSection(string $label, string $text): string
    {
        return '<section class="ojp-report-sheet__section"><h3>'.self::e($label).'</h3>'
            .(trim($text) !== '' ? '<p>'.self::e($text).'</p>' : '<p class="ojp-report-sheet__empty">작성하지 않음</p>').'</section>';
    }

    /** CSV of the visible deployment's scores for the 점수 다운로드 button. */
    public static function csv(array $state, int $deployment): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['학생','판','상태','점수','만점','점수 승인','공개'], ',', '"', '');
        foreach ($state['rows'] as $row) {
            if ($deployment > 0 && (int) $row['version'] !== $deployment) { continue; }
            $result = $row['result'] ?? null;
            $cells = [(string) $row['name'], (string) (int) $row['version'], (string) $row['status'],
                $result ? (string) $result['total'] : '', $result ? (string) $result['maximum'] : '',
                ClassProblemAssessment::scoreApproved($row) ? '승인' : '미승인',
                ($row['published'] ?? null) === null ? '비공개' : (ClassProblemAssessment::publishedCurrent($row) ? '공개' : '이전 결과 공개')];
            // Neutralise spreadsheet formulas in teacher-visible names.
            fputcsv($out, array_map(static fn(string $c): string => preg_match('/^[=+\-@\t\r]/', $c) === 1 ? "'".$c : $c, $cells), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    private static function result(array $result): string
    {
        $html = '<strong>'.$result['total'].' / '.$result['maximum'].'점</strong><ul>';
        if(isset($result['exception']))$html.='<li>'.self::e($result['exception']).' 루브릭 배점</li>';
        foreach ($result['criteria'] as $criterion) {
            $level = $criterion['level'];
            $html .= '<li>'.self::e($criterion['name']).' · '.$criterion['solved'].'/'.$criterion['count'].'개 해결 · '
                .self::e($level['label']).' '.$level['min'].'~'.$level['max'].'개 = '.$level['score'].'점';
            if ($criterion['evidence']) { $html .= ' (해결 문제 '.implode(', ', array_keys($criterion['evidence'])).')'; }
            $html .= '</li>';
        }
        return $html.'</ul>';
    }
}
