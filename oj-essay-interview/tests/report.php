<?php
declare(strict_types=1);

use OJ\EssayInterview\{DeploymentReport as Report, Grading, Rest, Roster, Store};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
const OJEI_STORE_FIXTURE_ONLY = true;
require __DIR__ . '/store.php';
require dirname(__DIR__) . '/src/Rest.php';

$actor = 1;
$id = deployed(1, '과학 문답', $rubric, 2, [2, 3, 5, 6]);
$target = (int) Store::row($id, 2)['target_id'];
$wpdb->update('wp_oj_essay_targets', ['context_type' => 'group', 'context_id' => 'g2', 'label' => '실험반'], ['id' => $target]);
Roster::$classes['group:g2'] = [2, 3, 5, 6];
$record = wp_json_encode([
    ['role' => 'assistant', 'text' => '어떻게 비교할까?', 'canonicalText' => '비공개 원안', 'at' => '2026-01-01T01:00:00Z'],
    ['role' => 'student', 'text' => '그늘에 온도계를 놓아요.', 'at' => '2026-01-01T01:01:00Z'],
    ['role' => 'assistant', 'text' => '조건은 어떻게 맞출까?', 'at' => '2026-01-01T01:02:00Z'],
    ['role' => 'student', 'text' => '같은 시간에 측정해요.', 'at' => '2026-01-01T01:03:00Z'],
]);
$graded = ['status' => 'graded', 'finished_at' => '2026-01-01 01:04:00', 'transcript' => $record,
    'question_bases' => wp_json_encode([2 => ['kind' => 'followUp']]),
    'grade' => wp_json_encode(['total' => 10, 'max' => 10, 'items' => [['label' => '근거', 'score' => 10, 'max' => 10, 'evidence' => '같은 시간']]])];
foreach ([2, 3] as $student) {
    $wpdb->update('wp_oj_essay_sessions', $graded, ['assignment_id' => $id, 'student_id' => $student]);
}
$wpdb->update('wp_oj_essay_sessions', ['status' => 'active', 'transcript' => $record], ['assignment_id' => $id, 'student_id' => 5]);
Grading::save($id, 1, 2, [['score' => 8, 'reason' => '측정 조건을 고정했다.']]);
Grading::publish($id, 1, [2]);
Grading::save($id, 1, 2, [['score' => 0, 'reason' => '측정 횟수는 제시하지 않았다.']]);
$wpdb->insert('wp_oj_essay_targets', ['assignment_id' => $id, 'context_type' => 'individual', 'label' => '재응시', 'created_by' => 1]);
$second = $wpdb->insert_id;
$wpdb->insert('wp_oj_essay_sessions', ['assignment_id' => $id, 'student_id' => 6, 'attempt' => 2, 'status' => 'active',
    'target_id' => $second, 'transcript' => wp_json_encode([['role' => 'student', 'text' => '별도 배포 답변']])]);

// Browser fixture calls the real REST callbacks against this same isolated SQLite connection.
final class WP_REST_Request {
    public function __construct(private array $url, private array $body, private array $query) {}
    public function get_url_params(): array { return $this->url; }
    public function get_json_params(): array { return $this->body; }
    public function get_param(string $name): mixed { return $this->query[$name] ?? null; }
}
if (in_array('--browser', $argv, true)) {
    $wpdb->update('wp_oj_essay_targets', ['closes_at' => '2020-01-01 00:00:00'], ['id' => $target]);
    $routes = ['GET listing' => 'listing', 'GET detail' => 'detail', 'GET monitor'=>'monitor', 'GET submissions' => 'submissions', 'GET assignment/submissions' => 'assessmentSubmissions', 'GET report' => 'report',
        'GET report/evidence' => 'reportEvidence', 'GET report/download' => 'downloadReport', 'POST report' => 'saveReport',
        'GET note-options' => 'noteOptions', 'POST note-options' => 'saveNoteOptions', 'GET notes' => 'studentNote', 'POST notes' => 'saveStudentNote',
        'POST notes/approve' => 'approveStudentNotes'];
    if (in_array('--bulk-notes', $argv, true)) {
        // 특기사항 일괄 승인 fixture: 가나 has a teacher-saved draft, 다라 only the automatic draft.
        Grading::save($id, 1, 3, [['score' => 8, 'reason' => '조건을 일부 설명했다.']]);
        foreach ([2, 3] as $student) {
            \OJ\EssayInterview\StudentNotes::record($id, 1, $target, $student, ['action' => 'auto']);
        }
        $note = \OJ\EssayInterview\StudentNotes::record($id, 1, $target, 2, null);
        \OJ\EssayInterview\StudentNotes::record($id, 1, $target, 2, ['action' => 'save', 'revision' => $note['revision'], 'key' => $note['key'],
            'text' => '측정 조건을 같게 맞추어 비교함.', 'memo' => '']);
    }
    while (($line = fgets(STDIN)) !== false) {
        $req = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (preg_match('~^notes/([1-9][0-9]*)$~D', $req['action'], $match)) {
            $req['action'] = 'notes';
            $req['url']['student'] = (int) $match[1];
        }
        $route = $routes[$req['method'] . ' ' . $req['action']] ?? null;
        $result = $route ? Rest::$route(new WP_REST_Request($req['url'], $req['body'], $req['query'])) : Store::missing();
        echo wp_json_encode(['status' => is_wp_error($result) ? $result->data['status'] : 200, 'body' => $result]) . "\n";
    }
    exit;
}
if (defined('OJEI_NOTE_FIXTURE_ONLY')) {
    return;
}

$activity = Report::activity($id, 1, $target, true);
$before = $wpdb->resultQueries;
$list = \OJ\EssayInterview\Authoring::listing(1,false);
check($wpdb->resultQueries-$before === 4 && array_column($list[0]['receipts'],'submitted','id') === [$target=>2,$second=>0],
    'Four bulk list reads: latest finished attempts with answers per deployment, not started or active students');
$url=['id'=>$id,'target'=>$target];
$directory=Rest::detail(new WP_REST_Request($url,[],[]))['receipts'];
check(array_column($directory,'submitted','id')===[$target=>2,$second=>0] && array_column($directory,'students')===[4,1],
    'Opening one owned assessment returns all authorized deployments and receipt counts without selecting a group');
$monitor=Rest::monitor(new WP_REST_Request($url,[],['target'=>$second]));
check(array_column($monitor['students'],'studentId')===[6] && Rest::monitor(new WP_REST_Request($url,[],['target'=>$second,'student'=>2]))->data['status']===404,
    'Target-scoped monitor excludes other learners and rejects their private detail');
check(Rest::monitor(new WP_REST_Request($url,[],['target'=>$second,'student'=>6,'attempt'=>1]))->data['status']===404,
    'Target-scoped attempt history cannot open a previous deployment');
check(Rest::publish(new WP_REST_Request($url,['target'=>$second,'students'=>[2]],[]))['published']===0 &&
    Rest::grade(new WP_REST_Request($url,['target'=>$second,'student'=>2,'items'=>[['score'=>0,'reason'=>'합성']]],[]))->data['status']===404,
    'Foreign-target publish and grade do not write even when the teacher owns both deployments');
$status=Rest::submissions(new WP_REST_Request($url,[],[]));
$source=Rest::submissions(new WP_REST_Request($url,[],['student'=>2]));
$all = Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],[]));
check(array_column($all['students'],'student') === [2,3,5,6]
    && array_column($all['students'],'attempt','student')[6] === 2
    && array_column($all['students'],'targetId','student')[6] === $second,
    'Assessment submissions defaults to one latest row per student and retains actual retake target');
$allKeys = array_keys($all['students'][0]); sort($allKeys);
$focusKeys = array_keys($all['students'][0]['focus']); sort($focusKeys);
check($allKeys === ['answers','at','attempt','departures','focus','name','status','student','submitted','targetId']
    && $focusKeys === ['connection','delayedEvents','departures','lastDepartureAt','lastEventId','lastReturnAt','lastSeenAt','state']
    && !str_contains(serialize($all),'그늘에 온도계'), 'Assessment submission projection contains no source text, score, approval, note or publication payload');
$scoped = Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],['target'=>$target]));
check(array_column($scoped['students'],'student') === [2,3,5]
    && array_column($scoped['students'],'student') === array_column(Rest::monitor(new WP_REST_Request(['id'=>$id],[],['target'=>$target,'rosterScope'=>'current']))['students'],'studentId')
    && Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],['target'=>999]))->data['status'] === 403,
    'Current deployment filter matches monitor latest students and rejects unauthorized targets; history stays on legacy route');
$history = Rest::submissions(new WP_REST_Request($url,[],['student'=>6,'attempt'=>1]));
check($history['attempt'] === 1
    && Rest::submissions(new WP_REST_Request(['id'=>$id,'target'=>$second],[],['student'=>6,'attempt'=>1]))->data['status'] === 404
    && Rest::submissions(new WP_REST_Request($url,[],['attempt'=>1]))->data['status'] === 400,
    'Explicit transcript attempt is bound to the same student and native target');
$monitorAll = Rest::monitor(new WP_REST_Request(['id'=>$id],[],['rosterScope'=>'current']));
$old = Rest::monitor(new WP_REST_Request(['id'=>$id],[],['student'=>6,'attempt'=>1]))['detail'];
check(count($monitorAll['students'])===4 && isset($monitorAll['students'][0]['note'])
    && $old['targetId']===$target && $old['latest']===false
    && Rest::monitor(new WP_REST_Request(['id'=>$id],[],['student'=>6,'attempt'=>999]))->data['status']===404,
    'All-student monitor carries note state and resolves exact historical native target without substituting latest');
check(\OJ\EssayInterview\Authoring::listing(1,false)[0]['groups']===['실험반'],
    'Group labels use native context type and never treat retake individual targets as groups');
foreach ([['grade',['student'=>2,'items'=>[['score'=>8,'reason'=>'기존 근거']]]],['confirm',['students'=>[2]]],['publish',['students'=>[2]]]] as [$method,$payload]) {
    check(is_wp_error(Rest::$method(new WP_REST_Request(['id'=>$id],$payload+['target'=>0],[]))),
        'An explicit aggregate target0 never authorizes native grade, confirmation or publication writes');
}
$wpdb->db->beginTransaction();
$boundedRoster = Roster::$classes['group:g2'];
foreach (range(100,200) as $extra) {
    Roster::$classes['group:g2'][] = $extra;
    $wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$id,'student_id'=>$extra,'attempt'=>1,'target_id'=>$target,
        'status'=>'assigned','transcript'=>'[]']);
}
$wpdb->insert('wp_oj_essay_targets',['assignment_id'=>$id,'context_type'=>'individual','label'=>'재응시','created_by'=>1]);
$third = $wpdb->insert_id;
$wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$id,'student_id'=>6,'attempt'=>3,'target_id'=>$third,
    'status'=>'assigned','transcript'=>'[]']);
$writesBefore = $wpdb->db->query('SELECT total_changes()')->fetchColumn();
$bounded = Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],[]));
check(count($bounded['students'])===105 && count(array_unique(array_column($bounded['students'],'student')))===105
    && array_column($bounded['students'],'student')===array_merge([2,3,5,6],range(100,200))
    && array_column($bounded['students'],'attempt','student')[6]===3
    && array_column($bounded['students'],'targetId','student')[6]===$third,
    'Bounded100-row SQL batches keep every latest student exactly once across repeated retake targets');
check($wpdb->db->query('SELECT total_changes()')->fetchColumn()===$writesBefore,
    'Assessment submission read writes no attempt, grade, approval or report state');
$wpdb->db->rollBack();
Roster::$classes['group:g2'] = $boundedRoster;
$wpdb->db->beginTransaction();
$originalRoster=Roster::$classes['group:g2'];
foreach (range(30,69) as $extra) {
    Roster::$classes['group:g2'][]=$extra;
    $wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$id,'student_id'=>$extra,'attempt'=>1,'target_id'=>$target,'status'=>'graded',
        'transcript'=>$extra===30?'[{"role":"student","text":" "}]':$record]);
}
$wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$id,'student_id'=>3,'attempt'=>2,'target_id'=>$target,'status'=>'active','transcript'=>$record]);
$before=$wpdb->resultQueries;
$scaled=\OJ\EssayInterview\Authoring::listing(1,false);
check($wpdb->resultQueries-$before===4 && $scaled[0]['receipts'][0]['submitted']===40 &&
    count(array_filter(array_column(Report::activity($id,1,$target,false)['students'],'submitted')))===40,
    '40 additional students still take four list reads; blank completion and superseded attempt match scoped receipts');
$wpdb->db->rollBack();
Roster::$classes['group:g2']=$originalRoster;
$safe=['student','name','attempt','answers','submitted','at'];
check(array_keys($status)===['students'] && count($status['students'])===4 && array_reduce($status['students'],
    static fn($ok,$row)=>$ok && array_keys($row)===$safe,true), 'REST submission roster allowlist excludes every grade, note and publication field');
check(array_keys($source)===[...$safe,'messages'] && count($source['messages'])===4 && array_reduce($source['messages'],
    static fn($ok,$m)=>$ok && array_keys($m)===['label','text','turn','at'],true)
    && $source['messages'][1]['text']==='그늘에 온도계를 놓아요.' && !str_contains(serialize($source),'비공개 원안'),
    'REST source allowlist returns delivered words only after publication and a private revision');
check($activity['counts'] === '대상 4명 · 제출 2명 · 미제출 2명 · 평가 확정 1명 · 제출 후 미확정 1명', 'completion and explicit confirmation are distinct');
check(str_contains($activity['draft'], '평균 0/10점') && str_contains($activity['draft'], '측정 횟수는 제시하지 않았다.')
    && !str_contains($activity['draft'], '별도 배포 답변') && !str_contains($activity['draft'], '비공개 원안'), 'real zero, revised private grade, historical target scope');
check(Report::activity($id, 1, $second, false, 2)->data['status'] === 404
    && !str_contains(serialize(Report::activity($id, 1, $target, false)), '확정'), 'submission roster omits scoring and detail cannot cross targets');
$fields = ['evidence' => $activity['draft'], 'observation' => '교사 관찰 비공개', 'nextLesson' => '다음 시간에 반복 측정'];
$write = ['fields' => $fields, 'revision' => 0];
check(Report::download($id, 1, $target)->data['status'] === 404 && Report::save($id, 1, $target, $write)['revision'] === 1, 'first save is explicit');
check(Report::save($id, 1, $target, $write)->data['status'] === 409 && Report::read($id, 1, $target)['fields'] === $fields
    && str_contains(Report::download($id, 1, $target)['content'], $fields['observation']), 'stale writer rejected and exact saved text survives reopen and export');
check(Report::read($id, 1, $second)['revision'] === 0 && Report::read($id, 7, $target)->data['status'] === 404
    && Report::save($id + 1, 1, $target, $write)->data['status'] === 404, 'other target, author, assessment are isolated');
$student = studentRequest('session', $id, 2);
check($student['grade']['total'] === 8 && !str_contains(serialize([$student, studentRequest('studentListing', 2), Grading::scores($id, 1, true)]), $fields['observation']),
    'student and scores export never include private report; prior published grade preserved');
Roster::$classes['group:g2'] = [3, 5, 6];
check(array_column(Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],[]))['students'],'student')===[6]
    && count(Rest::monitor(new WP_REST_Request(['id'=>$id],[],[]))['students'])===4
    && array_column(Rest::monitor(new WP_REST_Request(['id'=>$id],[],['rosterScope'=>'current']))['students'],'studentId')===[6]
    && Rest::monitor(new WP_REST_Request(['id'=>$id],[],['rosterScope'=>'all']))->data['status']===400,
    'New submission read applies current target scope while original owner monitor preserves historical records');
check(array_column(\OJ\EssayInterview\Authoring::listing(1,false)[0]['receipts'],'id')===[$second],'Changed group roster removes its count and link without hiding other authorized deployments');
foreach ([Rest::submissions(new WP_REST_Request($url,[],['student'=>2])),Report::read($id, 1, $target), Report::download($id, 1, $target), Report::activity($id, 1, $target, true),
    Report::save($id, 1, $target, ['revision' => 1, 'fields' => $fields])] as $denied) {
    check($denied->data['status'] === 403, 'changed roster blocks access including previously saved free text');
}
Roster::$down = true;
check(Report::read($id, 1, $target)->data['status'] === 503, 'roster outage fails closed');
check(Rest::assessmentSubmissions(new WP_REST_Request(['id'=>$id],[],[]))->data['status']===503
    && Rest::monitor(new WP_REST_Request(['id'=>$id],[],['rosterScope'=>'current']))->data['status']===503,
    'New submission read fails closed on SDK roster outage instead of returning a partial successful list');
