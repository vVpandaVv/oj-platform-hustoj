<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;
use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassService,ClassWorkspace};
use DomainException;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Context;

/** Tickets can only be obtained for an actual item already assigned in this learner's class. */
final class ParticipationParentResources
{
    public function __construct(private readonly ClassService $classes,private readonly ClassWorkspace $workspace){}
    public function __invoke(int $actor,array $context,array $resource,int $classId):array
    {
        if(isset($context['student'])&&$context['student']!==$actor){throw new DomainException('본인 자료의 부모 참여를 확인하세요.',403);}
        if(($context['source']??null)==='core-classes'&&($context['assignment']??null)!==$classId){throw new DomainException('원래 수업과 부모 참여 식별자가 다릅니다.',403);}
        $ref=Context::privateWorkspaceRef($resource);if($ref===null){if(($resource['kind']??null)==='workspace'&&is_string($resource['id']??null)){$ref=$resource['id'];}else{throw new DomainException('수업에 배정한 실습 자료가 아닙니다.',403);}}
        $class=$this->classes->findVisible($classId,$actor);$provider=$resource['source'];$included=false;
        foreach($class->workspaceSections()as$section){foreach($section['items']as$item){if(($item['provider']??null)===$provider&&($item['ref']??null)===$ref){$included=true;break 2;}}}
        if(!$included){throw new DomainException('현재 수업에 실제 배정한 자료만 연결할 수 있습니다.',403);}
        $row=$this->workspace->publicMaterials($class,$actor)->resolve($provider,$ref);if($row===null){throw new DomainException('현재 수업 자료를 열 권한이 없습니다.',403);}
        parse_str((string)(parse_url($row['url'],PHP_URL_QUERY)??''),$query);$owner=filter_var($query['lab_owner']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(Context::privateWorkspaceRef($resource)!==null&&$owner===false){throw new DomainException('원래 시작 자료 소유자를 확인할 수 없습니다.',403);}
        return $resource+['classId'=>$classId,'ref'=>$ref,'ownerId'=>$owner===false?null:$owner,'url'=>$row['url'],'parentContext'=>$context+['student'=>$actor]];
    }
}
