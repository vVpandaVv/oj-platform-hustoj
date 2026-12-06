<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Domain;
use InvalidArgumentException;
final class LabSchema
{
    public const CHANNELS=['serial','display','radio','spi','eeprom','temperature','light','sound','compass','accelX','accelY','accelZ','buttonA','buttonB','i2cTemperature'];
    public static function config(mixed $raw): array
    {
        $v=SchemaValue::object($raw,'exercise.lab');
        $spi=$v['spi']??'none';if(!in_array($spi,['none','echo','script','sd'],true))throw new InvalidArgumentException('SPI 장치 모델을 확인하세요.');
        $reply=[];foreach(SchemaValue::list($v['spiReply']??[],256,'lab.spiReply') as $b)$reply[]=SchemaValue::integer($b,0,255,'lab.spiReply');
        return ['enabled'=>true,'freePins'=>SchemaValue::boolean($v['freePins']??false,'lab.freePins'),'spi'=>$spi,'spiReply'=>$reply,'chipSelect'=>SchemaValue::integer($v['chipSelect']??10,0,20,'lab.chipSelect')];
    }
    public static function inputs(mixed $raw,int $duration): array
    {
        $out=[];foreach(SchemaValue::list($raw,256,'lab.inputs') as $e){$e=SchemaValue::object($e,'lab.input');$channel=SchemaValue::oneOf($e['channel']??null,['serial','radio','temperature','light','sound','compass','accelX','accelY','accelZ','buttonA','buttonB'],'lab.channel');$value=$e['value']??null;
            if(in_array($channel,['serial','radio'],true))$value=SchemaValue::string($value,2048,'lab.value',true);
            else{$range=match($channel){'temperature','i2cTemperature'=>[-40,125],'compass'=>[0,359],'light','sound'=>[0,255],'buttonA','buttonB'=>[0,1],default=>[-2048,2048]};$value=SchemaValue::integer($value,...[...$range,'lab.value']);}
            $out[]=['atMs'=>SchemaValue::integer($e['atMs']??0,0,$duration-1,'lab.atMs'),'channel'=>$channel,'value'=>$value];}
        usort($out,fn($a,$b)=>$a['atMs']<=>$b['atMs']);return $out;
    }
    public static function assertions(mixed $raw,int $duration): array
    {
        $out=[];foreach(SchemaValue::list($raw,64,'lab.assertions') as $e){$e=SchemaValue::object($e,'lab.assertion');$after=SchemaValue::integer($e['afterMs']??0,0,$duration-1,'lab.afterMs');$within=SchemaValue::integer($e['withinMs']??$duration,1,$duration,'lab.withinMs');if($after+$within>$duration)throw new InvalidArgumentException('통신·표시 검사 시간이 시나리오 범위를 벗어났습니다.');$out[]=['channel'=>SchemaValue::oneOf($e['channel']??null,['serial','display','radio','spi','eeprom'],'lab.channel'),'expected'=>SchemaValue::string($e['expected']??null,4000,'lab.expected'),'match'=>SchemaValue::oneOf($e['match']??'contains',['contains','equals'],'lab.match'),'afterMs'=>$after,'withinMs'=>$within];}return $out;
    }
    public static function trace(mixed $raw,int $duration): array
    {
        $out=[];$bytes=0;$previous=-1;foreach(SchemaValue::list($raw,10000,'lab.trace') as $e){$time=SchemaValue::integer($e['atMs']??null,0,$duration,'lab.atMs');if($time<$previous)throw new InvalidArgumentException('통신 기록의 시간 순서가 올바르지 않습니다.');$previous=$time;$value=SchemaValue::string($e['value']??null,4096,'lab.value',true);$bytes+=strlen($value);if($bytes>65536)throw new InvalidArgumentException('통신 기록이 너무 큽니다.');$out[]=['atMs'=>$time,'channel'=>SchemaValue::oneOf($e['channel']??null,['serial','display','radio','spi','eeprom'],'lab.channel'),'value'=>$value];}return $out;
    }
    public static function verdicts(mixed $raw,array $expected,bool $error): array
    {
        $raw=SchemaValue::list($raw,64,'lab.results');if(count($raw)!==count($expected))throw new InvalidArgumentException('통신 검사 결과가 누락되었습니다.');$out=[];foreach($expected as $i=>$contract){$r=$raw[$i];foreach($contract as $k=>$v)if(($r[$k]??null)!==$v)throw new InvalidArgumentException('통신 검사 결과의 조건이 다릅니다.');$passed=SchemaValue::boolean($r['passed']??null,'lab.passed');if($error&&$passed)throw new InvalidArgumentException('실행 오류를 통과 처리할 수 없습니다.');$out[]=$contract+['passed'=>$passed];}return $out;
    }
}
