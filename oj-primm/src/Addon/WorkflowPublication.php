<?php
declare(strict_types=1);
namespace OjPrimm\Addon;
use OjPrimm\Core\Plugin;
use OjPrimm\Support\PlatformGateway;

/** Read only, approved public projection; native process records stay intact. */
final class WorkflowPublication {
    public static function context(int $id,int $student): array {return ['source'=>'oj-primm','evaluation'=>(string)$id,'assignment'=>(string)$id,'student'=>$student];}
    private static function gateway(): ?object {try{$runtime=Plugin::runtime();return $runtime&&method_exists($runtime,'assessmentWorkflow')?$runtime->assessmentWorkflow():null;}catch(\Throwable){return null;}}
    public static function many(array $items,int $student): array {
        $contexts=array_map(static fn(array $item):array=>self::context((int)(($item['activity']??$item)['id']),$student),$items);
        if(!$contexts)return [];
        $gateway=self::gateway();if(!$gateway||!method_exists($gateway,'publishedResults'))return array_map(self::unavailable(...),$contexts);
        try{$results=$gateway->publishedResults($student,$contexts);return array_map(static fn(array $context,int $index):array=>self::policy($results[$index]??null,$context),$contexts,array_keys($contexts));}
        catch(\Throwable){return array_map(static fn(array $context):array=>['context'=>$context,'publicationManaged'=>true,'publication'=>null,'published'=>false,'unavailable'=>true],$contexts);}
    }
    public static function one(int $id,int $student): array {
        $gateway=self::gateway();if(!$gateway||!method_exists($gateway,'publishedResult'))return self::unavailable(self::context($id,$student));
        try{return self::policy($gateway->publishedResult($student,self::context($id,$student)),self::context($id,$student));}
        catch(\Throwable){return ['publicationManaged'=>true,'publication'=>null,'published'=>false,'unavailable'=>true];}
    }
    public static function project(?array $publication,int $id,int $student): ?array {
        if(is_array($publication)&&($publication['publicationManaged']??null)===false)return null;
        $publication=self::policy($publication,self::context($id,$student));
        $base=function_exists('home_url')?home_url('/assessments/result'):'/assessments/result';
        return ['managed'=>true,'published'=>is_array($publication['publication']??null),'unavailable'=>!empty($publication['unavailable']),
            'url'=>$base.'?'.http_build_query(self::context($id,$student))];
    }
    public static function workspace(array $rows,int $student,bool $statusOnly): array {
        $records=array_map(static function(array $row):array {preg_match('/^primm\.activity:([1-9][0-9]*)$/D',$row['ref'],$m);return ['id'=>(int)($m[1]??0)];},$rows);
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
        if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인을 확인하세요.',403);
        $access=new PlatformGateway(Plugin::runtime(...));$access->assertRole('learn');
        $contexts=$context['publicationContexts']??null;
        if(!is_array($contexts)||!$contexts||count($contexts)>100)throw new \DomainException('공개 결과 조회 범위를 확인하세요.',403);
        $ids=[];
        foreach($contexts as $item){if(!is_array($item)||($item['source']??null)!=='oj-primm'||($item['student']??null)!==$actor
            ||!is_string($item['evaluation']??null)||!preg_match('/^[1-9][0-9]{0,17}$/D',$item['evaluation'])||($item['assignment']??null)!==$item['evaluation'])throw new \DomainException('학생 활동 문맥을 확인하세요.',403);$ids[]=(int)$item['evaluation'];}
        $ids=array_values(array_unique($ids));$activities=Plugin::repository()->activitiesByIds($ids);
        if(count($activities)!==count($ids))throw new \DomainException('현재 활동을 확인하세요.',403);
        $groups=[];
        foreach($activities as $activity){if(($activity['status']??'active')!=='active'||$activity['context_type']==='design')throw new \DomainException('학생 활동이 공개 중인지 확인하세요.',403);
            $key=$activity['context_type'].':'.$activity['context_id'];if(!isset($groups[$key])){$access->authorize($activity['context_type'],$activity['context_id'],'participate',$actor);$groups[$key]=true;}}
        return ['teacher'=>false,'authorizedContexts'=>$contexts];
    }
}
