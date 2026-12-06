<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading;
use CodingPanda\OjPlatform\Shared\Ai\AssessmentAiTasks;
use DomainException;

final class AddonAssessmentWorkflowGateway implements AddonAssessmentWorkflowCommandGatewayV1
{
    public function __construct(private readonly string $source,private readonly ?WorkflowService $workflow=null,
        private readonly array $assetUrls=[]) {}

    public function assets():array
    {
        $urls=[];
        foreach ($this->assetUrls as $key=>$value) { $urls[$key]=$value instanceof \Closure?$value():$value; }
        return $urls;
    }

    public function read(int $actor,array $context):array
    {
        $this->assertSource($context['context']??$context);
        return $this->workflow->read($actor,$context);
    }

    public function execute(int $actor,array $command):array
    {
        if (($command['action']??null)==='bulk') {
            $items=$command['payload']['items']??null;
            if (!is_array($items)||!array_is_list($items)||!$items||count($items)>100) {
                throw new DomainException('이 도구의 학생을 1~100명 선택하세요.');
            }
            foreach ($items as $item) { $this->assertSource(is_array($item)?($item['context']??[]):[]); }
        } else { $this->assertSource($command['context']??$command); }
        return $this->workflow->execute($actor,$command);
    }

    public function reportSnapshot(int $actor,array $context,string $version='approved'):array
    {
        $this->assertSource($context);
        return $this->workflow->reportSnapshot($actor,$context,$version);
    }

    public function aiRouting(int $actor,array $context,string $task):array
    {
        $this->assertSource($context);
        return $this->workflow->aiRouting($actor,$context,$task);
    }

    private function assertSource(mixed $context):void
    {
        if (!$this->workflow||!is_array($context)||($context['source']??null)!==$this->source) {
            throw new DomainException('이 도구의 평가 자료만 처리할 수 있습니다.',403);
        }
        WorkflowService::context($context);
    }

    public function publishedResult(int $actor,array $context):array
    {
        if (!$this->workflow || ($context['source']??null)!==$this->source || (int)($context['student']??0)<1) {
            throw new DomainException('이 도구에서 선택한 학생의 공개 결과만 확인할 수 있습니다.');
        }
        $view=$this->workflow->read($actor,$context);
        $publication=is_array($view['publication']??null)?$view['publication']:null;
        return ['publicationManaged'=>($view['publicationManaged']??false)===true,
            'publication'=>$publication,'published'=>$publication!==null];
    }

    public function publishedResults(int $actor,array $contexts):array
    {
        if(!$this->workflow){throw new DomainException('평가 공개 결과 저장소를 확인하세요.');}
        foreach($contexts as $context){if(!is_array($context)||($context['source']??null)!==$this->source){throw new DomainException('이 도구의 공개 결과만 조회할 수 있습니다.',403);}}
        return $this->workflow->publishedResults($actor,$contexts);
    }

    public function deploymentSnapshot(int $actor,array $designContext):array
    {
        if (!$this->workflow || ($designContext['source']??null)!==$this->source || (int)($designContext['student']??-1)!==0) {
            throw new DomainException('이 도구의 평가 설계만 배포에 연결할 수 있습니다.');
        }
        $view=$this->workflow->read($actor,$designContext); $source=$view['source']??null;
        if (!$source || !($source['teacher']??false)) { throw new DomainException('평가 설계 배포 권한이 없습니다.'); }
        $rubric=RubricGrading::definition($source['rubric']);
        $review=$view['taskReview']??null;
        if (!$review || !($review['confirmed']??false) || ($review['basis']['sourceRevision']??null)!==$source['sourceRevision']
            || ($review['basis']['rubricRevision']??null)!==$source['rubricRevision']) {
            throw new DomainException('현재 과제와 루브릭을 검토하고 교사 검토 완료를 저장한 뒤 배포하세요.');
        }
        $snapshot=['schema'=>'ojp.assessment-deployment.v1','context'=>$view['context'],'sourceRevision'=>$source['sourceRevision'],
            'rubricRevision'=>$source['rubricRevision'],'rubric'=>$rubric,'taskReview'=>$review,'designRecordRevision'=>$view['revision']];
        $snapshot['sourceHash']=AssessmentAiTasks::sourceHash($snapshot);
        return $snapshot;
    }
}
