<?php
declare(strict_types=1);

$key = ['name'=>'context_key','type'=>'CHAR(64)'];
$id = ['name'=>'id','type'=>'BIGINT UNSIGNED','auto_increment'=>true];
$revision = ['name'=>'revision','type'=>'BIGINT UNSIGNED'];
$actor = ['name'=>'actor_id','type'=>'BIGINT UNSIGNED'];
$primary = ['name'=>null,'columns'=>['id'],'unique'=>true,'primary'=>true];
return [
    ['name'=>'assessment_workflow_records','owner_module'=>'assessment_workflow','schema_version'=>'1',
        'columns'=>[$id,$key,['name'=>'source_id','type'=>'VARCHAR(100)'],['name'=>'evaluation_id','type'=>'VARCHAR(160)'],
            ['name'=>'assignment_id','type'=>'VARCHAR(160)'],['name'=>'student_id','type'=>'BIGINT UNSIGNED'],$revision,
            ['name'=>'state_json','type'=>'LONGTEXT'],['name'=>'updated_at','type'=>'DATETIME']],
        'indexes'=>[$primary,['name'=>'uq_aw_context','columns'=>['context_key'],'unique'=>true],
            ['name'=>'ix_aw_source_student','columns'=>['source_id','student_id']]]],
    ['name'=>'assessment_workflow_history','owner_module'=>'assessment_workflow','schema_version'=>'1',
        'columns'=>[$id,$key,$revision,$actor,['name'=>'event_json','type'=>'LONGTEXT'],['name'=>'state_json','type'=>'LONGTEXT'],['name'=>'created_at','type'=>'DATETIME']],
        'indexes'=>[$primary,['name'=>'uq_aw_history_revision','columns'=>['context_key','revision'],'unique'=>true]]],
    ['name'=>'assessment_workflow_commands','owner_module'=>'assessment_workflow','schema_version'=>'2',
        'columns'=>[$id,$key,$actor,['name'=>'command_id','type'=>'VARCHAR(160)'],['name'=>'request_hash','type'=>'CHAR(64)'],
            ['name'=>'result_json','type'=>'LONGTEXT','nullable'=>true,'default'=>null],
            ['name'=>'status','type'=>'VARCHAR(16)','default'=>'complete'],
            ['name'=>'lease_until','type'=>'DATETIME','nullable'=>true,'default'=>null],['name'=>'created_at','type'=>'DATETIME']],
        'indexes'=>[$primary,['name'=>'uq_aw_command','columns'=>['context_key','actor_id','command_id'],'unique'=>true]]],
];
