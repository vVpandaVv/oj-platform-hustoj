<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\ParticipationService;
use CodingPanda\OjPlatform\Modules\Problems\Contract\{LearningProblemProvider,ContextLearningProblemProvider,ProblemAccessContext};
use DomainException;

/** Called only after the native chat context factory has authorized the actor and selected content. */
final class ParticipationAiSupport
{
    public function __construct(private readonly ParticipationService $participation,private readonly LearningProblemProvider $problems,private readonly ?\CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionQueryService $submissions=null,private readonly ?\CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway $users=null){}
    public function __invoke(int $actor,?array $context,string $operation):?string
    {
        $partition=$this->participation->studentAiPolicy($actor);if($partition===null||$context===null){return $partition;}
        $id=$context['problem_id']??0;$class=$context['class_id']??0;$contest=$context['contest_id']??0;
        if(!is_int($id)||$id<1||!is_int($class)||$class<0||!is_int($contest)||$contest<0){throw new DomainException('평가 참여 중 일반 AI 도움은 허용된 문제 화면에서만 연결합니다.',403);}
        $nav=$class>0?ProblemAccessContext::class($class):($contest>0?ProblemAccessContext::contest($contest):ProblemAccessContext::general());
        $problem=$this->problems instanceof ContextLearningProblemProvider?$this->problems->findForUserInContext($actor,$id,$nav):$this->problems->findForUser($actor,$id);
        if($problem===null){throw new DomainException('AI 도움에 사용할 문제의 원래 접근 권한을 확인하세요.',403);}
        $navigation=['classId'=>$class,'contestId'=>$contest,'student'=>$context['student']??$actor];$sid=$context['submission_id']??0;
        if($sid>0){$login=$this->users?->findById($actor)?->userLogin();$view=$login===null?null:$this->submissions?->view($actor,$login,new \CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionId($sid));$summary=$view?->summary();if($summary===null||$summary->userLogin()!==$login||$summary->problemId()!==$id||($summary->classId()??0)!==$class||$summary->contestId()!==$contest){throw new DomainException('AI 도움에 연결한 본인 제출 문맥을 다시 확인하세요.',403);}$navigation+=['groupId'=>$summary->groupId()??0,'submission'=>true];}
        return $this->participation->studentAiPolicy($actor,['source'=>'oj-platform','kind'=>'problem','id'=>$id,'revision'=>$problem->contentHash(),'operations'=>['view','submit','result']],$navigation);
    }
}
