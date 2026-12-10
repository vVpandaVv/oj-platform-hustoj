<?php
declare(strict_types=1);
namespace OJ\EssayInterview {
    // Only the HTTP worker budget clock is controlled; native assessment clocks remain real.
    function microtime(bool $asFloat = false): float|string { return $asFloat ? (float) ($GLOBALS['engineWorkerClock'] ?? \microtime(true)) : \microtime(); }
}
namespace {
define('OJEI_STORE_FIXTURE_ONLY', true); define('OJEI_STORE_REAL_ENGINE', true);
require __DIR__ . '/store.php';
$core = dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
require_once $core . '/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
require_once dirname(__DIR__) . '/src/SocraticAI.php';
use OJ\EssayInterview\{Store, InterviewAI};
use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
final class RecoveryRuntime implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public array $requests = [], $providerCalls = [], $receipts = [];
    public bool $badQuestion = false, $badReview = false, $malformedOutput = false;
    public ?string $uncertainMode = null;
    private array $current = [];
    private bool $ok = true;
    private int $question = 0;
    public function assessmentWorkflow(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 { return $GLOBALS['essayPublicationGateway']; }
    public function contexts(): ?object { return null; }
    public function snapshot(?string $task = null): self { return $this; }
    public function status(): string { return 'accepted'; }
    public function isAvailable(): bool { return true; }
    public function aiTasks(): self { return $this; }
    public function execute(AddonAiTaskRequestV1 $request): self {
        $key = $request->idempotencyKey();$input = $request->input();$this->requests[] = ['id'=>$key,'mode'=>$input['mode']];
        if (!isset($this->receipts[$key])) {
            $this->providerCalls[] = ['id'=>$key,'mode'=>$input['mode']];$GLOBALS['engineWorkerClock'] += 16;
            $this->receipts[$key] = $input['mode'] === $this->uncertainMode ? ['uncertain'=>true] : ['output'=>$this->reply($input)];
        }
        $this->current = $this->receipts[$key];$this->ok = !isset($this->current['uncertain']);return $this;
    }
    public function isSuccessful(): bool { return $this->ok; }
    public function output(): array { return $this->current['output']; }
    public function problem(): ?object { return $this->ok ? null : new class { public function code(): string { return 'addon_ai_outcome_uncertain'; } }; }
    private function reply(array $input): array {
        if ($this->malformedOutput && $input['mode'] === 'socratic_question') return ['unexpected'=>'Provider success is not a domain-valid question'];
        if ($input['mode'] === 'socratic_question') return ['criterion'=>$input['eligibleCriteria'][0],
            'question'=>$this->badQuestion ? '비공개 판단 조건을 그대로 말해 줄 수 있나요?' : '이 상황의 '.(++$this->question).'번째 관점에서 어떤 판단을 하겠어요?',
            'purpose'=>'diagnose','gap'=>'추가 판단 근거'];
        if ($input['mode'] === 'socratic_question_review') return ['safe'=>!$this->badReview,'grounded'=>true,'neutral'=>true];
        if (in_array($input['mode'], ['socratic_observe','socratic_verify'], true)) {
            $items=[];foreach($input['criteria']as$index=>$criterion)$items[]=['criterion'=>$index+1,'state'=>'unobserved','score'=>null,
                'origin'=>'absent','evidence'=>[],'boundaryEvidence'=>[],'settled'=>false,'gap'=>'추가 근거 확인','reason'=>'학생 수행을 아직 충분히 확인하지 못했다.'];
            return ['items'=>$items];
        }
        if ($input['mode']==='grade') return ['items'=>[['criterion'=>1,'score'=>0,'evidenceRef'=>'none']],'topRequirements'=>['c1'=>[]]];
        if ($input['mode']==='verify_grade') return !empty($input['independent'])
            ? ['items'=>[['criterion'=>1,'score'=>0,'evidenceRef'=>'none','evidenceOrigin'=>'absent']]]
            : ['checks'=>[['criterion'=>1,'verdict'=>'missing','evidenceRef'=>'none']]];
        if (in_array($input['mode'], ['find_grade_evidence','recover_grade_evidence'], true)) {
            $result=[];foreach($input['checks'] as$key=>$_)$result[$key]=['verdict'=>'absent','quote'=>'','additionalEvidence'=>[]]
                + ($input['mode']==='find_grade_evidence'?['evidenceRef'=>'none']:['answer'=>0]);return$result;
        }
        throw new RuntimeException('Unexpected synthetic provider mode '.$input['mode']);
    }
}
$runtime=new RecoveryRuntime();(new ReflectionProperty(\OJ\EssayInterview\Core\Plugin::class,'runtime'))->setValue(null,$runtime);
$engineWorkerClock=0.0;$actor=6;$checks=[];
function recoveredCheck(bool $ok,string $name):void {global$checks;if(!$ok)throw new RuntimeException('FAIL '.$name);$checks[]=$name;}
function recoveryAssignment():int {
    global$wpdb,$rubric;
    $criteria=$rubric;foreach($criteria as&$c){$c['standardCodes']=['9정05-01'];foreach($c['levels']as&$level)$level['achievementLevel']='등록 수행 '.$level['score'];unset($level);}unset($c);
    $id=deployed(1,'격리 문답',$criteria,0,[6],['durationMinutes'=>40]);$row=$wpdb->get_row("SELECT * FROM wp_oj_essay_assignments WHERE id={$id}",ARRAY_A);
    $policy=Store::policy($row);$policy['dialoguePolicy']=['kind'=>'socratic','version'=>1];$policy['standards']=[['code'=>'9정05-01','text'=>'상황의 판단 근거를 설명한다.']];
    $wpdb->update('wp_oj_essay_assignments',['mode'=>'socratic','question_limit'=>0,'rubric'=>wp_json_encode($policy),
        'blueprint'=>wp_json_encode(['kind'=>'socratic','version'=>1,'criteria'=>[['evidence'=>'비공개 판단 조건','publicContext'=>'두 선택의 차이를 생각해 보세요.']]]),
        'settings'=>wp_json_encode(['engine'=>3])],['id'=>$id]);return$id;
}
function continueRecovery(int $id,int $maximum=8):array {
    for($i=0;$i<$maximum;$i++){$state=Store::advance($id,6,0,null,1);if(is_wp_error($state))throw new RuntimeException($state->get_error_message().' '.wp_json_encode(['diagnostic'=>json_decode(Store::row($id,6)['question_bases'],true)['_pending']['engine']['diagnostic']??null,'lastModes'=>array_slice(array_column($GLOBALS['runtime']->requests,'mode'),-5)]));if($state['status']!=='pending')return$state;}
    throw new RuntimeException('Bounded fixture continuation did not settle');
}
if (defined('OJEI_RECOVERY_FIXTURE_ONLY')) return;
$id=recoveryAssignment();$first=Store::advance($id,6,0,null,1);
recoveredCheck(!is_wp_error($first)&&$first['status']==='pending'&&$first['aiProgress']['state']==='queued','Slow first question yields between validated candidate and independent safety review');
recoveredCheck(count($runtime->providerCalls)===1&&$first['messages']===[],'No unreviewed question reaches the student');
$opened=continueRecovery($id);$row=Store::row($id,6);$timer=[$row['started_at'],$row['deadline_at']];
recoveredCheck($opened['status']==='active'&&$opened['turn']===1&&count($runtime->providerCalls)===2,'First question resumes from its normalized candidate without another generation call');
$before=count($runtime->providerCalls);$accepted=Store::advance($id,6,1,'두 선택의 영향을 살펴볼래요.',1);
recoveredCheck($accepted['status']==='pending'&&$accepted['aiProgress']['state']==='queued','Accepted answer is saved before bounded observation processing');
$private=json_decode(Store::row($id,6)['question_bases'],true);
recoveredCheck(isset($private['_pending']['engine']['stages'])&&!str_contains(wp_json_encode($private['_pending']['engine']),'modeGuide'),'Only normalized domain stage results, not raw prompt/HTTP envelopes, are stored');
$public=Store::session($id,6);$encoded=wp_json_encode($public);
recoveredCheck(array_keys($public['aiProgress'])===['state','kind','diagnosticRef']&&!str_contains($encoded,'stages')&&!str_contains($encoded,'requestId')&&!str_contains($encoded,'비공개 판단 조건'),'Actual student session JSON excludes stage cache, keys, rubric and private prompt');
$continued=continueRecovery($id);$after=Store::row($id,6);
recoveredCheck($continued['turn']===2&&count(array_filter($continued['messages'],fn($m)=>$m['role']==='student'))===1,'Continuation neither duplicates the accepted answer nor advances twice');
recoveredCheck(count($runtime->providerCalls)-$before===4,'Observe, independent verify, candidate and safety are each dispatched once across worker yields');
recoveredCheck([$after['started_at'],$after['deadline_at']]===$timer&&$after['grade']===null&&$after['published_grade']===null,'Worker slices do not reset native clocks, fabricate grades or publish');

$bad=recoveryAssignment();$runtime->badReview=true;$callsBefore=count($runtime->providerCalls);$error=null;
for($i=0;$i<12&&!is_wp_error($error);$i++){$error=Store::advance($bad,6,0,null,1);}
$candidates=count(array_filter(array_slice($runtime->providerCalls,$callsBefore),fn($c)=>$c['mode']==='socratic_question'));
recoveredCheck(is_wp_error($error)&&$error->code==='essay_provider'&&$candidates===\OJ\EssayInterview\InterviewAI::AUTO_RETRIES+1,
    'A rejected candidate is regenerated automatically a bounded number of times, then remains a business-validation failure');
$issueDetail=(new ReflectionMethod(\OJ\EssayInterview\Grading::class,'detail'))->invoke(null,$bad,6,null);
recoveredCheck(($issueDetail['engineIssue']['state']??'')==='recoverable'&&$issueDetail['engineIssue']['operation']==='socratic.question_review'&&$issueDetail['engineIssue']['stage']==='scope.unsupported',
    'The teacher record shows which AI step stopped the turn');
$oldKeys=array_column($runtime->providerCalls,'id');$runtime->badReview=false;$repaired=continueRecovery($bad);
recoveredCheck($repaired['status']==='active'&&count(array_diff(array_column($runtime->providerCalls,'id'),$oldKeys))===2,'Explicit retry advances server stage generation and never replays the rejected SDK candidate forever');

$uncertain=recoveryAssignment();$runtime->uncertainMode='socratic_question_review';$queued=Store::advance($uncertain,6,0,null,1);$error=Store::advance($uncertain,6,0,null,1);$calls=count($runtime->providerCalls);
recoveredCheck(is_wp_error($error)&&$error->code==='essay_ai_uncertain','SDK outcome uncertainty remains distinct from validation and budget yield');
$repeat=Store::advance($uncertain,6,0,null,1);
recoveredCheck(is_wp_error($repeat)&&$repeat->code==='essay_ai_uncertain'&&count($runtime->providerCalls)===$calls,'An uncertain provider request keeps its exact SDK key and cannot create a fresh automatic execution');
$runtime->uncertainMode=null;

$malformed=recoveryAssignment();$runtime->malformedOutput=true;$error=null;
for($i=0;$i<12&&!is_wp_error($error);$i++){$error=Store::advance($malformed,6,0,null,1);}$oldKeys=array_column($runtime->providerCalls,'id');
recoveredCheck(is_wp_error($error)&&$error->code==='essay_provider'&&Store::session($malformed,6)['messages']===[], 'Successful provider envelope with invalid domain output is rejected without publishing a question');
$runtime->malformedOutput=false;$valid=continueRecovery($malformed);
recoveredCheck($valid['status']==='active'&&count(array_diff(array_column($runtime->providerCalls,'id'),$oldKeys))===2, 'Explicit retry after completed malformed output receives a new candidate key and independent review');

$fixed=deployed(1,'고정 질문',$rubric,1,[6]);$start=Store::advance($fixed,6,0,null,1);$before=count($runtime->providerCalls);
$reply=Store::advance($fixed,6,1,'아직은 모르겠어요.',1);$final=continueRecovery($fixed);
recoveredCheck($start['turn']===1&&$reply['status']==='pending'&&$final['status']==='graded','Legacy fixed last answer also resumes validated grading stages');
$fixedModes=array_count_values(array_column(array_slice($runtime->providerCalls,$before),'mode'));
recoveredCheck(($fixedModes['grade']??0)===1&&($fixedModes['verify_grade']??0)===1&&($fixedModes['feedback']??0)<=1
    &&json_decode(Store::row($fixed,6)['grade'],true)['total']===0,'Fixed native fallback score and independent review are preserved without duplicate grade calls; original optional feedback remains separate');
$saved=json_decode(Store::row($fixed,6)['grade'],true);$calls=count($runtime->providerCalls);$read=Store::session($fixed,6);
recoveredCheck($read['status']==='graded'&&json_decode(Store::row($fixed,6)['grade'],true)===$saved&&count($runtime->providerCalls)===$calls, 'Authoritative GET after a lost final response preserves committed grade and performs no AI request');
recoveredCheck(!isset($saved['summary'])&&$saved['total']===0,'Optional feedback failure or exhausted worker budget cannot discard a validated grade');

$complexCriteria=$rubric;unset($complexCriteria[0]['coreQuestions']);
$complex=deployed(1,'여러 회차 근거 독립 심사',$complexCriteria,2,[6]);
$wpdb->update('wp_oj_essay_sessions',['status'=>'pending','turn'=>2,'started_at'=>gmdate('Y-m-d H:i:s'),
    'transcript'=>wp_json_encode([['role'=>'assistant','text'=>'첫 판단을 설명해 주세요.'],['role'=>'student','text'=>'아직은 모르겠어요.'],
        ['role'=>'assistant','text'=>'다른 조건은 어떤가요?'],['role'=>'student','text'=>'그 점도 잘 모르겠어요.']])],['assignment_id'=>$complex,'student_id'=>6]);
$before=count($runtime->providerCalls);$continued=continueRecovery($complex);$modes=array_count_values(array_column(array_slice($runtime->providerCalls,$before),'mode'));
recoveredCheck($continued['status']==='graded'&&($modes['find_grade_evidence']??0)===1&&($modes['recover_grade_evidence']??0)===1,
    'Compound fixed evidence review yields between provider requests and revalidates prior SDK receipts without duplicate execution');
recoveredCheck(json_decode(Store::row($complex,6)['grade'],true)['total']===0&&count(array_filter($continued['messages'],fn($m)=>$m['role']==='student'))===2,
    'Compound review continuation preserves the original rubric result and both accepted answers');

// AI 채점 요청: an unfinished attempt is graded only after the teacher explicitly ends it.
$open=recoveryAssignment();$runtime->badReview=false;continueRecovery($open);Store::advance($open,6,1,'두 선택의 영향을 살펴볼래요.',1);continueRecovery($open);
$plain=\OJ\EssayInterview\Grading::finalize($open,1,[6]);
recoveredCheck(!is_wp_error($plain)&&$plain['results'][0]['result']==='skipped'&&Store::row($open,6)['status']!=='graded','AI grading request without ending leaves an open attempt untouched');
$outcome=null;for($i=0;$i<12&&$outcome!=='graded';$i++){$done=\OJ\EssayInterview\Grading::finalize($open,1,[6],true);$outcome=is_wp_error($done)?'error':$done['results'][0]['result'];}
$ended=Store::row($open,6);
recoveredCheck($outcome==='graded'&&$ended['status']==='graded'&&$ended['closed_reason']==='teacher_stop'&&$ended['grade']!==null&&$ended['published_grade']===null,'Teacher-ended attempt is graded by AI with the dialogue so far and is not published');
$late=Store::advance($open,6,2,'새 답변',1);
recoveredCheck(is_wp_error($late)&&Store::row($open,6)['status']==='graded','A student cannot add answers after the teacher ended the attempt');

echo json_encode(['passed'=>true,'checks'=>count($checks),'assertions'=>$checks,'boundary'=>'Actual Store/InterviewAI/SocraticAI/SDK request DTO and SQLite; synthetic provider receipt ledger, original WP/group/publication fixtures and controlled worker-only clock. No external AI or operating attempt.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
}
