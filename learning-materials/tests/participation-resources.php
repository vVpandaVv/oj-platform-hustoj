<?php
declare(strict_types=1);

function get_current_user_id(): int { return $GLOBALS['materialParticipationActor'] ?? 2; }
require __DIR__.'/chat-materials.php';
require_once dirname(__DIR__).'/src/Addon/Participation_Resources.php';
use LearningMaterials\Addon\Participation_Resources as Resources;

// Native repository/access policy and SQLite are real; account/context/SDK runtime are explicit fixtures.
$wpdb = new class($wpdb->db) {
    public string $prefix='test_', $last_error='';
    public function __construct(public PDO $db) {}
    public function prepare(string $sql, mixed ...$args): string {
        return preg_replace_callback('/%[ds]/', static function(array $m) use (&$args): string {
            $value=array_shift($args);return $m[0]==='%d'?(string)(int)$value:"'".str_replace("'","''",(string)$value)."'";
        },$sql);
    }
    public function get_results(string $sql,mixed $format):array{return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);}
    public function get_row(string $sql,mixed $format):array|false{return $this->db->query($sql)->fetch(PDO::FETCH_ASSOC);}
    public function get_col(string $sql):array{return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);}
};
$wpdb->db->exec("ALTER TABLE test_learning_materials ADD source_url TEXT DEFAULT ''; INSERT INTO test_learning_materials(id,title,publication_status,source_url) VALUES (6,'외부 자료','published','https://outside.test/document');");
$manager=true;$checks=0;
$assert=static function(bool $ok,string $name)use(&$checks):void{if(!$ok)throw new RuntimeException($name);++$checks;echo "RESOURCE OK $name\n";};
$reject=static function(callable $call,int $status)use($assert):void{try{$call();}catch(DomainException $e){$assert($e->getCode()===$status,'Rejected with exact status '.$status);return;}throw new RuntimeException('Expected denied resource');};
$choices=Resources::query(2,['kind'=>'material'],'choices',['query'=>['limit'=>1]]);
$assert(count($choices['items'])===1&&$choices['nextCursor']!=='','Teacher choice uses bounded native cursor');
$item=$choices['items'][0];$ref=array_intersect_key($item,array_flip(['source','kind','id','revision','operations']));
$resolved=Resources::query(2,$ref,'resolve');
$assert($resolved['resource']===$ref,'Choice and resolve preserve the exact full native revision');
$assert(!in_array($item['id'],['1','3','4'],true),'Revoked group, scheduled and expired resources are absent');
$next=Resources::query(2,['kind'=>'material'],'choices',['query'=>['cursor'=>$choices['nextCursor'],'limit'=>100]]);
$assert(!in_array($item['id'],array_column($next['items'],'id'),true),'Cursor never repeats the previous material');
$reject(static fn()=>Resources::query(3,$ref,'resolve'),403);
$reject(static fn()=>Resources::query(2,['kind'=>'material','id'=>'3'],'resolve'),403);
$reject(static fn()=>Resources::query(2,['kind'=>'material','id'=>'4'],'resolve'),403);
$request=['kind'=>'route','key'=>'addon.learning_materials.show','method'=>'GET','parameters'=>['material_id'=>$item['id']]];
$assert(Resources::query(2,$ref,'request',['request'=>$request])['requestAllowed'],'Exact authorized detail route is allowed');
$request['parameters']['material_id']='999';
$assert(!Resources::query(2,$ref,'request',['request'=>$request])['requestAllowed'],'Another material cannot borrow the reference');
$request=['kind'=>'wp','key'=>'admin-post.php','method'=>'GET','query'=>['action'=>'learning_materials_download','material_id'=>$item['id']]];
$assert(Resources::query(2,$ref,'request',['request'=>$request])['operation']==='download','Authenticated native download remains a distinct operation');
$viewOnly=$ref;$viewOnly['operations']=['view'];
$assert(!Resources::query(2,$viewOnly,'request',['request'=>$request])['requestAllowed'],'View-only parent permission never expands into download');
$request['method']='POST';
$assert(!Resources::query(2,$ref,'request',['request'=>$request])['requestAllowed'],'Mutation methods are never resource viewing');
$request['method']='GET';$request['query']['action']='learning_materials_delete';
$assert(!Resources::query(2,$ref,'request',['request'=>$request])['requestAllowed'],'Delete cannot use a resource exception');
$external=Resources::query(2,['kind'=>'material','id'=>'6'],'resolve')['resource'];
$assert($external['operations']===['view'],'External link selection does not grant a protected download');
$wpdb->db->exec('UPDATE test_learning_materials SET title=title||\' 새 판\' WHERE id='.(int)$item['id']);
$reject(static fn()=>Resources::query(2,$ref,'open'),409);
$assert(Resources::collector(2)==='','No participation runtime means ordinary resource viewing has no invented attempt');
echo "Participation material resources: $checks checks passed.\n";
