<?php
declare(strict_types=1);
namespace FocusTracker\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssessmentWorkflowCommandGatewayV1,AddonContextAccessRequestV1,AddonPracticeWorkspaceV1};
use FocusTracker\Database\Installer;
use FocusTracker\Support\Capabilities;

/** Only explicitly deployed group assessments; observation signals are never grades. */
final class Learning_Workspace {
    public static function query(array $q): array {
        if (($q['scope']??'')==='resolve' && is_string($q['ref']??null) && str_starts_with($q['ref'],'focus.activity:')) return self::resolve($q);
        if (($q['scope']??'')!=='assessments') {
            return (AddonPracticeWorkspaceV1::page('내 집중도 요약','/oj-addons/focus-tracker/me','자기 확인'))($q);
        }
        $actor=get_current_user_id();
        if (!$actor || ($q['actor_id']??null)!==$actor || ($q['teacher']??null)!==true
            || !Capabilities::can_manage() || !Capabilities::can_view() || !is_array($q['group_ids']??null)) return [];
        try { return self::read($q,$actor); }
        catch (\Throwable) { throw new \RuntimeException('집중도 관찰 평가를 조회하지 못했습니다.'); }
    }

    private static function resolve(array $q): array {
        $actor=get_current_user_id();
        if ($actor<1||($q['actor_id']??null)!==$actor||!preg_match('/^focus\.activity:([1-9][0-9]*)$/D',$q['ref'],$m)) return [];
        try {
            $a=\FocusTracker\Database\Activity_Repository::find((int)$m[1]);
            if (!$a||$a['status']==='deleted'||empty($a['workflow_snapshot'])||$a['context_type']!=='group'||!preg_match('/^group:([1-9][0-9]*)$/D',$a['context_id'],$g)) return [];
            $group=(int)$g[1];
            if (!is_array($q['group_ids']??null)||!in_array($group,$q['group_ids'],true)) return [];
            $teacher=($q['teacher']??false)===true;
            if ($teacher ? (!Capabilities::can_manage()||!Capabilities::can_view()||(int)$a['owner_user_id']!==$actor) : (!Capabilities::can_view_self()||\FocusTracker\Database\Assessment_Archive::hidden((int)$a['id']))) return [];
            if (!Context_Resolver::authorize($actor,'group',$a['context_id'],$teacher?'report':'participate',$teacher?null:$actor)) return [];
            return [['ref'=>$q['ref'],'title'=>$a['name'],'kind'=>'집중도 관찰 평가','group_id'=>$group,
                'url'=>$teacher?'/oj-console/addons/focus-tracker?activity='.$a['id'].'&view=roster':'/oj-addons/focus-tracker/me']];
        } catch (\Throwable) { throw new \RuntimeException('집중도 관찰 평가를 조회하지 못했습니다.'); }
    }

    private static function read(array $q,int $actor): array {
        global $wpdb;
        $limit=min(100,max(0,(int)($q['limit']??0)));$offset=max(0,(int)($q['offset']??0));
        if (!$limit) return [];
        $candidate=($q['view']??null)==='gradebook_candidates';
        $groups=array_values(array_unique(array_filter($q['group_ids'],static fn($g)=>is_int($g)&&$g>0)));
        sort($groups,SORT_NUMERIC);$out=[];
        $contexts=Runtime_Bridge::contexts();
        if (!$contexts) throw new \RuntimeException('Group authorization unavailable.');
        foreach ($groups as $group) {
            $key='group:'.$group;
            $decision=$contexts->authorize(new AddonContextAccessRequestV1($actor,'group',$key,'report'));
            if ($decision->code()==='addon_context_unavailable') throw new \RuntimeException('Group authorization unavailable.');
            $snapshot=$decision->snapshot();
            if (!$decision->isAllowed() || !$snapshot || $snapshot->type()!=='group' || $snapshot->id()!==$key || $snapshot->lifecycleState()!=='active') continue;
            $table=Installer::activities_table();
            $where="owner_user_id=%d AND context_type='group' AND context_id=%s AND status IN ('scheduled','active','closed')
                AND workflow_snapshot IS NOT NULL AND workflow_snapshot<>'' AND workflow_snapshot<>'null'";
            $args=[$actor,$key];
            if (!empty($q['ref'])) {
                if (!preg_match('/^focus\.activity:([1-9][0-9]*)$/D',$q['ref'],$m)) return [];
                $where.=' AND id=%d';$args[]=(int)$m[1];
            }
            // Candidates never read a roster, observation evidence or grading record.
            $cursor=0;
            do {
                $items=$wpdb->get_results($wpdb->prepare("SELECT id,name,ends_at,workflow_snapshot,archive.option_value AS archive_state FROM $table LEFT JOIN {$wpdb->options} archive ON archive.option_name=CONCAT('focus_tracker_activity_archive_',id) WHERE $where ORDER BY id LIMIT 100 OFFSET %d",...[...$args,$cursor]),ARRAY_A);
                if (!is_array($items)||$wpdb->last_error!=='') throw new \RuntimeException('Assessment deployments unavailable.');
                foreach ($items as $item) {
                    $frozen=json_decode($item['workflow_snapshot'],true,64,JSON_THROW_ON_ERROR);
                    if (!is_array($frozen)||!$frozen) continue;
                    $row=['ref'=>'focus.activity:'.$item['id'],'title'=>$item['name'],'group_id'=>$group,'kind'=>'집중도 관찰 평가',
                        'url'=>'/oj-console/addons/focus-tracker?activity='.$item['id'].'&view=roster'];
                    if ($candidate) {
                        if ($offset-- > 0) continue;
                        $archived=\FocusTracker\Database\Assessment_Archive::decode($item['archive_state'])['archived'];
                        $out[]=$row+['gradebook_default'=>!$archived]+($archived?['gradebook_note'=>'보관된 평가입니다. 기본 표시에서 제외되며 교사가 직접 선택할 수 있습니다.']:[]);
                    } else {
                        $workflow=Runtime_Bridge::assessment_workflow();
                        if (!$workflow instanceof AddonAssessmentWorkflowCommandGatewayV1) throw new \RuntimeException('Assessment reader unavailable.');
                        $members=Context_Resolver::verified_learner_ids($actor,'group',$key,$snapshot->revision());
                        if ($members===null) throw new \RuntimeException('Assessment roster unavailable.');
                        foreach ($members as $student) {
                            $read=$workflow->read($actor,['source'=>'focus-tracker','evaluation'=>$row['ref'],'assignment'=>$row['ref'],'student'=>$student]);
                            if (($read['source']['teacher']??false)!==true) throw new \RuntimeException('Teacher grading authorization unavailable.');
                            $confirmed=empty($read['stale'])?($read['confirmedGrade']['grade']??null):null;
                            $draft=$read['gradeDraft']??$read['gradeProposal']??null;
                            if (!$confirmed&&!$draft) continue;
                            if ($offset-- > 0) continue;
                            $record=$row+['student_id'=>$student,'state'=>$confirmed?(!empty($read['publication'])?'published':'confirmed'):'draft'];
                            if ($confirmed) {
                                $record['score']=$confirmed['total'];$record['max_score']=$confirmed['maximum'];
                                foreach ($confirmed['items']??[] as $criterion) $record['rubric'][]=['label'=>$criterion['title']??$criterion['id'],'score'=>$criterion['score'],'max_score'=>$criterion['maximum']];
                            }
                            $out[]=$record;
                            if (count($out)===$limit) return $out;
                        }
                    }
                    if (count($out)===$limit) return $out;
                }
                $cursor+=count($items);
            } while (count($items)===100);
        }
        return $out;
    }
}
