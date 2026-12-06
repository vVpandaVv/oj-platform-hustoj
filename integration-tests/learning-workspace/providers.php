<?php
declare(strict_types=1);

// Run with PHP + pdo_sqlite. Real addon manifests, repositories and page handlers;
// WordPress posts/capabilities and the platform group gateway are local fixtures.
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonRegistrationGateway;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceSelectionDenied;
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Addon\TopicOverviewPageHandler;
use TeachingTools\Addon\Workspace_Provider as Tools;

$root = dirname(__DIR__, 2);
require $root . '/readcontents-library/tests/reader-wordpress.php';
spl_autoload_register(static function ($class) use ($root) {
    foreach (['TeachingTools'=>'teaching-tools','LearningMaterials'=>'learning-materials','OjConceptLab'=>'oj-concept-lab'] as $ns=>$dir) {
        if (str_starts_with($class, $ns . '\\')) require $root . '/' . $dir . '/src/' . str_replace('\\','/', substr($class, strlen($ns)+1)) . '.php';
    }
});
$actor = 7; $options = []; $checks = 0;
function get_current_user_id(): int { return $GLOBALS['actor']; }
function current_time($type, $utc=false): string { return gmdate('Y-m-d H:i:s'); }
function get_option($key, $default=false) { return $GLOBALS['options'][$key] ?? $default; }
function verify($ok, $message): void { ++$GLOBALS['checks']; if (!$ok) throw new RuntimeException($message); }
function role(int $actor): void {
    $GLOBALS['actor'] = $actor;
    foreach (['learning_materials_view','teaching_tools_join','oj_concept_lab_learn'] as $cap) $GLOBALS['readerExtraCapabilities'][Api\AddonCapabilityKeyV1::wordpress($cap)] = true;
    foreach (['learning_materials_manage','teaching_tools_host'] as $cap) $GLOBALS['readerExtraCapabilities'][Api\AddonCapabilityKeyV1::wordpress($cap)] = $actor === 7;
    $GLOBALS['readerExtraCapabilities']['oj_access_console'] = $actor === 7;
}
role(7);
$addons = ['readcontents-library'=>[ReadContents\Library\Addon\ReadContentsLibraryAddon::class,'register'],
    'learning-materials'=>[LearningMaterials\Addon\Oj_Platform_Registration::class,'build'],
    'teaching-tools'=>[TeachingTools\Addon\Oj_Platform_Registration::class,'build'],
    'oj-concept-lab'=>[OjConceptLab\Addon\Registration::class,'build']];
foreach (array_keys($addons) as $id) {
    $file = $root . '/' . $id . '/' . ($id === 'readcontents-library' ? 'contents-editor' : $id) . '.php';
    preg_match('/^ \* Version: ([^\s]+)/m', file_get_contents($file), $v);
    $prefix = str_replace('-', '_', strtoupper($id));
    define($prefix . '_FILE', $file); define($prefix . '_VERSION', $v[1]);
}
function build(array $addons): array {
    $errors = new class implements CodingPanda\OjPlatform\Kernel\Error\ErrorReporter { public function report(Throwable $e): void { throw $e; } };
    $gateway = new AddonRegistrationGateway('1.0.0', $errors);
    foreach ($addons as $register) $register($gateway);
    $providers = [];
    foreach ($gateway->close() as $candidate) {
        $slot = $candidate->manifestValue()?->learningWorkspace();
        verify(is_callable($slot['query'] ?? null) && !empty($slot['label']), $candidate->addonId() . ' provider');
        $providers[$candidate->addonId()] = $slot['query'];
    }
    return $providers;
}
$slots = build($addons);
foreach (array_keys($addons) as $id) {
    verify(!isset(build(array_diff_key($addons, [$id=>true]))[$id]), 'Omitted provider not retained ' . $id);
    verify(isset(build([$id=>$addons[$id]])[$id]), 'Independent re-registration ' . $id);
}
function ask($id, $scope, $ref='', array $other=[]): array {
    return ($GLOBALS['slots'][$id])($other + ['scope'=>$scope,'actor_id'=>get_current_user_id(),'teacher'=>get_current_user_id()===7,
        'class_id'=>3,'group_ids'=>[12],'ref'=>$ref,'offset'=>0,'limit'=>20]);
}
$repo = new ContentRepository(); $parent = null; $refs = [];
foreach (['topic','chapter','section','lesson'] as $type) {
    $node = $repo->createNode(['type'=>$type,'title'=>'Unit '.$type,'slug'=>'u-'.$type,'parentId'=>$parent,'status'=>'published']);
    $parent = $ids[$type] = $node->id; $refs[] = 'rc:'.$type.':'.$node->id;
}
$id = 'readcontents-library';
verify(array_column(ask($id,'choices'),'ref') === $refs, 'Four actual published node types');
verify(array_column(ask($id,'choices','',['offset'=>2,'limit'=>1]),'ref') === [$refs[2]], 'Reading pagination');
$sibling = $repo->createNode(['type'=>'section','title'=>'Excluded sibling','parentId'=>$ids['chapter'],'status'=>'published']);
$repo->createNode(['type'=>'lesson','title'=>'Sibling lesson','parentId'=>$sibling->id,'status'=>'published']);
$url = ask($id,'resolve',$refs[2])[0]['url']; parse_str(parse_url($url,PHP_URL_QUERY),$query);
$page = (new TopicOverviewPageHandler())->handle(new Api\AddonPageRequestV1('addon.readcontents_library.topic_overview',7,['topic_slug'=>'u-topic'],$query,'ko_KR','test'));
verify(str_contains($page->body(),'Unit lesson') && !str_contains($page->body(),'Sibling lesson'), 'Section link opens only selected section');
$hidden = $repo->createNode(['type'=>'lesson','title'=>'Protected lesson','parentId'=>$ids['section'],'status'=>'published']);
$readerPosts[(int)$hidden->id]->post_password='protected';
$page = (new TopicOverviewPageHandler())->handle(new Api\AddonPageRequestV1('addon.readcontents_library.topic_overview',7,['topic_slug'=>'u-topic'],$query,'ko_KR','test'));
verify(!str_contains($page->body(),'Protected lesson') && ask($id,'resolve','rc:lesson:'.$hidden->id)===[], 'Password-protected descendants absent from both overview and resolver');
$repo->updateNode($parent,['title'=>'New lesson title','slug'=>'new-lesson']);
verify(ask($id,'resolve',$refs[3])[0]['url'] === '/oj-addons/readcontents-library/new-lesson?lesson_id='.$parent, 'Immutable ref follows rename');
$repo->updateNode($ids['chapter'],['status'=>'draft']);
verify(ask($id,'resolve',$refs[3]) === [] && ask($id,'resolve','rc:topic:'.$parent) === [], 'Ancestor and exact type enforced');
$repo->updateNode($ids['chapter'],['status'=>'published']);
$readerPosts[(int)$ids['topic']]->post_status='trash';
verify(ask($id,'resolve',$refs[3]) === [], 'Trashed ancestor denied');

$id = 'oj-concept-lab';
$openRef = 'concept:binary-search';
verify(ask($id,'choices','',['teacher'=>false]) === [] && (ask($id,'resolve',$openRef,['teacher'=>false])[0]['ref'] ?? null) === $openRef,
    'A learn-only user can open a public concept but cannot list teacher choices');
foreach (['choices','resolve'] as $scope) {
    $denied = false;
    try { ask($id,$scope,$scope === 'resolve' ? $openRef : '', ['limit'=>1]); }
    catch (WorkspaceSelectionDenied) { $denied = true; }
    verify($denied, 'Console access without concept management must not grant teacher '.$scope);
}
$readerExtraCapabilities[Api\AddonCapabilityKeyV1::wordpress('oj_concept_lab_manage')] = true;
$first = ask($id,'choices','',['limit'=>1]);
$next = ask($id,'choices','',['offset'=>1,'limit'=>1]);
verify(count($first) === 1 && count($next) === 1 && $first[0]['ref'] !== $next[0]['ref'], 'Eligible teacher sees distinct concept pages');
$concept = $first[0];
$result = ask($id,'resolve',$concept['ref']);
verify(count($result) === 1 && $result[0]['ref'] === $concept['ref'] && $result[0]['title'] === $concept['title']
    && $result[0]['url'] === '/oj-addons/oj-concept-lab/activities/'.substr($concept['ref'],8), 'Selected concept opens its registered activity');
$options['oj_concept_lab_closed'] = [substr($concept['ref'],8)];
verify(ask($id,'resolve',$concept['ref']) === [] && ask($id,'choices','',['limit'=>1]) === $next, 'Closed concept no longer selectable or resolvable');
unset($options['oj_concept_lab_closed'], $readerExtraCapabilities[Api\AddonCapabilityKeyV1::wordpress('oj_concept_lab_manage')]);

define('ARRAY_A','ARRAY_A');
$wpdb = new class {
    public $prefix='t_', $last_error=''; public PDO $db;
    function __construct(){ $this->db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); }
    function prepare($sql,...$args){ return preg_replace_callback('/%[ds]/',static function($m)use(&$args){$arg=array_shift($args);return $m[0]==='%d'?(string)(int)$arg:$GLOBALS['wpdb']->db->quote($arg);},$sql); }
    function get_results($sql,$fmt){return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);}
    function get_col($sql){return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);}
    function get_row($sql,$fmt){return $this->db->query($sql)->fetch(PDO::FETCH_ASSOC);}
};
$wpdb->db->exec("CREATE TABLE t_learning_materials(id INTEGER PRIMARY KEY,title TEXT,uploaded_by_user_id INTEGER,publication_status TEXT,publish_from TEXT,publish_until TEXT);
CREATE TABLE t_learning_material_groups(id INTEGER PRIMARY KEY,material_id INTEGER,group_id TEXT);
INSERT INTO t_learning_materials VALUES (1,'Book',7,'published',NULL,NULL),(2,'Handout',7,'published',NULL,NULL),(3,'Not yet',7,'published','2099-01-01',NULL);
INSERT INTO t_learning_material_groups VALUES (1,2,'group:12');
CREATE TABLE t_teaching_tools_sessions(id INTEGER PRIMARY KEY,join_code TEXT,tool_type TEXT,mode TEXT,owner_user_id INTEGER,context_type TEXT,context_id TEXT,state TEXT,status TEXT,expires_at TEXT);
INSERT INTO t_teaching_tools_sessions VALUES (4,'ABC123','quiz','live',7,'group','group:12','{}','active','2099-01-01');
CREATE TABLE t_teaching_tools_session_participants(id INTEGER PRIMARY KEY,session_id INTEGER,user_id INTEGER,data TEXT);
INSERT INTO t_teaching_tools_session_participants VALUES(1,4,8,'{\"autoEnrolled\":true}'),(2,4,9,'{\"autoEnrolled\":true}');");
$wpdb->db->prepare('UPDATE t_teaching_tools_sessions SET state=?')->execute([json_encode(['responses'=>[['student'=>['id'=>8],'text'=>'private answer','value'=>0]]])]);
$gw = new class implements Api\AddonContextGatewayV1 {
    public array $members=[8,9];
    function authorize(Api\AddonContextAccessRequestV1 $q): Api\AddonContextAccessDecisionV1 {
        $ok=$q->contextId()==='group:12' && ($q->operation()==='participate'?in_array($q->actorUserId(),$this->members,true):$q->actorUserId()===7)
            && (!$q->learnerUserId()||in_array($q->learnerUserId(),$this->members,true));
        return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:12','Group','active','r1','owner'):null,'test');
    }
    function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{throw new LogicException();}
    function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{throw new LogicException();}
};
$runtime = new class($gw) implements Api\AddonRuntimeContextV1 {
    function __construct(private Api\AddonContextGatewayV1 $gw){}
    function contexts():Api\AddonContextGatewayV1{return $this->gw;}
    function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('learning-materials','1.1.6','^2.0','2.3.0','^1.0','1.14.0','accepted','','catalog',[],'test');}
    function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException();}
};
LearningMaterials\Addon\Runtime_Bridge::connect($runtime);
TeachingTools\Addon\Seating\Runtime_Bridge::connect($runtime);
$id='learning-materials';
verify(array_column(ask($id,'choices'),'ref') === ['material:1','material:2:g:12'], 'Material publication and target binding');
$assigned = ask($id,'resolve','material:2:g:12');
verify(count($assigned) === 1 && $assigned[0]['group_id'] === 12
    && ask($id,'resolve','material:2') === [array_replace($assigned[0], ['ref'=>'material:2'])],
    'Imported identity resolves through the eligible assigned group');
foreach (['material:2','material:2:g:12'] as $ref) {
    verify(ask($id,'resolve',$ref,['group_ids'=>[99]]) === [], 'Neither imported nor targeted ref escapes its assigned group');
}
$id='teaching-tools'; $ref='session:4:g:12';
verify(ask($id,'choices')[0]['ref'] === $ref && Tools::destination($ref,true)['code'] === 'ABC123', 'Owner can open current session');
$rows=ask($id,'assessments');
verify(array_column($rows,'state')===['submitted','not_submitted'] && !str_contains(json_encode($rows),'private answer') && !isset($rows[0]['score']), 'Actual roster and absence, no raw answers or grades');
verify(ask($id,'assessments','',['limit'=>1,'offset'=>1])===[$rows[1]], 'Assessment row pagination');
$setQuiz = $wpdb->db->prepare('UPDATE t_teaching_tools_sessions SET state=? WHERE id=4');
$votes = [['userId'=>8,'optionIndex'=>0]];
$setQuiz->execute([json_encode(['votes'=>$votes])]);
verify(array_column(ask($id,'assessments'),'state')===['submitted','not_submitted'], 'Legacy vote with option zero is a submission, not a score');
$setQuiz->execute([json_encode(['responses'=>[],'votes'=>$votes])]);
verify(array_column(ask($id,'assessments'),'state')===['not_submitted','not_submitted'], 'Cleared modern responses supersede legacy votes');
$setQuiz->execute(['{']);
verify(array_column(ask($id,'assessments'),'state')===['unavailable','unavailable'], 'Damaged source is not evidence of non-submission');
$wpdb->db->exec("UPDATE t_teaching_tools_sessions SET tool_type='quickboard' WHERE id=4");
$wpdb->db->prepare('UPDATE t_teaching_tools_session_participants SET data=? WHERE user_id=8')->execute([json_encode(['autoEnrolled'=>true,'quickboard'=>['submittedAt'=>123,'elements'=>['private sketch']]])]);
verify(ask($id,'assessments')===[array_replace($rows[0],['title'=>'미니보드 #4']),array_replace($rows[1],['title'=>'미니보드 #4'])], 'Quickboard exposes only submission timestamp presence');
$wpdb->db->exec("UPDATE t_teaching_tools_sessions SET owner_user_id=9 WHERE id=4");
verify(ask($id,'resolve',$ref)===[] && ask($id,'assessments')===[], 'Group management alone does not grant session ownership');
$wpdb->db->exec("UPDATE t_teaching_tools_sessions SET owner_user_id=7 WHERE id=4");
role(8);
verify(count(ask($id,'assessments'))===1 && ask($id,'assessments')[0]['student_id']===8 && !str_contains(json_encode(ask($id,'resolve',$ref)),'ABC123'), 'Student sees self, no code in bookmark');
verify(ask($id,'assessments','',['teacher'=>true])===[] && ask($id,'resolve',$ref,['actor_id'=>7])===[], 'Spoofed flag and actor denied');
verify(ask('learning-materials','resolve','material:2:g:12')[0]['group_id']===12, 'Actual material membership');
$gw->members=[9];
verify(ask('learning-materials','resolve','material:2:g:12')===[] && ask('learning-materials','resolve','material:2')===[]
    && Tools::destination($ref,false)===null && ask($id,'assessments')===[], 'Membership revocation affects imported refs, bookmarks and direct joins');
role(7);
verify(array_column(ask($id,'assessments'),'student_id')===[9], 'Teacher roster rechecked');
$wpdb->db->exec("UPDATE t_teaching_tools_sessions SET status='ended'; UPDATE t_learning_material_groups SET group_id='group:99'");
verify(ask($id,'resolve',$ref)===[] && ask('learning-materials','resolve','material:2:g:12')===[], 'Changed deployment target and ended session unavailable');
foreach (['oj-concept-lab','readcontents-library','learning-materials'] as $id) verify(ask($id,'assessments')===[], 'No invented assessment '.$id);
echo "Workspace providers: $checks source-backed checks passed.\n";
