<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$package=require EDU_GAMES_PATH.'plugin-package.php';
define('EDU_GAMES_VERSION',$package['version']);
$source=getenv('OJ_PLATFORM_SOURCE')?:dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src';
if(!is_file($source.'/AddonApi/V1/AddonManifestBuilderV1.php')) { throw new RuntimeException('Set OJ_PLATFORM_SOURCE to the platform src directory.'); }
spl_autoload_register(static function(string $class) use($source):void {
    $prefix='CodingPanda\\OjPlatform\\';
    if(str_starts_with($class,$prefix)) {
        $file=$source.'/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if(is_file($file))require $file;
    }
});
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
$builder=new class implements Api\AddonManifestBuilderV1 {
    public array $assets=array(); public array $pages=array();
    public function onReady(callable $callback):void {}
    public function manifest(string $namespace,string $version,string $pluginFile,string $requiresPlatform,string $requiresAddonApi,string $diagnosticLabel,string $supportReference):void {}
    public function capability(Api\AddonCapabilityDefinitionV1 $definition):void {}
    public function consolePage(Api\AddonConsolePageDefinitionV1 $definition):void {}
    public function publicPage(Api\AddonPublicPageDefinitionV1 $definition):void {$this->pages[$definition->key()]=$definition;}
    public function consoleMenu(Api\AddonConsoleMenuDefinitionV1 $definition):void {}
    public function publicMenu(Api\AddonPublicMenuDefinitionV1 $definition):void {}
    public function assetBundle(Api\AddonAssetBundleDefinitionV1 $definition):void {$this->assets[$definition->key()]=$definition;}
    public function aiTask(Api\AddonAiTaskDefinitionV1 $definition):void {}
};
EduGames\Addon\Oj_Platform_Registration::manifest($builder);
if($fixturePage=getenv('EDU_GAMES_ASSET_PAGE')){
    if(!isset($builder->pages[$fixturePage])){
        $game=substr($fixturePage,strlen('addon.edu_games.games.'));
        if(str_starts_with($fixturePage,'addon.edu_games.games.')&&EduGames\Games\Experience_Separation::moved($game)){
            echo json_encode(array('available'=>false,'reason'=>'moved-native-engine-regression'),JSON_THROW_ON_ERROR);exit;
        }
        throw new RuntimeException('Unknown asset fixture page.');
    }
    $files=array('scripts'=>array(),'styles'=>array());
    foreach($builder->pages[$fixturePage]->assetBundles() as $id){
        $files['scripts']=array_merge($files['scripts'],$builder->assets[$id]->scripts());
        $files['styles']=array_merge($files['styles'],$builder->assets[$id]->styles());
    }
    echo json_encode($files,JSON_THROW_ON_ERROR);exit;
}
$checks=0;
function asset_check(bool $condition,string $message):void { global $checks;$checks++;if(!$condition)throw new RuntimeException($message); }
$targets = \EduGames\Blocks\Game_Hub_Presentation::available_cards([
    'ordinary' => ['id'=>'native'], 'allowed' => ['hubPath'=>'/oj-addons/optional-game/play'],
    'denied' => ['hubPath'=>null], 'offsite' => ['hubPath'=>'https://other.invalid/play'],
    'network' => ['hubPath'=>'//other.invalid/play'], 'traversal' => ['hubPath'=>'/oj-addons/../login'],
]);
asset_check(array_keys($targets)===['ordinary','allowed'],'Hub keeps native cards and only actor-allowed local addon routes');
foreach($builder->assets as $bundle) {
    asset_check(count($bundle->scripts())<=8&&count($bundle->styles())<=8,'Addon API per-bundle asset limit '.$bundle->key());
    foreach(array_merge($bundle->styles(),$bundle->scripts()) as $file)asset_check(is_file(EDU_GAMES_PATH.$file),'Missing asset '.$file);
    if(in_array('assets/rankings/pager.js',$bundle->scripts(),true)) {
        asset_check($bundle->scripts()[0]==='assets/rankings/pager.js','Pager must load before ranking consumers');
        asset_check(in_array('assets/rankings/pager.css',$bundle->styles(),true),'Pager style required');
    }
}
foreach(EduGames\Learning\Catalog::PROVIDERS as $game=>$provider) {
    if (!isset(edu_games_registry()->catalog(false)[$game])) {asset_check(!isset($builder->pages['addon.edu_games.games.'.$game]),'Retired route removed '.$game);continue;}
    $page=$builder->pages['addon.edu_games.games.'.$game];$scripts=array();$styles=array();
    foreach($page->assetBundles() as $id){$scripts=array_merge($scripts,$builder->assets[$id]->scripts());$styles=array_merge($styles,$builder->assets[$id]->styles());}
    asset_check(!in_array('assets/learning/view.js',$scripts,true),'No supplementary question runtime on game '.$game);
    asset_check(!in_array('assets/learning/style.css',$styles,true),'No supplementary question style on game '.$game);
    if(EduGames\Games\Experience_Separation::moved($game)){asset_check(!in_array('assets/strategy/view.js',$scripts,true)&&!in_array('assets/play/core.js',$scripts,true),'Moved experience loads no game engine '.$game);continue;}
    if($game==='data-structure-lab')asset_check(in_array('assets/warehouse/view.js',$scripts,true),'Board script missing');
    if(isset(EduGames\Boards\Catalog::GAMES[$game])){
        $views=array_search('assets/strategy/board-views.js',$scripts,true);$runtime=array_search('assets/strategy/view.js',$scripts,true);
        asset_check($views!==false&&$runtime!==false&&$views<$runtime,'Strategy renderers load before runtime '.$game);
    }
}
$ranking=$builder->assets['addon.edu_games.ranking_assets']->scripts();
asset_check($ranking[0]==='assets/rankings/pager.js','Ranking pager dependency');
asset_check($ranking===array('assets/rankings/pager.js','assets/rankings/page.js'),'Dedicated ranking page loads no game engines or duplicate report runtimes');
asset_check(count($builder->pages)===16,'Personal game/hub/rank routes retained with independent team routes and projector');
$practice=$builder->pages['addon.edu_games.games.character-code']??null;
asset_check($practice&&$practice->path()==='/oj-addons/edu-games/games/character-code','Cipher vault code practice link has a registered page');
asset_check(!isset(edu_games_registry()->catalog(false)['character-code'])&&!isset(EduGames\Addon\Oj_Platform_Registration::game_material_catalog()['character-code']),'Code practice stays out of the hub and learning materials');
$practiceFiles=array();foreach($practice->assetBundles() as $id){$practiceFiles=array_merge($practiceFiles,$builder->assets[$id]->scripts(),$builder->assets[$id]->styles());}
asset_check(in_array('blocks/character-code/view.js',$practiceFiles,true)&&in_array('blocks/character-code/style.css',$practiceFiles,true),'Code practice page loads its own runtime');
foreach($builder->pages as $key=>$page){
    $game=substr($key,strlen('addon.edu_games.games.'));
    $needsPlay=isset(EduGames\Play\Catalog::GAMES[$game])&&!EduGames\Games\Experience_Separation::moved($game);
    asset_check(in_array('addon.edu_games.play_assets',$page->assetBundles(),true)===$needsPlay,'Shared runtime only on play/ranking pages '.$key);
    if(!$needsPlay)continue;
    $scripts=array();foreach($page->assetBundles() as $id)$scripts=array_merge($scripts,$builder->assets[$id]->scripts());
    asset_check(count($scripts)===count(array_unique($scripts)),'No duplicate scripts '.$key);
    $chart=array_search('assets/vendor/chartjs/chart.umd.min.js',$scripts,true);
    asset_check($chart!==false&&$chart<array_search('assets/play/missing.js',$scripts,true),'Chart.js before play views '.$key);
    if($game==='data-structure-lab'){
        $warehouse=array_search('assets/play/warehouse.js',$scripts,true);
        asset_check($warehouse!==false&&$warehouse<array_search('assets/play/hands.js',$scripts,true),'Warehouse runtime must load before hands renderer');
        $styles=array();foreach($page->assetBundles() as $id)$styles=array_merge($styles,$builder->assets[$id]->styles());
        asset_check(in_array('assets/play/warehouse.css',$styles,true),'Warehouse play styles must ship on the addon page');
    }
    asset_check(array_slice($scripts,-6)===array('assets/play/missing.js','assets/play/rescue-scenes.js','assets/play/rescue.js','assets/play/hands.js','assets/play/core.js','assets/shell/shell.js'),'Play dependencies and shared shell '.$key);
}

// Run the platform's real registration gateway and full manifest validator.
// Only the host contribution inventory and namespace persistence are doubles.
use CodingPanda\OjPlatform\Kernel\Addon as Kernel;
$errors=new class implements CodingPanda\OjPlatform\Kernel\Error\ErrorReporter {
    public array $items=array();
    public function report(Throwable $error):void {$this->items[]=$error->getMessage();}
};
$platformEntry=dirname($source).'/oj-platform.php';
$platformHeader=file_get_contents($platformEntry);
preg_match("/define\('OJ_PLATFORM_VERSION', '([^']+)'\)/",$platformHeader,$platformVersion);
preg_match("/define\('OJ_PLATFORM_ADDON_API_VERSION', '([^']+)'\)/",$platformHeader,$apiVersion);
asset_check(isset($platformVersion[1],$apiVersion[1])&&version_compare($platformVersion[1],'2.17.2','>=')&&version_compare($apiVersion[1],'1.16.0','>='),'Real platform source supplies the current 2.17.2/API1.16 environment');
preg_match('/^ \* Version:\s*(\S+)/m',file_get_contents(EDU_GAMES_FILE),$pluginVersion);
asset_check(($pluginVersion[1]??null)===EDU_GAMES_VERSION,'Addon fixture uses the actual plugin version from its package and header');
$gateway=new Kernel\AddonRegistrationGateway($apiVersion[1],$errors);
EduGames\Addon\Oj_Platform_Registration::build($gateway);
asset_check($errors->items===array(),'No registration exception: '.implode('; ',$errors->items));
$core=new class implements Kernel\CoreContributionSnapshotProvider {
    public function snapshot():Kernel\CoreContributionSnapshot {
        return new Kernel\CoreContributionSnapshot(array(),array(),array(),array('learning_support'),array('learning_support'),array(),array(),array());
    }
};
$ledger=new class implements Kernel\AddonNamespaceLedger {
    private array $owners=array();
    public function ownerOf(string $namespace):string {return $this->owners[$namespace]??'';}
    public function bind(string $namespace,string $addonId):void {$this->owners[$namespace]=$addonId;}
};
$candidates=$gateway->close();
foreach([['2.15.99',$apiVersion[1]],['2.17.0',$apiVersion[1]],['2.17.1',$apiVersion[1]],[$platformVersion[1],'1.15.99']] as [$oldPlatform,$oldApi]){
    $rejected=(new Kernel\AddonManifestValidator($oldPlatform,$oldApi,$core,$ledger))->validate($candidates);
    asset_check(count($rejected)===1&&!$rejected[0]->isAccepted(),'Older platform/API remains rejected: '.$oldPlatform.'/'.$oldApi);
}
$entries=(new Kernel\AddonManifestValidator($platformVersion[1],$apiVersion[1],$core,$ledger))->validate($candidates);
asset_check(count($entries)===1&&$entries[0]->isAccepted(),'Manifest accepted: '.($entries[0]->code()??'no entry'));
asset_check(count($entries[0]->manifest()->publicPages())===16,'Validator preserves all public pages');
if (interface_exists(Api\AddonLearningWorkspaceManifestBuilderV1::class)) {
    $workspace=$entries[0]->manifest()->learningWorkspace();
    asset_check($workspace['label']==='교육 게임' && $workspace['assessments']===true && is_callable($workspace['query']), 'One assessment-capable education games provider');
    $GLOBALS['caps']=['edu_games_play'];
    $materials=$workspace['query'](['actor_id'=>get_current_user_id(),'teacher'=>true,'group_ids'=>[],'scope'=>'choices','ref'=>'','offset'=>0,'limit'=>100]);
    asset_check(count($materials)>0,'Registered callback returns individual games');
    foreach ($materials as $material) {
        $page=$builder->pages['addon.edu_games.games.'.substr($material['ref'],5)]??null;
        asset_check($page && $page->path()===$material['url'] && $page->capability()===EduGames\Support\Capabilities::PLAY,'Each game links to its registered play page');
    }
}
asset_check(count($entries[0]->manifest()->consolePages())===6,'Validator preserves management/report, typing evaluations, team operations and settings pages');
asset_check(count($entries[0]->manifest()->consoleMenus())===1,'One console menu (D-010)');
asset_check(array_map(fn($item)=>$item->route(),$entries[0]->manifest()->consoleLocalNav())===array('addon.edu_games.manage','addon.edu_games.team_games','addon.edu_games.report','addon.edu_games.typing_evaluations','addon.edu_games.ai_model_lab_report','addon.edu_games.settings'),'Console pages reached through local navigation, settings last (D-011)');

function wp_register_script($handle,$url,$dependencies,$version,$footer):void {
    $GLOBALS['addon_test_scripts'][$handle]=array('url'=>$url,'dependencies'=>$dependencies);
}
function wp_scripts():object {
    return new class {
        public function do_items(array $handles):void {$GLOBALS['addon_test_printed']=$handles;}
    };
}
$renderer=new Kernel\WordPressAddonAssetRenderer();
foreach($builder->pages as $page){
    $GLOBALS['addon_test_scripts']=array();$GLOBALS['addon_test_printed']=array();$expected=array();
    foreach($page->assetBundles() as $id)foreach($builder->assets[$id]->scripts() as $path)$expected[]=plugins_url($path,EDU_GAMES_FILE);
    $renderer->renderScripts(EDU_GAMES_FILE,array_values($builder->assets),$page->assetBundles());
    $actual=array_map(fn($id)=>$GLOBALS['addon_test_scripts'][$id]['url'],$GLOBALS['addon_test_printed']);
    asset_check($actual===$expected,'Platform asset renderer preserves bundle and script order '.$page->key());
}

// Exercise public pages and their shared shortcode/block renderers without a live site.
$GLOBALS['wpdb']=new Fake_DB();
function esc_attr($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function esc_html($value){return esc_attr($value);}
function esc_url_raw($value){return $value;}
function esc_html_e($value,$domain=''){echo esc_html($value);}
function esc_attr_e($value,$domain=''){echo esc_attr($value);}
function esc_attr__($value,$domain=''){return esc_attr($value);}
function esc_url($value){return esc_attr($value);}
function rest_url($path){return '/'.$path;}
function wp_create_nonce($action){return 'test-nonce';}
function wp_enqueue_style($handle,...$args){$GLOBALS['render_styles'][]=$handle;}
function wp_enqueue_script($handle,...$args){$GLOBALS['render_scripts'][]=$handle;}
function wp_get_current_user(){return (object)array('display_name'=>'Test student');}
function get_block_wrapper_attributes($args){return 'class="'.esc_attr($args['class']).'"';}
$renderers=array(
    'outlier-detection'=>'Outlier_Detection', 'missing-values'=>'Missing_Values',
    'data-visualization'=>'Data_Visualization', 'data-extraction'=>'Data_Extraction',
    'data-structure-lab'=>'Data_Structure_Lab', 'ai-classifier-lab'=>'AI_Classifier_Lab',
    'ai-model-lab'=>'AI_Model_Lab', 'code-typing'=>'Code_Typing',
    'device-matching'=>'Device_Matching', 'keyword-rain'=>'Keyword_Rain',
);
foreach($renderers as $game=>$name){
    if(EduGames\Games\Experience_Separation::moved($game)) continue;
    foreach(array('page','shortcode','block') as $surface){
        $GLOBALS['render_scripts']=array();$GLOBALS['render_styles']=array();
        if($surface==='page'){
            $page=$builder->pages['addon.edu_games.games.'.$game];
            $request=new Api\AddonPageRequestV1($page->key(),7,array(),array(),'ko_KR','test-render');
            $response=$page->handler()->handle($request);
            asset_check($response->supportsDarkMode(),'Game page follows screen mode '.$game);
            $html=$response->body();
        }else{
            $class='EduGames\\Blocks\\'.$name.'_Renderer';
            $html=$class::render(array(),$surface==='block');
        }
        $label=$game.' / '.$surface;
        asset_check(str_contains($html,isset(EduGames\Play\Catalog::GAMES[$game])?'data-play':'data-'.$game),'Main game retained '.$label);
        asset_check(!str_contains($html,'data-learning')&&!str_contains($html,'edu-learning-supplement'),'No appended questions '.$label);
        asset_check(!in_array('edu-games-learning',$GLOBALS['render_scripts'],true)&&!in_array('edu-games-learning',$GLOBALS['render_styles'],true),'No supplementary assets enqueued '.$label);
        asset_check(in_array('edu-games-rank-pager',$GLOBALS['render_scripts'],true),'Ranking dependency retained '.$label);
    }
}
asset_check(str_contains(EduGames\Blocks\Learning_Renderer::report(),'data-learning'),'Existing concept report retained');
asset_check(str_contains(EduGames\Blocks\Learning_Renderer::render_game('missing-values','Concept practice'),'data-learning'),'Existing question renderer retained independently');
foreach(array('addon.edu_games.games','addon.edu_games.ranking') as $key){
    $page=$builder->pages[$key];
    $request=new Api\AddonPageRequestV1($key,7,array(),array(),'ko_KR','test-scheme');
    asset_check($page->handler()->handle($request)->supportsDarkMode(),'Public page follows screen mode '.$key);
    if($key==='addon.edu_games.ranking'){
        $html=$page->handler()->handle($request)->body();
        asset_check(str_contains($html,'data-rankings-page'),'Dedicated ranking page renders');
        asset_check(!str_contains($html,'data-play')&&!str_contains($html,'data-learning')&&!str_contains($html,'data-group-leaderboard'),'Ranking page never appends older game/report interfaces');
        $games=EduGames\Blocks\Ranking_Page_Renderer::games();
        $ids=array_column($games,'id');
        asset_check(in_array('typing-rhythm',$ids,true)&&!array_intersect($ids,EduGames\Games\Experience_Separation::MOVED),'Rank only real games, including rhythm');
        $vault=array_values(array_filter($games,fn($g)=>$g['id']==='cipher-vault'))[0];
        asset_check(array_column($vault['variants'],'id')===array('verified-arcade'),'New verified scores stay in a separate source');
    }
}
$page=$builder->pages['addon.edu_games.binary_team'];
$request=new Api\AddonPageRequestV1($page->key(),7,array(),array(),'ko_KR','binary-team');
$response=$page->handler()->handle($request);
asset_check($response->supportsDarkMode()&&str_contains($response->body(),'data-binary-team'),'Independent team page renders with shared theme');
asset_check(!str_contains($response->body(),'data-binary-arcade'),'Team page never initializes personal game');
$page=$builder->pages['addon.edu_games.device_team'];
$response=$page->handler()->handle(new Api\AddonPageRequestV1($page->key(),7,array(),array(),'ko_KR','device-team'));
asset_check($response->supportsDarkMode()&&str_contains($response->body(),'device-team')&&!str_contains($response->body(),'data-device-matching'),'Device team has its own themed runtime');
$GLOBALS['caps']=array('edu_games_play','edu_games_manage');
foreach(array('binary-conversion','device-matching') as $game){
    $html=EduGames\Blocks\Binary_Team_Renderer::render_game($game);
    asset_check(!str_contains($html,'교사 운영실')&&!str_contains($html,'/oj-console/addons/edu-games/team-games'),'Public team page never advertises teacher operations, including teachers');
    asset_check(str_contains(EduGames\Blocks\Binary_Team_Renderer::render_game($game,false,'teacher'),'교사 운영실'),'Console renderer retains teacher operations');
}

$practiceRequest=new Api\AddonPageRequestV1('addon.edu_games.games.character-code',1,array(),array(),'ko','practice-gate');
$previousOptions=$GLOBALS['options']??array();$previousCaps=$GLOBALS['caps']??null;$GLOBALS['caps']=array('edu_games_play');
$GLOBALS['options']['edu_games_closed_games']=array('cipher-vault');
asset_check($practice->handler()->handle($practiceRequest)->status()===403,'Code practice closes with the cipher vault');
$GLOBALS['options']['edu_games_closed_games']=array();
$opened=$practice->handler()->handle($practiceRequest);
asset_check($opened->status()===200&&str_contains($opened->body(),'data-character-code'),'Code practice page renders when the vault is open');
$GLOBALS['options']=$previousOptions;if($previousCaps===null)unset($GLOBALS['caps']);else $GLOBALS['caps']=$previousCaps;

echo "PASS: $checks addon checks, including registration and 30 game page/shortcode/block renders; no live WordPress site.\n";
