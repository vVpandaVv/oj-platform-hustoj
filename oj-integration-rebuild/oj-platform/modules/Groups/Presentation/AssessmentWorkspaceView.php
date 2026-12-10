<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation;

use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;

/** Server-rendered originals, with small progressive enhancements for previews and batch selection. */
final class AssessmentWorkspaceView
{
    private static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function json(array $v):string{return self::e(json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
    private static function input(string $label,string $name,mixed $value='',string $type='text',string $extra=''):string
    {
        $id='gaf-'.bin2hex(random_bytes(5));$attrs=' id="'.$id.'" name="'.self::e($name).'" '.$extra;
        return '<label class="ojp-field" for="'.$id.'">'.self::e($label).($type==='textarea'?'<textarea class="ojp-input"'.$attrs.' rows="3">'.self::e($value).'</textarea>'
            :'<input class="ojp-input" type="'.$type.'"'.$attrs.' value="'.self::e($value).'">').'</label>';
    }
    private static function select(string $label,string $name,array $options,mixed $value='',string $extra=''):string
    {
        $id='gas-'.bin2hex(random_bytes(5));$out='<label class="ojp-field" for="'.$id.'">'.self::e($label).'<select class="ojp-select" id="'.$id.'" name="'.self::e($name).'" '.$extra.'>';
        foreach($options as $key=>$text){$out.='<option value="'.self::e($key).'"'.((string)$key===(string)$value?' selected':'').'>'.self::e($text).'</option>';}
        return $out.'</select></label>';
    }
    private static function form(array $env,string $operation,array $base,string $extra=''):string
    {
        return '<form method="post" action="'.self::e($env['action']).'" data-assessment-form data-operation="'.$operation.'" data-base="'.self::json($base).'" '.$extra.'>'.$env['nonce']
            .'<input type="hidden" name="operation" value="'.$operation.'"><input type="hidden" name="payload">';
    }
    private static function end(string $button,string $extra=''):string
    {
        return '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">'.$button.'</button>'.$extra.'</div><p role="status" data-assessment-status></p></form>';
    }
    public static function shell(string $title,int $group,array $groups,string $body,array $env):string
    {
        $picker='<form method="get" class="ojp-ga__group">'.self::select('관리 그룹','group',$groups,$group).'<button class="ojp-button">그룹 열기</button></form>';
        return '<section class="ojp-workspace ojp-workspace--document ojp-ga" data-ui-rebuild="20261204" data-ojp-workspace-kind="document" data-ojp-density="compact"><header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>'.self::e($title).'</h1><p>확정 자료와 수기 점수를 모아 보고서를 작성하세요. 저장·승인·공개 상태를 각각 확인할 수 있습니다.</p></div><div class="ojp-workspace__actions">'.$picker.'</div></header>'
            .'<nav class="ojp-ga__navigation ojp-tabs" aria-label="통합 평가"><a href="/oj-console/groups/'.$group.'/gradebook">그룹 성적표</a><a href="/oj-console/assessments/manual?group='.$group.'"'.(($env['section']??'')==='manual'?' aria-current="page"':'').'>외부·수기 평가</a><a href="/oj-console/assessments/reports?group='.$group.'"'.(($env['section']??'')==='reports'?' aria-current="page"':'').'>교사 평가 보고서</a></nav>'
            .'<div class="ojp-workspace__canvas">'.$body.'</div><noscript>미리보기·검증·선택 일괄 작업에는 자바스크립트가 필요합니다. 저장 자료 조회와 다운로드는 계속 사용할 수 있습니다.</noscript></section>'
            .'<link rel="stylesheet" href="'.self::e($env['css']).'"><script src="'.self::e($env['js']).'" defer></script>';
    }
    public static function manualList(int $group,array $activities,array $source,array $env):string
    {
        $body='<section><h2>외부·수기 평가 원장</h2><p>외부 총점과 교사의 항목별 루브릭 채점은 별도 형식입니다. 학생 점수는 초안 저장 후 교사가 확정해야 보고서 근거가 됩니다.</p>';
        if(!$activities){$body.='<p>등록된 수기 평가가 없습니다. 아래에서 수행평가를 등록하세요.</p>';}
        else{$body.='<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>평가</th><th>형식</th><th>수행일</th><th>기준 판</th><th>반영 배점</th></tr></thead><tbody>';
            foreach($activities as $a){$body.='<tr><th scope="row"><a class="ojp-table-title" href="/oj-console/assessments/manual/'.$a['id'].'">'.self::e($a['title']).'</a></th><td>'.($a['mode']==='total'?'외부 총점':'루브릭 직접 채점').'</td><td>'.self::e($a['definition']['date']).'</td><td>'.$a['revision'].'</td><td>'.$a['definition']['maximum'].'</td></tr>';}$body.='</tbody></table></div>';}
        return $body.'</section><section><h2>수기 평가 등록</h2>'.self::definition($group,null,$source,$env).'</section>';
    }
    private static function criterion(array $criterion,int $index):string
    {
        $levels=$criterion['levels']??[['id'=>'l0','label'=>'미도달','score'=>0],['id'=>'l1','label'=>'충족','score'=>100]];
        $body='<fieldset data-ga-criterion data-id="'.self::e($criterion['id']??'c1').'"><legend>루브릭 항목 '.($index+1).'</legend>'
            .self::input('항목 이름','criterion-title',$criterion['title']??'').self::input('항목 만점','criterion-maximum',$criterion['maximum']??100,'number','min="0" step="0.0001" required')
            .self::select('허용 점수 규칙','criterion-rule',['fixed'=>'등급별 고정 점수','range'=>'명시한 연속 범위'],$criterion['rule']??'fixed','data-ga-rule')
            .'<div data-ga-range>'.self::input('점수 간격','criterion-step',$criterion['step']??1,'number','min="0.0001" step="0.0001"').'</div>'
            .'<div data-ga-levels><p>등급과 점수는 배포 기준으로 고정됩니다.</p><div data-ga-level-list>';
        foreach($levels as $level){$body.='<div data-ga-level data-id="'.self::e($level['id']).'">'.self::input('등급 이름','level-label',$level['label']).self::input('허용 점수','level-score',$level['score'],'number','min="0" step="0.0001"').'<button class="ojp-button" type="button" data-ga-remove-level>등급 삭제</button></div>';}
        return $body.'</div><button class="ojp-button" type="button" data-ga-add-level>수행 등급 추가</button></div><button class="ojp-button" type="button" data-ga-remove-criterion>항목 삭제</button></fieldset>';
    }
    private static function definition(int $group,?array $activity,array $source,array $env):string
    {
        $d=$activity['definition']??[];$body=self::form($env,'manual.definition',['group'=>$group,'id'=>$activity['id']??0,'revision'=>$activity['revision']??0],'data-ga-definition')
            .self::input('평가 이름','input.title',$d['title']??'','text','maxlength="200" required')
            .self::input('외부 평가 식별자 (중복 방지)','input.reference',$d['reference']??'','text','maxlength="191" required'.($activity?' readonly':''))
            .self::select('점수 입력 형식','input.mode',['total'=>'외부 수행 점수·원점수 총점','rubric'=>'교사 항목별 루브릭 채점'],$d['mode']??'total','data-ga-mode')
            .self::input('실제 수행일','input.date',$d['date']??date('Y-m-d'),'date','required')
            .self::input('통합 평가 반영 배점','input.maximum',$d['maximum']??20,'number','min="0.0001" step="0.0001" required')
            .'<div data-ga-total>'.self::input('기본 원만점','input.rawMaximum',$d['rawMaximum']??100,'number','min="0.0001" step="0.0001"').'</div><div data-ga-rubric><div data-ga-criteria>';
        foreach($d['rubric']['criteria']??[[]] as $i=>$criterion){$body.=self::criterion($criterion,$i);}
        $body.='</div><button class="ojp-button" type="button" data-ga-add-criterion>루브릭 항목 추가</button><p>필수 항목 전체의 등급·허용 점수·채점 근거를 검사하고 총점은 서버에서 계산합니다.</p></div>';
        $options=[''=>'독립적인 외부 평가 (원본 정정 아님)'];
        foreach($source['records']??[] as $record){$options[$record['provider'].'|'.$record['ref']]=$record['provider'].' · '.$record['title'];}
        $corrects=$d['corrects']??null;$value=$corrects?$corrects['provider'].'|'.$corrects['ref']:'';
        if($corrects&&!isset($options[$value])){$options[$value]=$corrects['provider'].' · '.$corrects['ref'].' (현재 조회 불가)';}
        $body.=self::select('기존 자동·도구 점수 정정 대상','corrects',$options,$value)
            .'<p>정정 대상은 원본 판을 확인하고 원점수를 보존합니다. 통합 보고서에는 원본과 정정 점수를 중복 합산하지 않습니다.</p>';
        if(($source['complete']??false)!==true){$body.='<p role="status">일부 원본 도구를 완전히 조회하지 못했습니다. 원본 정정 점수의 저장·확정은 완전한 재조회가 필요합니다.</p>';}
        if($activity){$body.='<p>기준을 변경하면 이전 확정 원장은 보존되며 새 기준으로 재검토할 때까지 오래된 근거로 표시됩니다.</p>';}
        return $body.self::end($activity?'기준 새 판 저장':'수기 평가 등록');
    }
    public static function manual(array $roster,int $student,array $source,array $env):string
    {
        $a=$roster['activity'];$group=$a['group_id'];$selected=null;$list='<nav aria-label="수기 채점할 학생" class="ojp-ga__roster">';
        foreach($roster['rows'] as $row){if($row['studentId']===$student){$selected=$row;}$list.='<a href="?student='.$row['studentId'].'"'.($row['studentId']===$student?' aria-current="true"':'').'><strong>'.self::e($row['name']).'</strong><span>'.($row['stale']?'이전 기준 확정':($row['confirmed']?'확정':($row['draft']?'초안':'미채점'))).'</span></a>';}
        if(!$selected&&$roster['rows']){$selected=$roster['rows'][0];}$list.='</nav>';
        $archived = !empty($a['archived']);
        $archive = self::form($env, $archived ? 'manual.restore' : 'manual.archive', ['id'=>$a['id'], 'revision'=>$a['archiveRevision'] ?? 0], 'data-ga-archive')
            .'<p data-ga-archive-note>'.($archived ? '보관한 평가입니다. 교사의 제출·점수 조회는 유지되며 학생에게는 숨겨집니다.' : '보관하면 학생에게 이 평가와 관련 공개 보고서를 숨깁니다. 기존 점수와 공개 설정은 보존됩니다.').'</p>'
            .self::end($archived ? '보관 해제' : '평가 보관');
        $body='<header><h2>'.self::e($a['title']).'</h2><p>기준 '.$a['revision'].'판 · 수행일 '.self::e($a['definition']['date']).' · 반영 '.$a['definition']['maximum'].'점</p><a class="ojp-action-link" href="?download=template">입력 템플릿 CSV</a> · <a class="ojp-action-link" href="?download=marks">확정 점수 CSV</a></header>'.$archive.'<div class="ojp-ga__manual">'.$list.'<section>';
        if($selected){$row=$selected;$student=$row['studentId'];$d=$a['definition'];$draft=$row['draft'];$input=$draft['input']??[];
            $base=['id'=>$a['id'],'student'=>$student,'definitionRevision'=>$a['revision'],'revision'=>$row['revision']];
            $body.='<h3>'.self::e($row['name']).' · '.($a['mode']==='total'?'외부 총점':'항목별 루브릭').'</h3>';
            if($row['confirmed']){$result=$row['confirmed']['result'];$body.='<p>현재 확정: 원점수 '.self::e($result['rawTotal']).' / '.$result['rawMaximum'].' → 반영 '.$result['total'].' / '.$result['weight'].'점</p>';}
            if($draft&&$draft['definitionRevision']!==$a['revision']){$body.='<p role="status">이전 기준의 초안입니다. 아래 항목을 현재 기준과 비교해 다시 저장하세요.</p>';}
            $body.=self::form($env,'manual.save',$base,'data-ga-mark');
            if($a['mode']==='total'){$body.=self::input('원점수 (빈칸=미채점, 숫자 0=0점)','input.rawTotal',$input['rawTotal']??'','number','min="0" step="0.0001"')
                .self::input('원만점','input.rawMaximum',$input['rawMaximum']??$d['rawMaximum'],'number','min="0.0001" step="0.0001" required');}
            else{foreach($d['rubric']['criteria'] as $criterion){$key=$criterion['id'];$item=$input['items'][$key]??[];$body.='<fieldset data-ga-mark-item data-id="'.$key.'" data-rule="'.$criterion['rule'].'"><legend>'.self::e($criterion['title']).' · '.$criterion['maximum'].'점</legend>';
                if($criterion['rule']==='fixed'){$options=[''=>'미채점'];foreach($criterion['levels'] as $level){$options[$level['id']]=$level['label'].' · '.$level['score'].'점';}$body.=self::select('허용 수행 등급','level',$options,$item['level']??'');}
                else{$body.=self::input('허용 범위 점수','score',$item['score']??'','number','min="0" max="'.$criterion['maximum'].'" step="'.$criterion['step'].'"');}
                $body.=self::input('항목별 채점 근거','evidence',$item['evidence']??'','textarea','maxlength="4000"').'</fieldset>';}}
            $body.=self::input('점수 출처·증빙 메모','input.evidence',$input['evidence']??'','textarea','maxlength="4000"')
                .self::input('정정 사유 (확정 점수 변경 시 필수)','input.correctionReason',$input['correctionReason']??'','textarea','maxlength="2000"');
            if($d['corrects']){$original=null;foreach($source['records']??[] as $record){if($record['studentId']===$student&&$record['provider']===$d['corrects']['provider']&&$record['ref']===$d['corrects']['ref']){$original=$record;break;}}
                $body.='<p>정정 원본: '.($original?self::e($original['title']).' · '.$original['total'].' / '.$original['maximum'].'점':'현재 학생의 확정 원본을 조회하지 못했습니다.').' · 원본 점수는 보존됩니다.</p><input type="hidden" name="input.sourceHash" value="'.self::e($original['sourceHash']??'').'">';}
            $body.=self::end('학생 점수 초안 저장');
            if($draft){$body.=self::form($env,'manual.confirm',$base+['draftHash'=>R::hash($draft)]).'<p>위 입력칸 변경은 먼저 저장하세요. 이 버튼은 저장된 '.$draft['version'].'판을 확정하며 학생 공개는 하지 않습니다.</p>'.self::end('저장한 점수 확정');}
            $body.='<a class="ojp-action-link" href="/oj-console/assessments/reports?group='.$group.'&student='.$student.'">확정 자료로 통합 보고서 만들기</a>';
        }else{$body.='<p>현재 그룹에 채점할 활성 학생이 없습니다.</p>';}
        $body.='</section></div><section><h2>CSV 선택 가져오기</h2><p>최신 템플릿의 학생 번호와 학생행 revision을 유지하세요. 한 번에 선택한 100명까지 초안으로 저장하고 확정은 따로 합니다. 오류 행은 저장하지 않습니다.</p>'
            .self::form($env,'manual.csv.preview',['id'=>$a['id'],'definitionRevision'=>$a['revision']],'data-ga-csv')
            .'<label class="ojp-field">UTF-8 CSV 파일<input type="file" accept=".csv,text/csv" data-ga-csv-file></label>'
            .self::input('CSV 내용','csv','','textarea','data-ga-csv-text maxlength="1048576" required').self::end('행별 미리보기')
            .'<div data-ga-csv-preview></div></section><section><h2>평가 기준 관리</h2>'.self::definition($group,$a,$source,$env).'</section>';
        return $body;
    }
    public static function reportList(int $group,array $groups,array $roster,array $reports,array $source,int $student,array $env):string
    {
        $body='<section><h2>교사 평가 보고서</h2><p>학생 한 명의 통합 보고서와 그룹 하나의 집계 보고서는 별도 문서입니다. 여러 대상은 각 문서를 개별 생성·승인하는 같은 검사를 일괄 수행합니다.</p>';
        if($reports){$body.=self::form($env,'report.bulk',['kind'=>'approve'],'data-ga-bulk-approve').'<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>선택</th><th>보고서</th><th>범위</th><th>초안</th><th>승인</th><th>공개</th></tr></thead><tbody>';
            foreach($reports as $r){$p=$r['payload'];$target=['id'=>(int)$r['id'],'revision'=>(int)$r['revision'],'draftHash'=>R::hash($p['draft'])];$body.='<tr><td><input type="checkbox" data-ga-report-target value="'.self::json($target).'" aria-label="'.self::e($r['title']).' 승인 선택"></td><th scope="row"><a class="ojp-table-title" href="/oj-console/assessments/reports/'.$r['id'].'">'.self::e($r['title']).'</a></th><td>'.($r['scope']==='group'?'그룹 집계':'학생별').'</td><td>'.$p['draft']['version'].'판</td><td>'.($p['approved']?$p['approved']['version'].'판':'미승인').'</td><td>'.($p['published']?'공개 중':'비공개').'</td></tr>';}
            $body.='</tbody></table></div>'.self::end('선택 보고서 일괄 승인').'<p>보고서 승인은 원본 점수·문구 승인이나 학생 공개와 다릅니다.</p>';}
        else{$body.='<p>이 그룹에 저장된 통합 보고서가 없습니다.</p>';}
        $body.='</section><section><h2>보고서 범위 선택</h2>'.self::form($env,'report.preview',['group'=>$group],'data-ga-report-builder')
            .self::select('개별 문서 종류','scope',['student'=>'학생 1명 통합 보고서','group'=>'그룹 1개 집계 보고서'],'student')
            .self::select('개별 학생','student',$roster,$student?:array_key_first($roster))
            .'<div class="ojp-ga__period">'.self::input('수행일 시작 (선택)','selection.from','','date').self::input('수행일 끝 (선택)','selection.to','','date').'</div><fieldset><legend>근거 도구</legend>';
        foreach(($source['providers']??[])+['core-manual'=>'외부·수기 평가'] as $key=>$label){$body.='<label class="ojp-check"><input type="checkbox" name="providers[]" value="'.self::e($key).'" checked>'.self::e($label).'</label>';}
        $body.='</fieldset><fieldset><legend>포함 요청한 승인 자료</legend>';
        foreach(['score'=>'확정 점수','feedback'=>'승인 피드백','note'=>'승인 특기사항'] as $key=>$label){$body.='<label class="ojp-check"><input type="checkbox" name="selection.includeFields.'.$key.'"'.($key==='score'?' checked':'').'>'.$label.'</label><label class="ojp-check"><input type="checkbox" name="requiredFields[]" value="'.$key.'">'.$label.' 필수 (없으면 보류)</label>';}
        $body.='</fieldset>'.self::input('포함할 평가 ref (선택, 한 줄에 하나)','refs','','textarea')
            .self::input('명시 제외 provider|ref (선택, 한 줄에 하나)','excludedRefs','','textarea')
            .self::select('점수 집계 방법','selection.aggregation',['separate'=>'원점수·만점 개별 제시, 무차별 합산 안 함','weighted'=>'명시 가중치로 100점 환산'],'separate')
            .self::input('가중치 (weighted일 때 provider|ref=양수, 한 줄에 하나)','weights','','textarea')
            .'<fieldset><legend>여러 학생별 보고서 대상 (현재 그룹)</legend>';
        foreach($roster as $id=>$name){$body.='<label class="ojp-check"><input type="checkbox" name="targetStudents[]" value="'.$id.'">'.self::e($name).'</label>';}
        $body.='</fieldset><fieldset><legend>여러 그룹별 집계 보고서 대상</legend>';
        foreach($groups as $id=>$name){$body.='<label class="ojp-check"><input type="checkbox" name="targetGroups[]" value="'.$id.'">'.self::e($name).'</label>';}
        $body.='</fieldset><div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">개별 보고서 근거 미리보기</button><button class="ojp-button" type="button" data-ga-report-preview-bulk>선택 대상 일괄 미리보기</button></div><p role="status" data-assessment-status></p></form><div data-ga-report-preview></div></section>';
        if(($source['complete']??false)!==true){$body.='<p role="status">일부 도구의 원본 조회가 미완료입니다. 미완료 조회를 0점이나 자료 없음으로 취급하지 않으며 새 보고서 생성·승인은 보류됩니다.</p>';}
        return $body;
    }
    public static function report(array $row,array $history,array $env):string
    {
        $p=$row['payload'];$draft=$p['draft'];$base=['id'=>$row['id'],'revision'=>$row['revision']];
        $choices='';$default=$p['approved']?'approved':'draft';$visible=$p[$default];
        foreach(['draft'=>'초안 · 미승인','approved'=>'승인본','published'=>'공개본'] as $kind=>$label){
            $document=$p[$kind]??null;if(!$document){continue;}$version=$document['version']??$document['reportVersion'];
            $url='/oj-console/assessments/reports/'.$row['id'].'?download=pdf-data&version='.$kind.'&reportVersion='.$version;
            $choices.='<option value="'.self::e($url).'" data-body="'.self::e($document['body']).'"'.($kind===$default?' selected':'').'>'.$label.' · '.$version.'판</option>';
        }
        $reader='<section class="ojp-ga__report-reader"><h3>저장한 보고서 보기</h3><label class="ojp-field">보고서 판<select class="ojp-select" data-ga-report-version>'.$choices.'</select></label><article data-ga-report-preview-body class="ojp-report-sheet">'.self::e($visible['body']).'</article><button class="ojp-button" type="button" data-ga-pdf data-pdf-script="'.self::e($env['pdf']??'').'">선택한 보고서 PDF 다운로드</button><p role="status" data-ga-pdf-status></p></section>';
        $body='<header><h2>'.self::e($row['title']).'</h2><p>'.($row['scope']==='group'?'그룹 집계':'학생별').' · 초안 '.$draft['version'].'판 · 승인 '.($p['approved']?$p['approved']['version'].'판':'없음').' · '.($p['published']?'이전 공개 스냅샷 유지 중':'비공개').'</p></header>'
            .$reader.self::form($env,'report.save',$base).self::input('교사 보고서 초안','body',$draft['body'],'textarea','maxlength="60000" data-ga-report-body required').self::end('보고서 초안 저장')
            .self::form($env,'report.approve',$base+['draftHash'=>R::hash($draft)]).'<p>저장한 '.$draft['version'].'판과 원본 근거를 다시 검사합니다. 편집한 내용은 먼저 저장하세요.</p>'.self::end('이 보고서 판 승인');
        if($row['scope']==='student'){$body.=self::form($env,'report.publish',$base).'<fieldset><legend>학생 본인에게 공개할 항목</legend>';
            foreach(['score'=>'확정 점수','feedback'=>'승인 피드백','note'=>'승인 특기사항','report'=>'승인 보고서 본문'] as $key=>$label){$body.='<label class="ojp-check"><input type="checkbox" name="fields.'.$key.'"'.(($p['published']['fields'][$key]??($key==='score'||$key==='report'))?' checked':'').'>'.$label.'</label>';}
            $body.='</fieldset><p>보고서 본문에 포함한 자료는 같은 공개 범위를 선택해야 합니다. 승인 판을 공개하며 새 초안은 자동 반영하지 않습니다.</p>'.self::end('승인 판 학생 공개');
            if($p['published']){$body.=self::form($env,'report.revoke',$base).self::end('학생 공개 회수');}
        }else{$body.='<p>그룹 집계에는 다른 학생의 자료가 포함되어 학생에게 공개하지 않습니다.</p>';}
        $body.='<section><h3>고정한 근거 목록</h3><p>출처 해시 '.self::e($draft['sourceHash']).'</p><div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>학생</th><th>도구·평가</th><th>점수</th><th>근거 판</th></tr></thead><tbody>';
        foreach($draft['basis']['records'] as $r){$body.='<tr><th scope="row">'.self::e($r['studentName']).'</th><td>'.self::e($r['provider'].' · '.$r['title']).'</td><td>'.($r['total']===null?'정량 점수 없음':self::e($r['total'].' / '.$r['maximum'])).'</td><td>'.self::e(is_array($r['version'])?json_encode($r['version'],JSON_UNESCAPED_UNICODE):$r['version']).'</td></tr>';}
        $body.='</tbody></table></div><p>모수 '.$draft['counts']['students'].'명 · 확정 자료 보유 '.$draft['counts']['studentsWithFinal'].'명 · 상태 근거 없음 '.$draft['counts']['noStatusEvidence'].'명</p></section><section><h3>변경·승인·공개 이력</h3><ol>';
        foreach($history as $event){$body.='<li>'.self::e($event['created_at']).' UTC · '.self::e($event['operation']).' · 교사 #'.(int)$event['actor_id'].'</li>';}
        return $body.'</ol></section>';
    }
    public static function student(array $data,array $env=[]):string
    {
        $p=$data['publication'];$body='<article class="ojp-report-sheet ojp-ga"><header><h1>'.self::e($data['title']).'</h1><p>선생님이 승인하고 공개한 '.$p['reportVersion'].'판 · '.self::e($p['publishedAt']).' UTC</p></header>';
        foreach($p['entries'] as $entry){$body.='<section><h2>'.self::e($entry['title']).'</h2>';
            if(array_key_exists('total',$entry)){$body.='<p>'.($entry['total']===null?'정량 점수 없음':self::e($entry['total'].' / '.$entry['maximum']).'점').'</p>';}
            foreach(['feedback'=>'피드백','note'=>'특기사항'] as $key=>$label){if(isset($entry[$key])&&$entry[$key]!==''){$body.='<h3>'.$label.'</h3><p>'.nl2br(self::e($entry[$key])).'</p>';}}$body.='</section>';}
        if($p['body']!==''){$body.='<section><h2>승인 보고서</h2><p>'.nl2br(self::e($p['body'])).'</p></section>';}
        if($env){$body.='<button class="ojp-button" type="button" data-ga-pdf data-pdf-url="/assessments/reports/'.$data['id'].'?download=pdf-data&amp;version=published&amp;reportVersion='.$p['reportVersion'].'" data-pdf-script="'.self::e($env['pdf']).'">보고서 PDF 다운로드</button><p role="status" data-ga-pdf-status></p>';}
        return $body.'</article>'.($env?'<script src="'.self::e($env['js']).'" defer></script>':'');
    }
}
