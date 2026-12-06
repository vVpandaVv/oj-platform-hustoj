<?php
declare(strict_types=1);
$table=static fn(string $name,array $columns,array $indexes):array=>['name'=>'assessment_participation_'.$name,'owner_module'=>'assessment_participation','schema_version'=>'1','columns'=>$columns,'indexes'=>$indexes];
$primary=static fn(array $columns):array=>['name'=>null,'columns'=>$columns,'unique'=>true,'primary'=>true];
$text=static fn(string $name,int $size=64):array=>['name'=>$name,'type'=>'VARCHAR('.$size.')'];
$number=static fn(string $name):array=>['name'=>$name,'type'=>'BIGINT UNSIGNED'];
$json=['name'=>'state_json','type'=>'LONGTEXT'];$revision=$number('revision');
return [
 $table('policies',[$text('record_key'),$text('scope_key'),$text('source_id',100),$number('pinned'),$revision,$json],[$primary(['record_key']),['name'=>'ix_ap_policy_scope','columns'=>['scope_key','pinned']]]),
 $table('leases',[$text('participation_id',36),$number('actor_id'),$text('scope_key'),$text('context_key'),$text('status',16),$number('expires_epoch'),$revision,$json],[$primary(['participation_id']),['name'=>'uq_ap_context','columns'=>['context_key'],'unique'=>true],['name'=>'ix_ap_actor','columns'=>['actor_id','status']],['name'=>'ix_ap_scope','columns'=>['scope_key','participation_id']]]),
 $table('locks',[$number('actor_id'),$text('participation_id',36)],[$primary(['actor_id'])]),
 $table('events',[['name'=>'id','type'=>'BIGINT UNSIGNED','auto_increment'=>true],$text('participation_id',36),$text('collector_id'),$text('event_key',160),['name'=>'observed_micros','type'=>'BIGINT'],$number('received_micros'),$json],[$primary(['id']),['name'=>'uq_ap_observation','columns'=>['participation_id','collector_id','event_key'],'unique'=>true],['name'=>'ix_ap_observed','columns'=>['participation_id','observed_micros','id']]]),
 $table('collectors',[$text('collector_key'),$text('participation_id',36),$number('seen_epoch'),$json],[$primary(['collector_key']),['name'=>'ix_ap_collector','columns'=>['participation_id']]]),
 $table('handoffs',[$text('token_hash'),$text('participation_id',36),$number('expires_epoch'),$revision,$json],[$primary(['token_hash']),['name'=>'ix_ap_handoff','columns'=>['participation_id','expires_epoch']]]),
 $table('commands',[$text('command_key'),$number('actor_id'),$text('request_hash'),$json],[$primary(['command_key'])]),
 $table('audit',[['name'=>'id','type'=>'BIGINT UNSIGNED','auto_increment'=>true],$text('audit_key'),$text('participation_id',36),$number('actor_id'),$text('operation'),$number('created_epoch'),$json],[$primary(['id']),['name'=>'uq_ap_audit','columns'=>['audit_key'],'unique'=>true],['name'=>'ix_ap_audit_participant','columns'=>['participation_id','id']]]),
 $table('native_deployments',[$text('scope_key'),$text('source_id',100),$revision,$json],[$primary(['scope_key'])]),
 $table('native_runs',[['name'=>'id','type'=>'BIGINT UNSIGNED','auto_increment'=>true],$text('context_key'),$text('scope_key'),$number('actor_id'),$text('reservation_id',36),$text('status',16),$revision,$json],[$primary(['id']),['name'=>'uq_ap_native_context','columns'=>['context_key'],'unique'=>true],['name'=>'uq_ap_native_reservation','columns'=>['reservation_id'],'unique'=>true],['name'=>'ix_ap_native_actor','columns'=>['scope_key','actor_id','id']]]),
 $table('quiz_access_grants',[$text('scope_key'),$number('actor_id'),$number('expires_epoch'),$json],[$primary(['scope_key','actor_id']),['name'=>'ix_ap_quiz_grant_expiry','columns'=>['expires_epoch']]])
];
