<?php
declare(strict_types=1);
$root = dirname(__DIR__); $platform = dirname($root) . '/oj-integration-rebuild/oj-platform';
require_once $platform . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
require_once $root . '/src/Core/Autoloader.php'; \OjNetworkLab\Core\Autoloader::register();
define('OJ_NETWORK_LAB_VERSION', '2.2.0-rc.2'); define('OJ_NETWORK_LAB_FILE', $root . '/oj-network-lab.php'); define('ARRAY_A', 'ARRAY_A');
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjNetworkLab\Core\Plugin;
use OjNetworkLab\Addon\RestController;
use OjNetworkLab\Storage\Projects;
use OjNetworkLab\Storage\ProjectValidator;
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function sanitize_text_field(string $v): string { return strip_tags($v); }
function is_user_logged_in(): bool { return $GLOBALS['actor'] > 0; }
function get_current_user_id(): int { return $GLOBALS['actor']; }
function current_user_can(string $cap): bool { return $GLOBALS['allowed'] && $cap === Api\AddonCapabilityKeyV1::wordpress('oj_network_lab_learn') || ($GLOBALS['siteAdmin'] ?? false) && $cap === 'manage' . '_options'; }
function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'test-nonce'; }
function get_option(string $name, mixed $fallback = null): mixed { return $name === 'oj_network_lab_schema' ? ($GLOBALS['schemaOption'] ?? '2') : $fallback; }
function get_user_by(string $field, string $value): object|false { return $field === 'email' && $value === 'erase@example.test' ? (object) ['ID' => 31] : false; }
function do_action(string $name, mixed ...$args): void {}
function rest_ensure_response(mixed $data): object { return new class($data) { public array $headers = []; public function __construct(public mixed $data) {} public function header(string $k, string $v): void { $this->headers[$k] = $v; } }; }
class WP_Error { public function __construct(public string $code, public string $message, public array $data = []) {} }
class WP_REST_Request {
    public function __construct(private array $params = [], private array $body = [], private string $nonce = 'test-nonce', private ?string $raw = null) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_body(): string { return $this->raw ?? json_encode($this->body); }
    public function get_header(string $key): string { return $this->nonce; }
    public function get_json_params(): array { return $this->body; }
}
class TestDb {
    public string $prefix = 'test_'; public int $insert_id = 0; public bool $locked = false; public PDO $pdo;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $this->pdo->exec('CREATE TABLE test_oj_network_lab_projects (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,client_id TEXT,title TEXT,project_json TEXT,project_hash TEXT,participation_parent TEXT NULL,revision INTEGER,updated_at TEXT,UNIQUE(user_id,client_id))'); }
    public function prepare(string $sql, mixed ...$args): string { $i = 0; return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) { $v = $args[$i++]; return $m[0] === '%d' ? (string) (int) $v : $this->pdo->quote((string) $v); }, $sql); }
    public function get_var(string $sql): mixed { if (str_contains($sql, 'GET_LOCK')) { return $this->locked ? '0' : '1'; } if (str_contains($sql, 'RELEASE_LOCK')) { return '1'; } return $this->pdo->query($sql)->fetchColumn(); }
    public function get_results(string $sql, string $format): array { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function get_row(string $sql, string $format): ?array { $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC); return $row === false ? null : $row; }
    public function query(string $sql): int|false { return $this->pdo->exec($sql); }
    public function insert(string $table, array $data, array $formats): int { $stmt = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')'); $stmt->execute(array_values($data)); $this->insert_id = (int) $this->pdo->lastInsertId(); return $stmt->rowCount(); }
    public function delete(string $table, array $where, array $formats): int { return $this->query($this->prepare('DELETE FROM ' . $table . ' WHERE user_id=%d', $where['user_id'])); }
}
$GLOBALS['wpdb'] = new TestDb(); $GLOBALS['actor'] = 7; $GLOBALS['allowed'] = true;
Plugin::$runtime = new class implements Api\AddonRuntimeContextV1 {
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { return new Api\AddonRuntimeSnapshotV1('oj-network-lab', OJ_NETWORK_LAB_VERSION, '>=2.16.0 <3.0.0', '2.17.1', '^1.16', '1.16.0', 'accepted', '', 'test-revision', [], 'test:network'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
};
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) { throw new RuntimeException($label); } $checks++; echo 'OK ' . $label . PHP_EOL; }
function rejects(callable $fn, string $label, ?int $code = null): void { try { $fn(); } catch (Throwable $e) { check($code === null || $e->getCode() === $code, $label); return; } throw new RuntimeException('Expected rejection: ' . $label); }
$project = ['schema' => 1, 'engine' => '2.0.0-rc.5', 'title' => '네트워크 테스트', 'seed' => 42, 'nodes' => [], 'links' => []];
$store = new Projects($GLOBALS['wpdb']); $client = '11111111-1111-4111-8111-111111111111';
check(RestController::authorize(new WP_REST_Request()) === true, 'accepted runtime and declared capability authorize');
$GLOBALS['actor'] = 0; check(RestController::authorize(new WP_REST_Request())->data['status'] === 401, 'guest rejected'); $GLOBALS['actor'] = 7;
check(RestController::authorize(new WP_REST_Request([], [], 'wrong'))->data['status'] === 403, 'nonce rejected');
$GLOBALS['allowed'] = false; check(RestController::authorize(new WP_REST_Request())->data['status'] === 403, 'capability checked');
$GLOBALS['siteAdmin'] = true; check(RestController::authorize(new WP_REST_Request())->data['status'] === 403, 'site administrator capability alone is not an addon permission'); $GLOBALS['siteAdmin'] = false; $GLOBALS['allowed'] = true;
check(RestController::authorize(new WP_REST_Request([], [], 'test-nonce', str_repeat('x', 262145)))->data['status'] === 413, 'oversized request rejected before store');
$saved = $store->save(7, 0, ['clientId' => $client, 'project' => $project]); check($saved['revision'] === 1 && $saved['id'] > 0, 'create persists project');
check($store->save(7, 0, ['clientId' => $client, 'project' => $project])['id'] === $saved['id'] && count($store->list(7)) === 1, 'create retry is idempotent');
rejects(fn () => $store->read(8, $saved['id']), 'other user cannot read');
rejects(fn () => $store->save(8, $saved['id'], ['revision' => 1, 'project' => $project]), 'other user cannot update');
rejects(fn () => $store->delete(8, $saved['id'], 1), 'other user cannot delete');
$changed = $project; $changed['title'] = '수정';
rejects(fn () => $store->save(7, $saved['id'], ['revision' => 0, 'project' => $changed]), 'stale revision cannot overwrite', 409);
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_network_lab_projects SET updated_at='2020-01-01 00:00:00'");
$updated = $store->save(7, $saved['id'], ['revision' => 1, 'project' => $changed]); check($updated['revision'] === 2 && $updated['project']['title'] === '수정', 'compare and swap increments revision');
check($store->save(7, $saved['id'], ['revision' => 1, 'project' => $changed])['revision'] === 2, 'lost update response can be retried');
rejects(fn () => $store->delete(7, $saved['id'], 1), 'stale delete rejected', 409);
$GLOBALS['wpdb']->locked = true; rejects(fn () => $store->save(7, 0, ['clientId' => $client, 'project' => $project]), 'concurrent save is bounded', 429); $GLOBALS['wpdb']->locked = false;
rejects(fn () => ProjectValidator::validate([...$project, 'nodes' => array_fill(0, 21, [])]), 'node count enforced');
rejects(fn () => ProjectValidator::validate([...$project, 'engine' => 'old']), 'engine compatibility enforced');
rejects(fn () => ProjectValidator::validate([...$project, '__proto__' => []]), 'prototype keys rejected');
for ($i = 2; $i <= 20; $i++) { $store->save(7, 0, ['clientId' => sprintf('%08d-1111-4111-8111-111111111111', $i), 'project' => $project]); }
rejects(fn () => $store->save(7, 0, ['clientId' => '99999999-1111-4111-8111-111111111111', 'project' => $project]), 'owner quota enforced', 429);
check(count($store->list(7)) === 20 && count($store->list(8)) === 0, 'lists remain owner scoped');
$response = RestController::dispatch('read', new WP_REST_Request(['id' => $saved['id']])); check($response->headers['Cache-Control'] === 'private, no-store', 'private response not cacheable');
$GLOBALS['actor'] = 8; check(RestController::dispatch('read', new WP_REST_Request(['id' => $saved['id']]))->data['status'] === 404, 'REST cannot expose another user project'); $GLOBALS['actor'] = 7;
$store->erase(7); check($store->list(7) === [], 'privacy erase removes own records');
$device = array_fill_keys(['vlans', 'acls', 'bindings', 'inside', 'outside', 'staticNat', 'addresses', 'services', 'policies', 'phase1', 'phase2'], []);
$device['saveMode'] = 'automatic'; $device['nat'] = null;
$managedNode = ['id' => 'n1', 'type' => 'router', 'profile' => 'ios', 'name' => 'RUNNING', 'interfaces' => [], 'routes' => [], 'rules' => [], 'device' => $device,
    'startup' => ['name' => 'STARTUP', 'interfaces' => [], 'routes' => [], 'device' => $device]];
$managed = [...$project, 'schema' => 2, 'nodes' => [$managedNode]];
$storedDevice = $store->save(8, 0, ['clientId' => $client, 'project' => $managed]);
$readDevice = Projects::response($store->read(8, $storedDevice['id']));
check($readDevice['project']['schema'] === 2 && $readDevice['project']['nodes'][0]['name'] === 'RUNNING' && $readDevice['project']['nodes'][0]['startup']['name'] === 'STARTUP', 'schema 2 stores running and startup configurations independently');
$badProfile = $managed; $badProfile['nodes'][0]['type'] = 'pc'; rejects(fn () => ProjectValidator::validate($badProfile), 'server rejects profile and device type mismatch');
$nestedStartup = $managed; $nestedStartup['nodes'][0]['startup']['startup'] = []; rejects(fn () => ProjectValidator::validate($nestedStartup), 'server rejects nested startup configuration');
$excessPeers = $managed; $excessPeers['nodes'][0]['device']['phase1'] = array_fill(0, 5, []); rejects(fn () => ProjectValidator::validate($excessPeers), 'server enforces managed tunnel limit');
$windowsNode = ['id' => 'n1', 'name' => 'WIN-PC', 'type' => 'pc', 'profile' => 'windows', 'forwarding' => false, 'tables' => [], 'chains' => [], 'rules' => [], 'routes' => [],
    'interfaces' => [['name' => 'eth0', 'kind' => 'ethernet', 'address' => '192.168.10.10/24']],
    'windows' => ['adapters' => [['name' => 'eth0', 'dhcp' => false, 'category' => 'Public', 'metric' => 25, 'dns' => '192.168.10.1', 'dnsAutomatic' => false, 'leaseDns' => '']],
        'profiles' => array_map(static fn (string $name): array => ['name' => $name, 'enabled' => true, 'inbound' => 'Block', 'outbound' => 'Allow'], ['Domain', 'Private', 'Public']),
        'rules' => [['name' => 'Web', 'displayName' => 'HTTP', 'enabled' => true, 'direction' => 'Inbound', 'action' => 'Allow', 'profiles' => ['Public'], 'protocol' => 'TCP', 'localAddress' => ['Any'], 'remoteAddress' => ['192.168.10.0/24'], 'localPort' => ['80-90'], 'remotePort' => ['Any'], 'icmpType' => ['Any'], 'interfaces' => ['eth0']]]]];
$windowsProject = [...$project, 'schema' => 2, 'nodes' => [$windowsNode]];
$storedWindows = $store->save(8, 0, ['clientId' => '22222222-2222-4222-8222-222222222222', 'project' => $windowsProject]);
check(Projects::response($store->read(8, $storedWindows['id']))['project']['nodes'][0]['windows'] === $windowsNode['windows'], 'Windows host and firewall configuration persist without device startup data');
$badWindows = $windowsProject; $badWindows['nodes'][0]['type'] = 'router'; rejects(fn () => ProjectValidator::validate($badWindows), 'server restricts Windows to PC and server');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['profiles'][0]['enabled'] = 'false'; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects non-Boolean Windows profile state');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'][0]['localPort'] = ['90-80']; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects invalid Windows firewall port ranges');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'] = array_fill(0, 65, $windowsNode['windows']['rules'][0]); rejects(fn () => ProjectValidator::validate($badWindows), 'server enforces Windows firewall rule limit');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'][0]['remoteAddress'] = ['Any', '192.168.10.1']; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects mixed Any address conditions');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'][0]['interfaces'] = ['eth9']; rejects(fn () => ProjectValidator::validate($badWindows), 'server checks Windows interface references');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['adapters'][0]['dns'] = 'not-an-ip'; rejects(fn () => ProjectValidator::validate($badWindows), 'server validates Windows adapter DNS addresses');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'][0]['protocol'] = 'ICMPv4'; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects TCP port conditions on ICMP rules');
$badWindows = $windowsProject; $badWindows['nodes'][0]['windows']['rules'][] = [...$windowsNode['windows']['rules'][0], 'name' => 'web']; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects case-insensitive Windows rule name duplicates');
$badWindows = $windowsProject; $badWindows['nodes'][0]['startup'] = []; rejects(fn () => ProjectValidator::validate($badWindows), 'server rejects even empty startup data on Windows hosts');
$sixNode = ['id'=>'n1','name'=>'IPv6','type'=>'pc','profile'=>'linux','rules'=>[],'routes'=>[], 'forwarding6'=>false,
    'interfaces'=>[['name'=>'eth0','kind'=>'ethernet','ipv6'=>['2001:db8::10/64'],'mtu'=>1500]],
    'routes6'=>[['dest'=>'::/0','via'=>'2001:db8::1','dev'=>'eth0','metric'=>1024]]];
$sixProject = [...$project,'nodes'=>[$sixNode]];
$savedSix = $store->save(8,0,['clientId'=>'33333333-3333-4333-8333-333333333333','project'=>$sixProject]);
check(Projects::response($store->read(8,$savedSix['id']))['project']['nodes'][0] === $sixNode,'IPv6 addresses, MTU and routes round-trip through storage');
$bad = $sixProject; $bad['nodes'][0]['interfaces'][0]['ipv6']=['1::2::3/64']; rejects(fn()=>ProjectValidator::validate($bad),'server rejects invalid IPv6');
$bad = $sixProject; $bad['nodes'][0]['interfaces'][0]['mtu']=1279; rejects(fn()=>ProjectValidator::validate($bad),'server enforces minimum IPv6 MTU');
$dynamic = $managed; $dynamic['nodes'][0]['ospf']=['process'=>1,'routerId'=>'1.1.1.1','networks'=>[['prefix'=>'10.0.12.0/30','area'=>0]],'ports'=>[]];
$dynamic['nodes'][0]['bgp']=['asn'=>65001,'routerId'=>'1.1.1.1','networks'=>['192.0.2.0/24'],'neighbors'=>[['ip'=>'10.0.12.2','asn'=>65002,'weight'=>200,'shutdown'=>false]]];
$dynamic['nodes'][0]['startup']['bgp']=$dynamic['nodes'][0]['bgp'];
$savedDynamic=$store->save(8,0,['clientId'=>'44444444-4444-4444-8444-444444444444','project'=>$dynamic]);
check(Projects::response($store->read(8,$savedDynamic['id']))['project']['nodes'][0] === $dynamic['nodes'][0],'OSPF/BGP and startup policy persist exactly');
$bad=$dynamic; $bad['nodes'][0]['bgp']['neighbors'][0]['weight']=65536; rejects(fn()=>ProjectValidator::validate($bad),'server rejects BGP weight overflow');
$bad=$dynamic; $bad['nodes'][0]['startup']['bgp']['neighbors'][0]['shutdown']='false'; rejects(fn()=>ProjectValidator::validate($bad),'server validates startup dynamic routing');
$bad=$dynamic; $bad['nodes'][0]['bgp']['neighbors'][]=$bad['nodes'][0]['bgp']['neighbors'][0]; rejects(fn()=>ProjectValidator::validate($bad),'server rejects duplicate BGP peers');
$store->erase(8);
$hardware = $managed; $hardware['nodes'][0]['type'] = 'switch'; $hardware['nodes'][0]['forwarding'] = false;
$physical = array_map(static fn($i) => ['name' => 'eth' . $i, 'kind' => 'ethernet', 'switchport' => true], range(0, 51));
$inventory = array_map(static fn($i) => ['name' => 'eth' . $i, 'speed' => $i < 48 ? 1000 : 10000, 'media' => $i < 48 ? 'copper' : 'fiber'], range(0, 51));
$hardware['nodes'][0]['interfaces'] = $physical; $hardware['nodes'][0]['startup']['interfaces'] = $physical;
$hardware['nodes'][0]['hardware'] = ['role' => 'l2', 'ports' => $inventory];
check(ProjectValidator::validate($hardware) === $hardware, 'server accepts 48 access and four optical uplink ports');
$storedHardware = $store->save(9, 0, ['clientId' => '55555555-5555-4555-8555-555555555555', 'project' => $hardware]);
check(Projects::response($store->read(9, $storedHardware['id']))['project'] === $hardware, 'physical inventory and 52-port startup persist exactly');
$badHardware = $hardware; $badHardware['nodes'][0]['hardware']['ports'][0]['speed'] = '1000'; rejects(fn() => ProjectValidator::validate($badHardware), 'server rejects non-integer physical speed');
$badHardware = $hardware; $badHardware['nodes'][0]['hardware']['ports'][0]['media'] = 'radio'; rejects(fn() => ProjectValidator::validate($badHardware), 'server rejects unsupported physical medium');
$badHardware = $hardware; $badHardware['nodes'][0]['hardware']['ports'][0]['name'] = 'eth51'; rejects(fn() => ProjectValidator::validate($badHardware), 'server rejects duplicate inventory ports');
$badHardware = $hardware; $badHardware['nodes'][0]['forwarding'] = true; rejects(fn() => ProjectValidator::validate($badHardware), 'server enforces L2 routing restriction');
$badHardware = $hardware; $badHardware['nodes'][0]['interfaces'][0]['switchport'] = false; rejects(fn() => ProjectValidator::validate($badHardware), 'server enforces L2 routed-port restriction');
$badHardware = $hardware; $badHardware['nodes'][0]['startup']['forwarding'] = true; rejects(fn() => ProjectValidator::validate($badHardware), 'server checks L2 startup routing');
$badHardware = $hardware; array_pop($badHardware['nodes'][0]['startup']['interfaces']); rejects(fn() => ProjectValidator::validate($badHardware), 'server rejects startup physical inventory changes');
$badHardware = $hardware; $badHardware['nodes'][0]['hardware']['ports'][51]['speed'] = 2500; rejects(fn() => ProjectValidator::validate($badHardware), 'server checks fixed optical speed set');
$badHardware = $hardware; $badHardware['nodes'][0]['hardware'] = null; rejects(fn() => ProjectValidator::validate($badHardware), 'server rejects null physical inventory');
$capacity=$hardware; $capacity['nodes'][0]['hardware']['capacity']=['enabled'=>true,'mbps'=>1000,'pps'=>100000,'bufferBytes'=>262144,'mac'=>1024,'neighbors'=>1024,'routes'=>256,'policies'=>256,'sessions'=>256,'newSessions'=>1000,'nat'=>128];
check(ProjectValidator::validate($capacity)===$capacity,'server accepts complete device capacity specification');
$storedCapacity=$store->save(10,0,['clientId'=>'66666666-6666-4666-8666-666666666666','project'=>$capacity]);
check(Projects::response($store->read(10,$storedCapacity['id']))['project']===$capacity,'device capacity persists separately from startup configuration');
foreach(['enabled'=>'false','mbps'=>0,'pps'=>1000001,'bufferBytes'=>-1,'mac'=>4097,'neighbors'=>null,'routes'=>1.5,'sessions'=>0,'newSessions'=>10001,'nat'=>'128'] as $field=>$invalid){$bad=$capacity;$bad['nodes'][0]['hardware']['capacity'][$field]=$invalid;rejects(fn()=>ProjectValidator::validate($bad),'server rejects invalid capacity '.$field);}
$bad=$capacity;unset($bad['nodes'][0]['hardware']['capacity']['pps']);rejects(fn()=>ProjectValidator::validate($bad),'server rejects incomplete capacity specification');
$bad=$capacity;$bad['nodes'][0]['hardware']['capacity']=null;rejects(fn()=>ProjectValidator::validate($bad),'server rejects null capacity specification');
$policyLimited=$capacity;$policyLimited['nodes'][0]['hardware']['capacity']['policies']=1;$policyLimited['nodes'][0]['device']['policies']=[[],[]];rejects(fn()=>ProjectValidator::validate($policyLimited),'server rejects policy installation overflow');
$policyLimited=$capacity;$policyLimited['nodes'][0]['hardware']['capacity']['policies']=1;$policyLimited['nodes'][0]['startup']['device']['acls']=[['entries'=>[[],[]]]];rejects(fn()=>ProjectValidator::validate($policyLimited),'server checks startup policy installation capacity');
$operating=$managed;$operating['nodes'][0]['operations']=json_decode(file_get_contents(__DIR__.'/fixtures/operations.json'),true,512,JSON_THROW_ON_ERROR);
check(ProjectValidator::validate($operating)===$operating,'server accepts complete operational specification');
$storedOperating=$store->save(11,0,['clientId'=>'77777777-7777-4777-8777-777777777777','project'=>$operating]);
check(Projects::response($store->read(11,$storedOperating['id']))['project']===$operating,'operational specifications persist exactly');
foreach ([['management','maxSessions',17],['management','ssh','true'],['management','idleSeconds',0],['switching','priority',1],['qos','enabled',1],['security','maxMac',257],['addressing','leaseSeconds',1],['ha','group',256],['monitoring','syslog','bad'],['power','poeBudget',2001],['transport','windowBytes',255],['wireless','mode','unsupported']] as [$group,$key,$invalid]) {$bad=$operating;$bad['nodes'][0]['operations'][$group][$key]=$invalid;rejects(fn()=>ProjectValidator::validate($bad),'server rejects invalid operational '.$group.'.'.$key);}
$bad=$operating;$bad['nodes'][0]['operations']['management']['interfaces']=['missing'];rejects(fn()=>ProjectValidator::validate($bad),'server rejects operational port reference');
$bad=$operating;$bad['nodes'][0]['startup']['operations']=$bad['nodes'][0]['operations'];$bad['nodes'][0]['startup']['operations']['management']['users']=[['name'=>'admin','secret'=>'demo','role'=>'root']];rejects(fn()=>ProjectValidator::validate($bad),'server validates operational startup roles');
$operating['lab']=['faults'=>[['id'=>'fail1','atMs'=>10000,'kind'=>'power','target'=>$operating['nodes'][0]['id'],'on'=>false]],'tasks'=>[['id'=>'task1','title'=>'장비 전원 확인','hints'=>['전원을 확인하세요.'],'conditions'=>[['kind'=>'power','node'=>$operating['nodes'][0]['id'],'target'=>'','expected'=>true]]]]];
check(ProjectValidator::validate($operating)===$operating,'server accepts bounded faults and authored exercises');
$bad=$operating;$bad['lab']['faults'][0]['atMs']=3600001;rejects(fn()=>ProjectValidator::validate($bad),'server rejects fault time overflow');
$bad=$operating;$bad['lab']['tasks'][0]['conditions'][0]['expected']='true';rejects(fn()=>ProjectValidator::validate($bad),'server rejects untyped exercise expectation');
$bad=$operating;$bad['lab']['faults'][0]['target']='missing';rejects(fn()=>ProjectValidator::validate($bad),'server rejects foreign fault target');
$large=$operating;$large['nodes'][0]['operations']['files']=[['path'=>'/backup/large.json','content'=>str_repeat('a',20000)]];check(ProjectValidator::validate($large)===$large,'bounded virtual backup may exceed ordinary field length');
$bad=$large;$bad['nodes'][0]['operations']['files'][0]['content']=str_repeat('a',24001);rejects(fn()=>ProjectValidator::validate($bad),'server rejects oversized virtual backup');
foreach (json_decode(file_get_contents(__DIR__.'/fixtures/operations-projects.json'),true,512,JSON_THROW_ON_ERROR) as $example) { check(ProjectValidator::validate($example)===$example,'server accepts operational example '.$example['title']); }
foreach (json_decode(file_get_contents(__DIR__.'/fixtures/operations-courses.json'),true,512,JSON_THROW_ON_ERROR) as $example) { check(ProjectValidator::validate($example)===$example,'server accepts guided course '.$example['title']); }
$builder = new \CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder();
$gateway = new class($builder) implements Api\AddonRegistrationGatewayV1 {
    public function __construct(private object $builder) {}
    public function apiVersion(): string { return '1.16.0'; }
    public function register(string $id, callable $build): void { if ($id !== 'oj-network-lab') throw new RuntimeException(); $build($this->builder); }
};
\OjNetworkLab\Addon\Registration::build($gateway); check(is_object($builder->close()), 'manifest satisfies real platform builder and public DTOs');
// D-013: site policy changes are recorded through the Addon API 1.14 school gateway; older platforms skip it.
check(Plugin::schools() === null, 'older platform runtime has no school gateway');
Plugin::recordSiteChanges(['retention_days' => 0], ['retention_days' => 30], ['retention_days' => '보관 일수']);
require_once __DIR__ . '/fixtures/school-gateway.php';
$schools = new FakeSchoolGateway(); $previousRuntime = Plugin::$runtime;
Plugin::$runtime = new class($previousRuntime, $schools) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonRuntimeContextV1 $inner, private Api\AddonSchoolGatewayV1 $gateway) {}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { return $this->inner->snapshot(); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
};
Plugin::recordSiteChanges(['retention_days' => 0, 'delete_on_uninstall' => false], ['retention_days' => 30, 'delete_on_uninstall' => false], ['retention_days' => '네트워크 실습 서버 프로젝트 보관 일수', 'delete_on_uninstall' => '네트워크 실습 삭제 시 데이터 삭제']);
check(count($schools->siteChanges) === 1 && $schools->siteChanges[0]['key'] === 'retention_days' && $schools->siteChanges[0]['after'] === 30 && $schools->siteChanges[0]['actor'] === 7, 'changed site policy is recorded once, unchanged values are not');
check(\OjNetworkLab\Support\Settings::policy() === ['retention_days' => 0, 'delete_on_uninstall' => false], 'site policy snapshot reads the stored options');
Plugin::$runtime = $previousRuntime;
// Regression: the installer records schema '2'; privacy erase and site health must use the same value.
$eraseRow = ['user_id' => 31, 'client_id' => '31313131-3131-4131-8131-313131313131', 'title' => 'erase', 'project_json' => '{}', 'project_hash' => str_repeat('0', 64), 'revision' => 1, 'updated_at' => '2026-12-07 00:00:00'];
$GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'oj_network_lab_projects', $eraseRow, []);
check(\OjNetworkLab\Storage\Installer::ready() && \OjNetworkLab\Support\Settings::health()['status'] === 'good', 'site health accepts the schema value the installer records');
$erased = \OjNetworkLab\Support\Privacy::erase('erase@example.test');
check($erased['items_removed'] === true && $store->list(31) === [], 'privacy eraser deletes server projects and reports the removal');
check(\OjNetworkLab\Support\Privacy::erase('erase@example.test')['items_removed'] === false && \OjNetworkLab\Support\Privacy::erase('nobody@example.test')['items_removed'] === false, 'privacy eraser reports nothing removed when no rows exist');
$GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'oj_network_lab_projects', $eraseRow, []); $GLOBALS['schemaOption'] = '';
check(\OjNetworkLab\Support\Settings::health()['status'] === 'critical' && \OjNetworkLab\Support\Privacy::deleteUser(31) === 0 && count($store->list(31)) === 1, 'uninstalled storage is reported and left untouched');
unset($GLOBALS['schemaOption']); check(\OjNetworkLab\Support\Privacy::deleteUser(31) === 1 && $store->list(31) === [], 'account deletion hook removes the user projects');
echo $checks . " backend and platform contract checks passed.\n";
