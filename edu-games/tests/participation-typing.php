<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Typing\{Participation,Service,Repository};
spl_autoload_register(static function(string $class):void{
    $prefix='CodingPanda\\OjPlatform\\Modules\\';if(str_starts_with($class,$prefix)){
        $file=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/modules/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require $file;
    }
});
$wpdb=new Typing_Test_DB();
typing_test_runtime(static fn($request)=>new Api\AddonContextAccessDecisionV1(true,'',new Api\AddonContextSnapshotV1('group','g1','1반','active','r1','member'),'participation-test'));
$native=(new ReflectionProperty(Runtime_Bridge::class,'runtime'))->getValue();
$sources=new SourceRegistry();$sources->register('edu-games',[Participation::class,'authorize']);
$service=new ParticipationService(new MemoryParticipationRepository(),$sources);
$gateway=new class($service) implements Api\AddonParticipationGatewayV1 {
    public bool $failBegin=false;
    public function __construct(public ParticipationService $service){}
    public function policy(int $a,array $s):array{return $this->service->policy($a,$s);}
    public function savePolicy(int $a,array $s,array $p,int $r,string $id):array{return $this->service->savePolicy($a,$s,$p,$r,$id);}
    public function freezePolicy(int $a,array $s,int $r,string $id):array{return $this->service->freezePolicy($a,$s,$r,$id);}
    public function prepare(int $a,array $s,string $id,array $o=[]):array{return $this->service->prepare($a,$s,$id,$o);}
    public function begin(int $a,array $c,string $r,string $id):array{if($this->failBegin)throw new DomainException('begin unavailable',503);return $this->service->begin($a,$c,$r,$id);}
    public function resume(int $a,array $c):array{return $this->service->resume($a,$c);}
    public function end(int $a,array $c,string $id):array{return $this->service->end($a,$c,$id);}
    public function command(int $a,array $c):array{return $this->service->command($a,$c);}
    public function state(int $a):array{return $this->service->state($a);}
    public function monitor(int $a,array $s,array $q=[]):array{return $this->service->monitor($a,$s,$q);}
    public function events(int $a,string $id,array $b):array{return $this->service->events($a,$id,$b);}
    public function resources(int $a,array $s,array $q=[]):array{return $this->service->resources($a,$s,$q);}
    public function handoff(int $a,string $id,array $r,string $request):array{return $this->service->handoff($a,$id,$r,$request);}
    public function guard(int $a,array $r):array{return $this->service->guard($a,$r);}
    public function assets():array{return ['script'=>'/participation.js','style'=>'/participation.css','api'=>'/participation','nonce'=>'fixture'];}
};
$runtime=new class($native,$gateway) implements Api\AddonParticipationRuntimeContextV1 {
    public function __construct(private Api\AddonRuntimeContextV1 $native,private Api\AddonParticipationGatewayV1 $gateway){}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return $this->native->snapshot();}
    public function contexts():Api\AddonContextGatewayV1{return $this->native->contexts();}
    public function aiTasks():Api\AddonAiTaskGatewayV1{return $this->native->aiTasks();}
    public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}
};
Runtime_Bridge::reset($runtime);$checks=0;
$check=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);++$checks;echo "PARTICIPATION OK $why\n";};
$as=static function(int $id):void{$GLOBALS['test_user_id']=$id;$GLOBALS['caps']=$id===1?['edu_games_manage','edu_games_play']:['edu_games_play'];};
$as(1);$sample=array_values(array_filter(Service::catalog()['samples'],static fn($row)=>$row['language']==='python'))[0];
$input=['title'=>'참여 정책 평가','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>2,'sampleIds'=>[$sample['id']],'contexts'=>[['type'=>'group','id'=>'g1','revision'=>'r1','label'=>'1반']]];
$created=Service::create_evaluation($input);$check(!is_wp_error($created)&&$created['evaluation']['participationPolicyVersion']===1,'New native evaluation carries an explicit policy marker');$id=$created['evaluation']['id'];
$scope=Participation::scope($id);$policy=$gateway->policy(1,$scope);$policy['policy']['monitoring']=false;
$gateway->savePolicy(1,$scope,$policy['policy'],0,'teacher-policy-1');
$check(!is_wp_error(Service::set_status($id,'open')),'Native deployment pins teacher policy before opening');
$as(7);$run=Service::start(['evaluationId'=>$id]);$check(!is_wp_error($run)&&$run['assessmentParticipation']['managed'],'Real SQLite typing run is bound after its committed native start');
$check($run['assessmentParticipation']['participation']['context']['attempt']===$run['token'],'Participation binds the exact opaque native run token');
$check($run['assessmentParticipation']['participation']['policy']['monitoring']===false,'Monitoring off preserves native timing and recording');
$again=Service::start(['evaluationId'=>$id]);$check($again['token']===$run['token']&&$again['assessmentParticipation']['participation']['id']===$run['assessmentParticipation']['participation']['id'],'Repeated start resumes one native run and one lease');
$check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_edu_games_typing_runs')===1,'Prepare/begin do not manufacture another run');
$stored=Repository::run($run['token'],7);$state=Repository::state($stored);$state['deadline']=microtime(true)-0.1;$state['startedAt']=$state['deadline']-$state['durationSeconds'];
$wpdb->db->prepare('UPDATE wp_edu_games_typing_runs SET state_json=?,deadline_at=? WHERE id=?')->execute([json_encode(Repository::checkpoint($state)),gmdate('Y-m-d H:i:s',(int)$state['deadline']),$stored['id']]);
$finished=Participation::result(Service::update(['token'=>$run['token'],'revision'=>0,'requestId'=>'finish-typing-1','events'=>[],'finish'=>true]));
$check(!is_wp_error($finished)&&$finished['status']==='finished'&&$finished['assessmentParticipation']['participation']['status']==='ended','Only native final reception ends the lease');
$check(($gateway->state(7)['managed']??null)===false,'Native completion clears participation without changing its score');
$as(1);$new=Service::create_evaluation($input);$newId=$new['evaluation']['id'];Service::set_status($newId,'open');$as(8);$gateway->failBegin=true;
$failed=Service::start(['evaluationId'=>$newId]);$check(is_wp_error($failed)&&$failed->data['status']===503,'Native commit followed by begin failure is explicit');
$row=$wpdb->get_row('SELECT * FROM wp_edu_games_typing_runs WHERE evaluation_id='.$newId.' AND user_id=8',ARRAY_A);$check($row&&$row['status']==='running','Begin failure preserves the actual saved run');
$gateway->failBegin=false;$recovered=Participation::result(Service::update(['token'=>$row['token']],true));
$check(!is_wp_error($recovered)&&$recovered['assessmentParticipation']['participation']['context']['attempt']===$row['token'],'Resume recovers prepared reservation using the exact real attempt');
$as(9);$denied=Service::start(['evaluationId'=>9999]);$check(is_wp_error($denied),'Unknown native evaluation never starts');
$personal=Service::start(['language'=>'python','sampleId'=>$sample['id']]);$check(!is_wp_error($personal)&&!isset($personal['assessmentParticipation']),'Evaluation zero personal typing stays unmanaged');
$as(7);$auth=Participation::authorize(7,Participation::scope($id)+['student'=>7],'prepare.cancel',['reservation'=>['createdAt'=>time()-3600]]);
$check($auth['native']['state']==='finished','Completed native trial after preparation cannot masquerade as not started');
$auth=Participation::authorize(7,Participation::scope($id)+['student'=>7],'prepare.cancel',['reservation'=>['createdAt'=>time()+3600]]);
$check($auth['native']['state']==='not_started','Older completed trial does not block cancelling a later unused preparation');
$as(1);$monitor=$gateway->monitor(1,Participation::scope($newId));$check(count($monitor['items'])===1&&$monitor['items'][0]['student']===8,'Actual common monitor reads bounded native targets and real current run facts');
$legacy=Repository::evaluation($id);$config=json_decode($legacy['config_json'],true);unset($config['participationPolicyVersion']);$wpdb->db->prepare('UPDATE wp_edu_games_typing_evaluations SET config_json=? WHERE id=?')->execute([json_encode($config),$id]);
$check(!Participation::required(Repository::evaluation($id)),'Existing unmarked deployment remains legacy');
echo "Typing participation: $checks native SQL/core-service checks passed.\n";
