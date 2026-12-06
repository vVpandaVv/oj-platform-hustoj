<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Shared\Ai\AssessmentAiTasks;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading;
use DomainException;

/** Re-authorize each stored context; a database row alone never establishes group membership. */
final class WorkflowAssessmentRows
{
    public function __construct(private readonly ApplicationDatabase $database,private readonly WorkflowService $workflow,
        private readonly GroupContextAccess $groups) {}

    public function query(array $query,?int &$consumed=null): array
    {
        $actor=(int)($query['actor_id']??0); $ids=$query['group_ids']??[];
        if ($actor<1 || ($query['teacher']??false)!==true || count($ids)!==1) { throw new DomainException('담당 그룹의 평가 자료만 조회할 수 있습니다.'); }
        $group=$this->groups->findById((int)$ids[0]);
        if (!$group || !$group->isEnabled() || $group->isDeleted() || !$this->groups->canManage($actor,$group)) { throw new DomainException('담당 그룹의 평가 자료만 조회할 수 있습니다.'); }
        $roster=$this->groups->activeLearnerUserIds($group->id());
        $consumed=0; if (!$roster) { return []; }
        $placeholders=implode(',',array_fill(0,count($roster),'%d'));
        $limit=max(1,min(100,(int)($query['limit']??100))); $offset=max(0,(int)($query['offset']??0));
        $stored=$this->database->rows('SELECT context_key,state_json FROM assessment_workflow_records WHERE student_id IN ('.$placeholders.') ORDER BY context_key LIMIT %d OFFSET %d',array_merge($roster,[$limit,$offset]));
        $consumed=count($stored); $rows=[];
        foreach ($stored as $row) {
            $context=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR)['context']??null;
            if (!is_array($context) || ($context['student']??0)<1) { throw new DomainException('저장된 평가 문맥이 올바르지 않습니다.'); }
            if (isset($query['source_ids']) && !in_array($context['source'],$query['source_ids'],true)) { continue; }
            $view=$this->workflow->read($actor,$context); $source=$view['source']??null;
            if (!$source || !($source['teacher']??false)) { throw new DomainException('평가 근거 조회 권한이 바뀌었습니다.'); }
            if (!in_array($group->id(),$source['metadata']['groupIds']??[],true)) { continue; }
            $confirmed=$view['confirmedGrade']??null;
            if (!$confirmed || ($view['stale']??false)) { continue; }
            $grade=$confirmed['grade'];
            $ref=$source['metadata']['canonicalRefs'][$group->id()]??$source['metadata']['canonicalRef']??null;
            if (!is_string($ref) || preg_match('/^[A-Za-z0-9._:-]{1,160}$/D',$ref)!==1) { throw new DomainException('평가의 원본 연결 식별자를 확인할 수 없습니다.'); }
            $published=$view['publication']??null;
            $currentPublication=$published && ($published['gradeRevision']??null)===$confirmed['revision']
                && ($published['sourceRevision']??null)===$source['sourceRevision'] && ($published['rubricRevision']??null)===$source['rubricRevision'];
            $rubric=[];
            foreach ($grade['items']??[] as $criterion) { $rubric[]=['label'=>$criterion['title']??$criterion['id'],
                'score'=>isset($criterion['score'])?RubricGrading::number(RubricGrading::units($criterion['score'])):null,
                'max_score'=>RubricGrading::number(RubricGrading::units($criterion['maximum']))]; }
            $record=['provider_id'=>$context['source'],'ref'=>$ref,'student_id'=>$context['student'],'group_id'=>$group->id(),
                'title'=>(string)($source['metadata']['title']??$ref),'state'=>$currentPublication?'published':'confirmed',
                'score'=>RubricGrading::number(RubricGrading::units($grade['total'])),'max_score'=>RubricGrading::number(RubricGrading::units($grade['maximum'],'만점',true)),
                'rubric'=>$rubric,'assessment_version'=>$source['rubricRevision'],'submission_version'=>$source['sourceRevision'],
                'url'=>(string)($source['metadata']['sourceUrl']??'/oj-console/assessments/workbench?'.http_build_query($context)),
                'occurred_at'=>$confirmed['at']??null,'workflow_mode'=>$source['gradingMode'],'workflow_revision'=>$view['revision']];
            foreach (['feedback','note'] as $kind) {
                $approved=$view['outputs'][$kind]['approved']??null;
                if ($approved && $approved['gradeRevision']===$confirmed['revision']
                    && $approved['basis']['sourceRevision']===$source['sourceRevision'] && $approved['basis']['rubricRevision']===$source['rubricRevision']) {
                    $record['approved_'.$kind]=$approved['body'];
                }
            }
            if ($record['occurred_at']===null) { unset($record['occurred_at']); }
            $record['source_hash']=AssessmentAiTasks::sourceHash($record);
            $rows[]=$record;
        }
        return $rows;
    }
}
