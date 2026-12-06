<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit;}
ob_start();require dirname(__DIR__).'/Integration/assessment-participation-native.php';ob_end_clean();
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount,UserIdentity,AccessStatus,RegistrationPolicyProvider};
use CodingPanda\OjPlatform\Modules\Auth\Domain\{UserProfile,RegistrationPolicy};
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SiteBrandingProvider,SiteFooterProvider};
use CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;
foreach(require dirname(__DIR__,2).'/config/assessment-participation-schema.php'as$t){$pdo->exec('DELETE FROM '.$t['name']);}
$clock->epoch=time();$classRepo->problemItems[1]=array_slice($classRepo->problemItems[1],0,1);$oldRevision=(int)$db->value('SELECT assessment_revision FROM classes WHERE id=1');$assessment->save(10,1,$oldRevision,$definition,'',gmdate('Y-m-d H:i:s',$clock->epoch+3600),true,'실제 화면 fixture');$nativeScope=['source'=>'core-classes','assignment'=>1,'deployment'=>$oldRevision+1];
$account=new class implements CurrentAccountProvider{public int $actor=10;public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->actor,'u'.$this->actor,'','검사 사용자'),new UserProfile($this->actor,null,null,AccessStatus::Active,false));}};
$featureAssets=['script'=>'/resources/features/assessment-participation/workspace.js','style'=>'/resources/features/assessment-participation/workspace.css','api'=>'/participation','nonce'=>'fixture-nonce'];
$runtime=new AssessmentParticipationRuntime($service,$account,$featureAssets);foreach(['core-classes','core-contests']as$s){$runtime->registerNativeCommands($s,$adapter->command(...));}
$assets=new class implements UiAssetLocator{public function stylesheetUrl():string{return '/resources/ui/css/oj-ui-system.css';}public function scriptUrl():string{return '/resources/ui/js/oj-ui.js';}public function mathJaxLoaderUrl():string{return '/resources/features/mathjax/js/loader.js';}public function iconSpriteUrl():string{return '/resources/ui/icons/lucide.svg';}public function faviconUrl():string{return '/resources/ui/icons/favicon.svg';}};
$site=new class implements AccountLinkProvider,SiteBrandingProvider,SiteFooterProvider,RegistrationPolicyProvider{public function logoutUrl(string $redirectPath='/login'):string{return '/logout';}public function logoutFields():string{return '';}public function serviceName():string{return 'OJ Platform';}public function shortDescription():string{return '';}public function supportLine():string{return '';}public function copyrightNotice():string{return '';}public function administratorEmail():string{return '';}public function footerLinks():array{return [];}public function current():RegistrationPolicy{return RegistrationPolicy::defaults();}};
$documents=new HtmlDocumentRenderer($assets);$documents->attachParticipationBootstrap($runtime->bootstrap(...));$console=new ConsoleShell($documents,$site,$site);
while(($line=fgets(STDIN))!==false){try{
    $request=json_decode($line,true,64,JSON_THROW_ON_ERROR);$account->actor=$request['actor']??10;$path=parse_url($request['url']??'/',PHP_URL_PATH);$json=true;$status=200;
    if(isset($request['advance'])){$clock->epoch+=(int)$request['advance'];$out=['now'=>$clock->epoch];}
    elseif($path==='/participation'){$out=$runtime->dispatch($account->actor,json_decode($request['body']??'{}',true,64,JSON_THROW_ON_ERROR));}
    elseif($path==='/submit'){$classes->validateSubmission($account->actor,1,1000);$out=['accepted'=>true,'run'=>$runs->currentRun($nativeScope,$account->actor)];}
    elseif($path==='/contest-submit'){$contests->validateSubmission($account->actor,100,1000,0,'127.0.0.1');$out=['accepted'=>true];}
    elseif($path==='/snapshot'){$out=['native'=>$runs->currentRun($nativeScope,30),'result'=>$db->rows('SELECT * FROM class_assessment_results')];}
    else{$json=false;$panel=str_contains($path,'contest')?$adapter->contestPanel($account->actor,100,$account->actor===10):$assessment->participationPanel($account->actor,1,$account->actor===10);$content='<main class="ojp-workspace"><h1>수업·대회 평가</h1>'.$panel.'<label class="ojp-field">풀이 초안<textarea class="ojp-input" aria-label="풀이 초안">원래 초안</textarea></label></main>';
        $out=$account->actor===10?$console->render('수업 평가',$content,'',$account->current()->identity(),[]):$documents->render('학생 평가',$content,'ojp-app',30);}
    echo json_encode(['status'=>$status,'headers'=>['Content-Type'=>$json?'application/json':'text/html; charset=UTF-8'],'body'=>$json?json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):$out],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
}catch(Throwable $e){$status=$e instanceof DomainException&&in_array($e->getCode(),[400,403,404,409,423,503],true)?$e->getCode():500;echo json_encode(['status'=>$status,'headers'=>['Content-Type'=>'application/json'],'body'=>json_encode(['message'=>$e->getMessage(),'code'=>'native_fixture'])])."\n";}}
