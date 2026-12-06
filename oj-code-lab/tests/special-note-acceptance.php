<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($stage ?? '') !== 'special-notes') { exit(1); }
as_actor($teacherA);
$rootPath='/projects/'.$vPid;
$notePath=$rootPath.'/learners/'.$learnerA.'/special-note';
$readNote=static fn()=>api('GET',$notePath)->get_data();
$setPolicy=static function(?array $policy, ?string $due) use($rootPath): void {
    $p=api('GET',$rootPath)->get_data();
    $settings=$p['settings']; $settings['dueAt']=$due;
    if ($policy!==null) { $settings['specialNotes']=$policy; }
    accept(api('PUT',$rootPath,['title'=>$p['title'],'summary'=>$p['summary'],'settings'=>$settings,'revision'=>$p['revision']])->get_status()===200,'teacher saves deployment note settings and site-local deadline');
};
$changeNote=static fn(array $s,string $action,array $extra=[])=>api('PUT',$notePath,
    $extra+['action'=>$action,'projectRevision'=>$s['projectRevision'],'revision'=>$s['revision'],'token'=>$s['token']??'']);
$appendix=static fn()=>api('GET',$rootPath.'/report')->get_data()['includedNotes'];
// D-016 (1.12.0-rc.13): 특기사항 일괄 승인 plan and approval.
$plan=static fn()=>api('GET',$rootPath.'/special-notes',['submissionIds'=>(string)$vSid]);
$planReason=static fn()=>$plan()->get_data()['items'][0]['reason'];
$bulkNote=static fn(array $extra)=>api('POST',$rootPath.'/bulk',$extra+['action'=>'approve_note','submissionIds'=>[$vSid],'verified'=>true]);
$policy=['direction'=>'reflection','onClose'=>true,'writeDraft'=>true,'sources'=>['reflection','code','output']];
accept($readNote()['status']==='open','no special note before deadline');
$rev=api('GET',$rootPath)->get_data()['revision'];
as_actor($teacherB);
accept(api('POST',$rootPath.'/close',['revision'=>$rev])->get_status()===403,'cross-group activity closure denied');
as_actor($teacherA);
accept(api('POST',$rootPath.'/close',['revision'=>$rev-1])->get_status()===409,'stale activity closure refused');
accept(api('POST',$rootPath.'/close',['revision'=>$rev])->get_status()===200&&$readNote()['status']==='ungraded','explicit close uses the server deadline and does not confirm or publish a grade');
$setPolicy($policy,'2001-01-01 10:00:00');
accept($readNote()['status']==='ungraded','closed, ungraded submission is not eligible');
$gradePath=$rootPath.'/submissions/'.$vSid.'/grade';
$gradeInput=['grade'=>['levels'=>$levels],'feedback'=>'확정한 피드백','release'=>false];
accept(api('PUT',$gradePath,$gradeInput)->get_status()===200,'private teacher confirmation after close');
$draft=$readNote();
accept($draft['status']==='draft'&&$draft['revision']===0&&str_starts_with($draft['text'],'회고')&&str_contains($draft['text'],'반복문')
    &&str_contains($draft['text'],'# 완성')&&!str_contains($draft['text'],"expect("),'automatic draft uses chosen public student sources and frozen evaluation, reflection first');
accept($changeNote($draft,'approve',['verified'=>true])->get_status()===409&&$appendix()===[],'unsaved draft cannot be approved or included');
accept($planReason()==='저장하지 않은 초안입니다. 학생별 특기사항에서 저장하세요.','bulk note plan skips an unsaved automatic draft');
$empty=$changeNote($draft,'save',['text'=>'   '])->get_data();
accept($empty['status']==='saved'&&$planReason()==='특기사항 본문이 비어 있습니다.','bulk note plan skips an empty saved note');
$saved=$changeNote($empty,'save',['text'=>'교사 전용 세특 문장','observation'=>'별도 관찰 메모'])->get_data();
accept($saved['status']==='saved'&&!$saved['approved']&&!$saved['included']&&$readNote()['text']==='교사 전용 세특 문장','private per-learner text and optional memo reopen before approval');
accept($changeNote($draft,'save',['text'=>'stale'])->get_status()===409&&$changeNote($saved,'include')->get_status()===409
    &&$changeNote($saved,'approve')->get_status()===409,'CAS, approval and verification gates cannot be skipped');
$planned=$plan()->get_data();$item=$planned['items'][0];
accept($item['outcome']==='ready'&&$item['revision']===$saved['revision']&&hash_equals($saved['token'],$item['token']),'bulk note plan lists the saved draft with its note revision and evidence token');
$seenNote=[$vSid=>['revision'=>$item['revision'],'token'=>$item['token']]];
$subTable=\OjCodeLab\Database\Installer::submissions_table();
$gradeRow=static fn()=>$wpdb->get_row($wpdb->prepare("SELECT grade, feedback, score, graded_at, released_at, grade_revision FROM {$subTable} WHERE id=%d",$vSid),ARRAY_A);
$gradeBefore=$gradeRow();
accept($bulkNote(['notes'=>$seenNote,'projectRevision'=>$planned['projectRevision'],'verified'=>false])->get_status()===400&&!$readNote()['approved'],'bulk note approval requires the explicit evidence check');
accept($bulkNote(['notes'=>$seenNote,'projectRevision'=>$planned['projectRevision']-1])->get_status()===409&&!$readNote()['approved'],'bulk note approval refuses a changed deployment');
$forged=$bulkNote(['notes'=>[$vSid=>['revision'=>$item['revision'],'token'=>str_repeat('0',64)]],'projectRevision'=>$planned['projectRevision']])->get_data();
accept($forged['done']===0&&$forged['results'][0]['reason']==='확인한 뒤 특기사항이 바뀌었습니다. 다시 확인하세요.'&&!$readNote()['approved'],'bulk note approval binds the confirmed evidence token');
as_actor($teacherB);
$cross=$bulkNote(['notes'=>$seenNote,'projectRevision'=>$planned['projectRevision']]);
accept($plan()->get_status()===403&&$cross->get_data()['done']===0&&$cross->get_data()['results'][0]['outcome']==='skipped','external group teacher cannot plan or bulk-approve notes');
as_actor($learnerA);
accept($plan()->get_status()===403&&$bulkNote(['notes'=>$seenNote,'projectRevision'=>$planned['projectRevision']])->get_status()===403,'learner cannot plan or bulk-approve notes');
as_actor($teacherA);
accept(!$readNote()['approved'],'denied bulk approvals leave the note unapproved');
$bulkDone=$bulkNote(['notes'=>$seenNote,'projectRevision'=>$planned['projectRevision']])->get_data();
$approved=$readNote();
accept($bulkDone['done']===1&&$approved['approved']&&$approved['text']==='교사 전용 세특 문장'&&$gradeRow()===$gradeBefore,'bulk note approval approves the saved text and leaves score, feedback, release and grade revision alone');
accept($approved['approved']&&!$approved['included']&&$appendix()===[],'approval alone does not include in report');
accept($planReason()==='이미 승인했습니다.'&&$bulkNote(['notes'=>[$vSid=>['revision'=>$approved['revision'],'token'=>$approved['token']]],'projectRevision'=>$planned['projectRevision']])->get_data()['results'][0]['reason']==='이미 승인했습니다.','approved notes are skipped by plan and bulk approval');
$inc=$changeNote($approved,'include')->get_data();
accept($inc['included']&&array_column($appendix(),'text')===['교사 전용 세특 문장']&&!str_contains(wp_json_encode($appendix(),JSON_UNESCAPED_UNICODE),'별도 관찰 메모'),'teacher report includes only approved opted-in text, not the note memo');
$table=\OjCodeLab\Database\Installer::submissions_table();
$original=$wpdb->get_var($wpdb->prepare("SELECT reflection FROM {$table} WHERE id=%d",$vSid));
try {
    $altered=json_decode($original,true,512,JSON_THROW_ON_ERROR); $altered['q-hard'].=' (근거 변경)';
    $wpdb->update($table,['reflection'=>wp_json_encode($altered)],['id'=>$vSid]);
    accept($readNote()['status']==='stale'&&$appendix()===[],'changed source alone, without a grade or note revision change, removes an approved note from export');
    accept($planReason()==='근거나 평가가 바뀌었습니다. 다시 대조해 저장하세요.','bulk note plan skips a stale note');
} finally { $wpdb->update($table,['reflection'=>$original],['id'=>$vSid]); }
as_actor($learnerA);
accept(api('GET',$notePath)->get_status()===403&&!str_contains(wp_json_encode(api('GET','/my-projects/'.$vPid)->get_data(),JSON_UNESCAPED_UNICODE),'교사 전용 세특 문장'),'learner cannot read note endpoint or receive teacher text in notebook');
as_actor($teacherB);accept(api('GET',$notePath)->get_status()===403&&$changeNote($inc,'withdraw')->get_status()===403,'external group teacher denied at read and mutation');
as_actor($teacherA);
accept(api('GET',$rootPath.'/learners/'.$learnerB.'/special-note')->get_status()===403,'forged learner outside deployment scope denied');
$manual=['direction'=>'implementation','onClose'=>false,'writeDraft'=>false,'sources'=>[],'gradeHints'=>false];
$setPolicy($manual,'2001-01-01 10:00:00');
accept(api('POST',$rootPath.'/submissions/'.$vSid.'/ai',['approved'=>true,'routingFingerprint'=>'unused'])->get_status()===409
    &&api('POST',$rootPath.'/bulk',['action'=>'approve','submissionIds'=>[$vSid]])->get_data()['skipped']===1,'disabled score hints prevent AI requests and bulk suggestion approval without blocking manual grades or release');
accept($readNote()['text']==='교사 전용 세특 문장'&&count($appendix())===1,'changing defaults does not overwrite or invalidate a saved note backed by unchanged evidence');
accept(api('POST',$rootPath.'/bulk',['action'=>'release','submissionIds'=>[$vSid]])->get_data()['done']===1&&count($appendix())===1,'publishing a grade does not count as a new teacher evaluation');
as_actor($learnerA);$public=wp_json_encode(api('GET','/my-projects/'.$vPid)->get_data(),JSON_UNESCAPED_UNICODE);
accept(str_contains($public,'확정한 피드백')&&!str_contains($public,'교사 전용 세특 문장')&&!str_contains($public,'별도 관찰 메모'),'released feedback never contains the teacher record');
as_actor($teacherA);
$current=$readNote(); $out=$changeNote($current,'exclude')->get_data();
accept($out['approved']&&$appendix()===[],'excluding does not withdraw approval');
$again=$changeNote($out,'include')->get_data();$withdrawn=$changeNote($again,'withdraw')->get_data();
accept(!$withdrawn['approved']&&$appendix()===[],'withdrawal clears report inclusion');
$a=$changeNote($withdrawn,'approve',['verified'=>true])->get_data();$a=$changeNote($a,'include')->get_data();
api('PUT',$gradePath,$gradeInput);
accept($readNote()['status']==='stale'&&$appendix()===[]&&$changeNote($a,'include')->get_status()===409,'reconfirmation invalidates previous text and excludes it from download even in same second');
accept(api('GET',$notePath,['prepare'=>'1'])->get_data()['status']==='noEvidence','no selected evidence never creates a proposal');
$manual['sources']=['reflection'];
$setPolicy($manual,'2001-01-01 10:00:00');
$blank=api('GET',$notePath,['prepare'=>'1'])->get_data();
accept($blank['status']==='draft'&&$blank['text']===''&&!empty($blank['proof'])&&!str_contains(wp_json_encode($blank['proof'],JSON_UNESCAPED_UNICODE),'# 완성'),'manual writing keeps only selected source and never invents draft text');
$setPolicy($policy,null);
accept($readNote()['status']==='open'&&$appendix()===[],'reopening assignment immediately disables records and report appendix');
$setPolicy($policy,'2001-01-01 10:00:00');
