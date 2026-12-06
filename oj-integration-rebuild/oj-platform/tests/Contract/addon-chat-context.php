<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1,AddonChatContextProviderDefinitionV1,AddonChatContextQueryV1,AddonChatContextV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonManifest,AcceptedAddonCatalog,AddonCatalogEntry,AddonLearningChatPageContext,AddonManifestBuilder};

require __DIR__.'/addon-native-learning.php';
$GLOBALS['chat_test_identity'] = 7;
function get_current_user_id(): int { return $GLOBALS['chat_test_identity']; }
function wp_set_current_user(int $id): object { $GLOBALS['chat_test_identity']=$id; return (object)['ID'=>$id]; }
$chatChecks=0;
$check=static function(bool $ok,string $message)use(&$chatChecks):void{++$chatChecks;if(!$ok){throw new RuntimeException($message);}};
$reject=static function(callable $fn)use($check):void{try{$fn();}catch(InvalidArgumentException){$check(true,'invalid DTO rejected');return;}$check(false,'Invalid chat DTO accepted.');};
$chatProvider=new class implements AddonChatContextProviderV1 {
    public int $calls=0; public string $mode='ok'; public string $version='1'; public ?AddonChatContextQueryV1 $last=null;
    public function context(AddonChatContextQueryV1 $query):?AddonChatContextV1 {
        ++$this->calls;$this->last=$query;
        if (get_current_user_id() !== $query->actorUserId()) { throw new RuntimeException('Wrong worker actor'); }
        if($this->mode==='throw'){throw new RuntimeException('PRIVATE_PROVIDER_FAILURE');}
        if($this->mode==='none'){return null;}
        return new AddonChatContextV1('exercise',$this->mode==='wrong_resource'?'999':$query->resourceId(),'공개 예시',$this->version,
            [['label'=>'예시코드','kind'=>'code','content'=>'basic.showNumber(1)']],$this->mode==='other_owner'?'actor_owned':'public',$this->mode==='other_owner'?99:0);
    }
};
$chatDefinition=new AddonChatContextProviderDefinitionV1('addon.native_test.chat',['addon.native_test.page','addon.native_test.teacher'],$chatProvider);
$makeManifest=static fn(array $defs):AddonManifest=>new AddonManifest('native_test','1.0.0',__FILE__,'^2.5','^1.9','Chat test','',[],
    [new \CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1('addon.native_test.teacher','/oj-console/addons/native-test',$handler,'view')],
    [new \CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1('addon.native_test.page','/oj-addons/native-test',$handler,'view')],[],[],[],[],chatContextProviders:$defs);
$chatCatalog=new AcceptedAddonCatalog();$chatCatalog->commitAndFreeze([new AddonCatalogEntry('native-test',$makeManifest([$chatDefinition]),'accepted','')]);
$chatErrors=new class implements \CodingPanda\OjPlatform\Kernel\Error\ErrorReporter{public int $count=0;public function report(Throwable $error):void{++$this->count;}};
$permissions->allowed=true;$permissions->console=true;$flags->enabled=true;
$gateway=new AddonLearningChatPageContext($chatCatalog,$permissions,$flags,$chatErrors);
$selected=['provider_key'=>'addon.native_test.chat','page_key'=>'addon.native_test.page','resource_type'=>'exercise','resource_id'=>'40'];
$resolved=$gateway->resolve(7,$selected);
$check($resolved!==null&&$resolved['evidence']['sections'][0]['content']==='basic.showNumber(1)'&&$chatProvider->last->actorUserId()===7,'Only selected authorized evidence is returned for the explicit actor.');
$hash=$resolved['hash'];$chatProvider->version='2';
$GLOBALS['chat_test_identity']=0;
$check($gateway->resolve(7,$selected)!==null && get_current_user_id()===0,'Sessionless job reads as its authorized learner and restores anonymous identity.');
$chatProvider->mode='none';
$check($gateway->resolve(7,$selected)===null && get_current_user_id()===0,'Revoked resource is denied and identity restored.');
$chatProvider->mode='ok';$GLOBALS['chat_test_identity']=8;
$check($gateway->resolve(7,$selected)===null && get_current_user_id()===8,'An unrelated logged-in user cannot read for another actor.');
$GLOBALS['chat_test_identity']=7;
$check($gateway->resolve(7,$selected)['hash']!==$hash,'Evidence version changes invalidate the input hash.');
foreach ([['provider_key'=>'addon.other.chat'],['page_key'=>'addon.other.page'],['resource_id'=>'../../secret'],['resource_id'=>40],['extra'=>'PRIVATE_BODY']] as $bad) {
    $before=$chatProvider->calls;$check($gateway->resolve(7,array_replace($selected,$bad))===null&&$chatProvider->calls===$before,'Unknown, foreign and malformed selectors never reach a provider.');
}
$before=$chatProvider->calls;$permissions->allowed=false;
$check($gateway->resolve(7,$selected)===null&&$chatProvider->calls===$before,'Page capability is checked before provider invocation.');$permissions->allowed=true;
$flags->enabled=false;$check($gateway->resolve(7,$selected)===null&&$chatProvider->calls===$before,'Disabled addons cannot be read.');$flags->enabled=true;
$permissions->console=false;$check($gateway->resolve(7,array_replace($selected,['page_key'=>'addon.native_test.teacher']))===null,'Console evidence additionally requires console access.');$permissions->console=true;
foreach (['wrong_resource','other_owner','throw','none'] as $mode) {$chatProvider->mode=$mode;$check($gateway->resolve(7,$selected)===null,'Wrong resource, foreign ownership and provider failures are closed.');}
$check($chatErrors->count===3,'Provider exceptions and invalid responses are reported without returning their body.');
$empty=new AcceptedAddonCatalog();$empty->commitAndFreeze([]);$chatProvider->mode='ok';$before=$chatProvider->calls;
$check((new AddonLearningChatPageContext($empty,$permissions,$flags,$chatErrors))->resolve(7,$selected)===null&&$chatProvider->calls===$before,'Uninstalled or rejected addons have no active provider.');
$reject(fn()=>new AddonChatContextQueryV1(0,'addon.native_test.page','exercise','40'));
$reject(fn()=>new AddonChatContextProviderDefinitionV1('addon.native_test.chat',[],$chatProvider));
$reject(fn()=>new AddonChatContextV1('exercise','40','Title','1',[['label'=>'code','kind'=>'html','content'=>'<script>secret</script>']]));
$reject(fn()=>new AddonChatContextV1('exercise','40','Title','1',[['label'=>'code','kind'=>'code','content'=>str_repeat('x',12001)]]));
$reject(fn()=>new AddonChatContextV1('exercise','40','Title','1',[['label'=>'code','kind'=>'code','content'=>'x']],'actor_owned',0));
$reject(fn()=>new AddonChatContextV1('exercise','40','Title','1',[['label'=>'code','kind'=>'code','content'=>'x','secret'=>'not allowed']]));
$builder=new AddonManifestBuilder();$builder->manifest('native_test','1.0.0',__FILE__,'^2.5','^1.9','Chat test','');$builder->chatContextProvider($chatDefinition);
$check($builder->close()->contributionCounts()['chat_context_provider']===1,'The optional builder registers the new contribution without changing the old interface.');
$check(str_contains((string)file_get_contents(dirname(__DIR__,2).'/docs/development-c-28-addon-extension-api.html'),'if ($addon instanceof AddonChatContextManifestBuilderV1)'), 'The documented optional registration example must use the actual public interface.');
echo "Addon chat context: {$chatChecks} checks passed.\n";
