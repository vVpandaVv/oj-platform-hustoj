<?php
declare(strict_types=1);
namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1;
use OJ\EssayInterview\Core\Plugin;

/** Original assignment/target permissions protect the embedded document client. */
final class WorkflowCommands
{
    public static function gateway(): AddonAssessmentWorkflowCommandGatewayV1
    {
        $runtime=Plugin::runtime();
        if(!$runtime||!method_exists($runtime,'assessmentWorkflow'))throw new \DomainException('공개 문서 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=$runtime->assessmentWorkflow();
        if(!$gateway instanceof AddonAssessmentWorkflowCommandGatewayV1)throw new \DomainException('공통 평가 Command API 연결을 확인하세요.',503);
        return $gateway;
    }

    public static function teacher(int $actor,int $assignment,int $target,int $student,?array $command): array
    {
        $context=WorkflowPublication::context($assignment,$target,$student);
        $trusted=WorkflowSource::load($actor,$context,'read');
        if(!$trusted['teacher'])throw new \DomainException('교사 평가 권한을 확인하세요.',403);
        $gateway=self::gateway();
        if($command===null)return $gateway->read($actor,$context)+['actor'=>$actor,'clientAssets'=>$gateway->assets()];
        $action=$command['action']??null;
        if(!is_string($action)||$action==='')throw new \DomainException('평가 작업을 선택하세요.');
        foreach($action==='bulk'?($command['payload']['items']??[]):[$command] as $item){
            foreach(['source','evaluation','assignment'] as $key)if(($item['context'][$key]??null)!==$context[$key])throw new \DomainException('현재 논술 배포의 평가 범위를 확인하세요.',403);
            if($action!=='bulk'&&($item['context']['student']??null)!==$student)throw new \DomainException('선택한 학생이 다릅니다.',403);
        }
        if($action==='read')return $gateway->read($actor,$context+array_intersect_key($command,array_flip(['rosterCursor','rosterRevision'])))+['actor'=>$actor,'clientAssets'=>$gateway->assets()];
        if($action==='ai.routing')return $gateway->aiRouting($actor,$context,(string)($command['task']??''));
        if($action==='report.read')return $gateway->reportSnapshot($actor,$context+array_intersect_key($command['context'],['reportRevision'=>true]),(string)($command['version']??'approved'));
        return $gateway->execute($actor,$command);
    }

    public static function student(int $actor,int $assignment,?array $command): array
    {
        $gateway=self::gateway();$row=Store::row($assignment,$actor,false,true);
        if(is_wp_error($row))throw new \DomainException('본인 응시 결과를 확인할 수 없습니다.',403);
        $context=WorkflowPublication::context($assignment,(int)$row['target_id'],$actor);
        if($command===null)return $gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()];
        if(!in_array($command['action']??null,['read','report.read'],true))throw new \DomainException('학생은 공개 결과만 읽을 수 있습니다.',403);
        foreach($context as $key=>$value)if(($command['context'][$key]??null)!==$value)throw new \DomainException('본인 공개 결과의 배포·학생 범위를 확인하세요.',403);
        if($command['action']==='read')return $gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()];
        if(($command['version']??null)!=='published')throw new \DomainException('공개된 보고서만 내려받을 수 있습니다.',403);
        return $gateway->reportSnapshot($actor,$context+array_intersect_key($command['context'],['reportRevision'=>true]),'published');
    }
}
