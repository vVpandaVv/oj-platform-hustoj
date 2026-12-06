<?php
declare(strict_types=1);
// Isolated native SQLite plus the actual shared service/HTTP dispatcher. No operating data or AI.
const OJEI_STORE_FIXTURE_ONLY = true;
require dirname(__DIR__) . '/store.php';
require_once dirname(__DIR__,2) . '/src/Participation.php';
require_once dirname(__DIR__,2) . '/src/Rest.php';
require_once dirname(__DIR__,3) . '/oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__,3) . '/oj-integration-rebuild/oj-platform');

use OJ\EssayInterview\{Participation,Rest,Store,InterviewAI};
use OJ\EssayInterview\Core\Plugin;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount,UserIdentity};

final class WP_REST_Request {
    public function __construct(private array $url,private array $body,private array $query){}
    public function get_url_params():array{return $this->url;}
    public function get_json_params():array{return $this->body;}
    public function get_param(string $key):mixed{return $this->query[$key]??$this->body[$key]??null;}
}
function register_rest_route(string $namespace,string $pattern,array $endpoint):void{$GLOBALS['participationNativeRoutes'][]=[$endpoint['methods'],'~^'.$pattern.'$~D',$endpoint['callback']];}
function get_userdata(int $user):object|false {global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT ID,display_name FROM wp_users WHERE ID=%d',$user),ARRAY_A);return $row?(object)$row:false;}
$actor=1;$admin=true;$workflowLearner=true;
$sources=new SourceRegistry();$sources->register('oj-essay-interview',[Participation::class,'source']);
$commonStore=new MemoryParticipationRepository();$common=new ParticipationService($commonStore,$sources);
$assets=['api'=>'/common','nonce'=>'isolated-fixture','script'=>'/resources/features/assessment-participation/workspace.js','style'=>'/resources/features/assessment-participation/workspace.css'];
$gateway=new AddonParticipationGateway('oj-essay-interview',$common,$assets);
$runtime=new class($gateway) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function __construct(private object $gateway){}
    public function participation():object{return $this->gateway;}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
    public function assessmentWorkflow():object{return $GLOBALS['essayPublicationGateway'];}
};
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$runtime);
$accounts=new class implements CurrentAccountProvider {
    public function current():CurrentAccount{$id=get_current_user_id();return new CurrentAccount(new UserIdentity($id,'fixture-'.$id,'fixture-'.$id.'@example.test','격리 사용자 '.$id),null);}
};
$http=new AssessmentParticipationRuntime($common,$accounts,$assets);
$id=deployed(1,'공통 참여 정책 실제 연결 평가',$rubric,2,[6],['durationMinutes'=>40]);
$row=Store::row($id,6);$target=(int)$row['target_id'];
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending'],['id'=>$target]);
$policy=Policy::defaults();$policy['restrictionExpiresAt']=Policy::stamp(time()+3600);
$gateway->savePolicy(1,Participation::scope($id),$policy,0,'browser-policy-0001');
$gateway->freezePolicy(1,Participation::scope($id,$target),1,'browser-freeze-0001');
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'1'],['id'=>$target]);
InterviewAI::$respond=static fn()=>['question'=>'도시의 녹지가 기온에 미치는 영향을 근거와 함께 설명해 주세요.','basis'=>['criterion'=>'근거','score'=>8]];
Rest::register();
while(($line=fgets(STDIN))!==false){
    try{
        $q=json_decode($line,true,flags:JSON_THROW_ON_ERROR);$actor=(int)$q['actor'];$admin=$actor===1;
        if(!in_array($actor,[1,6],true))throw new RuntimeException('Fixture actor not allowed');
        foreach(['HTTP_X_OJP_FULLSCREEN_SUPPORTED','HTTP_X_OJP_FULLSCREEN_READY']as$key)unset($_SERVER[$key]);
        foreach(['x-ojp-fullscreen-supported'=>'HTTP_X_OJP_FULLSCREEN_SUPPORTED','x-ojp-fullscreen-ready'=>'HTTP_X_OJP_FULLSCREEN_READY']as$header=>$key)if(isset($q['headers'][$header]))$_SERVER[$key]=$q['headers'][$header];
        $status=200;$result=null;
        if($q['path']==='/fixture/context')$result=['assignment'=>$id,'target'=>$target];
        elseif($q['path']==='/fixture/inspect'){
            $native=Store::row($id,6);$rows=$commonStore->leases(\CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Context::key(Participation::scope($id,$target)),[6]);
            $result=['native'=>$native,'common'=>$rows,'rawEvents'=>(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_oj_essay_events'),'observations'=>$rows?$commonStore->events(end($rows)['id']):[]];
        }elseif($q['path']==='/fixture/page'){
            if($actor===1){ob_start();require __DIR__.'/teacher-console-shell.php';$html=ob_get_clean();}
            else{
                if(!function_exists('rest_url')){function rest_url(string $path):string{return '/api/';}}
                if(!function_exists('wp_create_nonce')){function wp_create_nonce(string $action):string{return 'isolated-fixture';}}
                if(!function_exists('esc_attr')){function esc_attr(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}}
                require_once dirname(__DIR__,2).'/src/Page.php';
                $page=(new \OJ\EssayInterview\Page(false))->handle(new \CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.oj_essay_interview.student',6,[],[],'ko-KR','fixture-student'));
                $html='<!doctype html><html lang="ko"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/assets/app.css"></head><body class="ojp-app"><main>'.$page->body().'</main><script src="/resources/ui/js/oj-ui.js"></script><script src="/assets/app.js"></script></body></html>';
            }
            $result=['html'=>str_replace('</head>',$http->bootstrap($actor).'</head>',$html)];
        }elseif($q['path']==='/common')$result=$http->dispatch($actor,$q['body']??[]);
        else{
            $path=$q['path'];$decision=$common->guard($actor,['kind'=>'rest','key'=>'/oj-essay-interview/v1'.$path,'path'=>'/oj-essay-interview/v1'.$path,'method'=>$q['method'],'query'=>$q['query']??[],'body'=>$q['body']??[]]);
            if(!$decision['allowed']){$status=423;$result=$decision;}
            else foreach($GLOBALS['participationNativeRoutes']as[$method,$pattern,$callback])if($q['method']===$method&&preg_match($pattern,$path,$matches)){$result=$callback(new WP_REST_Request($matches,$q['body']??[],$q['query']??[]));break;}
        }
        if(is_wp_error($result)){$status=$result->data['status'];$result=['code'=>$result->code,'message'=>$result->message];}
    }catch(Throwable $e){$status=$e instanceof DomainException&&in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():500;$result=['message'=>$e->getMessage()];fwrite(STDERR,(string)$e."\n");}
    echo wp_json_encode(['status'=>$status,'body'=>$result],JSON_UNESCAPED_UNICODE)."\n";
}
