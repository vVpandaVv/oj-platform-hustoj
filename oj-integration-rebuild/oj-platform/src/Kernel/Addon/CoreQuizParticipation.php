<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Kernel\Composition\ProblemsBundle;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\NativeParticipationRepository;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\{ApplicationDatabase,DatabaseReadStatus};
use CodingPanda\OjPlatform\Modules\Problems\Contract\{QuizParticipationLifecycle,QuizParticipationRepository,ProblemAccessContext,ContextLearningProblemProvider};
use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemId,QuizAttempt,QuizDefinition,QuizRevision};
use DomainException;

/** The original quiz repository owns publication/start commits and actual attempt IDs. */
final class CoreQuizParticipation implements QuizParticipationLifecycle
{
    private NativeParticipationRepository $native;
    private array $pending=[];
    private array $navigation=[];
    private \Closure $enabled;
    public function __construct(private readonly ParticipationService $participation,SourceRegistry $sources,private readonly ApplicationDatabase $db,private readonly ProblemsBundle $problems,private readonly array $assets=[],private readonly ?\CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway $users=null,?callable $enabled=null)
    {
        $this->enabled=$enabled===null?static fn():bool=>true:\Closure::fromCallable($enabled);
        $this->native=new NativeParticipationRepository($db);
        $repository=$problems->quizRepository();
        if(!$repository instanceof QuizParticipationRepository){throw new \LogicException('Quiz participation requires native transactional callbacks.');}
        $sources->register('core-quiz',[$this,'source']);
        $repository->attachParticipation($this);$problems->quizzes()->attachParticipation($this);
    }
    public static function scope(int $problem,int|string $revision='draft'):array{return ['source'=>'core-quiz','assignment'=>$problem,'deployment'=>$revision];}
    private static function positive(mixed $id):int
    {if((is_int($id)||is_string($id))&&preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id)&&filter_var($id,FILTER_VALIDATE_INT)!==false){return (int)$id;}throw new DomainException('퀴즈 원본 번호를 확인하세요.',400);}
    private static function nav(?ProblemAccessContext $nav):array{return ['classId'=>$nav?->classId(),'contestId'=>$nav?->contestId(),'contestProblemNumber'=>$nav?->contestProblemNumber()];}
    private static function context(array $nav):ProblemAccessContext
    {return !empty($nav['classId'])?ProblemAccessContext::class(self::positive($nav['classId'])):(!empty($nav['contestId'])?ProblemAccessContext::contest(self::positive($nav['contestId']),$nav['contestProblemNumber']??null):ProblemAccessContext::general());}
    private function read(string $sql,array $values):?array{$row=$this->db->row($sql,$values);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}return $row;}
    private function grant(int $actor,array $scope,array $nav):void
    {
        $key=Context::key($scope);$old=$this->read('SELECT state_json FROM assessment_participation_quiz_access_grants WHERE scope_key=%s AND actor_id=%d',[$key,$actor]);
        $prior=$old===null?[]:json_decode($old['state_json'],true,32,JSON_THROW_ON_ERROR);
        if(isset($prior['_nativeModes'])){$nav['_nativeModes']=$prior['_nativeModes'];}
        $data=['expires_epoch'=>time()+900,'state_json'=>json_encode($nav,JSON_THROW_ON_ERROR)];
        if($old===null){try{$this->db->insert('assessment_participation_quiz_access_grants',['scope_key'=>$key,'actor_id'=>$actor]+$data);}catch(\Throwable $e){throw new DomainException('퀴즈 시작 안내를 준비하지 못했습니다.',503,$e);}}
        else{$this->db->update('assessment_participation_quiz_access_grants',$data,['scope_key'=>$key,'actor_id'=>$actor]);}
    }
    private function mode(QuizAttempt $attempt):string
    {
        $scope=self::scope($attempt->problemId()->value(),$attempt->revisionId());$row=$this->read('SELECT state_json FROM assessment_participation_quiz_access_grants WHERE scope_key=%s AND actor_id=%d',[Context::key($scope),$attempt->userId()]);
        $metadata=$row===null?[]:json_decode($row['state_json'],true,32,JSON_THROW_ON_ERROR);
        return $metadata['_nativeModes'][(string)$attempt->id()]??'legacy';
    }
    private function recordMode(QuizAttempt $attempt,bool $required):void
    {
        $scope=self::scope($attempt->problemId()->value(),$attempt->revisionId());$row=$this->read('SELECT state_json FROM assessment_participation_quiz_access_grants WHERE scope_key=%s AND actor_id=%d',[Context::key($scope),$attempt->userId()]);
        $metadata=$row===null?[]:json_decode($row['state_json'],true,32,JSON_THROW_ON_ERROR);
        $metadata['_nativeModes'][(string)$attempt->id()]=$required?'required':'legacy';
        if(count($metadata['_nativeModes'])>100){$metadata['_nativeModes']=array_slice($metadata['_nativeModes'],-100,null,true);}
        // This is a fact about an actual inserted native attempt; navigation expiry does not erase it.
        $this->grant($attempt->userId(),$scope,$metadata);
        $this->db->update('assessment_participation_quiz_access_grants',['state_json'=>json_encode($metadata,JSON_THROW_ON_ERROR)],['scope_key'=>Context::key($scope),'actor_id'=>$attempt->userId()]);
    }
    private function grantNavigation(int $actor,array $scope):array
    {
        if(isset($this->navigation[$actor])){return $this->navigation[$actor];}
        $row=$this->read('SELECT state_json,expires_epoch FROM assessment_participation_quiz_access_grants WHERE scope_key=%s AND actor_id=%d',[Context::key($scope),$actor]);
        return $row!==null&&(int)$row['expires_epoch']>time()?json_decode($row['state_json'],true,16,JSON_THROW_ON_ERROR):[];
    }
    private function nested(int $actor,int $problem,?ProblemAccessContext $context):bool
    {
        if($context===null||$context->isGeneral()){return false;}
        $parent=$this->participation->state($actor)['participation']??null;
        $expected=$context->classId()!==null?['core-classes',$context->classId()]:['core-contests',$context->contestId()];
        if($parent===null||($parent['context']['source']??null)!==$expected[0]||($parent['context']['assignment']??null)!==$expected[1]){return false;}
        $provider=$this->problems->learningProblems();$actual=$provider instanceof ContextLearningProblemProvider?$provider->findForUserInContext($actor,$problem,$context):$provider->findForUser($actor,$problem);
        if($actual===null){return false;}
        foreach($parent['requiredResources']??[]as$r){if(($r['source']??null)==='oj-platform'&&($r['kind']??null)==='problem'&&($r['id']??null)===$problem&&($r['revision']??null)===$actual->contentHash()&&in_array('submit',$r['operations']??[],true)){return true;}}
        return false;
    }
    public function published(int $actor,ProblemId $problem,int $revision,QuizDefinition $definition):void
    {
        if(!($this->enabled)()){return;}
        $draft=$this->participation->policy($actor,self::scope($problem->value()));$policy=$draft['policy'];
        $controlled=$policy['monitoring']||$policy['access']!=='unrestricted'||!$policy['aiHelp']||$policy['fullscreen']==='required';
        if($controlled&&($policy['restrictionExpiresAt']===null||Policy::epoch($policy['restrictionExpiresAt'])<=time())){throw new DomainException('퀴즈 게시 전에 평가 참여 설정에서 참여 규칙 적용 기한을 정하세요. 원래 응시 횟수와 점수는 바뀌지 않습니다.',409);}
        $scope=self::scope($problem->value(),$revision);
        $marker=$this->native->saveDeployment($scope,['required'=>true,'pin'=>'pending','contentHash'=>$definition->contentHash()]);
        $pin=$this->participation->freezePolicy($actor,$scope,$draft['revision'],'quiz-publish:'.$revision);
        $this->native->saveDeployment($scope,['required'=>true,'pin'=>$pin['pinnedRevision'],'contentHash'=>$definition->contentHash()],$marker['revision']);
    }
    public function prepare(int $actor,QuizRevision $revision,string $attemptKey,?ProblemAccessContext $context,array $options=[]):?array
    {
        if(!($this->enabled)()){return null;}
        if($this->nested($actor,$revision->problemId()->value(),$context)){return null;}
        $scope=self::scope($revision->problemId()->value(),$revision->id());
        if($this->native->deployment($scope)===null){return null;}
        foreach($this->problems->quizRepository()->attemptsForUser($revision->problemId(),$actor)as$old){if(hash_equals($old->attemptKey(),$attemptKey)&&($old->status()!=='in_progress'||$this->native->findRun($scope+['student'=>$actor,'attempt'=>$old->id()])!==null||$this->mode($old)==='legacy')){return null;}}
        $this->navigation[$actor]=self::nav($context);
        $gateway=new AddonParticipationGateway('core-quiz',$this->participation);
        $reservation=$gateway->prepare($actor,$scope,'quiz-start:'.$attemptKey,$options);
        $this->pending[$actor]=['scope'=>$scope,'reservation'=>$reservation,'navigation'=>self::nav($context)];
        return $reservation;
    }
    public function created(QuizAttempt $attempt):void
    {
        $scope=self::scope($attempt->problemId()->value(),$attempt->revisionId());
        $pending=$this->pending[$attempt->userId()]??null;
        if($this->native->deployment($scope)!==null){$this->recordMode($attempt,$pending!==null||($this->enabled)());}
        if($pending===null){return;}
        if($pending['scope']!==$scope||!is_string($pending['reservation']['reservationId']??null)){throw new DomainException('퀴즈 시작 준비와 실제 게시 판을 확인하세요.',409);}
        $this->native->bindRun($scope+['student'=>$attempt->userId(),'attempt'=>$attempt->id()],$pending['reservation']['reservationId'],['navigation'=>$pending['navigation'],'preparationRevision'=>$pending['reservation']['participation']['preparationRevision']??null]);
    }
    public function begun(int $actor,QuizAttempt $attempt,?array $reservation,?ProblemAccessContext $context):void
    {
        $native=self::scope($attempt->problemId()->value(),$attempt->revisionId())+['student'=>$actor,'attempt'=>$attempt->id()];
        if($reservation!==null&&$this->native->findRun($native)===null){
            // Explicit continue after teacher replacement binds metadata only; the native start/answers stay intact.
            $this->db->beginTransaction();
            try{$current=$this->read('SELECT id,status,user_id,quiz_revision_id FROM quiz_attempt_summaries WHERE id=%d FOR UPDATE',[$attempt->id()]);
                if($current===null||$current['status']!=='in_progress'||(int)$current['user_id']!==$actor||(int)$current['quiz_revision_id']!==$attempt->revisionId()){throw new DomainException('원래 퀴즈 응시가 변경되었습니다. 다시 확인하세요.',409);}
                $this->native->bindRun($native,$reservation['reservationId'],['navigation'=>self::nav($context),'preparationRevision'=>$reservation['participation']['preparationRevision']??null]);$this->db->commit();
            }catch(\Throwable $error){$this->db->rollBack();throw $error;}
        }
        unset($this->pending[$actor]);$this->resume($actor,$attempt,$context);
    }
    public function resume(int $actor,QuizAttempt $attempt,?ProblemAccessContext $context):void
    {
        if($this->nested($actor,$attempt->problemId()->value(),$context)){return;}
        $scope=self::scope($attempt->problemId()->value(),$attempt->revisionId());$native=$scope+['student'=>$actor,'attempt'=>$attempt->id()];
        if($this->native->deployment($scope)===null){return;}
        $run=$this->native->findRun($native);
        if($run===null){if(!($this->enabled)()||$this->mode($attempt)==='legacy'){return;}$policy=$this->participation->policy($actor,$scope)['policy'];if($policy['restrictionExpiresAt']!==null&&Policy::epoch($policy['restrictionExpiresAt'])<=time()){return;}throw new DomainException('퀴즈 상세에서 응시 계속하기를 눌러 이 원본 응시의 참여 규칙을 확인하세요.',409);}
        $this->participation->resume($actor,$native);
    }
    public function finished(int $actor,QuizAttempt $attempt,?ProblemAccessContext $context):void
    {
        $native=self::scope($attempt->problemId()->value(),$attempt->revisionId())+['student'=>$actor,'attempt'=>$attempt->id()];
        if($this->native->findRun($native)===null){return;}
        $this->native->finishRun($native);$this->participation->end($actor,$native,'quiz-submit:'.$attempt->id());
    }
    public function failed(int $actor,?array $reservation):void
    {
        unset($this->pending[$actor]);if(!is_string($reservation['reservationId']??null)){return;}
        $this->participation->command($actor,['operation'=>'prepare.cancel','participationId'=>$reservation['reservationId'],'requestId'=>'quiz-start-failed:'.$reservation['reservationId'],'reason'=>'원래 퀴즈 시작 실패']);
    }
    public function configuration(int $actor,ProblemId $problem,string $view,?ProblemAccessContext $context=null):?array
    {
        if(!($this->enabled)()){return null;}
        $assets=array_map(static fn($value)=>$value instanceof \Closure?$value():$value,$this->assets);
        if($view==='settings'){$this->problems->quizzes()->managed($actor,$problem);return ['scope'=>self::scope($problem->value())]+$assets;}
        if($view==='monitor'){$row=$this->problems->quizzes()->managed($actor,$problem);$published=$row['published'];return $published===null||$this->native->deployment(self::scope($problem->value(),$published->id()))===null?null:['scope'=>self::scope($problem->value(),$published->id())]+$assets;}
        $visible=$this->problems->quizzes()->visible($actor,$problem,$context);$active=$visible['active'];$scope=self::scope($problem->value(),$active?->revisionId()??$visible['revision']->id());
        if($active!==null&&$this->mode($active)==='legacy'){return null;}
        if($this->native->deployment($scope)===null||$this->nested($actor,$problem->value(),$context)){return null;}
        $this->grant($actor,$scope,self::nav($context));$this->navigation[$actor]=self::nav($context);
        $policy=$this->participation->policy($actor,$scope)['policy'];$expired=$policy['restrictionExpiresAt']!==null&&Policy::epoch($policy['restrictionExpiresAt'])<=time();
        return ['scope'=>$scope,'policy'=>$policy,'needsPrepare'=>$active===null||($this->native->findRun($scope+['student'=>$actor,'attempt'=>$active->id()])===null&&!$expired)]+$assets;
    }
    public function source(int $actor,array $context,string $operation,array $payload=[]):array
    {
        $problem=self::positive($context['assignment']??null);$draft=($context['deployment']??null)==='draft';$revision=$draft?null:$this->problems->quizRepository()->revision(self::positive($context['deployment']??null));
        if(!$draft&&($revision===null||$revision->problemId()->value()!==$problem)){throw new DomainException('원본 퀴즈 게시 판을 확인하세요.',403);}
        $teacher=false;$managed=null;try{$managed=$this->problems->quizzes()->managed($actor,new ProblemId($problem));$teacher=true;}catch(DomainException){}
        $student=(int)($context['student']??$actor);$participant=in_array($operation,['prepare','begin','resume','end','request','prepare.cancel','ai.authorize'],true);
        if(in_array($operation,['policy.save','policy.freeze','monitor','release','extend','ack'],true)&&!$teacher){throw new DomainException('퀴즈의 원래 관리 권한을 확인하세요.',403);}
        if($draft){if(!$teacher){throw new DomainException('퀴즈 설정 권한을 확인하세요.',403);}return ['authorized'=>true,'teacher'=>true,'scope'=>self::scope($problem),'revision'=>$managed['draft']?->contentHash()??'new','policyRequired'=>false];}
        $scope=self::scope($problem,$revision->id());$marker=$this->native->deployment($scope);$attempt=null;$run=null;
        if(isset($context['attempt'])){$attempt=$this->problems->quizRepository()->attempt(self::positive($context['attempt']));if($attempt===null||$attempt->problemId()->value()!==$problem||$attempt->revisionId()!==$revision->id()||$attempt->userId()!==$student){throw new DomainException('원본 퀴즈 응시 회차를 확인하세요.',403);}$run=$this->native->findRun($scope+['student'=>$student,'attempt'=>$attempt->id()]);}
        $nav=$run['metadata']['navigation']??$this->grantNavigation($actor,$scope);
        if($participant||!$teacher){if($student!==$actor){throw new DomainException('본인의 퀴즈만 참여할 수 있습니다.',403);}if($this->problems->catalog()->findVisible($actor,new ProblemId($problem),self::context($nav))===null){throw new DomainException('퀴즈의 현재 문제 접근 권한을 확인하세요.',403);}}
        if($attempt===null&&($participant||!$teacher)){$active=$this->problems->quizRepository()->activeAttempt(new ProblemId($problem),$actor);if($active!==null&&$active->revisionId()===$revision->id()){$attempt=$active;$run=$this->native->findRun($scope+['student'=>$actor,'attempt'=>$active->id()]);$nav=$run['metadata']['navigation']??$nav;}}
        $result=['authorized'=>true,'teacher'=>$teacher,'scope'=>$scope,'revision'=>$revision->contentHash(),'policyRequired'=>$marker!==null&&($marker['required']??false),'policyScope'=>self::scope($problem),'title'=>$revision->definition()->title(),'returnUrl'=>'/quizzes/'.$problem.'/attempt'.self::query($nav)];
        if($participant||!$teacher||isset($context['student'])){
            $state=$attempt===null?'not_started':($attempt->status()==='in_progress'?'active':'finished');
            if($operation==='prepare'&&($attempt===null)&&(!$revision->isCurrentPublished()||!$revision->definition()->isEnabled())){throw new DomainException('현재 게시된 퀴즈로 시작하세요.',409);}
            $result['native']=['student'=>$student,'state'=>$state];if($attempt!==null){$result['native']['attempt']=$attempt->id();}
            if($run!==null){$result['native']['reservationId']=$run['reservationId'];$result['preparationRevision']=$run['metadata']['preparationRevision']??null;if($operation==='begin'&&($payload['reservation']['id']??null)!==$run['reservationId']){throw new DomainException('원래 퀴즈 시작 준비가 다릅니다.',409);}}
            else{$last=0;foreach($this->problems->quizRepository()->attemptsForUser(new ProblemId($problem),$student)as$old){$last=max($last,$old->id());}$result['preparationRevision']='after:'.$last;}
            if($operation==='prepare.cancel'&&$state!=='not_started'){throw new DomainException('이미 시작한 퀴즈 응시를 취소할 수 없습니다.',409);}
            if($attempt!==null&&$run===null&&$this->mode($attempt)==='legacy'){$result['policyRequired']=false;}
            if($operation==='prepare'&&!($this->enabled)()&&$run===null){$result['policyRequired']=false;}
        }
        if($operation==='request'){$result['requestAllowed']=$this->request($payload['request']??[],$problem,$attempt,$nav);}
        if($operation==='monitor'){$cursor=$payload['query']['nativeCursor']??'0';if($cursor===''){$cursor='0';}if(!preg_match('/^[0-9]{1,18}$/D',(string)$cursor)){throw new DomainException('명단 위치를 확인하세요.',400);}$rows=$this->db->rows('SELECT s.user_id,s.id AS attempt_id,s.status FROM quiz_attempt_summaries s WHERE s.problem_id=%d AND s.quiz_revision_id=%d AND s.user_id>%d AND NOT EXISTS (SELECT 1 FROM quiz_attempt_summaries newer WHERE newer.problem_id=s.problem_id AND newer.quiz_revision_id=s.quiz_revision_id AND newer.user_id=s.user_id AND newer.id>s.id) ORDER BY s.user_id LIMIT 101',[$problem,$revision->id(),(int)$cursor]);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}$students=[];foreach(array_slice($rows,0,100)as$r){$id=(int)$r['user_id'];$students[$id]=['student'=>$id,'attempt'=>(int)$r['attempt_id'],'nativeState'=>$r['status']==='in_progress'?'active':'finished','name'=>'학생 #'.$id];}foreach($this->users?->findMany(array_keys($students))??[]as$user){if(isset($students[$user->userId()])){$students[$user->userId()]['name']=$user->displayName();}}$result['students']=array_values($students);$result['nextCursor']=count($rows)>100?(string)$rows[99]['user_id']:'';}
        return $result;
    }
    private static function query(array $nav):string{$q=array_filter(['class_id'=>$nav['classId']??null,'contest_id'=>$nav['contestId']??null,'contest_problem_number'=>$nav['contestProblemNumber']??null],static fn($v)=>$v!==null);return $q?'?'.http_build_query($q):'';}
    private function request(array $request,int $problem,?QuizAttempt $attempt,array $nav):bool
    {
        $input=($request['kind']??'')==='action'?($request['body']??[]):($request['query']??[]);
        foreach(['class_id'=>$nav['classId']??0,'contest_id'=>$nav['contestId']??0,'contest_problem_number'=>$nav['contestProblemNumber']??null]as$key=>$expected){if(isset($input[$key])&&(string)$input[$key]!==''&&(string)$input[$key]!== (string)$expected){return false;}if($expected!==null&&$expected>0&&(string)($input[$key]??0)!==(string)$expected){return false;}}
        $id=$request['parameters']['problem_id']??$input['problem_id']??0;if((string)$id!==(string)$problem){return false;}$key=$request['key']??'';
        if(($request['kind']??'')==='route'&&in_array($request['method']??'', ['GET','HEAD'],true)){if(in_array($key,['quizzes.show','quizzes.attempt'],true)){return true;}return $key==='quizzes.result'&&$attempt!==null&&(string)($request['parameters']['attempt_id']??0)===(string)$attempt->id();}
        if(($request['kind']??'')==='action'&&($request['method']??'')==='POST'){return $key==='oj_quiz_start_attempt'||($key==='oj_quiz_submit_attempt'&&$attempt!==null&&(string)($input['attempt_id']??0)===(string)$attempt->id());}
        return false;
    }
}
