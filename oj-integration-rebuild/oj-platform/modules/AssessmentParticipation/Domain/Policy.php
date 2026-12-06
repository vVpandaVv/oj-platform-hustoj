<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain;
use DomainException;

final class Policy
{
    public static function defaults():array{return ['version'=>1,'monitoring'=>true,'access'=>'selected','resources'=>[],'aiHelp'=>false,'fullscreen'=>'optional','restrictionExpiresAt'=>null];}
    public static function normalize(array $value):array
    {
        if(array_diff(array_keys($value),array_keys(self::defaults()))){throw new DomainException('알 수 없는 참여 설정입니다.',400);}
        $p=$value+self::defaults();
        if($p['version']!==1||!is_bool($p['monitoring'])||!is_bool($p['aiHelp'])||!in_array($p['access'],['unrestricted','required','selected'],true)||!in_array($p['fullscreen'],['off','optional','required'],true)||!is_array($p['resources'])||!array_is_list($p['resources'])||count($p['resources'])>50){throw new DomainException('평가 참여 설정을 확인하세요.',400);}
        $resources=[];foreach($p['resources']as$r){if(!is_array($r)){throw new DomainException('허용 자료를 확인하세요.',400);}$r=Context::resource($r);$resources[Context::key($r)]=$r;}$p['resources']=array_values($resources);
        if($p['access']!=='selected'&&$p['resources']){throw new DomainException('선택 자료 모드에서 자료를 지정하세요.',400);}
        if($p['restrictionExpiresAt']!==null){$p['restrictionExpiresAt']=self::stamp(self::epoch($p['restrictionExpiresAt']));}
        return $p;
    }
    public static function epoch(mixed $value):int
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$value)){throw new DomainException('시간대가 명시된 참여 규칙 적용 기한을 확인하세요.',400);}
        try{$date=new \DateTimeImmutable($value);$errors=\DateTimeImmutable::getLastErrors();if($errors!==false&&($errors['warning_count']||$errors['error_count'])){throw new \InvalidArgumentException();}$time=$date->getTimestamp();}catch(\Throwable){throw new DomainException('기한이 유효하지 않습니다.',400);}return $time;
    }
    public static function stamp(int $time):string{return gmdate('Y-m-d\TH:i:s\Z',$time);}
}
