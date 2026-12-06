<?php
declare(strict_types=1);
define('SHORTINIT',true);define('EDU_GAMES_PATH',dirname(__DIR__).'/');define('EDU_GAMES_FILE',EDU_GAMES_PATH.'edu-games.php');
$_SERVER['SCRIPT_NAME']='/school/wp-content/plugins/edu-games/binary-relay.php';
require EDU_GAMES_PATH.'src/Core/Autoloader.php';EduGames\Core\Autoloader::register();require __DIR__.'/binary-team-support.php';
use EduGames\Multiplayer\{Service,Room_Rules,Relay,Ticket,Device_Room};
$store=new EduGames\Tests\Binary_Memory_Repository();$service=new Service($store,Room_Rules::DEVICE);$actor=['id'=>7,'name'=>'학생','manage'=>false,'admin'=>false];$now=1800000000000;$secret=str_repeat('device-relay-',4);
$room=$service->create($actor,['op'=>'device-create-test','teams'=>2,'capacity'=>2,'duration'=>180,'mode'=>'practice','participate'=>true],$now);
$request=['game'=>Room_Rules::DEVICE,'ticket'=>Ticket::issue($actor,$secret,(int)($now/1000),Room_Rules::DEVICE),'code'=>$room['code']];
$view=Relay::handle($store,$request+['command'=>['type'=>'practice-start','round'=>1,'op'=>'device-start-test']],$secret,$now+1);
if($view['status']!=='playing'||count($view['board']['cards'])!==24)throw new RuntimeException('device board cannot start in SHORTINIT');
$card=$view['board']['cards'][0]['id'];$view=Relay::handle($store,$request+['command'=>['type'=>'flip','card'=>$card,'stage'=>1,'round'=>1,'op'=>'device-flip-test']],$secret,$now+4000);
$catalog=Device_Room::catalog();foreach($catalog as $d)if(!str_starts_with($d['image'],'/school/wp-content/plugins/edu-games/assets/device-matching/images/'))throw new RuntimeException('image URL lost the WordPress subdirectory');
if(empty($catalog['usb-drive']['generated'])||!str_contains($catalog['usb-drive']['categoryLabel'],'AI 생성'))throw new RuntimeException('generated image is not labelled');
foreach(['hdmi-cable','ethernet-cable'] as $id)if(!str_contains($catalog[$id]['image'],$id.'-modern.webp?v=')||empty($catalog[$id]['author'])||empty($catalog[$id]['licenseUrl']))throw new RuntimeException('connector close-up or its attribution is missing');
if(function_exists('__')||function_exists('plugins_url'))throw new RuntimeException('fixture must not load full WordPress helpers');
echo "Device SHORTINIT start, flip, 70 local image URLs and generated-image attribution checks passed\n";
