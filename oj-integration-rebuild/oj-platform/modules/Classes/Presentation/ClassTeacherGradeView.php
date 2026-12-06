<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassReport;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;

/** Roster, original evidence and editable rubric remain separate working regions. */
final class ClassTeacherGradeView
{
    private static function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function render(ClassReport $report,array $state,string $url,string $nonce,string $asset,array $view=[]):string
    {
        $id=$report->class()->id();$deployment=(int)($view['deployment']??0);
        $rows=array_filter($state['rows'],static fn($r)=>$deployment===0||$r['version']===$deployment);
        $selected=(int)($view['student']??0);if(!isset($rows[$selected])){$selected=(int)(array_key_first($rows)??0);}
        $base='/oj-console/classes/'.$id.'/progress?assessment=grading';
        $html='<section class="ojp-workspace ojp-workspace--review ojp-class-assessment ojp-native-grade" data-ui-rebuild="20261204" data-ojp-workspace-kind="grade" data-ojp-density="compact">'
            .'<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h2>학생 제출 평가</h2><p>'.self::e($report->class()->name()).' · 조회 '.count($rows).'명 · 저장과 확정은 별도이며 확정해도 자동 공개되지 않습니다.</p></div>'
            .'<div class="ojp-workspace__actions"><a class="ojp-button" href="'.$base.'">새로고침</a><a class="ojp-button" href="/oj-console/classes/'.$id.'/progress?assessment=receipts">제출 현황</a></div></header>';
        if(!$selected){return $html.'<p>선택한 배포 판에 배정된 학생이 없습니다.</p></section>';}
        $row=$rows[$selected];$version=$row['version'];$rubric=$row['assessmentRubric']??null;
        $canBulk=method_exists(ClassProblemAssessment::class,'bulkToken');
        if($canBulk){
            $html.='<form class="ojp-native-grade__batch" method="post" action="'.self::e($url).'" id="native-grade-bulk">'.$nonce.'<input type="hidden" name="class_id" value="'.$id.'"><input type="hidden" name="return_phase" value="grading">'
                .'<p>명단에서 선택한 학생의 현재 계산 점수를 일괄 승인합니다. 직접 채점 초안은 학생 화면에서 확정하세요.</p>'
                .'<div class="ojp-command-group"><button class="ojp-button" name="operation" value="bulk_confirm">점수 일괄 승인</button><a class="ojp-button" href="'.self::e($base.'&download=csv'.($deployment?'&deployment='.$deployment:'')).'">점수 다운로드(CSV)</a></div></form>';
        }
        $html.='<div class="ojp-native-grade__layout"><details open class="ojp-native-grade__roster" data-grade-roster><summary>학생 명단 · '.count($rows).'명</summary><nav aria-label="채점할 학생">';
        foreach($rows as $student=>$r){$label=ClassProblemAssessment::scoreApproved($r)?'확정':(isset($r['teacherGrade']['draft'])?'작성 중':'미채점');
            $href=$base.'&deployment='.$r['version'].'&student='.$student.'#native-grade-student';
            $html.='<div class="ojp-native-grade__student">'.($canBulk?'<label class="ojp-native-grade__selection"><input type="checkbox" form="native-grade-bulk" name="students[]" value="'.$student.'"><span class="ojp-sr-only">'.self::e($r['name']).' 일괄 승인 선택</span></label><input type="hidden" form="native-grade-bulk" name="expect['.$student.']" value="'.self::e(ClassProblemAssessment::bulkToken($r)).'">':'')
                .'<a data-grade-student-link href="'.self::e($href).'"'.($student===$selected?' aria-current="true"':'').'><strong>'.self::e($r['name']).'</strong><span>'.self::e($r['status']).' · '.$label.'</span></a></div>';}
        $html.='</nav></details><section class="ojp-native-grade__evidence" aria-labelledby="native-grade-evidence"><h3 id="native-grade-evidence">제출 근거</h3>'
            .'<p>학생 '.self::e($row['name']).' · 기준 '.$version.'판</p><p>공식 판정과 해결 수는 교사의 점수 입력으로 바뀌지 않습니다.</p>';
        $official=$row['engineResult']??$row['result'];
        if($official){$html.='<p><strong>공식 자동 산출 '.self::e($official['total']).' / '.self::e($official['maximum']).'점</strong></p><div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>평가 기준</th><th>공식 해결 수</th><th>판정 점수</th><th>원본 제출</th></tr></thead><tbody>';
            foreach($official['criteria'] as $criterion){$links=[];foreach($criterion['evidence'] as $problem=>$submission){$links[]='<a href="/submissions/'.(int)$submission.'">#'.(int)$problem.' · 제출 '.(int)$submission.'</a>';}
                $html.='<tr><th scope="row">'.self::e($criterion['name']).'</th><td>'.$criterion['solved'].' / '.$criterion['count'].'</td><td>'.$criterion['level']['score'].' / '.$criterion['maximum'].'</td><td>'.($links?implode('<br>',$links):'해결한 제출 없음').'</td></tr>';}
            $html.='</tbody></table></div>';
        }else{$html.='<p>'.self::e($row['status']).' · 공식 점수 없음</p>';}
        $html.='<a class="ojp-action-link" href="/oj-console/classes/'.$id.'/progress?assessment=receipts&amp;deployment='.$version.'#assessment-learner-'.$selected.'">학생 제출 원문과 판정 확인</a>'
            .'<p class="ojp-muted">제출 판 '.self::e(substr($row['submissionVersion']??'',0,12)).'</p></section>'
            .'<section class="ojp-native-grade__rubric" id="native-grade-student" aria-labelledby="native-grade-title"><h3 id="native-grade-title">'.self::e($row['name']).' · 교사 루브릭 채점</h3>';
        if(!$rubric){return $html.'<p>보관된 기준을 확인한 뒤 직접 채점할 수 있습니다.</p></section></div></section>';}
        $draft=$row['teacherGrade']['draft']??null;$confirmed=$row['teacherGrade']['confirmed']??null;$input=$draft['input']??[];
        $html.='<p>허용 등급을 선택하고 항목별 근거를 작성하세요. 미채점과 0점은 다릅니다.</p>';
        if(!empty($row['teacherGradeStale'])){$html.='<p role="status">이전 확정 뒤 제출·기준 판이 변경되었습니다. 이전 승인·공개본을 보존하고 새 초안을 검토하세요.</p>';}
        if($draft&&!hash_equals($draft['sourceHash'],$row['sourceHash'])){$html.='<p role="status">아래 작성 내용은 이전 제출 판의 초안입니다. 현재 근거와 비교해 새 판으로 저장하세요.</p>';}
        $html.='<form method="post" action="'.self::e($url).'" data-native-grade-form data-grade-key="'.$id.':'.$selected.':'.$version.':'.$row['revision'].':'.self::e($row['sourceHash']).'">'.$nonce;
        $hidden=['class_id'=>$id,'student'=>$selected,'revision'=>$version,'result_revision'=>$row['revision'],'source_hash'=>$row['sourceHash'],
            'command_id'=>'class-grade-'.bin2hex(random_bytes(16)),'draft_hash'=>$draft?R::hash($draft):'',
            'return_phase'=>'grading','return_deployment'=>$deployment,'return_student'=>$selected];
        foreach($hidden as $key=>$value){$html.='<input type="hidden" name="'.$key.'" value="'.self::e($value).'">';}
        foreach($rubric['criteria'] as $criterion){$key=$criterion['id'];$value=$input[$key]??[];$fid='native-grade-'.$selected.'-'.$key;
            $html.='<fieldset class="ojp-native-grade__criterion"><legend>'.self::e($criterion['title']).' · '.$criterion['maximum'].'점</legend><label class="ojp-field" for="'.$fid.'">수행 등급<select class="ojp-select" id="'.$fid.'" name="items['.$key.'][level]" data-grade-level><option value="">미채점</option>';
            foreach($criterion['levels'] as $level){$html.='<option value="'.$level['id'].'" data-score="'.$level['score'].'"'.(($value['level']??'')===$level['id']?' selected':'').'>'.self::e($level['label']).' · '.$level['score'].'점</option>';}
            $html.='</select></label><label class="ojp-field" for="'.$fid.'-evidence">채점 근거<textarea class="ojp-input" id="'.$fid.'-evidence" name="items['.$key.'][evidence]" maxlength="4000" rows="3">'.self::e($value['evidence']??'').'</textarea></label></fieldset>';}
        $html.='<p role="status" data-grade-total>항목별 합계는 저장 시 서버에서 계산합니다.</p><label class="ojp-field">정정 사유 (기존 확정 점수 변경 시 필수)<textarea class="ojp-input" name="teacher_reason" maxlength="2000" rows="2">'.self::e($draft['reason']??'').'</textarea></label>'
            .'<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" name="operation" value="teacher_save">채점 초안 저장</button><button class="ojp-button" name="operation" value="teacher_engine">공식 판정으로 초안 채우기</button>'
            .'<button class="ojp-button" name="operation" value="teacher_confirm" data-grade-confirm'.(!$draft||!hash_equals($draft['sourceHash'],$row['sourceHash'])?' disabled':'').'>저장한 채점 확정</button></div>';
        $ids=array_keys($rows);$next=array_search($selected,$ids,true);$next=$next===false?0:($ids[$next+1]??0);
        if($next){$html.='<button class="ojp-button" name="operation" value="teacher_save_next" data-next-student="'.$next.'">초안 저장 후 다음 학생</button><input type="hidden" name="next_student" value="'.$next.'">';}
        $html.='<p data-grade-local-status aria-live="polite"></p></form>';
        if($confirmed){$html.='<p>최근 교사 확정 '.self::e($confirmed['result']['total']).' / '.self::e($confirmed['result']['maximum']).'점 · '.self::e($confirmed['confirmedAt']).' UTC</p>';}
        if($row['result'] && empty($row['teacherGradeStale'])){
            $html.='<details><summary>현재 계산 점수 승인</summary><p>저장한 직접 채점 초안을 확정하려면 위의 저장한 채점 확정을 사용하세요.</p><form method="post" action="'.self::e($url).'">'.$nonce
                .'<input type="hidden" name="class_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$version.'"><input type="hidden" name="student" value="'.$selected.'">'
                .'<input type="hidden" name="result_revision" value="'.$row['revision'].'"><input type="hidden" name="fingerprint" value="'.ClassProblemAssessment::fingerprint($version,$row['result']).'">'
                .'<input type="hidden" name="return_phase" value="grading"><button class="ojp-button" name="operation" value="confirm"'.(ClassProblemAssessment::scoreApproved($row)?' disabled':'').'>현재 계산 점수 승인</button></form></details>';
        }
        $workflow='/oj-console/assessments/workbench?'.http_build_query(['source'=>'core-classes','evaluation'=>$id,'assignment'=>$version,'student'=>$selected]);
        $html.='<a class="ojp-button" href="'.self::e($workflow).'">피드백 · 특기사항 · 보고서 개별/일괄 작업</a><p>각 문서의 생성·승인은 독립적입니다. 학생 공개는 승인한 판과 선택 범위만 반영합니다.</p></section></div>';
        return $html.($asset!==''?'<script src="'.self::e($asset).'" defer></script>':'').'</section>';
    }
}
