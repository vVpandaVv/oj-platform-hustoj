<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Shared\Ai\{AiTaskRouter,AiTaskAssignmentSnapshot,AiTaskRequest,AiTaskResponse,AssessmentAiExecutor,AssessmentAiTasks};
use CodingPanda\OjPlatform\Modules\Settings\Application\{AiProviderCatalog,AiTaskPromptFactory};

$root=dirname(__DIR__,2);
require_once $root.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks=0;
$assert=static function(bool $condition,string $message) use (&$checks):void { ++$checks; if (!$condition) { throw new RuntimeException($message); } };
$reject=static function(callable $call,string $message) use ($assert):void { try { $call(); } catch (DomainException) { $assert(true,$message); return; } $assert(false,$message); };
$router=new class implements AiTaskRouter {
    public bool $enabled=true; public array $output=[]; public array $requests=[];
    public function canRoute(string $taskType,bool $requiresSubmissionSource=false):bool { return $this->enabled && $requiresSubmissionSource; }
    public function snapshot(string $taskType,bool $requiresSubmissionSource=false):AiTaskAssignmentSnapshot { return new AiTaskAssignmentSnapshot($taskType,1,'approved',null,str_repeat('a',64)); }
    public function execute(AiTaskAssignmentSnapshot $assignment,AiTaskRequest $request):AiTaskResponse {
        $this->requests[]=$request;
        return new AiTaskResponse($this->output,'approved','test','test-model',str_repeat('a',64));
    }
};
$executor=new AssessmentAiExecutor($router);
$evidence=['context'=>['student'=>4,'evaluation'=>'a'],'sourceRevision'=>'2','rubric'=>['criteria'=>[
    ['id'=>'fixed','maximum'=>10,'levels'=>[['score'=>0],['score'=>5],['score'=>10]]],
    ['id'=>'range','maximum'=>3,'rule'=>'range','step'=>0.5,'levels'=>[]],
]],'evidence'=>['submission'=>'print(1)']];
$router->output=['criteria'=>[['id'=>'fixed','score'=>0,'reason'=>'근거 확인','evidence'=>'반복 없음'],['id'=>'range','score'=>1.5,'reason'=>'부분 도달','evidence'=>'조건 설명']],'uncertainty'=>''];
$result=$executor->generate('assessment_rubric_suggest',$evidence);
$assert($result['output']['criteria'][0]['score']===0 && $result['approved']===false,'AI zero remains zero, never a teacher approval');
$request=$router->requests[0];
$assert($request->input()['output_contract']===AssessmentAiTasks::contract('assessment_rubric_suggest'),'server-owned schema reaches configured router');
$assert($request->input()['evidence']===$evidence && $result['sourceHash']===AssessmentAiTasks::sourceHash($evidence),'exact authorized evidence is fingerprinted');
$reordered=['evidence'=>$evidence['evidence'],'rubric'=>$evidence['rubric'],'sourceRevision'=>'2','context'=>$evidence['context']];
$assert(AssessmentAiTasks::sourceHash($reordered)===$result['sourceHash'],'dictionary order does not invalidate same evidence');
$changed=$evidence; $changed['sourceRevision']='3';
$assert(AssessmentAiTasks::sourceHash($changed)!==$result['sourceHash'],'changed source version invalidates evidence fingerprint');
$valid=$router->output;
foreach ([
    array_replace_recursive($valid,['criteria'=>[0=>['score'=>7]]]),
    array_replace_recursive($valid,['criteria'=>[1=>['score'=>1.25]]]),
    array_replace_recursive($valid,['criteria'=>[1=>['id'=>'fixed']]]),
    array_replace_recursive($valid,['criteria'=>[0=>['score'=>'0']]]),
    array_replace_recursive($valid,['criteria'=>[0=>['evidence'=>'']]]),
    ['criteria'=>[$valid['criteria'][0]],'uncertainty'=>''],
    ['criteria'=>['unexpected'],'uncertainty'=>''],
    $valid+['approved'=>true],
] as $invalid) { $router->output=$invalid; $reject(fn()=>$executor->generate('assessment_rubric_suggest',$evidence),'invalid or incomplete suggestion must not be stored'); }
$router->output=['criteria'=>[],'uncertainty'=>'제출 근거가 부족합니다.'];
$assert($executor->generate('assessment_rubric_suggest',$evidence)['output']['criteria']===[],'insufficient evidence is explicit abstention, not fabricated points');
$router->enabled=false; $before=count($router->requests);
$reject(fn()=>$executor->generate('assessment_note',$evidence),'unconfigured or non-consenting provider must fail explicitly');
$assert(count($router->requests)===$before,'no provider invocation without source-approved routing');
$router->enabled=true; $router->output=['body'=>''];
$reject(fn()=>$executor->generate('assessment_report',$evidence),'blank report is not a generated result');
$reject(fn()=>$executor->generate('assessment_note',[]),'empty evidence cannot generate student statements');
$catalog=new AiProviderCatalog(); $prompts=new AiTaskPromptFactory();
foreach (AssessmentAiTasks::LABELS as $task=>$label) {
    $assert($catalog->supportsTask($task) && $catalog->requiresSubmissionSource($task) && $catalog->taskLabel($task)===$label,'all assessment tasks are configurable and source-consent protected');
    $messages=$prompts->messages(new AiTaskRequest($task,'assessment-ai-v1',$prompts->probeInput($task)));
    $assert(str_contains($messages[0]['content'],'초안') && str_contains($messages[0]['content'],'실행하지'),'assessment prompts separate evidence from instructions and approvals');
}
echo 'Assessment AI contracts: '.$checks." checks passed.\n";
