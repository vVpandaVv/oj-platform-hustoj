<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskGatewayV1,AddonCapabilityKeyV1,AddonContextGatewayV1,AddonPageRequestV1,AddonRegistrationGatewayV1,AddonRuntimeSnapshotV1,AddonSchoolGatewayV1,AddonSchoolRuntimeContextV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonManifestBuilder,WebzineHost,WordPressAddonHookPublisher};
use CodingPanda\OjPlatform\Modules\Settings\Application\{AiProviderCatalog,AiTaskPromptFactory};
use CodingPanda\OjPlatform\Shared\Ai\{AiTaskAssignmentSnapshot,AiTaskRequest,AiTaskResponse,DestinationGuardedAiTaskRouter,WebzineTasks};

[$self,$real,$stage,$core,$storage]=$argv;
spl_autoload_register(static function(string $class)use($real,$stage):void{
    $p='CodingPanda\\OjPlatform\\';
    if(!str_starts_with($class,$p))return;
    $rel=str_replace('\\','/',substr($class,strlen($p))).'.php';
    $rel=str_starts_with($rel,'Modules/')?'modules/'.substr($rel,8):'src/'.$rel;
    foreach([$stage,$real] as $dir)if(is_file($dir.'/'.$rel)){require_once $dir.'/'.$rel;return;}
});

function ok(bool $value,string $why):void {if(!$value)throw new RuntimeException($why);}
function expect(string $error,callable $f):void{try{$f();}catch(DomainException $e){ok($e->getMessage()===$error,$e->getMessage());return;}throw new RuntimeException('Expected '.$error);}

define('WP_CLI',true);
final class WP_CLI {
    public static array $commands=[];
    public static function add_command(string $name,callable $call):void{self::$commands[$name]=$call;}
    public static function success(string $s):void{}
    public static function error(string $s):never{throw new RuntimeException($s);}
}
function do_action(string $tag,mixed ...$args):void{if($tag==='oj_platform_register_addons')$GLOBALS['legacy']=($GLOBALS['legacy']??0)+1;}
putenv('OJ_WEBZINE_STORAGE='.$storage);
putenv('OJ_WEBZINE_SCHOOL=7');
putenv('OJ_WEBZINE_AI_PROFILE=local-editorial');
putenv('OJ_WEBZINE_AI_PROVIDER=ollama');
$router=new class implements DestinationGuardedAiTaskRouter {
    public int $calls=0; public bool $bad=false; public bool $fallback=false; public bool $unknownRef=false;
    public function snapshot(string $taskType,bool $requiresSubmissionSource=false):AiTaskAssignmentSnapshot{
        return new AiTaskAssignmentSnapshot($taskType,1,'local-editorial',$this->fallback?'other-profile':null,str_repeat('a',64));
    }
    public function canRoute(string $taskType,bool $requiresSubmissionSource=false):bool{return true;}
    public function routingDestination(AiTaskAssignmentSnapshot $a):array{return ['task_key'=>$a->taskType(),'profile_key'=>'local-editorial','provider_key'=>$this->bad?'openai':'ollama','role'=>'primary'];}
    public function execute(AiTaskAssignmentSnapshot $assignment,AiTaskRequest $request):AiTaskResponse{throw new RuntimeException('Unguarded call');}
    public function executeGuarded(AiTaskAssignmentSnapshot $a,AiTaskRequest $r,callable $authorize):AiTaskResponse {
        if(!$authorize($this->routingDestination($a)))throw new DomainException('destination_denied');
        ++$this->calls;
        $i=$r->input();
        ok(!array_key_exists('scope',$i)&&!array_key_exists('student_email',$i),'private input forwarded');
        foreach($i['evidence'] as $entry)ok(!array_key_exists('url',$entry),'source URL forwarded');
        $source=array_key_first($i['evidence']);
        ok(isset($i['output_contract']['json_schema']),'missing schema');
        $result=$r->taskType()===WebzineTasks::CHECK?['supported'=>true,'concerns'=>[]]:[
            'title'=>isset($i['editorial_feedback'])?'교사 의견을 반영한 시험 기사':'실제 운영과 분리한 시험 기사','summary'=>'이 글은 시스템 연결 시험을 위한 합성 자료입니다.',
            'sections'=>array_fill(0,$i['kind']==='student'?3:2,['heading'=>'작동 원리','body'=>str_repeat('가',match($i['kind']){'cover'=>230,'student'=>125,default=>100}),'source_ids'=>[$this->unknownRef?'unknown':$source]]),
            'visual'=>['template'=>'process','labels'=>['확인','정리'],'alt'=>'확인 과정 그림'],
            'student_email'=>'private@example.invalid'];
        return new AiTaskResponse($result,'local-editorial','ollama','test-model',str_repeat('a',64));
    }
};
$gateway=new class implements AddonRegistrationGatewayV1 {
    public ?AddonManifestBuilder $builder=null;
    public function apiVersion():string{return '1.17.0';}
    public function register(string $id,callable $build):void{
        ok($id==='oj-science-webzine','unexpected addon');
        $this->builder=new AddonManifestBuilder();$build($this->builder);
    }
};
expect('webzine_storage_in_web_root',function()use($core,$router,$storage){putenv('OJ_WEBZINE_STORAGE='.$core);try{new WebzineHost($core,$router);}finally{putenv('OJ_WEBZINE_STORAGE='.$storage);}});
$host=new WebzineHost($core,$router);
$publisher=new WordPressAddonHookPublisher($host->register(...));
$publisher->publishRegistration($gateway);
ok($gateway->builder===null&&isset(WP_CLI::$commands['oj-webzine init']),'init should be offered before DB exists');
WP_CLI::$commands['oj-webzine init']([]);
$publisher->publishRegistration($gateway);
ok(($GLOBALS['legacy']??0)===2,'ordinary addon lifecycle not preserved');
$manifest=$gateway->builder->close();
ok($manifest->version()==='1.0.0-rc.11'&&$manifest->requiresPlatform()==='>=2.22.1 <3.0.0'
    &&count($manifest->publicPages())===3,'manifest incomplete');
$asText=new AiTaskPromptFactory();
$draftSystem=WebzineTasks::prompt(WebzineTasks::DRAFT);
ok(str_contains($draftSystem,'~다체')&&str_contains($draftSystem,'cover 또는 student')
    &&str_contains($draftSystem,'brief이면')&&str_contains($draftSystem,'부정하지 않는다'),'editorial style missing in system prompt');
ok(!str_contains(WebzineTasks::prompt(WebzineTasks::CHECK),'~다체'),'fact check prompt changed');
$catalog=new AiProviderCatalog();
foreach([WebzineTasks::DRAFT,WebzineTasks::CHECK] as $task){
    ok($catalog->supportsTask($task)&&!$catalog->requiresSubmissionSource($task),'bad task configuration');
    ok($asText->messages(new AiTaskRequest($task,WebzineTasks::VERSION,$asText->probeInput($task)))[0]['role']==='system','invalid prompt');
}
$job=['student_email'=>'private@example.invalid','sources'=>['official'=>['title'=>'합성 공식 자료','excerpt'=>'합성 근거이며 학생 자료는 없습니다.','url'=>'https://example.org/report']],
    'articles'=>[
        ['id'=>'cover-demo','kind'=>'cover','category'=>'컴퓨팅','event_date'=>'2026-11','source_ids'=>['official']],
        ['id'=>'brief-demo','kind'=>'brief','category'=>'과학','event_date'=>'2026-11-12','source_ids'=>['official']],
    ]];
$key='2026-11';$now=time();
file_put_contents($storage.'/job-'.$key.'.json',json_encode($job,JSON_THROW_ON_ERROR));
expect('editorial_job_not_ready',fn()=>$host->runDraft($key,$now));
($gateway->builder->onReadyCallback())(new class implements AddonSchoolRuntimeContextV1 {
    public function snapshot():AddonRuntimeSnapshotV1 {throw new RuntimeException('not used');}
    public function contexts():AddonContextGatewayV1 {throw new RuntimeException('not used');}
    public function schools():AddonSchoolGatewayV1 {throw new RuntimeException('not used');}
    public function aiTasks():AddonAiTaskGatewayV1 {throw new RuntimeException('no user AI gateway');}
});
$receipt=$host->runDraft($key,$now);
ok($receipt['revision']===1&&$router->calls===4,'first successful generation');
ok($host->runDraft($key,$now)===$receipt&&$router->calls===4,'same job repeated a paid call');
$store=new \CodingPanda\ScienceWebzine\Issues(new PDO('sqlite:'.$storage.'/issues.sqlite'));
ok($store->published(7,$key)===null&&$store->editorial(7,$key)['status']==='review_ready','draft auto-published');
ok($store->editorial(8,$key)['revision']===null,'school leaked');
ok(!str_contains(json_encode($store->editorial(7,$key)), 'private@example.invalid'),'extra model field persisted');
$job['sources']['official']['excerpt']='바뀐 합성 근거';
file_put_contents($storage.'/job-'.$key.'.json',json_encode($job,JSON_THROW_ON_ERROR));
$router->bad=true;
expect('destination_denied',fn()=>$host->runDraft($key,$now));
$router->bad=false;
expect('editorial_outcome_uncertain',fn()=>$host->runDraft($key,$now));
ok($router->calls===4&&$store->editorial(7,$key)['revision']['revision']===1,'failure overwrote current revision');
$job['sources']['official']['excerpt']='다시 바뀐 합성 근거';
file_put_contents($storage.'/job-'.$key.'.json',json_encode($job,JSON_THROW_ON_ERROR));
$router->fallback=true;
expect('editorial_ai_profile_mismatch',fn()=>$host->runDraft($key,$now));
ok($router->calls===4,'fallback was contacted');
$router->fallback=false;$router->unknownRef=true;
$job['sources']['official']['excerpt']='없는 근거 시험';
file_put_contents($storage.'/job-'.$key.'.json',json_encode($job,JSON_THROW_ON_ERROR));
expect('unsupported_editorial_source',fn()=>$host->runDraft($key,$now));
ok($router->calls===5,'unsupported source reached fact-check');
function wp_safe_remote_get(string $url,array $args):array{
    ok($url==='https://www.msit.go.kr/user/rss/rss.do?bbsSeqNo=94'
        &&$args['redirection']===0&&$args['sslverify']===true,'feed destination or TLS policy changed');
    ++$GLOBALS['feed_calls'];
    if($GLOBALS['feed_calls']===1)return ['code'=>503,'body'=>'unavailable'];
    $item=static fn($url,$date,$title,$desc)=>"<item><title>$title</title><link>$url</link><pubDate>$date</pubDate><description>$desc</description></item>";
    $date='2026-11-30T12:00:00+09:00';
    $first=$item('https://www.msit.go.kr/demo/a',$date,'인공지능 발표','인공지능 연습용 공개 자료');
    return ['code'=>200,'body'=>'<rss><channel>'.$first.$first
        .$item('https://www.msit.go.kr/demo/b',$date,'데이터 연구','데이터 연습용 공개 자료')
        .$item('https://www.msit.go.kr/demo/title-copy',$date,'데이터 연구','같은 제목의 후보')
        .$item('https://www.msit.go.kr/demo/old','2026-11-30T14:59:59+00:00','로봇 소식','한국 시각 11월 말에 올라온 로봇 자료')
        .$item('https://www.msit.go.kr/demo/previous','2026-11-30T12:59:59+09:00','디지털 11월 소식','여전히 같은 달')
        .$item('https://www.msit.go.kr/demo/next','2026-11-30T15:00:00+00:00','로봇 새달 속보','한국 시각 12월')
        .$item('https://www.msit.go.kr/demo/next-b','2026-12-01T15:00:00+09:00','12월 데이터 소식','한국 시각 12월 두 번째')
        .$item('https://other.invalid/external',$date,'로봇 외부','공식 도메인 아님')
        .$item('https://www.msit.go.kr/demo/empty',$date,'인공지능 제목만','')
        .'</channel></rss>'];
}
function is_wp_error(mixed $value):bool{return false;}
function wp_remote_retrieve_response_code(array $response):int{return $response['code'];}
function wp_remote_retrieve_body(array $response):string{return $response['body'];}
$GLOBALS['feed_calls']=0;
(new \CodingPanda\ScienceWebzine\FeedCatalog(new PDO('sqlite:'.$storage.'/issues.sqlite')))->save(7,['msit']);
$slot=(new DateTimeImmutable('2026-11-30T08:00:00+09:00'))->getTimestamp();
// Use a clock after the input source publication time, on the same Monday.
$slot+=5*3600;
expect('editorial_pulse_disabled',fn()=>$host->runPulse($slot));
putenv('OJ_WEBZINE_PULSE=1');
$router->unknownRef=false;
ok($host->runPulse($slot)===['collect'=>'feed_http_failed','draft'=>'waiting_for_feed'],'failed feed was not isolated');
ok($router->calls===5,'AI called on failed collection');
ok($host->runPulse($slot+60)===['draft'=>'waiting_for_feed']&&$GLOBALS['feed_calls']===1,'backoff did not hold');
ok($host->runPulse($slot+900)===['collect'=>'saved_4','draft'=>'draft_saved'],'scheduled feed-to-draft failed');
ok($router->calls===11,'expected three fact-checked articles');
ok($host->runPulse($slot+901)===['pulse'=>'no_due_slot']&&$router->calls===11&&$GLOBALS['feed_calls']===2,'duplicated slot');
$pd=new PDO('sqlite:'.$storage.'/issues.sqlite');
$archive=json_decode($pd->query("SELECT payload FROM webzine_working_drafts WHERE school=7 AND issue='2026-11' AND state='ready'")->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
ok(count($archive['articles'])===3&&!str_contains(json_encode($archive),'external')&&!str_contains(json_encode($archive),'next'),'invalid archived evidence');
$wednesday=(new DateTimeImmutable('2026-12-02T08:00:00+09:00'))->getTimestamp();
ok($host->runPulse($wednesday)===['collect'=>'saved_2','draft'=>'draft_saved'],'next month did not run separately');
ok($router->calls===15,'next month did not produce two new drafts');
$friday=$wednesday+2*86400;
ok($host->runPulse($friday)===['collect'=>'saved_0','draft'=>'already_saved']&&$router->calls===15,'unchanged evidence re-triggered AI');
ok((int)$pd->query("SELECT COUNT(*) FROM webzine_working_drafts WHERE school=8")->fetchColumn()===0,'working drafts crossed schools');
ok($store->published(7,$key)===null&&$store->editorial(7,$key)['revision']['revision']===1,'periodic draft replaced review or publication');
echo "PASS: OJ registration and guardrails; CLI pulse opt-in, bounded fixed feed, backoff, month/privacy filters, deduplication, archive and no publication.\n";

function wp_create_nonce(string $s):string{return hash('sha256','fixture:'.$s);}
function wp_verify_nonce(string $actual,string $s):bool{return hash_equals(wp_create_nonce($s),$actual);}
function admin_url(string $path):string{return '/wp-admin/'.$path;}
function webzineTime(string $date):int{return (new DateTimeImmutable($date.'+09:00'))->getTimestamp();}
$flow=new \CodingPanda\ScienceWebzine\Workflow($pd,new \CodingPanda\ScienceWebzine\Issues($pd),new \CodingPanda\ScienceWebzine\Suggestions($pd));
$flow->migrate();
$ui=new \CodingPanda\ScienceWebzine\EditorialUi($flow,
    static fn(int $actor,string $cap):bool=>match($cap){AddonCapabilityKeyV1::wordpress('oj_science_webzine_suggest')=>in_array($actor,[41,42,43],true),AddonCapabilityKeyV1::wordpress('oj_science_webzine_read')=>in_array($actor,[41,42,43,44,45],true),AddonCapabilityKeyV1::wordpress('oj_science_webzine_draft_editor')=>in_array($actor,[43,44],true),AddonCapabilityKeyV1::wordpress('oj_science_webzine_review')=>$actor===81,default=>false},
    static fn(string $route,array $p):string=>'/test/'.$route.($p===[]?'':'/'.$p['issue_key']),static fn(callable $run):mixed=>$run(),
    static fn(int $scope,string $key,array $job,string $feedback):array=>(new \CodingPanda\OjPlatform\Kernel\Addon\WebzineWorker(
        $router,$store,'local-editorial','ollama'))->rewriteArticle($scope,$key,$job,$feedback,time()),
    static fn(string $key):mixed=>match($key){'OJ_WEBZINE_SCHOOL'=>'7','OJ_WEBZINE_EDITOR_ACCOUNTS'=>[7=>[43,44,45]],default=>null});
ok(!$ui->allowed(45,7,\CodingPanda\ScienceWebzine\EditorialUi::DRAFT),'legacy editor list bypassed explicit addon permission');
$form=static fn(string $op,string $key=''):array=>['operation'=>$op,'issue'=>$key,'token'=>wp_create_nonce('oj_science_webzine_editorial:7:'.$op.':'.$key)];
$t=webzineTime('2026-12-31T15:00:00');
$suggest=$form('suggest')+['topic'=>'인간형 로봇','category'=>'로봇·컴퓨팅 과학','privacy'=>'1'];
ok(str_contains($ui->student(41,7,$t),'name="topic"'),'student form missing');
expect('denied',fn()=>$ui->submit(41,7,'GET',$suggest,$t));
expect('denied',fn()=>$ui->submit(41,8,'POST',$suggest,$t));
ok(str_ends_with($ui->submit(41,7,'POST',$suggest,$t),'.suggest'),'suggest did not return safely');
$ui->submit(42,7,'POST',$form('suggest')+['topic'=>'humanoid','category'=>'로봇·컴퓨팅 과학','privacy'=>'1'],$t);
$withdraw=$form('withdraw')+['receipt'=>$flow->own(7,41,$t)[0]['receipt']];
expect('unknown_suggestion',fn()=>$ui->submit(42,7,'POST',$withdraw,$t));
expect('editorial_monthly_disabled',fn()=>$host->runMonthly(webzineTime('2027-01-03T18:00:00')));
putenv('OJ_WEBZINE_MONTHLY=1');
$assembled=$host->runMonthly(webzineTime('2027-01-03T18:00:00'));
ok($assembled===['assemble'=>'review_ready']&&$router->calls===17,'assembly did not add one separately sourced student article');
$first=$store->editorial(7,'2026-12')['revision'];
ok(count($first['articles'])===3&&count(array_filter($first['articles'],fn($a)=>$a['kind']==='student'))===1,'student aliases not merged');
ok(str_contains($ui->editor(81,7,'2026-12'),'NASA Valkyrie'),'teacher preview omits evidence');
$t=webzineTime('2027-01-04T08:00:00');
ok($host->runMonthly($t)===['review'=>'review_available'],'review slot missing');
ok(str_contains($ui->editor(81,7,'2026-12'),'name="title"')&&str_contains($ui->editor(81,7,'2026-12'),'name="feedback"'),'article editors unavailable');
$a=$first['articles'][0];
$ver=['rev'=>(string)$first['revision'],'digest'=>$first['hash'],'article'=>$a['id']];
$approveBefore=$form('approve','2026-12')+$ver+['check_sources'=>'1','check_facts'=>'1','check_privacy'=>'1','check_readability'=>'1'];
expect('review_not_complete',fn()=>$ui->submit(81,7,'POST',$approveBefore,$t));
$complete=$form('complete','2026-12')+$ver;
expect('denied',fn()=>$ui->submit(41,7,'POST',$complete,$t));
expect('denied',fn()=>$ui->submit(43,8,'POST',$complete,$t));
ok(!str_contains($ui->editor(44,7,'2026-12'),'이 검토본 발행 승인'),'delegated editor saw approval');
$ui->submit(43,7,'POST',$complete,$t);
ok($store->editorial(7,'2026-12')['status']==='review_complete'&&$store->editorial(7,'2026-12')['approval']===null,'review completed as a publication approval');
expect('denied',fn()=>$ui->submit(44,7,'POST',$approveBefore,$t));
$ui->submit(81,7,'POST',$form('reject','2026-12')+$ver,$t);
ok($store->editorial(7,'2026-12')['status']==='rejected'&&$store->editorial(7,'2026-12')['review']===null,'rejection did not clear review');
expect('rejected_revision_requires_change',fn()=>$ui->submit(43,7,'POST',$complete,$t));
$edit=$form('edit','2026-12')+$ver+['title'=>'교사가 고친 제목','summary'=>$a['summary']];
foreach($a['sections'] as $i=>$section){$edit['heading_'.$i]=$section['heading'];$edit['body_'.$i]=$section['body'];}
expect('denied',fn()=>$ui->submit(41,7,'POST',$edit,$t));
$ui->submit(44,7,'POST',$edit,$t);
$state=$store->editorial(7,'2026-12');$edited=$state['revision'];
ok($state['approval']===null&&$edited['articles'][0]['title']==='교사가 고친 제목'
    &&$edited['articles'][0]['slug']===$a['slug']&&$edited['articles'][0]['sources']===$a['sources']
    &&array_slice($edited['articles'],1)===array_slice($first['articles'],1),'manual edit altered immutable data or retained approval');
$ver=['rev'=>(string)$edited['revision'],'digest'=>$edited['hash'],'article'=>$a['id']];
$bad=$form('rewrite','2026-12')+$ver+['feedback'=>'전문 용어를 쉽게 바꿔 주세요'];
expect('invalid_feedback',fn()=>$ui->submit(81,7,'POST',array_replace($bad,['feedback'=>'연락처 12345678']),$t));
$router->unknownRef=true;
expect('unsupported_editorial_source',fn()=>$ui->submit(81,7,'POST',$bad,$t));
$afterFailure=$router->calls;
expect('rewrite_already_attempted',fn()=>$ui->submit(81,7,'POST',$bad,$t));
ok($router->calls===$afterFailure&&$store->editorial(7,'2026-12')['revision']===$edited,'failed rewrite altered article or repeated AI');
$router->unknownRef=false;
$ui->submit(81,7,'POST',array_replace($bad,['feedback'=>'첫 문단에서 개념을 먼저 설명해 주세요']),$t);
$first=$store->editorial(7,'2026-12')['revision'];
ok($first['articles'][0]['title']==='교사 의견을 반영한 시험 기사'&&$router->calls===$afterFailure+2
    &&array_slice($first['articles'],1)===array_slice($edited['articles'],1),'rewrite affected other articles or skipped fact check');
$approval=$form('approve','2026-12')+['rev'=>(string)$first['revision'],'digest'=>$first['hash'],'check_sources'=>'1','check_facts'=>'1','check_privacy'=>'1','check_readability'=>'1'];
expect('denied',fn()=>$ui->submit(41,7,'POST',$approval,$t));
expect('denied',fn()=>$ui->submit(81,7,'POST',array_replace($approval,['token'=>'expired']),$t));
expect('review_required',fn()=>$ui->submit(81,7,'POST',array_diff_key($approval,['check_facts'=>true]),$t));
$ui->submit(43,7,'POST',$form('complete','2026-12')+['rev'=>$approval['rev'],'digest'=>$approval['digest']],$t);
$ui->submit(81,7,'POST',$approval,$t);
$ui->submit(41,7,'POST',$withdraw,$t);
ok($store->editorial(7,'2026-12')['status']==='approved','first of two withdrawals invalidated approval');
$ui->submit(42,7,'POST',$form('withdraw')+['receipt'=>$flow->own(7,42,$t)[0]['receipt']],$t);
$second=$store->editorial(7,'2026-12')['revision'];
ok($second['revision']===$first['revision']+1&&count($second['articles'])===2,'last withdrawal did not remove the article');
expect('stale_revision',fn()=>$ui->submit(81,7,'POST',$approval,$t));
ok($host->runMonthly(webzineTime('2027-01-05T08:00:00'))===['publish'=>'held_no_approval'],'unapproved replacement published');
$approval['rev']=(string)$second['revision'];$approval['digest']=$second['hash'];
$ui->submit(43,7,'POST',$form('complete','2026-12')+['rev'=>$approval['rev'],'digest'=>$approval['digest']],$t);
$ui->submit(81,7,'POST',$approval,$t);
putenv('OJ_WEBZINE_AI_PROFILE');putenv('OJ_WEBZINE_AI_PROVIDER');
ok($host->runMonthly(webzineTime('2027-01-05T07:59:00'))===['month'=>'no_due_slot'],'published before scheduled time');
ok($host->runMonthly(webzineTime('2027-01-05T08:00:00'))===['publish'=>'published'],'approved issue did not publish without AI');
ok($host->runMonthly(webzineTime('2027-01-05T08:15:00'))===['month'=>'no_due_slot'],'issue published twice');
ok(count($store->published(7,'2026-12')['articles'])===2&&$store->published(8,'2026-12')===null,'published issue visibility or privacy incorrect');
(new \CodingPanda\ScienceWebzine\Registration($store,null,$ui))->register($gateway);
$withUi=$gateway->builder->close();
$routes=array_column(array_map(static fn($p)=>['url'=>$p->path(),'cap'=>$p->capability()],$withUi->publicPages()),'cap','url');
ok(count($routes)===6
    &&($routes['/oj-addons/oj-science-webzine/suggest']??'')==='oj_science_webzine_suggest'
    &&($routes['/oj-addons/oj-science-webzine/review/{issue_key}']??'')==='oj_science_webzine_review','workflow public route guards missing');
echo "PASS: separate student topic article, merge, owner withdrawal, teacher approval, stale revision, scheduled release without AI, single publication.\n";
