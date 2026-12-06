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
        try { return self::select($q, false); } catch (\Throwable) { return []; }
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
        $actor = $q['actor_id'] ?? 0;
        if (!is_int($actor) || $actor < 1 || $actor !== get_current_user_id() || !in_array($scope, ['choices','resolve','assessments'], true)
            || (!$teacher && $scope === 'choices') || !($teacher ? Capabilities::can_host() : Capabilities::can_join())) return [];
        $gateway = Runtime_Bridge::contexts();
        if (!$gateway) return [];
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
            if ($decision->isAllowed() && $decision->snapshot()?->lifecycleState() === 'active') $groups[$key] = $gid;
        }
        if (!$groups) return [];
        $assessment = $scope === 'assessments';
        $sessions = Installer::sessions_table();
        $participants = Installer::participants_table();
        $perStudent = $assessment || !$teacher;
        $cols = $perStudent ? ',p.user_id,p.data' : '';
        if ($assessment) $cols .= ",CASE WHEN s.tool_type='quiz' THEN s.state END AS quiz_state";
        if ($destination) $cols .= ',s.join_code';
        $marks = implode(',', array_fill(0, count($groups), '%s'));
        $sql = "SELECT s.id,s.tool_type,s.context_id $cols FROM $sessions s "
            . ($perStudent ? "JOIN $participants p ON p.session_id=s.id " : '')
            . "WHERE s.status='active' AND s.mode='live' AND s.context_type='group' AND s.expires_at>%s AND s.context_id IN ($marks) "
            . ($teacher ? 'AND s.owner_user_id=%d ' : 'AND p.user_id=%d ')
            . ($assessment ? "AND s.tool_type IN ('quiz','quickboard') " : '') . ($id ? 'AND s.id=%d ' : '')
            . ($design ? 'AND s.tool_type=%s AND s.share_design_ref=%s ' : '')
            . 'ORDER BY s.id' . ($design ? ' DESC' : '') . ($perStudent ? ',p.user_id' : '') . ' LIMIT %d OFFSET %d';
        $args = [current_time('mysql', true), ...array_keys($groups), $actor];
        if ($id) $args[] = $id;
        if ($design) array_push($args,...$design);
        $out = []; $skip = $scope === 'resolve' ? 0 : max(0, (int) ($q['offset'] ?? 0));
        $limit = $scope === 'resolve' ? 1 : max(1, min(100, (int) ($q['limit'] ?? 20)));
        $batch = $scope === 'resolve' ? 1 : 24;
        for ($offset = 0; ; $offset += $batch) {
            $items = $wpdb->get_results($wpdb->prepare($sql, ...[...$args, $batch, $offset]), ARRAY_A);
            if (!is_array($items) || $wpdb->last_error !== '') return [];
            foreach ($items as $s) {
                if (!isset(self::LABELS[$s['tool_type']])) continue;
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
