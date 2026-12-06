<?php
declare(strict_types=1);

// Optional comparison artifacts load only the frozen, product-owned presentation files.
// The official runner never sets this variable; current candidate assertions remain mandatory.
$baselineRoot=getenv('OJ_RESEARCH_COMPARISON_SOURCE');
$comparison=is_string($baselineRoot)&&$baselineRoot!==''&&getenv('OJ_RESEARCH_CLEAN_OUTPUT')!==false;
if($comparison){
    $baselineRoot=realpath($baselineRoot);
    if($baselineRoot===false||!is_file($baselineRoot.'/src/Presentation/ResearchPageHandler.php')){throw new RuntimeException('Missing frozen comparison source');}
    spl_autoload_register(static function(string $class)use($baselineRoot):void {
        $prefix='CodingPanda\\OjResearch\\Presentation\\';
        if(str_starts_with($class,$prefix)){$file=$baselineRoot.'/src/Presentation/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file)){require $file;}}
    },true,true);
}
// The same trusted service data drives both product-owned renderers and the actual route handler.
require dirname(__DIR__).'/Unit/research-pilot.php';

use CodingPanda\OjPlatform\Kernel\Module\ModuleId;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteDefinition,RouteMatch,RouteArea,AuthenticationRequirement};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjResearch\Presentation\{ResearchPageHandler,PilotPages,PilotActions};

$start=$checks;
$returnBar=\CodingPanda\OjResearch\Presentation\ResearchWorkbar::render('복귀 계약 검사','','/oj-console/research?tab=materials','','',[],'연구 목록');
$returnDom=new DOMDocument();@$returnDom->loadHTML('<?xml encoding="UTF-8">'.$returnBar);
$returnPath=new DOMXPath($returnDom);
$returnLinks=$returnPath->query('//a[@data-ojp-return and contains(concat(" ",normalize-space(@class)," ")," ojp-back-link ")]');
researchAssert($returnLinks->length===1 && $returnLinks->item(0)->getAttribute('href')==='/oj-console/research?tab=materials'
    && $returnLinks->item(0)->getAttribute('aria-label')==='연구 목록','Research workbar marks the original authorized return without changing destination or accessible label');
$composed=\CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($returnBar,'');
researchAssert(is_string($composed) && substr_count($composed,'data-ojp-return')===1,
    'Shared console composition does not add a second arrow to the explicit Research return');
researchAssert(!str_contains(\CodingPanda\OjResearch\Presentation\ResearchWorkbar::render('목록'), 'data-ojp-return'),
    'A Research header without a parent destination does not invent an item return');
$accounts=new class implements CurrentAccountProvider {
    public int $actor=1;
    public function current():CurrentAccount {return new CurrentAccount(new UserIdentity($this->actor,'synthetic-'.$this->actor,'','합성 계정'),null);}
};
$responder=new class implements ConsoleResponder,PageResponder {
    public function respond(string $title,string $content,string $currentMenu,HttpRequest $request,int $status=200):HttpResponse {return HttpResponse::html($content,$status);}
    public function authenticated(string $title,string $content,HttpRequest $request,int $status=200):HttpResponse {return HttpResponse::html($content,$status);}
    public function guest(string $title,string $content,HttpRequest $request,int $status=200):HttpResponse {return HttpResponse::html($content,$status);}
};
$urls=new class implements ActionUrlProvider {public function actionUrl():string{return '/wp-admin/admin-post.php';}public function ajaxUrl():string{return '/wp-admin/admin-ajax.php';}};
$security=new class implements ActionSecurity {
    public function hiddenFields(string $key):string {return '<input type="hidden" name="action" value="'.$key.'"><input type="hidden" name="_wpnonce" value="synthetic-only">';}
    public function verify(string $key,HttpRequest $request):bool {return false;}
};
$ui=new PilotPages($service,$pilot,$urls,$security);
$view=new ResearchPageHandler($service,$accounts,$responder,$responder,$urls,$security,$ui);
$render=static function(string $key,int $id=0,array $query=[])use($view):HttpResponse {
    $public=$key==='research.index';
    $path=$public?'/research':($id?'/oj-console/research/'.$id:'/oj-console/research');
    $route=new RouteDefinition($key,new ModuleId('research'),'research',$path,$public?RouteArea::PublicArea:RouteArea::Console,['GET'],AuthenticationRequirement::Authenticated,'html');
    return $view->handle(new RouteMatch($route,['study_id'=>(string)$id]),new HttpRequest('GET',$path,$query));
};
$snapshots=[];
$capture=static function(string $name,string $key,int $id=0,array $query=[])use($render,&$snapshots,$comparison):string {
    $response=$render($key,$id,$query);researchAssert($response->status()===200,'Clean workspace actual route: '.$name);
    $html=$response->body();if(!$comparison){researchAssert(str_contains($html,'ojp-research-workspace'),'Actual route owns the workspace composition: '.$name);}
    $snapshots[$name]=['html'=>$html,'route'=>$key,'id'=>$id,'query'=>$query];return $html;
};
$capture('classroom-list','console.research.index');
$capture('classroom-create','console.research.new');
$capture('pilot-create','console.research.new',0,['advanced'=>'1']);
$capture('independent-list','console.research.index',0,['legacy'=>'1']);
$capture('independent-create','console.research.index',0,['legacy'=>'1','compose'=>'independent']);
$capture('pilot-report','console.research.report',$id);

$actions=new PilotActions($service,$pilot);
$actions->handle(1,new HttpRequest('POST','/',[],['operation'=>'pilot.classroom.save','title'=>'반복문 피드백 수업 · 합성 자료','groups'=>[1,2],'practice'=>'1000,1001','lessons_count'=>'1','note_consent'=>'기관 동의 기록 · 합성 시험','design'=>'adaptation']));
$cid=max(array_keys($store->studyRows));$cv=fn()=>$store->study($cid)['revision'];
$capture('classroom-draft','console.research.show',$cid);
$settings=$capture('classroom-settings','console.research.show',$cid,['tab'=>'settings']);
if(!$comparison){researchAssert(substr_count($settings,'id="ojr-settings"')===1&&substr_count($settings,'설정 저장 · 학생 확인')===1,'One settings form and one save action');}
$capture('classroom-materials','console.research.show',$cid,['tab'=>'materials']);
$capture('classroom-students','console.research.show',$cid,['tab'=>'students']);
$pilot->enroll(1,$cid,$cv(),[10,11,14,15]);
$accounts->actor=10;$student=$capture('classroom-survey','research.index');
researchAssert(!str_contains($student,'name="participants[]"')&&!str_contains($student,'name="arm_A_ai"'),'Student survey has no teacher allocation controls');
$accounts->actor=1;$pilot->transition(1,$cid,$cv(),'practice');
$capture('classroom-running','console.research.show',$cid);
$capture('classroom-documents','console.research.report',$cid);
foreach(['report','advisory','surveys','protocol','materials','results','observations']as$document){$capture('document-'.$document,'console.research.report',$cid,['document'=>$document]);}
$accounts->actor=10;$capture('classroom-problems','research.index');
$accounts->actor=1;$pilot->transition(1,$cid,$cv(),'cancelled','종합 화면 합성 시험 종료');

$independent=$service->create(1,['title'=>'가림 독립 채점 연구 · 합성 자료','groups'=>[1,2],'raters'=>[2,3],'lessons'=>[['problems'=>[1000],'check'=>'반복 범위를 설명하세요.']],'pretest'=>'1부터 10까지의 합을 구하고 반복 범위를 설명하세요.','posttest'=>'짝수의 합을 구하고 설명하세요.','delayed'=>'홀수의 합을 구하고 설명하세요.','analysis_plan'=>'원배정과 결측을 구분하여 해석','consent_reference'=>'합성 동의 문서']);
$iv=fn()=>$store->study($independent)['revision'];
$capture('independent-draft','console.research.show',$independent);
$service->enroll(1,$independent,$iv(),[10,11]);$service->transition(1,$independent,$iv(),'pretest');
$capture('independent-running','console.research.show',$independent);
$accounts->actor=10;$capture('independent-answer','research.index');
$service->submitAnswer(10,$independent,$iv(),"total = 0\nfor n in range(1, 11):\n    total += n\nprint(total)",'1부터 10까지 반복하며 각 수를 더했습니다.');
$service->submitAnswer(11,$independent,$iv(),'print(sum(range(1, 11)))','범위의 각 값을 더했습니다.');
$accounts->actor=2;$rating=$capture('independent-rating','console.research.rating');
researchAssert(substr_count($rating,'type="number"')===8,'Independent rating preserves all four numeric rubric criteria for two distinct answers');
if(!$comparison){researchAssert(substr_count($rating,'data-rating-case=')===2,'Independent rating has explicit distinct blinded cases');}
researchAssert(!str_contains($rating,'학생10')&&!str_contains($rating,'원배정'),'Rater cannot unblind identity or condition');
if(!$comparison){researchAssert(str_contains($rating,'data-ojp-native-form')&&str_contains($rating,'data-ojp-form-status'),'Native save opts into shared pending/dirty protection');}
$accounts->actor=10;researchAssert($render('console.research.show',$independent)->status()===403,'Student direct management route still rejects');

$out=getenv('OJ_RESEARCH_CLEAN_OUTPUT');
if(is_string($out)&&$out!=='') {
    if(!is_dir($out)){mkdir($out,0777,true);}
    $platform=dirname(__DIR__,3).'/oj-platform';$product=dirname(__DIR__,2);
    copy($platform.'/resources/ui/css/oj-ui-system.css',$out.'/ui.css');
    copy($platform.'/resources/ui/js/oj-ui.js',$out.'/ui.js');
    $presentationSource=$comparison?$baselineRoot:$product;
    copy($presentationSource.'/assets/research.css',$out.'/research.css');copy($presentationSource.'/assets/research.js',$out.'/research.js');
    foreach($snapshots as$name=>&$entry){
        file_put_contents($out.'/'.$name.'.html','<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>수업 연구 화면 검수</title><link rel="stylesheet" href="ui.css"><link rel="stylesheet" href="research.css"><script defer src="ui.js"></script><script defer src="research.js"></script></head><body class="ojp-app"><main class="ojp-public-main"><p class="ojp-notice">합성 자료로 렌더한 실제 제품 화면 · 운영 자료 아님</p>'.$entry['html'].'</main></body></html>');
        unset($entry['html']);
    }unset($entry);
    file_put_contents($out.'/routes.json',json_encode($snapshots,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
}
echo ($comparison?'Historical comparison artifacts: ':'Research clean workspace passed: ').($checks-$start).' assertions; '.count($snapshots)." actual route/state renders, native forms and private projections\n";
