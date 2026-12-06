<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/src/Core/Autoloader.php';
OjPhysicalComputing\Core\Autoloader::register();
$platform=dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform';
require $platform.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
define('OJ_PHYSICAL_COMPUTING_FILE',dirname(__DIR__,2).'/oj-physical-computing.php');
define('OJ_PHYSICAL_COMPUTING_VERSION','fixture');
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
function rest_url($path){return '/api/';}
function plugins_url($path,$file){return '/'.$path;}
function wp_create_nonce($action){return 'local';}
function get_current_user_id(){return 7;}
function current_user_can($cap){return false;}
function get_option($key,$default=false){return $default;}
function wp_json_encode($v){return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
$teacher=($argv[1]??'')==='teacher';
$page=$teacher?new OjPhysicalComputing\Addon\PageHandler('teacher','problems','new'):new OjPhysicalComputing\Assessment\Page(false,true);
echo $page->handle(new AddonPageRequestV1('addon.oj_physical_computing.learn',7,[],[],'ko',str_repeat('a',32)))->body();
