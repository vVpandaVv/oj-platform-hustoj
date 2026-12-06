<?php
declare(strict_types=1);
// Private SQLite + actual native REST/source + actual shared service. No live model/account.
const OJEI_STORE_FIXTURE_ONLY=true;
require __DIR__.'/store.php';
require __DIR__.'/support/WorkflowJourney.php';
foreach(['WorkflowSource','WorkflowCommands','Rest'] as $file)require dirname(__DIR__).'/src/'.$file.'.php';
use OJ\EssayInterview\{WorkflowSource,Grading,Store,Rest};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;
use CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway;
function get_userdata(int $id):object|false {global $wpdb;return (object)['display_name'=>$wpdb->get_var('SELECT display_name FROM wp_users WHERE ID='.(int)$id)?:'학생 '.$id];}
final class WP_REST_Request {
    public function __construct(private array $url,private array $body,private array $query){}
    public function get_url_params():array{return $this->url;}
    public function get_json_params():array{return $this->body;}
    public function get_param(string $name):mixed{return $this->query[$name]??null;}
}
function register_rest_route(string $namespace,string $path,array $endpoint):void{$GLOBALS['endpoints'][]=[$endpoint['methods'],'~^'.$path.'$~D',$endpoint['callback']];}
$actor=1;$admin=true;$workflowLearner=true;
$id=deployed(1,'원래 문답과 루브릭',$rubric,3,[6,7]);$target=(int)Store::row($id,6)['target_id'];
foreach([6,7] as $student){
    $wpdb->update('wp_oj_essay_sessions',['status'=>'graded','finished_at'=>'2026-12-03 10:00:00','reflection'=>'학생 '.$student.' 성찰',
        'transcript'=>wp_json_encode([['role'=>'assistant','text'=>'무엇을 비교했나요?','canonicalText'=>'PRIVATE QUESTION'],['role'=>'student','text'=>'학생 '.$student.' 같은 시간에 온도를 비교했습니다.']])],['assignment_id'=>$id,'student_id'=>$student]);
    Grading::save($id,1,$student,[['score'=>$student===6?8:0,'reason'=>'원래 확정 근거','strength'=>'','rethink'=>'','next'=>'']],$target,null,false);
}
$sql=new EssayWorkflowSqliteDatabase(':memory:');$sql->schema();$registry=new SourceRegistry();$registry->register('oj-essay-interview',[WorkflowSource::class,'load']);
$ai=new class {
    public function routing(string $task,array $context):array{return ['task_key'=>$task,'provider_key'=>'local-test','model_key'=>'fixture','profile_fingerprint'=>str_repeat('a',64),'profile_key'=>'test-only','routing_revision'=>1,'role'=>'primary'];}
    public function generate(string $task,array $source,?callable $authorize=null):array{if($authorize)$authorize($this->routing($task,[]));return ['output'=>['body'=>'실제 제출 근거로 작성한 검증용 초안'],'engine'=>'deterministic-test-boundary'];}
};
$service=new WorkflowService(new WordPressWorkflowRepository($sql),$registry,$ai);
$GLOBALS['essayPublicationGateway']=new AddonAssessmentWorkflowGateway('oj-essay-interview',$service,['script'=>'/core/workspace.js','style'=>'/core/workspace.css','pdfScript'=>'/core/report-pdf.js']);
Rest::register();
while(($line=fgets(STDIN))!==false){
    try{
        $q=json_decode($line,true,flags:JSON_THROW_ON_ERROR);$actor=$q['actor'];$admin=$actor===1;$result=Store::missing();
        if($q['path']==='/fixture/context')$result=['assignment'=>$id,'target'=>$target];
        elseif($q['path']==='/fixture/downgrade'){(new ReflectionProperty(OJ\EssayInterview\Core\Plugin::class,'runtime'))->setValue(null,null);$result=['ok'=>true];}
        else foreach($endpoints as [$method,$pattern,$callback])if($q['method']===$method&&preg_match($pattern,$q['path'],$matches)){$result=$callback(new WP_REST_Request($matches,$q['body']??[],$q['query']??[]));break;}
        $status=is_wp_error($result)?$result->data['status']:200;
    }catch(Throwable $error){$status=500;$result=['message'=>$error->getMessage()];fwrite(STDERR,(string)$error."\n");}
    echo wp_json_encode(['status'=>$status,'body'=>is_wp_error($result)?['message'=>$result->message]:$result])."\n";
}
