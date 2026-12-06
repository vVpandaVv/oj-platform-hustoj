<?php
declare(strict_types=1);
require __DIR__.'/group-labels.php';
spl_autoload_register(static function(string $class): void {
    foreach (['CodingPanda\\OjPlatform\\'=>dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src/', 'LearningMaterials\\'=>dirname(__DIR__).'/src/'] as $prefix=>$root) {
        if (str_starts_with($class,$prefix)) { require $root.str_replace('\\','/',substr($class,strlen($prefix))).'.php'; return; }
    }
});
define('ARRAY_A','ARRAY_A');
$wpdb = new class {
    public string $prefix='test_', $last_error='';
    public PDO $db;
    public function __construct(){ $this->db=new PDO('sqlite::memory:'); }
    public function prepare($sql,...$ids){ return sprintf($sql,...array_map('intval',$ids)); }
    public function get_results($sql,$type){ return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function get_row($sql,$type){return $this->db->query($sql)->fetch(PDO::FETCH_ASSOC);}
    public function get_col($sql){return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);}
};
$wpdb->db->exec("CREATE TABLE test_learning_materials (id INTEGER, title TEXT, publication_status TEXT, publish_from TEXT, publish_until TEXT, extension TEXT DEFAULT 'pdf', uploaded_by_user_id INTEGER DEFAULT 0);
CREATE TABLE test_learning_material_groups (id INTEGER,material_id INTEGER,group_id TEXT);
INSERT INTO test_learning_materials (id,title,publication_status,publish_from,publish_until) VALUES
(1,'Public PDF','published',NULL,NULL),(2,'Group PDF','published',NULL,NULL),(3,'Scheduled','published','2099-01-01',NULL),
(4,'Expired','published',NULL,'2001-01-01'),(5,'Second','published',NULL,NULL);
INSERT INTO test_learning_material_groups VALUES (1,2,'group:9')");
$provider=new \LearningMaterials\Addon\ChatContextProvider();
$detail=static fn($actor,$id)=>$provider->context(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1($actor,'addon.learning_materials.show','material',(string)$id));
$catalog=static fn()=>$provider->context(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1(2,'addon.learning_materials.index','catalog','5.2.1.3.4'));
check($catalog()->sections()[0]['content']==="Second\nPublic PDF",'Only currently public material titles, in display order.');
check($detail(2,1)->visibility()==='public' && $detail(2,2)->visibility()==='actor_owned','Preview distinguishes public material and membership-limited evidence.');
check($detail(3,2)===null && $detail(2,3)===null && $detail(2,4)===null,'Nonmembers, future publication and expired material fail closed.');
$wpdb->db->exec("INSERT INTO test_learning_material_groups VALUES (2,1,'group:99')");
check($detail(2,1)===null && $catalog()->sections()[0]['content']==='Second','Changing access after the page was opened removes the material.');
echo "Student material chat: detail access, preview, ordering, scheduling and revocation passed.\n";
