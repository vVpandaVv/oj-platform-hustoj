<?php
declare(strict_types=1);
namespace LearningMaterials\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1,AddonChatContextQueryV1,AddonChatContextV1};
use LearningMaterials\Materials\{Material_Repository,Material_Access,Material_Storage};

final class ChatContextProvider implements AddonChatContextProviderV1
{
    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1
    {
        if ($query->pageKey()==='addon.learning_materials.index' && $query->resourceType()==='catalog') {
            $ids=$query->resourceId();
            if ($ids!=='empty' && !preg_match('/^[1-9][0-9]{0,18}(?:\.[1-9][0-9]{0,18}){0,11}$/D',$ids)) { return null; }
            $access=new Material_Access();$actor=$query->actorUserId();
            $titles=$ids==='empty' ? [] : (new Material_Repository())->public_titles(explode('.', $ids), static fn($material): bool => $access->can_view($actor, [], $material));
            $text=implode("\n",$titles) ?: '이 페이지에서 확인된 전체 공개 자료가 없습니다.';
            return new AddonChatContextV1('catalog',$ids,'학습자료 목록',hash('sha256',$text),[['label'=>'현재 페이지의 전체 공개 자료','kind'=>'text','content'=>$text]]);
        }
        if($query->pageKey()!=='addon.learning_materials.show'||$query->resourceType()!=='material'||preg_match('/^[1-9][0-9]*$/D',$query->resourceId())!==1)return null;
        $id=filter_var($query->resourceId(),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if($id===false)return null;
        $store=new Material_Repository();$material=$store->find($id);
        if(!$material||!$material->is_available())return null;
        $groups=$store->group_ids_for($material->id);
        if(!(new Material_Access())->can_view($query->actorUserId(),$groups,$material))return null;
        $sections=[['label'=>'자료 설명','kind'=>'text','content'=>$material->description?:'등록된 자료 설명이 없습니다.']];
        if(!$material->is_google_link()&&in_array($material->extension,['txt','csv'],true)&&$material->file_size<=12000){
            $text=(new Material_Storage())->read($material->storage_filename);
            if(preg_match('//u',$text)===1&&trim($text)!=='')$sections[]=['label'=>'등록된 UTF-8 텍스트 자료','kind'=>'text','content'=>$text];
        }
        if(count($sections)===1)$sections[]=['label'=>'파일 본문 연결 범위','kind'=>'text','content'=>'첨부 파일·PDF·이미지·외부 Google 문서 본문은 아직 추출되지 않았습니다. 자료 설명만 읽을 수 있으므로 파일을 읽었다고 추측하지 마세요. 필요한 문단을 질문에 함께 제공해 주세요.'];
        return new AddonChatContextV1('material',$query->resourceId(),$material->title,hash('sha256',$material->updated_at),$sections,
            $groups === [] ? 'public' : 'actor_owned',$groups === [] ? 0 : $query->actorUserId());
    }
}
