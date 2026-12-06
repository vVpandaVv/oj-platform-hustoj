<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Support;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Domain\{ProjectSchema,ExerciseSchema};

final class Diagnostics
{
    public static function cpu(array $lines): ?array
    {
        if(!isset($lines[0])||!preg_match('/^cpu\s+([0-9\s]+)$/',trim($lines[0]),$m))return null;
        $values=preg_split('/\s+/',trim($m[1]));if(count($values)<8)return null;$n=array_map('floatval',array_slice($values,0,8));return ['idle'=>$n[3]+$n[4],'total'=>array_sum($n)];
    }
    private static function resources(): array
    {
        $cpu=null;$total=null;$available=null;
        if(is_readable('/proc/stat')){$f=fopen('/proc/stat','rb');if($f){$line=fgets($f,1024);fclose($f);if(is_string($line))$cpu=self::cpu([$line]);}}
        if(is_readable('/proc/meminfo')){$text=file_get_contents('/proc/meminfo',false,null,0,16384);if(is_string($text)){if(preg_match('/^MemTotal:\s+(\d+) kB/m',$text,$m))$total=(int)$m[1]*1024;if(preg_match('/^MemAvailable:\s+(\d+) kB/m',$text,$m))$available=(int)$m[1]*1024;}}
        return ['cpu'=>$cpu,'totalMemoryBytes'=>$total,'availableMemoryBytes'=>$available];
    }
    public function run(mixed $board): array
    {
        ConsoleSettings::guard();if(!in_array($board,['microbit','arduino-uno'],true))throw new \InvalidArgumentException('점검할 보드를 선택하세요.');
        $uno=$board==='arduino-uno';$input=$uno?14:0;$output=$uno?13:1;$name='Physical computing diagnostic';
        $project=$uno?['name'=>$name,'board'=>$board,'files'=>['sketch.ino'=>'void setup(){pinMode(13,OUTPUT);}void loop(){digitalWrite(13,analogRead(A0)>=512);delay(10);}']]:['name'=>$name,'files'=>['main.ts'=>'pins.digitalWritePin(DigitalPin.P1, pins.analogReadPin(AnalogPin.P0) >= 512 ? 1 : 0)','pxt.json'=>json_encode(['name'=>$name,'dependencies'=>['core'=>'*'],'files'=>['main.ts'],'preferredEditor'=>'tsprj'])]];
        $project=ProjectSchema::normalize($project);$scenarios=[];
        foreach([['high',800,1],['low',100,0]] as [$id,$value,$expected])$scenarios[]=['id'=>$id,'name'=>$id,'visible'=>true,'durationMs'=>200,'inputs'=>[['atMs'=>0,'pin'=>$input,'signal'=>'analog','value'=>$value]],'assertions'=>[['pin'=>$output,'signal'=>'digital','expected'=>$expected,'afterMs'=>0,'withinMs'=>100,'holdMs'=>50,'tolerance'=>0]],'i2cInputs'=>[],'i2cAssertions'=>[],'outputSequences'=>[]];
        $exercise=ExerciseSchema::normalize(['board'=>$board,'title'=>$name,'description'=>'관리자 실행기 점검','status'=>'draft','connections'=>[['pin'=>$input,'direction'=>'input','signal'=>'analog','device'=>'potentiometer','label'=>'센서'],['pin'=>$output,'direction'=>'output','signal'=>'digital','device'=>'led','label'=>'LED']],'i2cDevices'=>[],'scenarios'=>$scenarios,'starterProject'=>$project]);
        $before=self::resources();$started=hrtime(true);
        $result=Plugin::repository()->withRunLease(get_current_user_id(),fn()=>(new HttpRunner())->run($project,$exercise));
        $elapsed=(int)round((hrtime(true)-$started)/1e6);$after=self::resources();$cpu=null;
        if($before['cpu']&&$after['cpu']&&($dt=$after['cpu']['total']-$before['cpu']['total'])>0)$cpu=round(max(0,min(100,100*(1-($after['cpu']['idle']-$before['cpu']['idle'])/$dt))),1);
        return ['board'=>$board,'passed'=>$result['passed'],'score'=>$result['score'],'durationMs'=>$elapsed,'serverCpuPercent'=>$cpu,'availableMemoryBytes'=>$after['availableMemoryBytes'],'totalMemoryBytes'=>$after['totalMemoryBytes'],'scope'=>'single_diagnostic_job'];
    }
}
