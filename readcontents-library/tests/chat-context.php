<?php
declare(strict_types=1);
require __DIR__.'/lesson-routing.php';
use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1;
use ReadContents\Library\Addon\ChatContextProvider;
use ReadContents\Library\Editor\PublicSite\PlateHtmlRenderer;

$fixture=[
    ['type'=>'h2','children'=>[['text'=>'첫 제목']]],
    ['type'=>'p','children'=>[['text'=>'앞 설명']]],
    ['type'=>'h2','children'=>[['text'=>'다음 제목']]],
    ['type'=>'toc','children'=>[['text'=>'']]],
    ['type'=>'code_block','children'=>[['type'=>'code_line','children'=>[['text'=>'a = 1']]],['type'=>'code_line','children'=>[['text'=>'print(a)']]]]],
];
$plain=(new PlateHtmlRenderer())->render($fixture);
$marked=(new PlateHtmlRenderer())->renderForChat($fixture);
readerCheck(preg_replace('/ data-rcis-chat-block="[0-9]+"/','',$marked)===$plain,'Chat markers preserve exact heading, TOC, code and wrapper output.');
$extract=new ReflectionMethod(ChatContextProvider::class,'text');
readerCheck($extract->invoke(null,['type'=>'equation','texExpression'=>'x^2+y^2'])==='x^2+y^2','Math source remains available as text.');
readerCheck($extract->invoke(null,['type'=>'tr','children'=>[['text'=>'a'],['text'=>'b']]])==="a\tb",'Table columns retain their boundaries.');
readerCheck(!str_contains($extract->invoke(null,['type'=>'p','children'=>[['text'=>'공개 문장']],'metadata'=>'PRIVATE_METADATA']),'PRIVATE_METADATA'),'Internal node metadata is never exported.');
$provider=new ChatContextProvider();$query=new AddonChatContextQueryV1(7,'addon.readcontents_library.topic','lesson',$py->id.'.0');
readerCheck($provider->context($query)!==null,'A published lesson uses the actual repository and publication policy.');
$repo->updateNode($py->parentId,['status'=>'draft']);
readerCheck($provider->context($query)===null,'A hidden ancestor blocks chatbot evidence too.');
$repo->updateNode($py->parentId,['status'=>'published']);
readerCheck($provider->context(new AddonChatContextQueryV1(7,'addon.readcontents_library.topic','lesson',$py->id.'.99999'))===null,'Out-of-range paragraph does not fall back to unrelated content.');
$fixture[] = ['type'=>'table','children'=>[
    ['type'=>'tr','children'=>[['type'=>'td','children'=>[['text'=>'Name']]],['type'=>'td','children'=>[['text'=>'Count']]]]],
    ['type'=>'tr','children'=>[['type'=>'td','children'=>[['text'=>'Rows']]],['type'=>'td','children'=>[['text'=>'2']]]]],
]];
$repo->saveLessonDocument($py->id, ['plateValue'=>$fixture,'revision'=>$repo->getLessonDocument($py->id)->revision]);
$paragraph = $provider->context(new AddonChatContextQueryV1(7,'addon.readcontents_library.topic','lesson',$py->id.'.4'));
$text = $paragraph?->sections()[0]['content'] ?? '';
readerCheck(str_contains($text, "a = 1\nprint(a)"),'Selected lesson code retains its original lines in server evidence.');
readerCheck(str_contains($text, "Name\tCount\nRows\t2"),'Nearby lesson table retains its rows and columns in the same evidence.');
readerCheck(str_contains($text,'다음 제목')&&!str_contains($text,'첫 제목'),'Only the selected lesson window reaches the chatbot.');
$overview=routingOverview($repo->getNode($repo->getNode($repo->getNode($py->parentId)->parentId)->parentId)->slug);
$marker=readerDom((string)$overview->body())->query('//*[@data-ojp-chat-context]')->item(0);
$catalog=json_decode($marker->getAttribute('data-ojp-chat-context'),true,512,JSON_THROW_ON_ERROR);
$queryFor=static fn($key,$ids)=>new AddonChatContextQueryV1(7,$key,'catalog',$ids);
readerCheck($provider->context($queryFor($catalog['page_key'],$catalog['resource_id']))!==null,'Rendered overview supplies a readable server-side title selection.');
$currentTitle=$repo->getNode($py->id)->title;
readerCheck(str_contains($provider->context($queryFor('addon.readcontents_library.topic_overview',$py->id))->sections()[0]['content'],$currentTitle),'Public lesson title is projected.');
$repo->updateNode($py->parentId,['status'=>'draft']);
readerCheck(!str_contains($provider->context($queryFor('addon.readcontents_library.topic_overview',$py->id))->sections()[0]['content'],$currentTitle),'Unpublished ancestor removes the title after rendering.');
$repo->updateNode($py->parentId,['status'=>'published']);
echo "ReadContents chat: 13 additional checks passed.\n";
