<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\NativeParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassService,ClassProblemAssessment};
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestService;
use CodingPanda\OjPlatform\Modules\Problems\Contract\{LearningProblemProvider,ContextLearningProblemProvider,ProblemAccessContext};
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Ui\View\NativeParticipationView;
use DomainException;

/** Explicit lifecycle for deployed assessments in classes and opted-in contests. */
final class CoreAssessmentParticipation
{
    private ?\Closure $enabled;
    public function __construct(private readonly ApplicationDatabase $db,private readonly NativeParticipationRepository $runs,private readonly ParticipationService $participation,SourceRegistry $sources,
        private readonly ClassService $classes,private readonly ClassProblemAssessment $assessments,private readonly ContestService $contests,private readonly LearningProblemProvider $problems,private readonly Clock $clock,private readonly ?WordPressUserGateway $users=null,?callable $enabled=null)
    {
        $this->enabled=$enabled===null?null:\Closure::fromCallable($enabled);
        $sources->register('core-classes',$this->classSource(...));$sources->register('core-contests',$this->contestSource(...));
        $assessments->attachParticipation($this->publishClass(...),$this->classPanel(...));
        $classes->attachAssessmentParticipationGuard($this->classSubmission(...));
        $contests->attachAssessmentParticipation($this->contestSubmission(...),$this->contestPanel(...));
    }
    private static function scope(string $source,int $id,int|string $deployment):array{return ['source'=>$source,'assignment'=>$id,'deployment'=>$deployment];}
    private function now():int{return $this->clock->now()->getTimestamp();}
    private function enabled():bool{return $this->enabled===null||($this->enabled)();}
    private function policyOperation(string $op):void{if(!$this->enabled()&&in_array($op,['policy.save','policy.freeze'],true)){throw new DomainException('새 참여 규칙 적용 기능이 꺼져 있습니다. 기존 응시는 그대로 유지됩니다.',503);}}
    private static function id(array $scope):int{if(!is_int($scope['assignment'])||$scope['assignment']<1){throw new DomainException('실제 평가 식별자를 확인하세요.',400);}return $scope['assignment'];}
    private function stamp(?string $local):?string{return $local===null||$local===''?null:Policy::stamp((new \DateTimeImmutable($local,$this->clock->now()->getTimezone()))->getTimestamp());}
    private function refs(int $actor,array $ids,int $classId=0,int $contestId=0):array
    {
        $out=[];$context=$classId>0?ProblemAccessContext::class($classId):($contestId>0?ProblemAccessContext::contest($contestId):ProblemAccessContext::general());
        foreach(array_values(array_unique($ids))as$id){$p=$this->problems instanceof ContextLearningProblemProvider?$this->problems->findForUserInContext($actor,$id,$context):$this->problems->findForUser($actor,$id);
            if($p===null){throw new DomainException('평가에 배정한 문제의 원래 권한과 판을 확인하세요.',403);}$out[]=['source'=>'oj-platform','kind'=>'problem','id'=>$id,'revision'=>$p->contentHash(),'operations'=>['view','submit','result']];}
        if(!$out){throw new DomainException('실제로 배정한 문제가 있어야 참여 규칙을 적용합니다.',409);}return $out;
    }
    private function assertExpiry(int $actor,array $draft,?string $nativeEnd):int
    {
        $p=$this->participation->policy($actor,$draft);$policy=$p['policy'];$controlled=$policy['monitoring']||$policy['access']!=='unrestricted'||!$policy['aiHelp']||$policy['fullscreen']==='required';
        $ends=array_filter([$nativeEnd,$policy['restrictionExpiresAt']],static fn($v)=>$v!==null);$expiry=$ends?min(array_map(Policy::epoch(...),$ends)):null;if($controlled&&($expiry===null||$expiry<=$this->now())){throw new DomainException('배포 전에 참여 규칙 적용 기한을 입력하세요.',409);}return $p['revision'];
    }
    private static function classProblems(array $config):array
    {$ids=[];foreach($config['definition']['criteria']??[]as$c){foreach($c['problems']as$id){$ids[]=$id;}}return array_values(array_unique($ids));}
    private static function classEnd(array $config):?string
    {
        $ends=[];foreach(self::classProblems($config)as$id){$until=$config['windows'][$id]['until']??null;if($until===null){return null;}$ends[]=$until;}return $ends?str_replace(' ','T',max($ends)).'Z':null;
    }
    public function publishClass(int $actor,int $id,int $version,array $config,array $students):void
    {
        if(!$this->enabled()){return;}
        $this->classes->findManaged($id,$actor);$draft=self::scope('core-classes',$id,'draft');$scope=self::scope('core-classes',$id,$version);$end=self::classEnd($config);
        $revision=$this->assertExpiry($actor,$draft,$end);$refs=$this->refs($actor,self::classProblems($config),$id);
        $this->runs->saveDeployment($scope,['required'=>true,'status'=>'pending','resources'=>$refs,'restrictionExpiresAt'=>$end,'students'=>$students,'createdAt'=>$this->now()]);
        $pin=$this->participation->freezePolicy($actor,$scope,$revision,'class-deploy:'.$id.':'.$version);
        $old=$this->runs->deployment($scope);$this->runs->saveDeployment($scope,array_replace($old,['status'=>'pinned','policyRevision'=>$pin['pinnedRevision']]),$old['revision']);
    }
    private function classData(int $actor,array $scope,int $student=0):array
    {
        $id=self::id($scope);if($scope['deployment']==='draft'){$class=$this->classes->findManaged($id,$actor);return ['teacher'=>true,'title'=>$class->name(),'marker'=>null,'end'=>null,'class'=>$class];}
        if(!is_int($scope['deployment'])||$scope['deployment']<1){throw new DomainException('배포한 수업 평가 판을 확인하세요.',400);}
        if($student===0){$class=$this->classes->findVisible($id,$actor);if(!$this->classes->canManage($actor,$class)){$student=$actor;}}
        $snapshot=$this->assessments->participationSnapshot($actor,$id,$student,$scope['deployment']);$marker=$this->runs->deployment($scope);
        return ['teacher'=>$snapshot['teacher'],'title'=>$snapshot['class']->name(),'marker'=>$marker,'end'=>self::classEnd($snapshot['definition']),'class'=>$snapshot['class'],'snapshot'=>$snapshot];
    }
    public function classSource(int $actor,array $context,string $op,array $payload=[]):array
    {
        $this->policyOperation($op);
        $scope=Context::scope($context);$student=$context['student']??0;$data=$this->classData($actor,$scope,$student);$marker=$data['marker'];
        if($student>0&&!$this->classes->isActiveLearner(self::id($scope),$student)){throw new DomainException('현재 수업의 활성 학생이 아닙니다.',403);}
        $run=isset($context['attempt'])?$this->runs->findRun($context):($student>0?$this->runs->currentRun($scope,$student):null);
        $finished=$run!==null&&($run['status']==='finished'||($data['snapshot']['assignedRevision']??$scope['deployment'])!==$scope['deployment']||!$data['class']->isOpenAt($this->clock->now()->format('Y-m-d H:i:s'))||($data['end']!==null&&Policy::epoch($data['end'])<$this->now()));
        if(isset($context['attempt'])&&$run===null){throw new DomainException('해당 수업 평가 응시가 없습니다.',403);}
        $result=['authorized'=>true,'teacher'=>$data['teacher'],'scope'=>$scope,'revision'=>'class:'.$scope['deployment'],'policyRequired'=>$marker!==null&&($this->enabled()||$run!==null),'policyScope'=>self::scope('core-classes',self::id($scope),'draft'),
            'preparationRevision'=>'class:'.$scope['deployment'],'title'=>$data['title'],'returnUrl'=>'/classes/'.self::id($scope).'/progress','restrictionExpiresAt'=>$data['end'],'requiredResources'=>$marker['resources']??[],
            'native'=>['student'=>$student?:$actor,'attempt'=>$run['context']['attempt']??'not-started','state'=>$run===null?'not_started':($finished?'finished':'active'),'reservationId'=>$run['reservationId']??null]];
        if(in_array($op,['prepare','native.start'],true)&&isset($data['snapshot'])&&(($data['snapshot']['assignedRevision']??null)!==$scope['deployment']||!$data['class']->isOpenAt($this->clock->now()->format('Y-m-d H:i:s')))){throw new DomainException('현재 배정되어 열려 있는 평가만 시작할 수 있습니다.',409);}
        if($op==='resource.authorize'){$result['classId']=self::id($scope);$result['submissionContext']=['classId'=>self::id($scope),'contestId'=>0,'groupId'=>0];}
        if($op==='monitor'){$result+=$this->monitorRows($actor,$scope,$payload);}
        if($op==='request'){$r=$payload['request']??[];$result['requestAllowed']=$this->nativeRequest($r,'classes',self::id($scope));}
        return $result;
    }
    private function contestScope(int $id):?array{$pointer=$this->runs->deployment(self::scope('core-contests',$id,'draft'));return isset($pointer['currentDeployment'])?self::scope('core-contests',$id,$pointer['currentDeployment']):null;}
    public function contestSource(int $actor,array $context,string $op,array $payload=[]):array
    {
        $this->policyOperation($op);
        $scope=Context::scope($context);$id=self::id($scope);$contest=$this->contests->findVisible($id,$actor);$teacher=false;
        try{$this->contests->findManaged($id,$actor);$teacher=true;}catch(DomainException){}
        $student=$context['student']??0;if($student>0&&!in_array($this->contests->participationStatus($id,$student),['active','group'],true)){throw new DomainException('현재 대회 참여 학생만 이용할 수 있습니다.',403);}
        if($student>0&&$student!==$actor&&!$teacher){throw new DomainException('본인 대회 참여만 이용할 수 있습니다.',403);}
        $marker=$scope['deployment']==='draft'?null:$this->runs->deployment($scope);if($scope['deployment']!=='draft'&&$marker===null){throw new DomainException('고정한 대회 문제 판을 확인하세요.',409);}
        $run=isset($context['attempt'])?$this->runs->findRun($context):($student>0?$this->runs->currentRun($scope,$student):null);if(isset($context['attempt'])&&$run===null){throw new DomainException('해당 대회 응시가 없습니다.',403);}
        $legacy=$student>0&&in_array($student,$marker['legacyStudents']??[],true);$ended=$this->contests->currentStage($contest)==='ended'||$contest->isArchived();
        $result=['authorized'=>true,'teacher'=>$teacher,'scope'=>$scope,'revision'=>'contest:'.$scope['deployment'],'policyRequired'=>$marker!==null&&!$legacy&&($this->enabled()||$run!==null),'policyScope'=>self::scope('core-contests',$id,'draft'),
            'preparationRevision'=>'contest:'.$scope['deployment'],'title'=>$contest->title(),'returnUrl'=>'/contests/'.$id,'restrictionExpiresAt'=>$this->stamp($contest->endsAt()),'requiredResources'=>$marker['resources']??[],
            'native'=>['student'=>$student?:$actor,'attempt'=>$run['context']['attempt']??'not-started','state'=>$run===null?'not_started':($run['status']==='finished'||$ended?'finished':'active'),'reservationId'=>$run['reservationId']??null]];
        if(in_array($op,['prepare','native.start'],true)&&$this->contests->currentStage($contest)!=='running'){throw new DomainException('진행 중인 대회에서만 평가를 시작할 수 있습니다.',409);}
        if($op==='resource.authorize'){$result['submissionContext']=['classId'=>0,'contestId'=>$id,'groupId'=>0];}
        if($op==='monitor'){$result+=$this->monitorRows($actor,$scope,$payload);}
        if($op==='request'){$result['requestAllowed']=$this->nativeRequest($payload['request']??[],'contests',$id);}
        return $result;
    }
    private function monitorRows(int $actor,array $scope,array $payload):array
    {
        $cursor=$payload['query']['nativeCursor']??'0';if($cursor===''){$cursor='0';}if(!is_string($cursor)||!ctype_digit($cursor)){throw new DomainException('명단 조회 위치를 확인하세요.',400);}$page=$this->runs->runs($scope,(int)$cursor,100);$students=[];$id=self::id($scope);$class=$scope['source']==='core-classes';
        $eligible=array_fill_keys($class?$this->classes->activeLearnerUserIds($id):$this->contests->participantUserIds($id),true);$versions=[];$ended=false;
        if($class){$snapshot=$this->classData($actor,$scope);$ended=!$snapshot['class']->isOpenAt($this->clock->now()->format('Y-m-d H:i:s'))||($snapshot['end']!==null&&Policy::epoch($snapshot['end'])<$this->now());$ids=array_values(array_unique(array_column(array_column($page['items'],'context'),'student')));if($ids){$rows=$this->db->rows('SELECT user_id,assessment_revision FROM class_assessment_results WHERE class_id=%d AND user_id IN ('.implode(',',array_fill(0,count($ids),'%d')).')',[$id,...$ids]);foreach($rows as$r){$versions[(int)$r['user_id']]=(int)$r['assessment_revision'];}}}
        else{$contest=$this->contests->findManaged($id,$actor);$ended=$contest->isArchived()||$this->contests->currentStage($contest)==='ended';}
        foreach($page['items']as$run){$student=$run['context']['student'];if(!isset($eligible[$student])){continue;}$state=$run['status']==='finished'||$ended||($class&&($versions[$student]??null)!==$scope['deployment'])?'finished':'active';$students[$student]=['student'=>$student,'attempt'=>$run['context']['attempt'],'name'=>'학생 #'.$student,'nativeState'=>$state];}
        foreach($this->users?->findMany(array_keys($students))??[]as$user){if(isset($students[$user->userId()])){$students[$user->userId()]['name']=$user->displayName();}}
        $students=array_values($students);
        return ['students'=>$students,'nextCursor'=>$page['nextCursor']];
    }
    private function nativeRequest(array $r,string $kind,int $id):bool
    {
        if(($r['kind']??null)==='route'){return in_array($r['key']??'',[$kind.'.show',$kind.'.progress',$kind.'.submissions'],true)&&($r['parameters'][$kind==='classes'?'class_id':'contest_id']??null)==$id;}
        return false;
    }
    private function classScope(int $actor,int $id):?array
    {try{$snapshot=$this->assessments->participationSnapshot($actor,$id,$actor);return self::scope('core-classes',$id,$snapshot['version']);}catch(DomainException $e){if(in_array($e->getCode(),[403,409],true)){return null;}throw $e;}}
    public function classSubmission(int $actor,int $id,int $problem):void
    {$scope=$this->classScope($actor,$id);if($scope===null||$this->runs->deployment($scope)===null){return;}$marker=$this->runs->deployment($scope);if(!in_array($problem,array_column($marker['resources'],'id'),true)){return;}$this->assertStarted($actor,$scope);}
    public function contestSubmission(int $actor,int $id,int $problem):void
    {$scope=$this->contestScope($id);if($scope===null){return;}$m=$this->runs->deployment($scope);if(in_array($actor,$m['legacyStudents']??[],true)){return;}$this->assertStarted($actor,$scope);}
    private function assertStarted(int $actor,array $scope):void
    {
        $run=$this->runs->currentRun($scope,$actor);if($run===null&&!$this->enabled()){return;}if($run===null||$run['status']!=='active'){throw new DomainException($run===null?'평가 화면에서 참여 규칙을 확인하고 평가를 시작하세요.':'이미 평가를 마쳤습니다. 새 제출을 접수할 수 없습니다.',409);}$this->participation->resume($actor,$run['context']);
    }
    public function command(int $actor,array $payload):array
    {
        $scope=Context::scope($payload['scope']??[]);$operation=$payload['operation']??'';$request=Context::requestId($payload['requestId']??'');$id=self::id($scope);
        if(!in_array($scope['source'],['core-classes','core-contests'],true)){throw new DomainException('기본 평가 제공자가 아닙니다.',403);}
        if($operation==='apply'&&$scope['source']==='core-contests'){return $this->applyContest($actor,$id,$request);}
        $source=$scope['source']==='core-classes'?$this->classSource(...):$this->contestSource(...);$data=$source($actor,$scope+['student'=>$actor],$operation==='start'?'native.start':'end');if(!$data['policyRequired']){return ['managed'=>false,'legacy'=>true];}
        $run=$this->runs->currentRun($scope,$actor);
        if($operation==='start'){
            if($run!==null){return $this->participation->resume($actor,$run['context']);}
            $prepared=$this->participation->prepare($actor,$scope,$request,$payload['options']??[]);$reservation=$prepared['reservationId'];if(!is_string($reservation)){return $prepared;}
            $context=$scope+['student'=>$actor,'attempt'=>$reservation];$run=$this->runs->bindRun($context,$reservation,['requestId'=>$request]);return $this->participation->begin($actor,$context,$reservation,$request);
        }
        if($operation==='finish'){
            if($run===null){throw new DomainException('시작된 본인 평가가 없습니다.',409);}$this->runs->finishRun($run['context']);return $this->participation->end($actor,$run['context'],$request);
        }
        throw new DomainException('평가 시작·마치기 작업을 확인하세요.',400);
    }
    private function applyContest(int $actor,int $id,string $request):array
    {
        $this->policyOperation('policy.freeze');
        $contest=$this->contests->findManaged($id,$actor);if($contest->isArchived()||$this->contests->currentStage($contest)==='ended'){throw new DomainException('종료한 대회에는 새 규칙을 적용하지 않습니다.',409);}
        $refs=$this->refs($actor,array_map(static fn($p)=>$p->problemId(),$this->contests->problems($id)),0,$id);$draft=self::scope('core-contests',$id,'draft');$revision=$this->assertExpiry($actor,$draft,$this->stamp($contest->endsAt()));
        $key=hash('sha256',json_encode([$id,$refs,$revision],JSON_THROW_ON_ERROR));$scope=self::scope('core-contests',$id,$key);$old=$this->runs->deployment($scope);
        if($old!==null){$pointer=$this->runs->deployment($draft);if(($pointer['currentDeployment']??null)!==$key){$this->runs->saveDeployment($draft,['currentDeployment'=>$key],$pointer['revision']??0);}return ['scope'=>$scope,'pinned'=>true];}
        $this->db->beginTransaction();try{
            $legacy=$this->contests->currentStage($contest)==='running'?$this->contests->participantUserIds($id):[];
            $marker=$this->runs->saveDeployment($scope,['required'=>true,'status'=>'pending','resources'=>$refs,'legacyStudents'=>$legacy,'createdAt'=>$this->now()]);
            $pin=$this->participation->freezePolicy($actor,$scope,$revision,$request);$this->runs->saveDeployment($scope,array_replace($marker,['status'=>'pinned','policyRevision'=>$pin['pinnedRevision']]),$marker['revision']);
            $pointer=$this->runs->deployment($draft);$this->runs->saveDeployment($draft,['currentDeployment'=>$key],$pointer['revision']??0);$this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}return ['scope'=>$scope,'pinned'=>true,'legacyStudentsPreserved'=>count($legacy)];
    }
    public function classPanel(int $actor,int $id,bool $teacher):string
    {
        if(!$this->enabled()){return '';}
        if($teacher){$this->classes->findManaged($id,$actor);$scopes=[];$current=$this->db->rows('SELECT DISTINCT assessment_revision FROM class_assessment_results WHERE class_id=%d ORDER BY assessment_revision DESC LIMIT 50',[$id]);foreach($current as$r){$s=self::scope('core-classes',$id,(int)$r['assessment_revision']);if($this->runs->deployment($s)!==null){$scopes[]=['scope'=>$s,'label'=>(int)$r['assessment_revision'].'판'];}}return NativeParticipationView::teacher(self::scope('core-classes',$id,'draft'),$scopes);}
        $scope=$this->classScope($actor,$id);return $scope!==null&&$this->runs->deployment($scope)!==null?NativeParticipationView::student($scope,$this->runs->currentRun($scope,$actor)):'';
    }
    public function contestPanel(int $actor,int $id,bool $teacher):string
    {
        if(!$this->enabled()){return '';}
        if($teacher){$this->contests->findManaged($id,$actor);$scope=$this->contestScope($id);return NativeParticipationView::teacher(self::scope('core-contests',$id,'draft'),$scope===null?[]:[['scope'=>$scope,'label'=>'현재 대회']],true);}
        $this->contests->findVisible($id,$actor);$scope=$this->contestScope($id);if($scope===null||!in_array($this->contests->participationStatus($id,$actor),['active','group'],true)||in_array($actor,$this->runs->deployment($scope)['legacyStudents']??[],true)){return '';}
        return NativeParticipationView::student($scope,$this->runs->currentRun($scope,$actor));
    }
}
