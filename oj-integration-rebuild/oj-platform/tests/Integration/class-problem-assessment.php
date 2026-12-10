<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassStaffPolicy;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblem;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblemRubric;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjection;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentView;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentReceipts;

require dirname(__DIR__).'/Unit/learning-access.php';
require dirname(__DIR__).'/Unit/addon-ai-ledger.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE classes(id INTEGER PRIMARY KEY, assessment_revision INTEGER NOT NULL DEFAULT 0, assessment_config TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)');
$pdo->exec('INSERT INTO classes(id) VALUES (1),(2)');
$pdo->exec('CREATE TABLE class_assessment_results(id INTEGER PRIMARY KEY, class_id INTEGER, user_id INTEGER, assessment_revision INTEGER, eligible_from TEXT, confirmed TEXT, published TEXT, revision INTEGER, feedback TEXT, teacher_grade TEXT, UNIQUE(class_id,user_id))');
$pdo->exec('CREATE TABLE class_group_links(class_id INTEGER,group_id INTEGER)');
$pdo->exec('INSERT INTO class_group_links VALUES(1,7)');
$groupQuery=static fn(int $actor,bool $teacher):array=>['actor_id'=>$actor,'teacher'=>$teacher,'group_ids'=>[7],'limit'=>20,'offset'=>0];
$pdo->exec('CREATE TABLE class_assessment_history(id INTEGER PRIMARY KEY, class_id INTEGER, assessment_revision INTEGER,user_id INTEGER,actor_id INTEGER,event TEXT,reason TEXT,payload TEXT,created_at TEXT)');
$db = new LedgerDatabaseFixture($pdo);
$pdo->exec("CREATE TABLE learning_groups(id INTEGER PRIMARY KEY,deleted_at TEXT,enabled INTEGER);
    CREATE TABLE group_memberships(group_id INTEGER,user_id INTEGER,status TEXT,approved_at TEXT);
    INSERT INTO learning_groups VALUES(7,NULL,1),(8,NULL,1),(9,NULL,0);
    INSERT INTO group_memberships VALUES(7,60,'active','2025-11-10 08:00:00'),(8,60,'active','2025-12-20 08:00:00'),
    (9,60,'active','2020-01-01 00:00:00'),(7,70,'pending','2025-01-01 00:00:00')");
$membership = new \CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressGroupRepository($db);
learningAccessAssert($membership->learnerDatesThroughGroupLinks([7=>'2025-12-10 08:00:00',8=>'2025-12-01 08:00:00',9=>'2020-01-01 00:00:00'])
    === [60=>'2025-12-10 08:00:00'], 'Use earliest eligible group path bounded by link date and membership approval.');
$repository = new LearningAccessClasses();
$repository->participantApprovedAt[1][30] = '2025-01-01 09:00:00';
$ids = range(101, 110);
$repository->problemItems[1] = array_map(static fn (int $p): ClassProblem => new ClassProblem($p, $p, true, null, null), $ids);
$repository->participants[1][] = 60;
$source = new LearningAccessSubmissions();
$clock = new LearningAccessClock();
$students = new LearningAccessUsers();
$classes = new ClassService($repository, new ClassStaffPolicy($repository, $authorization), $students,
    new LearningAccessProblems(), $source, new LearningAccessGroups(true), $clock);
$assessment = new ClassProblemAssessment($db, $classes, $repository, $source, $students, $clock);
$levels = static fn(array $scores): array => array_map(static fn(int $i,int $score): array =>
    ['min'=>$i,'max'=>$i,'score'=>$score,'label'=>''], array_keys($scores), $scores);
$make = static fn(string $name,array $problems,array $scores): array => ['name'=>$name,'problems'=>$problems,'levels'=>$levels($scores)];
$groups = ['mode'=>'grouped','criteria'=>[
    $make('순차 처리',range(101,104),[2,4,6,8,10]),
    $make('조건 판단',range(105,107),[2,4,7,10]),
    $make('반복 처리',range(108,110),[2,4,7,10]),
], 'practice'=>[]];
$whole = ['mode'=>'whole','criteria'=>[['name'=>'전체','problems'=>$ids,'levels'=>[
    ['min'=>0,'max'=>2,'score'=>6],['min'=>3,'max'=>4,'score'=>12],['min'=>5,'max'=>6,'score'=>18],
    ['min'=>7,'max'=>8,'score'=>24],['min'=>9,'max'=>10,'score'=>30],
]]],'practice'=>[]];
$whole = ClassProblemRubric::validate($whole, $ids);
foreach (range(0,1023) as $mask) {
    $accepted = [];
    foreach ($ids as $i=>$p) { if ($mask & (1 << $i)) { $accepted[$p] = $p + 100; } }
    $all = ClassProblemRubric::score($whole, $accepted);
    $split = ClassProblemRubric::score($groups, $accepted);
    $expectedAll = [6,6,6,12,12,18,18,24,24,30,30][count($accepted)];
    $expectedSplit = 0;
    foreach ($groups['criteria'] as $criterion) {
        $expectedSplit += $criterion['levels'][count(array_intersect($criterion['problems'],array_keys($accepted)))]['score'];
    }
    learningAccessAssert($all['total']===$expectedAll && $split['total']===$expectedSplit, 'Rubric scores must come from authored rows.');
}
$bad = $groups;
$bad['criteria'][0]['levels'][0]['score'] = 1.5;
learningAccessThrows(fn()=>$assessment->save(10,1,0,$bad,'','',true), 'Fractional points must fail.');
learningAccessThrows(fn()=>$assessment->save(30,1,0,$groups,'','',true), 'Students cannot change rubrics.');
$assessment->save(10,1,0,$groups,'','',false);
learningAccessAssert($assessment->student(30,1)===[], 'Prepared rubric did not assign students.');
$candidateQuery=$groupQuery(10,true)+['scope'=>'assessments','view'=>'gradebook_candidates'];
learningAccessAssert($assessment->groupRows($candidateQuery,$candidateCount)===[] && $candidateCount===0,
    'An authored class rubric without a deployment is not a group gradebook candidate.');
$assessment->save(10,1,1,$groups,'','',true);
$beforeCandidateRead=$pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$classCandidates=$assessment->groupRows($candidateQuery,$candidateCount);
learningAccessAssert(count($classCandidates)===1 && $candidateCount===1 && $classCandidates[0]['ref']==='class-assessment:1'
    && !array_intersect(['score','student_id','confirmed','rubric','state'],array_keys($classCandidates[0])),
    'An actually deployed class evaluation appears before any submission or confirmed mark, as metadata only.');
learningAccessAssert($assessment->groupRows($groupQuery(10,true))===[]
    && $beforeCandidateRead===$pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    'Teacher candidate discovery neither changes ordinary result selection nor writes a grade.');
learningAccessAssert($assessment->groupRows($groupQuery(30,true)+['view'=>'gradebook_candidates'])===[]
    && $assessment->groupRows(array_replace($candidateQuery,['group_ids'=>[8]]))===[],
    'Candidate hint cannot grant class management or a foreign group association.');
learningAccessAssert($assessment->groupRows($groupQuery(30,false)+['view'=>'gradebook_candidates'])===[],
    'A learner cannot use candidate discovery to obtain an unpublic class result.');
learningAccessThrows(fn()=>$assessment->save(10,1,1,$groups,'','',true), 'Stale deployment must fail.');
learningAccessAssert($assessment->teacher(10,1)['rows'][30]['status']==='미제출', 'No default score for unsubmitted work.');
$submit = static fn(int $sid,int $pid,int $result=4,bool $processing=false,?int $class=1): SubmissionProjection =>
    new SubmissionProjection($sid,$pid,'participant',$result,0,0,0,'2026-10-01 00:00:00',true,0,0,'',$processing,$class);
foreach ([101,102,103,105,106,108] as $pid) { $source->items[] = $submit($pid,$pid); }
$source->items[] = $submit(999,101);
$source->items[] = $submit(9001,101,6,false,2);
$source->items[] = $submit(9002,101,6,false,null);
$receipt = $assessment->teacher(10,1,receipts:true);
learningAccessThrows(fn()=>$assessment->teacher(30,1,receipts:true),'Participant cannot open teacher receipts.');
$received = $receipt['rows'][30];
learningAccessAssert(count($received['receipts'])===7 && isset($received['receipts'][999])
    && !isset($received['receipts'][9001],$received['receipts'][9002]) && !array_key_exists('result',$received),
    'Receipts count actual scoped submissions, including repeat submissions; they are not a grade.');
$calls = [];
$sourceView = static function(int $id) use (&$calls): ?string { $calls[]=$id; return null; };
$render = static fn(int $id): string=>ClassAssessmentReceipts::render($receipt,'/test?assessment=',false,true,$id,$sourceView);
learningAccessAssert(!str_contains($render(9001),'제출 #9001') && !$calls && str_contains($render(999),'제출 코드를 표시할 수 없습니다.')
    && $calls===[999],'Only a selected in-scope receipt requests source, and a denial stays denied.');
array_pop($source->items);
array_pop($source->items);
$originals = $source->items;
$source->items[] = $submit(9001,101,6,false,2);
$source->items[] = $submit(9002,101,6,false,null);
$source->items[] = $submit(9100, 101, 6);
$source->items[] = new SubmissionProjection(9101,101,'participant',6,0,0,0,'2024-01-01 00:00:00',true,0,0,'',false,1);
$source->items[] = new SubmissionProjection(9102,101,'outside',6,0,0,0,'2026-10-01 00:00:00',true,0,0,'',false,1);
$source->items[] = new SubmissionProjection(9103,101,'participant',6,0,0,0,'2026-10-01 00:00:00',true,0,7,'',false,1);
$source->items[] = new SubmissionProjection(9104,101,'participant',6,0,0,0,'2026-10-01 00:00:00',false,0,0,'',false,1);
$beforeWork = $pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$workCalls = [];
$workSource = static function(int $sid, array $record) use (&$workCalls): ?string {
    $workCalls[] = [$sid, $record];
    return match ($sid) { 101 => '0', 102 => "<script>alert(1)</script>\nprint(\"<&>\")", 103 => '', default => null };
};
$assessment->teacher(10,1);
learningAccessAssert($workCalls === [], 'Default report loading never asks the source gateway for originals.');
$workSnapshots = array_map(static fn(array $row): string=>$row['workSnapshot'], $assessment->teacher(10,1,receipts:true)['rows']);
$work = $assessment->reportStudentWork(10,1,[30],$workSource,$workSnapshots);
$workIds = array_column($workCalls,0);
learningAccessAssert(count($workCalls) === 16 && count(array_unique($workIds)) === 8 && in_array(9100,$workIds,true)
    && !array_intersect([9001,9002,9101,9102,9103,9104],$workIds) && array_keys($work) === [30],
    'Opt-in obtains only the requested student\'s actual, valid class submissions in the recognized period, including wrong answers.');
learningAccessAssert($work[30]['sections'][0]['text'] === '0'
    && str_contains(json_encode($work,JSON_THROW_ON_ERROR), '<script>')
    && in_array('저장된 제출 원문이 없습니다.',array_column($work[30]['sections'],'text'),true)
    && in_array('제출 원문이 없거나 조회 권한이 없습니다.',array_column($work[30]['sections'],'text'),true),
    'Student originals preserve zero and exact text for safe DOM rendering; missing and denied sources are truthful.');
$workCalls = [];
foreach ([[30,1,[30]], [11,1,[30]], [40,1,[30]], [50,1,[30]], [10,2,[30]], [10,1,[999]], [10,1,[30,999]], [10,1,[30,30]]] as [$actor,$classId,$picked]) {
    learningAccessThrows(fn()=>$assessment->reportStudentWork($actor,$classId,$picked,$workSource,$workSnapshots), 'Wrong student/class/actor cannot obtain originals.');
}
learningAccessAssert($workCalls === [], 'Rejected requests must not reach the submission source gateway.');
$emptyWork = $assessment->reportStudentWork(10,1,[60],$workSource,$workSnapshots);
learningAccessAssert($emptyWork[60]['sections'] === [] && !$workCalls, 'A student without matching submissions gets an empty appendix, not a model answer.');
learningAccessAssert($beforeWork === $pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Printing originals never changes grades or publication.');
$source->items = $originals;
$workCalls = [];
learningAccessThrows(fn()=>$assessment->reportStudentWork(10,1,[30],$workSource,$workSnapshots), 'A changed submission snapshot requires a report reload.');
learningAccessAssert(!$workCalls, 'A stale summary cannot read newer student originals.');
$freshSnapshots = array_map(static fn(array $row): string=>$row['workSnapshot'], $assessment->teacher(10,1,receipts:true)['rows']);
$mutatingSource = static function(int $sid,array $record) use ($source,$submit): ?string {
    $source->items[] = $submit(9200,101,6);
    return 'original';
};
learningAccessThrows(fn()=>$assessment->reportStudentWork(10,1,[30],$mutatingSource,$freshSnapshots), 'Submissions changing while originals load must abort printing.');
$source->items = $originals;
$readCount = [];
$changingText = static function(int $sid,array $record) use (&$readCount): ?string {
    $readCount[$sid] = ($readCount[$sid] ?? 0)+1;
    return $readCount[$sid] === 1 ? 'first original' : 'changed original';
};
learningAccessThrows(fn()=>$assessment->reportStudentWork(10,1,[30],$changingText,$freshSnapshots), 'Changed source text with the same submission identity must also abort printing.');
$pdo->exec('UPDATE class_assessment_results SET assessment_revision = assessment_revision + 1 WHERE class_id = 1 AND user_id = 30');
learningAccessThrows(fn()=>$assessment->reportStudentWork(10,1,[30],$workSource,$freshSnapshots), 'A different deployment cannot supply originals for an older summary.');
$pdo->exec('UPDATE class_assessment_results SET assessment_revision = assessment_revision - 1 WHERE class_id = 1 AND user_id = 30');
$source->items[] = $submit(9300,104,0,true);
$savedFallback = json_encode(['result'=>ClassProblemRubric::score($groups,[101=>101])],JSON_THROW_ON_ERROR);
$fallbackWrite = $pdo->prepare('UPDATE class_assessment_results SET confirmed = ? WHERE class_id = 1 AND user_id = 30');
$fallbackWrite->execute([$savedFallback]);
$fallbackSnapshots = array_map(static fn(array $row): string=>$row['workSnapshot'], $assessment->teacher(10,1,receipts:true)['rows']);
learningAccessThrows(fn()=>$assessment->reportStudentWork(10,1,[30],$workSource,$fallbackSnapshots), 'A report falling back to a historical confirmed score cannot attach unrelated current submissions.');
$fallbackWrite->execute([null]);
$source->items = $originals;
$state = $assessment->teacher(10,1);
$row = $state['rows'][30];
learningAccessAssert($row['result']['total']===19 && $row['result']['maximum']===30, 'Grouped sum is 19.');
$hash = ClassProblemAssessment::fingerprint(2,$row['result']);
learningAccessThrows(fn()=>$assessment->record(10,1,30,2,0,$hash,true), 'Publication needs confirmation.');
$assessment->record(10,1,30,2,0,$hash,false);
learningAccessAssert($assessment->student(30,1)['published']===null, 'Confirmed remains private.');
$teacherRows=$assessment->groupRows($groupQuery(10,true));
learningAccessAssert($teacherRows[0]['state']==='confirmed' && $teacherRows[0]['score']===19 && count($teacherRows[0]['rubric'])===3 && !$assessment->groupRows($groupQuery(30,false)), 'Only the class teacher can see a confirmed snapshot in the group gradebook.');
$assessment->record(10,1,30,2,1,$hash,true);
$publicRows=$assessment->groupRows($groupQuery(30,false));
learningAccessAssert($publicRows[0]['state']==='published' && $publicRows[0]['url']==='/classes/1/progress' && !$assessment->groupRows($groupQuery(40,false)) && !$assessment->groupRows($groupQuery(11,true)), 'Only enrolled students can read their own published group scores.');
learningAccessAssert($assessment->student(30,1)['published']['total']===19 && $assessment->student(40,1)===[], 'Published only to the enrolled user.');
$source->items[] = $submit(4000,104,0,true);
learningAccessAssert($assessment->teacher(10,1)['rows'][30]['status']==='채점 중', 'Pending grade blocks confirmation.');
$source->items = [$submit(105,105)];
learningAccessThrows(fn()=>$assessment->record(10,1,30,2,2,$hash,true), 'Changed evidence cannot publish a stale score.');
learningAccessAssert($assessment->student(30,1)['published']['total']===19,'Prior public score must survive rejudge.');
$absence = $groups + ['absenceScore'=>1];
$assessment->save(10,1,2,$absence,'','2025-12-31T23:59',true,'인정 기간 정정');
$legacyStudent = $assessment->teacher(10,1)['rows'][60];
learningAccessAssert($legacyStudent['status']==='참여 자격 확인 필요' && $legacyStudent['result']===null,'Unknown historical eligibility cannot assign an absence score.');
$absent = $assessment->teacher(10,1)['rows'][30];
learningAccessAssert($absent['status']==='미응시' && $absent['result']['total']===1 && $absent['result']['maximum']===30, 'Only the configured absence score may apply after the deadline.');
$repository->participantApprovedAt[1][30] = '2026-10-01 09:00:00';
$assessment->save(10,1,3,$groups,'2026-10-01T09:00','2026-10-01T09:00',true,'승인 경계 확인');
learningAccessAssert($assessment->teacher(10,1)['rows'][30]['result']['total']===8, 'Approval and period boundaries must include submissions at the same instant in UTC.');
$source->items[] = new SubmissionProjection(6000,105,'group-member',4,0,0,0,'2026-10-01 00:00:00',true,0,0,'',false);
$corrected = $groups;
$corrected['criteria'][1]['levels'][1]['score'] = 5;
$before = (int)$pdo->query('SELECT COUNT(*) FROM class_assessment_history')->fetchColumn();
learningAccessThrows(fn()=>$assessment->save(10,1,4,$corrected,'','',true,'',[30]), 'A correction requires a reason.');
learningAccessThrows(fn()=>$assessment->save(10,1,4,$corrected,'','',true,'보정',[50]), 'An out-of-roster target must fail.');
learningAccessThrows(fn()=>$assessment->save(10,1,4,$corrected,'','',true,'보정',[]), 'An empty correction scope must fail.');
learningAccessAssert($before === (int)$pdo->query('SELECT COUNT(*) FROM class_assessment_history')->fetchColumn(), 'Rejected corrections must leave no audit events.');
$assessment->save(10,1,4,$corrected,'','',true,'조건 판단 기준 정정',[30]);
$assigned=$assessment->teacher(10,1);
learningAccessAssert($assigned['rows'][30]['version']===5 && $assigned['rows'][30]['result']['total']===9
    && $assigned['rows'][60]['version']===4 && $assigned['rows'][60]['result']['total']===8,
    'The selected student receives version 5; the other student is still graded against version 4.');
learningAccessAssert($assessment->student(30,1)['published']['total']===19 && $assessment->student(60,1)['published']===null,
    'A correction keeps the previous public snapshot and never auto-publishes.');
$assessment->save(10,1,5,$groups,'','',false);
learningAccessAssert($assessment->student(30,1)['definition']['criteria'][1]['levels'][1]['score']===5 && $assessment->student(60,1)['version']===4,
    'An unassigned draft cannot replace a student rubric.');
foreach ([30=>[5,9],60=>[4,8]] as $student=>[$version,$points]) {
    $s=$assessment->teacher(10,1)['rows'][$student];
    $fp=ClassProblemAssessment::fingerprint($version,$s['result']);
    $assessment->record(10,1,$student,$version,0,$fp,false);
    $assessment->record(10,1,$student,$version,1,$fp,true);
    learningAccessAssert($assessment->student($student,1)['published']['total']===$points,'Students can publish independently under different active versions.');
}
$history=$assessment->teacher(10,1,0,30)['history'];
learningAccessAssert(array_unique(array_column($history,'user_id'))===[30] && in_array('조건 판단 기준 정정',array_column($history,'reason'),true)
    && array_filter($history,static fn($event)=>$event['event']==='publish' && (int)$event['assessment_revision']===5),
    'The teacher can inspect an individual correction reason, assigned version and score publication history.');
$input = $assessment->exportDefinition(10,1);
$map = array_combine($ids,range(201,210));
$repository->problemItems[2] = array_map(static fn(int $p): ClassProblem=>new ClassProblem($p,$p,true,null,null),array_values($map));
$db->beginTransaction();
$assessment->importDefinition(11,2,$input,$map);
$db->rollBack();
learningAccessAssert($assessment->exportDefinition(11,2)===null,'Composite import can roll back the rubric.');
$assessment->importDefinition(11,2,$input,$map);
$copy = $assessment->exportDefinition(11,2);
learningAccessAssert($copy['criteria'][0]['problems']===range(201,204) && $copy['criteria'][1]['levels']===$groups['criteria'][1]['levels'],'Imported rubric reconnects all problems.');
// D-016: feedback approval, three separate bulk actions and per-student report sheets.
$resultRow = static fn(int $student): array => $pdo->query('SELECT * FROM class_assessment_results WHERE class_id = 1 AND user_id = '.$student)->fetch(PDO::FETCH_ASSOC);
$legacy = $assessment->teacher(10,1)['rows'];
learningAccessAssert($assessment->student(30,1)['feedback'] === null && $legacy[30]['feedback']['approved'] === false
    && ClassProblemAssessment::scoreApproved($legacy[30]) && ClassProblemAssessment::publishedCurrent($legacy[30]),
    'Existing confirmed and published rows keep their score-only meaning without feedback.');
$tokens = static fn(array $rows): array => array_map(static fn(array $row): string => ClassProblemAssessment::bulkToken($row), $rows);
$skipped = $assessment->bulk(10,1,'publish',[],$tokens($legacy));
learningAccessAssert(array_column($skipped,'outcome') === ['skipped','skipped'] && $skipped[0]['reason'] === '이미 공개됨',
    'Bulk publication of already public legacy results changes nothing.');
$assessment->save(10,1,6,$corrected,'','',true,'피드백 확인용 새 판',[60]);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert($rows[60]['version'] === 7 && $rows[60]['result'] !== null && !ClassProblemAssessment::scoreApproved($rows[60]),
    'A newly assigned version needs a new score approval.');
learningAccessThrows(fn()=>$assessment->saveFeedback(30,1,30,5,$rows[30]['revision'],['feedback'=>'x'],false), 'Students cannot write feedback.');
learningAccessThrows(fn()=>$assessment->saveFeedback(11,1,30,5,$rows[30]['revision'],['feedback'=>'x'],false), 'Another teacher cannot write feedback.');
learningAccessThrows(fn()=>$assessment->bulk(30,1,'confirm',[],$tokens($rows)), 'Students cannot run bulk actions.');
learningAccessThrows(fn()=>$assessment->bulk(11,1,'publish',[],$tokens($rows)), 'Another teacher cannot run bulk actions.');
learningAccessThrows(fn()=>$assessment->saveFeedback(10,1,60,7,$rows[60]['revision'],['feedback'=>'좋아요'],true), 'Feedback approval needs an approved score.');
$text = ['feedback'=>'반복문 조건을 스스로 고쳤습니다.','strengths'=>'<b>끝까지 시도</b>','next'=>'조건 판단 문제 더 풀기','overall'=>'성실함'];
$assessment->saveFeedback(10,1,30,5,$rows[30]['revision'],$text,false);
$assessment->saveFeedback(10,1,60,7,$rows[60]['revision'],['feedback'=>'점수 승인 전 초안'],false);
$beforeFeedback = $resultRow(30);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert($rows[30]['feedback']['strengths'] === '<b>끝까지 시도</b>' && !$rows[30]['feedback']['approved'], 'Saved feedback starts unapproved.');
$approved = $assessment->bulk(10,1,'feedback_approve',[30,60],$tokens($rows));
learningAccessAssert(array_column($approved,'outcome') === ['done','skipped'] && $approved[1]['reason'] === '점수 미승인',
    'Feedback bulk approval skips students whose score is not approved.');
$afterFeedback = $resultRow(30);
learningAccessAssert($afterFeedback['confirmed'] === $beforeFeedback['confirmed'] && $afterFeedback['published'] === $beforeFeedback['published'],
    'Feedback approval does not change score approval or publication.');
learningAccessAssert($assessment->student(30,1)['feedback'] === null, 'Approved feedback stays private until results are published.');
$stale = $tokens($rows);
$rows = $assessment->teacher(10,1)['rows'];
$staleRun = $assessment->bulk(10,1,'publish',[30],$stale);
learningAccessAssert($staleRun[0]['outcome'] === 'skipped' && $resultRow(30)['published'] === $afterFeedback['published'], 'A stale screen is skipped.');
$published = $assessment->bulk(10,1,'publish',[],$tokens($rows));
learningAccessAssert(array_column($published,'outcome') === ['done','skipped'] && $published[1]['reason'] === '점수 미승인',
    'Bulk publication covers only score-approved students.');
$seen = $assessment->student(30,1);
learningAccessAssert($seen['feedback']['strengths'] === '<b>끝까지 시도</b>' && $seen['published']['total'] === 9 && $assessment->student(60,1)['feedback'] === null,
    'Students see approved feedback after publication; others keep their score-only result.');
learningAccessAssert(str_contains(ClassAssessmentView::student($seen), '<h3>잘한 점</h3><p>&lt;b&gt;끝까지 시도&lt;/b&gt;</p>'), 'Student feedback is escaped under the standard headings.');
$rows = $assessment->teacher(10,1)['rows'];
$assessment->saveFeedback(10,1,30,5,$rows[30]['revision'],['feedback'=>'고친 피드백'] + $text,false);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(!ClassProblemAssessment::feedbackApproved($rows[30]) && $assessment->student(30,1)['feedback']['feedback'] === $text['feedback'],
    'Editing feedback withdraws approval and does not change the published copy.');
$publishedBefore60 = $resultRow(60)['published'];
$confirmed = $assessment->bulk(10,1,'confirm',[],$tokens($rows));
learningAccessAssert(array_column($confirmed,'outcome') === ['skipped','done'] && $confirmed[0]['reason'] === '이미 승인됨'
    && $resultRow(60)['published'] === $publishedBefore60 && !ClassProblemAssessment::feedbackOf($resultRow(60)['feedback'])['approved'],
    'Score bulk approval neither publishes nor approves feedback.');
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(ClassProblemAssessment::bulkSkipReason('feedback_approve',$rows[60]) === '' && ClassProblemAssessment::bulkSkipReason('publish',$rows[60]) === '',
    'Once the score is approved, feedback approval and publication become available separately.');
$sheetCourse = \CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass::fromRow(['id'=>1,'name'=>'정보 <A반>']);
$sheetState = $assessment->teacher(10,1);
$reportHtml = ClassAssessmentView::teacher(new \CodingPanda\OjPlatform\Modules\Classes\Domain\ClassReport($sheetCourse,[],[],[]),$sheetState,'/save','','/editor.js','report','/report.js');
learningAccessAssert(str_contains($reportHtml,'data-report-work-source=') && str_contains($reportHtml,'학생 작성 내용 포함')
    && preg_match('/<input[^>]+data-report-include-work[^>]*>/', $reportHtml, $workOption) === 1 && !str_contains($workOption[0],'checked'),
    'The class print option is present beside printing and defaults off.');
learningAccessAssert(substr_count($reportHtml,'<article class="ojp-report-sheet">') === count($sheetState['rows'])
    && str_contains($reportHtml,'결과 일괄 공개') && str_contains($reportHtml,'학생별 보고서 출력') && !str_contains($reportHtml,'정보 <A반>')
    && str_contains($reportHtml,'작성하지 않음') && str_contains($reportHtml,'점수 승인 · 피드백 미승인 · 특기사항 미승인 · 이전 결과 공개됨 (특기사항 공개 미포함)'),
    'The report step renders one escaped sheet per student with its approval state.');
// D-017: scores in 평가, feedback and 특기사항 in 보고서, opt-in 특기사항 publication.
$classReport = new \CodingPanda\OjPlatform\Modules\Classes\Domain\ClassReport($sheetCourse,[],[],[]);
$gradingHtml = ClassAssessmentView::teacher($classReport,$sheetState,'/save','','/editor.js','grading','/report.js');
learningAccessAssert(str_contains($gradingHtml,'점수 일괄 승인') && str_contains($gradingHtml,'점수 다운로드(CSV)') && str_contains($gradingHtml,'name="operation" value="confirm"')
    && !str_contains($gradingHtml,'name="feedback_') && !str_contains($gradingHtml,'name="note_') && !str_contains($gradingHtml,'value="publish"'),
    'The grading step holds scores only; feedback, 특기사항 and publication are not there.');
learningAccessAssert(str_contains($reportHtml,'name="feedback_feedback"') && str_contains($reportHtml,'name="note_basis"') && str_contains($reportHtml,'name="note_text"')
    && str_contains($reportHtml,'value="bulk_note_approve"') && str_contains($reportHtml,'특기사항도 공개') && str_contains($reportHtml,'data-publish-notes')
    && !preg_match('/name="publish_notes"[^>]*checked/',$reportHtml) && substr_count($reportHtml,'<h3>특기사항</h3>') === count($sheetState['rows'])
    && str_contains($reportHtml,'명사형으로 종결합니다'),
    'The report step writes feedback and 특기사항 separately, explains the guide and publishes 특기사항 only when chosen.');
$filtered = ClassAssessmentView::teacher($classReport,$sheetState,'/save','','/editor.js','report','/report.js',['deployment'=>7]);
learningAccessAssert(substr_count($filtered,'<article class="ojp-report-sheet">') === 1 && str_contains($filtered,'<option value="7" selected>'),
    'The chosen deployment narrows the report list and stays selected.');
$deployHtml = ClassAssessmentView::teacher($classReport,$sheetState,'/save','','/editor.js','criteria','/report.js');
learningAccessAssert(str_contains($deployHtml,'조회된 배포 2건') && str_contains($deployHtml,'문제 풀이 평가 (7판)') && str_contains($deployHtml,'문제 풀이 평가 (5판)')
    && str_contains($deployHtml,'assessment=grading&amp;deployment=7'), 'Every assigned version is listed in one deployment table with links to its steps.');
$receiptState = $assessment->teacher(10,1,receipts:true);
$receiptHtml = ClassAssessmentReceipts::render($receiptState,'/test?assessment=',false,false,0,$sourceView,['deployment'=>7,'classId'=>1,'className'=>'A']);
learningAccessAssert(str_contains($receiptHtml,'전체 1명') && str_contains($receiptHtml,'표시 1명') && str_contains($receiptHtml,'<option value="7" selected>'),
    'Receipts filter by the chosen deployment.');
learningAccessAssert(str_contains(ClassAssessmentReceipts::phases('/b?assessment=','grading',true,7),'grading&amp;deployment=7'),
    'The phase rail carries the chosen deployment.');
$rows = $assessment->teacher(10,1)['rows'];
learningAccessThrows(fn()=>$assessment->saveNote(30,1,30,5,$rows[30]['revision'],'','x',false), 'Students cannot write 특기사항.');
learningAccessThrows(fn()=>$assessment->saveNote(10,1,30,5,$rows[30]['revision'],'',str_repeat('가',501),false), '특기사항 is limited to 500 characters.');
$noteText = '반복 조건의 오류를 찾아 수정함.';
$feedbackBefore = $rows[30]['feedback'];
$assessment->saveNote(10,1,30,5,$rows[30]['revision'],'수업 중 디버깅 관찰',$noteText,false);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(ClassProblemAssessment::noteState($rows[30]) === 'draft' && $rows[30]['feedback'] === $feedbackBefore,
    'Saving 특기사항 keeps feedback untouched and starts as a draft.');
$beforeNote = $resultRow(30);
$noteRun = $assessment->bulk(10,1,'note_approve',[30],$tokens($rows));
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert($noteRun[0]['outcome'] === 'done' && ClassProblemAssessment::noteApproved($rows[30]) && !ClassProblemAssessment::feedbackApproved($rows[30])
    && $resultRow(30)['published'] === $beforeNote['published'] && $resultRow(30)['confirmed'] === $beforeNote['confirmed'],
    '특기사항 bulk approval changes neither feedback, score approval nor publication.');
$assessment->saveNote(10,1,30,5,$rows[30]['revision'],'수업 중 디버깅 관찰과 면담',$noteText,false);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(ClassProblemAssessment::noteState($rows[30]) === 'recheck' && !ClassProblemAssessment::noteApproved($rows[30]),
    'Changing the observation basis marks an approved 특기사항 for re-checking.');
$assessment->saveNote(10,1,30,5,$rows[30]['revision'],'수업 중 디버깅 관찰과 면담',$noteText,true);
$rows = $assessment->teacher(10,1)['rows'];
$withoutNotes = $assessment->bulk(10,1,'publish',[30],$tokens($rows));
learningAccessAssert($withoutNotes[0]['outcome'] === 'done' && $assessment->student(30,1)['note'] === null,
    'Publishing without "특기사항도 공개" keeps an approved 특기사항 private.');
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(ClassProblemAssessment::bulkSkipReason('publish',$rows[30]) === '이미 공개됨' && ClassProblemAssessment::bulkSkipReason('publish',$rows[30],['notes'=>true]) === '',
    'Choosing to include 특기사항 makes an already public result publishable again.');
$withNotes = $assessment->bulk(10,1,'publish',[30],$tokens($rows),['notes'=>true]);
$seen = $assessment->student(30,1);
learningAccessAssert($withNotes[0]['outcome'] === 'done' && $seen['note'] === $noteText && str_contains(ClassAssessmentView::student($seen),'<h3>특기사항</h3><p>'.$noteText.'</p>')
    && ClassProblemAssessment::storedPublishOptions($resultRow(30)['published'])['notes'] === true,
    'Students see the approved 특기사항 only after a publication that included it; the record keeps that choice.');
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert(ClassProblemAssessment::publishedCurrent($rows[30]), 'A result published with 특기사항 is current under its own choices.');
$assessment->saveNote(10,1,30,5,$rows[30]['revision'],'수업 중 디버깅 관찰과 면담','고친 문장임.',true);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert($assessment->student(30,1)['note'] === $noteText && !ClassProblemAssessment::publishedCurrent($rows[30]),
    'Re-approving after publication needs another publication before students see it.');
$fp60 = ClassProblemAssessment::fingerprint(7,$rows[60]['result']);
$assessment->record(10,1,60,7,$rows[60]['revision'],$fp60,true,['scope'=>'total']);
$total = $assessment->student(60,1);
learningAccessAssert($total['scope'] === 'total' && $total['published']['criteria'] === [] && $total['published']['total'] === $rows[60]['result']['total']
    && $total['note'] === null, 'A total-only publication hides per-criterion scores from the student.');
$csv = ClassAssessmentView::csv($assessment->teacher(10,1),7);
learningAccessAssert(substr_count(trim($csv),"\n") === 1 && str_contains($csv,'공개'), 'Score CSV covers the chosen deployment.');
$assessment->save(10,1,7,$corrected,'','',true,'특기사항 보존 확인',[30]);
$rows = $assessment->teacher(10,1)['rows'];
learningAccessAssert($rows[30]['note']['text'] === '고친 문장임.' && ClassProblemAssessment::noteState($rows[30]) === 'draft',
    'A new version keeps written 특기사항 as an unapproved draft.');
$activeClassBeforeArchive=$repository->items[1];
$teacherBeforeArchive=$assessment->teacher(10,1);
$studentBeforeArchive=$assessment->student(60,1);
$storedBeforeArchive=$pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$classes->setArchived(10,1,true);
// The repository fixture records lifecycle commands; persist that boundary state without rewriting evidence.
$classReflection=new ReflectionClass($activeClassBeforeArchive);
$archivedClass=$classReflection->newInstanceWithoutConstructor();
foreach($classReflection->getProperties() as $property){$property->setValue($archivedClass,$property->getName()==='deletedAt'?'2026-12-06 10:00:00':$property->getValue($activeClassBeforeArchive));}
$repository->items[1]=$archivedClass;$pdo->exec("UPDATE classes SET deleted_at='2026-12-06 10:00:00' WHERE id=1");
learningAccessAssert($assessment->student(60,1)===[]&&!$classes->isActiveLearner(1,60),'Archived class hides learner assessment and published result.');
learningAccessAssert($assessment->teacher(10,1)['rows']===$teacherBeforeArchive['rows'],'Authorized teacher keeps archived class marks, original submissions and publication choices.');
learningAccessAssert($classes->isAssignedLearner(1,60),'Archive retains the teacher historical roster.');
learningAccessAssert($classes->classProblemsForUser(1,60)===[],'Archived class student problem body is hidden.');
$classes->setArchived(10,1,false);$repository->items[1]=$activeClassBeforeArchive;$pdo->exec('UPDATE classes SET deleted_at=NULL WHERE id=1');
learningAccessAssert($assessment->student(60,1)===$studentBeforeArchive,'Restoring the same class restores the original learner publication.');
learningAccessAssert($pdo->query('SELECT * FROM class_assessment_results ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$storedBeforeArchive,'Archive and restore leave class submissions, marks and publication storage byte-identical.');
if (in_array('--report-html', $argv, true)) { file_put_contents($argv[array_search('--report-html',$argv,true)+1], $reportHtml); }
echo "Class problem assessment round-trip, 1,024 patterns, confirmation, publication, feedback approval, D-016 bulk actions, report sheets and D-017 특기사항 steps passed.\n";
