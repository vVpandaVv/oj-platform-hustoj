<?php
declare(strict_types=1);
namespace EduGames\Addon;

use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Typing\Repository;
use EduGames\Support\Capabilities;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;

/** Central publication controls teacher results; typing measurements stay native. */
final class Workflow_Publication {
    public static function context(int $id,int $student): array {return ['source'=>'edu-games','evaluation'=>(string)$id,'assignment'=>(string)$id,'student'=>$student];}
    public static function many(array $rows,int $student): array {
        $contexts=array_map(static fn(array $row):array=>self::context((int)$row['id'],$student),$rows);
        if(!$contexts)return [];
        try{$gateway=Runtime_Bridge::assessment_workflow();}catch(\Throwable){$gateway=null;}
        if(!$gateway||!method_exists($gateway,'publishedResults'))return array_map(self::unavailable(...),$contexts);
        try {$results=$gateway->publishedResults($student,$contexts);return array_map(static fn(array $context,int $index):array=>self::policy($results[$index]??null,$context),$contexts,array_keys($contexts));}
        catch(\Throwable){return array_map(static fn(array $context):array=>['context'=>$context,'publicationManaged'=>true,'publication'=>null,'published'=>false,'unavailable'=>true],$contexts);}
    }
    public static function one(int $id,int $student): array {
        try{$gateway=Runtime_Bridge::assessment_workflow();}catch(\Throwable){$gateway=null;}
        if(!$gateway||!method_exists($gateway,'publishedResult'))return self::unavailable(self::context($id,$student));
        try{return self::policy($gateway->publishedResult($student,self::context($id,$student)),self::context($id,$student));}
        catch(\Throwable){return ['publicationManaged'=>true,'publication'=>null,'published'=>false,'unavailable'=>true];}
    }
    public static function project(?array $publication,int $id,int $student): ?array {
        if(is_array($publication)&&($publication['publicationManaged']??null)===false)return null;
        $publication=self::policy($publication,self::context($id,$student));
        $snapshot=$publication['publication']??null;
        $base=function_exists('home_url')?home_url('/assessments/result'):'/assessments/result';
        return ['managed'=>true,'published'=>is_array($snapshot),'unavailable'=>!empty($publication['unavailable']),
            'url'=>$base.'?'.http_build_query(self::context($id,$student)),'score'=>is_array($snapshot)?($snapshot['score']??null):null];
    }
    public static function workspace(array $rows,int $student,bool $statusOnly): array {
        $records=array_map(static function(array $row):array {preg_match('/^typing:([1-9][0-9]*):/D',$row['ref'],$m);return ['id'=>(int)($m[1]??0)];},$rows);
        $publications=self::many($records,$student);
        foreach($rows as $index=>&$row){$policy=self::policy($publications[$index]??null,self::context((int)$records[$index]['id'],$student));if($policy['publicationManaged']===false)continue;
            unset($row['score'],$row['max_score'],$row['rubric'],$row['approved_feedback'],$row['approved_note']);
            if($row['state']==='published'||$row['state']==='confirmed')$row['state']='submitted';
            $snapshot=$policy['publication']??null;if(!is_array($snapshot))continue;$row['state']='published';$row['url']=self::project($policy,(int)$records[$index]['id'],$student)['url'];
            if(!$statusOnly){if(isset($snapshot['score'])){$row['score']=$snapshot['score']['total'];$row['max_score']=$snapshot['score']['maximum'];}if(isset($snapshot['rubric']))$row['rubric']=$snapshot['rubric'];foreach(['feedback','note'] as $kind)if(isset($snapshot[$kind]['body']))$row['approved_'.$kind]=$snapshot[$kind]['body'];}
        }unset($row);return $rows;
    }
    private static function unavailable(array $context): array {return ['context'=>$context,'publicationManaged'=>true,'publication'=>null,'published'=>false,'unavailable'=>true,'status'=>503];}
    private static function policy(mixed $value,array $context): array {
        if(!is_array($value)||!is_bool($value['publicationManaged']??null)||isset($value['context'])&&$value['context']!==$context)return self::unavailable($context);
        if($value['publicationManaged']===false)return $value;
        return array_key_exists('publication',$value)&&($value['publication']===null||is_array($value['publication']))?$value:self::unavailable($context);
    }
    public static function authorizeBatch(int $actor,array $context): array {
        global $wpdb;
        if($actor!==get_current_user_id()||$actor<1||!Capabilities::can_play())throw new \DomainException('학생 공개 결과 권한을 확인하세요.',403);
        $contexts=$context['publicationContexts']??null;
        if(!is_array($contexts)||!$contexts||count($contexts)>100)throw new \DomainException('공개 결과 조회 범위를 확인하세요.',403);
        $ids=[];
        foreach($contexts as $item){
            if(!is_array($item)||($item['source']??null)!=='edu-games'||($item['student']??null)!==$actor
                ||!is_string($item['evaluation']??null)||!preg_match('/^[1-9][0-9]{0,17}$/D',$item['evaluation'])||($item['assignment']??null)!==$item['evaluation'])throw new \DomainException('학생 평가 문맥을 확인하세요.',403);
            $ids[]=(int)$item['evaluation'];
        }
        $ids=array_values(array_unique($ids));$marks=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare('SELECT e.* FROM '.Repository::table('evaluations').' e INNER JOIN '.Repository::table('targets')." t ON t.evaluation_id=e.id WHERE t.user_id=%d AND e.status<>'draft' AND e.id IN ($marks)",$actor,...$ids),ARRAY_A);
        if(!is_array($rows)||count($rows)!==count($ids))throw new \DomainException('현재 배정된 평가를 확인하세요.',403);
        $groups=[];$gateway=Runtime_Bridge::contexts();
        foreach($rows as $row){$allowed=false;$config=json_decode((string)$row['config_json'],true,64,JSON_THROW_ON_ERROR);
            foreach($config['contexts']??[] as $target){if(($target['type']??null)!=='group'||!is_string($target['id']??null))continue;$group=$target['id'];
                if(!array_key_exists($group,$groups)){$decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,'group',$group,'participate',$actor));$groups[$group]=$decision?->isAllowed()&&$decision->snapshot()?->lifecycleState()==='active';}
                $allowed=$allowed||$groups[$group];}
            if(!$allowed)throw new \DomainException('현재 그룹 참여 권한을 확인하세요.',403);
        }
        return ['teacher'=>false,'authorizedContexts'=>$contexts];
    }
}
