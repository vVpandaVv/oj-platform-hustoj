<?php
declare(strict_types=1);
require __DIR__.'/test-bootstrap.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use FocusTracker\Addon\{Assessment_Participation as Participation,Runtime_Bridge};
use FocusTracker\Database\{Activity_Repository,Observation_Design,Participation_Repository};
$contexts=new class implements Api\AddonAssignmentRosterGatewayV1,Api\AddonLearningContextGatewayV1 {
    public bool $member=true;
    public function authorize(Api\AddonContextAccessRequestV1 $r):Api\AddonContextAccessDecisionV1{
        $ok=$r->contextId()==='group:1'&&($r->actorUserId()===1||($r->actorUserId()===2&&$this->member));
        return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:1','정식 그룹','active','v1',$r->actorUserId()===1?'owner':'member'):null,'focus-participation');
    }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{throw new LogicException('unused');}
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{return new Api\AddonContextPageV1(true,[],'',null);}
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q):Api\AddonContextPageV1{return new Api\AddonContextPageV1(true,$q->actorUserId()===2&&$this->member?[new Api\AddonContextSummaryV1('group','group:1','정식 그룹','active','v1')]:[],'',null);}
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1{return new Api\AddonAssignmentLearnerPageV1(true,[new Api\AddonAssignmentLearnerV1(2,'membership-v1','학생')],'','roster-v1',null);}
};
$registry=new SourceRegistry();$registry->register('focus-tracker',[Participation::class,'authorize']);
$service=new ParticipationService(new MemoryParticipationRepository(),$registry);
$gateway=new AddonParticipationGateway('focus-tracker',$service,['script'=>'/participation.js','style'=>'/participation.css','api'=>'/participation','nonce'=>'fixture']);
$runtime=new class($contexts,$gateway) implements Api\AddonParticipationRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $contexts,private Api\AddonParticipationGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->contexts;}
    public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('focus-tracker',FOCUS_TRACKER_VERSION,'^2.18.0',OJ_PLATFORM_VERSION,'^1.17','1.17.0','accepted','','v1',[],'participation-test');}
};
Runtime_Bridge::connect($runtime);$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);++$checks;echo "PARTICIPATION OK $message\n";};
$GLOBALS['focus_test_user_id']=1;
Observation_Design::save(1,'',['name'=>'참여 평가 활동'],'primary');
$scopeData=['name'=>'평가 활동','owner_user_id'=>1,'context_type'=>'group','context_id'=>'group:1','problem_ids'=>[123],
    'target_pages'=>['problem'],'starts_at'=>gmdate('Y-m-d H:i:s',time()-60),'ends_at'=>gmdate('Y-m-d H:i:s',time()+3600),
    'weight_focus'=>8,'weight_selfreg'=>6,'weight_activity'=>6,'design_ref'=>'primary','design_version'=>1];
$legacyId=Activity_Repository::create($scopeData);$id=Activity_Repository::create($scopeData+['workflow_snapshot'=>['participationPolicyVersion'=>1]]);
$activity=Activity_Repository::find($id);$check(!Participation::required(Activity_Repository::find($legacyId))&&Participation::required($activity),'Only explicitly marked assessment deployment is controlled');
$policy=$gateway->policy(1,Participation::designScope('primary'));$policy['policy']['monitoring']=false;
$gateway->savePolicy(1,Participation::designScope('primary'),$policy['policy'],0,'focus-policy-save-1');Participation::freeze($activity);
$GLOBALS['focus_test_user_id']=2;
$list=Participation::listing();$check(is_array($list)&&array_column($list['activities'],'id')===[$id],'Student native list excludes ordinary observation schedules');
$check(Participation::working(2,$id)===null,'Merely listing or viewing creates no working generation');
$before=(int)$wpdb->get_var('SELECT COUNT(*) FROM '.FocusTracker\Database\Installer::participations_table());
$started=Participation::execute($id,'start',[]);$check(is_array($started)&&$started['assessmentParticipation']['managed'],'Actual SQLite working start binds the real common gateway');
$generation=$started['working']['generation'];$lease=$started['assessmentParticipation']['participation'];
$check(preg_match('/^[a-f0-9]{32}$/D',$generation)===1&&$lease['context']['attempt']===$generation,'Native working generation is distinct from page session_uid');
$check((int)$wpdb->get_var('SELECT COUNT(*) FROM '.FocusTracker\Database\Installer::participations_table())===$before,'Assessment controls do not manufacture observation participations');
$again=Participation::execute($id,'start',[]);$check($again['working']['generation']===$generation&&$again['assessmentParticipation']['participation']['id']===$lease['id'],'Duplicate start preserves one working generation and lease');
$check($lease['policy']['monitoring']===false&&$started['working']['status']==='active','Monitoring off does not end the native activity');
$bad=Participation::execute($id,'end',['generation'=>str_repeat('f',32)]);$check($bad instanceof WP_Error&&$bad->data['status']===409,'Wrong generation cannot end another native activity');
$contexts->member=false;$blocked=Participation::execute($id,'resume',[]);$check($blocked instanceof WP_Error&&$blocked->data['status']===403,'Current group revocation is rechecked');$contexts->member=true;
$ended=Participation::execute($id,'end',['generation'=>$generation]);$check(is_array($ended)&&$ended['working']['status']==='finished'&&$ended['assessmentParticipation']['participation']['status']==='ended','Only explicit native completion ends assessment control');
$check(Activity_Repository::find($id)===$activity,'Native completion leaves schedule, observation weights, target_pages and grading snapshot unchanged');
$resume=Participation::execute($id,'resume',[]);$check(is_array($resume)&&$resume['assessmentParticipation']['managed']===false,'Ended generation resumes its native state without reapplying controls');
$ordinary=Participation::execute($legacyId,'start',[]);$check($ordinary instanceof WP_Error&&Participation::working(2,$legacyId)===null,'Legacy general observation cannot silently acquire an assessment attempt');
$check(FocusTracker\Privacy\Personal_Data::erase_user(2)&&Participation::working(2,$id)===null,'Account erasure removes the separate native generation under the privacy lock');
echo "Focus assessment participation: $checks SQL/native/core-service checks passed.\n";
