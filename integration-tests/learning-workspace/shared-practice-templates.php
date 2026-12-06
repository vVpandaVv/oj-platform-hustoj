<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive;
use CodingPanda\OjPlatform\Shared\AssessmentDependencies;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1};

$root=dirname(__DIR__,2);
$base=$root.'/oj-integration-rebuild/oj-platform';
require $base.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
$addons=['network'=>'OjNetworkLab','os'=>'OjOsLab','logic'=>'OjLogicLab','concept'=>'OjConceptLab'];
foreach($addons as $key=>$ns){
    $slug='oj-'.$key.'-lab';$dir=$root.'/'.$slug;
    require $dir.'/src/Core/Autoloader.php'; ($ns.'\Core\Autoloader')::register();
    $constant=strtoupper(str_replace('-','_',$slug));define($constant.'_FILE',$dir.'/'.$slug.'.php');define($constant.'_PATH',$dir.'/');
}
define('ARRAY_A','ARRAY_A');define('EDU_GAMES_PATH',$root.'/edu-games/');define('EDU_GAMES_URL','https://class.example/plugins/edu-games/');define('EDU_GAMES_FILE',EDU_GAMES_PATH.'edu-games.php');
require EDU_GAMES_PATH.'src/Core/Autoloader.php';EduGames\Core\Autoloader::register();
function plugins_url(string $path,string $file):string{return EDU_GAMES_URL.$path;}
function __(string $text,string $domain=''):string{return $GLOBALS['translations'][$text]??$text;}
function esc_html(string $text):string{return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function edu_games_registry():EduGames\Games\Game_Module_Registry {static $registry;return $registry??=new EduGames\Games\Game_Module_Registry();}
function is_user_logged_in():bool{return true;}
function get_current_user_id():int{return $GLOBALS['actor'];}
function user_can(int $actor,string $cap):bool{return in_array($actor,[10,11],true)
    || ($actor===30 && $cap===\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(EduGames\Support\Capabilities::ADMIN))
    || ($actor===20 && $cap===\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('edu_games_play'));}
function current_user_can(string $cap):bool{return user_can(get_current_user_id(),$cap);}
function wp_json_encode(mixed $v,int $flags=0):string{return json_encode($v,$flags|JSON_THROW_ON_ERROR);}
function sanitize_key(string $key):string{return preg_replace('/[^a-z0-9_-]/','',strtolower($key));}
function get_option(string $key,mixed $default=false):mixed{return $GLOBALS['gameOptions'][$key]??$default;}
function get_post(int $id):?object{return $GLOBALS['posts'][$id]??null;}
function get_posts(array $options):array{return array_filter($GLOBALS['posts']??[],static fn($p)=>(int)$p->post_author===$options['author']);}
function wp_insert_post(array $data,bool $returnErrors):int{$id=count($GLOBALS['posts']??[])+1;$GLOBALS['posts'][$id]=(object)(['ID'=>$id]+$data);return $id;}
function is_wp_error(mixed $n):bool{return false;}
function home_url(string $p):string{return 'https://class.example'.$p;}
function wp_create_nonce(string $v):string{return hash('sha256',get_current_user_id().':fixture:'.$v);}
function wp_verify_nonce(string $n,string $v):bool{return wp_create_nonce($v)===$n;}
function apply_filters(string $k,array $providers):array{return $GLOBALS['providers'];}
function do_action(string $name,mixed ...$args):void{}
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function rejected(callable $fn,string $m):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException($m);}
function checkPageError(AddonPageHandlerV1 $handler,array $query,int $status,string $body):void{
    $req=new AddonPageRequestV1('addon.test.page',get_current_user_id(),[],$query,'ko_KR','test:page');
    $response=$handler->handle($req);
    check($response->kind()==='html' && $response->status()===$status && $response->body()===$body,
        get_class($handler).' should return '.$status.' with only the expected public message');
}
$actor=10;$providers=[];
$network=['schema'=>1,'engine'=>'2.0.0-rc.5','title'=>'장비 실습','seed'=>42,'nodes'=>[],'links'=>[]];
$os=['schema'=>1,'engine'=>'1.0.0-rc.1','title'=>'프로세스 실습','definition'=>['processes'=>[['name'=>'P1','code'=>[['op'=>'cpu','ticks'=>2]]]]],
    'checkpoint'=>['state'=>['version'=>'1.0.0-rc.1','time'=>4,'tasks'=>[]]],'cursor'=>4];
$wpdb=new class {
    public string $prefix='wp_';
    public function prepare(string $sql,...$args):string{return vsprintf($sql,$args);}
    public function get_results(string $sql,string $format):array{return str_contains($sql,'user_id=10')?[['id'=>40,'title'=>'선택한 프로젝트','revision'=>2]]:[];}
    public function get_row(string $sql,string $format):array{return ['id'=>40,'revision'=>2,'title'=>'실습','project_json'=>json_encode($GLOBALS[str_contains($sql,'_os_lab_')?'os':'network'],JSON_THROW_ON_ERROR)];}
};
$hosts=[];
foreach($addons as $key=>$ns){$hosts[$key]=($ns.'\Addon\PracticeTemplates')::host();$providers=$hosts[$key]->providers($providers);}
$deps=new AssessmentDependencies();
$temp=tempnam(sys_get_temp_dir(),'lab-share-');
try{
    foreach($addons as $key=>$ns){
        $host=$hosts[$key];$slug='oj-'.$key.'-lab';$actor=10;
        $original=match($key){
            'os','network'=>'project:10:40:2',
            'concept'=>$host->saveStart(10,['concept'=>'binary-search','examples'=>OjConceptLab\Activities\Catalog::data('binary-search'),'initial'=>['searchExample'=>1]])['ref'],
            default=>$host->saveStart(10,['project'=>json_encode(['schema'=>1,'title'=>'회로','nodes'=>[],'wires'=>[]])])['ref']
        };
        $files=[];$source=$deps->exportActivity(10,$slug,$original,1,$files);
        AssessmentArchive::write($temp,'oj-class',['source'=>$source],$files);
        $arch=AssessmentArchive::read($temp);$item=$arch['definition']['source'];
        $new=$deps->restoreActivity(10,$item,1,$arch['files']);
        check($new['provider']===$slug&&str_starts_with($new['ref'],'design:'),'New class source');
        $query=['scope'=>'resolve','class_id'=>2,'group_ids'=>[],'ref'=>$new['ref'],'actor_id'=>20,'teacher'=>false];
        $actor=20;$row=$host->workspace($query)[0];parse_str(parse_url($row['url'],PHP_URL_QUERY),$params);$state=$host->pageState($params);
        if ($key==='concept') {
            checkPageError(new OjConceptLab\Addon\PageHandler('privacy'),$params,404,'요청한 체험을 찾을 수 없습니다.');
        }
        $actor=21;rejected(fn()=>$host->pageState($params),'Student URL tied to actor');
        $pageClass=$ns.'\Addon\PageHandler';
        checkPageError(new $pageClass(),$params,403,'수업 화면에서 이 실습을 다시 열어 주세요.');
        if($key==='network'){check(json_decode($state['project'],true)['seed']===42,'Network start');}
        if($key==='os'){$loaded=json_decode($state['project'],true);check($loaded['cursor']===0&&!isset($loaded['checkpoint'])&&$loaded['definition']===$os['definition'],'OS initial program');}
        if($key==='logic'){check(json_decode($state['project'],true)['title']==='회로','Circuit loaded');}
        if($key==='concept'){check($state['initial']['searchExample']===1,'Concept initial conditions');}
        $actor=10;$item['definition']['engine']=str_repeat('0',64);
        rejected(fn()=>$deps->restoreActivity(10,$item,1,[]),'Execution version mismatch must fail');
    }
    $actor=10;$games=EduGames\Addon\Game_Assessment_Share::host();
    $providers=$games->providers($providers);$providers=EduGames\Typing\Assessment_Share::providers($providers);$deps=new AssessmentDependencies();
    $gameCount=0;
    foreach(EduGames\Addon\Game_Assessment_Share::sources(10) as $ref=>$title){
        $files=[];$item=$deps->exportActivity(10,'edu-games',$ref,1,$files);
        AssessmentArchive::write($temp,'edu-games',$item['definition'],$files);$arch=AssessmentArchive::read($temp);
        $actor=11;$new=$deps->restoreActivity(11,['kind'=>'edu-games','definition'=>$arch['definition']],1,$arch['files']);
        $q=['scope'=>'resolve','class_id'=>2,'ref'=>$new['ref'],'group_ids'=>[1],'offset'=>0,'limit'=>1];
        check(\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>11,'teacher'=>true])[0]['ref']===$new['ref'],'Recipient can open the owned game reference.');
        $actor=20;$row=\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>20,'teacher'=>false])[0];
        parse_str(parse_url($row['url'],PHP_URL_QUERY),$params);$content=$games->pageState($params);
        check($content['title']===$title && $content['game']===substr($ref,5),'Restored actual game state');
        if($content['game']==='device-matching'){
            check(count($content['questions'])>10,'Real question bank');
            $otherGame=new EduGames\Addon\Game_Play_Page_Handler('binary-conversion','게임',static fn()=>throw new LogicException('Denied request rendered the game'));
            checkPageError($otherGame,$params,404,'요청한 게임을 찾을 수 없습니다.');
            checkPageError($otherGame,['lab_ref'=>'invalid'],403,'수업 화면에서 이 게임을 다시 열어 주세요.');
        }
        $GLOBALS['gameOptions']['edu_games_closed_games']=[$content['game']];
        check(!\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>20,'teacher'=>false]),'Closed game must disappear from the class.');
        $GLOBALS['gameOptions']=[];$gameCount++;$actor=10;
    }
    $typing=$providers['edu-games-typing'];
    $actor=20;
    checkPageError(new OjConceptLab\Addon\PageHandler('',true),[],403,'교사 전용 화면입니다.');
    $gameOptions=['oj_concept_lab_closed'=>['privacy'],'edu_games_closed_games'=>['binary-conversion','cipher-vault','device-matching']];
    foreach (['privacy','unknown'] as $id) {
        checkPageError(new OjConceptLab\Addon\PageHandler($id),[],404,'요청한 체험을 찾을 수 없습니다.');
    }
    $translations=['이 게임은 현재 공개되지 않았습니다.'=>'이 <게임> & 팀전은 비공개입니다.'];
    checkPageError(new EduGames\Addon\Game_Play_Page_Handler('binary-conversion','게임',static fn()=>throw new LogicException('Closed game rendered')),[],403,'이 &lt;게임&gt; &amp; 팀전은 비공개입니다.');
    checkPageError(new EduGames\Addon\Team_Operations_Page_Handler(),[],403,'교사 전용 화면입니다.');
    checkPageError(new EduGames\Addon\Binary_Team_Page_Handler(),[],403,'이진수 게임은 현재 공개되지 않았습니다.');
    checkPageError(new EduGames\Addon\Cipher_Team_Page_Handler(),[],403,'현재 공개되지 않은 게임입니다.');
    checkPageError(new EduGames\Addon\Device_Team_Page_Handler(),[],403,'장치 카드 게임은 현재 공개되지 않았습니다.');
    $actor=30; // Operations permission without closed-game preview.
    checkPageError(new EduGames\Addon\Team_Operations_Page_Handler(),[],403,'현재 공개되지 않은 게임입니다.');
    $gameOptions=[];$translations=[];$actor=10;
    check($typing['from_workspace'](10,'typing:25:4')==='25' && $typing['to_workspace'](10,['ref'=>'27'])==='typing:27:pending','Typing ref gets a local assignment');
    echo "Educational games: ".$gameCount." real game packages, registered questions, rules and local typing reference passed.\n";
    echo "Four practice providers: native source -> actual ZIP -> new class ref -> learner page state, initial settings and access checks passed.\n";
} finally { unlink($temp); }

