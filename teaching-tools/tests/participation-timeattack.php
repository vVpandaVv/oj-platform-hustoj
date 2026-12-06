<?php
declare(strict_types=1);
require __DIR__.'/participation-native.php';
// Actual core resolver; only its original problem provider is an isolated fixture.
// No submission-result lookup is exercised, so those two dependencies stay uninitialized.
$provider=new class implements CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblemProvider{
    public bool $allowed=true;
    public function findForUser(int $actor,int $id):?CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblem{return $this->allowed&&$id===123?new CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblem(123,'정식 문제','본문','입력','출력','',2,[],0,0,true,hash('sha256','native-problem-123')):null;}
    public function findManyForUser(int $actor,array $ids):array{$out=[];foreach($ids as$id)if($p=$this->findForUser($actor,$id))$out[$id]=$p;return $out;}
    public function catalogForUser(int $actor,int $limit=500):array{return array_values($this->findManyForUser($actor,[123]));}
    public function recentForUser(int $actor,int $limit=5):array{return $this->catalogForUser($actor,$limit);}
    public function publicCatalog(int $limit=500):array{return $this->catalogForUser(1,$limit);}
    public function catalogRevision():string{return 'native-problem-v1';}
};
$coreResources=(new ReflectionClass(CodingPanda\OjPlatform\Kernel\Addon\CoreParticipationResources::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($coreResources,'problems'))->setValue($coreResources,$provider);$sources->registerResources('oj-platform',$coreResources);
$timeSettings=['title'=>'정식 시간 평가','mode'=>'live','minutes'=>2,'problems'=>[['problemId'=>123,'title'=>'정식 문제']]];
$saved=TeachingTools\Sessions\Assessment_Designs::save(new WP_REST_Request(['tool'=>'timeattack'],$timeSettings));$timeScope=TeachingTools\Sessions\Participation::designScope('timeattack',$saved['ref']);
$policy=$gateway->policy(1,$timeScope);$policy['policy']['monitoring']=false;$gateway->savePolicy(1,$timeScope,$policy['policy'],0,'timeattack-policy-1');
$timeInput=['toolType'=>'timeattack','mode'=>'live','state'=>['remainingSeconds'=>120,'problems'=>$timeSettings['problems'],'roster'=>[['id'=>2,'name'=>'학생 둘']]],'designRef'=>$saved['ref'],'participationAssessment'=>true,'context'=>$input['context']];
$timeCreated=TeachingTools\Rest\Controllers\Sessions_Controller::create_session(new WP_REST_Request([],$timeInput));$check(is_array($timeCreated),'Timeattack exact problem query uses production core resolver'.(is_array($timeCreated)?'':': '.json_encode($timeCreated,JSON_UNESCAPED_UNICODE)));
$GLOBALS['participationActor']=2;$timeJoined=TeachingTools\Rest\Controllers\Sessions_Controller::join_session(new WP_REST_Request(['code'=>$timeCreated['joinCode']],['confirmJoin'=>true]));
$check(is_array($timeJoined)&&$timeJoined['assessmentParticipation']['participation']['requiredResources']===[['source'=>'oj-platform','kind'=>'problem','id'=>123,'revision'=>hash('sha256','native-problem-123'),'operations'=>['view','submit','result']]],'Required problem keeps original ID/contentHash and operation boundary');
$auth=TeachingTools\Sessions\Participation::authorize(2,TeachingTools\Sessions\Participation::scope($timeCreated['sessionId'])+['student'=>2,'attempt'=>$timeCreated['sessionId']],'resource.authorize');
$check(!isset($auth['submissionContext']),'Native audience group never invents a different original OJ submission context');
$provider->allowed=false;
try{$gateway->handoff(2,$timeJoined['assessmentParticipation']['participation']['id'],$timeJoined['assessmentParticipation']['participation']['requiredResources'][0]+['collector'=>'timeattack_tab_1'],'timeattack-revoked-1');throw new RuntimeException('Revoked problem opened');}catch(DomainException $error){$check($error->getCode()===403,'Original problem ACL is rechecked at resource open');}
$provider->allowed=true;$GLOBALS['participationActor']=1;
$monitor=$gateway->monitor(1,TeachingTools\Sessions\Participation::scope($timeCreated['sessionId']));$check(count($monitor['items'])===1&&$monitor['items'][0]['student']===2,'Actual common monitor consumes bounded accepted native roster');
echo "Teaching timeattack participation: 5 additional native/core resource checks passed.\n";
