<?php
declare(strict_types=1);
// Persistent CLI-only browser fixture. Runs production services, action, view and shells.
if (PHP_SAPI!=='cli') { exit; }
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteDefinition,RouteMatch,RouteUrlProvider};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{ActionAccessGuard,CurrentAccount,CurrentAccountProvider,UserIdentity,AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\{PageResponder,AccountLinkProvider};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{FeatureFlags,SiteBrandingProvider,SiteFooterProvider};
use CodingPanda\OjPlatform\Modules\Auth\Contract\RegistrationPolicyProvider;
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\WorkflowRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\CommandLeaseRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation\{WorkflowPageHandler,Action\WorkflowActionHandler};
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell;
use CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuItem;
use CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell;

$root=dirname(__DIR__,2); require $root.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$repository=new class implements WorkflowRepository,CommandLeaseRepository {
    public array $states=[],$commands=[],$leases=[];
    public function acquire(string $key,int $actor,string $id,string $hash):?array {
        $saved=$this->replay($key,$actor,$id,$hash); if ($saved!==null) { return $saved; }
        $token=$key.':'.$actor.':'.$id; if (isset($this->leases[$token])) { throw new DomainException('요청 처리 중',409); }
        $this->leases[$token]=$hash; return null;
    }
    public function fail(string $key,int $actor,string $id,string $hash,bool $uncertain):void { if (!$uncertain) { unset($this->leases[$key.':'.$actor.':'.$id]); } }
    public function load(string $key):?array { return $this->states[$key]??null; }
    public function replay(string $key,int $actor,string $id,string $hash):?array {
        $saved=$this->commands[$key.':'.$actor.':'.$id]??null;
        if (!$saved) { return null; } if ($saved['hash']!==$hash) { throw new DomainException('요청 충돌',409); } return $saved['state'];
    }
    public function commit(string $key,int $revision,array $next,array $event,int $actor,string $id,string $hash):array {
        if (($this->states[$key]['revision']??0)!==$revision) { throw new DomainException('저장 충돌',409); }
        $this->commands[$key.':'.$actor.':'.$id]=['hash'=>$hash,'state'=>$next]; return $this->states[$key]=$next;
    }
};
$ui=new class implements CurrentAccountProvider,ActionAccessGuard,ActionSecurity,ActionUrlProvider,ConsoleResponder,PageResponder,
    FeatureFlags,RouteUrlProvider,\CodingPanda\OjPlatform\Kernel\Error\ErrorReporter {
    public int $actorId=10; public ?ConsoleShell $console=null; public ?PublicShell $public=null;
    public function current():CurrentAccount { return new CurrentAccount(new UserIdentity($this->actorId,'u'.$this->actorId,'','검사 사용자'),new UserProfile($this->actorId,null,null,AccessStatus::Active,false)); }
    public function hiddenFields(string $key):string { return '<input type="hidden" name="action" value="'.$key.'"><input type="hidden" name="_oj_nonce" value="fixture">'; }
    public function verify(string $key,HttpRequest $request):bool { return $key===WorkflowActionHandler::NAME && $request->bodyString('_oj_nonce')==='fixture'; }
    public function verifyNonce(string $key,HttpRequest $request):void { if (!$this->verify($key,$request)) { throw new DomainException('nonce',403); } }
    public function authenticatedActor(string $key,HttpRequest $request):UserIdentity { $this->verifyNonce($key,$request); return $this->current()->identity(); }
    public function actor(string $key,HttpRequest $request,string $capability):UserIdentity { return $this->authenticatedActor($key,$request); }
    public function throttle(string $scope,string $identifier,int $limit,int $window):void {}
    public function actionUrl():string { return '/action'; } public function ajaxUrl():string { return '/ajax'; }
    public function isEnabled(string $key):bool { return true; }
    public function path(string $name,array $parameters=[]):string { return $name==='assessment_workflow.result'?'/assessments/result':'/oj-console/assessments/workbench'; }
    public function respond(string $title,string $content,string $menu,HttpRequest $r,int $status=200):HttpResponse {
        return HttpResponse::html($this->console->render($title,$content,$menu,$this->current()->identity(),[new ConsoleMenuItem('classes.groups','통합 평가','/oj-console/groups')]),$status);
    }
    public function authenticated(string $title,string $content,HttpRequest $r,int $status=200):HttpResponse { return HttpResponse::html($this->public->authenticated($title,$content,$this->current()->identity(),[],false,$r->path()),$status); }
    public function guest(string $title,string $content,HttpRequest $r,int $status=200):HttpResponse { return $this->authenticated($title,$content,$r,$status); }
    public function report(Throwable $error):void { fwrite(STDERR,$error->getMessage()."\n"); }
};
$assets=new class implements UiAssetLocator {
    public function stylesheetUrl():string{return '/resources/ui/css/oj-ui-system.css';} public function scriptUrl():string{return '/resources/ui/js/oj-ui.js';}
    public function mathJaxLoaderUrl():string{return '/resources/ui/js/mathjax-loader.js';} public function iconSpriteUrl():string{return '/resources/ui/icons/lucide.svg';} public function faviconUrl():string{return '/resources/ui/icons/favicon.svg';}
};
$site=new class implements AccountLinkProvider,SiteBrandingProvider,SiteFooterProvider,RegistrationPolicyProvider {
    public function logoutUrl(string $redirectPath='/login'):string{return '/logout';} public function logoutFields():string{return '';}
    public function serviceName():string{return 'OJ Platform';} public function shortDescription():string{return '';} public function supportLine():string{return '';}
    public function copyrightNotice():string{return '';} public function administratorEmail():string{return '';} public function footerLinks():array{return [];}
    public function current():RegistrationPolicy{return RegistrationPolicy::defaults();}
};
$docs=new HtmlDocumentRenderer($assets); $ui->console=new ConsoleShell($docs,$site,$site); $ui->public=new PublicShell($docs,$site,$site,$site,$site);
$revision='source-1'; $allowed=true;
$registry=new SourceRegistry();
$registry->register('fixture',function(int $actor,array $context,string $operation)use(&$revision,&$allowed):array {
    if (!$allowed || !in_array($context['student'],[0,20,21],true) || ($actor!==10 && ($actor!==$context['student'] || $operation!=='read'))) { throw new DomainException('원문 권한 없음',403); }
    return ['teacher'=>$actor===10,'sourceRevision'=>$revision,'rubricRevision'=>'rubric-1','rubric'=>['version'=>'1','criteria'=>[
        ['id'=>'logic','title'=>'조건 분기 설명','maximum'=>10,'rule'=>'fixed','required'=>true,'evidenceRequired'=>true,'levels'=>[['id'=>'zero','label'=>'미도달','score'=>0,'description'=>'조건에 따라 실행 흐름이 바뀌는 이유를 설명하지 못한다.'],['id'=>'met','label'=>'도달','score'=>10,'description'=>'조건식의 참·거짓에 따라 실행되는 문장을 근거와 함께 설명한다.']]],
        ['id'=>'reflection','title'=>'실행 결과 해석','maximum'=>5,'rule'=>'range','step'=>0.5,'required'=>true,'evidenceRequired'=>true],
    ]],'metadata'=>['title'=>'조건 분기와 실행 결과 평가','sourceUrl'=>'/fixture-original','canonicalRef'=>'fixture:one','groupIds'=>[7],
        'students'=>[['id'=>20,'name'=>'김가람'],['id'=>21,'name'=>'이하늘']]],
        'evidence'=>['작성 코드'=>"x = [1, 2, 3]\nprint(x[0])",'제출 학생'=>$context['student'],'과제'=>'실행 결과와 변수의 변화를 설명하세요.']];
});
$ai=static fn(string $task,array $source):array=>['output'=>match($task){
    'assessment_task_review'=>['summary'=>'조건과 기준을 검토했습니다.','issues'=>[]],
    'assessment_rubric_suggest'=>['criteria'=>[['id'=>'logic','score'=>10,'reason'=>'조건 설명','evidence'=>'원문'],['id'=>'reflection','score'=>5,'reason'=>'실행 결과 해석','evidence'=>'원문']],'uncertainty'=>''],
    'assessment_feedback'=>['feedback'=>'실행 결과를 근거로 설명했습니다.','strengths'=>'조건을 구분했습니다.','next'=>'경계값을 확인하세요.','overall'=>'확인한 제출 근거에 따른 초안입니다.'],
    'assessment_note'=>['basis'=>'제출 코드와 설명','body'=>'실행 결과를 추적해 설명함.'],
    'assessment_report'=>['body'=>'확정 점수와 선택한 승인 자료에 따른 평가 보고서.'],
},'engine'=>'test-fixture','model'=>'fixture','approved'=>false];
$generator=new class($ai) {
    public function __construct(private \Closure $generate){}
    public function routing(string $task):array{return ['task_key'=>$task,'provider_key'=>'fixture','model_key'=>'fixture','profile_fingerprint'=>str_repeat('a',64),'profile_key'=>'fixture','routing_revision'=>1,'role'=>'primary'];}
    public function generate(string $task,array $evidence,?callable $authorize=null):array{
        if($authorize!==null&&$authorize($this->routing($task))!==true){throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied('전송 동의를 확인하세요.');}
        return ($this->generate)($task,$evidence);
    }
};
$service=new WorkflowService($repository,$registry,$generator);
$page=new WorkflowPageHandler($service,$ui,$ui,$ui,$ui,$ui,$ui); $action=new WorkflowActionHandler($service,$ui,$ui,$ui,$ui);
while (($line=fgets(STDIN))!==false) {
    try {
        $input=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        if (isset($input['control'])) { $revision=$input['control']['revision']??$revision; $allowed=$input['control']['allowed']??$allowed; echo "{}\n"; continue; }
        $ui->actorId=(int)($input['actor']??10); $path=parse_url($input['url'],PHP_URL_PATH); parse_str(parse_url($input['url'],PHP_URL_QUERY)??'',$query);
        if ($path==='/action') { parse_str($input['body']??'',$body); $response=$action->handle(new HttpRequest('POST',$path,[],$body)); }
        else {
            $name=$path==='/assessments/result'?'assessment_workflow.result':'console.assessment_workflow.workbench';
            $route=new RouteMatch(RouteDefinition::fromArray(['name'=>$name,'owner_module'=>'assessment_workflow','feature_key'=>'assessment_workflow','path'=>$path,
                'area'=>$name==='assessment_workflow.result'?'public':'console','methods'=>['GET'],'authentication'=>'authenticated','response_type'=>'html']),[]);
            $response=$page->handle($route,new HttpRequest('GET',$path,$query));
        }
        echo json_encode(['status'=>$response->status(),'headers'=>$response->headers(),'body'=>$response->body()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
    } catch (Throwable $error) { fwrite(STDERR,(string)$error."\n"); echo json_encode(['status'=>500,'body'=>'Fixture failed'])."\n"; }
}
