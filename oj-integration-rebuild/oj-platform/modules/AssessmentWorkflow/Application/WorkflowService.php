<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application;

use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\WorkflowRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\CommandLeaseRepository;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading;
use DomainException;

/** Official drafts/approvals. Original submissions and automatic measurements remain source-owned. */
final class WorkflowService
{
    public const ACTIONS = ['rubric.save','task.review','task.confirm','grade.save','grade.ai','grade.confirm',
        'output.generate','output.save','output.approve','publication.save','bulk'];
    private ?\Closure $ai;
    private ?\Closure $aiRouting;
    private \Closure $clock;

    public function __construct(private readonly WorkflowRepository $repository, private readonly SourceRegistry $sources,
        mixed $aiGenerator = null, ?callable $clock = null)
    {
        $callable = is_object($aiGenerator) && method_exists($aiGenerator,'generate') ? [$aiGenerator,'generate'] : $aiGenerator;
        $this->ai = $callable === null ? null : \Closure::fromCallable($callable);
        $this->aiRouting = is_object($aiGenerator)&&method_exists($aiGenerator,'routing') ? \Closure::fromCallable([$aiGenerator,'routing']) : null;
        $this->clock = $clock === null ? static fn():string => gmdate('c') : \Closure::fromCallable($clock);
    }

    public static function context(array $input): array
    {
        $out=[];
        foreach (['source','evaluation','assignment'] as $key) {
            $value=$input[$key]??null;
            if ((!is_string($value)&&!is_int($value)) || trim((string)$value)==='' || strlen((string)$value)>160 || str_contains((string)$value,"\0")) {
                throw new DomainException('평가·과제 원본 식별자를 확인하세요.');
            }
            $out[$key]=(string)$value;
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,99}$/D',$out['source'])) { throw new DomainException('평가 원본 식별자를 확인하세요.'); }
        $student=filter_var($input['student']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($student===false) { throw new DomainException('평가 대상 학생을 확인하세요.'); }
        $out['student']=$student;
        return $out;
    }

    public static function key(array $context): string { return RubricGrading::hash(self::context($context)); }

    public function read(int $actor,array $input): array
    {
        $context=self::context(is_array($input['context']??null)?$input['context']:$input);
        $cursor=$input['rosterCursor']??($input['context']['rosterCursor']??'');
        if (!is_string($cursor) || strlen($cursor)>256) { throw new DomainException('학생 명단 커서를 확인하세요.'); }
        $rosterRevision=$input['rosterRevision']??($input['context']['rosterRevision']??null);
        if ($rosterRevision!==null && (!is_string($rosterRevision) || strlen($rosterRevision)>160 || str_contains($rosterRevision,"\0"))) { throw new DomainException('학생 명단 판을 확인하세요.'); }
        $source=$this->source($actor,$context+['rosterCursor'=>$cursor,'rosterRevision'=>$rosterRevision],'read');
        $stored=$this->repository->load(self::key($context));
        $state=$this->native($stored??$this->empty($context),$source);
        if (!$source['teacher']) {
            // Permission was rechecked above. No private draft/proposal/source evidence leaves this branch.
            $view=['context'=>$context,'recordExists'=>$stored!==null,'publicationManaged'=>($state['publicationManaged']??false)===true,
                'publication'=>$state['publication']??null,'published'=>!empty($state['publication'])];
            if($actor===$context['student']&&array_key_exists('learnerSummaryMetrics',$source)) { $view['summaryMetrics']=$source['learnerSummaryMetrics']; }
            return $view;
        }
        return $this->view($state,$source);
    }

    public function execute(int $actor,array $command): array
    {
        $action=$command['action']??'';
        if (!in_array($action,self::ACTIONS,true)) { throw new DomainException('지원하지 않는 평가 작업입니다.'); }
        if ($action==='bulk') { return $this->bulk($actor,$command); }
        $context=self::context(is_array($command['context']??null)?$command['context']:$command);
        $payload=$command['payload']??[];
        if (!is_array($payload)) { throw new DomainException('평가 작업의 입력 형식을 확인하세요.'); }
        $authorizationContext=$context+$this->authorizationHints($action,$payload);
        if(($action==='output.approve'&&($payload['kind']??null)==='report')||($action==='publication.save'&&is_array($payload['fields']??null)&&in_array('report',$payload['fields'],true))){
            $stored=$this->repository->load(self::key($context));
            $document=$stored['outputs']['report'][$action==='output.approve'?'draft':'approved']??null;
            if(($document['includeSubmission']??false)===true){$authorizationContext['includeSubmission']=true;}
        }
        $source=$this->source($actor,$authorizationContext,$action);
        $source['requestAiConsent']=$payload['aiConsent']??null;
        if(($source['metadata']['canGrade']??true)!==true&&(str_starts_with($action,'grade.')||str_starts_with($action,'task.')||$action==='rubric.save')){throw new DomainException('채점과 평가 기준을 수정할 권한이 없습니다.',403);}
        if (str_starts_with($action,'output.')&&!in_array($this->outputKind($payload),$this->allowedOutputs($source),true)) {
            throw new DomainException('해당 평가 문서를 처리할 권한이 없습니다.',403);
        }
        if ($action==='publication.save'&&($source['metadata']['canPublish']??true)!==true) {
            throw new DomainException('평가 결과를 공개하거나 철회할 권한이 없습니다.',403);
        }
        $expected=filter_var($command['expectedRevision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($expected===false) { throw new DomainException('저장할 평가 판을 확인하세요.'); }
        foreach (['sourceRevision','rubricRevision'] as $field) {
            if (!is_string($command[$field]??null) || !hash_equals($source[$field],$command[$field])) {
                throw new DomainException('과제·제출·루브릭 판이 바뀌었습니다. 원문과 초안을 보존하고 다시 검토하세요.',409);
            }
        }
        $commandId=RubricGrading::text($command['commandId']??null,160,'요청 식별자',true);
        if (!preg_match('/^[A-Za-z0-9_.:-]{8,160}$/D',$commandId)) { throw new DomainException('요청 식별자의 형식을 확인하세요.'); }
        $requestHash=RubricGrading::hash($command);
        $key=self::key($context);
        $cached=$this->repository->replay($key,$actor,$commandId,$requestHash);
        if ($cached!==null) { return $this->view($cached,$source); }
        $state=$this->native($this->repository->load($key)??$this->empty($context),$source);
        if ($state['revision']!==$expected) { throw new DomainException('다른 저장 내용이 있습니다. 작성 중인 값을 보존하고 최신 판을 확인하세요.',409); }
        $next=$state;
        $now=($this->clock)();
        $reason=RubricGrading::text($payload['reason']??'',2000,'수정 사유');
        $basis=$this->basis($source);
        if (str_starts_with($action,'grade.') && $context['student']<1) { throw new DomainException('학생을 선택한 뒤 채점하세요.'); }
        if (in_array($action,['rubric.save','grade.confirm'],true) && ($source['gradingMode']??'workflow')==='native') {
            throw new DomainException('이 도구의 원본 채점 화면에서 점수를 저장·확정하세요. 공통 문서 작업은 같은 확정 결과를 사용합니다.',409);
        }
        $leased=in_array($action,['task.review','grade.ai','output.generate'],true);
        $aiInvoked=false;
        if ($leased) {
            if (!$this->repository instanceof CommandLeaseRepository) { throw new \RuntimeException('AI 요청 예약 저장소를 연결해야 합니다.'); }
            $completed=$this->repository->acquire($key,$actor,$commandId,$requestHash);
            if ($completed!==null) { return $this->view($completed,$source); }
        }
        try {
        switch ($action) {
            case 'rubric.save':
                if ($context['student']!==0) { throw new DomainException('평가 공통 기준 화면에서 루브릭을 저장하세요.'); }
                if (($source['rubricLocked']??false)===true) { throw new DomainException('이미 배포한 루브릭 판은 고정됩니다. 원설계의 새 판에서 기준을 수정하세요.',409); }
                $definition=RubricGrading::definition($payload['rubric']??[]);
                foreach ($source['protectedCriteria']??[] as $protected) {
                    $expectedCriterion=RubricGrading::definition(['criteria'=>[$protected]])['criteria'][0];
                    $actualCriterion=array_column($definition['criteria'],null,'id')[$expectedCriterion['id']]??null;
                    if ($actualCriterion!==$expectedCriterion) { throw new DomainException('원본 측정 공식과 배포된 수치 루브릭 항목을 유지하세요. 새 학습 기준은 별도 항목으로 추가할 수 있습니다.'); }
                }
                $next['definition']=['rubric'=>$definition,'revision'=>'aw:'.RubricGrading::hash($definition),'actor'=>$actor,'at'=>$now];
                break;
            case 'task.review':
                $next['taskReview']=['proposal'=>$this->generate('assessment_task_review',$source,$context,$aiInvoked),
                    'basis'=>$basis,'actor'=>$actor,'at'=>$now,'confirmed'=>false];
                break;
            case 'task.confirm':
                $next['taskReview']=['proposal'=>$state['taskReview']['proposal']??null,'basis'=>$basis,
                    'actor'=>$actor,'at'=>$now,'confirmed'=>true,'note'=>RubricGrading::text($payload['note']??'',12000,'교사 검토 메모')];
                break;
            case 'grade.ai':
                $this->definition($source);
                $proposal=$this->generate('assessment_rubric_suggest',$source,$context,$aiInvoked);
                foreach (($proposal['output']['criteria']??[]) as $item) {
                    $fixed=$source['fixedScores'][$item['id']??'']??null;
                    if ($fixed!==null && RubricGrading::units($item['score']??null)!==RubricGrading::units($fixed['score'])) {
                        throw new DomainException('AI 제안이 원본 엔진의 고정 점수와 다릅니다. 기존 점수와 초안을 보존했습니다.');
                    }
                }
                $next['gradeProposal']=['result'=>$proposal,'basis'=>$basis,'actor'=>$actor,'at'=>$now];
                // The proposal is deliberately separate from both teacher draft and confirmed result.
                break;
            case 'grade.save':
                $definition=$this->definition($source);
                $mode=$payload['mode']??'teacher';
                if ($mode==='ai-adopted' && (($state['gradeProposal']['basis']??null)!==$basis)) {
                    throw new DomainException('현재 판에 대한 AI 제안을 먼저 검토하세요. 직접 채점은 AI 없이 저장할 수 있습니다.');
                }
                $items=$this->gradeItems($payload['items']??[],$mode,$source['fixedScores']??[],$definition);
                $grade=RubricGrading::grade($definition,$items,false);
                if ($mode==='ai-adopted') {
                    $suggestions=array_column($state['gradeProposal']['result']['output']['criteria']??[],null,'id');
                    foreach ($grade['items'] as $item) {
                        if ($item['score']===null || $item['source']==='engine') { continue; }
                        if (!isset($suggestions[$item['id']]) || RubricGrading::units($suggestions[$item['id']]['score'])!==RubricGrading::units($item['score'])) {
                            throw new DomainException('AI 제안과 다른 점수는 교사 직접 채점 방식으로 저장하세요.');
                        }
                    }
                }
                $next['gradeDraft']=['grade'=>$grade,'items'=>$items,'mode'=>$mode,'basis'=>$basis,'actor'=>$actor,'at'=>$now,'reason'=>$reason];
                break;
            case 'grade.confirm':
                $draft=$state['gradeDraft']??null;
                if (!$draft || $draft['basis']!==$basis) { throw new DomainException('현재 원문·루브릭에 맞는 교사 초안을 먼저 저장하세요.',409); }
                $definition=$this->definition($source);
                $grade=RubricGrading::grade($definition,$this->gradeItems($draft['items'],$draft['mode']??'teacher',$source['fixedScores']??[],$definition),true);
                $previous=$state['confirmedGrade']['grade']??null;
                if ($previous!==null && RubricGrading::hash($previous)!==RubricGrading::hash($grade) && $reason==='') {
                    throw new DomainException('확정 점수를 변경하는 사유를 입력하세요.');
                }
                $next['confirmedGrade']=['grade'=>$grade,'basis'=>$basis,'actor'=>$actor,'at'=>$now,'reason'=>$reason,
                    'revision'=>$state['revision']+1];
                break;
            case 'output.generate':
            case 'output.save':
                $kind=$this->outputKind($payload);
                $confirmed=$this->confirmed($state,$basis);
                $old=$state['outputs'][$kind]['draft']??null;
                if ($action==='output.generate' && $old!==null && trim($old['body'])!==''
                    && (!(($payload['replaceDraft']??false)===true) || $reason==='')) {
                    throw new DomainException('기존 문구를 보존했습니다. 다시 생성하려면 초안 교체와 사유를 명시하세요.',409);
                }
                $includes=$kind==='report'?$this->reportSources($state,$basis,$payload):[];
                if (array_diff(array_keys($includes),$this->allowedOutputs($source))) { throw new DomainException('보고서에 포함할 자료의 열람 권한이 없습니다.',403); }
                $includeSubmission=$kind==='report'?($payload['includeSubmission']??false):false;
                if (!is_bool($includeSubmission)) { throw new DomainException('보고서 제출물 포함 여부를 선택하세요.'); }
                $submission=$includeSubmission?$this->submissionSnapshot($source,$context):null;
                if ($action==='output.generate') {
                    $aiSource=$source;
                    $aiSource['evidence']['confirmedGrade']=$confirmed['grade'];
                    $canReadGrading=($source['metadata']['canReadGrading']??true)===true;
                    $aiSource['aiEvidence']=$source['aiEvidence']??($canReadGrading?$source['evidence']:[]);
                    $aiSource['aiEvidence']['confirmedGrade']??=$canReadGrading?$confirmed['grade']:array_intersect_key($confirmed['grade'],array_flip(['total','maximum']));
                    // Feedback is optional for notes. Reports see only explicitly requested approved materials.
                    if ($kind==='report') {
                        $documents=array_map(static fn(array $document):array=>['body'=>$document['body']],$includes);
                        $aiSource['evidence']['approvedDocuments']=$documents;$aiSource['aiEvidence']['approvedDocuments']=$documents;
                    }
                    $generated=$this->generate('assessment_'.$kind,$aiSource,$context,$aiInvoked);
                    $data=$generated['output']??$generated;
                    $body=$kind==='feedback'?implode("\n\n",array_filter([$data['feedback']??'',$data['strengths']??'',$data['next']??'',$data['overall']??''])):($data['body']??'');
                } else {
                    $body=$payload['body']??null;
                    $data=is_array($payload['data']??null)?$payload['data']:[];
                    $generated=null;
                }
                $body=RubricGrading::text($body,48000,'평가 문구',true);
                $next['outputs'][$kind]['draft']=['body'=>$body,'data'=>$data,'origin'=>$action==='output.generate'?'ai':'teacher',
                    'generator'=>$generated,'basis'=>$basis,'gradeRevision'=>$confirmed['revision'],'includes'=>$includes,
                    'revision'=>(int)($old['revision']??0)+1,'actor'=>$actor,'at'=>$now];
                if ($kind==='report') {
                    $next['outputs'][$kind]['draft']['includeSubmission']=$includeSubmission;
                    $next['outputs'][$kind]['draft']['metadata']=$this->reportMetadata($source,$context);
                    if ($submission!==null) { $next['outputs'][$kind]['draft']['submissionSnapshot']=$submission; }
                }
                break;
            case 'output.approve':
                $kind=$this->outputKind($payload);
                $confirmed=$this->confirmed($state,$basis);
                $draft=$state['outputs'][$kind]['draft']??null;
                if (!$draft || trim($draft['body'])==='' || $draft['basis']!==$basis
                    || $draft['gradeRevision']!==$confirmed['revision']
                    || ($payload['outputRevision']??null)!==$draft['revision']) {
                    throw new DomainException('승인할 문구·근거·판이 바뀌었습니다. 해당 학생 초안을 다시 확인하세요.',409);
                }
                if ($kind==='report') { $this->verifyReportSources($state,$draft,$basis,$source); }
                $next['outputs'][$kind]['approved']=$draft+['approvedBy'=>$actor,'approvedAt'=>$now];
                break;
            case 'publication.save':
                $next['publicationManaged']=true;
                if (($payload['revoke']??false)===true) { $next['publication']=null; break; }
                $confirmed=$this->confirmed($state,$basis);
                $fields=$payload['fields']??null;
                if (!is_array($fields) || !array_is_list($fields) || !$fields || array_diff($fields,['score','rubric','feedback','note','report'])) {
                    throw new DomainException('학생에게 공개할 승인 결과 범위를 선택하세요.');
                }
                $snapshot=['context'=>$context,'fields'=>array_values(array_unique($fields)),'at'=>$now,'actor'=>$actor,
                    'sourceRevision'=>$source['sourceRevision'],'rubricRevision'=>$source['rubricRevision'],'gradeRevision'=>$confirmed['revision'],
                    'metadata'=>$this->reportMetadata($source,$context)];
                foreach ($fields as $field) {
                    if (in_array($field,['feedback','note','report'],true)&&!in_array($field,$this->allowedOutputs($source),true)) {
                        throw new DomainException('선택한 문서를 공개할 권한이 없습니다.',403);
                    }
                    if ($field==='score') { $snapshot['score']=['total'=>$confirmed['grade']['total'],'maximum'=>$confirmed['grade']['maximum']]; }
                    elseif ($field==='rubric') { $snapshot['rubric']=$confirmed['grade']['items']??[]; }
                    else {
                        $approved=$this->approved($state,$field,$basis,$confirmed['revision']);
                        if ($field==='report') { $this->verifyReportSources($state,$approved,$basis,$source); }
                        $snapshot[$field]=['body'=>$approved['body'],'data'=>$approved['data'],'revision'=>$approved['revision']];
                        if ($field==='report') {
                            $snapshot[$field]['includes']=$approved['includes']??[];
                            $snapshot[$field]['includeSubmission']=($approved['includeSubmission']??false)===true;
                            $snapshot[$field]['metadata']=$approved['metadata']??$snapshot['metadata'];
                            if (isset($approved['submissionSnapshot'])) { $snapshot[$field]['submissionSnapshot']=$approved['submissionSnapshot']; }
                        }
                    }
                }
                $next['publication']=$snapshot;
                break;
        }
        // Re-authorize after potentially long AI work; a revoked permission or changed submission cannot be saved.
        $latest=$this->source($actor,$authorizationContext,$action);
        if(($latest['metadata']['canGrade']??true)!==true&&(str_starts_with($action,'grade.')||str_starts_with($action,'task.')||$action==='rubric.save')){throw new DomainException('채점 권한이 변경되었습니다.',403);}
        if(str_starts_with($action,'output.')&&!in_array($this->outputKind($payload),$this->allowedOutputs($latest),true)){throw new DomainException('평가 문서 권한이 변경되었습니다.',403);}
        if($action==='publication.save'&&($latest['metadata']['canPublish']??true)!==true){throw new DomainException('평가 공개 권한이 변경되었습니다.',403);}
        $writtenReport=match(true){in_array($action,['output.save','output.generate'],true)&&($payload['kind']??null)==='report'=>$next['outputs']['report']['draft']??null,$action==='output.approve'&&($payload['kind']??null)==='report'=>$next['outputs']['report']['approved']??null,$action==='publication.save'&&($payload['revoke']??false)!==true&&in_array('report',$payload['fields']??[],true)=>$next['publication']['report']??null,default=>null};
        if(is_array($writtenReport)&&!$this->canReadReport($writtenReport,$latest)){throw new DomainException('보고서에 포함된 승인 자료의 열람 권한이 변경되었습니다.',403);}
        if ($this->basis($latest)!==$basis) { throw new DomainException('처리 중 원본 판이 바뀌었습니다. 제안을 확정하거나 공개하지 않았습니다.',409); }
        $next['revision']=$state['revision']+1;
        $next['updatedAt']=$now;
        $event=['action'=>$action,'context'=>$context,'sourceRevision'=>$source['sourceRevision'],
            'rubricRevision'=>$source['rubricRevision'],'reason'=>$reason,'at'=>$now];
        $saved=$this->repository->commit($key,$expected,$next,$event,$actor,$commandId,$requestHash);
        if ($action==='rubric.save') { $latest['rubric']=$saved['definition']['rubric']; $latest['rubricRevision']=$saved['definition']['revision']; }
        return $this->view($saved,$latest);
        } catch (\Throwable $error) {
            if ($leased) { try { $this->repository->fail($key,$actor,$commandId,$requestHash,$aiInvoked); } catch (\Throwable) { /* Reservation expiry remains uncertain; never auto-repeat a provider call. */ } }
            throw $error;
        }
    }

    public function aiRouting(int $actor,array $input,string $task):array
    {
        $kind=match($task){'assessment_feedback'=>'feedback','assessment_note'=>'note','assessment_report'=>'report',
            'assessment_rubric_suggest','assessment_task_review'=>null,default=>throw new DomainException('평가 AI 작업을 확인하세요.')};
        $context=self::context($input);
        $source=$this->source($actor,$context+($kind===null?[]:['outputKind'=>$kind]),'read');
        if(!$source['teacher']||($kind!==null&&!in_array($kind,$this->allowedOutputs($source),true))){throw new DomainException('교사 평가 AI 권한을 확인하세요.',403);}
        if($kind===null&&($source['metadata']['canGrade']??true)!==true){throw new DomainException('채점 AI 작업 권한을 확인하세요.',403);}
        if($this->aiRouting===null){throw new DomainException('평가 AI 전송 대상을 확인할 수 없습니다.');}
        return ($this->aiRouting)($task);
    }

    public function reportSnapshot(int $actor,array $input,string $version='approved'):array
    {
        if (!in_array($version,['draft','approved','published'],true)) { throw new DomainException('보고서 버전을 선택하세요.'); }
        $context=self::context($input);
        $source=$this->source($actor,$context+['outputKind'=>'report'],'read');
        if (!$source['teacher']&&($version!=='published'||$context['student']!==$actor)) {
            throw new DomainException('공개된 본인 보고서만 내려받을 수 있습니다.',403);
        }
        if ($source['teacher']&&!in_array('report',$this->allowedOutputs($source),true)) {
            throw new DomainException('보고서를 열람할 권한이 없습니다.',403);
        }
        $state=$this->native($this->repository->load(self::key($context))??$this->empty($context),$source);
        $publication=$state['publication']??null;
        $document=$version==='published'?($publication['report']??null):($state['outputs']['report'][$version]??null);
        if (!is_array($document)||!is_string($document['body']??null)||trim($document['body'])==='') {
            throw new DomainException('선택한 보고서가 없습니다.',404);
        }
        if($source['teacher']&&!$this->canReadReport($document,$source,$version==='published'?($state['outputs']['report']['approved']??null):null)){throw new DomainException('보고서에 포함된 승인 자료를 열람할 권한이 없습니다.',403);}
        if($source['teacher']&&($document['includeSubmission']??false)===true&&($source['metadata']['canReadSubmission']??true)!==true){throw new DomainException('제출물이 포함된 보고서에는 원문 열람 권한이 필요합니다.',403);}
        if (isset($input['reportRevision'])&&(!is_scalar($input['reportRevision'])||(string)$input['reportRevision']!==(string)$document['revision'])) {
            throw new DomainException('보고서 판이 바뀌었습니다. 보고서를 다시 확인하고 다운로드하세요.',409);
        }
        $metadata=$document['metadata']??($version==='published'?($publication['metadata']??[]):$this->reportMetadata($source,$context));
        return ['context'=>$context,'report'=>$document,'studentName'=>$metadata['studentName']??('학생 #'.$context['student']),
            'title'=>$metadata['title']??'평가 보고서','worksheetTitle'=>$metadata['worksheetTitle']??($metadata['title']??'평가 보고서'),
            'version'=>$version,'state'=>$version,'publicationRevision'=>$version==='published'?($publication['at']??null):null];
    }

    public function publishedResults(int $actor,array $inputs): array
    {
        if($actor<1||!array_is_list($inputs)||!$inputs||count($inputs)>100){throw new DomainException('본인 공개 결과를 1~100개 선택하세요.',403);}
        $contexts=[];$source=null;
        foreach($inputs as $input){if(!is_array($input)){throw new DomainException('공개 결과 범위를 확인하세요.',403);}$context=self::context($input);$source??=$context['source'];if($context['source']!==$source||$context['student']!==$actor){throw new DomainException('같은 도구의 본인 결과만 조회할 수 있습니다.',403);}$contexts[]=$context;}
        $this->sources->authorizePublicBatch($actor,$contexts);
        if(!$this->repository instanceof \CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\BatchWorkflowRepository){throw new DomainException('공개 결과 일괄 저장소를 연결해야 합니다.');}
        $states=$this->repository->loadMany(array_values(array_unique(array_map(self::key(...),$contexts))));$out=[];
        foreach($contexts as $context){$state=$states[self::key($context)]??null;if($state!==null&&self::key($state['context']??[])!==self::key($context)){throw new DomainException('공개 결과 저장 범위를 확인하세요.',403);}$publication=is_array($state['publication']??null)?$state['publication']:null;$out[]=['context'=>$context,'publicationManaged'=>($state['publicationManaged']??false)===true,'publication'=>$publication,'published'=>$publication!==null];}
        return $out;
    }

    private function source(int $actor,array $context,string $operation): array
    {
        $source=$this->sources->load($actor,$context,$operation);
        $definitionContext=$context; $definitionContext['student']=0;
        $definition=$this->repository->load(self::key($definitionContext))['definition']??null;
        if (is_array($definition) && ($source['rubricLocked']??false)!==true) { $source['rubric']=$definition['rubric']; $source['rubricRevision']=$definition['revision']; }
        return $source;
    }
    private function authorizationHints(string $action,array $payload): array
    {
        $hints=[];
        if(in_array($action,['task.review','grade.ai','output.generate'],true)){$hints['aiConsent']=$payload['aiConsent']??null;}
        if (str_starts_with($action,'output.')) { return $hints+['outputKind'=>$this->outputKind($payload),'includeSubmission'=>($payload['includeSubmission']??false)===true]; }
        if ($action!=='publication.save') { return $hints; }
        $revoke=($payload['revoke']??false)===true;
        $fields=$revoke?[]:($payload['fields']??null);
        if (!is_array($fields) || !array_is_list($fields) || (!$revoke && !$fields) || count(array_filter($fields,'is_string'))!==count($fields)
            || array_diff($fields,['score','rubric','feedback','note','report'])) {
            throw new DomainException('학생에게 공개할 승인 결과 범위를 선택하세요.');
        }
        return ['publicationFields'=>array_values(array_unique($fields)),'publicationRevoke'=>$revoke];
    }
    private function definition(array $source): array { return RubricGrading::definition($source['rubric']); }
    private function basis(array $source): array { return ['sourceRevision'=>$source['sourceRevision'],'rubricRevision'=>$source['rubricRevision']]; }
    private function empty(array $context): array { return ['context'=>$context,'revision'=>0,'outputs'=>[],'publication'=>null]; }
    private function view(array $state,array $source): array
    {
        foreach(['draft','approved'] as $version){if(isset($state['outputs']['report'][$version])&&!$this->canReadReport($state['outputs']['report'][$version],$source)){unset($state['outputs']['report'][$version]);}}
        if(isset($state['publication']['report'])&&!$this->canReadReport($state['publication']['report'],$source,$state['outputs']['report']['approved']??null)){unset($state['publication']['report']);}
        foreach (['feedback','note','report'] as $kind) {
            if (!in_array($kind,$this->allowedOutputs($source),true)) {
                unset($state['outputs'][$kind],$state['publication'][$kind]);
            }
        }
        $canReadGrading=($source['metadata']['canReadGrading']??true)===true;
        if(!$canReadGrading){
            unset($state['gradeDraft'],$state['gradeProposal'],$state['taskReview'],$state['definition']);
            if(isset($state['confirmedGrade'])){$state['confirmedGrade']['grade']=array_intersect_key($state['confirmedGrade']['grade'],array_flip(['total','maximum']));unset($state['confirmedGrade']['actor'],$state['confirmedGrade']['reason']);}
        }
        if(($source['metadata']['canReadSubmission']??true)!==true){
            foreach(['draft','approved'] as $version){if(isset($state['outputs']['report'][$version]['submissionSnapshot'])){unset($state['outputs']['report'][$version]['submissionSnapshot']);$state['outputs']['report'][$version]['attachmentRestricted']=true;}}
            if(isset($state['publication']['report']['submissionSnapshot'])){unset($state['publication']['report']['submissionSnapshot']);$state['publication']['report']['attachmentRestricted']=true;}
        }
        return $state+['source'=>['sourceRevision'=>$source['sourceRevision'],'rubricRevision'=>$source['rubricRevision'],
            'teacher'=>$source['teacher'],'gradingMode'=>$source['gradingMode']??'workflow','fixedScores'=>$canReadGrading?($source['fixedScores']??[]):[],
            'protectedCriteria'=>$canReadGrading?($source['protectedCriteria']??[]):[],
            'rubricLocked'=>($source['rubricLocked']??false)===true,'deploymentSnapshot'=>$canReadGrading?($source['deploymentSnapshot']??null):null,
            'rubric'=>$canReadGrading?$source['rubric']:[],'evidence'=>$canReadGrading?$source['evidence']:[],'hasSubmission'=>($source['metadata']['canReadSubmission']??true)===true&&(isset($source['submission'])||($source['submissionAvailable']??false)===true),
            'summaryMetrics'=>$canReadGrading?($source['summaryMetrics']??[]):[],
            'metadata'=>$source['metadata']??[]],
            'stale'=>isset($state['confirmedGrade']) && $state['confirmedGrade']['basis']!==$this->basis($source)];
    }
    private function gradeItems(mixed $input,mixed $mode,array $fixedScores=[],array $definition=[]): array
    {
        if (!is_array($input) || !in_array($mode,['teacher','ai-adopted'],true)) { throw new DomainException('채점 방식과 항목별 값을 확인하세요.'); }
        $out=[];
        foreach ($input as $id=>$item) {
            if ($item===null || $item===[] || (is_array($item) && ($item['ungraded']??false)===true)) { $out[$id]=[]; continue; }
            if (!is_array($item)) { throw new DomainException('루브릭 항목의 형식을 확인하세요.'); }
            $out[$id]=array_intersect_key($item,array_flip(['level','score','evidence']));
            $out[$id]['source']=$mode;
        }
        foreach ($fixedScores as $id=>$fixed) {
            if (!is_array($fixed) || !is_numeric($fixed['score']??null) || !is_string($fixed['evidence']??null)) {
                throw new DomainException('원본 엔진 점수 근거를 확인할 수 없습니다.');
            }
            if (array_key_exists('score',$out[$id]??[]) && RubricGrading::units($out[$id]['score'])!==RubricGrading::units($fixed['score'])) {
                throw new DomainException('원본 엔진의 고정 점수를 교사·AI 입력으로 변경할 수 없습니다.');
            }
            $criterion=array_column($definition['criteria']??[],null,'id')[$id]??null;
            $engine=['score'=>$fixed['score'],'evidence'=>$fixed['evidence'],'source'=>'engine'];
            if (($criterion['rule']??null)==='fixed') {
                $matching=array_values(array_filter($criterion['levels'],static fn(array $level):bool => RubricGrading::units($level['score'])===RubricGrading::units($fixed['score'])));
                if (!$matching) { throw new DomainException('엔진 점수가 배포 루브릭의 허용 등급에 없습니다.'); }
                $engine['level']=$matching[0]['id'];
                if (isset($out[$id]['level']) && $out[$id]['level']!==$engine['level']) { throw new DomainException('엔진 확정 등급을 변경할 수 없습니다.'); }
            }
            $out[$id]=$engine;
        }
        return $out;
    }
    private function outputKind(array $payload): string
    {
        $kind=$payload['kind']??null;
        if (!in_array($kind,['feedback','note','report'],true)) { throw new DomainException('처리할 문서 종류를 하나 선택하세요.'); }
        return $kind;
    }
    private function confirmed(array $state,array $basis): array
    {
        $grade=$state['confirmedGrade']??null;
        if (!$grade || $grade['basis']!==$basis) { throw new DomainException('현재 원본과 루브릭에 대한 교사 점수 확정이 필요합니다.',409); }
        return $grade;
    }
    private function approved(array $state,string $kind,array $basis,int|string $gradeRevision): array
    {
        $approved=$state['outputs'][$kind]['approved']??null;
        if (!$approved || trim($approved['body'])==='' || $approved['basis']!==$basis || $approved['gradeRevision']!==$gradeRevision) {
            throw new DomainException('선택한 '.$kind.' 문서에 현재 승인 자료가 없습니다. 보류하거나 포함 범위를 바꾸세요.',409);
        }
        return $approved;
    }
    private function reportSources(array $state,array $basis,array $payload): array
    {
        $include=$payload['include']??[];
        if (!is_array($include) || !array_is_list($include) || array_diff($include,['feedback','note'])) { throw new DomainException('보고서에 포함할 승인 문구를 확인하세요.'); }
        $grade=$this->confirmed($state,$basis); $out=[];
        foreach (array_unique($include) as $kind) {
            $approved=$this->approved($state,$kind,$basis,$grade['revision']);
            $out[$kind]=['body'=>$approved['body'],'revision'=>$approved['revision']];
        }
        return $out;
    }
    private function verifyReportSources(array $state,array $document,array $basis,array $source): void
    {
        $current=$this->reportSources($state,$basis,['include'=>array_keys($document['includes'])]);
        if ($current!==$document['includes']) { throw new DomainException('보고서가 참조한 승인 문구 판이 바뀌었습니다. 보고서를 다시 검토하세요.',409); }
        if (($document['includeSubmission']??false)===true) {
            if(($source['metadata']['canReadSubmission']??true)!==true){throw new DomainException('제출물 포함 판을 승인하려면 원문 열람 권한이 필요합니다.',403);}
            $snapshot=$document['submissionSnapshot']??null;
            if (!is_array($snapshot)||($snapshot['sourceRevision']??null)!==$basis['sourceRevision']
                ||($snapshot['rubricRevision']??null)!==$basis['rubricRevision']||!is_array($snapshot['payload']??null)) {
                throw new DomainException('보고서에 포함한 학생 제출판을 다시 확인하세요.',409);
            }
            if(!isset($source['submission'])||RubricGrading::hash($source['submission'])!==RubricGrading::hash($snapshot['payload'])){throw new DomainException('보고서에 포함한 제출 원문이 바뀌었습니다. 새 판을 검토하세요.',409);}
        }
    }

    private function allowedOutputs(array $source):array
    {
        $kinds=$source['metadata']['allowedOutputKinds']??['feedback','note','report'];
        if (!is_array($kinds)||!array_is_list($kinds)||array_diff($kinds,['feedback','note','report'])) {
            throw new DomainException('평가 문서 권한 범위를 확인하세요.',403);
        }
        return array_values(array_unique($kinds));
    }

    /** A composite report body carries the access requirements of its approved inputs. */
    private function canReadReport(array $document,array $source,?array $approved=null):bool
    {
        $includes=$document['includes']??null;
        if($includes===null&&($approved['revision']??null)===($document['revision']??null)){$includes=$approved['includes']??null;}
        if($includes===null){return !array_diff(['feedback','note','report'],$this->allowedOutputs($source));}
        return is_array($includes)&&!array_diff(array_keys($includes),$this->allowedOutputs($source));
    }

    private function reportMetadata(array $source,array $context):array
    {
        $metadata=[];
        foreach (['title','studentName','worksheetTitle','assessmentVersion','submissionVersion','occurredAt'] as $field) {
            $value=$source['metadata'][$field]??null;
            if (is_string($value)||is_int($value)) { $metadata[$field]=RubricGrading::text((string)$value,1000,'보고서 표시 정보'); }
        }
        if (!isset($metadata['studentName'])) {
            foreach ($source['metadata']['students']??[] as $student) {
                if ((int)($student['id']??$student['studentId']??0)===$context['student']) {
                    $metadata['studentName']=RubricGrading::text((string)($student['name']??$student['label']??''),1000,'학생 이름');
                    break;
                }
            }
        }
        return $metadata;
    }

    private function submissionSnapshot(array $source,array $context):array
    {
        if(($source['metadata']['canReadSubmission']??true)!==true){throw new DomainException('보고서에 제출물을 포함할 권한이 없습니다.',403);}
        $submission=$source['submission']??null;
        if ($context['student']<1||!is_array($submission)||!$submission) { throw new DomainException('이 활동에는 보고서에 포함할 학생 제출물이 없습니다.'); }
        $validate=function(mixed $value,int $depth=0)use(&$validate):void {
            if ($depth>32||is_object($value)||is_resource($value)) { throw new DomainException('학생 제출물의 형식이나 깊이를 확인하세요.'); }
            if (is_array($value)) { foreach ($value as $item) { $validate($item,$depth+1); } }
        };
        $validate($submission);
        try { $encoded=json_encode($submission,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
        catch (\JsonException) { throw new DomainException('학생 제출물의 문자 형식을 확인하세요.'); }
        if (strlen($encoded)>2097152) { throw new DomainException('보고서 제출물은 2MB 이하로 구성하세요. 큰 첨부는 원본 자료에서 확인하세요.'); }
        return ['schema'=>'ojp.assessment-submission.v1','context'=>$context,'sourceRevision'=>$source['sourceRevision'],
            'rubricRevision'=>$source['rubricRevision'],'metadata'=>$this->reportMetadata($source,$context),'payload'=>$submission];
    }
    private function generate(string $task,array $source,array $context,bool &$invoked): array
    {
        if ($this->ai===null) { throw new DomainException('평가 AI 연결이 없습니다. 교사 직접 작성을 이용하세요.'); }
        $authorize=$source['authorizeAi']??null;
        if($this->aiRouting!==null){
            $native=$authorize;$consent=$source['requestAiConsent']??null;
            $authorize=static function(array $destination)use($consent,$context,$native):bool{
                if(!is_array($consent)||($consent['approved']??false)!==true||!is_array($consent['destinations']??null)||!is_array($consent['contexts']??null)){return false;}
                $scoped=false;foreach($consent['contexts'] as $selected){if(is_array($selected)&&self::context($selected)===$context){$scoped=true;break;}}
                if(!$scoped){return false;}
                $matched=false;foreach($consent['destinations'] as $approved){if(!is_array($approved)){continue;}$same=true;foreach(['task_key','provider_key','model_key','profile_fingerprint','profile_key','routing_revision','role'] as $key){if(!array_key_exists($key,$approved)||$approved[$key]!==($destination[$key]??null)){$same=false;break;}}if($same){$matched=true;break;}}
                return $matched&&($native===null||$native($destination)===true);
            };
        }elseif($authorize!==null){throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied('원본의 AI 전송 동의 검증을 지원하는 연결이 필요합니다.');}
        $invoked=true;
        try {
            // Report display metadata and canonical student/account identifiers are server-only.
            $canReadGrading=($source['metadata']['canReadGrading']??true)===true;
            $result=($this->ai)($task,['rubric'=>$source['aiRubric']??($canReadGrading?$source['rubric']:[]),
                'fixedScores'=>$source['aiFixedScores']??($canReadGrading?($source['fixedScores']??[]):[]),
                'evidence'=>$source['aiEvidence']??($canReadGrading?$source['evidence']:[])],$authorize);
        }catch(\CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied $error){if(!$error->dispatched()){$invoked=false;}throw $error;}
        if (!is_array($result)) { throw new DomainException('AI 응답을 확인할 수 없습니다. 기존 초안은 보존했습니다.'); }
        return $result;
    }
    private function native(array $state,array $source): array
    {
        $nativeMode=($source['gradingMode']??'workflow')==='native';
        $native=$source['confirmedGrade']??null;
        // A native confirmation remains owned by its original tool; do not manufacture rubric sub-scores.
        if ($nativeMode || ($state['confirmedGrade']['origin']??'')==='native') { unset($state['confirmedGrade']); }
        if (is_array($native) && is_array($native['grade']??null) && isset($native['revision'])
            && !isset($state['confirmedGrade']) && is_numeric($native['grade']['total']??null) && is_numeric($native['grade']['maximum']??null)
            && (!isset($native['rubricRevision']) || $native['rubricRevision']===$source['rubricRevision'])) {
            $total=RubricGrading::units($native['grade']['total']); $maximum=RubricGrading::units($native['grade']['maximum'],'만점',true);
            if ($total>$maximum) { throw new DomainException('원본 확정 점수와 만점을 확인하세요.'); }
            $state['confirmedGrade']=['grade'=>$native['grade'],'revision'=>$native['revision'],
                'basis'=>$this->basis($source),'origin'=>'native','actor'=>$native['actor']??null,'at'=>$native['at']??null];
        }
        foreach (['feedback','note','report'] as $kind) {
            if (($state['outputs'][$kind]['approved']['origin']??'')==='native') { unset($state['outputs'][$kind]['approved']); }
            $document=$source['approvedOutputs'][$kind]??null;
            if (!isset($state['outputs'][$kind]['approved']) && isset($state['confirmedGrade']) && is_array($document)
                && is_string($document['body']??null) && trim($document['body'])!=='' && isset($document['revision'])) {
                $state['outputs'][$kind]['approved']=['body'=>$document['body'],'data'=>$document['data']??[],
                    'revision'=>$document['revision'],'basis'=>$this->basis($source),'gradeRevision'=>$state['confirmedGrade']['revision'],
                    'includes'=>$document['includes']??[],'origin'=>'native','approvedBy'=>$document['actor']??null,'approvedAt'=>$document['at']??null];
            }
        }
        return $state;
    }
    private function bulk(int $actor,array $command): array
    {
        $payload=$command['payload']??[];
        $action=$payload['action']??''; $items=$payload['items']??null;
        if (!in_array($action,['output.generate','output.approve'],true) || !is_array($items) || !array_is_list($items) || !$items || count($items)>100) {
            throw new DomainException('종류와 대상을 명시한 1~100명의 일괄 생성·승인을 선택하세요.');
        }
        $kind=$this->outputKind($payload);
        $baseId=RubricGrading::text($command['commandId']??null,120,'일괄 요청 식별자',true);
        $results=[]; $seen=[]; $success=$failed=$skipped=0;
        foreach ($items as $index=>$item) {
            try {
                if (!is_array($item)) { throw new DomainException('대상 항목 형식이 올바르지 않습니다.'); }
                $context=self::context($item['context']??[]); $key=self::key($context);
                if (isset($seen[$key])) { ++$skipped; $results[]=['context'=>$context,'status'=>'skipped','reason'=>'같은 대상을 중복 선택했습니다.']; continue; }
                $seen[$key]=true;
                $itemPayload=is_array($item['payload']??null)?$item['payload']:[];
                $itemPayload['kind']=$kind;
                $result=$this->execute($actor,['action'=>$action,'context'=>$context,'expectedRevision'=>$item['expectedRevision']??null,
                    'sourceRevision'=>$item['sourceRevision']??null,'rubricRevision'=>$item['rubricRevision']??null,
                    'commandId'=>$baseId.':'.substr($key,0,24),'payload'=>$itemPayload]);
                ++$success; $results[]=['context'=>$context,'status'=>'success','result'=>$result];
            } catch (\Throwable $error) {
                ++$failed; $results[]=['context'=>$item['context']??null,'status'=>'failed','code'=>$error instanceof DomainException?$error->getCode():500,
                    'reason'=>$error instanceof DomainException?$error->getMessage():'해당 학생 처리에 실패했습니다. 실패 항목만 다시 시도하세요.'];
            }
        }
        return ['kind'=>$kind,'action'=>$action,'success'=>$success,'failed'=>$failed,'skipped'=>$skipped,'results'=>$results];
    }
}
