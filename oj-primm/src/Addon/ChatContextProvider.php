<?php
declare(strict_types=1);
namespace OjPrimm\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1,AddonChatContextQueryV1,AddonChatContextV1};
use OjPrimm\Core\Plugin;

final class ChatContextProvider implements AddonChatContextProviderV1
{
    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1
    {
        if ($query->resourceType()!=='activity' || preg_match('/^[1-9][0-9]*$/D',$query->resourceId())!==1) { return null; }
        $id=filter_var($query->resourceId(),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)return null;
        try{$view=Plugin::chatService($query->actorUserId())->learningChatView($id);}
        catch(\DomainException){return null;}
        if($view['stale']??true)return null;
        $stage=$view['attempt']['current_stage'];
        $descriptor=current(array_filter($view['stages'],static fn(array $item):bool=>$item['key']===$stage))?:['key'=>$stage];
        $descriptor=array_intersect_key($descriptor,array_flip(['key','label','prompt','questions','task','hints','tests','starter_code']));
        if($stage==='predict'){unset($descriptor['tests'],$descriptor['starter_code']);}
        elseif(!in_array($stage,['modify','make'],true)){unset($descriptor['starter_code']);}
        $visible=['stage'=>$stage,'instructions'=>$descriptor,'objectives'=>$view['lesson_summary']['objectives']??[]];
        if ($stage!=='predict') { $visible['expected_output']=$view['demo']['expected_output']??''; $visible['explanation']=$view['demo']['explanation']??''; }
        $sections=[['label'=>'현재 공개된 PRIMM 단계 (아직 열리지 않은 단계·교사용 해설 제외)','kind'=>'text','content'=>json_encode($visible,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]];
        if (trim($view['demo']['code']??'')!=='') { $sections[]=['label'=>'공개 예제 코드','kind'=>'code','content'=>$view['demo']['code']]; }
        return new AddonChatContextV1('activity',$query->resourceId(),$view['activity']['title'],
            hash('sha256',json_encode([$view['activity']['revision']??0,$view['attempt']['version']??0,$stage])), $sections,'actor_owned',$query->actorUserId());
    }
}
