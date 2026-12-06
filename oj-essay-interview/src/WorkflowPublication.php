<?php
declare(strict_types=1);
namespace OJ\EssayInterview;

use OJ\EssayInterview\Core\Plugin;

/** Read the explicit central publication, never a teacher draft or an AI proposal. */
final class WorkflowPublication {
    public static function context(int $assignment,int $target,int $student): array {
        return ['source'=>'oj-essay-interview','evaluation'=>'essay.target:'.$target,'assignment'=>'essay.design:'.$assignment,'student'=>$student];
    }
    public static function one(array $row,int $actor): ?array {
        if(!class_exists(Plugin::class))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=Plugin::runtime();
        if(!$gateway || !method_exists($gateway,'assessmentWorkflow'))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=$gateway->assessmentWorkflow();if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1)throw new \DomainException('공개 결과 API 연결을 확인하세요.',503);
        $context=self::context((int)$row['assignment_id'],(int)$row['target_id'],$actor);$result=$gateway->publishedResult($actor,$context);if(!is_bool($result['publicationManaged']??null))throw new \DomainException('공개 관리 상태를 확인하세요.',503);return $result+['context'=>$context];
    }
    public static function many(int $actor,array $contexts): array {
        if(!$contexts)return [];
        if(!class_exists(Plugin::class))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $runtime=Plugin::runtime();if(!$runtime || !method_exists($runtime,'assessmentWorkflow'))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=$runtime->assessmentWorkflow();
        if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1)throw new \DomainException('공개 결과 일괄 조회 API 연결을 확인하세요.',503);
        $rows=$gateway->publishedResults($actor,$contexts);if(count($rows)!==count($contexts))throw new \RuntimeException('공개 결과 범위가 다릅니다.');
        $out=[];foreach($rows as $i=>$row){if(($row['context']??null)!==$contexts[$i]||!is_bool($row['publicationManaged']??null))throw new \RuntimeException('공개 결과 학생·배포가 다릅니다.');$out[$contexts[$i]['evaluation']]=$row;}return $out;
    }
    public static function grade(?array $snapshot): ?array {
        if(!$snapshot)return null;
        $fields=$snapshot['fields']??[];$grade=['items'=>[],'feedbackShared'=>in_array('feedback',$fields,true),'feedbackApproved'=>in_array('feedback',$fields,true),'summary'=>null];
        if(in_array('score',$fields,true)&&isset($snapshot['score'])){$grade['total']=$snapshot['score']['total'];$grade['max']=$snapshot['score']['maximum'];}
        if(in_array('rubric',$fields,true)){foreach($snapshot['rubric']??[] as $i){$grade['items'][]=['label'=>$i['title']??$i['label']??$i['id']??'평가 항목','score'=>$i['score']??null,'max'=>$i['maximum']??$i['max']??null,'evidence'=>$i['evidence']??'','reason'=>$i['reason']??'']+array_intersect_key($i,array_flip(['assessmentState','evidenceStatus','baseScoreApplied','baseScoreReason']));}}
        if(in_array('feedback',$fields,true)&&isset($snapshot['feedback'])){$f=$snapshot['feedback'];$data=$f['data']??[];$grade['summary']=['feedback'=>$data['feedback']??$f['body']??'','strengths'=>$data['strengths']??'','nextSteps'=>$data['nextSteps']??$data['next']??'','overall'=>$data['overall']??''];}
        if(in_array('note',$fields,true)&&isset($snapshot['note']))$grade['note']=$snapshot['note']['body'];
        if(in_array('report',$fields,true)&&isset($snapshot['report']))$grade['report']=$snapshot['report']['body'];
        return $grade;
    }
}
