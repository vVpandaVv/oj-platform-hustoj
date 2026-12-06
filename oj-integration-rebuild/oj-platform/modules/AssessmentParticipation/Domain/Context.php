<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain;
use DomainException;

final class Context
{
    public static function privateWorkspaceRef(array $resource):?string
    {
        if(($resource['source']??null)==='oj-concept-lab'&&($resource['kind']??null)==='design'&&is_string($resource['id']??null)&&preg_match('/^[1-9][0-9]*$/D',$resource['id'])){return 'design:'.$resource['id'];}
        if(in_array($resource['source']??null,['oj-logic-lab','oj-os-lab','oj-network-lab'],true)&&($resource['kind']??null)==='workspace'&&is_string($resource['id']??null)&&preg_match('/^(?:design|project):/',$resource['id'])){return $resource['id'];}return null;
    }
    public static function scope(array $value): array
    {
        $out=[];
        if(!is_string($value['source']??null)||!preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D',$value['source'])){throw new DomainException('참여 제공자를 확인하세요.',400);}
        $out['source']=$value['source'];
        foreach(['assignment','deployment']as$key){$id=$value[$key]??null;if(!is_int($id)&&!is_string($id)){throw new DomainException('원본 평가·배포 식별자를 확인하세요.',400);}if((is_string($id)&&($id===''||strlen($id)>191||preg_match('//u',$id)!==1||preg_match('/[\x00-\x1f\x7f]/',$id)))||(is_int($id)&&$id<0)){throw new DomainException('원본 식별자 형식을 확인하세요.',400);}$out[$key]=$id;}
        return $out;
    }
    public static function native(array $value): array
    {
        $out=self::scope($value);$student=$value['student']??null;$attempt=$value['attempt']??null;
        if(!is_int($student)||$student<1||(!is_int($attempt)&&!is_string($attempt))||(is_int($attempt)&&$attempt<0)||(is_string($attempt)&&($attempt===''||strlen($attempt)>191||preg_match('//u',$attempt)!==1||preg_match('/[\x00-\x1f\x7f]/',$attempt)))){throw new DomainException('본인 응시 회차를 확인하세요.',400);}
        return $out+['student'=>$student,'attempt'=>$attempt];
    }
    public static function key(array $context): string {return hash('sha256',json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
    public static function requestId(string $id): string {if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,159}$/D',$id)){throw new DomainException('재시도 요청 식별자를 확인하세요.',400);}return $id;}
    public static function resource(array $value): array
    {
        $source=$value['source']??null;$kind=$value['kind']??null;$id=$value['id']??null;$revision=$value['revision']??null;$ops=$value['operations']??null;
        if(!is_string($source)||!preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D',$source)||!is_string($kind)||!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D',$kind)
            ||(!is_int($id)&&!is_string($id))||(is_string($id)&&($id===''||strlen($id)>191||preg_match('//u',$id)!==1||preg_match('/[\x00-\x1f\x7f]/',$id)))
            ||!is_string($revision)||$revision===''||strlen($revision)>191||!is_array($ops)||!array_is_list($ops)||!$ops||count($ops)>20){throw new DomainException('허용 자료·도구의 원본과 판을 확인하세요.',400);}
        foreach($ops as$op){if(!is_string($op)||!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D',$op)){throw new DomainException('자료 작업 종류를 확인하세요.',400);}}
        return ['source'=>$source,'kind'=>$kind,'id'=>$id,'revision'=>$revision,'operations'=>array_values(array_unique($ops))];
    }
}
