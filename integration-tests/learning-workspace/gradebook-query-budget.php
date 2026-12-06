<?php
declare(strict_types=1);

// Reuse the ACLs, both audiences' visibility assertions, and real SQLite repositories.
require dirname(__DIR__, 2).'/oj-essay-interview/tests/workspace-providers.php';
final class GradebookQueryBudget
{
    public int $reads = 0;
    public function __construct(private object $db) {}
    public function __get(string $key): mixed { return $this->db->$key; }
    public function __call(string $method, array $args): mixed {
        if (in_array($method, ['get_results','get_row','get_col','get_var'], true)) { ++$this->reads; }
        return $this->db->$method(...$args);
    }
}
$actor = 10;
$members = range(20,59);
$primmDb->query("UPDATE test_oj_primm_activities SET status='active' WHERE id=1");
$primmDb->query("INSERT INTO test_oj_primm_activities(id,creator_user_id,context_type,context_id,title,status,data_json) VALUES (4,10,'group','group:7','Second','active','{}')");
$essayDb->query("INSERT INTO wp_oj_essay_targets VALUES(4,1,'group','group:7','Second',NULL)");
$p2 = $store->insert('deployment',['group_id'=>7,'teacher_id'=>10,'owner_id'=>10,'state'=>'open','title'=>'Second'],[]);
foreach ($members as $student) {
    $entry = $session;
    $entry['student_id'] = $student;
    $entry['id'] = 1000 + $student;
    $entry['attempt'] = 2;
    $entry['teacher_grade'] = $essayGrade(7);
    $entry['published_grade'] = null;
    $essayDb->insert('wp_oj_essay_sessions',$entry);
    $entry['id'] += 1000;
    $entry['target_id'] = 4;
    $entry['teacher_grade'] = $essayGrade(9);
    $essayDb->insert('wp_oj_essay_sessions',$entry);
    $primmDb->insert('test_oj_primm_attempts',['activity_id'=>4,'user_id'=>$student,'version'=>1,'state_json'=>'{"status":"in_progress","completed_stages":["predict"]}']);
    foreach ([$d,$p2] as $deployment) {
        $store->insert('submission',['parent_id'=>$deployment['id'],'group_id'=>7,'teacher_id'=>10,'owner_id'=>$student,'state'=>'confirmed','score'=>8],
            ['review'=>$review(8),'explanation'=>'PRIVATE','objective'=>['passed'=>true,'status'=>'ok','score'=>100]]);
    }
}
foreach (['oj-essay-interview'=>$essayDb,'oj-primm'=>$primmDb,'oj-physical-computing'=>$essayDb] as $id=>$db) {
    $wpdb = new GradebookQueryBudget($db);
    $page = static fn(int $skip,int $limit,array $extra=[]) => ($gateway->providers[$id])($extra + ['scope'=>'assessments','teacher'=>get_current_user_id()===10,
        'actor_id'=>get_current_user_id(),'group_ids'=>[7],'class_id'=>0,'ref'=>'','offset'=>$skip,'limit'=>$limit]);
    $all = $page(0,80);
    expectWorkspace(count($all) === 80 && !str_contains(json_encode($all),'PRIVATE'), "$id two assessments per learner, no raw evidence");
    expectWorkspace(array_column($all,'student_id') === array_merge(...array_map(static fn($i)=>[$i,$i],$members)), "$id roster order");
    expectWorkspace($wpdb->reads <= 10, "$id exceeded 10 reads for 80 assessment rows: ".$wpdb->reads);
    echo "$id: 40 learners, 2 deployments, 80 rows: ".$wpdb->reads." SELECTs\n";
    expectWorkspace($page(19,40) === array_slice($all,19,40), "$id offset inside a learner's pair");
    if ($id==='oj-essay-interview') { expectWorkspace(array_column($all,'score')===array_merge(...array_fill(0,40,[9.0,7.0])), 'latest target-specific confirmed grades'); }
    if ($id==='oj-physical-computing') { expectWorkspace(array_unique(array_column($all,'score'))===[8.0], 'confirmed physical grades'); }
    $actor=20;
    $own=$page(0,80);
    // Students can also see a different teacher's open physical deployment in their own group.
    $expectedCount = $id === 'oj-physical-computing' ? 3 : 2;
    expectWorkspace(count($own)===$expectedCount && array_column($own,'student_id')===array_fill(0,$expectedCount,20)
        && !array_column($own,'score') && !array_column($own,'rubric'), "$id no unpublicized grades or other learners");
    $today=$page(0,80,['view'=>'today']);
    expectWorkspace(array_column($today,'state','ref')===array_column($own,'state','ref'), "$id home and full list must agree");
    $actor=10;
}
