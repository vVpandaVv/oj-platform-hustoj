<?php
declare(strict_types=1);
const OJEI_STORE_FIXTURE_ONLY=true;
require __DIR__.'/store.php';
require __DIR__.'/support/WorkflowJourney.php';
foreach(['WorkflowSource','WorkflowCommands'] as $file)require dirname(__DIR__).'/src/'.$file.'.php';
use OJ\EssayInterview\{WorkflowSource,WorkflowCommands,WorkflowPublication,Grading,Store};
function get_userdata(int $id):object|false {return (object)['display_name'=>'학생 '.$id];}
$actor=1;$admin=true;$workflowLearner=true;
$id=deployed(1,'문답 자료와 근거',$rubric,3,[6,7]);
$target=(int)Store::row($id,6)['target_id'];
$messages=[['role'=>'assistant','text'=>'무엇을 비교했나요?','canonicalText'=>'PRIVATE QUESTION'],['role'=>'student','text'=>'같은 시간에 온도를 비교했어요.'],['role'=>'system','text'=>'PRIVATE SYSTEM']];
$wpdb->update('wp_oj_essay_sessions',['status'=>'graded','finished_at'=>'2026-12-03 10:00:00','transcript'=>wp_json_encode($messages),'reflection'=>'다음에는 반복 측정하겠습니다.','question_bases'=>'PRIVATE BASE'],['assignment_id'=>$id,'student_id'=>6]);
$grade=Grading::save($id,1,6,[['score'=>8,'reason'=>'교사 내부 판단','strength'=>'','rethink'=>'','next'=>'']],$target,null,false);
check(!is_wp_error($grade),'Original rubric endpoint confirms only registered native score');
$context=WorkflowPublication::context($id,$target,6);
$source=WorkflowSource::load(1,$context,'read');$serialized=wp_json_encode($source['submission'],JSON_UNESCAPED_UNICODE);
check(str_contains($serialized,'같은 시간')&&!str_contains($serialized,'PRIVATE')&&!str_contains($serialized,'교사 내부'),'Submission snapshot contains the visible conversation, not canonical questions, hidden bases, or teacher grade');
check($source['metadata']['gradingUrl']==='/oj-console/addons/oj-essay-interview?assignment_id='.$id.'&step=grading&target_id='.$target.'&student=6','Native context link retains assignment/target/student');
$journey=essayWorkflowJourney($context,1,6,function(int $id){$GLOBALS['actor']=$id;$GLOBALS['admin']=$id===1;},[WorkflowSource::class,'load'],'check');
$GLOBALS['essayPublicationGateway']=$journey['gateway'];$actor=1;$admin=true;
$state=WorkflowCommands::teacher(1,$id,$target,6,null);
check($state['context']===$context&&isset($state['clientAssets']['pdfScript']),'Native teacher proxy reads the exact shared context/assets');
foreach([['action'=>'read','context'=>array_replace($context,['student'=>3])],['action'=>'bulk','payload'=>['items'=>[['context'=>array_replace($context,['evaluation'=>'essay.target:999'])]]]]] as $bad){$denied=false;try{WorkflowCommands::teacher(1,$id,$target,6,$bad);}catch(DomainException $e){$denied=$e->getCode()===403;}check($denied,'Native command proxy rejects another selected student or target scope');}
$actor=6;$admin=false;$public=WorkflowCommands::student(6,$id,null);
check($public['publicationManaged']&&$public['publication']===null,'Native student proxy preserves explicit managed revocation');
$denied=false;try{WorkflowCommands::student(6,$id,['action'=>'report.read','context'=>$context,'version'=>'approved']);}catch(DomainException $e){$denied=$e->getCode()===403;}check($denied,'Native student PDF proxy refuses approved teacher-only version');
$runtime=(new ReflectionProperty(OJ\EssayInterview\Core\Plugin::class,'runtime'));$saved=$runtime->getValue();$runtime->setValue(null,null);
$denied=false;try{WorkflowPublication::one(['assignment_id'=>$id,'target_id'=>$target],2);}catch(DomainException $e){$denied=$e->getCode()===503;}check($denied,'Missing publication gateway does not revive a legacy score');
$denied=false;try{WorkflowCommands::student(6,$id,null);}catch(DomainException $e){$denied=$e->getCode()===503;}check($denied,'Missing Command gateway closes the PDF/result proxy with 503');$runtime->setValue(null,$saved);
$actor=1;$admin=true;$workflow=$journey['workflow'];$gateway=$journey['gateway'];
$state=$workflow->read(1,$context);
$workflow->execute(1,['action'=>'publication.save','context'=>$context,'expectedRevision'=>$state['revision'],
    'sourceRevision'=>$state['source']['sourceRevision'],'rubricRevision'=>$state['source']['rubricRevision'],
    'commandId'=>'essay-archive-published-fixture','payload'=>['fields'=>['score','report']]]);
$actor=6;$admin=false;$beforeArchive=$gateway->publishedResult(6,$context);
$snapshot=$gateway->reportSnapshot(6,$context,'published');
$nativeBefore=$wpdb->db->query('SELECT * FROM wp_oj_essay_sessions WHERE assignment_id='.$id.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$actor=1;$admin=true;$teacherBefore=$workflow->read(1,$context);
check(!is_wp_error(OJ\EssayInterview\Authoring::archive($id,1,true)),'Native archive command succeeds without revoking published output');
$teacherArchived=$workflow->read(1,$context);
check($teacherArchived['confirmedGrade']===$teacherBefore['confirmedGrade']&&$teacherArchived['outputs']===$teacherBefore['outputs']&&$teacherArchived['publication']===$teacherBefore['publication'],'Teacher retains original confirmed grade and approved/published documents in archive');
$actor=6;$admin=false;
check(is_wp_error(Store::session($id,6))&&!in_array($id,array_column(Store::studentListing(6),'id'),true),'Archived direct session and student list hide completed transcript and grade');
foreach([fn()=>$gateway->publishedResult(6,$context),fn()=>$gateway->publishedResults(6,[$context]),fn()=>$gateway->reportSnapshot(6,$context,'published'),fn()=>WorkflowCommands::student(6,$id,null)]as$read){
    $denied=false;try{$read();}catch(DomainException $error){$denied=in_array($error->getCode(),[403,404],true);}check($denied,'Archived source blocks direct result, batch, PDF snapshot and native student proxy');
}
check(is_wp_error(Store::rephrase($id,6,1))&&is_wp_error(Store::help($id,6,1,'도움이 필요해요.','archived-help-001'))&&is_wp_error(Store::reflect($id,6,'성찰')),'Student helper and reflection routes cannot expose or alter archived work');
check($wpdb->db->query('SELECT * FROM wp_oj_essay_sessions WHERE assignment_id='.$id.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$nativeBefore,'Student denial and archive preserve every original answer, grade, approval and publication byte');
$actor=1;$admin=true;OJ\EssayInterview\Authoring::archive($id,1,false);$actor=6;$admin=false;
check($gateway->publishedResult(6,$context)===$beforeArchive&&$gateway->reportSnapshot(6,$context,'published')===$snapshot,'Restore reveals precisely the original published document and selected score');
$actor=7;$admin=false;$unpublished=WorkflowPublication::context($id,$target,7);
check($gateway->publishedResult(7,$unpublished)['publication']===null,'Restore does not publish the other student without an existing publication');
echo "Essay native source, shared documents, snapshots, proxy and archive visibility regression passed.\n";
