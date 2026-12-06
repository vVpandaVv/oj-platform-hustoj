<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Ai;

use DomainException;

/** Callers authorize and snapshot evidence before this service; no persistence or approvals here. */
final class AssessmentAiExecutor
{
    private ?\Closure $actorGuard=null;
    public function __construct(private readonly AiTaskRouter $router) {}

    public function setActorAccessGuard(callable $guard):void
    {
        if ($this->actorGuard!==null) { throw new \LogicException('Assessment AI actor guard already attached.'); }
        $this->actorGuard=\Closure::fromCallable($guard);
    }

    public function routing(string $task): array
    {
        if(!AssessmentAiTasks::supports($task)||!$this->router instanceof DestinationGuardedAiTaskRouter){throw new DomainException('평가 AI 전송 대상을 확인할 수 없습니다.');}
        if($this->actorGuard){($this->actorGuard)();}
        return $this->router->routingDestination($this->router->snapshot($task,true));
    }

    public function generate(string $task, array $authorizedEvidence, ?callable $authorize = null): array
    {
        if (!AssessmentAiTasks::supports($task)) { throw new DomainException('지원하지 않는 평가 AI 작업입니다.'); }
        if (!$authorizedEvidence) { throw new DomainException('평가 AI 작업에 확인된 근거가 필요합니다.'); }
        if ($this->actorGuard) { ($this->actorGuard)(); }
        if (!$this->router->canRoute($task, true)) { throw new DomainException('평가 AI 연결이 설정되지 않았거나 제출 자료 전송이 허용되지 않았습니다. 교사 직접 작성을 이용하거나 AI 연결 설정을 확인하세요.'); }
        $hash = AssessmentAiTasks::sourceHash($authorizedEvidence);
        $assignment=$this->router->snapshot($task,true);
        $request = new AiTaskRequest($task, 'assessment-ai-v1', [
            'evidence'=>$authorizedEvidence, 'source_hash'=>$hash, 'output_contract'=>AssessmentAiTasks::contract($task),
        ]);
        if($authorize!==null){
            if(!$this->router instanceof DestinationGuardedAiTaskRouter){throw new AiDestinationDenied('이 AI 연결은 원본의 전송 동의 검증을 지원하지 않습니다.');}
            $response=$this->router->executeGuarded($assignment,$request,$authorize);
        }else{$response=$this->router->execute($assignment,$request);}
        if ($this->actorGuard) { ($this->actorGuard)(); }
        return ['output'=>AssessmentAiTasks::validate($task,$response->output(),$authorizedEvidence),
            'engine'=>$response->providerKey(),'model'=>$response->modelKey(),'profile'=>$response->profileKey(),
            'profileFingerprint'=>$response->profileFingerprint(),'sourceHash'=>$hash,'approved'=>false];
    }
}
