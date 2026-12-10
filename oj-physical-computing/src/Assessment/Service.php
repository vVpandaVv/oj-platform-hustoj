<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use InvalidArgumentException;
use OjPhysicalComputing\Application\{Access, Repository, Runner, LiveCompiler};
use OjPhysicalComputing\Domain\{BoardProfile, ProjectSchema, ResultVisibility, SchemaValue};
use OjPhysicalComputing\Support\OperationError;

final class Service
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly Repository $practice, private readonly Runner $runner) {}
    private function version(array $record, array $input): void
    { if (($input['revision']??null)!==$record['revision'])throw new OperationError('conflict',409,'최신 버전으로 다시 불러온 뒤 진행하세요.'); }
    public function owned(int $id, string $kind,bool $detail=true): array
    {
        $this->access->requireTeacher(); $row=$this->store->metadata($id,$kind);
        self::requireOwner($row, $this->access->actorId(), true);
        $this->requireTarget($row, true);
        return $detail?$this->store->get($id,$kind):$row;
    }
    private static function requireOwner(array $row, int $actor, bool $teacher): void
    {
        if ((int) $row[$teacher ? 'teacher_id' : 'owner_id'] !== $actor) {
            throw new OperationError('access_denied',403,$teacher ? '이 평가를 관리할 권한이 없습니다.' : '본인의 제출만 볼 수 있습니다.');
        }
    }
    /** New deployments target one group; records made before groups keep their original class check. */
    private function requireTarget(array $row,bool $manage): void
    {
        if($row['group_id']>0){$manage?$this->access->requireGroupManagement([(int)$row['group_id']]):$this->access->requireGroupParticipation([(int)$row['group_id']]);return;}
        if($row['class_id']>0){$manage?$this->access->requireClassManagement([(int)$row['class_id']]):$this->access->requireClassParticipation([(int)$row['class_id']]);return;}
        if(!$manage)throw new OperationError('access_denied',403,'배포 대상이 없는 평가입니다.');
    }
    public function sheets(int $before=0,int $limit=20,bool $archived=false): array
    { $this->access->requireTeacher();return $this->withReceiptCounts($this->store->list('sheet',['teacher_id'=>$this->access->actorId(),'state'=>$archived?'archived':['draft','validated']],$before,$limit),true); }
    private function requireWorking(array $row): void
    { if ($row['state']==='archived') throw new OperationError('archived',409,'보관한 작업본을 먼저 복원하세요.'); }
    public function archive(int $id,array $input): array
    {
        $row=$this->owned($id,'sheet');$this->version($row,$input);
        if (!is_bool($input['archived']??null)) throw new InvalidArgumentException('보관 여부를 확인하세요.');
        if (($row['state']==='archived')===$input['archived'])return $row;
        return $this->store->update($row,$input['archived']?'archived':(isset($row['data']['validation'])?'validated':'draft'),$row['data']);
    }
    public function receiptContext(int $id): array
    {
        $row=$this->owned($id,'deployment',false);
        $context=array_intersect_key($row,array_flip(['id','board','parent_id','group_id','class_id','title','state','revision','created_at']));
        $sum=$this->store->receiptCounts(false,[$id],$this->access->actorId(),$row['group_id']?[$row['group_id']]:[],$row['class_id']?[$row['class_id']]:[]);
        if (isset($sum[$id]))$context['receiptCount']=(int)$sum[$id]['receipts'];
        return $context;
    }
    private function withReceiptCounts(array $page,bool $bySheet): array
    {
        if (!$page['items']) return $page;
        $managed=[];$names=[];$complete=true;
        foreach (['group'=>'teachingGroups','class'=>'teachingClasses'] as $kind=>$method) {
            $ids=[];$titles=[];$cursor='';$seen=[];
            $wanted=$bySheet?null:array_filter(array_column($page['items'],$kind.'_id'));
            if ($wanted===[]) { $managed[$kind]=[];continue; }
            do {
                if (($bySheet && count($seen)>=10) || isset($seen[$cursor])) { $complete=false;break; }
                $contexts=$this->access->$method($cursor,50);
                if (empty($contexts['available'])) { $complete=false;break; }
                $seen[$cursor]=true;
                foreach ($contexts['items'] as $context) if (($context['lifecycleState']??null)==='active' && ($bySheet||in_array((int)$context['id'],$wanted))) {
                    $ids[]=(int)$context['id'];$titles[(int)$context['id']]=$context['title']??'';
                }
                if (!$bySheet && !array_diff($wanted,$ids))break;
                $cursor=$contexts['nextCursor']??'';
            } while ($cursor!=='');
            $managed[$kind]=$ids;$names[$kind]=$titles;
        }
        $totals=$bySheet&&!$complete?[]:$this->store->receiptCounts($bySheet,array_column($page['items'],'id'),$this->access->actorId(),$managed['group'],$managed['class']);
        if (!$bySheet)$page['items']=array_values(array_filter($page['items'],static fn($r)=>isset($totals[$r['id']])));
        foreach ($page['items'] as &$r) {
            unset($r['score']);
            if (!$bySheet)$r['targetTitle']=$r['group_id']?($names['group'][$r['group_id']]??''):($names['class'][$r['class_id']]??'');
            $sum=$totals[$r['id']]??null;
            if ($sum) $r['receiptSummary']=['count'=>(int)$sum['receipts'],'deployment'=>(int)$sum['first_id']===(int)$sum['last_id']?(int)$sum['first_id']:null];
        }
        return $page;
    }
    public function save(array $input): array
    {
        $this->access->requireTeacher();$actor=$this->access->actorId();$old=null;
        if(isset($input['id'])){$old=$this->owned(SchemaValue::integer($input['id'],1,PHP_INT_MAX,'id'),'sheet');$this->requireWorking($old);$this->version($old,$input);}
        $sheet=Schema::sheet($input['sheet']??[],false);
        if($old&&($old['board']!==($sheet['exercise']['board']??'microbit')))throw new InvalidArgumentException('보드를 바꾸려면 새 평가지를 만드세요.');
        return $old?$this->store->update($old,'draft',$sheet):$this->store->insert('sheet',['owner_id'=>$actor,'teacher_id'=>$actor,'title'=>$sheet['exercise']['title'],'board'=>$sheet['exercise']['board']??'microbit'],$sheet);
    }
    public function validate(int $id,array $input): array
    {
        $row=$this->owned($id,'sheet');$this->requireWorking($row);$this->version($row,$input);$sheet=Schema::sheet($row['data']);$result=null;
        if($sheet['referenceProject']!==null){
            $result=$this->practice->withRunLease($this->access->actorId(),fn()=>$this->runner->run($sheet['referenceProject'],$sheet['exercise']));
            if(($result['passed']??false)!==true)throw new OperationError('validation_failed',422,'기준 코드가 모든 동작 검사를 통과하지 못했습니다. 조건이나 코드를 수정하세요.');
        }
        $this->owned($id,'sheet'); // Membership/capability can change while compiling.
        $sheet['validation']=['contentHash'=>Schema::hash($sheet),'validatedAt'=>gmdate('c'),'referenceChecked'=>$result!==null,'reviewedBy'=>$this->access->actorId()];
        return $this->store->update($row,'validated',$sheet);
    }
    public function distribute(int $id,array $input): array
    {
        $row=$this->owned($id,'sheet');$this->version($row,$input);$sheet=$row['data'];$validation=$sheet['validation']??[];unset($sheet['validation']);
        if($row['state']!=='validated'||!hash_equals(Schema::hash($sheet),$validation['contentHash']??''))throw new OperationError('validation_required',409,'변경된 평가지를 먼저 검증하세요.');
        if(($input['confirmed']??null)!==true)throw new InvalidArgumentException('평가 대상과 배점을 확인한 뒤 배포하세요.');
        if(array_key_exists('classId',$input)||!array_key_exists('groupId',$input))throw new OperationError('group_required',422,'평가는 그룹에만 배포할 수 있습니다. 배포할 그룹을 선택하세요.',null,null,'groupId');
        $group=SchemaValue::integer($input['groupId'],1,PHP_INT_MAX,'groupId');$this->access->requireGroupManagement([$group]);
        $key=$input['confirmationKey']??null;
        if($key!==null && (!is_string($key)||!preg_match('/\A[0-9a-f]{32}\z/D',$key)))throw new InvalidArgumentException('배포 확인 정보를 다시 받으세요.');
        return $this->store->transaction(function()use($row,$sheet,$group,$key):array{
            $this->store->lock($row);
            $meta=[];
            if($key!==null){
                $meta['token']=hash('sha256',$group.':'.$row['revision'].':'.$key);
                $existing=$this->store->deployedRevision($row['id'],$row['owner_id'],$meta['token']);
                if($existing!==null)return $existing;
            }
            $deployment=$this->store->insert('deployment',$meta+['owner_id'=>$row['owner_id'],'teacher_id'=>$row['teacher_id'],'parent_id'=>$row['id'],'class_id'=>0,'group_id'=>$group,'title'=>$row['title'],'board'=>$row['board'],'state'=>'open'],['sheet'=>$sheet,'sheetRevision'=>$row['revision']]+(Participation::gateway()?['participationRequired'=>true]:[]));
            Participation::pin($deployment,$this->access->actorId());return $deployment;
        });
    }
    public function deployments(bool $teacher,int $before=0,int $limit=20,?int $sheet=null): array
    {
        if($teacher){$this->access->requireTeacher();$filters=['teacher_id'=>$this->access->actorId()];}
        else{$this->access->requireLearner();$filters=['scope'=>['group_id'=>$this->access->learnerGroupIds()??[],'class_id'=>$this->access->learnerClassIds()??[]]];}
        if ($teacher && $sheet!==null) { $this->owned($sheet,'sheet',false);$filters['parent_id']=$sheet; }
        $page=$this->store->list('deployment',$filters,$before,$limit);
        return $teacher?$this->withReceiptCounts($page,false):$page;
    }
    private function context(int $id,bool $open=true,bool $detail=true): array
    {
        $this->access->requireLearner();$row=$this->store->metadata($id,'deployment');$this->requireTarget($row,false);
        if($row['state']==='archived')throw new OperationError('assessment_archived',404,'보관한 평가는 학생에게 표시되지 않습니다.');
        if($open&&$row['state']!=='open')throw new OperationError('assessment_closed',409,'제출이 마감된 평가입니다.');return $detail?$this->store->get($id,'deployment'):$row;
    }
    /** Internal source adapter: full data after the same live learner gate; never an HTTP response. */
    public function learnerSource(int $id): array { return $this->context($id,false); }
    public static function contentRevision(array $row): int
    {
        $offset=$row['data']['_lifecycleRevisionOffset']??0;
        if(!is_int($offset)||$offset<0||$offset>=$row['revision'])throw new OperationError('assessment_metadata',409,'평가의 원본 판을 확인할 수 없습니다.');
        return $row['revision']-$offset;
    }
    /** Archive visibility only. The original open/closed state and content basis survive restoration. */
    public function archiveDeployment(int $id,array $input): array
    {
        $row=$this->owned($id,'deployment');$this->version($row,$input);
        if(!is_bool($input['archived']??null))throw new InvalidArgumentException('보관 여부를 확인하세요.');
        $archive=$input['archived'];
        if(($row['state']==='archived')===$archive)return $this->deployment($id,true);
        $revision=self::contentRevision($row);$data=$row['data'];
        if($archive){
            if(!in_array($row['state'],['open','closed'],true))throw new OperationError('assessment_state',409,'배포 상태를 확인하세요.');
            $data['_archivePreviousState']=$row['state'];$state='archived';
        }else{
            $state=$data['_archivePreviousState']??null;
            if(!in_array($state,['open','closed'],true))throw new OperationError('assessment_state',409,'원래 배포 상태를 확인할 수 없습니다.');
            unset($data['_archivePreviousState']);
        }
        $data['_lifecycleRevisionOffset']=$row['revision']-$revision+1;
        $this->store->update($row,$state,$data,$row['score']);
        return $this->deployment($id,true);
    }
    public function startParticipation(int $id,array $options=[]): array
    {$row=$this->context($id);return Participation::start($row,$this->access->actorId(),$options);}
    public function deployment(int $id,bool $teacher=false): array
    { $row=$teacher?$this->owned($id,'deployment'):$this->context($id,false);$row['participationRequired']=Participation::required($row);if(!$teacher&&$row['participationRequired'])$row['participationStarted']=($this->store->participation($id,$this->access->actorId())['state']??'')==='active';$row['participationScope']=Participation::scope($row);$row['data']=['sheet'=>Schema::publicSheet($row['data']['sheet']),'sheetRevision'=>$row['data']['sheetRevision']];unset($row['source_hash'],$row['token']);return $row; }
    public function close(int $id,array $input): array
    { $row=$this->owned($id,'deployment');$this->version($row,$input);if($row['state']==='archived')throw new OperationError('assessment_archived',409,'보관을 해제한 뒤 제출을 마감하세요.');return $this->store->update($row,'closed',$row['data']); }
    public function compile(int $id,array $input): array
    {
        $row=$this->context($id);Participation::requireStarted($row,$this->access->actorId());$project=ProjectSchema::normalize($input['project']??[]);BoardProfile::assertProject($project,$row['board']);
        if(!$this->runner instanceof LiveCompiler)throw new OperationError('version_mismatch',502,'실행기를 업데이트해 주세요.');
        return $this->practice->withRunLease($this->access->actorId(),function()use($id,$project){$result=$this->runner->compile($project);$this->context($id);return $result;});
    }
    public function submit(int $id,array $input): array
    {
        $row=$this->context($id);$actor=$this->access->actorId();$project=ProjectSchema::normalize($input['project']??[]);BoardProfile::assertProject($project,$row['board']);
        $explanation=SchemaValue::string($input['explanation']??null,12000,'submission.explanation');
        $token=SchemaValue::string($input['submissionKey']??null,64,'submission.key');if(!preg_match('/\A[a-zA-Z0-9-]{16,64}\z/D',$token))throw new InvalidArgumentException('제출 식별자를 확인하세요.');
        $hash=Schema::hash([$project,$explanation]);
        return $this->practice->withRunLease($actor,function()use($id,$row,$actor,$project,$explanation,$token,$hash){
            $old=$this->store->findSubmission($id,$actor,$token);
            if($old){Participation::finish($row,$actor);if(!hash_equals($hash,$old['data']['submissionHash']))throw new OperationError('conflict',409,'같은 제출 번호로 내용이 다른 코드를 전송했습니다. 새 제출로 다시 시도하세요.');return $this->studentSubmission($old);}
            Participation::requireStarted($row,$actor);
            $result=$this->runner->run($project,$row['data']['sheet']['exercise']);
            $result['_visibility']=array_column($row['data']['sheet']['exercise']['scenarios'],'visible','id');
            $saved=$this->store->transaction(function()use($id,$row,$actor,$project,$explanation,$token,$hash,$result){
                $current=$this->context($id);$this->store->lock($current); // Cannot accept after a concurrent close.
                $saved=$this->store->insert('submission',['owner_id'=>$actor,'teacher_id'=>$row['teacher_id'],'parent_id'=>$id,'class_id'=>$row['class_id'],'group_id'=>$row['group_id'],'title'=>$row['title'],'board'=>$row['board'],'state'=>'submitted','token'=>$token],['project'=>$project,'explanation'=>$explanation,'objective'=>$result,'submissionHash'=>$hash,'review'=>null]);
                Participation::finishNative($this->store,$row,$actor);return $saved;
            });
            Participation::finish($row,$actor);return $this->studentSubmission($saved);
        });
    }
    private function studentSubmission(array $row): array
    {
        $runtime=\OjPhysicalComputing\Core\Plugin::runtime();
        if(!$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1)throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 연결을 지원하는 플랫폼이 필요합니다.');
        if ($runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1) {
            try {$publication=$runtime->assessmentWorkflow()->publishedResult($this->access->actorId(),
                ['source'=>'oj-physical-computing','evaluation'=>(string)$row['parent_id'],'assignment'=>(string)$row['parent_id'],'student'=>$this->access->actorId()]);}
            catch (\Throwable) {throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 연결을 확인하지 못했습니다. 이전 점수로 대체하지 않았습니다.');}
            if(!is_bool($publication['publicationManaged']??null))throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 관리 상태를 확인하세요.');
            $publication['context']=['source'=>'oj-physical-computing','evaluation'=>(string)$row['parent_id'],'assignment'=>(string)$row['parent_id'],'student'=>$this->access->actorId()];
            if($runtime->assessmentWorkflow() instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1)$publication['clientAssets']=$runtime->assessmentWorkflow()->assets();
            if (($publication['publicationManaged']??false)===true) {
                $row['score']=null;$row['state']='submitted';
                $row['data']=['project'=>$row['data']['project'],'explanation'=>$row['data']['explanation'],'commonPublication'=>$publication];
                unset($row['source_hash'],$row['token']);return $row;
            }
        }
        $data=['project'=>$row['data']['project'],'explanation'=>$row['data']['explanation']];
        $field=self::visibleReviewField($row['state'],false);
        if($field!==null){$data['review']=self::publishedView($row['data'],$field);$data['note']=self::publishedNote($row['data']);$row['state']='released';$data['objective']=array_intersect_key($row['data']['objective'],array_flip(['status','passed','score','runtimeVersion','boardRuntime','projectHash']));}
        else{$row['score']=null;$row['state']='submitted';} $row['data']=$data;unset($row['source_hash'],$row['token']);return $row;
    }
    /** D-017: the release choices decide what a learner reads. Results released before rc.27 keep their criteria and approved feedback. */
    private static function publishedView(array $data,string $field): ?array
    {
        $review=Schema::reviewView($data[$field],true);
        if(!is_array($review))return $review;
        if(($data['releaseFeedback']??true)===false){foreach(array_keys(Schema::FEEDBACK_FIELDS) as $key)unset($review[$key]);unset($review['feedbackApprovedAt']);$review['feedbackApproved']=false;}
        if(($data['releaseScope']??'criteria')==='total')$review['criteria']=[];
        $review['scope']=$data['releaseScope']??'criteria';
        return $review;
    }
    /** 특기사항 reaches a learner only when the teacher chose "특기사항도 공개" for the release that is visible now. */
    private static function publishedNote(array $data): ?string
    { return ($data['releaseIncludesNotes']??false)===true&&is_string($data['publishedNote']??null)&&$data['publishedNote']!==''?$data['publishedNote']:null; }
    public function submissions(int $deployment,bool $teacher,int $before=0,int $limit=20): array
    {
        $teacher?$this->owned($deployment,'deployment',false):$this->context($deployment,false,false);$filters=['parent_id'=>$deployment];if(!$teacher)$filters['owner_id']=$this->access->actorId();
        $page=$this->store->list('submission',$filters,$before,$limit);
        $publication=$teacher?null:($this->commonPublications([$deployment],$this->access->actorId())[$deployment]??null);
        foreach($page['items'] as &$r){
            if(($publication['publicationManaged']??false)===true){
                $r['score']=$publication['publication']['score']['total']??null;
                $r['state']=$publication['published']?'released':'submitted';
                $r['commonPublication']=$publication;continue;
            }
            if($r['state']==='reconfirmed'){$r['state']=$teacher?'confirmed':'released';if($teacher)$r['score']=null;}
            elseif(!$teacher&&$r['state']!=='released'){$r['score']=null;$r['state']='submitted';}
        }
        return $page;
    }
    /** The entire bounded page is authorized by the source once, not once per submission. */
    private function commonPublications(array $deployments,int $actor): array
    {
        $runtime=\OjPhysicalComputing\Core\Plugin::runtime();
        if(!$deployments)return [];if(!$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1)throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 연결을 지원하는 플랫폼이 필요합니다.');
        $out=[];
        foreach(array_chunk(array_values(array_unique($deployments)),100) as $ids){
            $contexts=array_map(static fn($id)=>['source'=>'oj-physical-computing','evaluation'=>(string)$id,'assignment'=>(string)$id,'student'=>$actor],$ids);
            try{$rows=$runtime->assessmentWorkflow()->publishedResults($actor,$contexts);}
            catch(\Throwable){throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 연결을 확인하지 못했습니다.');}
            if(count($rows)!==count($contexts))throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 범위가 다릅니다.');foreach($rows as $i=>$row){if(($row['context']??null)!==$contexts[$i]||!is_bool($row['publicationManaged']??null))throw new \OjPhysicalComputing\Support\OperationError('publication_unavailable',503,'공개 결과 범위를 확인하세요.');$out[(int)$row['context']['assignment']]=$row;}
        }
        return $out;
    }
    public function submission(int $id,bool $teacher): array
    {
        if($teacher)return $this->teacherView($this->owned($id,'submission'));
        $this->access->requireLearner();$row=$this->store->metadata($id,'submission');self::requireOwner($row,$this->access->actorId(),false);$this->context($row['parent_id'],false,false);return $this->studentSubmission($this->store->get($id,'submission'));
    }
    private static function visibleReviewField(string $state, bool $teacher): ?string
    {
        return match ($state) {
            'released' => 'review',
            'confirmed' => $teacher ? 'review' : null,
            'reconfirmed' => $teacher ? 'review' : 'publishedReview',
            default => null,
        };
    }
    private function requireWorkspaceAuthority(int $actor, bool $teacher, array $targets): void
    {
        // Participation on an array means "any eligible target"; each distinct target must pass.
        foreach ($targets as $target) { $this->requireTarget($target, $teacher); }
        $teacher ? $this->access->requireTeacher() : $this->access->requireLearner();
        if ($this->access->actorId() !== $actor) { throw new OperationError('access_denied',403,'평가 조회 사용자가 변경되었습니다.'); }
    }
    /** @param list<array{int,int,int}> $keys Authorized deployment, student and page group in display order. */
    public function workspaceGrades(array $keys, bool $teacher, int $actor, callable $recheckRosters): array
    {
        $latest = $this->store->workspaceLatest($keys, $teacher);
        $grades = $visible = $revisions = $targets = [];
        foreach ($keys as $i => [$deployment, $student, $group]) {
            // The displayed group remains a required target even when there is no submission.
            $targets[$group . ':0'] = ['group_id' => $group, 'class_id' => 0];
            if (!$teacher && $student !== $actor) { throw new OperationError('access_denied',403,'본인의 제출만 볼 수 있습니다.'); }
            $row = $latest[$deployment][$student] ?? null;
            if (!$row) { $grades[$i] = ['state' => 'not_submitted']; continue; }
            self::requireOwner($row, $actor, $teacher);
            if ($teacher) {
                $group = (int) $row['group_id'];
                $class = (int) $row['class_id'];
            } else {
                if ($row['deployment_id'] === null) { throw new OperationError('not_found',404,'평가 자료가 없거나 접근할 수 없습니다.'); }
                $group = (int) $row['deployment_group'];
                $class = (int) $row['deployment_class'];
            }
            if ($group > 0) { $class = 0; } // Group takes precedence over a legacy class, as in requireTarget().
            $targets[$group . ':' . $class] = ['group_id' => $group, 'class_id' => $class];
            $field = self::visibleReviewField($row['state'], $teacher);
            $grades[$i] = ['state' => $field === null ? 'submitted' : ($teacher && $row['state'] !== 'released' ? 'confirmed' : 'published')];
            if ($field !== null) {
                $revisions[$field][$row['id']] = $row['revision'];
                $visible[$i] = $row['id'];
            }
        }
        $this->requireWorkspaceAuthority($actor, $teacher, $targets);
        $reviews = [];
        foreach ($revisions as $field => $ids) { $reviews += $this->store->workspaceReviews($ids, $field === 'publishedReview', $teacher); }
        foreach ($visible as $i => $id) {
            $review = $reviews[$id] ?? null;
            if (!is_numeric($review['totalScore'] ?? null)) { continue; }
            $criteria = $review['criteria'];
            $grades[$i]['score'] = (float) $review['totalScore'];
            $meta=$latest[$keys[$i][0]][$keys[$i][1]];
            $grades[$i]['submission_version']=(string)$meta['id'].':'.$meta['revision'];
            if (is_string($meta['source_hash']??null) && preg_match('/^[a-f0-9]{64}$/D',$meta['source_hash'])) $grades[$i]['source_hash']=$meta['source_hash'];
            if (!empty($meta['created_at'])) $grades[$i]['occurred_at']=$meta['created_at'];
            if ($teacher && is_string($review['_approvedFeedback']??null)) $grades[$i]['approved_feedback']=$review['_approvedFeedback'];
            if ($teacher && is_string($review['_approvedNote']??null)) $grades[$i]['approved_note']=$review['_approvedNote'];
            $grades[$i]['max_score'] = array_sum(array_column($criteria, 'maxScore'));
            if (!$teacher && ($review['_scopeTotal'] ?? false) === true) { continue; }
            foreach ($criteria as $c) {
                $grades[$i]['rubric'][] = ['label' => $c['label'], 'score' => $c['score'], 'max_score' => $c['maxScore']];
            }
        }
        $recheckRosters();
        $this->requireWorkspaceAuthority($actor, $teacher, $targets);
        if(!$teacher){
            $publications=$this->commonPublications(array_column($keys,0),$actor);
            foreach($keys as $i=>[$deployment]){
                $p=$publications[$deployment]??null;if(($p['publicationManaged']??false)!==true)continue;
                unset($grades[$i]['score'],$grades[$i]['max_score'],$grades[$i]['rubric'],$grades[$i]['approved_feedback'],$grades[$i]['approved_note']);
                $grades[$i]['state']=$p['published']?'published':(($grades[$i]['state']??'')==='published'?'submitted':$grades[$i]['state']);
                $s=$p['publication']??[];
                if(isset($s['score'])){$grades[$i]['score']=$s['score']['total'];$grades[$i]['max_score']=$s['score']['maximum'];}
                foreach($s['rubric']??[] as $c)$grades[$i]['rubric'][]=['label'=>$c['title'],'score'=>$c['score'],'max_score'=>$c['maximum']];
                foreach(['feedback','note'] as $kind)if(isset($s[$kind]['body']))$grades[$i]['approved_'.$kind]=$s[$kind]['body'];
            }
        }
        return $grades;
    }
    private function teacherView(array $row): array
    {
        $data=$row['data'];$objective=$data['objective'];
        if($row['state']==='reconfirmed'){$row['state']='confirmed';$row['score']=(float)$data['review']['totalScore'];}
        $row['data']=array_intersect_key($data,array_flip(['project','explanation','review','releasedAt','publishedReview']));
        foreach(['review','publishedReview'] as $key)if(isset($row['data'][$key]))$row['data'][$key]=Schema::reviewView($row['data'][$key],false);
        $row['data']['objective']=array_intersect_key($objective,array_flip(['status','passed','score']))+['scenarios'=>DeploymentReport::publicChecks($objective)];
        unset($row['token'],$row['source_hash']);return $row;
    }
    /**
     * 점수 승인. approveFeedback omitted or true keeps the single "평가 확정" (score and feedback approved together);
     * false approves the score only and keeps an earlier feedback approval only while the bundle is unchanged.
     */
    public function review(int $id,array $input): array
    {
        $row=$this->owned($id,'submission');$this->version($row,$input);$deployment=$this->owned($row['parent_id'],'deployment');
        $old=is_array($row['data']['review']??null)?$row['data']['review']:null;
        $approve=$input['approveFeedback']??true;if(!is_bool($approve))throw new InvalidArgumentException('피드백 승인 여부를 확인하세요.');
        $review=Schema::review($input,$deployment['data']['sheet'],$row['data']['objective'],$old);
        if($approve&&$review['feedback']==='')throw new OperationError('feedback_required',422,'피드백을 작성한 뒤 승인하세요.');
        $review+=['reviewerId'=>$this->access->actorId(),'confirmedAt'=>gmdate('c')]+$this->feedbackApproval($old,$review,$approve);
        $data=$row['data'];
        if($row['state']==='released')$data['publishedReview']=$data['review'];
        $data['review']=$review;$data['reviewVersion']=$row['revision']+1;
        // While regrading, the indexed score remains the last public score for student lists.
        $published=isset($data['publishedReview']);
        return $this->teacherView($this->store->update($row,$published?'reconfirmed':'confirmed',$data,$published?$row['score']:$review['totalScore']));
    }
    private function feedbackApproval(?array $old,array $fields,bool $approve): array
    {
        if($approve)return ['feedbackApproved'=>true,'feedbackApprovedAt'=>gmdate('c'),'feedbackApprovedBy'=>$this->access->actorId()];
        if(Schema::sameFeedback($old,$fields)&&Schema::feedbackApproved($old))return ['feedbackApproved'=>true]+array_intersect_key($old,array_flip(['feedbackApprovedAt','feedbackApprovedBy']));
        return ['feedbackApproved'=>false];
    }
    /** 피드백 저장/승인 for a score-approved submission. Editing the bundle without approving clears the approval. */
    public function feedback(int $id,array $input): array
    {
        $row=$this->owned($id,'submission');$this->version($row,$input);
        $old=$row['data']['review']??null;
        if(!in_array($row['state'],['confirmed','reconfirmed','released'],true)||!is_array($old))throw new OperationError('score_required',409,'점수를 먼저 승인하세요.');
        $approve=$input['approve']??false;if(!is_bool($approve))throw new InvalidArgumentException('피드백 승인 여부를 확인하세요.');
        $fields=Schema::feedbackFields($input,$old);
        if($approve&&$fields['feedback']==='')throw new OperationError('feedback_required',422,'피드백을 작성한 뒤 승인하세요.');
        $same=Schema::sameFeedback($old,$fields);
        if($same&&(!$approve||Schema::feedbackApproved($old)))return $this->teacherView($row);
        $review=array_replace(array_diff_key($old,array_flip(['feedbackApproved','feedbackApprovedAt','feedbackApprovedBy'])),$fields,$this->feedbackApproval($old,$fields,$approve));
        $data=$row['data'];
        // A released result keeps its public copy until the teacher publishes again.
        if($row['state']==='released')$data['publishedReview']=$old;
        $data['review']=$review;$data['reviewVersion']=$row['revision']+1;
        return $this->teacherView($this->store->update($row,$row['state']==='released'?'reconfirmed':$row['state'],$data,$row['score']));
    }
    /** D-016: one roster page with the latest submission's review for tables, bulk approval and per-student report sheets. */
    public function results(int $id,callable $loadRoster,?callable $notes=null): array
    {
        $deployment=$this->owned($id,'deployment');$page=$loadRoster($deployment,40);
        $latest=$this->store->resultsForRoster($deployment,array_column($page['items'],'userId'));
        // D-017: 특기사항 list state per learner (one query) for the 보고서 badges and printed sheets.
        $noteRows=$notes&&$latest?$notes($deployment,$latest):[];
        $items=[];
        foreach($page['items'] as $learner){
            $r=$latest[$learner['userId']]??null;
            $p=$r===null?[]:(json_decode((string)($r['publication']??'null'),true,8,JSON_THROW_ON_ERROR)?:[]);
            $items[]=['userId'=>$learner['userId'],'displayName'=>$learner['displayName'],'submission'=>$r===null?null:['id'=>(int)$r['id'],'revision'=>(int)$r['revision'],'state'=>$r['state'],
                'createdAt'=>$r['created_at'],'updatedAt'=>$r['updated_at'],'objectiveScore'=>is_numeric($r['objective_score'])?(float)$r['objective_score']:null,
                'review'=>Schema::reviewView($r['review']===null?null:json_decode($r['review'],true,64,JSON_THROW_ON_ERROR),false),
                'publication'=>['scope'=>is_string($p['scope']??null)?$p['scope']:'criteria','feedback'=>!in_array($p['feedback']??true,[false,0],true),
                    'notes'=>in_array($p['notes']??false,[true,1],true),'note'=>is_string($p['note']??null)?$p['note']:null,'previous'=>in_array($p['published']??0,[true,1],true)],
                'note'=>$noteRows[$learner['userId']]??['state'=>'empty','text'=>'']]];
        }
        $this->owned($id,'deployment',false); // Group management can change while the page is read.
        $sheet=$deployment['data']['sheet'];
        return ['items'=>$items,'nextCursor'=>$page['nextCursor'],'contextRevision'=>$page['contextRevision'],'rosterRevision'=>$page['rosterRevision'],
            'title'=>$deployment['title'],'target'=>$page['groupTitle']??$page['classTitle']??'','board'=>$deployment['board'],
            'criteria'=>array_map(static fn($r)=>['id'=>$r['id'],'label'=>$r['label'],'maxScore'=>$r['maxScore'],'type'=>$r['type']],$sheet['rubric'])];
    }
    /**
     * 결과 공개. D-017 options: scope total|criteria (default criteria), feedback (default true: approved feedback only) and
     * includeNotes (default false: 특기사항 stays private). An already released result is published again only when what the
     * learner would read changes, for example a newly approved 특기사항.
     */
    public function release(int $id,array $input,?callable $note=null): array
    {
        $row=$this->owned($id,'submission');$this->version($row,$input);
        if(!in_array($row['state'],['confirmed','reconfirmed','released'],true)||($input['confirmed']??null)!==true)throw new OperationError('review_required',409,'점수와 피드백을 확정한 뒤 공개하세요.');
        $scope=SchemaValue::oneOf($input['scope']??'criteria',['total','criteria'],'release.scope');
        $feedback=$input['feedback']??true;$include=$input['includeNotes']??false;
        if(!is_bool($feedback)||!is_bool($include))throw new InvalidArgumentException('공개 범위를 확인하세요.');
        $text=$include&&$note?$note($row):null;
        $publication=['releaseScope'=>$scope,'releaseFeedback'=>$feedback,'releaseIncludesNotes'=>$include,'publishedNote'=>$text];
        $data=$row['data'];
        if($row['state']==='released'){
            $current=['releaseScope'=>$data['releaseScope']??'criteria','releaseFeedback'=>$data['releaseFeedback']??true,'releaseIncludesNotes'=>$data['releaseIncludesNotes']??false,'publishedNote'=>$data['publishedNote']??null];
            if($current===$publication)return $this->teacherView($row);
        }
        $data=array_replace($data,$publication);$data['releasedAt']=gmdate('c');unset($data['publishedReview']);
        return $this->teacherView($this->store->update($row,'released',$data,$data['review']['totalScore']));
    }
    /** D-017 배포 표: current target count and learners with a submission, paged through the authorized roster. */
    public function summary(int $id,callable $rosterPage): array
    {
        $row=$this->owned($id,'deployment');$cursor='';$context=$roster=null;$students=$submitted=0;$seen=[];
        do{
            $page=$rosterPage($row,$cursor,$context,$roster);$context=$page['contextRevision']??null;$roster=$page['rosterRevision']??null;
            $users=array_column($page['items'],'userId');$students+=count($users);
            if($users)$submitted+=count($this->store->latestForRoster($id,$users,$row));
            $cursor=$page['nextCursor']??null;
            if($cursor!==null&&$cursor!==''&&isset($seen[$cursor]))throw new OperationError('conflict',409,'명단의 다음 페이지를 확인할 수 없습니다.');
            $seen[(string)$cursor]=true;
        }while($cursor!==null&&$cursor!=='');
        return ['id'=>$id,'students'=>$students,'submitted'=>$submitted,'sheetRevision'=>(int)$row['data']['sheetRevision']];
    }
}
