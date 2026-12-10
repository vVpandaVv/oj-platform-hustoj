<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Infrastructure\Assessment;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentSourceReader;
use CodingPanda\OjPlatform\Modules\Groups\Contract\StudentAssessmentVisibility;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Ai\AssessmentAiTasks;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use DomainException;
use Throwable;

/** Numeric, authorized snapshots; never parse gradebook display strings. */
final class WorkspaceAssessmentSourceReader implements AssessmentSourceReader, StudentAssessmentVisibility
{
    public function __construct(private readonly WorkspaceCatalog $workspace, private readonly GroupContextAccess $groups,
        private readonly CurrentAccountProvider $accounts, private readonly FeatureFlags $features,
        private readonly ?\Closure $classResults = null, private readonly ?\Closure $workflowResults = null,
        private readonly ?\Closure $quizResults = null,
        private readonly ?\Closure $nativeStudentVisibility = null) {}

    public function assertStudentVisible(int $actor, int $group, array $records): void
    {
        $account = $this->accounts->current();
        $context = $this->groups->findById($group);
        if ($actor < 1 || $account->identity()?->userId() !== $actor || $account->profile()?->userId() !== $actor || !$account->isActive()
            || $account->mustChangePassword() || !$this->features->isEnabled('groups')
            || !$context || !$context->isEnabled() || $context->isDeleted()
            || !$this->groups->isActiveMember($group, $actor)) {
            throw new DomainException('현재 그룹의 본인 보고서만 확인할 수 있습니다.', 403);
        }
        $seen = [];
        foreach ($records as $record) {
            if (!is_array($record) || ($record['studentId'] ?? null) !== $actor
                || !is_string($record['provider'] ?? null) || !is_string($record['ref'] ?? null)) {
                throw new DomainException('보고서의 원본 평가 범위를 확인할 수 없습니다.', 403);
            }
            $provider = $record['provider'];
            if ($provider === 'core-manual') { continue; } // The manual ledger checks its own lifecycle separately.
            $key = $provider.'|'.$record['ref'];
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $visible = false;
            try {
                if (str_starts_with($provider, 'core-')) {
                    $visible = $this->nativeStudentVisibility !== null
                        && ($this->nativeStudentVisibility)($actor, $group, $record) === true;
                } else {
                    $rows = $this->workspace->query($provider, ['scope'=>'resolve', 'actor_id'=>$actor,
                        'teacher'=>false, 'class_id'=>0, 'group_ids'=>[$group], 'ref'=>$record['ref'], 'limit'=>1, 'offset'=>0]);
                    foreach ($rows as $row) {
                        if (($row['ref'] ?? null) === $record['ref'] && ($row['group_id'] ?? null) === $group) {
                            $visible = true;
                            break;
                        }
                    }
                }
            } catch (Throwable) { $visible = false; }
            if (!$visible) { throw new DomainException('보관되었거나 현재 열람할 수 없는 평가가 포함된 보고서입니다.', 404); }
        }
    }

    public function group(int $actor, int $group, array $selection): array
    {
        $account = $this->accounts->current();
        $context = $this->groups->findById($group);
        if ($actor<1 || $account->identity()?->userId()!==$actor || $account->profile()?->userId()!==$actor
            || !$account->isActive() || $account->mustChangePassword() || !$this->features->isEnabled('groups')
            || !$context || !$context->isEnabled() || $context->isDeleted() || !$this->groups->canManage($actor,$context)) {
            throw new DomainException('담당 그룹의 평가 자료만 조회할 수 있습니다.');
        }
        $roster = array_fill_keys($this->groups->activeLearnerUserIds($group),true);
        $providers = $this->workspace->providers(true,true);
        unset($providers['core-classes']);
        if ($this->classResults && $this->features->isEnabled('classes')) { $providers['core-classes']='수업 문제 풀이'; }
        if ($this->quizResults && $this->features->isEnabled('quizzes')) { $providers['core-quizzes']='일반 문제 평가'; }
        $result = ['complete'=>true,'issues'=>[],'records'=>[],'statuses'=>[],'providers'=>$providers];
        $requested = $selection['providers']??array_keys($providers);
        if (!is_array($requested) || !array_is_list($requested) || array_filter($requested,static fn($p): bool => !is_string($p))) {
            throw new DomainException('보고서의 평가 도구 선택이 올바르지 않습니다.');
        }
        foreach (array_diff($requested,array_keys($providers)) as $missing) { $result['issues'][]='평가 도구를 조회할 수 없습니다: '.$missing; }
        $seen = [];
        foreach (array_intersect_key($providers,array_fill_keys($requested,true)) as $provider=>$label) {
            try {
                $offset=0; $previous=null;
                do {
                    $query=['scope'=>'assessments','actor_id'=>$actor,'teacher'=>true,'class_id'=>0,'group_ids'=>[$group],
                        'ref'=>'','offset'=>$offset,'limit'=>100];
                    $consumed=null;
                    $batch = match ($provider) {
                        'core-classes' => ($this->classResults)($query,$consumed),
                        'core-workflow' => ($this->workflowResults)($query,$consumed),
                        'core-quizzes' => ($this->quizResults)($query,$consumed),
                        default => $this->workspace->query($provider,$query,$consumed),
                    };
                    if (!is_array($batch) || !array_is_list($batch) || !is_int($consumed) || $consumed<count($batch) || $consumed>100) {
                        throw new DomainException('평가 제공자의 페이지 정보가 올바르지 않습니다.');
                    }
                    $digest=AssessmentAiTasks::sourceHash($batch);
                    if ($consumed===100 && $batch!==[] && $previous===$digest) { throw new DomainException('평가 조회 페이지가 진행되지 않습니다.'); }
                    $previous=$batch!==[]?$digest:null;
                    foreach ($batch as $row) {
                        if (!is_array($row) || ($row['group_id']??null)!==$group || !isset($roster[$row['student_id']??0])) { continue; }
                        if ((!isset($selection['students']) || in_array($row['student_id'],$selection['students'],true))
                            && (!isset($selection['refs']) || in_array($row['ref']??'',$selection['refs'],true))) {
                            $result['statuses'][]=['provider'=>$provider,'ref'=>$row['ref']??'','studentId'=>$row['student_id'],'state'=>$row['state']??'unavailable'];
                        }
                        if (!in_array($row['state']??null,['confirmed','published'],true)) { continue; }
                        if (!$this->selected($row,$selection)) { continue; }
                        $record=$this->record($provider,$row);
                        $key=$record['provider'].'|'.$record['ref'].'|'.$record['studentId'];
                        if (isset($seen[$key])) {
                            if ($seen[$key]!==$record['sourceHash']) { throw new DomainException('동일 평가에 서로 다른 결과가 있습니다.'); }
                            continue;
                        }
                        $seen[$key]=$record['sourceHash'];
                        $result['records'][]=$record;
                    }
                    $offset+=$consumed;
                    if ($offset>=250000 && $consumed===100) { throw new DomainException('보고서 조회 범위가 너무 큽니다. 평가 도구나 기간을 나누어 생성하세요.'); }
                } while ($consumed===100);
            } catch (Throwable) {
                $result['issues'][]=$label.'의 평가 자료를 모두 확인하지 못했습니다. 다시 조회하거나 선택 범위를 줄이세요.';
            }
        }
        if ($this->workflowResults && $this->features->isEnabled('assessment_workflow')) {
            $this->mergeWorkflow($result,$actor,$group,$selection,$requested,$roster);
        }
        $result['complete']=$result['issues']===[];
        $statuses=[];
        foreach ($result['statuses'] as $status) { $statuses[$status['provider'].'|'.$status['ref'].'|'.$status['studentId']]=$status; }
        $result['statuses']=array_values($statuses);
        usort($result['records'],static fn(array $a,array $b): int => [$a['studentId'],$a['provider'],$a['ref']]<=>[$b['studentId'],$b['provider'],$b['ref']]);
        return $result;
    }

    private function mergeWorkflow(array &$result,int $actor,int $group,array $selection,array $providers,array $roster): void
    {
        try {
            $index=[];
            foreach ($result['records'] as $i=>$record) { $index[$record['provider'].'|'.$record['ref'].'|'.$record['studentId']]=$i; }
            $offset=0; $previous=null;
            do {
                $consumed=null;
                $rows=($this->workflowResults)(['actor_id'=>$actor,'teacher'=>true,'group_ids'=>[$group],
                    'source_ids'=>$providers,'limit'=>100,'offset'=>$offset],$consumed);
                if (!is_array($rows) || !is_int($consumed) || $consumed<count($rows) || $consumed>100) { throw new DomainException('공통 평가 조회가 올바르지 않습니다.'); }
                $digest=AssessmentAiTasks::sourceHash($rows);
                if ($consumed===100 && $rows!==[] && $previous===$digest) { throw new DomainException('공통 평가 조회가 진행되지 않습니다.'); }
                $previous=$rows!==[]?$digest:null;
                foreach ($rows as $row) {
                    $provider=$row['provider_id']??null;
                    if (!is_string($provider) || !in_array($provider,$providers,true) || ($row['group_id']??null)!==$group
                        || !isset($roster[$row['student_id']??0]) || !$this->selected($row,$selection)) { continue; }
                    $record=$this->record($provider,$row);
                    $key=$provider.'|'.$record['ref'].'|'.$record['studentId'];
                    if (isset($index[$key])) {
                        $old=$result['records'][$index[$key]];
                        if (($row['workflow_mode']??'')==='native') {
                            if ($old['total']!=$record['total'] || $old['maximum']!=$record['maximum']) { throw new DomainException('원본 확정 점수와 문서의 근거 판이 다릅니다.'); }
                            // Keep source-owned numeric values; merge only current, approved documents.
                            foreach (['feedback','note'] as $field) { if (array_key_exists($field,$record)) { $old[$field]=$record[$field]; } }
                            $old['version']['workflow']=$row['workflow_revision'];
                            $old['sourceHash']=AssessmentAiTasks::sourceHash([$old['sourceHash'],$record['sourceHash']]);
                            $result['records'][$index[$key]]=$old;
                        } else { $result['records'][$index[$key]]=$record; }
                    } else { $index[$key]=count($result['records']); $result['records'][]=$record; }
                    $result['statuses'][]=['provider'=>$provider,'ref'=>$record['ref'],'studentId'=>$record['studentId'],'state'=>$record['state']];
                }
                $offset+=$consumed;
                if ($offset>=250000 && $consumed===100) { throw new DomainException('공통 평가 조회 범위가 너무 큽니다.'); }
            } while ($consumed===100);
        } catch (Throwable) {
            $result['issues'][]='공통 평가의 확정 점수·승인 문서를 모두 확인하지 못했습니다. 원본 판과 권한을 확인하세요.';
        }
    }

    private function selected(array $row,array $selection): bool
    {
        if (isset($selection['students']) && (!is_array($selection['students']) || !in_array($row['student_id'],$selection['students'],true))) { return false; }
        if (isset($selection['refs']) && (!is_array($selection['refs']) || !in_array($row['ref']??'',$selection['refs'],true))) { return false; }
        foreach (['from','to'] as $key) {
            if (!isset($selection[$key]) || $selection[$key]==='') { continue; }
            if (!is_string($selection[$key]) || preg_match('/^\d{4}-\d{2}-\d{2}$/D',$selection[$key])!==1) { throw new DomainException('보고서 기간이 올바르지 않습니다.'); }
            $date=substr((string)($row['occurred_at']??''),0,10);
            if ($date==='') { throw new DomainException('평가 일자를 확인할 수 없습니다.'); }
            if (($key==='from' && $date<$selection[$key]) || ($key==='to' && $date>$selection[$key])) { return false; }
        }
        return true;
    }

    private function record(string $provider,array $row): array
    {
        $total=$row['score']??null; $maximum=$row['max_score']??null;
        if (($total!==null && !self::number($total)) || ($maximum!==null && (!self::number($maximum) || $maximum<=0))
            || ($total!==null && ($maximum===null || $total<0 || $total>$maximum)) || !is_string($row['ref']??null)
            || !is_string($row['title']??null) || !is_string($row['url']??null) || !str_starts_with($row['url'],'/') || str_starts_with($row['url'],'//')) {
            throw new DomainException('평가 점수 또는 출처가 올바르지 않습니다.');
        }
        $rubric=[];
        foreach ($row['rubric']??[] as $criterion) {
            if (!is_array($criterion) || !is_string($criterion['label']??null)) { throw new DomainException('루브릭 근거가 올바르지 않습니다.'); }
            $score=$criterion['score']??null; $max=$criterion['max_score']??null;
            if (($score!==null && (!self::number($score) || $score<0)) || ($max!==null && (!self::number($max) || $max<0))
                || ($score!==null && ($max===null || $score>$max))) { throw new DomainException('루브릭 점수 범위가 올바르지 않습니다.'); }
            $rubric[]=['label'=>$criterion['label'],'score'=>$score,'maximum'=>$max];
        }
        $record=['provider'=>$provider,'ref'=>$row['ref'],'studentId'=>$row['student_id'],'title'=>$row['title'],'state'=>$row['state'],
            'version'=>['assessment'=>$row['assessment_version']??null,'submission'=>$row['submission_version']??null],
            'total'=>$total,'maximum'=>$maximum,'rubric'=>$rubric,'sourceUrl'=>$row['url'],'occurredAt'=>$row['occurred_at']??null];
        foreach (['approved_feedback'=>'feedback','approved_note'=>'note'] as $source=>$target) {
            if (isset($row[$source]) && (is_string($row[$source]) || is_array($row[$source]))) { $record[$target]=$row[$source]; }
        }
        $record['sourceHash']=AssessmentAiTasks::sourceHash($record+['providerHash'=>$row['source_hash']??null]);
        return $record;
    }

    private static function number(mixed $value): bool
    {
        return (is_int($value)||is_float($value)) && is_finite((float)$value);
    }
}
