<?php
declare(strict_types=1);
require dirname(__DIR__).'/Unit/research-pilot.php';
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjResearch\Infrastructure\WordPressResearchRepository;
use CodingPanda\OjResearch\Application\Participation;

final class ParticipationResearchSql implements ApplicationDatabase {
    public PDO $pdo;
    public function __construct(){
        $this->pdo=new PDO('sqlite::memory:');$this->pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE research_studies(id INTEGER PRIMARY KEY AUTOINCREMENT,title TEXT,owner_id INTEGER,status TEXT,revision INTEGER,data TEXT,created_at TEXT,updated_at TEXT);
            CREATE TABLE research_participants(id INTEGER PRIMARY KEY AUTOINCREMENT,study_id INTEGER,user_id INTEGER,group_id INTEGER,active_user_id INTEGER UNIQUE,pseudonym TEXT,arm TEXT,consent TEXT,baseline TEXT);
            CREATE TABLE research_records(id INTEGER PRIMARY KEY AUTOINCREMENT,study_id INTEGER,participant_id INTEGER,event_key TEXT,kind TEXT,data TEXT,created_at TEXT,UNIQUE(study_id,event_key))');
    }
    private function query(string $sql,array $values):PDOStatement{$sql=preg_replace('/ FOR UPDATE$/D','',$sql);$sql=preg_replace('/%[sdf]/','?',$sql);$q=$this->pdo->prepare($sql);$q->execute($values);return $q;}
    public function row(string $sql,array $values=[]):?array{return $this->query($sql,$values)->fetch(PDO::FETCH_ASSOC)?:null;}
    public function rows(string $sql,array $values=[]):array{return $this->query($sql,$values)->fetchAll(PDO::FETCH_ASSOC);}
    public function value(string $sql,array $values=[]):mixed{return $this->query($sql,$values)->fetchColumn();}
    public function insert(string $table,array $data,array $formats=[]):int{$this->query('INSERT INTO '.$table.'('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));return (int)$this->pdo->lastInsertId();}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{return $this->query('UPDATE '.$table.' SET '.implode(',',array_map(static fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),[...array_values($data),...array_values($where)])->rowCount();}
    public function delete(string $table,array $where,array $whereFormats=[]):int{return $this->query('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),array_values($where))->rowCount();}
    public function beginTransaction():void{$this->pdo->beginTransaction();}public function commit():void{$this->pdo->commit();}public function rollBack():void{$this->pdo->rollBack();}
}
$sql=new ParticipationResearchSql();$store=new WordPressResearchRepository($sql);$clock=new ResearchClock();$clock->time=new DateTimeImmutable('2026-12-05T00:00:00Z');$groups=new ResearchGroups();$features=new ResearchFeatures();$router=new ResearchRouter();
$service=new CodingPanda\OjResearch\Application\ResearchService($store,$groups,$learning,new ResearchUsers(),new ResearchPermissions(),$features,$router,$clock);
$pilot=new CodingPanda\OjResearch\Application\PilotService($service,$store,$learning,$learning,$features,$router,$clock);$service->attachPilot($pilot);
$sources=new SourceRegistry();$common=new ParticipationService(new MemoryParticipationRepository(),$sources,fn()=>$clock->now()->getTimestamp());
$gateway=new AddonParticipationGateway('oj-research',$common,['script'=>'/participation.js','style'=>'/participation.css','api'=>'/participation','nonce'=>'fixture']);
$native=new Participation($service,$pilot,$store,$gateway,$clock);$sources->register('oj-research',$native->authorize(...));$newChecks=0;
$check=static function(bool $ok,string $why)use(&$newChecks):void{if(!$ok)throw new RuntimeException($why);++$newChecks;echo "PARTICIPATION OK $why\n";};
$input=['title'=>'공통 참여 연구','groups'=>[1,2],'practice'=>[1000,1001],'pretest'=>[2000,2001],'posttest'=>[3000,3001],
    'lessons_count'=>1,'notes'=>['consent'=>'격리 시험 동의','analysis'=>'실제 원장 비교'],'request_limit'=>1];
$id=$pilot->save(1,0,0,$input);$revision=fn()=>$store->study($id)['revision'];
$check(Participation::required($store->study($id)),'New native pilot/classroom schema carries explicit participation marker');
$draft=Participation::scope($id,'draft');$policy=$gateway->policy(1,$draft);$policy['policy']['monitoring']=false;$policy['policy']['restrictionExpiresAt']='2026-12-05T02:00:00Z';$gateway->savePolicy(1,$draft,$policy['policy'],0,'research-policy-01');
$pilot->enroll(1,$id,$revision(),[10,11,12,13]);$baseline=$store->participants($id)[0]['baseline'];$pilot->transition(1,$id,$revision(),'pretest');
$check($gateway->policy(1,Participation::scope($id,'pretest:0'))['pinnedRevision']===1,'Native phase transition pins the actual teacher policy');
$before=count($store->records($id));researchDenied(fn()=>$pilot->timer(99,$id,$revision(),2000,'start'),'Nonparticipant start');$check(count($store->records($id))===$before,'Unauthorized start writes no native timer');
$pilot->timer(10,$id,$revision(),2000,'start');$state=$gateway->state(10);$lease=$state['participation'];$sessions=$pilot->sessions($store->study($id),$store->activeForUser(10));
$check($lease['context']['attempt']===$sessions['pretest:0:2000']['id'],'Actual SQL timer session is the native participation attempt');
$check($lease['policy']['monitoring']===false&&$lease['status']==='active','Monitoring OFF preserves the native active session');
$required=$lease['requiredResources'];$check(array_column($required,'id')===[2000,2001]&&$required[0]['revision']===$store->study($id)['data']['problem_hashes'][2000],'Only exact phase-bound problem hashes become required resources');
$pilot->timer(10,$id,$revision(),2001,'start');$check($gateway->state(10)['participation']['id']===$lease['id'],'Switching native problems in one phase preserves one assessment participation');
$check($store->participants($id)[0]['baseline']===$baseline&&$store->activeForUser(10)['consent']==='granted','Consent, original baseline and arm records remain unchanged');
$pilot->finish(10,$id,$revision());$check($gateway->state(10)['managed']===false,'Native final assessment confirmation ends participation');
$policyBefore=$store->study($id)['data']['protocol'];$groups->members[1]=[11,12,13];researchDenied(fn()=>$pilot->timer(10,$id,$revision(),2000,'start'),'Revoked member denied');$check($store->study($id)['data']['protocol']===$policyBefore,'Revocation does not alter protocol or comparison conditions');$groups->members[1]=[10,11,12,13];
$pilot->timer(11,$id,$revision(),2000,'start');$lease11=$gateway->state(11)['participation'];
$gateway->command(1,['operation'=>'release','participationId'=>$lease11['id'],'requestId'=>'teacher-release-01','reason'=>'원래 응시 복구']);
$pilot->timer(11,$id,$revision(),2001,'start');$check($gateway->state(11)['managed']===false,'Released exact native session continues without a new prepare or reapplying controls');
$s=$store->study($id);$s['data']['participationPolicyVersion']=0;$store->updateStudy($s,$s['revision']);
$pilot->timer(12,$id,$revision(),2000,'start');$check($gateway->state(12)['managed']===false,'Unmarked legacy sessions keep the original timer pathway');
$independent=['title'=>'독립 문답 참여','groups'=>[2],'raters'=>[2,3],'lessons'=>[['problems'=>[1000],'check'=>'혼자 풀이 설명']],
    'pretest'=>'사전 과제','posttest'=>'사후 과제','delayed'=>'지연 과제','analysis_plan'=>'동일 검사 비교','consent_reference'=>'격리 동의'];
$independentId=$service->create(1,$independent);$independentRev=fn()=>$store->study($independentId)['revision'];
$draft=Participation::scope($independentId,'draft');$policy=$gateway->policy(1,$draft);$policy['policy']['restrictionExpiresAt']='2026-12-05T02:00:00Z';$gateway->savePolicy(1,$draft,$policy['policy'],0,'independent-policy-1');
$service->enroll(1,$independentId,$independentRev(),[14,15]);$service->transition(1,$independentId,$independentRev(),'pretest');
$before=count($store->records($independentId));researchDenied(fn()=>$service->submitAnswer(14,$independentId,$independentRev(),'print(1)','시작 전'),'Explicit assessment start required');
$check(count($store->records($independentId))===$before,'Direct answer POST cannot bypass new independent assessment start');
$native->startIndependent(14,$independentId,$independentRev());$first=$gateway->state(14)['participation'];
$native->startIndependent(14,$independentId,$independentRev());$check($gateway->state(14)['participation']['id']===$first['id'],'Independent explicit start is idempotent and creates one real native generation');
$service->submitAnswer(14,$independentId,$independentRev(),'print(1)','학생 원문 정확 보존');
$answers=array_values(array_filter($store->records($independentId),static fn($r)=>$r['kind']==='answer.submitted'));
$check($gateway->state(14)['managed']===false&&$answers[0]['data']['code']==='print(1)'&&$answers[0]['data']['explanation']==='학생 원문 정확 보존','Original native final answer ends participation without changing raw answers or blinded records');
echo "Research participation: $newChecks actual repository/SQLite/native/common-service checks passed.\n";
