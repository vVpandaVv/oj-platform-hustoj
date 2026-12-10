<?php
declare(strict_types=1);
ob_start();require __DIR__.'/participation.php';ob_end_clean();
use CodingPanda\OjResearch\Application\{ResearchService,PilotService,Participation};
use CodingPanda\OjResearch\Infrastructure\{WordPressResearchRepository,WordPressStudyArchiveStore};
use CodingPanda\OjResearch\Presentation\{ResearchActionHandler,PilotActions,ResearchWorkbar};
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{ActionAccessGuard,UserIdentity};
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

final class ArchiveResearchDatabase implements ApplicationDatabase {
    public array $queries=[];public PDO $pdo;
    public function __construct(private ParticipationResearchSql $base){$this->pdo=$base->pdo;}
    public function row(string $sql,array $v=[]):?array{$this->queries[]=$sql;return $this->base->row($sql,$v);}
    public function rows(string $sql,array $v=[]):array{$this->queries[]=$sql;return $this->base->rows($sql,$v);}
    public function value(string $sql,array $v=[]):mixed{$this->queries[]=$sql;return $this->base->value($sql,$v);}
    public function insert(string $t,array $d,array $f=[]):int{return $this->base->insert($t,$d,$f);}
    public function update(string $t,array $d,array $w,array $f=[],array $wf=[]):int{return $this->base->update($t,$d,$w,$f,$wf);}
    public function delete(string $t,array $w,array $f=[]):int{return $this->base->delete($t,$w,$f);}
    public function beginTransaction():void{$this->base->beginTransaction();}public function commit():void{$this->base->commit();}public function rollBack():void{$this->base->rollBack();}
}
final class ArchiveOptionDatabase {
    public string $options='wp_options',$last_error='';public bool $fail=false;
    public function __construct(public PDO $pdo){$pdo->exec('CREATE TABLE wp_options(option_name TEXT PRIMARY KEY,option_value TEXT,autoload TEXT)');}
    public function prepare(string $s,...$v):string{return preg_replace_callback('/%[ds]/',function($m)use(&$v){$x=array_shift($v);return $m[0]==='%d'?(string)(int)$x:$this->pdo->quote((string)$x);},$s);}
    public function get_var(string $s):mixed{$this->last_error='';if($this->fail){$this->last_error='injected';return null;}$v=$this->pdo->query($s)->fetchColumn();return $v===false?null:$v;}
    public function query(string $s):int|false{if($this->fail)return false;return $this->pdo->exec(str_replace('INSERT IGNORE','INSERT OR IGNORE',$s));}
}
$sql=new ArchiveResearchDatabase(new ParticipationResearchSql());$store=new WordPressResearchRepository($sql);$optionDb=new ArchiveOptionDatabase($sql->pdo);$archiveStore=new WordPressStudyArchiveStore($optionDb);
$groups=new ResearchGroups();$features=new ResearchFeatures();$clock=new ResearchClock();$router=new ResearchRouter();
$service=new ResearchService($store,$groups,$learning,new ResearchUsers(),new ResearchPermissions(),$features,$router,$clock,$archiveStore);
$pilot=new PilotService($service,$store,$learning,$learning,$features,$router,$clock);$service->attachPilot($pilot);
$sources=new CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\SourceRegistry();
$common=new CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\ParticipationService(new CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository(),$sources,fn()=>$clock->now()->getTimestamp());
$gateway=new CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway('oj-research',$common,['script'=>'/participation.js','style'=>'/participation.css','api'=>'/participation','nonce'=>'fixture']);
$native=new Participation($service,$pilot,$store,$gateway,$clock);$sources->register('oj-research',$native->authorize(...));
$independent=['title'=>'독립 평가 보관 검증','groups'=>[1,2],'raters'=>[2,3],'lessons'=>[['problems'=>[1000],'check'=>'근거를 설명하세요.']],'pretest'=>'사전 과제','posttest'=>'사후 과제','delayed'=>'지연 과제','analysis_plan'=>'합성 자료 검증','consent_reference'=>'fixture-consent'];
$independentId=$service->create(1,$independent);$rev=fn(int$id)=>$store->study($id)['revision'];
$policy=$gateway->policy(1,Participation::scope($independentId,'draft'));$policy['policy']['monitoring']=false;$policy['policy']['restrictionExpiresAt']='2027-12-05T02:00:00Z';$gateway->savePolicy(1,Participation::scope($independentId,'draft'),$policy['policy'],0,'archive-policy-independent');
$service->enroll(1,$independentId,$rev($independentId),[10,11]);$service->transition(1,$independentId,$rev($independentId),'pretest');$native->startIndependent(10,$independentId,$rev($independentId));$service->submitAnswer(10,$independentId,$rev($independentId),'print(0)','원본 답안과 근거');
$task=$service->ratingTasks(2)[0];foreach([2,3]as$rater)$service->rate($rater,$independentId,$task['blind_id'],array_fill_keys(array_keys(CodingPanda\OjResearch\Domain\ResearchProtocol::RUBRIC),0));
$pilotInput=['title'=>'파일럿 평가 보관 검증','groups'=>[1,2],'practice'=>[1000],'pretest'=>[2000],'posttest'=>[3000],'lessons_count'=>1,'notes'=>['consent'=>'fixture-consent','analysis'=>'합성 검증'],'request_limit'=>1];
$pilotId=$pilot->save(1,0,0,$pilotInput);$policy=$gateway->policy(1,Participation::scope($pilotId,'draft'));$policy['policy']['monitoring']=false;$policy['policy']['restrictionExpiresAt']='2027-12-05T02:00:00Z';$gateway->savePolicy(1,Participation::scope($pilotId,'draft'),$policy['policy'],0,'archive-policy-pilot');
$pilot->enroll(1,$pilotId,$rev($pilotId),[12,13]);$pilot->transition(1,$pilotId,$rev($pilotId),'pretest');$pilot->timer(12,$pilotId,$rev($pilotId),2000,'start');$pilot->bindSubmission(12,2000,54321);
$urls=new class implements ActionUrlProvider{public function actionUrl():string{return '/action';}public function ajaxUrl():string{return '/ajax';}};
$security=new class implements ActionSecurity{public function hiddenFields(string $key):string{return '<input type="hidden" name="action" value="'.$key.'"><input type="hidden" name="_wpnonce" value="archive-fixture">';}public function verify(string $key,HttpRequest $r):bool{return $r->bodyString('_wpnonce')==='archive-fixture';}};
$guard=new class implements ActionAccessGuard{public int$actor=1;public function verifyNonce(string$key,HttpRequest$r):void{if($r->bodyString('_wpnonce')!=='archive-fixture')throw new DomainException('Invalid nonce');}public function authenticatedActor(string$key,HttpRequest$r):UserIdentity{$this->verifyNonce($key,$r);return new UserIdentity($this->actor,'user'.$this->actor,'','Fixture');}public function actor(string$key,HttpRequest$r,string$cap):UserIdentity{return $this->authenticatedActor($key,$r);}public function throttle(string$s,string$i,int$l,int$w):void{}};
$errors=new class implements CodingPanda\OjPlatform\Kernel\Error\ErrorReporter{public function report(Throwable$error):void{throw$error;}};
$handler=new ResearchActionHandler($service,$guard,$errors,new PilotActions($service,$pilot));
$action=fn(array$body)=>$handler->handle(new HttpRequest('POST','/action',[],$body));
$controls=fn(int$id)=>ResearchWorkbar::render($store->study($id)['title']).ResearchWorkbar::archiveControls($service,$urls,$security,1,$store->study($id));
$accounts=new class implements CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider{public int$actor=1;public function current():CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount{return new CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount(new UserIdentity($this->actor,'user'.$this->actor,'','Fixture'),null);}};
$pages=new class implements CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder,CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder{
 public function respond(string$t,string$c,string$m,HttpRequest$r,int$s=200):CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse{return CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($c,$s);}
 public function guest(string$t,string$c,HttpRequest$r,int$s=200):CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse{return CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($c,$s);}
 public function authenticated(string$t,string$c,HttpRequest$r,int$s=200):CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse{return CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($c,$s);}};
$pilotPages=new CodingPanda\OjResearch\Presentation\PilotPages($service,$pilot,$urls,$security);
$view=new CodingPanda\OjResearch\Presentation\ResearchPageHandler($service,$accounts,$pages,$pages,$urls,$security,$pilotPages);
$render=static function(int$id,int$actor=1)use($view,$accounts):array{
 $accounts->actor=$actor;$public=$actor!==1;$key=$public?'research.index':'console.research.show';
 $route=new CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition($key,new CodingPanda\OjPlatform\Kernel\Module\ModuleId('research'),'research',$public?'/research':'/oj-console/research', $public?CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteArea::PublicArea:CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteArea::Console,['GET'],CodingPanda\OjPlatform\Modules\AccessRouter\Contract\AuthenticationRequirement::Authenticated,'html');
 $result=$view->handle(new CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch($route,['study_id'=>(string)$id]),new HttpRequest('GET',$route->path()));return['html'=>$result->body(),'status'=>$result->status()];
};
$nativeBytes=static function()use($sql):array{$out=[];foreach(['research_studies','research_participants','research_records']as$t)$out[$t]=$sql->pdo->query('SELECT * FROM '.$t.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);return$out;};
if(in_array('--bridge',$argv,true)){
 while(($line=fgets(STDIN))!==false){try{$request=json_decode($line,true,32,JSON_THROW_ON_ERROR);$id=(int)($request['id']??$independentId);$guard->actor=(int)($request['actor']??1);$data=match($request['op']){
  'page'=>$render($id,$guard->actor)+['state'=>$service->archiveState(1,$id)],
  'action'=>(static function()use($action,$request){$r=$action($request['body']);return['status'=>$r->status(),'headers'=>$r->headers(),'body'=>$r->body()];})(),
  'state'=>['ids'=>[$independentId,$pilotId],'bytes'=>hash('sha256',serialize($nativeBytes())),'independentVisible'=>$service->learner(10)!==null,'pilotVisible'=>$pilot->learner(12)!==null,'boundVisible'=>$service->studentMayViewSubmission(12,54321)],
  default=>throw new DomainException('Unknown fixture operation')};echo json_encode(['status'=>200,'data'=>$data],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
 }catch(Throwable$error){echo json_encode(['status'=>500,'error'=>$error->getMessage()],JSON_UNESCAPED_UNICODE)."\n";}flush();}return;
}
$archiveChecks=0;$check=static function(bool$ok,string$msg)use(&$archiveChecks):void{if(!$ok)throw new RuntimeException($msg);++$archiveChecks;};
$before=$nativeBytes();$check($service->studentMayViewSubmission(12,54321)&&$service->studentMayViewSubmission(12,54322),'Active exact binding and unrelated submission remain visible');
foreach([$independentId,$pilotId]as$id){$saved=$service->setArchived(1,$id,0,true,'archive-test-command-'.$id);$check($saved['archived']&&$saved['revision']===1,'Native reversible archive persists independently');$check($service->setArchived(1,$id,0,true,'archive-test-command-'.$id)===$saved,'Archive command retry is idempotent');}
$check($nativeBytes()===$before,'Archive does not change native study phase, revision, protocol, participant identity, answers, zero rubric or report records');
$check($service->learner(10)===null&&$service->workspaceStudyFor(10,[1,2])===null&&$pilot->learner(12)===null&&$pilot->learnerRecords(12)===[],'Both independent and pilot student list, direct workspace and record paths hide archived evaluations');
researchDenied(fn()=>$service->submitAnswer(11,$independentId,$rev($independentId),'answer','reason'),'Archived independent direct answer denied');
researchDenied(fn()=>$pilot->timer(12,$pilotId,$rev($pilotId),2000,'start'),'Archived pilot direct timer denied');
researchDenied(fn()=>$native->authorize(10,Participation::scope($independentId,'pretest:0')+['student'=>10],'policy.read'),'Archived independent participation denied');
$check(!$service->studentMayViewSubmission(12,54321)&&$service->studentMayViewSubmission(12,54322),'Only exact archived judge binding is denied, never another attempt at the same public problem');
$zero=$service->outcome($store->study($independentId),$store->activeForUser(10),'pretest');$check($zero['status']==='scored'&&(float)$zero['score']===0.0&&$service->managed(1,$pilotId)['id']===$pilotId,'Teacher still reads original zero rubric and same pilot record');
foreach([10,2]as$actor)researchDenied(fn()=>$service->setArchived($actor,$pilotId,1,false,'forbidden-archive-'.$actor),'Student/rater cannot restore evaluation');
$groups->authorized=false;researchDenied(fn()=>$service->setArchived(1,$pilotId,1,false,'revoked-archive-01'),'Restore requires current group management');$groups->authorized=true;
researchDenied(fn()=>$service->setArchived(1,$pilotId,0,false,'stale-archive-001'),'Stale restore CAS rejected');
$bad=$action(['operation'=>'visibility.set','study_id'=>$pilotId,'archive_revision'=>1,'archived'=>'0','command_id'=>'nonce-archive-001']);$check($bad->status()!==302&&$service->studentHidden($pilotId),'Actual action rejects missing nonce without changing archive');
foreach([$independentId,$pilotId]as$id){$response=$action(['operation'=>'visibility.set','study_id'=>$id,'archive_revision'=>1,'archived'=>'0','command_id'=>'restore-action-'.$id,'_wpnonce'=>'archive-fixture']);$check($response->status()===302&&!$service->studentHidden($id),'Real authenticated action restores the same ID without privacy de-anonymization');}
$check($nativeBytes()===$before&&$service->learner(10)!==null&&$pilot->learner(12)!==null&&$service->studentMayViewSubmission(12,54321),'Restore reveals exactly original permitted material and preserves native grade/source bytes');
$groups->members[1]=array_values(array_diff($groups->members[1],[12]));$check(!$service->studentMayViewSubmission(12,54321),'Restored judge source rechecks current group membership');$groups->members[1][]=12;
$person=$store->activeForUser(12);$store->updateParticipant($person['id'],['user_id'=>0,'active_user_id'=>null]);$check(!$service->studentMayViewSubmission(12,54321),'Anonymized participant cannot revive a judge-bound answer through identity-filter bypass');$store->updateParticipant($person['id'],['user_id'=>12,'active_user_id'=>12]);
$sql->pdo->beginTransaction();$load=$sql->pdo->prepare('INSERT INTO research_records(study_id,participant_id,event_key,kind,data,created_at)VALUES(?,?,?,\'pilot.submission\',\'unrelated invalid JSON never hydrated\',\'2026-12-05\')');
for($n=0;$n<20000;++$n)$load->execute([$pilotId,$person['id'],hash('sha256','binding:'.(900000+$n))]);$sql->pdo->commit();
$definition=array_values(array_filter(require dirname(__DIR__,2).'/config/schema.php',static fn($s)=>$s['name']==='research_records'))[0];$index=array_values(array_filter($definition['indexes'],static fn($i)=>$i['name']==='ix_research_submission_binding'))[0];$sql->pdo->exec('CREATE INDEX '.$index['name'].' ON research_records('.implode(',',$index['columns']).')');$sql->pdo->exec('ANALYZE');
$sql->queries=[];$service->studentMayViewSubmission(12,54321);$query=array_values(array_filter($sql->queries,static fn($q)=>str_starts_with($q,'SELECT r.study_id')))[0];$plan=implode(' | ',array_column($sql->pdo->query('EXPLAIN QUERY PLAN '.str_replace(['%s'],["'".hash('sha256','binding:54321')."'"],str_replace('r.kind=%s',"r.kind='pilot.submission'",$query)))->fetchAll(PDO::FETCH_ASSOC),'detail'));
$check(str_contains($plan,'ix_research_submission_binding'),'Actual global binding query uses the additive digest index beside 20,000 unrelated opaque records');
$optionDb->fail=true;$failedClosed=false;try{$service->studentMayViewSubmission(12,54321);}catch(RuntimeException){$failedClosed=true;}$optionDb->fail=false;$check($failedClosed,'Unavailable live archive metadata never becomes a visible native judge result');
$legacy=$store->study($pilotId);$legacy['status']='archived';$store->updateStudy($legacy,$legacy['revision']);$store->updateParticipant($person['id'],['active_user_id'=>null]);researchDenied(fn()=>$service->setArchived(1,$pilotId,2,false,'privacy-restore-001'),'Existing terminal privacy archive cannot restore participant identity');$check($store->activeForUser(12)===null,'No de-anonymization or re-enrollment occurs');
echo "Research archive visibility: $archiveChecks checks passed (actual native SQLite/store/action, exact judge bindings, rubric zero, immutable source, restore and SQLite index plan; WordPress/context/AI fixtures).\n";
