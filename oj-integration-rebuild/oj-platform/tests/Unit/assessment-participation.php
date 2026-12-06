<?php
declare(strict_types=1);
if(!extension_loaded('pdo_sqlite')){
    if(in_array('--sqlite-enabled',$argv,true)){throw new RuntimeException('The participation SQL contract requires pdo_sqlite.');}
    $command=[PHP_BINARY];if(is_string(php_ini_loaded_file())){array_push($command,'-c',php_ini_loaded_file());}array_push($command,'-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_sqlite',__FILE__,'--sqlite-enabled');
    $process=proc_open($command,[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__,2));if(!is_resource($process)){throw new RuntimeException('Cannot start the SQL contract.');}exit(proc_close($process));
}
$base=dirname(__DIR__,2);require_once $base.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
require_once dirname(__DIR__).'/Fixtures/ParticipationSqlDatabase.php';
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\{MemoryParticipationRepository,SqlParticipationRepository};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Policy,Context,Observations};
use CodingPanda\OjPlatform\Tests\Fixtures\ParticipationSqlDatabase;
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
$checks=0;
$ok=static function(bool $v,string $name)use(&$checks):void{if(!$v){throw new RuntimeException('FAIL '.$name);}++$checks;echo 'OK '.$name."\n";};
$fails=static function(callable $fn,int $code,string $name)use($ok):void{try{$fn();}catch(DomainException $e){$ok($e->getCode()===$code,$name);return;}throw new RuntimeException('Missing rejection '.$name);};
$owned=array_values(array_filter(require $base.'/config/platform-tables.php',static fn(array $row):bool=>$row['owner_module']==='assessment_participation'));
$schema=require $base.'/config/assessment-participation-schema.php';$names=array_column($owned,'name');$expected=array_column($schema,'name');sort($names);sort($expected);
$ok(count($owned)===11&&$names===$expected&&count(array_filter($owned,static fn(array $row):bool=>$row['wave']===12))===11,'all eleven registered participation schemas have exact foundation ownership and installation wave12');
foreach(['memory','sqlite']as$driver){
    $db=$driver==='sqlite'?new ParticipationSqlDatabase():null;$repo=$db===null?new MemoryParticipationRepository():new SqlParticipationRepository($db);
    $now=1764900000;$state='not_started';$attempt='run:001';$required=true;$allow=true;$selfOwner=false;$toolFrames=[];$preparationRevision='initial';$reservationProof=null;$scope=['source'=>'test-addon','assignment'=>'template:teacher-5','deployment'=>'deploy:01'];$draft=$scope;$draft['deployment']='draft';
    $sources=new SourceRegistry();$sources->register('test-addon',static function(int $actor,array $c,string $op,array $payload=[])use(&$state,&$attempt,&$required,&$allow,&$selfOwner,&$toolFrames,&$preparationRevision,&$reservationProof,$scope,$draft):array{
        $teacher=$actor===5||($actor===7&&$selfOwner);if(!$allow){return ['authorized'=>false];}
        if($actor!==5&&$actor!==7){return ['authorized'=>false];}
        $parent=Context::scope($c);$parent['deployment']='draft';
        return ['authorized'=>true,'teacher'=>$teacher,'scope'=>Context::scope($c),'revision'=>'native:1','preparationRevision'=>$preparationRevision,'toolFrames'=>$toolFrames,'policyRequired'=>$required,'policyScope'=>$parent,'durationSeconds'=>600,'returnUrl'=>'/test-assessment','title'=>'실제 평가',
            'native'=>['student'=>7,'attempt'=>$attempt,'state'=>$state,'reservationId'=>$reservationProof],'students'=>[['student'=>7,'attempt'=>$attempt,'nativeState'=>$state]],'requestAllowed'=>in_array($payload['request']['key']??'',['test.open','test.answer','test.finish'],true)];
    });
    $ref=['source'=>'test-resource','kind'=>'workspace','id'=>'design:8','revision'=>'hash-1','operations'=>['view','execute']];$resourceAllowed=true;
    $sources->registerResources('test-resource',static function(int $actor,array $r,string $op,array $p)use($ref,&$resourceAllowed):array{if(!$resourceAllowed){throw new DomainException('원래 권한 없음',403);}if($op==='choices'){return ['authorized'=>true,'items'=>[$ref+['title'=>'도구','url'=>'/tool/8']]];}return ['authorized'=>true,'resource'=>$r,'title'=>'도구','url'=>'/tool/8','requestAllowed'=>($p['request']['key']??'')==='tool.show','operation'=>'view'];});
    $svc=new ParticipationService($repo,$sources,static function()use(&$now):int{return $now;});$g=new AddonParticipationGateway('test-addon',$svc);$prefix=$driver.': ';
    $p=$g->policy(5,$draft);$ok(!$p['managed']&&$p['revision']===0&&$p['policy']['monitoring']&&$p['policy']['access']==='selected',$prefix.'new defaults are visible but not adopted');
    $fails(fn()=>$g->savePolicy(7,$draft,Policy::defaults(),0,'save:denied'),403,$prefix.'student cannot configure');
    $policy=Policy::defaults();$policy['resources']=[$ref];$p=$g->savePolicy(5,$draft,$policy,0,'save:policy01');$ok($p['revision']===1,$prefix.'policy CAS saved');
    $fails(fn()=>$g->savePolicy(5,$draft,$policy,0,'save:policy02'),409,$prefix.'stale policy CAS rejected');
    $same=$g->savePolicy(5,$draft,$policy,0,'save:policy01');$ok($same['revision']===1,$prefix.'same save retry idempotent');
    if($db!==null){$db->beginTransaction();}$p=$g->freezePolicy(5,$scope,1,'freeze:01');if($db!==null){$ok($db->pdo->inTransaction(),$prefix.'pin does not commit native transaction');$db->commit();}
    $ok($p['pinnedRevision']===1,$prefix.'deployment pinned parent draft');
    $changed=$policy;$changed['monitoring']=false;$g->savePolicy(5,$draft,$changed,1,'save:policy03');$ok($g->policy(5,$scope)['policy']['monitoring']===true,$prefix.'draft changes do not mutate deployment');
    $required=false;$ok($g->prepare(7,$scope,'prepare:legacy')['managed']===false,$prefix.'legacy running source not adopted');$required=true;
    $prepared=$g->prepare(7,$scope,'prepare:01');$id=$prepared['reservationId'];$ok($state==='not_started'&&$prepared['participation']['status']==='prepared',$prefix.'prepare does not start native timer');
    $other=$scope;$other['deployment']='other';$g->freezePolicy(5,$other,2,'freeze:other');$fails(fn()=>$g->prepare(7,$other,'prepare:other'),423,$prefix.'same account controlled test conflict');
    $fails(fn()=>$g->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$id,'begin:premature'),409,$prefix.'begin requires native positive start');
    $state='active';$ctx=$scope+['student'=>7,'attempt'=>$attempt];$active=$g->begin(7,$ctx,$id,'begin:01');$ok($active['participation']['context']['attempt']==='run:001',$prefix.'opaque attempt preserved');
    $ok($g->resume(7,$ctx)['reservationId']===$id,$prefix.'native commit plus begin recovery');
    $fails(fn()=>$g->begin(7,array_replace($ctx,['student'=>8]),$id,'begin:spoof'),403,$prefix.'student spoof rejected');
    $ok($g->guard(7,['kind'=>'route','key'=>'test.open'])['allowed'],$prefix.'essential native page allowed');
    $ok(!$g->guard(7,['kind'=>'route','key'=>'unrelated'])['allowed'],$prefix.'unlisted direct route denied');
    $ok(!$g->guard(7,['kind'=>'action','key'=>'teacher.destroy'])['allowed'],$prefix.'no teacher command blanket bypass');
    $ok($g->guard(7,['kind'=>'route','key'=>'tool.show'])['classification']==='allowed_resource',$prefix.'selected tool original ACL');
    $resourceAllowed=false;$ok(!$g->guard(7,['kind'=>'route','key'=>'tool.show'])['allowed'],$prefix.'allowlist does not override revoked native ACL');$resourceAllowed=true;
    $stamp=static fn(int $offset):string=>gmdate('Y-m-d\TH:i:s',$now+$offset).'Z';$present=['hidden'=>false,'focused'=>true,'fullscreen'=>false,'fullscreenRequired'=>false];
    $e=static fn(string $id,string $kind,int $offset,array $state):array=>['id'=>$id,'kind'=>$kind,'occurredAt'=>$stamp($offset),'state'=>$state];
    $blur=$present;$blur['focused']=false;$hidden=$blur;$hidden['hidden']=true;
    $batch=['collector'=>'tab_00001','events'=>[$e('e1','blur',0,$blur),$e('e2','hidden',1,$hidden),$e('e3','fullscreen_exit',2,$hidden),$e('e4','focus',3,$present)],'heartbeat'=>['id'=>'hb1','occurredAt'=>$stamp(3),'state'=>$present]];
    $now+=4;$g->events(7,$id,$batch);$g->events(7,$id,$batch);$m=$g->monitor(5,$scope);$ok($m['items'][0]['focus']['departures']===1,$prefix.'hidden blur fullscreen union dedup one episode');
    $ok(count($repo->events($id))===4,$prefix.'raw ids dedup and unchanged heartbeat no rows');
    $bad=$batch;$bad['events'][0]['state']=$hidden;$fails(fn()=>$g->events(7,$id,$bad),409,$prefix.'same raw id conflicting snapshot rejected');
    $handoff=$g->handoff(7,$id,$ref+['collector'=>'tab_00001'],'handoff:1');parse_str(parse_url($handoff['url'],PHP_URL_QUERY),$q);
    $ok($handoff['actualVisitVerified']===false,$prefix.'click is not proof of resource visit');
    $r=$g->guard(7,['kind'=>'route','key'=>'tool.show','query'=>$q]);$ok($r['handoffConfirmed']===true,$prefix.'actual authorized tool request confirms handoff');
    $g->events(7,$id,['collector'=>'tab_00001','events'=>[$e('e5','blur',5,$blur)+['handoff'=>$handoff['handoff']]]]);
    $m=$g->monitor(5,$scope);$ok($m['items'][0]['focus']['departures']===1&&$m['items'][0]['focus']['state']==='allowed_resource',$prefix.'confirmed handoff suppresses only its source episode');
    $now+=46;$m=$g->monitor(5,$scope);$ok($m['items'][0]['focus']['connection']==='delayed',$prefix.'connection delayed distinguished from departure');
    $fails(fn()=>$g->command(7,['operation'=>'release','participationId'=>$id,'requestId'=>'release:self','reason'=>'self']),403,$prefix.'student cannot release control');
    $cmd=['operation'=>'extend','participationId'=>$id,'requestId'=>'extend:01','reason'=>'교사 확인','restrictionExpiresAt'=>Policy::stamp($now+700)];$r=$g->command(5,$cmd);$again=$g->command(5,$cmd);$ok($r['participation']['revision']===$again['participation']['revision'],$prefix.'extend retry mutates once');
    $now+=701;$r=$g->resume(7,$ctx);$ok(!$r['managed']&&$r['participation']['status']==='expired'&&$state==='active',$prefix.'fixed expiry releases only common control');
    $ok($g->guard(7,['kind'=>'route','key'=>'unrelated'])['allowed'],$prefix.'native can continue after control expiry');
    $ok(!$g->prepare(7,$scope,'prepare:expired')['managed'],$prefix.'same generation never recontrolled');
    $state='finished';$end=$g->end(7,$ctx,'end:old1');$ok(!$end['managed'],$prefix.'end old context is idempotent');
    $terminalBefore=$repo->lease($id);$g->command(5,['operation'=>'release','participationId'=>$id,'requestId'=>'release:terminal','reason'=>'종료 기록 확인']);$terminalAfter=$repo->lease($id);
    $ok($terminalAfter['status']===$terminalBefore['status']&&$terminalAfter['endedAt']===$terminalBefore['endedAt']&&$terminalAfter['revision']===$terminalBefore['revision'],$prefix.'authorized repeated release preserves terminal status and original end time');
    $attempt='run:002';$state='not_started';$p2=$g->prepare(7,$scope,'prepare:new');$state='active';$c2=$scope+['student'=>7,'attempt'=>$attempt];$g->begin(7,$c2,$p2['reservationId'],'begin:new');
    $attempt='run:001';$state='finished';$g->end(7,$ctx,'end:retry');$ok($repo->actorLease(7)['id']===$p2['reservationId'],$prefix.'old receipt retry never ends new attempt');
    $allow=false;$fails(fn()=>$g->state(8) && $g->resume(7,$c2),403,$prefix.'permissions rechecked on retry');$allow=true;
    $g->command(5,['operation'=>'release','participationId'=>$p2['reservationId'],'requestId'=>'release:new','reason'=>'후속 경계 검사']);
    $revision=2;
    foreach([[false,'required',false],[true,'unrestricted',true],[false,'unrestricted',true]]as$i=>[$monitoring,$accessMode,$aiHelp]){
        $scope['deployment']='combination:'.$i;$state='not_started';$attempt='combo:'.$i;
        $pol=Policy::defaults();$pol['monitoring']=$monitoring;$pol['access']=$accessMode;$pol['aiHelp']=$aiHelp;
        $g->savePolicy(5,$draft,$pol,$revision,'save:combo'.$i);++$revision;$g->freezePolicy(5,$scope,$revision,'freeze:combo'.$i);
        $prepared=$g->prepare(7,$scope,'prepare:combo'.$i);$state='active';$context=$scope+['student'=>7,'attempt'=>$attempt];$g->begin(7,$context,$prepared['reservationId'],'begin:combo'.$i);
        $out=$g->events(7,$prepared['reservationId'],['collector'=>'tab_combo1','events'=>[]]);
        $ok($out['collected']===$monitoring,$prefix.'monitoring independent combination '.$i);
        $ok($g->guard(7,['kind'=>'route','key'=>'unrelated'])['allowed']===($accessMode==='unrestricted'),$prefix.'access independent combination '.$i);
        $state='finished';$g->end(7,$context,'end:combo'.$i);
    }
    $scope['deployment']='immediate-finish';$attempt='instant';$state='not_started';$g->freezePolicy(5,$scope,$revision,'freeze:instant');$p=$g->prepare(7,$scope,'prepare:instant');$state='finished';
    $r=$g->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$p['reservationId'],'begin:instant');$ok($r['participation']['status']==='ended'&&$repo->actorLease(7)===null,$prefix.'native finishes before common begin without stuck reservation');
    $scope['deployment']='async-finish';$attempt='async';$state='not_started';$pol=Policy::defaults();$g->savePolicy(5,$draft,$pol,$revision,'save:async1');++$revision;$g->freezePolicy(5,$scope,$revision,'freeze:async');$p=$g->prepare(7,$scope,'prepare:async');$state='active';$g->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$p['reservationId'],'begin:async');$state='finished';
    $m=$g->monitor(5,$scope);$ok($m['items'][0]['participation']['status']==='ended'&&$repo->actorLease(7)===null,$prefix.'teacher monitor reconciles signed native finish without student impersonation');
    $scope['deployment']='fullscreen-required';$attempt='full';$state='not_started';$pol['fullscreen']='required';$g->savePolicy(5,$draft,$pol,$revision,'save:full01');++$revision;$g->freezePolicy(5,$scope,$revision,'freeze:full01');
    $fails(fn()=>$g->prepare(7,$scope,'prepare:no-full',['fullscreenSupported'=>false,'fullscreenReady'=>false]),409,$prefix.'unsupported fullscreen blocks before native start');$ok($state==='not_started'&&$repo->actorLease(7)===null,$prefix.'fullscreen failure consumes no native time or lease');
    $p=$g->prepare(7,$scope,'prepare:full-yes',['fullscreenSupported'=>true,'fullscreenReady'=>true]);$state='active';$fullContext=$scope+['student'=>7,'attempt'=>$attempt];$g->begin(7,$fullContext,$p['reservationId'],'begin:full-yes');
    $g->events(7,$p['reservationId'],['collector'=>'tab_full1','events'=>[['id'=>'forged-policy','kind'=>'snapshot','occurredAt'=>Policy::stamp($now),'state'=>['hidden'=>false,'focused'=>true,'fullscreen'=>false,'fullscreenRequired'=>false]]]]);
    $fullEvents=$repo->events($p['reservationId']);$m=$g->monitor(5,$scope);$ok($fullEvents[0]['state']['fullscreenRequired']===true&&$m['items'][0]['focus']['departures']===1,$prefix.'pinned fullscreen requirement overrides forged client false');$state='finished';$g->end(7,$fullContext,'end:full-yes');
    $scope=['source'=>'test-addon','assignment'=>'new-default','deployment'=>'default-target'];$draft=$scope;$draft['deployment']='draft';$p=$g->freezePolicy(5,$scope,0,'freeze:default');$ok($p['pinnedRevision']===1&&$p['policy']===Policy::defaults(),$prefix.'new required deployment pins revision-zero recommended defaults');
    $state='not_started';$preparationRevision='initial';$r=$g->prepare(7,$scope,'prepare:race1');$preparationRevision='reopen-receipt:2';$state='active';$attempt='reopened';
    $fails(fn()=>$g->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$r['reservationId'],'begin:race1'),409,$prefix.'native reopen after prepare cannot bind old reservation');
    $ok($repo->lease($r['reservationId'])['context']===null&&$state==='active',$prefix.'reopen mismatch does not mutate native answers or bind another generation');
    $g->command(5,['operation'=>'release','participationId'=>$r['reservationId'],'requestId'=>'release:race1','reason'=>'변경된 준비 복구']);
    $r=$g->prepare(7,$scope,'prepare:known1');$attempt='different';$fails(fn()=>$g->begin(7,$scope+['student'=>7,'attempt'=>$attempt],$r['reservationId'],'begin:known1'),409,$prefix.'known native attempt captured before prepare cannot be substituted');
    $ok($r['participation']['preparationRevision']==='reopen-receipt:2',$prefix.'authorized prepared DTO exposes immutable recovery tag');
    $g->command(5,['operation'=>'release','participationId'=>$r['reservationId'],'requestId'=>'release:known1','reason'=>'후속 도구 검사']);
    $scope['deployment']='tool-boundary';$state='not_started';$attempt='tool:01';$policy=Policy::defaults();$policy['resources']=[$ref];$g->savePolicy(5,$draft,$policy,1,'save:tool01');$g->freezePolicy(5,$scope,2,'freeze:tool01');$toolFrames=[['resource'=>$ref,'origin'=>'self']];
    $r=$g->prepare(7,$scope,'prepare:tool01');$state='active';$toolContext=$scope+['student'=>7,'attempt'=>$attempt];$g->begin(7,$toolContext,$r['reservationId'],'begin:tool01');
    $toolValue=['id'=>'tool-blur','kind'=>'blur','occurredAt'=>Policy::stamp($now),'state'=>$present,'tool'=>['resource'=>$ref,'origin'=>'self']];$g->events(7,$r['reservationId'],['collector'=>'tab_tool1','events'=>[$toolValue]]);$m=$g->monitor(5,$scope);
    $ok($m['items'][0]['focus']['departures']===0&&$m['items'][0]['focus']['state']==='tool_pending',$prefix.'approved visible frame blur is uncertain tool focus not departure or definite present');
    ++$now;$toolValue['id']='tool-hidden';$toolValue['kind']='hidden';$toolValue['occurredAt']=Policy::stamp($now);$g->events(7,$r['reservationId'],['collector'=>'tab_tool1','events'=>[$toolValue]]);$m=$g->monitor(5,$scope);$ok($m['items'][0]['focus']['departures']===1&&$m['items'][0]['focus']['state']==='away',$prefix.'tool permission never exempts actual hidden event');
    $toolValue['id']='forged-tool';$toolValue['tool']['origin']='https://other.example';$fails(fn()=>$g->events(7,$r['reservationId'],['collector'=>'tab_tool1','events'=>[$toolValue]]),403,$prefix.'unregistered tool origin rejected');
    $ok($svc->recovery(7,$r['reservationId'])['actions']===[],$prefix.'normal student recovery exposes no teacher mutation');$selfOwner=true;$recovery=$svc->recovery(7,$r['reservationId']);$ok(in_array('release',$recovery['actions'],true)&&in_array('extend',$recovery['actions'],true),$prefix.'teacher self-assessment recovery uses exact native ownership');
    $ok(!$g->guard(7,['kind'=>'action','key'=>'teacher.destroy'])['allowed'],$prefix.'self-owner recovery does not unlock general teacher commands');
    $g->command(7,['operation'=>'release','participationId'=>$r['reservationId'],'requestId'=>'release:self-owner','reason'=>'본인 검토 종료']);$ok($state==='active'&&$repo->lease($r['reservationId'])['status']==='released',$prefix.'explicit self-owner release leaves native answers and time running');
    $scope['deployment']='terminal-provenance';$state='not_started';$attempt='original';$toolFrames=[];$g->freezePolicy(5,$scope,2,'freeze:provenance');$prepared=$g->prepare(7,$scope,'prepare:provenance');
    $cancel=['operation'=>'prepare.cancel','participationId'=>$prepared['reservationId'],'requestId'=>'cancel:provenance','reason'=>'시작 전 취소'];$first=$g->command(7,$cancel);$again=$g->command(7,$cancel);$ok($first['participation']['revision']===$again['participation']['revision'],$prefix.'cancel original request replay mutates once');
    $state='active';$attempt='later-owned-attempt';$context=$scope+['student'=>7,'attempt'=>$attempt];$fails(fn()=>$g->begin(7,$context,$prepared['reservationId'],'begin:unproven'),409,$prefix.'terminal prepared cannot bind unrelated owned native generation without provenance');
    $reservationProof='00000000-0000-4000-a000-000000000000';$fails(fn()=>$g->begin(7,$context,$prepared['reservationId'],'begin:other-proof'),409,$prefix.'different native reservation proof rejected');
    $reservationProof=$prepared['reservationId'];$result=$g->begin(7,$context,$prepared['reservationId'],'begin:exact-proof');$ok(!$result['managed']&&$result['participation']['context']===$context,$prefix.'exact persisted terminal-prepared provenance recovers native without recontrol');
    $reservationProof=null;
    $lastSecond=['id'=>'late-last-millisecond','kind'=>'blur','occurredAt'=>substr(Policy::stamp($now),0,-1).'.900Z','state'=>$blur];$g->events(7,$prepared['reservationId'],['collector'=>'tab_late1','events'=>[$lastSecond]]);$ok(count(array_filter($repo->events($prepared['reservationId']),static fn($e)=>$e['id']==='late-last-millisecond'))===1,$prefix.'delayed last event in recorded final second is preserved');
    $lastSecond['id']='outside-end';$lastSecond['occurredAt']=Policy::stamp($now+1);$fails(fn()=>$g->events(7,$prepared['reservationId'],['collector'=>'tab_late1','events'=>[$lastSecond]]),409,$prefix.'event in following ended second remains rejected');
    $base=['collector'=>'tab_order1','seenAt'=>$now,'observedMicros'=>$now*1000000,'observationOrder'=>2,'state'=>$present];$repo->saveCollector($prepared['reservationId'],'tab_order1',$base);
    $older=$base;$older['seenAt']=$now+1;$older['observationOrder']=1;$older['state']=$blur;$repo->saveCollector($prepared['reservationId'],'tab_order1',$older);
    $cache=array_values(array_filter($repo->collectors($prepared['reservationId']),static fn($c)=>$c['collector']==='tab_order1'))[0];$ok($cache['state']===$present&&$cache['observationOrder']===2&&$cache['seenAt']===$now+1,$prefix.'late same-millisecond heartbeat updates liveness without rolling back newer snapshot');
    $rows=[];foreach([[3,'blur',$blur],[1,'blur',$blur],[2,'focus',$present]]as$i=>[$order,$kind,$snapshot]){$value=Observations::event(['id'=>'ordered:'.$order,'kind'=>$kind,'occurredAt'=>Policy::stamp($now),'order'=>$order,'state'=>$snapshot],'tab_order1',$now);$value['sequence']=$i+1;$rows[]=$value;}
    $cold=Observations::summary($rows,[$cache],$now+1,true,true);$ok($cold['departures']===2&&$cold['state']==='away',$prefix.'same-millisecond independent leave-return-leave retains capture order after cold replay and older cache');
    if($db!==null){
        $nativeRepo=new \CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\NativeParticipationRepository($db);$nativeRepo->bindRun($scope+['student'=>7,'attempt'=>'privacy:run'],'10000000-0000-4000-a000-000000000000');
        foreach([5,7]as$user){$db->insert('assessment_participation_quiz_access_grants',['scope_key'=>'privacy','actor_id'=>$user,'expires_epoch'=>$now+60,'state_json'=>'{}']);}
        $repo->audit(['key'=>'privacy-teacher','actor'=>7,'operation'=>'lease.ack','at'=>$now,'participationId'=>'other-student-record','reason'=>'개인 메모']);
        $erasure=new \CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\ParticipationAccountErasure($db);$erasure->anonymize(7,'old-login','anonymous');
        $ok($erasure->verify(7,'anonymous')&&$db->value('SELECT COUNT(*) FROM assessment_participation_events')==0,$prefix.'authorized account erasure removes own observations, leases, commands and native bindings');
        $remaining=$db->row('SELECT actor_id,state_json FROM assessment_participation_audit WHERE participation_id=%s',['other-student-record']);$ok((int)$remaining['actor_id']===0&&!isset(json_decode($remaining['state_json'],true)['reason'])&&$db->value('SELECT COUNT(*) FROM assessment_participation_quiz_access_grants WHERE actor_id=5')==1,$prefix.'erasure preserves other users and anonymizes teacher action without private free text');
    }
}
echo 'PASS '.$checks." participation checks\n";
