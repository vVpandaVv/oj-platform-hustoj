<?php
declare(strict_types=1);

namespace OjPrimm\Application;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1 as Problems;
use DomainException;
use OjPrimm\Generation\LessonSchema;
use OjPrimm\Storage\ManagementStore;
use OjPrimm\Storage\Repository;

final class AssessmentShare
{
    public const KIND = 'primm';
    public function __construct(private Repository $records, private ManagementStore $store, private PlatformAccess $platform) {}

    public function providers(array $providers): array
    {
        $providers['primm'] = ['can_import'=>$this->canImport(...), 'export'=>$this->export(...), 'import'=>$this->import(...),
            'workspace_provider'=>'oj-primm',
            'from_workspace'=>static fn(int $actor,string $ref): ?string => preg_match('/^primm\.(?:activity|design):([1-9]\d*)$/D',$ref,$m)?$m[1]:null,
            'to_workspace'=>static fn(int $actor,array $result): string => 'primm.design:'.$result['ref']];
        return $providers;
    }

    public function canImport(int $actor): bool
    {
        try { $this->check($actor); return true; } catch (DomainException) { return false; }
    }

    private function check(int $actor): void
    {
        $this->platform->assertRole('teach');
        if ($actor !== $this->platform->actorId()) { throw new DomainException('현재 교사 계정을 확인하세요.'); }
    }

    private function design(int $actor, int $id): array
    {
        $this->check($actor);
        $row = $this->records->findActivity($id);
        if (!$row || $row['context_type'] !== 'design' || (int)$row['creator_user_id'] !== $actor) {
            throw new DomainException('내가 가져온 PRIMM 설계를 선택하세요.');
        }
        return $row;
    }

    private static function content(array $row): array
    {
        $target = $row['target_problem_id'] ?? null;
        $support = $row['support_problem_id'] ?? null;
        $kind = $row['support_kind'] ?? 'none';
        if (!is_int($target) || $target < 1 || ($support !== null && (!is_int($support) || $support < 1))
            || !in_array($kind, LessonSchema::KINDS, true)) { throw new DomainException('PRIMM 목표·도움 문제를 확인하세요.'); }
        $lesson = $row['lesson'] ?? null;
        $demo = $row['demo_code'] ?? 'sum';
        if ($lesson !== null) {
            if (!is_array($lesson)) { throw new DomainException('PRIMM 단계 자료를 확인하세요.'); }
            $lesson['verification'] = ['status'=>'not_executed','note'=>LessonSchema::NOTE];
            $lesson = LessonSchema::validateNormalized($lesson, $lesson['language'] ?? '', $kind);
            $demo = 'ai_generated';
        } elseif (!in_array($demo, ['condition','sum'], true) || (($kind !== 'none') !== ($support !== null))) {
            throw new DomainException('수동 활동의 예제와 도움 문제 설정을 확인하세요.');
        }
        $criteria = $row['assessment_criteria'] ?? [];
        if (!is_array($criteria) || !array_is_list($criteria) || count($criteria)>12) { throw new DomainException('관찰 기준을 확인하세요.'); }
        $criteria = array_map(static fn($v)=>LessonSchema::text($v,500,'관찰 기준'),$criteria);
        $ids = $row['criterion_ids'] ?? array_map(static fn(int $i)=>'criterion_'.($i+1),array_keys($criteria));
        if (!is_array($ids) || !array_is_list($ids) || count($ids)!==count($criteria) || count(array_unique($criteria))!==count($criteria)
            || count(array_filter($ids,static fn($v)=>is_string($v)&&preg_match('/^criterion_[a-zA-Z0-9_-]{1,64}$/D',$v)))!==count($ids)
            || count(array_unique($ids))!==count($ids)) { throw new DomainException('관찰 기준 연결을 확인하세요.'); }
        $links = $row['stage_criteria'] ?? [];
        if (!is_array($links) || array_diff(array_keys($links),array_column(PrimmService::STAGES,'key'))) { throw new DomainException('관찰 단계가 올바르지 않습니다.'); }
        foreach ($links as $names) {
            if (!is_array($names) || !array_is_list($names) || count(array_filter($names,'is_string')) !== count($names)
                || array_diff($names,$criteria)) { throw new DomainException('단계별 관찰 기준을 확인하세요.'); }
        }
        $profile = array_intersect_key($row['profile'] ?? [], ClassSettingsService::defaults());
        return ['title'=>LessonSchema::text($row['title'] ?? null,191,'활동 제목'), 'target_problem_id'=>$target,
            'support_problem_id'=>$support,'support_kind'=>$kind, 'demo_code'=>$demo, 'lesson'=>$lesson,
            'assessment_criteria'=>$criteria, 'criterion_ids'=>$ids, 'stage_criteria'=>$links,
            'practice_required'=>(bool)($row['practice_required'] ?? ($lesson !== null)),
            'template_origin'=>(bool)($row['template_origin'] ?? false),'profile'=>ClassSettingsService::normalize($profile)];
    }

    public function export(int $actor, string $ref): array
    {
        $this->check($actor);
        $row = $this->records->findActivity((int)$ref);
        if (!$row || (string)$row['id'] !== $ref) { throw new DomainException('공유할 PRIMM 활동을 찾을 수 없습니다.'); }
        if ($row['context_type'] === 'design') { $this->design($actor,(int)$ref); }
        else { $this->platform->authorize($row['context_type'],$row['context_id'],'assign'); }
        $content = self::content($row);
        $ids = array_values(array_unique(array_filter([$content['target_problem_id'],$content['support_problem_id']])));
        $files = [];
        $problems = Problems::export($actor,$ids,$files);
        return ['title'=>$content['title'],'definition'=>['activity'=>$content,'problems'=>$problems],'files'=>$files];
    }

    public function import(int $actor, array $definition, array $files): array
    {
        $this->check($actor);
        $content = self::content($definition['activity'] ?? []);
        $ids = array_values(array_unique(array_filter([$content['target_problem_id'],$content['support_problem_id']])));
        $map = Problems::restore($actor,$ids,$definition['problems'] ?? [],$files);
        $content['target_problem_id'] = $map[$content['target_problem_id']];
        if ($content['support_problem_id'] !== null) { $content['support_problem_id'] = $map[$content['support_problem_id']]; }
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->store->version(null,$content + ['creator_user_id'=>$actor,'context_type'=>'design','context_id'=>'owner:'.$actor,
            'context_revision'=>0,'status'=>'draft','created_at'=>$now,'updated_at'=>$now,
            'target_title'=>'','target_hash'=>'','support_hash'=>'','support_title'=>'',
            'support_is_target'=>$content['target_problem_id'] === $content['support_problem_id']],bin2hex(random_bytes(24)),true);
        $id = (int)$row['id'];
        return ['ref'=>(string)$id,'url'=>home_url('/oj-console/addons/oj-primm').'#primm-design-'.$id];
    }

    public function assign(int $actor, int $id, string $group): array
    {
        $design = $this->design($actor,$id);
        if (!preg_match('/^group:[1-9][0-9]*$/D',$group)) { throw new DomainException('담당 그룹을 선택하세요.'); }
        $scope = $this->platform->authorize('group',$group,'assign');
        $content = self::content($design);
        $target = $this->platform->problem($content['target_problem_id'],'group',$group)['problem'];
        $support = [];
        if ($content['support_problem_id'] !== null) {
            $this->platform->assertSupport($content['support_problem_id'],$content['support_kind'],'group',$group);
            $support = $this->platform->problem($content['support_problem_id'],'group',$group)['problem'];
        }
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->store->version(null, $content + ['creator_user_id'=>$actor,'context_type'=>'group','context_id'=>$group,
            'context_revision'=>$scope['revision'],'status'=>'draft','shared_design_id'=>$id,'target_hash'=>$target['content_hash'],'target_title'=>$target['title'],
            'support_title'=>$support['title'] ?? '', 'support_hash'=>$support['content_hash'] ?? '',
            'support_is_target'=>$content['target_problem_id'] === $content['support_problem_id'],
            'created_at'=>$now,'updated_at'=>$now], 'imported-design:'.$id.':'.$group);
        return ['id'=>(int)$row['id'],'context_id'=>$group];
    }

    public function designs(int $actor): array
    {
        $this->check($actor);
        $before=0; $result=[];
        do {
            $rows=$this->store->page('design','owner:'.$actor,$before,100);
            foreach($rows as $row) { $result[]=['id'=>(int)$row['id'],'title'=>$row['title'],'target'=>$row['target_problem_id'],
                'stages'=>array_column($row['lesson']['stages'] ?? PrimmService::STAGES,'prompt','label'),'criteria'=>$row['assessment_criteria'] ?? []]; }
            $before=$rows ? (int)end($rows)['id'] : 0;
        } while(count($rows)===100);
        return $result;
    }
}

