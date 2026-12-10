<?php
declare(strict_types=1);
define('ARRAY_A','ARRAY_A');define('HOUR_IN_SECONDS',3600);define('DAY_IN_SECONDS',86400);define('TEACHING_TOOLS_PATH',dirname(__DIR__).'/');
require TEACHING_TOOLS_PATH.'src/Core/Autoloader.php';TeachingTools\Core\Autoloader::register();
$core=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';require $core.'/src/Kernel/Autoloader.php';CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use TeachingTools\Sessions\{Assessment_Designs,Participation,Tool_Session_Repository};
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Rest\Controllers\Sessions_Controller as Controller;
class WP_Error{public function __construct(public string $code,public string $message,public array $data=[]) {}}
class WP_REST_Request extends ArrayObject{public function __construct(array $parameters=[],private array $body=[]){parent::__construct($parameters);}public function get_json_params():array{return $this->body;}public function get_param($key):mixed{return $this[$key]??null;}public function get_header($key):?string{return null;}}
function get_current_user_id():int{return $GLOBALS['participationActor']??1;}function is_user_logged_in():bool{return true;}
function current_user_can(string $cap):bool{return in_array(get_current_user_id(),$GLOBALS['participationHostActors']??[1],true)||$cap===Api\AddonCapabilityKeyV1::wordpress('teaching_tools_join');}
function __(string $s,...$args):string{return $s;}function sanitize_text_field(string $s):string{return trim(strip_tags($s));}function sanitize_key(string $s):string{return preg_replace('/[^a-z0-9_-]/','',strtolower($s));}
function wp_json_encode($value):string{return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}function current_time(string $format,bool $gmt=false):string{return gmdate('Y-m-d H:i:s');}
function get_option(string $key,$default=false):mixed{if(str_starts_with($key,'teaching_tools_assessment_lifecycle_')&&isset($GLOBALS['wpdb'])){$row=$GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT option_value FROM wp_options WHERE option_name=%s',$key));return $row===null||$row===false?$default:$row;}return $default;}function rest_ensure_response($v):mixed{return $v;}function is_wp_error($v):bool{return $v instanceof WP_Error;}
function wp_get_current_user():object{return (object)['display_name'=>'학생 '.get_current_user_id()];}function get_user_meta(...$a):string{return '관리용 이름';}
function get_transient($k):mixed{return $GLOBALS['transients'][$k]??false;}function set_transient($k,$v,$ttl):bool{$GLOBALS['transients'][$k]=$v;return true;}function delete_transient($k):bool{unset($GLOBALS['transients'][$k]);return true;}
function do_action(...$args):void{}
$wpdb=new class{
    public string $prefix='wp_',$options='wp_options',$last_error='';public int $insert_id=0;public PDO $pdo;
    public function __construct(){
        $this->pdo=new PDO('sqlite::memory:');$this->pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE wp_options(option_id INTEGER PRIMARY KEY AUTOINCREMENT,option_name TEXT UNIQUE,option_value TEXT,autoload TEXT);
          CREATE TABLE wp_teaching_tools_sessions(id INTEGER PRIMARY KEY AUTOINCREMENT,join_code TEXT UNIQUE,tool_type TEXT,mode TEXT,owner_user_id INTEGER,context_type TEXT,context_id TEXT,state TEXT,share_design_ref TEXT,share_definition TEXT,status TEXT,created_at TEXT,updated_at TEXT,expires_at TEXT);
          CREATE TABLE wp_teaching_tools_session_hosts(session_id INTEGER,user_id INTEGER,role TEXT,created_at TEXT,PRIMARY KEY(session_id,user_id));
          CREATE TABLE wp_teaching_tools_session_participants(id INTEGER PRIMARY KEY AUTOINCREMENT,session_id INTEGER,user_id INTEGER,joined_at TEXT,accepted_at TEXT,data TEXT,participation_reservation TEXT,UNIQUE(session_id,user_id));');
    }
    public function prepare(string $sql,mixed ...$args):string{if(count($args)===1&&is_array($args[0]))$args=$args[0];return preg_replace_callback('/%[sdf]/',function($m)use(&$args){$v=array_shift($args);return $m[0]==='%s'?$this->pdo->quote((string)$v):(string)(int)$v;},$sql);}
    private function run(string $sql):PDOStatement|false{$this->last_error='';try{return $this->pdo->query($sql==='START TRANSACTION'?'BEGIN':preg_replace('/ FOR UPDATE$/D','',$sql));}catch(Throwable $e){$this->last_error=$e->getMessage();return false;}}
    public function query(string $s):int|false{$q=$this->run($s);return $q?$q->rowCount():false;}
    public function get_var(string $s):mixed{$q=$this->run($s);return $q?$q->fetchColumn():null;}
    public function get_row(string $s,$format=ARRAY_A):?array{$q=$this->run($s);return $q?($q->fetch(PDO::FETCH_ASSOC)?:null):null;}
    public function get_results(string $s,$format='OBJECT'):?array{$q=$this->run($s);if(!$q)return null;$rows=$q->fetchAll(PDO::FETCH_ASSOC);return $format===ARRAY_A?$rows:array_map(static fn($row)=>(object)$row,$rows);}
    public function insert(string $table,array $data,array $formats=[]):int|false{$this->last_error='';try{$q=$this->pdo->prepare('INSERT INTO '.$table.'('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')');$q->execute(array_values($data));$this->insert_id=(int)$this->pdo->lastInsertId();return $q->rowCount();}catch(Throwable $e){$this->last_error=$e->getMessage();return false;}}
    public function update(string $table,array $data,array $where,array $f=[],array $wf=[]):int|false{$sql='UPDATE '.$table.' SET '.implode(',',array_map(fn($k)=>$k.'='.$this->pdo->quote((string)$data[$k]),array_keys($data))).' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'='.$this->pdo->quote((string)$where[$k]),array_keys($where)));return $this->query($sql);}
};
$contexts=new class implements Api\AddonAssignmentRosterGatewayV1{
    public bool $member=true;
    public function authorize(Api\AddonContextAccessRequestV1 $r):Api\AddonContextAccessDecisionV1{$ok=$r->contextId()==='group:1'&&($r->actorUserId()===1||($r->actorUserId()===2&&$this->member));return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:1','담당 그룹','active','v1','member'):null,'teaching-participation');}
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{throw new LogicException('unused');}
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{return new Api\AddonContextPageV1(true,[],'',null);}
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1{return new Api\AddonAssignmentLearnerPageV1(true,[new Api\AddonAssignmentLearnerV1(2,'m2','학생 둘')],'','r1',null);}
};
$sources=new SourceRegistry();$sources->register('teaching-tools',[Participation::class,'authorize']);$service=new ParticipationService(new MemoryParticipationRepository(),$sources);
$gateway=new AddonParticipationGateway('teaching-tools',$service,['script'=>'/participation.js','style'=>'/participation.css','api'=>'/participation','nonce'=>'fixture']);
$runtime=new class($contexts,$gateway) implements Api\AddonParticipationRuntimeContextV1{
    public function __construct(private Api\AddonContextGatewayV1 $contexts,private Api\AddonParticipationGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->contexts;}public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('teaching-tools','test','^2.18.0','2.18.0','^1.17','1.17.0','accepted','','v1',[],'participation-test');}
};Runtime_Bridge::connect($runtime);$checks=0;
$check=static function(bool $ok,string $why)use(&$checks,$wpdb):void{if(!$ok)throw new RuntimeException($why.' '.$wpdb->last_error);++$checks;echo "PARTICIPATION OK $why\n";};
$settings=['title'=>'저장된 평가','mode'=>'live','question'=>'현재 그룹의 응답','responseType'=>'choice','moderationRequired'=>false,'blockedWords'=>[],'options'=>['가','나'],'correctIndex'=>0];
$saved=Assessment_Designs::save(new WP_REST_Request(['tool'=>'quiz'],$settings));$ref=$saved['ref'];
$policy=$gateway->policy(1,Participation::designScope('quiz',$ref));$policy['policy']['monitoring']=false;$gateway->savePolicy(1,Participation::designScope('quiz',$ref),$policy['policy'],0,'teacher-policy-01');
$input=['toolType'=>'quiz','mode'=>'live','state'=>$settings+['acceptingResponses'=>true],'designRef'=>$ref,'participationAssessment'=>true,'context'=>['type'=>'group','id'=>'group:1','revision'=>'v1','label'=>'담당 그룹']];
$created=Controller::create_session(new WP_REST_Request([],$input));$check(is_array($created)&&isset($created['participationScope']),'Actual native creation pins saved assessment policy');$code=$created['joinCode'];$id=$created['sessionId'];
$GLOBALS['participationActor']=2;
$info=Controller::participation_info(new WP_REST_Request(['code'=>$code]));$check($info['managed']&&$info['needsPrepare'],'Preflight metadata does not accept invitation or start the session');
$check(!Tool_Session_Repository::is_participant($id,2),'Viewing policy cannot create native accepted participation');
$joined=Controller::join_session(new WP_REST_Request(['code'=>$code],['confirmJoin'=>true]));$check(is_array($joined)&&$joined['assessmentParticipation']['managed'],'Actual confirmed join binds after native invitation acceptance');
$lease=$joined['assessmentParticipation']['participation'];$check($lease['context']['attempt']===$id&&$lease['policy']['monitoring']===false,'Native session ID and independent monitoring OFF are preserved');
$again=Controller::join_session(new WP_REST_Request(['code'=>$code],['confirmJoin'=>true]));$check($again['assessmentParticipation']['participation']['id']===$lease['id'],'Repeated accepted join resumes the same participation');
$contexts->member=false;$denied=Controller::get_session(new WP_REST_Request(['code'=>$code]));$check($denied instanceof WP_Error&&$denied->data['status']===403,'Current group revocation is rechecked after native acceptance');$contexts->member=true;
$GLOBALS['participationActor']=1;$before=Tool_Session_Repository::find($id);$ended=Controller::end_session(new WP_REST_Request(['code'=>$code]));$check($ended['ended']===true,'Only original native end operation closes the live session');
$GLOBALS['participationActor']=2;$bound=Participation::bind(Tool_Session_Repository::find($id));$check($bound['participation']['status']==='ended'&&$gateway->state(2)['managed']===false,'Source confirms native session end before common controls end');
$GLOBALS['participationActor']=1;$plain=$input;unset($plain['participationAssessment']);$plain['toolType']='timer';$plain['state']=['remainingSeconds'=>60];unset($plain['designRef']);
$normal=Controller::create_session(new WP_REST_Request([],$plain));$check(is_array($normal)&&!isset($normal['participationScope']),'Ordinary timer/classroom activity never becomes an assessment');
$bad=$input;$bad['toolType']='timer';$rejected=Controller::create_session(new WP_REST_Request([],$bad));$check($rejected instanceof WP_Error&&$rejected->data['status']===400,'Client cannot force ordinary tool into assessment mode');
$check(json_decode($before['share_definition'],true)['question']===$settings['question']&&json_decode($before['share_definition'],true)['correctIndex']===0,'Original question, answer projection and grading settings are unchanged');
echo "Teaching participation: $checks actual SQL/native/common-service checks passed.\n";
