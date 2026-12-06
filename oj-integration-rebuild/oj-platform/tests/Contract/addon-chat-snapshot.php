<?php
declare(strict_types=1);
require __DIR__.'/addon-chat-context.php';
use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextCallbackV1,AddonChatContextProviderDefinitionV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonLearningChatPageContext,AcceptedAddonCatalog,AddonCatalogEntry};

$snapshotProvider=AddonChatContextCallbackV1::workspace('실습','공개 학습 설명',[
    'code'=>['label'=>'본인 코드','kind'=>'code'],'output'=>['label'=>'본인 출력','kind'=>'text'],
]);
$snapshotDefinition=new AddonChatContextProviderDefinitionV1('addon.native_test.chat',['addon.native_test.page'],$snapshotProvider);
$snapshotCatalog=new AcceptedAddonCatalog();$snapshotCatalog->commitAndFreeze([new AddonCatalogEntry('native-test',$makeManifest([$snapshotDefinition]),'accepted','')]);
$snapshots=new AddonLearningChatPageContext($snapshotCatalog,$permissions,$flags,$chatErrors);
$workspace=array_replace($selected,['resource_type'=>'workspace','resource_id'=>'current']);
$result=$snapshots->resolveSnapshot(7,$workspace,['code'=>'print("현재 코드")']);
$check($result!==null&&$result['evidence']['sections'][2]['content']==='print("현재 코드")','Explicit learner snapshots preserve the selected code.');
$check(str_contains($result['evidence']['sections'][1]['content'],'서버가 검증한'),'Browser observations cannot be described as verified execution results.');
$check($snapshots->resolve(7,$workspace)['hash']!==$result['hash'],'Including workspace data changes the evidence hash.');
$check($snapshots->resolveSnapshot(7,$workspace,['code'=>'changed'])['hash']!==$result['hash'],'Changing a snapshot invalidates queued evidence.');
foreach([[],['api_key'=>'PRIVATE'],['code'=>['unexpected'=>'object']],['code'=>''],['code'=>str_repeat('x',12001)],['code'=>"\xFF"]] as $bad){
    $check($snapshots->resolveSnapshot(7,$workspace,$bad)===null,'Unknown, nested, empty or oversized workspace data is rejected.');
}
$permissions->allowed=false;
$check($snapshots->resolveSnapshot(7,$workspace,['code'=>'private'])===null,'Workspace data does not bypass page capability checks.');$permissions->allowed=true;
$check($gateway->resolveSnapshot(7,$selected,['code'=>'private'])===null,'Legacy context providers do not implicitly accept browser content.');
$check($snapshots->resolveSnapshot(7,array_replace($workspace,['resource_id'=>'other']),['code'=>'private'])===null,'A workspace cannot select another resource or account.');

$chatClass=new ReflectionClass(\CodingPanda\OjPlatform\Modules\AI\Application\LearningChatService::class);
$chatService=$chatClass->newInstanceWithoutConstructor();
$unavailable=$chatClass->getMethod('screenUnavailableAnswer');
$noSnapshot=['page'=>['resource_type'=>'workspace'],'workspace_snapshot_included'=>false,'screen_context'=>'connected'];
$check($unavailable->invoke($chatService,$noSnapshot,'이 코드를 설명해 주세요')!==null,'A workspace description alone cannot pretend to contain the current source.');
$check($unavailable->invoke($chatService,$noSnapshot,"이 코드를 설명해 주세요\n```python\nprint(1)\n```")===null,'Code supplied in the question does not require a workspace snapshot.');
$check($unavailable->invoke($chatService,$noSnapshot,'이전 대화의 코드를 설명해 주세요')===null,'Past conversation references are not treated as current-screen claims.');
$check($unavailable->invoke($chatService,array_replace($noSnapshot,['workspace_snapshot_included'=>true]),'이 코드를 설명해 주세요')===null,'Explicitly included workspace source can be discussed.');
echo "Addon chat snapshot: {$chatChecks} checks passed (includes context regressions).\n";
