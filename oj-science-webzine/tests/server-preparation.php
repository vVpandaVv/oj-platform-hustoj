<?php
declare(strict_types=1);
require dirname(__DIR__).'/module.php';
use CodingPanda\ScienceWebzine\ServerPreparation;

function serverOk(bool $value,string $why):void{if(!$value)throw new RuntimeException($why);}
$root="/srv/our school's WordPress  site";
$script="/srv/plugin's & scripts/oj-science-webzine/resources/server/install.sh";
$command=ServerPreparation::command('--apply',$root,$script,'8.3');
$quote=static fn(string $value):string=>"'".str_replace("'","'\"'\"'",$value)."'";
serverOk($command==='sudo bash '.$quote($script).' webzine '.$quote($root)." '8.3' --apply",'Unsafe command quoting or argument order.');
serverOk(str_ends_with(ServerPreparation::command('--check',$root,$script,'8.5'),' --check'),'Read-only command is unavailable.');
foreach([['--delete',$root,$script,'8.3'],['--apply',$root,$script,'8.2'],['--apply',$root,$script,'8.3;touch x'],['--apply',"/srv/site\nwhoami",$script,'8.3'],['--apply',$root,"/srv/script\0",'8.3']] as $invalid){
    try{ServerPreparation::command(...$invalid);throw new RuntimeException('Invalid shell command accepted.');}
    catch(DomainException $e){serverOk($e->getMessage()==='invalid_server_command','Incorrect validation failure.');}
}
define('ABSPATH',"/srv/example's <WordPress>/");
$panel=ServerPreparation::panel();$dom=new DOMDocument();$old=libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="UTF-8">'.$panel);libxml_clear_errors();libxml_use_internal_errors($old);$xpath=new DOMXPath($dom);
serverOk($xpath->query('//*[@data-ojwz-dialog and @aria-labelledby="ojwz-server-title"]')->length===1,'Missing progressive dialog.');
serverOk($xpath->query('//textarea[@readonly]')->length===2,'Both command modes must remain selectable.');
foreach(['check','apply'] as $mode){
    $id='server-command-ojwz-'.$mode;
    serverOk($xpath->query('//*[@id="'.$id.'"]')->length===1&&$xpath->query('//button[@type="button" and @data-ojp-copy-target="'.$id.'"]')->length===1,'Missing common copy control.');
    $field=$dom->getElementById($id);
    serverOk($field!==null&&$field->textContent===ServerPreparation::command('--'.$mode),'HTML escaping changed a command.');
}
serverOk($xpath->query('//form|//script')->length===0,'Installation guide introduced an execution form or script.');
serverOk(!str_contains($panel,'<WordPress>')&&str_contains(ServerPreparation::activationHint(),'sudo bash'),'Activation guide or HTML escaping is incomplete.');
echo "PASS: server preparation command quoting, validation, escaped/selectable modal and inactive-plugin hint.\n";
