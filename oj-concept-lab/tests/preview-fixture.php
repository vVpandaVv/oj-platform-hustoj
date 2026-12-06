<?php
declare(strict_types=1);
define('OJ_CONCEPT_LAB_PATH',dirname(__DIR__).'/');
define('OJ_CONCEPT_LAB_FILE',OJ_CONCEPT_LAB_PATH.'oj-concept-lab.php');
require OJ_CONCEPT_LAB_PATH.'src/Core/Autoloader.php';
OjConceptLab\Core\Autoloader::register();
function get_option($key,$default=false){return $default;}
function home_url($path=''){return $path;}
function plugins_url($path='',$file=''){return '/assets/'.$path;}
function current_user_can($cap){return ($GLOBALS['argv'][2]??'')==='teacher';}
function rest_url($path=''){return '/api/'.$path;}
function wp_create_nonce($action){return 'preview';}
function get_current_user_id(){return 7;}
function wp_json_encode($value){return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
function esc_attr($value){return htmlspecialchars($value,ENT_QUOTES,'UTF-8');}
function esc_html($value){return htmlspecialchars($value,ENT_QUOTES,'UTF-8');}
$manage=($argv[2]??'')==='teacher';
echo OjConceptLab\Frontend\Renderer::render($argv[1]??'',$manage);
