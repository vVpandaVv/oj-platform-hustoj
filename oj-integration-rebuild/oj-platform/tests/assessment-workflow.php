<?php
declare(strict_types=1);
/** Pure service contract test. No WordPress, OJ, network AI or production student storage. */
$base=dirname(__DIR__);
require $base.'/src/Shared/Assessment/RubricGrading.php';
require $base.'/modules/AssessmentWorkflow/Contract/WorkflowRepository.php';
require $base.'/modules/AssessmentWorkflow/Contract/CommandLeaseRepository.php';
require $base.'/modules/AssessmentWorkflow/Contract/BatchWorkflowRepository.php';
require $base.'/modules/AssessmentWorkflow/Application/SourceRegistry.php';
require $base.'/modules/AssessmentWorkflow/Application/WorkflowService.php';
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\WorkflowRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\CommandLeaseRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};

final class MemoryWorkflowStore implements WorkflowRepository,CommandLeaseRepository,\CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\BatchWorkflowRepository {
    public array $states=[],$commands=[],$history=[];
    public int $batchReads=0;
    public function loadMany(array $keys):array{++$this->batchReads;return array_intersect_key($this->states,array_flip($keys));}
    private array $leases=[];
    public function acquire(string $key,int $actor,string $id,string $hash):?array{$lease=$key.':'.$actor.':'.$id;if(isset($this->leases[$lease]))throw new DomainException('busy',409);$this->leases[$lease]=$hash;return null;}
    public function fail(string $key,int $actor,string $id,string $hash,bool $uncertain):void{if(!$uncertain)unset($this->leases[$key.':'.$actor.':'.$id]);}
    public function load(string $key):?array{return $this->states[$key]??null;}
    public function replay(string $key,int $actor,string $commandId,string $hash):?array{
        $saved=$this->commands[$key.':'.$actor.':'.$commandId]??null;if(!$saved)return null;
        if($saved['hash']!==$hash)throw new DomainException('idempotency conflict',409);return $saved['state'];
    }
    public function commit(string $key,int $revision,array $next,array $event,int $actor,string $commandId,string $hash):array{
        if(($this->states[$key]['revision']??0)!==$revision)throw new DomainException('CAS',409);
        $this->states[$key]=$next;$this->history[]=$event;$this->commands[$key.':'.$actor.':'.$commandId]=['hash'=>$hash,'state'=>$next];return $next;
    }
}
$checks=0;
function check(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);++$checks;}
function rejects(callable $run,string $label,int $code=0):void{try{$run();}catch(DomainException $error){check(!$code||$error->getCode()===$code,$label.' code');return;}throw new RuntimeException('Expected rejection: '.$label);}
$store=new MemoryWorkflowStore();$registry=new SourceRegistry();$revision='source-1';$allowed=true;$calls=0;$revokeDuringAI=false;
$rubric=['version'=>'r1','criteria'=>[['id'=>'concept','title'=>'설명','maximum'=>2,'rule'=>'fixed','required'=>true,'evidenceRequired'=>true,
    'levels'=>[['id'=>'L0','label'=>'미확인','score'=>0],['id'=>'L1','label'=>'설명','score'=>2]]]]];
$registry->register('fixture',function(int $actor,array $context,string $operation)use(&$revision,&$allowed,&$calls,$rubric):array{
    ++$calls;if(!$allowed||($actor!==10&&($actor!==$context['student']||$operation!=='read')))throw new DomainException('denied',403);
    return ['teacher'=>$actor===10,'sourceRevision'=>$revision,'rubricRevision'=>'r1','rubric'=>$rubric,
        'evidence'=>['answer'=>'학생 '.$context['student'].'의 원문'],'metadata'=>['canonicalRef'=>'activity:1','groupIds'=>[7]]];
});
$ai=function(string $task,array $source)use(&$revokeDuringAI,&$allowed):array{
    if($revokeDuringAI)$allowed=false;
    $output=match($task){'assessment_rubric_suggest'=>['criteria'=>[['id'=>'concept','score'=>2,'reason'=>'확인됨','evidence'=>'원문']],'uncertainty'=>''],
        'assessment_task_review'=>['summary'=>'검토 제안','issues'=>[]],'assessment_feedback'=>['feedback'=>'피드백','strengths'=>'강점','next'=>'다음 활동','overall'=>'종합'],
        default=>['body'=>'해당 학생의 확인된 근거로 작성한 초안','basis'=>'확인된 원문']};
    return ['output'=>$output,'approved'=>false,'engine'=>'fixture'];
};
$service=new WorkflowService($store,$registry,$ai,static fn()=>'2026-12-03T10:00:00Z');$sequence=0;
$context=['source'=>'fixture','evaluation'=>'1','assignment'=>'1','student'=>20];
$send=function(string $action,array $payload=[],?array $ctx=null)use($service,&$sequence,$context):array{
    $ctx??=$context;$view=$service->read(10,$ctx);return $service->execute(10,['action'=>$action,'context'=>$ctx,
        'expectedRevision'=>$view['revision'],'sourceRevision'=>$view['source']['sourceRevision'],'rubricRevision'=>$view['source']['rubricRevision'],
        'commandId'=>'fixture-command-'.(++$sequence),'payload'=>$payload]);
};
$partial=$send('grade.save',['items'=>['concept'=>[]]]);check($partial['gradeDraft']['grade']['total']===null,'Unmarked is null, not zero.');
rejects(fn()=>$send('grade.confirm'),'Incomplete grade cannot confirm.');
$draft=$send('grade.save',['items'=>['concept'=>['level'=>'L1','evidence'=>'원문에서 확인']]]);
$confirmed=$send('grade.confirm');check($confirmed['confirmedGrade']['grade']['total']===2,'Teacher can grade without AI.');
$oldDraft=$confirmed['gradeDraft'];$proposal=$send('grade.ai');check($proposal['gradeDraft']===$oldDraft,'AI proposal does not overwrite teacher draft.');
$note=$send('output.save',['kind'=>'note','body'=>'관찰한 활동 근거에 한정한 특기사항']);
$note=$send('output.approve',['kind'=>'note','outputRevision'=>$note['outputs']['note']['draft']['revision']]);
check(isset($note['outputs']['note']['approved'])&&!isset($note['outputs']['feedback']),'Note is independent from feedback.');
$report=$send('output.save',['kind'=>'report','body'=>'승인 특기사항만 포함한 보고서','include'=>['note']]);
check(!isset($report['outputs']['report']['approved']),'Saving a report does not approve it.');
$report=$send('output.approve',['kind'=>'report','outputRevision'=>$report['outputs']['report']['draft']['revision']]);
$published=$send('publication.save',['fields'=>['report']]);
$own=$service->read(20,$context);check(isset($own['publication']['report'])&&!isset($own['publication']['score'])&&!isset($own['source']),'Only selected publication fields reach the student.');
rejects(fn()=>$service->read(21,$context),'Other student cannot read.',403);
$before=$own['publication'];$send('output.save',['kind'=>'report','body'=>'아직 승인하지 않은 새 보고서']);
check($service->read(20,$context)['publication']===$before,'Editing does not replace publication snapshot.');
$feedback=$send('output.generate',['kind'=>'feedback']);check($feedback['outputs']['feedback']['draft']['origin']==='ai'&&!isset($feedback['outputs']['feedback']['approved']),'Generated feedback stays a draft.');
rejects(fn()=>$send('output.generate',['kind'=>'feedback']),'Generation does not overwrite existing draft.',409);
rejects(fn()=>$send('publication.save',['fields'=>['feedback']]),'Unapproved feedback cannot publish.',409);
$beforeCount=count($store->history);$read=$service->read(10,$context);
$idempotent=['action'=>'task.confirm','context'=>$context,'expectedRevision'=>$read['revision'],'sourceRevision'=>'source-1','rubricRevision'=>'r1','commandId'=>'same-command-id','payload'=>['note'=>'교사 직접 검토']];
$service->execute(10,$idempotent);$service->execute(10,$idempotent);check(count($store->history)===$beforeCount+1,'Same request is idempotent.');
$changed=$idempotent;$changed['payload']['note']='다른 내용';rejects(fn()=>$service->execute(10,$changed),'A request ID cannot be reused for another payload.',409);
$revision='source-2';rejects(fn()=>$send('grade.confirm'),'Changed source invalidates saved draft.',409);
rejects(fn()=>$service->execute(10,$idempotent),'Replay revalidates the current source version.',409);
$allowed=false;rejects(fn()=>$service->read(10,$context),'Read rechecks permission.',403);$allowed=true;
$allowed=false;rejects(fn()=>$service->execute(10,$idempotent),'Replay revalidates permission.',403);$allowed=true;
$revokeDuringAI=true;$before=count($store->history);rejects(fn()=>$send('task.review'),'Permission is checked after AI.',403);check(count($store->history)===$before,'Revoked AI work is not saved.');$allowed=true;$revokeDuringAI=false;
$revision='source-1';$current=$service->read(10,$context);
$bulk=$service->execute(10,['action'=>'bulk','commandId'=>'bulk-request-1','payload'=>['action'=>'output.generate','kind'=>'note','items'=>[
    ['context'=>$context,'expectedRevision'=>$current['revision'],'sourceRevision'=>'source-1','rubricRevision'=>'r1','payload'=>[]],
    ['context'=>$context+[],'expectedRevision'=>$current['revision'],'sourceRevision'=>'source-1','rubricRevision'=>'r1','payload'=>[]],
    ['context'=>array_replace($context,['student'=>21]),'expectedRevision'=>0,'sourceRevision'=>'source-1','rubricRevision'=>'r1','payload'=>[]],
]]]);check($bulk['failed']===2&&$bulk['skipped']===1,'Bulk reports per-student failure and duplicate skip without overwriting.');
$registry->register('native',static fn(int $a,array $c,string $o):array=>['teacher'=>true,'gradingMode'=>'native','sourceRevision'=>'n1','rubricRevision'=>'r1','rubric'=>$rubric,
    'evidence'=>['original'=>'원본'],'metadata'=>[],'confirmedGrade'=>['grade'=>['total'=>1,'maximum'=>2,'items'=>[]],'revision'=>'native-confirmed-9']]);
$native=['source'=>'native','evaluation'=>'3','assignment'=>'3','student'=>20];
$nativeDraft=$send('grade.save',['items'=>['concept'=>['level'=>'L1','evidence'=>'교사 초안 근거']]],$native);
check($nativeDraft['gradeDraft']['grade']['total']===2&&$nativeDraft['confirmedGrade']['grade']['total']===1,'Native draft storage cannot change the official native grade.');
rejects(fn()=>$send('grade.confirm',[],$native),'Native confirmation remains owned by the tool.',409);
$doc=$send('output.save',['kind'=>'report','body'=>'원본 확정 점수를 사용한 보고서'],$native);check($doc['outputs']['report']['draft']['gradeRevision']==='native-confirmed-9','Native confirmed grade can generate independent documents.');
$fixedRubric=['version'=>'f1','criteria'=>[['id'=>'engine','title'=>'실행','maximum'=>10,'rule'=>'range','step'=>1,'required'=>true,'evidenceRequired'=>true]]];
$registry->register('fixed',static fn(int $a,array $c,string $o):array=>['teacher'=>true,'sourceRevision'=>'f1','rubricRevision'=>'f1','rubric'=>$fixedRubric,
    'fixedScores'=>['engine'=>['score'=>7,'evidence'=>'실제 엔진 결과','source'=>'engine']],'evidence'=>[],'metadata'=>[]]);
$fixed=['source'=>'fixed','evaluation'=>'4','assignment'=>'4','student'=>20];rejects(fn()=>$send('grade.save',['items'=>['engine'=>['score'=>9,'evidence'=>'임의 점수']]],$fixed),'Engine score cannot be changed.');
$saved=$send('grade.save',['items'=>[]],$fixed);$saved=$send('grade.confirm',[],$fixed);check($saved['confirmedGrade']['grade']['total']===7&&$saved['confirmedGrade']['grade']['items'][0]['source']==='engine','Engine score/evidence survive teacher confirmation.');
$more=array_replace($context,['student'=>22]);$send('grade.save',['items'=>['concept'=>['level'=>'L1','evidence'=>'학생 22 원문']]],$more);$send('grade.confirm',[],$more);
$moreView=$service->read(10,$more);
$mixed=$service->execute(10,['action'=>'bulk','commandId'=>'mixed-bulk-command','payload'=>['action'=>'output.generate','kind'=>'feedback','items'=>[
    ['context'=>$more,'expectedRevision'=>$moreView['revision'],'sourceRevision'=>'source-1','rubricRevision'=>'r1'],
    ['context'=>array_replace($context,['student'=>23]),'expectedRevision'=>0,'sourceRevision'=>'source-1','rubricRevision'=>'r1'],
    ['context'=>$more,'expectedRevision'=>$moreView['revision'],'sourceRevision'=>'source-1','rubricRevision'=>'r1'],
]]]);check($mixed['success']===1&&$mixed['failed']===1&&$mixed['skipped']===1,'Mixed bulk records success/failure/skip independently.');
check(isset($service->read(10,$more)['outputs']['feedback']['draft'])&&!isset($service->read(10,$more)['outputs']['note']),'Bulk creates only the selected document kind.');
$send('publication.save',['revoke'=>true]);$own=$service->read(20,$context);check($own['recordExists']&&$own['publicationManaged']&&$own['publication']===null,'Explicit revocation suppresses legacy fallback without leaking drafts.');
$registry->register('frozen',static fn(int $a,array $c,string $o):array=>['teacher'=>true,'sourceRevision'=>'frozen1','rubricRevision'=>'r1','rubric'=>$rubric,'rubricLocked'=>true,'evidence'=>[],'metadata'=>[]]);
$frozen=['source'=>'frozen','evaluation'=>'5','assignment'=>'5','student'=>0];rejects(fn()=>$send('rubric.save',['rubric'=>$rubric],$frozen),'A deployment rubric cannot be edited.',409);
$seenScopes=[];$documentPermissions=['feedback'];$batchAuthorizations=0;
$registry->register('scoped',static function(int $a,array $c,string $o)use($rubric,&$seenScopes,&$documentPermissions,&$batchAuthorizations):array{
    if($o==='publication.read.batch'){++$batchAuthorizations;return ['teacher'=>false,'authorizedContexts'=>$c['publicationContexts']];}
    $seenScopes[]=$c;
    if(str_starts_with($o,'output.')&&!in_array($c['outputKind']??null,$documentPermissions,true)){throw new DomainException('document scope denied',403);}
    if($o==='publication.save'&&array_diff($c['publicationFields']??[],['score'])){throw new DomainException('publication field denied',403);}
    return ['teacher'=>$a===10,'gradingMode'=>'native','sourceRevision'=>'scoped1','rubricRevision'=>'r1','rubric'=>$rubric,'evidence'=>[],
        'confirmedGrade'=>['grade'=>['total'=>0,'maximum'=>2,'items'=>[]],'revision'=>'native-zero']];
});
$scoped=['source'=>'scoped','evaluation'=>'7','assignment'=>'7','student'=>20];
$scopedDoc=$send('output.save',['kind'=>'feedback','body'=>'허용한 피드백 초안'],$scoped);
check(!isset($scopedDoc['context']['outputKind'])&&end($seenScopes)['outputKind']==='feedback','Verified hints reach initial/final authorization without entering the context key.');
rejects(fn()=>$send('output.save',['kind'=>'note','body'=>'허용하지 않은 특기사항'],$scoped+['outputKind'=>'feedback']),'Caller cannot spoof document authorization hints.',403);
rejects(fn()=>$send('publication.save',['fields'=>['note']],$scoped),'Publication permission follows selected fields.',403);
$send('publication.save',['fields'=>['score']],$scoped);$beforeReads=$store->batchReads;
$batch=$service->publishedResults(20,[$scoped,$scoped]);
check(count($batch)===2&&$batch[0]['publication']['score']['total']===0&&$batch[0]['publicationManaged'],'Batch preserves explicit zero and input order.');
check($store->batchReads===$beforeReads+1&&$batchAuthorizations===1,'A batch uses one source authorization and one repository read.');
check(!isset($batch[0]['source'])&&!isset($batch[0]['outputs']),'Batch projection contains no private draft or source evidence.');
rejects(fn()=>$service->publishedResults(21,[$scoped]),'Batch cannot read another student.',403);
rejects(fn()=>$service->publishedResults(20,array_fill(0,101,$scoped)),'Batch bound is enforced.',403);
$send('publication.save',['revoke'=>true],$scoped);$batch=$service->publishedResults(20,[$scoped]);
check($batch[0]['publicationManaged']&&$batch[0]['publication']===null&&!$batch[0]['published'],'Batch preserves managed revocation.');
require $base.'/src/AddonApi/V1/AddonAssessmentWorkflowGatewayV1.php';
require $base.'/src/AddonApi/V1/AddonAssessmentWorkflowCommandGatewayV1.php';
require $base.'/src/Kernel/Addon/AddonAssessmentWorkflowGateway.php';
$gateway=new \CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway('scoped',$service);
$projection=$gateway->publishedResult(20,$scoped);check(array_keys($projection)===['publicationManaged','publication','published'],'Single public gateway exposes only the publication projection.');
rejects(fn()=>$gateway->publishedResults(20,[$context]),'Gateway rejects another addon source.',403);
$large=[];for($i=0;$i<400;$i++){$large[]=['id'=>'native-'.$i,'title'=>'원본 기준 '.$i,'maximum'=>1,'rule'=>'range','step'=>1];}
check(count(\CodingPanda\OjPlatform\Shared\Assessment\RubricGrading::definition(['criteria'=>$large])['criteria'])===400,'Native 400-binding rubrics are preserved.');
$publicSubmission=['responses'=>[['label'=>'판단 근거','answer'=>'학생이 직접 작성한 제출 원문']]];
$reportSourceRevision='report-source-1';$reportKinds=['feedback','note','report'];$canPublish=true;
$reportMetadata=['title'=>'저작권 평가','studentName'=>'김서윤','worksheetTitle'=>'저작권 보호하기'];
$registry->register('report-fixture',static function(int $actor,array $context,string $operation)use($rubric,&$publicSubmission,&$reportSourceRevision,&$reportKinds,&$canPublish,&$reportMetadata):array {
    if($actor!==10&&($actor!==$context['student']||$operation!=='read'))throw new DomainException('denied',403);
    return ['teacher'=>$actor===10,'sourceRevision'=>$reportSourceRevision,'rubricRevision'=>'r1','rubric'=>$rubric,
        'evidence'=>['teacherMemo'=>'비공개 교사 메모','answer'=>'원본 근거'],'submission'=>$publicSubmission,
        'metadata'=>$reportMetadata+['allowedOutputKinds'=>$reportKinds,'canPublish'=>$canPublish]];
});
$reportContext=['source'=>'report-fixture','evaluation'=>'8','assignment'=>'8','student'=>20];
$send('grade.save',['items'=>['concept'=>['level'=>'L1','evidence'=>'원문 확인']]],$reportContext);$send('grade.confirm',[],$reportContext);
$attachment=$send('output.save',['kind'=>'report','body'=>'학생별 보고서','includeSubmission'=>true],$reportContext);
check($attachment['outputs']['report']['draft']['submissionSnapshot']['payload']===$publicSubmission,'Only explicit public student submission is captured.');
check(!str_contains(json_encode($attachment['outputs']['report']['draft']),'비공개 교사 메모'),'Teacher evidence is not copied into a submission attachment.');
$attachment=$send('output.approve',['kind'=>'report','outputRevision'=>$attachment['outputs']['report']['draft']['revision']],$reportContext);
$attachment=$send('publication.save',['fields'=>['report']],$reportContext);
check($attachment['publication']['report']['submissionSnapshot']===$attachment['outputs']['report']['approved']['submissionSnapshot'],'Approval/publication preserve the same submission snapshot.');
$export=$service->reportSnapshot(20,$reportContext,'published');
check($export['report']['includeSubmission']&&$export['studentName']==='김서윤'&&$export['version']==='published','Student export reads the published snapshot.');
rejects(fn()=>$service->reportSnapshot(20,$reportContext,'draft'),'Student cannot export a teacher draft.',403);
rejects(fn()=>$service->reportSnapshot(21,$reportContext,'published'),'Student export checks the actor.',403);
$reportMetadata=['title'=>'바뀐 평가명','studentName'=>'바뀐 이름','worksheetTitle'=>'바뀐 활동지'];$reportSourceRevision='report-source-2';
$publicSubmission=['responses'=>[['answer'=>'다음 판의 학생 원문']]];
$export=$service->reportSnapshot(20,$reportContext,'published');
check($export['studentName']==='김서윤'&&$export['title']==='저작권 평가'&&$export['report']['submissionSnapshot']['payload']['responses'][0]['answer']==='학생이 직접 작성한 제출 원문','Published metadata and submission are immutable after current source changes.');
$reportKinds=['feedback'];
check(!isset($service->read(10,$reportContext)['outputs']['report'])&&!isset($service->read(10,$reportContext)['publication']['report']),'Teacher reads filter unavailable document kinds.');
rejects(fn()=>$service->reportSnapshot(10,$reportContext),'Teacher export requires report permission.',403);
$canPublish=false;rejects(fn()=>$send('publication.save',['revoke'=>true],$reportContext),'Publication capability is independent.',403);
$reportKinds=['feedback','note','report'];$canPublish=true;$reportSourceRevision='report-source-1';
$without=$send('output.save',['kind'=>'report','body'=>'첨부 없는 새 초안','includeSubmission'=>false],$reportContext);
check(!$without['outputs']['report']['draft']['includeSubmission']&&!isset($without['outputs']['report']['draft']['submissionSnapshot']),'Opt-out creates no attachment.');
check(isset($without['outputs']['report']['approved']['submissionSnapshot'])&&isset($without['publication']['report']['submissionSnapshot']),'A new opt-out draft preserves old approved/published attachments.');
$publicSubmission=null;rejects(fn()=>$send('output.save',['kind'=>'report','body'=>'없는 제출물','includeSubmission'=>true],$reportContext),'Missing student work is not substituted with teacher evidence.');
rejects(fn()=>$send('output.save',['kind'=>'report','body'=>'잘못된 옵션','includeSubmission'=>'yes'],$reportContext),'Submission option must be a boolean.');
$publicSubmission=['answer'=>str_repeat('x',2097153)];rejects(fn()=>$send('output.save',['kind'=>'report','body'=>'너무 큰 첨부','includeSubmission'=>true],$reportContext),'Attachment bound is enforced.');
$publicSubmission=['answer'=>'원문'];$reportGateway=new \CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway('report-fixture',$service);
check($reportGateway->read(10,$reportContext)['context']===$reportContext,'Native screens can read through the source-bound command gateway.');
rejects(fn()=>$reportGateway->read(10,$scoped),'Command gateway rejects another source.',403);
$beforeHistory=count($store->history);rejects(fn()=>$reportGateway->execute(10,['action'=>'bulk','payload'=>['items'=>[['context'=>$reportContext],['context'=>$scoped]]]]),'Mixed-source bulk is rejected before mutation.',403);
check(count($store->history)===$beforeHistory,'Rejected cross-source bulk has no partial side effects.');
$reportMetadata+=['canGrade'=>false,'canReadGrading'=>false,'canReadSubmission'=>false];
$restricted=$service->read(10,$reportContext);
check(array_intersect_key($restricted,array_flip(['gradeDraft','gradeProposal','taskReview','definition']))===[]&&$restricted['source']['rubric']===[]&&$restricted['source']['evidence']===[],'Report-only reads exclude private grading inputs and criteria.');
check(array_keys($restricted['confirmedGrade']['grade'])===['total','maximum'],'Report-only reads keep only the confirmed numeric summary.');
check(!isset($restricted['outputs']['report']['approved']['submissionSnapshot'])&&$restricted['outputs']['report']['approved']['attachmentRestricted'],'Report-only reads do not expose a previously attached original.');
rejects(fn()=>$service->reportSnapshot(10,$reportContext,'approved'),'A teacher without original access cannot export an attached historical report.',403);
check(isset($service->reportSnapshot(20,$reportContext,'published')['report']['submissionSnapshot']),'The student retains the selected own published attachment.');
rejects(fn()=>$send('grade.save',['items'=>[]],$reportContext),'Report permission does not grant teacher grading.',403);
rejects(fn()=>$send('output.save',['kind'=>'report','body'=>'첨부 제한','includeSubmission'=>true],$reportContext),'Report permission does not grant raw submission inclusion.',403);
$send('publication.save',['revoke'=>true],$reportContext);rejects(fn()=>$reportGateway->reportSnapshot(20,$reportContext,'published'),'Revoked reports cannot be exported.',404);
$reportMetadata=['title'=>'종합 평가','studentName'=>'학생','canReadSubmission'=>true];
$note=$send('output.save',['kind'=>'note','body'=>'민감한 교사 관찰 내용'],$reportContext);
$send('output.approve',['kind'=>'note','outputRevision'=>$note['outputs']['note']['draft']['revision']],$reportContext);
$composite=$send('output.save',['kind'=>'report','body'=>'민감한 교사 관찰 내용을 포함한 보고서','include'=>['note']],$reportContext);
$send('output.approve',['kind'=>'report','outputRevision'=>$composite['outputs']['report']['draft']['revision']],$reportContext);
$send('publication.save',['fields'=>['report']],$reportContext);
$reportKinds=['report'];$restricted=$service->read(10,$reportContext);
check(empty($restricted['outputs']['report'])&&!isset($restricted['publication']['report']),'Composite report bodies inherit the access requirements of included notes.');
rejects(fn()=>$service->reportSnapshot(10,$reportContext,'approved'),'Restricted composite approved PDF is denied.',403);
rejects(fn()=>$service->reportSnapshot(10,$reportContext,'published'),'Restricted composite published PDF is denied.',403);
check(str_contains($service->reportSnapshot(20,$reportContext,'published')['report']['body'],'교사 관찰'),'An own explicitly published report remains visible to its student.');
$clean=$send('output.save',['kind'=>'report','body'=>'제한된 자료를 포함하지 않는 새 보고서','include'=>[]],$reportContext);
check($clean['outputs']['report']['draft']['includes']===[]&&!isset($clean['outputs']['report']['approved']),'A report-only teacher can write a clean new draft without exposing historical included notes.');

$measurement=[['key'=>'effectiveCpm','label'=>'유효 CPM','value'=>0,'unit'=>'CPM','precision'=>1,'state'=>'measured','attempt'=>2,'version'=>'typing-verified-v5'],
    ['key'=>'inputAccuracy','label'=>'입력 정확도','value'=>null,'unit'=>'%','precision'=>2,'state'=>'unmeasured','attempt'=>null,'version'=>null]];
$learnerMeasurements=true;$canReadMeasurements=true;
$registry->register('measurements',function(int $actor,array $ctx,string $operation)use(&$measurement,&$learnerMeasurements,&$canReadMeasurements):array{
    if($actor!==10&&($actor!==$ctx['student']||$operation!=='read')){throw new DomainException('denied',403);}
    $source=['teacher'=>$actor===10,'sourceRevision'=>'m1','rubricRevision'=>'r1','rubric'=>[],
        'evidence'=>['privateTeacherNote'=>'교사만 보는 내용'],'summaryMetrics'=>$measurement,'metadata'=>['canReadGrading'=>$canReadMeasurements]];
    if($learnerMeasurements){$source['learnerSummaryMetrics']=$measurement;}
    return $source;
});
$metricContext=['source'=>'measurements','evaluation'=>'1','assignment'=>'1','student'=>20];
$storedBefore=$store->states;
$teacherMetric=$service->read(10,$metricContext);check($teacherMetric['source']['summaryMetrics'][0]['value']===0,'Measured zero is preserved separately from missing.');
$ownMetric=$service->read(20,$metricContext);check($ownMetric['summaryMetrics'][1]['value']===null&&$ownMetric['summaryMetrics'][1]['state']==='unmeasured','Missing is explicitly unmeasured, not zero.');
check(!isset($ownMetric['source'])&&!isset($ownMetric['outputs'])&&!isset($ownMetric['gradeDraft'])&&!isset($ownMetric['publication']['score']),'Own native measurements do not expose teacher source, drafts or unpublished scores.');
check($store->states===$storedBefore,'Reading native measurements never rewrites stored approvals, publications or attachments.');
rejects(fn()=>$service->read(21,$metricContext),'Peer cannot read measurements.',403);
$canReadMeasurements=false;check($service->read(10,$metricContext)['source']['summaryMetrics']===[],'Report-only teacher cannot read raw measurements.');$canReadMeasurements=true;
$learnerMeasurements=false;check(!array_key_exists('summaryMetrics',$service->read(20,$metricContext)),'Teacher metrics do not imply student disclosure.');$learnerMeasurements=true;
$measurement[0]['value']=INF;rejects(fn()=>$service->read(10,$metricContext),'Nonfinite measurements are rejected.');$measurement[0]['value']=0;
$measurement[0]['teacherNote']='private';rejects(fn()=>$service->read(20,$metricContext),'Extra private fields never cross the metric contract.');unset($measurement[0]['teacherNote']);

echo json_encode(['checks'=>$checks,'passed'=>true,'sourceAuthorizationCalls'=>$calls,'historyEvents'=>count($store->history),'limits'=>'Pure service fixture; no live WordPress/AI/OJ or database concurrency execution.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
