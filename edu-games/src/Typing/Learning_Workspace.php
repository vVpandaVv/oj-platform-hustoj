<?php
declare(strict_types=1);
namespace EduGames\Typing;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;

final class Learning_Workspace {
    public static function query(array $q): array {
        try {
            return self::authorizedPage($q);
        } catch (\Throwable) {
            throw new \RuntimeException('타이핑 평가 작업공간을 조회하지 못했습니다.');
        }
    }

    private static function authorizedPage(array $q): array {
        $actor=get_current_user_id();
        $teacher=$q['teacher']??null;
        if (!$teacher && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) return [];
        if (!$actor || ($q['actor_id']??null)!==$actor || !is_bool($teacher) || !is_array($q['group_ids']??null)
            || !in_array($q['scope']??null,['choices','resolve','assessments'],true)
            || !($teacher ? Capabilities::can_manage() : Capabilities::can_play())) return [];
        if (!$teacher) {
            $closed=Game_Visibility::workspace_closed_ids($actor);
            if ($closed===null || in_array('code-typing',$closed,true)) return [];
        }
        $pendingId=null;
        if($q['scope']==='resolve' && preg_match('/^typing:([1-9]\d*):pending$/D',(string)($q['ref']??''),$pending)){
            $pendingId=(int)$pending[1];
            if($teacher){
                $draft=Service::owned($pendingId);
                if(!is_wp_error($draft) && $draft['status']==='draft')return [['ref'=>$q['ref'],'title'=>$draft['title'],'group_id'=>0,'kind'=>'타이핑 평가 작업본','url'=>'/oj-console/addons/edu-games/typing-evaluations?evaluation='.$pendingId]];
            }
        }
        $gateway=Runtime_Bridge::contexts();
        $groups=[];
        foreach ($q['group_ids'] as $group) {
            if (!is_int($group) || $group<1 || isset($groups[$group])) continue;
            if (!$gateway) throw new \RuntimeException('Group authorization unavailable.');
            $id='group:'.$group;
            $decision=$gateway->authorize(new AddonContextAccessRequestV1($actor,'group',$id,$teacher?'report':'participate',$teacher?null:$actor));
            if (!$decision->isAllowed()) {
                if ($decision->code()==='addon_context_denied') continue;
                throw new \RuntimeException('Group authorization unavailable.');
            }
            $c=$decision->snapshot();
            if ($c->type()==='group' && $c->id()===$id && $c->lifecycleState()==='active') $groups[$group]=$id;
        }
        if($pendingId!==null){
            foreach($groups as $gid=>$ctx){
                $query=$q;$query['ref']='typing:'.$pendingId.':'.$gid;
                $rows=self::page($query,[$gid=>$ctx]);
                if($rows){$rows[0]['ref']=$q['ref'];return [$rows[0]];}
            }
            return [];
        }
        return $groups ? self::page($q,$groups) : [];
    }

    /** Group deployments, independently of whether a target has started a typing run. */
    private static function candidates(array $q,array $groups): array {
        global $wpdb;
        $args=[];$authorized=[];
        foreach ($groups as $group=>$ctx) { $authorized[]='SELECT %d AS gid,%s AS ctx';array_push($args,$group,$ctx); }
        $slots=implode(' UNION ALL ',array_map(static fn($n)=>'SELECT '.$n.' AS n',range(0,11)));
        $table=Repository::table('evaluations');
        $where="e.status IN ('open','closed')";
        if (!Capabilities::can_admin()) { $where.=' AND e.owner_id=%d';$args[]=$q['actor_id']; }
        if (!empty($q['ref'])) {
            if (!preg_match('/^typing:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D',$q['ref'],$m)) return [];
            $where.=' AND e.id=%d AND g.gid=%d';array_push($args,(int)$m[1],(int)$m[2]);
        }
        $sql="SELECT DISTINCT e.id,e.title,e.status,g.gid FROM $table e CROSS JOIN ($slots) slot JOIN (".implode(' UNION ALL ',$authorized).") g
            ON g.ctx=JSON_UNQUOTE(JSON_EXTRACT(e.config_json,CONCAT('$.contexts[',slot.n,'].id')))
            AND JSON_UNQUOTE(JSON_EXTRACT(e.config_json,CONCAT('$.contexts[',slot.n,'].type')))='group'
            WHERE $where ORDER BY e.id,g.gid LIMIT %d OFFSET %d";
        array_push($args,min(100,max(0,(int)($q['limit']??0))),max(0,(int)($q['offset']??0)));
        $rows=$wpdb->get_results($wpdb->prepare($sql,...$args),ARRAY_A);
        if (!is_array($rows)||$wpdb->last_error!=='') throw new \RuntimeException('Typing deployment query failed.');
        return array_map(static fn(array $r):array=>['ref'=>'typing:'.$r['id'].':'.$r['gid'],'title'=>$r['title'],
            'group_id'=>(int)$r['gid'],'kind'=>'타이핑 평가','gradebook_default'=>$r['status']==='open',
            'url'=>'/oj-console/addons/edu-games/typing-evaluations?evaluation='.$r['id']]
            +($r['status']==='closed'?['gradebook_note'=>'보관한 평가입니다. 전체 자동 표시에서는 제외되며 직접 선택할 수 있습니다.']:[]),$rows);
    }

    private static function page(array $q,array $groups): array {
        global $wpdb;
        if ($q['teacher'] && $q['scope']==='assessments' && ($q['view']??null)==='gradebook_candidates') return self::candidates($q,$groups);
        $assessment=$q['scope']==='assessments';
        $statusOnly=$assessment&&in_array($q['view']??null,['today','submissions','teacher_today'],true);
        $args=[];$authorized=[];
        foreach ($groups as $group=>$ctx) {
            $authorized[]='SELECT %d AS gid,%s AS ctx';
            array_push($args,$group,$ctx);
        }
        $evaluations=Repository::table('evaluations');$targets=Repository::table('targets');$runs=Repository::table('runs');
        // Config accepts at most 12 contexts. Expand only those slots, including on pre-JSON_TABLE servers.
        $slots=implode(' UNION ALL ',array_map(static fn($n)=>'SELECT '.$n.' AS n',range(0,11)));
        $field=static fn($slot,$name)=>"JSON_EXTRACT(e.config_json,CONCAT('$.contexts[',$slot.n,'].$name'))";
        $label=$field('slot','label');
        $from=" FROM $evaluations e JOIN $targets t ON t.evaluation_id=e.id
            CROSS JOIN ($slots) slot JOIN (".implode(' UNION ALL ',$authorized).") g ON g.ctx=JSON_UNQUOTE(".$field('slot','id').")
            AND JSON_UNQUOTE(".$field('slot','type').")='group'";
        $where=["e.status IN ('open','closed')",
            "(JSON_EXTRACT(t.groups_json,CONCAT('$.\x22',g.ctx,'\x22')) IS NOT NULL OR
            (JSON_TYPE(t.groups_json)='ARRAY' AND JSON_CONTAINS(t.groups_json,$label)
            AND NOT EXISTS (SELECT 1 FROM ($slots) other WHERE other.n<>slot.n AND ".$field('other','label')."=$label)))"];
        if (!$q['teacher']) {
            $where[]="e.status='open'";
            $where[]='t.user_id=%d';$args[]=$q['actor_id'];
        } elseif (!Capabilities::can_admin()) {
            $where[]='e.owner_id=%d';$args[]=$q['actor_id'];
        }
        if ($q['scope']==='resolve' || !empty($q['ref'])) {
            if (!preg_match('/^typing:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D',$q['ref']??'',$m)) return [];
            $where[]='e.id=%d AND g.gid=%d';array_push($args,(int)$m[1],(int)$m[2]);
        }
        $select='e.id,e.title,e.status,g.gid';
        if ($assessment) {
            $select.=',t.user_id';
            if($statusOnly){
                $select.=",(SELECT s.status FROM $runs s WHERE s.evaluation_id=e.id AND s.user_id=t.user_id
                    AND s.version=JSON_UNQUOTE(JSON_EXTRACT(e.config_json,'$.version')) AND s.status IN ('finished','running')
                    ORDER BY (s.status='finished') DESC,s.id LIMIT 1) AS run_state";
            }else{
                $select.=",JSON_UNQUOTE(JSON_EXTRACT(e.config_json,'$.version')) AS run_version,JSON_EXTRACT(e.config_json,'$.rubric') AS rubric_json";
            }
        }
        $sql='SELECT '.($assessment?'':'DISTINCT ').$select.$from.' WHERE '.implode(' AND ',$where).' ORDER BY e.id,g.gid'.($assessment?',t.user_id':'').' LIMIT %d OFFSET %d';
        array_push($args,min(100,max(0,(int)($q['limit']??0))),max(0,(int)($q['offset']??0)));
        if($assessment&&!$statusOnly){
            // Page authorized targets before joining their attempts. A retry must not displace another learner.
            $sql="SELECT p.*,r.id AS run_id,r.status AS run_state,r.qualified,r.effective_cpm,r.input_accuracy,
                CASE WHEN p.rubric_json IS NOT NULL THEN r.metrics_json END AS metrics_json
                FROM ($sql) p LEFT JOIN $runs r ON r.evaluation_id=p.id AND r.user_id=p.user_id AND r.version=p.run_version
                AND r.status IN ('finished','running') ORDER BY p.id,p.gid,p.user_id,r.id";
        }
        $prepared=$wpdb->prepare($sql,...$args);
        if (!is_string($prepared) || $prepared==='') throw new \RuntimeException('Typing query failed.');
        $rows=$wpdb->get_results($prepared,ARRAY_A);
        if (!is_array($rows) || (string)$wpdb->last_error!=='') throw new \RuntimeException('Typing query failed.');
        if($assessment&&!$statusOnly){
            $targets=[];
            foreach($rows as $r)$targets[$r['id'].':'.$r['gid'].':'.$r['user_id']][]=$r;
            $rows=[];
            foreach($targets as $trials){
                $r=$trials[0];$criteria=json_decode($r['rubric_json']??'[]',true,flags:JSON_THROW_ON_ERROR);
                $attempts=[];
                foreach($trials as $t)if($t['run_state']!==null)$attempts[]=array_replace($t,['id'=>$t['run_id'],'status'=>$t['run_state']]);
                $best=Rubric::best_finished($attempts,$criteria);
                if($best){
                    $r['run_id']=$best['id'];$r['run_state']='finished';$r['effective_cpm']=$best['effective_cpm'];$r['input_accuracy']=$best['input_accuracy'];
                }
                $r['grade']=Rubric::result($criteria,$best);$rows[]=$r;
            }
        }
        $reviewsByTarget=[];
        if($assessment&&(!$statusOnly||!$q['teacher'])&&$rows){$pairs=[];$reviewArgs=[];foreach($rows as $record){$key=(int)$record['id'].':'.(int)$record['user_id'];if(isset($pairs[$key]))continue;$pairs[$key]='(evaluation_id=%d AND user_id=%d)';array_push($reviewArgs,(int)$record['id'],(int)$record['user_id']);}
            $reviewRows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.Repository::table('reviews').' WHERE '.implode(' OR ',$pairs),...$reviewArgs),ARRAY_A);
            if(!is_array($reviewRows))throw new \RuntimeException('Typing review query failed.');foreach($reviewRows as $reviewRow)$reviewsByTarget[(int)$reviewRow['evaluation_id'].':'.(int)$reviewRow['user_id']]=$reviewRow;
        }
        $out=[];
        foreach ($rows as $r) {
            $id=(int)$r['id'];$group=(int)$r['gid'];
            $row=['ref'=>"typing:$id:$group",'title'=>$r['title'],'group_id'=>$group,'kind'=>'타이핑 평가',
                'url'=>($q['teacher']?'/oj-console/addons/edu-games/typing-evaluations':'/oj-addons/edu-games/games/code-typing').'?evaluation='.$id];
            if ($assessment) {
                $row['student_id']=(int)$r['user_id'];
                $row['state']=match ($r['run_state']) {
                    'finished'=>'published', 'running'=>'draft', default=>$r['status']==='closed'?'not_submitted':'not_started',
                };
                if (!$statusOnly&&$r['run_state']==='finished') $row['metrics']=[
                    ['label'=>'유효 타수','value'=>(float)$r['effective_cpm'],'unit'=>'CPM'],
                    ['label'=>'입력 정확도','value'=>(float)$r['input_accuracy'],'unit'=>'%'],
                ];
                if(!$statusOnly){
                    $review=$reviewsByTarget[$id.':'.(int)$r['user_id']]??null;
                    if($wpdb->last_error)throw new \RuntimeException('Typing review query failed.');
                    $score=is_array($review)?json_decode($review['score_json']??'',true):null;
                    $confirmed=!empty($review['score_approved'])&&is_array($score)&&($score['runId']??0)==(int)($r['run_id']??0)
                        && isset($r['grade'])&&($score['rubricResult']['total']??null)===$r['grade']['total'];
                    if($r['run_state']==='finished')$row['state']=$confirmed?(!empty($review['published'])?'published':'confirmed'):'submitted';
                    if($confirmed){$row['score']=$score['rubricResult']['total'];$row['max_score']=$score['rubricResult']['maximum'];$row['rubric']=$score['rubricResult']['criteria'];
                        if(!empty($review['feedback_approved']))$row['approved_feedback']=implode("\n\n",array_filter([$review['feedback']??'',$review['strengths']??'',$review['next_steps']??'',$review['overall']??'']));
                        if(!empty($review['note_approved'])&&empty($review['note_recheck']))$row['approved_note']=$review['note'];}
                    $row['assessment_version']=(string)($r['run_version']??'');$row['submission_version']=(string)($r['run_id']??'');
                    $row['source_hash']=hash('sha256',wp_json_encode([$id,$r['run_id']??null,$r['run_version']??null,$r['rubric_json']??null,$r['grade']??null,$score['runId']??null]));
                    $row['occurred_at']=$score['completedAt']??null;
                }
            }
            if($assessment&&!$q['teacher']){
                $review=$reviewsByTarget[$id.':'.(int)$r['user_id']]??null;
                if($statusOnly&&$r['run_state']==='finished')$row['state']=!empty($review['published'])&&!empty($review['score_approved'])?'published':'submitted';
                unset($row['approved_feedback'],$row['approved_note']);
                if($row['state']!=='published')unset($row['score'],$row['max_score'],$row['rubric']);
                else if(!$statusOnly){$texts=Review::public_row($review);if($texts){$feedback=array_intersect_key($texts,array_flip(['feedback','strengths','nextSteps','overall']));if($feedback)$row['approved_feedback']=implode("\n\n",array_filter($feedback));if(isset($texts['note']))$row['approved_note']=$texts['note'];}}
            }
            $out[]=$row;
        }
        return $assessment&&!$q['teacher']&&class_exists(\EduGames\Addon\Workflow_Publication::class)?\EduGames\Addon\Workflow_Publication::workspace($out,(int)$q['actor_id'],$statusOnly):$out;
    }
}
