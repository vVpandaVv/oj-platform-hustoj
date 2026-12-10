<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\Contests\Application\ContestService;

/** Group-linked contests are selectable; rankings and solved counts are never rubric grades. */
final class ContestGradebookRows
{
    public function __construct(private readonly ContestService $contests, private readonly ?WorkflowAssessmentRows $workflow = null) {}

    public function query(array $query, ?int &$consumed = null): array
    {
        $consumed=0;
        $actor=$query['actor_id']??0;
        if (!is_int($actor)||$actor<1||($query['teacher']??null)!==true||($query['scope']??null)!=='assessments'
            ||!is_array($query['group_ids']??null)) return [];
        $groups=array_values(array_unique(array_filter($query['group_ids'],static fn($g)=>is_int($g)&&$g>0)));
        if (!$groups) return [];
        $candidate=($query['view']??null)==='gradebook_candidates';
        if (!$candidate&&$this->workflow===null) return [];
        $items=[];
        foreach ($this->contests->managedBy($actor) as $listed) {
            $id=$listed->id();$settings=$this->contests->settings($id);$group=$settings->groupId();
            if ($group===null||!in_array($group,$groups,true)) continue;
            if (!$this->contests->canAccessConsoleRoute($actor,$id,'console.contests.ranking')) continue;
            $contest=$this->contests->findManaged($id,$actor);
            $ref='contest:'.$id;
            if (($query['ref']??'')!==''&&$query['ref']!==$ref) continue;
            $items[$ref.'|'.$group]=['ref'=>$ref,'title'=>$contest->title(),'group_id'=>$group,'kind'=>'대회 평가',
                'gradebook_default'=>false,'url'=>'/oj-console/contests/'.$id.'/ranking',
                'gradebook_note'=>'대회 결과는 원본에서 확인하세요. 확정 평가 기록이 없으면 점수를 표시하지 않습니다.'];
        }
        ksort($items,SORT_NATURAL);
        if ($candidate) {
            $out=array_slice(array_values($items),max(0,(int)($query['offset']??0)),max(1,min(100,(int)($query['limit']??100))));
            $consumed=count($out);
            return $out;
        }
        // No native contest score is guessed: only an existing source-authorized confirmation may appear.
        $rows=$this->workflow->query(array_replace($query,['source_ids'=>['core-contests']]),$consumed);
        return array_values(array_filter($rows,static fn(array $row):bool=>($row['provider_id']??null)==='core-contests'
            &&isset($items[($row['ref']??'').'|'.($row['group_id']??0)])));
    }
}
