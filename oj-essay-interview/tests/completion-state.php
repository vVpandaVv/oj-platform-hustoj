<?php
declare(strict_types=1);
define('OJEI_STORE_FIXTURE_ONLY',true);
require __DIR__.'/store.php';
use OJ\EssayInterview\{Store,InterviewAI};
$completionChecks=0;
$verify=static function(bool $ok,string $message)use(&$completionChecks):void{if(!$ok)throw new RuntimeException($message);++$completionChecks;};
$actor=6;$admin=false;$workflowLearner=true;
$id=deployed(1,'마지막 답변 제출 확인',$rubric,6,[6]);
$messages=[];
for($i=1;$i<=6;$i++){$messages[]=Store::message('assistant','질문 '.$i.'의 생각을 설명해 주세요.');if($i<6)$messages[]=Store::message('student','판단의 이유 '.$i);}
$wpdb->update('wp_oj_essay_sessions',['status'=>'active','turn'=>6,'transcript'=>wp_json_encode($messages),
    'started_at'=>gmdate('Y-m-d H:i:s'),'last_question_at'=>gmdate('Y-m-d H:i:s')],['assignment_id'=>$id,'student_id'=>6]);
$active=Store::session($id,6);
$verify($active['completion']===null,'An unanswered final question cannot be called submitted');
InterviewAI::$respond=static fn()=>throw new RuntimeException('PRIVATE_FINAL_GRADING_FAILURE');
$failed=Store::advance($id,6,6,'모르겠어',1);
$verify(is_wp_error($failed),'Final AI failure remains a failure, not a completed grade');
$saved=Store::session($id,6);$row=Store::row($id,6);$transcript=$row['transcript'];
$verify($saved['status']==='pending'&&$saved['completion']['state']==='submitted'&&$saved['completion']['reason']==='question_limit','Persisted final answer is submitted while grading is pending');
$verify($saved['messages'][11]['text']==='모르겠어'&&$saved['completion']['answeredTurn']===6&&$saved['grade']===null,'Saved final answer is retained without exposing an AI grade');
$verify($saved['completion']['grading']==='error'&&!str_contains(wp_json_encode($saved),'PRIVATE_FINAL'),'AI grading failure is separate and private diagnostics remain hidden');
$before=$row;$again=Store::session($id,6);
$verify(Store::row($id,6)===$before&&$again['completion']===$saved['completion'],'A refreshed completion view is read only');
$bases=json_decode($row['question_bases'],true);$bases['_pending']['engine']['public']=['state'=>'working','kind'=>'grading','diagnosticRef'=>str_repeat('a',32)];
$wpdb->update('wp_oj_essay_sessions',['status'=>'processing','question_bases'=>wp_json_encode($bases),'lease_token'=>'old-worker','lease_until'=>gmdate('Y-m-d H:i:s',time()-1)],['assignment_id'=>$id,'student_id'=>6]);
$queued=Store::session($id,6);
$verify($queued['status']==='pending'&&$queued['aiProgress']['state']==='queued'&&$queued['completion']['grading']==='queued','An expired worker lease queues a resumable saved answer instead of working forever');
$wpdb->update('wp_oj_essay_sessions',['lease_until'=>gmdate('Y-m-d H:i:s',time()+180)],['assignment_id'=>$id,'student_id'=>6]);
$working=Store::session($id,6);
$verify($working['status']==='processing'&&$working['aiProgress']['state']==='working'&&$working['completion']['state']==='submitted','An active worker keeps processing and the known submitted answer distinct');
$wpdb->update('wp_oj_essay_sessions',['lease_until'=>gmdate('Y-m-d H:i:s',time()-1)],['assignment_id'=>$id,'student_id'=>6]);
InterviewAI::$respond=static fn()=>['grade'=>['items'=>[['label'=>'근거','score'=>0,'max'=>10,'reason'=>'추가 설명을 확인하지 못함','evidence'=>'','observed'=>false]],'total'=>0,'max'=>10]];
$completed=Store::advance($id,6,0,null,1);
$verify(!is_wp_error($completed)&&$completed['status']==='graded'&&$completed['completion']['state']==='completed','A null-answer continuation can finish the already saved final answer');
$verify(Store::row($id,6)['transcript']===$transcript&&count($completed['messages'])===12,'Continuation never duplicates or resends the final answer');
$verify($completed['grade']===null&&empty(Store::row($id,6)['reviewed_at'])&&empty(Store::row($id,6)['published_at']),'Finishing AI work cannot approve or publish the grade');
$repeat=Store::advance($id,6,6,'모르겠어',1);
$verify($repeat===$completed&&Store::row($id,6)['transcript']===$transcript,'A repeated delivery after completion is idempotent');
$item=Store::studentListing(6)[0];
if(in_array('--json',$argv,true)){echo wp_json_encode(['checks'=>$completionChecks,'id'=>$id,'item'=>$item,'active'=>$active,'failed'=>$saved,'queued'=>$queued,'working'=>$working,'completed'=>$completed],JSON_UNESCAPED_UNICODE);}
else echo 'Native final-answer completion: '.$completionChecks." checks passed.\n";
