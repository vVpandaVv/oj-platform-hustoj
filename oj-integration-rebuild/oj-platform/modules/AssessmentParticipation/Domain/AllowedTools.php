<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain;
use DomainException;

final class AllowedTools
{
    public static function origin(mixed $value):string
    {
        if(in_array($value,['self','null'],true)){return $value;}
        if(!is_string($value)||strlen($value)>255||!filter_var($value,FILTER_VALIDATE_URL)){throw new DomainException('도구의 정확한 출처를 확인하세요.',400);}$p=parse_url($value);
        if(($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||!in_array($p['path']??'',['','/'],true)){throw new DomainException('도구 출처에는 경로·인증값을 넣을 수 없습니다.',400);}return rtrim($value,'/');
    }
    public static function normalize(mixed $tools,array $resources):array
    {
        if(!is_array($tools)||!array_is_list($tools)||count($tools)>10){throw new DomainException('필수 도구 연결 목록을 확인하세요.',400);}$out=[];
        foreach($tools as$t){if(!is_array($t)){throw new DomainException('도구 연결을 확인하세요.',400);}$r=Context::resource($t['resource']??[]);if(!in_array($r,$resources,true)){throw new DomainException('현재 평가에 허용한 자료의 도구만 연결할 수 있습니다.',403);}$out[]=['resource'=>$r,'origin'=>self::origin($t['origin']??null),'label'=>is_string($t['label']??null)?mb_substr($t['label'],0,120):'평가 도구'];}return $out;
    }
    public static function observation(mixed $value,array $tools):?array
    {
        if($value===null){return null;}if(!is_array($value)){throw new DomainException('도구 관측을 확인하세요.',400);}$r=Context::resource($value['resource']??[]);$origin=self::origin($value['origin']??null);
        foreach($tools as$t){if($t['resource']===$r&&$t['origin']===$origin){return ['resource'=>$r,'origin'=>$origin];}}throw new DomainException('허용하지 않은 도구의 관측입니다.',403);
    }
}
