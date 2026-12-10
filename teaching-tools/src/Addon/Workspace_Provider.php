<?php
declare(strict_types=1);
namespace TeachingTools\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Database\Installer;
use TeachingTools\Support\Capabilities;
use TeachingTools\Sessions\Assessment_Designs;

final class Workspace_Provider {
    private const LABELS = ['timer'=>'타이머','seating'=>'자리배치','picker'=>'뽑기','ladder'=>'사다리타기',
        'whiteboard'=>'화이트보드','quickboard'=>'미니보드','quiz'=>'실시간 응답','grouping'=>'조 짜기',
        'timeattack'=>'타임어택','classroom'=>'수업 진행'];

    public static function query(array $q): array {
        try { return self::select($q, false); } catch (\Throwable) {
            if (in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) throw new \RuntimeException('수업 평가 목록을 조회하지 못했습니다.');
            return [];
        }
    }

    /** A bookmark contains only a session/target ref, never a replayable live join code. */
    public static function destination(mixed $ref, bool $teacher): ?array {
        if (!is_string($ref) || !preg_match('/^session:[1-9][0-9]{0,17}:g:([1-9][0-9]{0,17})$/D', $ref, $m)) return null;
        try {
            return self::select(['scope'=>'resolve','actor_id'=>get_current_user_id(),'teacher'=>$teacher,'ref'=>$ref,
                'group_ids'=>[(int) $m[1]]], true)[0] ?? null;
        } catch (\Throwable) { return null; }
    }

    private static function select(array $q, bool $destination): array {
        global $wpdb;
        $scope = $q['scope'] ?? '';
        $teacher = ($q['teacher'] ?? false) === true;
        if (!$teacher && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) return [];
        $actor = $q['actor_id'] ?? 0;
        if (!is_int($actor) || $actor < 1 || $actor !== get_current_user_id() || !in_array($scope, ['choices','resolve','assessments'], true)
            || (!$teacher && $scope === 'choices') || !($teacher ? Capabilities::can_host() : Capabilities::can_join())) return [];
        $gateway = Runtime_Bridge::contexts();
        if (!$gateway) {
            if (in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) throw new \RuntimeException('Group authorization unavailable.');
            return [];
        }
        $ref = $q['ref'] ?? '';
        $id = 0; $target = 0; $design = null;
        if ($scope === 'resolve' || ($scope === 'assessments' && $ref !== '')) {
            if (is_string($ref) && preg_match('/^design:(quiz|timeattack):([a-f0-9]{32})$/D',$ref,$m)) {
                $design = [$m[1],$m[2]];
                if ($teacher && $scope === 'resolve') {
                    $saved = Assessment_Designs::one($actor,...$design);
                    return [['ref'=>$ref,'group_id'=>0,'title'=>$saved['title'],'kind'=>'교실 활동',
                        'url'=>Oj_Platform_Registration::CONSOLE_BASE.'/'.$design[0].'?design='.$design[1]]];
                }
            } elseif (is_string($ref) && preg_match('/^session:([1-9][0-9]{0,17}):g:([1-9][0-9]{0,17})$/D', $ref, $m)) {
                [$id, $target] = [(int) $m[1], (int) $m[2]];
            } else { return []; }
        }
        $groups = [];
        foreach ($q['group_ids'] ?? [] as $gid) {
            if (!is_int($gid) || $gid < 1 || ($target && $target !== $gid)) continue;
            $key = 'group:' . $gid;
            $decision = $gateway->authorize(new AddonContextAccessRequestV1($actor, 'group', $key, $teacher ? 'report' : 'participate'));
            if ($decision->code()==='addon_context_unavailable' && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) throw new \RuntimeException('Group authorization unavailable.');
            $snapshot=$decision->snapshot();
            if ($decision->isAllowed() && $snapshot?->type()==='group' && $snapshot->id()===$key && $snapshot->lifecycleState() === 'active') $groups[$key] = $gid;
        }
        if (!$groups) return [];
        // A stored report revalidates the original assessment, not permission to start a new live session.
        if(!$teacher&&$scope==='resolve'&&!$destination&&$id)return self::resolveOriginal($actor,$id,$target,$groups);
        if ($teacher && $scope==='assessments' && ($q['view']??null)==='gradebook_candidates') return $design ? [] : self::candidates($q,$groups,$actor,$id);
        $assessment = $scope === 'assessments';
        $historical = $teacher && ($scope==='resolve' || $assessment && ($q['view']??null)==='gradebook_selected');
        $sessions = Installer::sessions_table();
        $participants = Installer::participants_table();
        $perStudent = $assessment || !$teacher;
        $cols = $perStudent ? ',p.user_id,p.data' : '';
        if ($assessment) $cols .= ",CASE WHEN s.tool_type='quiz' THEN s.state END AS quiz_state";
        if ($destination) $cols .= ',s.join_code';
        $marks = implode(',', array_fill(0, count($groups), '%s'));
        $sql = "SELECT s.id,s.tool_type,s.context_id $cols FROM $sessions s "
            . ($perStudent ? "JOIN $participants p ON p.session_id=s.id " : '')
            . ($historical ? "WHERE s.status IN ('active','ended') AND s.mode='live' AND s.context_type='group' AND s.context_id IN ($marks) "
                : "WHERE s.status='active' AND s.mode='live' AND s.context_type='group' AND s.expires_at>%s AND s.context_id IN ($marks) ")
            . ($teacher ? 'AND s.owner_user_id=%d ' : 'AND p.user_id=%d ')
            . ($assessment ? "AND s.tool_type IN ('quiz','quickboard') " : '') . ($id ? 'AND s.id=%d ' : '')
            . ($design ? 'AND s.tool_type=%s AND s.share_design_ref=%s ' : '')
            . 'ORDER BY s.id' . ($design ? ' DESC' : '') . ($perStudent ? ',p.user_id' : '') . ' LIMIT %d OFFSET %d';
        $args = $historical ? [...array_keys($groups),$actor] : [current_time('mysql', true), ...array_keys($groups), $actor];
        if ($id) $args[] = $id;
        if ($design) array_push($args,...$design);
        $out = []; $skip = $scope === 'resolve' ? 0 : max(0, (int) ($q['offset'] ?? 0));
        $limit = $scope === 'resolve' ? 1 : max(1, min(100, (int) ($q['limit'] ?? 20)));
        $batch = $scope === 'resolve' ? 1 : 24;
        for ($offset = 0; ; $offset += $batch) {
            $items = $wpdb->get_results($wpdb->prepare($sql, ...[...$args, $batch, $offset]), ARRAY_A);
            if (!is_array($items) || $wpdb->last_error !== '') {
                if ($historical) throw new \RuntimeException('Assessment records unavailable.');
                return [];
            }
            $archiveFlags=\TeachingTools\Sessions\Assessment_Archive::many(array_column($items,'id'));
            foreach ($items as $s) {
                if (!isset(self::LABELS[$s['tool_type']])) continue;
                if(!$historical&&$archiveFlags[(int)$s['id']]['archived'])continue;
                $gid = $groups[$s['context_id']];
                $student = (int) ($s['user_id'] ?? 0);
                $data = $perStudent ? json_decode((string) $s['data'], true) : [];
                if ($perStudent && ($data['autoEnrolled'] ?? false) !== true) continue;
                if ($teacher && $assessment && !$gateway->authorize(new AddonContextAccessRequestV1(
                    $actor, 'group', $s['context_id'], 'report', $student))->isAllowed()) continue;
                if ($skip-- > 0) continue;
                $key = 'session:' . $s['id'] . ':g:' . $gid;
                $url = $teacher ? Oj_Platform_Registration::CONSOLE_BASE : '/oj-addons/teaching-tools/join';
                $row = ['ref'=>$design ? $ref : $key, 'title'=>self::LABELS[$s['tool_type']] . ' #' . $s['id'], 'kind'=>'교실 활동',
                    'group_id'=>$gid, 'url'=>$url . '?workspace=' . rawurlencode($key)];
                if ($destination) $row['code'] = $s['join_code'];
                if ($assessment) {
                    $row['student_id'] = $student;
                    $row['assessment_version']=(string)$s['id'];$row['submission_version']=hash('sha256',(string)$s['data']);
                    $row['source_hash']=hash('sha256',json_encode([$s['id'],$student,$data,$s['quiz_state']??null],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                    $row['occurred_at']=null; // This provider stores receipt state, not an official score or a fabricated timestamp.
                    $row['state'] = $s['tool_type'] === 'quiz'
                        ? self::quizState((string) $s['quiz_state'], $student)
                        : ((int) ($data['quickboard']['submittedAt'] ?? 0) > 0 ? 'submitted' : 'not_submitted');
                }
                $out[] = $row;
                if (count($out) === $limit) return $out;
            }
            if (count($items) < $batch) return $out;
        }
    }

    /** Metadata only: ending or expiry never hides an existing report basis; archive still does. */
    private static function resolveOriginal(int $actor,int $id,int $target,array $groups):array {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare('SELECT s.id,s.tool_type,s.context_id FROM '.Installer::sessions_table().' s JOIN '.Installer::participants_table()." p ON p.session_id=s.id AND p.user_id=%d WHERE s.id=%d AND s.mode='live' AND s.context_type='group' AND s.status IN ('active','ended') AND s.tool_type IN ('quiz','quickboard','timeattack','classroom')",$actor,$id),ARRAY_A);
        if(!$row||!isset($groups[$row['context_id']])||$groups[$row['context_id']]!==$target||\TeachingTools\Sessions\Assessment_Archive::archived($id))return [];
        $ref='session:'.$id.':g:'.$target;
        return [['ref'=>$ref,'group_id'=>$target,'title'=>(self::LABELS[$row['tool_type']]??'수업 평가').' #'.$id,'kind'=>'교실 활동',
            'url'=>'/assessments/result?'.http_build_query(['source'=>'teaching-tools','evaluation'=>$ref,'assignment'=>$ref,'student'=>$actor])]];
    }

    /** Ended group evaluations remain reviewable; joining participants is not needed to select one. */
    private static function candidates(array $q,array $groups,int $actor,int $id): array {
        global $wpdb;
        $marks=implode(',',array_fill(0,count($groups),'%s'));
        $sql='SELECT id,tool_type,context_id,status,expires_at FROM '.Installer::sessions_table()." WHERE status IN ('active','ended')
            AND mode='live' AND context_type='group' AND context_id IN ($marks) AND owner_user_id=%d
            AND tool_type IN ('quiz','quickboard')";
        $args=[...array_keys($groups),$actor];
        if ($id) { $sql.=' AND id=%d';$args[]=$id; }
        $sql.=' ORDER BY id LIMIT %d OFFSET %d';
        array_push($args,max(1,min(100,(int)($q['limit']??20))),max(0,(int)($q['offset']??0)));
        $items=$wpdb->get_results($wpdb->prepare($sql,...$args),ARRAY_A);
        if (!is_array($items)||$wpdb->last_error!=='') throw new \RuntimeException('Assessment deployments unavailable.');
        $out=[];
        $flags=\TeachingTools\Sessions\Assessment_Archive::many(array_column($items,'id'));
        foreach ($items as $item) {
            if (!isset($groups[$item['context_id']],self::LABELS[$item['tool_type']])) throw new \UnexpectedValueException('Invalid assessment group.');
            $group=$groups[$item['context_id']];$ref='session:'.$item['id'].':g:'.$group;
            $out[]=['ref'=>$ref,'title'=>self::LABELS[$item['tool_type']].' #'.$item['id'],'group_id'=>$group,
                'kind'=>'교실 활동','gradebook_default'=>!$flags[(int)$item['id']]['archived']&&$item['status']==='active'&&$item['expires_at']>current_time('mysql',true),
                'note'=>$flags[(int)$item['id']]['archived']?'보관한 평가입니다. 직접 선택한 교사 성적표 기록은 유지하며 학생에게는 숨깁니다.':'',
                'url'=>Oj_Platform_Registration::CONSOLE_BASE.'?workspace='.rawurlencode($ref)];
        }
        return $out;
    }

    private static function quizState(string $json, int $student): string {
        $state = json_decode($json, true);
        if (!is_array($state)) return 'unavailable';
        // The quiz controller only reads legacy votes when there is no modern response list.
        $responses = $state['responses'] ?? $state['votes'] ?? [];
        if (!is_array($responses)) return 'unavailable';
        foreach ($responses as $response) {
            if (is_array($response) && (int) ($response['student']['id'] ?? $response['userId'] ?? 0) === $student) return 'submitted';
        }
        return 'not_submitted';
    }
}
