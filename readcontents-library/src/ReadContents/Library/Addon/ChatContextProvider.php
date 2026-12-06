<?php
declare(strict_types=1);
namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1,AddonChatContextQueryV1,AddonChatContextV1};
use ReadContents\Library\Editor\Content\ContentAccessPolicy;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\PublicSite\OptionalReadingBlocks;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class ChatContextProvider implements AddonChatContextProviderV1
{
    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1
    {
        if ($query->resourceType() === 'catalog') { return CatalogChat::read($query, new ContentRepository()); }
        if ($query->pageKey() !== 'addon.readcontents_library.topic') { return null; }
        if ($query->resourceType()!=='lesson' || preg_match('/^([1-9][0-9]*)\.([0-9]{1,5})$/D',$query->resourceId(),$match)!==1) { return null; }
        $store=new ContentRepository(); $lesson=$store->getNode($match[1]);
        if (!(new ContentAccessPolicy($store->getNode(...)))->canReadLesson($lesson)) { return null; }
        if (!(new TopicSharing($store->getNode(...)))->canRead($query->actorUserId(), $lesson)) { return null; }
        $document=$store->getLessonDocument($lesson->id);
        $blocks=OptionalReadingBlocks::forReader($document->plateValue,$store,true); $index=(int)$match[2];
        if (!isset($blocks[$index])) { return null; }
        $content=implode("\n\n",array_map(self::text(...),array_slice($blocks,max(0,$index-2),5)));
        if (trim($content)==='') { $content='이 부분은 이미지·미디어 중심입니다. 이미지 내용을 직접 읽을 수 없습니다.'; }
        return new AddonChatContextV1('lesson',$query->resourceId(),$lesson->title.' · 현재 문단 주변',(string)$document->revision,
            [['label'=>'현재 문단과 주변 최대 5개 블록 (전체 레슨 아님)','kind'=>'text','content'=>$content]]);
    }

    private static function text(array $node): string
    {
        if(in_array($node['type']??'', ['equation','inline_equation','inline-equation'],true))return (string)($node['texExpression']??$node['tex']??'');
        if (is_string($node['text']??null)) { return $node['text']; }
        $children=$node['children']??[];
        if (!is_array($children)) { return ''; }
        $separator=in_array($node['type']??'', ['tr','table-row'],true)?"\t":(in_array($node['type']??'', ['code_block','code-block'],true)?"\n":(in_array($node['type']??'', ['p','h1','h2','h3','code_line','code-line'],true)?'':"\n"));
        return implode($separator,array_map(static fn($child):string=>is_array($child)?self::text($child):'', $children));
    }
}
