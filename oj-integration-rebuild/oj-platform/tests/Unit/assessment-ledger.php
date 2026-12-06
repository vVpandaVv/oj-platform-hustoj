<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus,CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressUserApiGateway;
use CodingPanda\OjPlatform\Modules\Groups\Application\{AssessmentLedger,ManualAssessmentService,IntegratedReportService};
use CodingPanda\OjPlatform\Modules\Groups\Contract\{AssessmentSourceReader,GroupContextAccess};
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;
use CodingPanda\OjPlatform\Shared\Clock\Clock;

$root=dirname(__DIR__,2); require_once $root.'/src/Kernel/Autoloader.php'; Autoloader::register($root);
$count=0;
$ok=static function(bool $value,string $message) use (&$count):void { ++$count; if(!$value){throw new RuntimeException($message);} };
$no=static function(callable $call,string $message) use($ok):void {try{$call();}catch(DomainException){$ok(true,$message);return;}$ok(false,$message);};
function get_users(array $query):array {return array_map(static fn($id)=>(object)['ID'=>$id,'user_login'=>'s'.$id,'display_name'=>'학생'.$id],$query['include']);}
$db=new class implements ApplicationDatabase {
    public PDO $pdo;
    public function __construct(){$this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
    private function query(string $sql,array $values):PDOStatement {$s=$this->pdo->prepare(preg_replace('/%[dsf]/','?',str_replace(' FOR UPDATE','',$sql)));$s->execute($values);return $s;}
    public function row(string $sql,array $values=[]):?array{return $this->query($sql,$values)->fetch()?:null;}
    public function rows(string $sql,array $values=[]):array{return $this->query($sql,$values)->fetchAll();}
    public function value(string $sql,array $values=[]):mixed{return $this->query($sql,$values)->fetchColumn();}
    public function insert(string $table,array $data,array $formats=[]):int{$keys=array_keys($data);$this->query('INSERT INTO '.$table.' ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')',array_values($data));return (int)$this->pdo->lastInsertId();}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{return $this->query('UPDATE '.$table.' SET '.implode(',',array_map(static fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),[...array_values($data),...array_values($where)])->rowCount();}
    public function delete(string $table,array $where,array $whereFormats=[]):int{return $this->query('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),array_values($where))->rowCount();}
    public function beginTransaction():void{$this->pdo->beginTransaction();} public function commit():void{$this->pdo->commit();} public function rollBack():void{$this->pdo->rollBack();}
};
// Build the new tables from the actual migration contract, including its unique indexes.
foreach(require $root.'/config/groups-schema.php' as $table){
    if(!str_starts_with($table['name'],'group_assessment_') && $table['name']!=='learning_groups'){continue;}
    $columns=[];
    foreach($table['columns'] as $column){$sql='"'.$column['name'].'" '.(str_contains($column['type'],'INT')?'INTEGER':'TEXT');if(!empty($column['auto_increment'])){$sql.=' PRIMARY KEY AUTOINCREMENT';}elseif(empty($column['nullable'])){$sql.=' NOT NULL';}if(array_key_exists('default',$column)){$sql.=' DEFAULT '.($column['default']===null?'NULL':$db->pdo->quote((string)$column['default']));}$columns[]=$sql;}
    $db->pdo->exec('CREATE TABLE '.$table['name'].' ('.implode(',',$columns).')');
    foreach($table['indexes'] as $index){if(!empty($index['primary'])){continue;}$db->pdo->exec('CREATE '.(!empty($index['unique'])?'UNIQUE ':'').'INDEX '.$index['name'].' ON '.$table['name'].' ('.implode(',',$index['columns']).')');}
}
$db->insert('learning_groups',['id'=>1,'name'=>'검증반','slug'=>'test','description'=>'','enabled'=>1,'owner_user_id'=>10,'created_at'=>'2026-12-03','updated_at'=>'2026-12-03']);
$groups=new class implements GroupContextAccess {
    public array $members=[20,21];
    public function findById(int $id):?LearningGroup{return $id===1?LearningGroup::fromRow(['id'=>1,'name'=>'검증반','enabled'=>1,'school_id'=>1]):null;}
    public function canManage(int $actor,LearningGroup $group):bool{return $actor===10;}
    public function managedBy(int $actor):array{return [$this->findById(1)];} public function learningBy(int $actor):array{return [$this->findById(1)];}
    public function activeLearnerUserIds(int $id):array{return $this->members;} public function isActiveMember(int $id,int $user):bool{return in_array($user,$this->members,true);}
    public function relationOf(int $actor,LearningGroup $group):string{return $actor===10?'owner':'learner';}
};
$accounts=new class implements CurrentAccountProvider {public int $id=10;public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->id,'u'.$this->id,'','사용자'),new UserProfile($this->id,null,null,AccessStatus::Active,false));}};
$clock=new class implements Clock {public function now():DateTimeImmutable{return new DateTimeImmutable('2026-12-03 10:00:00',new DateTimeZone('UTC'));}};
$sources=new class implements AssessmentSourceReader {public bool $complete=true;public array $records=[];public function group(int $actor,int $group,array $selection):array{return ['complete'=>$this->complete,'issues'=>[],'providers'=>['lab'=>'도구'],'statuses'=>[],'records'=>$this->records];}};
$ledger=new AssessmentLedger($db,$groups,$accounts,new WordPressUserApiGateway(),$clock);
$manual=new ManualAssessmentService($ledger,$sources);$reports=new IntegratedReportService($ledger,$sources,$manual);
$rubric=['version'=>'r1','criteria'=>[['id'=>'explain','title'=>'설명','maximum'=>40,'rule'=>'fixed','levels'=>[['id'=>'zero','label'=>'미도달','score'=>0],['id'=>'full','label'=>'충족','score'=>40]]],['id'=>'run','title'=>'실행','maximum'=>10,'rule'=>'range','step'=>0.5,'levels'=>[]]]];
$g=R::grade($rubric,['explain'=>['level'=>'zero','evidence'=>'오류 확인'],'run'=>['score'=>0,'evidence'=>'미작동']],true);
$ok($g['total']===0 && $g['graded']===2,'실제 0점 확정');
$ok(R::grade($rubric,[])['total']===null,'미채점은 0점이 아님');
$no(fn()=>R::grade($rubric,['explain'=>['level'=>'zero','score'=>40]]),'등급 점수 불일치 거부');
$no(fn()=>R::grade($rubric,['run'=>['score'=>0.3]]),'연속점수 간격 검사');
$no(fn()=>R::grade($rubric,['run'=>'bad']),'잘못된 항목 자료 거부');
$no(fn()=>R::grade($rubric,[],true),'필수 미채점 확정 거부');
$ok(R::conversion(85,100,20)['total']===17,'원점수 환산');
$ok(R::conversion('',100,20)['total']===null,'빈 원점수 보존');
$no(fn()=>R::conversion(101,100,20),'만점 초과 거부');
$definition=['mode'=>'total','title'=>'시스템 밖 발표','reference'=>'external-1','date'=>'2026-12-03','maximum'=>20,'rawMaximum'=>100];
$a=$manual->saveActivity(10,1,0,0,$definition,'create-activity-0001');$id=$a['id'];
$ok($manual->saveActivity(10,1,0,0,$definition,'create-activity-0001')['id']===$id,'생성 재요청은 동일 원장');
$no(fn()=>$manual->saveActivity(10,1,0,0,$definition+['bad'=>1],'create-activity-0002'),'중복 외부 식별자 거부');
$m=$manual->saveMark(10,$id,20,1,0,['rawTotal'=>0,'evidence'=>'실제 관찰 기록'],'mark-student20-0001');
$ok($m['confirmed']===null && $m['draft']['result']['total']===0,'초안저장과 확정 분리');
$no(fn()=>$manual->saveMark(10,$id,20,1,0,['rawTotal'=>5,'evidence'=>'덮어쓰기'],'mark-student20-0002'),'학생별 CAS');
$m=$manual->confirmMark(10,$id,20,1,R::hash($m['draft']),'confirm-student20-0001');
$ok($m['confirmed']['result']['rawTotal']===0 && $m['published']===false,'확정 원점수 보존, 자동공개 안 함');
$no(fn()=>$manual->saveMark(10,$id,20,1,2,['rawTotal'=>80,'evidence'=>'변경'],'mark-student20-0003'),'정정 사유 필수');
$csv="student_id,revision,evidence,raw_total,raw_maximum\n20,2,관찰,0,100\n21,0,관찰,85,100\n";
$preview=$manual->previewCsv(10,$id,$csv);$ok(count($preview['rows'])===2 && !$preview['rows'][1]['errors'],'CSV 읽기전용 미리보기');
$import=$manual->importCsv(10,$id,1,$csv,[21],'csv-import-command-0001');$ok($import['results'][0]['outcome']==='saved','선택 학생만 CSV 초안 저장');
$ok($manual->importCsv(10,$id,1,$csv,[21],'csv-import-command-0001')===$import,'CSV 응답 유실 재전송 보존');
$p=$reports->prepare(10,1,'student',20,[]);$r=$reports->generate(10,1,'student',20,[],$p['sourceHash'],'report-student20-0001');
$ok($r['draft']['counts']['numericRecords']===1 && !$r['approved'] && !$r['published'],'확정 수기 원본 보고서 초안 생성');
$approved=$reports->approve(10,$r['id'],1,R::hash($r['draft']),'approve-report20-0001');
$published=$reports->publish(10,$r['id'],2,['score'=>true,'report'=>true],'publish-report20-0001');
$accounts->id=20;$public=$reports->student(20,$r['id']);$ok($public['publication']['entries'][0]['total']===0,'공개 스냅샷 0점 보존');
$accounts->id=21;$no(fn()=>$reports->student(21,$r['id']),'다른 학생 보고서 접근 거부');$accounts->id=10;
$edited=$reports->save(10,$r['id'],3,'교사 수정 초안','edit-report20-0001');$ok($edited['published']===$published['published'],'새 초안이 공개본 회수 안 함');
$sources->complete=false;$no(fn()=>$reports->approve(10,$r['id'],4,R::hash($edited['draft']),'approve-report20-0002'),'조회 일부실패 승인 차단');
$accounts->id=20;$ok($reports->student(20,$r['id'])['publication']===$public['publication'],'원본 장애에도 기존 공개 스냅샷 유지');$accounts->id=10;$sources->complete=true;
$p=$reports->prepare(10,1,'group',0,[]);$gr=$reports->generate(10,1,'group',0,[],$p['sourceHash'],'report-group-0001');
$ok($gr['draft']['counts']['students']===2 && $gr['draft']['counts']['studentsWithFinal']===1,'그룹 분모와 자료 없음 구분');
$no(fn()=>$reports->publish(10,$gr['id'],1,['report'=>true],'publish-group-0001'),'그룹 개인자료 학생공개 거부');
$no(fn()=>IntegratedReportService::selection(['weights'=>'bad']),'잘못된 선택 자료 거부');
$ok((int)$db->value('SELECT COUNT(*) FROM group_assessment_events')>=10,'쓰기 감사 이벤트 저장');
$snapshot=$reports->exportSnapshot(10,$r['id'],'draft');
$ok($snapshot['document']['body']==='교사 수정 초안' && $snapshot['versionKind']==='draft','교사 PDF는 선택한 초안 판을 사용');
$approvedSnapshot=$reports->exportSnapshot(10,$r['id'],'approved');
$ok($approvedSnapshot['document']['body']!==$snapshot['document']['body'],'승인 PDF는 새 초안과 분리');
$no(fn()=>$reports->exportSnapshot(10,$r['id'],'draft',false,1),'PDF 선택 판이 바뀌면 충돌');
$accounts->id=20;
$no(fn()=>$reports->exportSnapshot(20,$r['id'],'draft',true),'학생 PDF 비공개 초안 선택 차단');
$studentPdf=$reports->exportSnapshot(20,$r['id'],'published',true);
$ok($studentPdf['document']['body']===$public['publication']['body'] && !str_contains($studentPdf['document']['body'],'교사 수정 초안'),'학생 PDF는 기존 공개 판만 사용');
$accounts->id=21;$no(fn()=>$reports->exportSnapshot(21,$r['id'],'published',true),'다른 학생 PDF 조회 차단');
$accounts->id=10;$reports->publish(10,$r['id'],4,[],'revoke-report20-pdf-0001',true);
$accounts->id=20;$no(fn()=>$reports->exportSnapshot(20,$r['id'],'published',true),'공개 회수 후 직접 PDF 조회 차단');$accounts->id=10;
echo 'assessment-ledger: '.$count." assertions passed\n";
