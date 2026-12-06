<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$GLOBALS['wpdb']=new Fake_DB();
function esc_attr($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function esc_html($value){return esc_attr($value);}
function esc_url_raw($value){return $value;}
function esc_html_e($value,$domain=''){echo esc_html($value);}
function esc_attr_e($value,$domain=''){echo esc_attr($value);}
function esc_attr__($value,$domain=''){return esc_attr($value);}
function esc_url($value){return esc_attr($value);}
function rest_url($path){return ($GLOBALS['fixture_rest_prefix']??'').'/'.$path;}
function wp_create_nonce($action){return 'fixture-nonce';}
function wp_timezone_string(){return 'Asia/Seoul';}
function wp_enqueue_style($handle,$src=null,$deps=array(),...$args){if(is_string($src)&&$src!=='')$GLOBALS['fixture_styles'][$handle]=array('src'=>$src,'deps'=>$deps);}
function wp_enqueue_script($handle,$src=null,$deps=array(),...$args){if(is_string($src)&&$src!=='')$GLOBALS['fixture_scripts'][$handle]=array('src'=>$src,'deps'=>$deps);}
function wp_register_style($handle,$src,$deps=array(),...$args){$GLOBALS['fixture_styles'][$handle]=array('src'=>$src,'deps'=>$deps);}
function wp_register_script($handle,$src,$deps=array(),...$args){$GLOBALS['fixture_scripts'][$handle]=array('src'=>$src,'deps'=>$deps);}
function do_action($hook): void {
    if ($hook !== 'oj_platform_enqueue_ui') return;
    static $bridge = null;
    if ($bridge === null) {
        $core = dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/';
        spl_autoload_register(static function ($class) use ($core): void {
            $prefix = 'CodingPanda\\OjPlatform\\';
            if (str_starts_with($class, $prefix)) {
                $file = $core.'src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) require_once $file;
            }
        });
        preg_match('/^ \* Version:\s*(\S+)/m', file_get_contents($core.'oj-platform.php'), $version);
        $environment = CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment::fromPluginFile($core.'oj-platform.php', $version[1], '6.2', '8.1');
        $bridge = new CodingPanda\OjPlatform\Ui\Infrastructure\WordPress\WordPressUiAssetEnqueuer($environment);
    }
    $bridge->enqueueEmbedded();
}
function is_admin(){return false;}
function wp_get_current_user(){return (object)array('display_name'=>'검증 계정');}
function get_block_wrapper_attributes($args){return 'class="'.esc_attr($args['class']).'"';}
use EduGames\Learning\Run;
use EduGames\Learning\Catalog;
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
if(isset($input['restPrefix']))$GLOBALS['fixture_rest_prefix']=$input['restPrefix'];
if(isset($input['userId']))$GLOBALS['test_user_id']=(int)$input['userId'];
$game=$input['game'];$action=$input['action'];
if($action==='registered-assets'&&$game==='code-typing'){
    // Read the actual public asset registration graph instead of maintaining a
    // second, incomplete typing bundle in the legacy browser fixture.
    \EduGames\Frontend\Code_Typing_Assets::register();
    \EduGames\Blocks\Rank_Pager_Renderer::assets();
    $scripts=array();$visited=array();
    $visit=static function($handle)use(&$visit,&$visited,&$scripts){
        if(isset($visited[$handle]))return;$visited[$handle]=true;
        if(!isset($GLOBALS['fixture_scripts'][$handle]))throw new RuntimeException('Missing registered script: '.$handle);
        $asset=$GLOBALS['fixture_scripts'][$handle];foreach($asset['deps'] as $dependency)$visit($dependency);$scripts[]=$asset['src'];
    };
    $visit('edu-games-code-typing');
    echo json_encode(array('scripts'=>$scripts,'styles'=>array_column($GLOBALS['fixture_styles'],'src')),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;
}
if(in_array($game,array('typing-evaluations','public-game-hub'),true)&&$action==='html'){
    define('EDU_GAMES_URL','/plugins/edu-games/');
    define('EDU_GAMES_VERSION',(require EDU_GAMES_PATH.'plugin-package.php')['version']);
    spl_autoload_register(static function($class){$prefix='CodingPanda\\OjPlatform\\';if(str_starts_with($class,$prefix)){$file=dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require $file;}});
    $request=new CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.edu_games.typing_evaluations',1,[],[],'ko_KR','test-typing');
    $handler=$game==='typing-evaluations'?new EduGames\Addon\Typing_Evaluations_Page_Handler():new EduGames\Addon\Public_Game_Hub_Page_Handler();
    $body=$handler->handle($request)->body();
    if ($game==='typing-evaluations' && !empty($input['withWorkbench'])) {
        $body=CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($body,'<nav aria-label="교사 게임 화면"><a href="/teacher">코드 타이핑 평가</a></nav>') ?? throw new RuntimeException('Expected a recognized teacher workbar');
    }
    echo $body;exit;
}
if($action==='progress'){
    try{echo json_encode(EduGames\Progress\Validator::entries($game,$input['payload']),JSON_THROW_ON_ERROR);}catch(InvalidArgumentException $e){fwrite(STDERR,$e->getMessage());exit(1);}exit;
}
if($game==='console-report'&&$action==='html'){
    spl_autoload_register(static function($class){$prefix='CodingPanda\\OjPlatform\\';if(str_starts_with($class,$prefix)){$file=dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require $file;}});
    $request=new CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.edu_games.console.report',7,[],[],'ko_KR','test-report');
    echo (new EduGames\Addon\Console_Game_Report_Page_Handler())->handle($request)->body();exit;
}
if($game==='warehouse'){
    if($action==='html'){echo EduGames\Blocks\Warehouse_Renderer::render();exit;}
    if($action==='catalog'){echo json_encode(array('levels'=>EduGames\Games\Modules\Data_Structure_Lab\Warehouse_Board::levels(),'solutions'=>require EDU_GAMES_PATH.'src/Games/Modules/Data_Structure_Lab/warehouse-solutions.php'));exit;}
    $board=EduGames\Games\Modules\Data_Structure_Lab\Warehouse_Board::class;
    $state=$action==='start'?$board::create($input['level']):$input['state'];
    if($action==='update'){$state=$board::apply($state,$input['move']);}
    echo json_encode(array('state'=>$state,'view'=>$board::view($state)),JSON_UNESCAPED_UNICODE);exit;
}
if($action==='html'){
    if($game==='ranking-page'){
        if(!defined('EDU_GAMES_VERSION'))define('EDU_GAMES_VERSION',(require EDU_GAMES_PATH.'plugin-package.php')['version']);
        $GLOBALS['caps']=!empty($input['admin'])?array('edu_games_play','edu_games_manage','edu_games_admin'):array('edu_games_play');
        echo EduGames\Blocks\Ranking_Page_Renderer::render();exit;
    }
    if(!empty($input['learning'])){echo EduGames\Blocks\Learning_Renderer::render_game($game,$game);exit;}
    if(!empty($input['play'])){echo EduGames\Blocks\Play_Renderer::render($game);exit;}
    if(in_array($game,array('game-leaderboard','group-leaderboard'),true)){define('ABSPATH',EDU_GAMES_PATH);define('EDU_GAMES_VERSION',(require EDU_GAMES_PATH.'plugin-package.php')['version']);require EDU_GAMES_PATH.'blocks/'.$game.'/render.php';exit;}
    if($game==='strategy-report'){echo EduGames\Blocks\Strategy_Renderer::reports();exit;}
    if(!empty($input['primary'])){
        $primary=array('data-extraction'=>'Data_Extraction','missing-values'=>'Missing_Values','outlier-detection'=>'Outlier_Detection','data-visualization'=>'Data_Visualization','ai-classifier-lab'=>'AI_Classifier_Lab','ai-model-lab'=>'AI_Model_Lab');
        if(isset($primary[$game])){echo EduGames\Blocks\Strategy_Renderer::render($game,$game);exit;}
    }
    if($game==='learning-report'){echo EduGames\Blocks\Learning_Renderer::report();exit;}
    $map=array('image-data'=>'Image_Data','binary-arcade'=>'Binary_Arcade','character-code'=>'Character_Code','device-matching'=>'Device_Matching','typing-rhythm'=>'Typing_Rhythm','code-typing'=>'Code_Typing','keyword-rain'=>'Keyword_Rain');
    if(isset($map[$game])){$class='EduGames\\Blocks\\'.$map[$game].'_Renderer';echo $class::render();}
    else{echo EduGames\Blocks\Learning_Renderer::render_game($game,$game);}
    exit;
}
if($action==='start'){
    $state=Run::create($game,$input['level']??'all');
    if(isset($input['fixtureId'])){$state['ids']=array($input['fixtureId']);}
}else{
    $state=$input['state'];
    if($action==='update'){$state=Run::apply($state,$game,$input['mode'],$input['payload']);}
}
echo json_encode(array('state'=>$state,'view'=>Run::view($state,$game,$input['mode'])),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
