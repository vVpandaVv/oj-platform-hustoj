<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit;}
$base=dirname(__DIR__,2);require_once $base.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
require_once dirname(__DIR__).'/Fixtures/ParticipationSqlDatabase.php';
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\SqlParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount,UserIdentity,AccessStatus,RegistrationPolicyProvider};
use CodingPanda\OjPlatform\Modules\Auth\Domain\{UserProfile,RegistrationPolicy};
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SiteBrandingProvider,SiteFooterProvider};
use CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;
$db=new \CodingPanda\OjPlatform\Tests\Fixtures\ParticipationSqlDatabase();$repository=new SqlParticipationRepository($db);$sources=new SourceRegistry();
$scope=['source'=>'fixture','assignment'=>'assessment:1','deployment'=>'deployment:1'];$draft=$scope;$draft['deployment']='draft';$native='not_started';$attempt='attempt:01';$attemptNo=1;$now=time();$allow=true;$selfOwner=false;$nativeStartedAt=null;
$account=new class implements CurrentAccountProvider{public int $actor=5;public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->actor,'u'.$this->actor,'','검사 사용자'),new UserProfile($this->actor,null,null,AccessStatus::Active,false));}};
$sources->register('fixture',static function(int $actor,array $c,string $op,array $p=[])use(&$native,&$attempt,&$allow,&$selfOwner,&$ref,$draft):array{
    if(!$allow||!in_array($actor,[5,7],true)){throw new DomainException('원래 이용 권한 없음',403);}
    return ['authorized'=>true,'teacher'=>$actor===5||($actor===7&&$selfOwner),'scope'=>Context::scope($c),'revision'=>'v1','policyRequired'=>true,'policyScope'=>$draft,'durationSeconds'=>120,'returnUrl'=>'/student','title'=>'참여 정책 실제 SQL 평가','toolFrames'=>[['resource'=>$ref,'origin'=>'self']],
        'native'=>['student'=>7,'attempt'=>$attempt,'state'=>$native],'students'=>[['student'=>7,'attempt'=>$attempt,'nativeState'=>$native]],
        'requestAllowed'=>in_array($p['request']['key']??'',['student.show','native.start','native.finish'],true)];
});
$ref=['source'=>'fixture-tool','kind'=>'workspace','id'=>'tool:1','revision'=>'r1','operations'=>['view']];
$sources->registerResources('fixture-tool',static function(int $actor,array $r,string $op,array $p)use($ref):array{return $op==='choices'?['authorized'=>true,'items'=>[$ref+['title'=>'지정 도구','url'=>'/tool']]]:['authorized'=>true,'resource'=>$r,'title'=>'지정 도구','url'=>'/tool','requestAllowed'=>($p['request']['key']??'')==='tool.show','operation'=>'view'];});
$service=new ParticipationService($repository,$sources,static function()use(&$now):int{return $now;},static function(int $actor)use($account):void{if($actor!==$account->actor){throw new DomainException('다른 로그인 사용자',403);}});
$featureAssets=['script'=>'/resources/features/assessment-participation/workspace.js','style'=>'/resources/features/assessment-participation/workspace.css','api'=>'/participation','nonce'=>'fixture-nonce'];
$runtime=new AssessmentParticipationRuntime($service,$account,$featureAssets);$gateway=new AddonParticipationGateway('fixture',$service,$featureAssets);
$assets=new class implements UiAssetLocator{public function stylesheetUrl():string{return '/resources/ui/css/oj-ui-system.css';}public function scriptUrl():string{return '/resources/ui/js/oj-ui.js';}public function mathJaxLoaderUrl():string{return '/resources/features/mathjax/js/loader.js';}public function iconSpriteUrl():string{return '/resources/ui/icons/lucide.svg';}public function faviconUrl():string{return '/resources/ui/icons/favicon.svg';}};
$site=new class implements AccountLinkProvider,SiteBrandingProvider,SiteFooterProvider,RegistrationPolicyProvider{public function logoutUrl(string $redirectPath='/login'):string{return '/logout';}public function logoutFields():string{return '';}public function serviceName():string{return 'OJ Platform';}public function shortDescription():string{return '';}public function supportLine():string{return '';}public function copyrightNotice():string{return '';}public function administratorEmail():string{return '';}public function footerLinks():array{return [];}public function current():RegistrationPolicy{return RegistrationPolicy::defaults();}};
$documents=new HtmlDocumentRenderer($assets);$documents->attachParticipationBootstrap($runtime->bootstrap(...));$console=new ConsoleShell($documents,$site,$site);
$runtime->attachPageRenderer($documents->render(...));
while(($line=fgets(STDIN))!==false){try{
    $request=json_decode($line,true,64,JSON_THROW_ON_ERROR);$account->actor=$request['actor']??5;$url=parse_url($request['url']??'/');$path=$url['path']??'/';$status=200;$json=true;$now=max($now,time());
    if(isset($request['advance'])){$now+=(int)$request['advance'];$out=['now'=>$now];}
    elseif(($request['command']??'')==='selfOwner'){$selfOwner=true;$out=['enabled'=>true];}
    elseif(($request['command']??'')==='nativeSnapshot'){$out=['native'=>$native,'attempt'=>$attempt,'startedAt'=>$nativeStartedAt];}
    elseif(($request['command']??'')==='newAttempt'){$attempt='attempt:'.sprintf('%02d',++$attemptNo);$native='not_started';$selfOwner=false;$out=['native'=>$native];}
    elseif(($request['command']??'')==='eventSnapshot'){$out=$repository->events($request['participationId']);}
    elseif(($request['command']??'')==='pin'){$out=$gateway->freezePolicy(5,$scope,$gateway->policy(5,$draft)['revision'],'fixture:pin');}
    elseif($path==='/participation'){$out=$runtime->dispatch($account->actor,json_decode($request['body']??'{}',true,64,JSON_THROW_ON_ERROR));}
    elseif($path==='/native/start'){$reservation=$gateway->prepare(7,$scope,'fixture:prepare:'.$attempt,['fullscreenSupported'=>true,'fullscreenReady'=>true]);$native='active';$nativeStartedAt=$now;$out=$gateway->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$reservation['reservationId'],'fixture:begin:'.$attempt);}
    elseif($path==='/native/finish'){$native='finished';$out=$gateway->end(7,$scope+['student'=>7,'attempt'=>$attempt],'fixture:end');}
    elseif($path==='/tool-frame'){$json=false;$out='<button type="button">원 도구 조작</button><script>addEventListener("message",e=>{if(e.source===parent&&e.origin===location.origin&&e.data.id==="issued-response")parent.postMessage({id:e.data.id,project:{header:{id:"issued-project"}}},location.origin);});</script>';}
    elseif($path==='/blocked'){$response=$runtime->request(['kind'=>'route','key'=>'unrelated','method'=>'GET']);$status=$response?->status()??200;$json=false;$out=$response?->body()??'<main>원래 허용된 화면</main>';}
    else{
        $json=false;$config=json_encode(['scope'=>$draft]+$featureAssets,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT);
        if($account->actor===5){$content='<main class="ojp-workspace"><header class="ojp-workspace__header"><h1>평가 참여 설정</h1></header><script type="application/json" data-ojp-participation-settings>'.$config.'</script><section data-ojp-participation-monitor="'.htmlspecialchars(json_encode(['scope'=>$scope]+$featureAssets),ENT_QUOTES,'UTF-8').'"></section></main>';$out=$console->render('참여 정책',$content,'',$account->current()->identity(),[]);}
        else{$content='<main class="ojp-workspace"><h1>실제 학생 수행</h1><textarea class="ojp-input" aria-label="답안">기존 작성 내용</textarea><button class="ojp-button" id="start">평가 시작</button><button class="ojp-button" id="finish">최종 제출</button><script>document.querySelector("#start").onclick=async()=>{await fetch("/native/start",{method:"POST"});document.dispatchEvent(new CustomEvent("ojp:participation:changed"));};document.querySelector("#finish").onclick=async()=>{await fetch("/native/finish",{method:"POST"});document.dispatchEvent(new CustomEvent("ojp:participation:changed"));};</script></main>';$out=$documents->render('학생 수행',$content,'ojp-app',7);}
    }
    echo json_encode(['status'=>$status,'headers'=>['Content-Type'=>$json?'application/json':'text/html; charset=UTF-8'],'body'=>$json?json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):$out],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
}catch(Throwable $e){$code=$e instanceof DomainException&&in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():500;echo json_encode(['status'=>$code,'headers'=>['Content-Type'=>'application/json'],'body'=>json_encode(['message'=>$e->getMessage(),'code'=>'fixture'])])."\n";}}
