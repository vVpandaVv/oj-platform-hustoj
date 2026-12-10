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
$sources=new class implements AssessmentSourceReader, \CodingPanda\OjPlatform\Modules\Groups\Contract\StudentAssessmentVisibility {public bool $complete=true,$visible=true;public array $records=[];public function group(int $actor,int $group,array $selection):array{return ['complete'=>$this->complete,'issues'=>[],'providers'=>['lab'=>'도구'],'statuses'=>[],'records'=>$this->records];}public function assertStudentVisible(int $actor,int $group,array $records):void{if(!$this->visible&&array_filter($records,static fn($record)=>$record['provider']!=='core-manual')){throw new DomainException('보관한 평가입니다.',404);}}};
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
$accounts->id=10;$beforeArchive=$db->rows('SELECT * FROM group_assessment_reports ORDER BY id');$beforeMarks=$db->rows('SELECT * FROM group_assessment_marks ORDER BY id');
$archived=$manual->setArchived(10,$id,0,true,'archive-manual-student-0001');
$ok($archived['archived']&&$archived['archiveRevision']===1,'수기 평가 보관은 별도 상태 판을 사용');
$ok($manual->setArchived(10,$id,0,true,'archive-manual-student-0001')===$archived,'수기 평가 보관 명령 재전송은 같은 결과');
$no(fn()=>$manual->setArchived(10,$id,0,false,'restore-stale-manual-0001'),'오래된 보관 판으로 복원 차단');
$ok($manual->roster(10,$id)['rows'][0]['confirmed']['result']['rawTotal']===0,'교사는 보관한 수기 평가의 확정 0점 확인');
$accounts->id=20;$no(fn()=>$reports->student(20,$r['id']),'수기 평가 보관 시 기존 학생 보고서 직접 조회 차단');
$no(fn()=>$reports->exportSnapshot(20,$r['id'],'published',true),'수기 평가 보관 시 기존 학생 PDF 직접 조회 차단');
$no(fn()=>$manual->setArchived(20,$id,1,false,'student-restore-manual-0001'),'학생은 보관을 해제할 수 없음');
$accounts->id=10;$ok($reports->exportSnapshot(10,$r['id'],'published')['document']['body']===$public['publication']['body'],'교사는 보관 중 공개 보고서 PDF 원본 조회');
$manual->setArchived(10,$id,1,false,'restore-manual-student-0001');
$ok($db->rows('SELECT * FROM group_assessment_reports ORDER BY id')===$beforeArchive&&$db->rows('SELECT * FROM group_assessment_marks ORDER BY id')===$beforeMarks,'보관과 복원은 보고서 공개·점수 원장 바이트 불변');
$accounts->id=20;$ok($reports->student(20,$r['id'])===$public,'보관 해제 후 원래 공개 범위와 0점 자동 복원');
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
$emptyActivity=$manual->saveActivity(10,1,0,0,array_replace($definition,['title'=>'점수 입력 전 평가','reference'=>'external-empty']),'create-empty-native-gradebook');
$nativeQuery=['scope'=>'assessments','actor_id'=>10,'teacher'=>true,'group_ids'=>[1],'view'=>'gradebook_candidates','limit'=>100,'offset'=>0];
$preserved=[];foreach(['group_assessment_manual','group_assessment_marks','group_assessment_events','group_assessment_reports'] as $table)$preserved[$table]=$db->rows('SELECT * FROM '.$table.' ORDER BY id');
$nativeCandidates=$manual->groupRows($nativeQuery,$consumed);
$ok($consumed===2&&array_column($nativeCandidates,'ref')===['manual:'.$emptyActivity['id'],'manual:'.$id],'수기 점수 없이도 평가 정의를 그룹 후보로 표시');
$ok(!array_intersect(['student_id','score','state','rubric','evidence'],array_keys($nativeCandidates[0]))&&$nativeCandidates[0]['gradebook_default']===true,'수기 후보는 정의 메타만 제공');
$ok($manual->groupRows(array_replace($nativeQuery,['offset'=>1,'limit'=>1]),$consumed)===[$nativeCandidates[1]]&&$consumed===1,'수기 후보 페이지는 평가 단위');
$nativeRecords=$manual->groupRows(array_replace($nativeQuery,['view'=>'gradebook_selected']),$consumed);
$ok(count($nativeRecords)===1&&$nativeRecords[0]['score']===0&&$nativeRecords[0]['max_score']===20&&$nativeRecords[0]['state']==='confirmed','수기 확정 0점과 원래 반영 만점 유지');
$ok($nativeRecords[0]['student_id']===20&&!array_filter($nativeRecords,static fn($r)=>$r['student_id']===21),'미확정 초안과 빈 점수는 0점 결과로 만들지 않음');
$no(fn()=>$manual->groupRows(array_replace($nativeQuery,['group_ids'=>[2]])),'다른 그룹 수기 후보 차단');
$ok($manual->groupRows(array_replace($nativeQuery,['group_ids'=>[0]]))===[],'그룹 0 수기 후보 없음');
$accounts->id=20;$ok($manual->groupRows(array_replace($nativeQuery,['actor_id'=>20,'teacher'=>false]))===[],'학생은 수기 후보 접근 불가');$accounts->id=10;
$savedMembers=$groups->members;$groups->members=[];
$ok($manual->groupRows($nativeQuery)===$nativeCandidates,'활성 학생이 없는 그룹의 수기 평가 정의 유지');$groups->members=$savedMembers;
foreach($preserved as $table=>$before)$ok($db->rows('SELECT * FROM '.$table.' ORDER BY id')===$before,'성적표 조회는 원본 바이트 보존: '.$table);
$sources->records=[['provider'=>'lab','ref'=>'assignment:archive-test','studentId'=>20,'title'=>'실습 확정 평가','state'=>'confirmed',
    'version'=>['assessment'=>'r1','submission'=>'s1'],'sourceHash'=>str_repeat('a',64),'total'=>0,'maximum'=>10,'rubric'=>[],
    'occurredAt'=>'2026-12-03 10:00:00','sourceUrl'=>'/assignment/archive-test']];
$selection=['includeManual'=>false];$prepared=$reports->prepare(10,1,'student',20,$selection);
$external=$reports->generate(10,1,'student',20,$selection,$prepared['sourceHash'],'external-report-archive-0001');
$reports->approve(10,$external['id'],1,R::hash($external['draft']),'external-approve-archive-0001');
$reports->publish(10,$external['id'],2,['score'=>true,'report'=>true],'external-publish-archive-0001');
$accounts->id=20;$externalPublic=$reports->student(20,$external['id']);
$publicationRows=$db->rows('SELECT * FROM group_assessment_reports ORDER BY id');
$sources->visible=false;
$no(fn()=>$reports->student(20,$external['id']),'보관된 원본이 포함된 통합 보고서는 직접 조회 차단');
$no(fn()=>$reports->exportSnapshot(20,$external['id'],'published',true),'보관된 원본이 포함된 통합 PDF 조회 차단');
$accounts->id=10;$ok($reports->exportSnapshot(10,$external['id'],'published')['document']['body']===$externalPublic['publication']['body'],'교사는 원본 보관 중에도 이전 공개 보고서 조회');
$sources->visible=true;$accounts->id=20;
$ok($reports->student(20,$external['id'])===$externalPublic,'원본 보관 해제 후 기존 공개판 복원');
$ok($db->rows('SELECT * FROM group_assessment_reports ORDER BY id')===$publicationRows,'원본 가시성 검사와 복원은 보고서 원장을 쓰지 않음');
$savedPayload=$db->value('SELECT payload FROM group_assessment_reports WHERE id = %d',[$external['id']]);
$legacy=AssessmentLedger::data($savedPayload);unset($legacy['publishedSources']);$legacy['approved']['version']=999;
$db->update('group_assessment_reports',['payload'=>AssessmentLedger::json($legacy)],['id'=>$external['id']]);
$ok($reports->student(20,$external['id'])===$externalPublic,'이전 형식 공개본은 원래 승인 이력의 근거를 사용');
$sources->visible=false;$no(fn()=>$reports->exportSnapshot(20,$external['id'],'published',true),'이전 형식 공개 PDF도 보관 원본 검사 우회 금지');$sources->visible=true;
$ok($reports->student(20,$external['id'])===$externalPublic,'이전 형식 공개본도 보관 해제 후 원래 결과 복원');
$db->update('group_assessment_reports',['payload'=>$savedPayload],['id'=>$external['id']]);
$accounts->id=10;$private=$reports->generate(10,1,'student',20,$selection,$prepared['sourceHash'],'external-private-archive-0001');
$accounts->id=20;$no(fn()=>$reports->student(20,$private['id']),'보관 해제는 미공개 보고서를 자동 공개하지 않음');$accounts->id=10;
$correctionDefinition=array_replace($definition,['reference'=>'archive-correction','title'=>'원본 정정 평가','corrects'=>['provider'=>'lab','ref'=>'assignment:archive-test']]);
$correction=$manual->saveActivity(10,1,0,0,$correctionDefinition,'create-corrected-archive-0001');
$correctionMark=$manual->saveMark(10,$correction['id'],20,1,0,['rawTotal'=>0,'evidence'=>'교사 정정','sourceHash'=>$sources->records[0]['sourceHash']],'mark-corrected-archive-0001');
$manual->confirmMark(10,$correction['id'],20,1,R::hash($correctionMark['draft']),'confirm-corrected-archive-0001');
$correctedSelection=['refs'=>['assignment:archive-test','manual:'.$correction['id']]];
$correctedBasis=$reports->prepare(10,1,'student',20,$correctedSelection);
$correctedReport=$reports->generate(10,1,'student',20,$correctedSelection,$correctedBasis['sourceHash'],'report-corrected-archive-0001');
$reports->approve(10,$correctedReport['id'],1,R::hash($correctedReport['draft']),'approve-corrected-archive-0001');
$reports->publish(10,$correctedReport['id'],2,['score'=>true,'report'=>true],'publish-corrected-archive-0001');
$accounts->id=20;$correctedPublic=$reports->student(20,$correctedReport['id']);$accounts->id=10;
$manual->saveActivity(10,1,$correction['id'],1,array_replace($correctionDefinition,['corrects'=>null]),'change-correction-after-publish-0001');
$savedCorrectionReport=$db->value('SELECT payload FROM group_assessment_reports WHERE id = %d',[$correctedReport['id']]);
$sources->visible=false;$accounts->id=20;
$no(fn()=>$reports->student(20,$correctedReport['id']),'공개 후 수기 정의의 정정 원본을 지워도 원본 보관 검사 우회 불가');
$no(fn()=>$reports->exportSnapshot(20,$correctedReport['id'],'published',true),'과거 수기 보정 PDF는 확정 당시 원본 가시성 검사');
$accounts->id=10;$ok($reports->exportSnapshot(10,$correctedReport['id'],'published')['document']['body']===$correctedPublic['publication']['body'],'교사 과거 수기 보정 보고서 조회 유지');
$sources->visible=true;$accounts->id=20;$ok($reports->student(20,$correctedReport['id'])===$correctedPublic,'원본 복원은 재공개 없이 원래 수기 보정 공개판 복원');
$legacyCorrection=AssessmentLedger::data($savedCorrectionReport);unset($legacyCorrection['publishedSources']);
$db->update('group_assessment_reports',['payload'=>AssessmentLedger::json($legacyCorrection)],['id'=>$correctedReport['id']]);
$sources->visible=false;$no(fn()=>$reports->student(20,$correctedReport['id']),'이전 형식 수기 보정 보고서도 당시 승인 근거의 정정 원본 검사');
$sources->visible=true;$ok($reports->student(20,$correctedReport['id'])===$correctedPublic,'이전 형식 수기 보정 보고서도 원본 복원 시 원래 공개판 유지');
$accounts->id=10;
// Keep the shared visual fixture's original manual scope isolated from this correction scenario.
$db->delete('group_assessment_reports',['id'=>$correctedReport['id']]);
$db->delete('group_assessment_marks',['assessment_id'=>$correction['id']]);
$db->delete('group_assessment_manual',['id'=>$correction['id']]);
$db->delete('group_assessment_events',['entity_type'=>'report','entity_id'=>$correctedReport['id']]);
$db->delete('group_assessment_events',['entity_type'=>'manual','entity_id'=>$correction['id']]);
$sources->records=[];
echo 'assessment-ledger: '.$count." assertions passed\n";
