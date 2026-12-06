<?php
declare(strict_types=1);

namespace LearningMaterials\Materials {
    // Windows test account can create files in its writable fixture but its ACL predicate can report false.
    function is_writable(string $path):bool { return \is_dir($path); }
}

namespace {
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use LearningMaterials\Addon\{Runtime_Bridge, Workspace_Provider};
use LearningMaterials\Materials\{Assessment_Share, Material_Repository, Material_Settings, Material_Sharing, Material_Storage};

require __DIR__.'/school-sharing.php';
foreach (['Database/Installer','Materials/Material_Repository','Materials/Material_Settings','Materials/Material_Storage','Materials/Google_Link','Materials/Assessment_Share','Addon/Workspace_Provider'] as $file) {
    require dirname(__DIR__).'/src/'.$file.'.php';
}
define('WP_CONTENT_DIR',sys_get_temp_dir().'/learning-material-share-'.bin2hex(random_bytes(8)));
define('ARRAY_A','ARRAY_A');
function get_current_user_id():int { return $GLOBALS['materialTestUser'] ?? 11; }
function __(string $text,string $domain=''):string { return $text; }
function wp_timezone():DateTimeZone { return new DateTimeZone('Asia/Seoul'); }
function current_time($format,$gmt):string { return gmdate('Y-m-d H:i:s'); }
function home_url($path):string { return 'https://lesson.test'.$path; }
function sanitize_text_field($text):string { return trim(strip_tags($text)); }
function sanitize_textarea_field($text):string { return trim(strip_tags($text)); }
function do_action($hook,...$args):void {
    if ($hook==='oj_assessment_share_on_rollback') { $GLOBALS['cleanupMaterial'][]=$args[0]; }
    if ($hook==='oj_assessment_share_plan_file') {
        check(!file_exists($args[0]) && !is_link($args[0]) && is_dir(dirname($args[0])), 'Material path planned before allocation');
        $GLOBALS['plannedMaterials'][]=$args;
    }
}
function materialRejects(callable $run):bool { try { $run(); } catch (DomainException) { return true; } return false; }
$wpdb=new class {
    public string $prefix='wp_';
    public string $last_error='';
    public int $insert_id=0;
    public PDO $pdo;
    public function __construct() {
        $this->pdo=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE wp_learning_materials (id INTEGER PRIMARY KEY, title TEXT, description TEXT, source_url TEXT, storage_filename TEXT, original_filename TEXT, extension TEXT, mime_type TEXT, file_size INTEGER, uploaded_by_user_id INTEGER, created_at TEXT, updated_at TEXT, category TEXT, tags_json TEXT, is_pinned INTEGER, publication_status TEXT, publish_from TEXT, publish_until TEXT)');
        $this->pdo->exec('CREATE TABLE wp_learning_material_groups (id INTEGER PRIMARY KEY, material_id INTEGER, group_id TEXT)');
    }
    public function prepare(string $sql,int $id):string { return sprintf($sql,$id); }
    public function get_row(string $sql,$mode):?array { return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC) ?: null; }
    public function get_col(string $sql):array { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN); }
    public function insert(string $table,array $data,array $formats):int {
        $q=$this->pdo->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')');
        $q->execute(array_values($data));
        $this->insert_id=(int)$this->pdo->lastInsertId();
        return $q->rowCount();
    }
    public function delete(string $table,array $where,array $format):int {
        $q=$this->pdo->prepare("DELETE FROM $table WHERE material_id=?");
        $q->execute([$where['material_id']]);
        return $q->rowCount();
    }
};
$contextGateway=new class implements Api\AddonContextGatewayV1 {
    public function snapshot(Api\AddonContextSnapshotRequestV1 $request):Api\AddonContextSnapshotResultV1 { throw new LogicException(); }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $query):Api\AddonContextPageV1 { throw new LogicException(); }
    public function authorize(Api\AddonContextAccessRequestV1 $request):Api\AddonContextAccessDecisionV1 {
        $ok=$request->actorUserId()===30 && $request->contextId()==='group:7' && $request->operation()==='participate';
        $snap=$ok?new Api\AddonContextSnapshotV1('group','group:7','7반','active','r1','member'):null;
        return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'forbidden',$snap,'materials-test');
    }
};
$runtime=new class($gateway,$contextGateway) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $schools,private Api\AddonContextGatewayV1 $contexts) {}
    public function schools():Api\AddonSchoolGatewayV1 { return $this->schools; }
    public function contexts():Api\AddonContextGatewayV1 { return $this->contexts; }
    public function aiTasks():Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
    public function snapshot():Api\AddonRuntimeSnapshotV1 {
        return new Api\AddonRuntimeSnapshotV1('learning-materials','1.2.3','2.0.0','2.8.0','1.0.0','1.14.0','accepted','','rev1',[],'materials-test');
    }
};
Runtime_Bridge::connect($runtime);
$repo=new Material_Repository();
$storage=new Material_Storage();
$bytes="동의하고 공개 범위를 확인합니다.\n자료의 둘째 줄입니다.\n";
try {
    $materialTestUser=11;
    $file=$storage->store_archive('정보윤리.txt',$bytes);
    check(count($plannedMaterials)===2 && $plannedMaterials[0][2] && !is_file($plannedMaterials[0][0]) &&
        hash_file('sha256',$plannedMaterials[1][0])===$plannedMaterials[1][1], 'Staging file and final material planned with original hash');
    $source=$repo->create('정보윤리 읽기','이용 전에 확인',$file,11,['group:55'],new Material_Settings('정보',['윤리','공개'],true),true);
    (new Material_Sharing())->register(11,$source);
    $out=Assessment_Share::download(11,(string)$source);
    check($out['files']===['original'=>$bytes] && !isset($out['definition']['uploaded_by_user_id'],$out['definition']['group_ids']),'Exact original without class or teacher IDs');
    $materialTestUser=20;
    check(materialRejects(static fn()=>Assessment_Share::download(20,(string)$source)),'A teacher at another school cannot download the original');
    $materialTestAdmin=20;
    check(materialRejects(static fn()=>Assessment_Share::download(20,(string)$source)),'Site settings administrator also needs item access');
    $materialTestUser=12;
    $gateway->shares['material|'.$source]['editors'][]=12;
    check(Assessment_Share::download(12,(string)$source)===$out,'A designated co-editor can export');
    Runtime_Bridge::reset();
    check(materialRejects(static fn()=>Assessment_Share::download(12,(string)$source)),'A missing school gateway cannot establish delegated edit access');
    $materialTestUser=20;
    check(materialRejects(static fn()=>Assessment_Share::download(20,(string)$source)),'Site settings alone cannot override ownership on an older platform');
    $materialTestUser=11;
    check(Assessment_Share::download(11,(string)$source)===$out,'The source uploader with material rights can export without the gateway');
    Runtime_Bridge::connect($runtime);
    $materialTestUser=20;
    $cleanupMaterial=[];
    $wpdb->pdo->beginTransaction();
    $new=Assessment_Share::restore(20,$out['definition'],$out['files']);
    $wpdb->pdo->commit();
    $id=(int)$new['ref'];
    $copy=$repo->find($id);
    check($copy->uploaded_by_user_id===20 && $copy->publication_status==='draft' && !$copy->is_available() && !$repo->group_ids_for($id),'New teacher, draft status, no inherited group');
    check($gateway->canEditShared(20,'material',$id) && !$gateway->canEditShared(11,'material',$id),'New school access assigned to the importing teacher');
    check($copy->storage_filename!==$file['storage_filename'] && $storage->read($copy->storage_filename)===$bytes && $storage->read($file['storage_filename'])===$bytes,'New intact original and old file unaffected');
    check(Assessment_Share::download(20,$new['ref'])===$out,'Contents, tags and name round trip');
    $q=['scope'=>'resolve','actor_id'=>30,'ref'=>'material:'.$id,'group_ids'=>[7]];
    $materialTestUser=30;
    check(Workspace_Provider::query($q)===[],'Draft cannot be opened as student');
    $wpdb->pdo->exec("UPDATE wp_learning_materials SET publication_status='published' WHERE id=$id");
    $wpdb->insert('wp_learning_material_groups',['material_id'=>$id,'group_id'=>'group:7'],['%d','%s']);
    $visible=Workspace_Provider::query($q);
    check(count($visible)===1 && $visible[0]['ref']===$q['ref'] && $visible[0]['group_id']===7,'Imported generic class link resolves after assignment to a real group');
    check(Workspace_Provider::query(array_replace($q,['ref'=>'material:'.$id.':g:99']))===[],'Forged group target rejected');
    $materialTestUser=31;
    check(Workspace_Provider::query(array_replace($q,['actor_id'=>31]))===[],'Nonmember cannot open the newly assigned material');
    check(materialRejects(static fn()=>Assessment_Share::restore(31,$out['definition'],$out['files'])),'Student cannot create a copy');
    $materialTestUser=20;
    $bad=$out['definition']; $bad['original_filename']='이미지.png';
    check(materialRejects(static fn()=>Assessment_Share::restore(20,$bad,$out['files'])),'Invalid file type rejected before import');
    $cleanupMaterial=[];
    $wpdb->pdo->beginTransaction();
    $failed=Assessment_Share::restore(20,$out['definition'],$out['files']);
    $discard=$repo->find((int)$failed['ref'])->storage_filename;
    $wpdb->pdo->rollBack();
    foreach (array_reverse($cleanupMaterial) as $cleanup) { $cleanup(); }
    check(!$repo->find((int)$failed['ref']) && !file_exists(WP_CONTENT_DIR.'/learning-materials-private/'.$discard),'Package rollback removes its new DB row and independent file');
    echo "Material archive: title, tags, original bytes, new owner, draft, class membership and package rollback passed.\n";
} finally {
    $folder=WP_CONTENT_DIR.'/learning-materials-private';
    if (is_dir($folder)) {
        foreach (new DirectoryIterator($folder) as $entry) { if (!$entry->isDot()) { unlink($entry->getPathname()); } }
        rmdir($folder);
    }
    if (is_dir(WP_CONTENT_DIR)) { rmdir(WP_CONTENT_DIR); }
}
}
