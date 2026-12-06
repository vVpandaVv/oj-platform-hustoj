<?php
// All rows belong to this temporary installation. Never copy real classroom data.
$now=gmdate('Y-m-d H:i:s');
$insert=static function(string $table,array $row)use($wpdb):int{
    if(!$wpdb->insert($table,$row))throw new RuntimeException($wpdb->last_error);
    return (int)$wpdb->insert_id;
};
$sources=[
'edu-games'=>function()use($gid){
    $all=EduGames\Reports\Roster::contexts('',true);
    if(is_wp_error($all))throw new RuntimeException($all->get_error_message());
    $group=array_column($all['items'],null,'id')['group:'.$gid]??null;
    if(!$group)throw new RuntimeException('Missing teacher group');
    $sample=EduGames\Typing\Service::samples()[0];
    $v=EduGames\Typing\Service::create_evaluation(['title'=>'F typing','language'=>$sample['language'],'sampleIds'=>[$sample['id']],
        'contexts'=>[$group],'durationSeconds'=>60]);
    if(is_wp_error($v))throw new RuntimeException($v->get_error_message());
    $v=EduGames\Typing\Service::set_status($v['evaluation']['id'],'open');
    if(is_wp_error($v))throw new RuntimeException($v->get_error_message());
},
'readcontents-library'=>function(){
    $r=new ReadContents\Library\Editor\Storage\ContentRepository();$p=null;
    foreach(['topic','chapter','section','lesson'] as $type)$p=$r->createNode(['title'=>'F reader '.$type,'slug'=>'f-class-'.$type,'type'=>$type,'status'=>'published','parentId'=>$p])->id;
},
'learning-materials'=>function()use($teacher,$gid){
    $file=(new LearningMaterials\Materials\Material_Storage())->store_archive('f.txt',"Class fixture\n");
    (new LearningMaterials\Materials\Material_Repository())->create('F group handout','Fixture only',$file,$teacher,['group:'.$gid]);
},
'oj-code-lab'=>function()use($insert,$now,$teacher,$gid){
    $insert(OjCodeLab\Database\Installer::projects_table(),['uuid'=>wp_generate_uuid4(),'kind'=>'assignment','owner_user_id'=>$teacher,
        'context_type'=>'group','context_id'=>'group:'.$gid,'context_label'=>'F group','status'=>'published','title'=>'F notebook',
        'brief'=>'[]','starter'=>'{}','rubric'=>'[]','solution'=>'{}','settings'=>'{}','created_at'=>$now,'updated_at'=>$now,'published_at'=>$now]);
},
'oj-ml-playgrounds'=>function()use($insert,$now,$teacher,$roles,$gid){
    $id=$insert('oj_ml_assignments',['title'=>'F ML','description'=>'Synthetic','task_type'=>'classification','context_type'=>'group','context_id'=>'group:'.$gid,
        'context_revision'=>'f1','roster_revision'=>'f1','status'=>'published','policy_json'=>'{}','rubric_json'=>'[]','created_by'=>$teacher,
        'created_at'=>$now,'updated_at'=>$now,'published_at'=>$now]);
    $insert('oj_ml_assignment_learners',['assignment_id'=>$id,'user_id'=>$roles['member'],'enrolled_at'=>$now]);
},
'oj-primm'=>function()use($insert,$wpdb,$now,$teacher,$gid){
    $insert($wpdb->prefix.'oj_primm_activities',['creator_user_id'=>$teacher,'context_type'=>'group','context_id'=>'group:'.$gid,'title'=>'F PRIMM',
        'status'=>'active','data_json'=>'{}','created_at'=>$now,'updated_at'=>$now]);
},
'oj-physical-computing'=>function()use($teacher,$gid){
    OjPhysicalComputing\Assessment\Module::store()->insert('deployment',['group_id'=>$gid,'owner_id'=>$teacher,'teacher_id'=>$teacher,'title'=>'F circuits','state'=>'open'],[]);
},
'oj-essay-interview'=>function()use($teacher,$wpdb,$insert,$gid,$now,$roles){
    $draft=OJ\EssayInterview\Authoring::create($teacher,'F essay');
    if(is_wp_error($draft))throw new RuntimeException($draft->get_error_message());
    $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}oj_essay_assignments WHERE title=%s AND teacher_id=%d",'F essay',$teacher));
    if(!$id)throw new RuntimeException('No authoring row');
    $wpdb->update($wpdb->prefix.'oj_essay_assignments',['status'=>'deployed'],['id'=>$id]);
    $target=$insert($wpdb->prefix.'oj_essay_targets',['assignment_id'=>$id,'context_type'=>'group','context_id'=>'group:'.$gid,'label'=>'F group','created_at'=>$now]);
    $insert($wpdb->prefix.'oj_essay_sessions',['assignment_id'=>$id,'target_id'=>$target,'student_id'=>$roles['member'],'status'=>'assigned','transcript'=>'[]']);
},
'oj-code-arena'=>function()use($teacher,$gid){
    arenaSession($gid,'F arena');
},
'teaching-tools'=>function()use($teacher,$gid,$roles){
    $session=TeachingTools\Sessions\Tool_Session_Repository::create($teacher,'quiz','live',[],'group','group:'.$gid,[['id'=>$roles['member'],'data'=>['autoEnrolled'=>true]]]);
    if(!$session)throw new RuntimeException('Session not created');
}
];
$preferred=[];
foreach(['oj-os-lab'=>OjOsLab\Addon\PracticeTemplates::class,'oj-network-lab'=>OjNetworkLab\Addon\PracticeTemplates::class,
    'oj-logic-lab'=>OjLogicLab\Addon\PracticeTemplates::class,'oj-concept-lab'=>OjConceptLab\Addon\PracticeTemplates::class] as $slug=>$hostClass){
    $sources[$slug]=static function()use($slug,$hostClass,$teacher,&$preferred){
        $state=match($slug){
            'oj-concept-lab'=>['concept'=>'binary-search','examples'=>OjConceptLab\Activities\Catalog::data('binary-search'),'initial'=>['searchExample'=>1]],
            'oj-logic-lab'=>['project'=>wp_json_encode(['schema'=>1,'title'=>'F logic','nodes'=>[],'wires'=>[]])],
            default=>['builtin'=>'workbench']
        };
        $preferred[$slug]=$hostClass::host()->saveStart($teacher,$state)['ref'];
    };
}
foreach($sources as $slug=>$seed){
    try{$seed();$seeds[$slug]='seeded';}
    catch(Throwable $e){$seeds[$slug]=get_class($e).': '.mb_substr($e->getMessage(),0,140);}
}
