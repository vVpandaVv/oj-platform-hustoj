<?php
declare(strict_types=1);
namespace EduGames\Typing;

use EduGames\Reports\Roster;

final class Evaluation_Config {
    public static function revision(array $config): string {
        if(empty($config['rubric']))unset($config['rubric']); // Keep existing preview revisions for ungraded assessments.
        return hash('sha256',wp_json_encode(array_intersect_key(array_replace(['lineEnding'=>'enter'],$config),array_flip(['samples','language','durationSeconds','minAccuracy','lineEnding','version','rubric']))));
    }
    public static function build(array $p,?array $old=null,bool $started=false,array $oldTargets=[]): array|\WP_Error {
        $title=is_string($p['title']??null)?sanitize_text_field($p['title']):'';$language=$p['language']??'';
        $seconds=$p['durationSeconds']??300;$threshold=$p['minAccuracy']??95;$max=$p['maxAttempts']??1;$contexts=$p['contexts']??null;$lineEnding=$p['lineEnding']??'enter';
        $version=$p['version']??($old['version']??Rules::VERSION);
        try{$window=Entry_Window::settings($p,$old??[]);$rubric=Rubric::normalize(array_key_exists('rubric',$p)?$p['rubric']:($old['rubric']??[]));}
        catch(\InvalidArgumentException $e){return Service::error($e->getMessage());}
        if($started&&wp_json_encode($rubric)!==wp_json_encode($old['rubric']??[]))return Service::error('응시가 시작된 평가의 루브릭은 바꿀 수 없습니다. 평가 복사를 사용하세요.',409);
        if(!is_string($version)||!Rules::supports($version))return Service::error('채점 기준을 확인하세요.');
        if(!$title||count(Rules::chars($title))>191||!in_array($language,['python','c'],true)||!is_int($seconds)||!in_array($seconds,[60,180,300,600],true)
            ||!is_numeric($threshold)||!is_finite((float)$threshold)||(float)$threshold<70||(float)$threshold>100||!is_int($max)||$max<1||$max>3
            ||!is_array($contexts)||!array_is_list($contexts)||!$contexts||count($contexts)>12||!in_array($lineEnding,['enter','space-enter'],true))return Service::error('평가 제목, 시간, 정확도 또는 대상 그룹을 확인하세요.');
        $sameCode=$old&&$language===$old['language']&&($p['sampleIds']??null)===$old['sampleIds'];
        if($started&&(!$sameCode||$seconds!==$old['durationSeconds']||(float)$threshold!==(float)$old['minAccuracy']||$lineEnding!==($old['lineEnding']??'enter')))return Service::error('응시가 시작되어 코드·시간·채점 조건은 바꿀 수 없습니다. 평가 복사를 사용하세요.',409);
        if($started&&$version!==$old['version'])return Service::error('응시가 시작된 평가의 채점 기준은 바꿀 수 없습니다. 평가 복사를 사용하세요.',409);
        if($started&&$max<$old['maxAttempts'])return Service::error('응시가 시작된 평가는 허용 횟수를 줄일 수 없습니다.',409);
        try{$samples=$sameCode?$old['samples']:Service::chosen($p['sampleIds']??null,$language);}catch(\InvalidArgumentException $e){return Service::error($e->getMessage());}
        $key=static fn($c)=>$c['type'].':'.$c['id'];$previous=[];foreach($old['contexts']??[] as $ref)$previous[$key($ref)]=$ref;
        // Legacy targets store display labels, not context IDs per learner. Keep their original roster intact.
        $keepRoster=$started||in_array('class',array_column($previous,'type'),true);
        $targets=$keepRoster?$oldTargets:[];$refs=[];$seen=[];
        foreach($contexts as $context){
            if(!is_array($context)||!in_array($context['type']??'',['class','group'],true))return Service::error('배부할 그룹을 확인하세요.');
            foreach(['id','revision'] as $field)if(!is_string($context[$field]??null)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,159}$/D',$context[$field]))return Service::error('그룹 목록을 새로 조회하세요.');
            $id=$key($context);if(isset($seen[$id]))return Service::error('같은 대상 그룹을 중복 선택할 수 없습니다.');$seen[$id]=true;
            if($keepRoster&&isset($previous[$id])){$refs[]=$previous[$id];continue;}
            if($context['type']!=='group')return Service::error('새 평가 대상은 그룹만 선택할 수 있습니다.');
            $users=Roster::learners($context['type'],$context['id'],$context['revision']);if(is_wp_error($users))return $users;
            $label=is_string($context['label']??null)?sanitize_text_field($context['label']):$context['id'];
            $ref=['type'=>$context['type'],'id'=>$context['id'],'revision'=>$context['revision'],'label'=>implode('',array_slice(Rules::chars($label),0,191))];$refs[]=$ref;
            foreach($users as $user){
                // Old rows are label lists. Preserve a provable old group before extending a frozen target.
                $groups=$targets[(int)$user]??[];
                foreach($groups as $index=>$name)if(is_int($index)){
                    $matches=array_values(array_filter($previous,static fn($c)=>$c['label']===$name));
                    if(count($matches)===1&&$matches[0]['type']==='group'){
                        unset($groups[$index]);$groups[$matches[0]['id']]=$name;
                    }
                }
                $groups[$ref['id']]=$ref['label'];$targets[(int)$user]=$groups;
            }
        }
        if($keepRoster&&array_diff_key($previous,$seen))return Service::error('기존 배부 명단을 제외할 수 없습니다. 대상을 바꾸려면 평가를 복사하세요.',409);
        if(!$targets||count($targets)>2000)return Service::error('대상 학생은 1~2,000명이어야 합니다.');
        return ['title'=>$title,'targets'=>$targets,'config'=>['language'=>$language,'durationSeconds'=>$seconds,'minAccuracy'=>(float)$threshold,'maxAttempts'=>$max,
            'contexts'=>$refs,'targetCount'=>count($targets),'sampleIds'=>array_column($samples,'id'),'samples'=>$samples,'version'=>$version,'lineEnding'=>$lineEnding]
            +$window+($rubric||isset($old['rubric'])?['rubric'=>$rubric]:[])+(($old['participationPolicyVersion']??null)===1?['participationPolicyVersion'=>1]:[])];
    }
}
