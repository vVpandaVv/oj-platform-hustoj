<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
spl_autoload_register(static function(string $class)use($root):void{
    $prefix='CodingPanda\\OjPlatform\\';
    if(str_starts_with($class,$prefix)){
        $file=$root.'/oj-integration-rebuild/oj-platform/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if(is_file($file))require $file;
    }
});
define('EDU_GAMES_PATH',dirname(__DIR__).'/');
define('EDU_GAMES_FILE',EDU_GAMES_PATH.'edu-games.php');
require EDU_GAMES_PATH.'src/Core/Autoloader.php';
EduGames\Core\Autoloader::register();
function __(string $value,string $domain=''):string{return $value;}
function get_option(string $key,mixed $default=false):mixed{return $GLOBALS['chat_options'][$key]??$default;}
function sanitize_key(string $value):string{return preg_replace('/[^a-z0-9_-]/','',strtolower($value));}
function plugins_url(string $path='',string $file=''):string{return '/plugins/edu-games/'.$path;}
function edu_games_registry():EduGames\Games\Game_Module_Registry{static $value;return $value??=new EduGames\Games\Game_Module_Registry();}

$provider=new EduGames\Addon\ChatContextProvider();
$query=static fn(string $id)=>new CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1(7,'addon.edu_games.games.'.$id,'game',$id);
$context=$provider->context($query('code-typing'));
if($context===null||count($context->sections())!==7)throw new RuntimeException('Full public game help must be available.');
if(str_contains(json_encode($context->sections()),'correctIndex'))throw new RuntimeException('A question bank must not enter chat evidence.');
$GLOBALS['chat_options']['edu_games_closed_games']=['code-typing'];
if($provider->context($query('code-typing'))!==null)throw new RuntimeException('Closed games must not enter chat.');
if($provider->context($query('outlier-detection'))!==null)throw new RuntimeException('Moved experience must use its own addon provider.');
if($provider->context($query('unknown-game'))!==null)throw new RuntimeException('Unknown games must not produce evidence.');
echo "Education game chat: public description, no question bank, closed/moved/unknown rejection passed.\n";
