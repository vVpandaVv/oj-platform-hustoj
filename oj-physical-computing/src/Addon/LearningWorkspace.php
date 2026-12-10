<?php
declare(strict_types=1);

namespace OjPhysicalComputing\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use OjPhysicalComputing\Assessment\Module;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Support\PlatformAccess;

final class LearningWorkspace
{
    public static function query(array $q): array
    {
        try {
            $actor = get_current_user_id();
            if (($q['teacher']??null)!==true && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) return [];
            if (!$actor || $actor !== ($q['actor_id'] ?? null) || !is_bool($q['teacher'] ?? null)
                || !in_array($q['scope'] ?? null, ['choices','resolve','assessments'], true)
                || ($q['scope'] === 'choices' && !$q['teacher'])) { return []; }
            return self::read($q, $actor, $q['teacher']);
        } catch (\Throwable $error) {
            if ($error instanceof \OjPhysicalComputing\Support\OperationError && in_array($error->httpStatus, [403,404], true)) { return []; }
            // Do not expose SQL, private source data or a chained storage exception to the catalog.
            throw new \RuntimeException('학습 작업공간 자료를 조회하지 못했습니다.');
        }
    }

    private static function read(array $q, int $actor, bool $teacher): array
    {
        global $wpdb;
        $access = new PlatformAccess();
        $teacher ? $access->requireTeacher() : $access->requireLearner();
        $assess = $q['scope'] === 'assessments';
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $limit = min(200, max(0, (int) ($q['limit'] ?? 0)));
        $ref = $q['ref'] ?? '';
        $idFilter = null;
        $design = false;
        if ($q['scope'] === 'resolve' || $ref !== '') {
            if (!is_string($ref) || !preg_match('/\Aphysical\.(deployment|sheet):([1-9][0-9]*)\z/', $ref, $m)
                || !($idFilter = filter_var($m[2], FILTER_VALIDATE_INT))) { return []; }
            $design = $m[1] === 'sheet';
            if ($design && $teacher && $q['scope'] === 'resolve') {
                $row=Module::service()->owned($idFilter,'sheet',false);
                return [['ref'=>$ref,'group_id'=>0,'title'=>$row['title'],'kind'=>'피지컬 평가지',
                    'url'=>'/oj-console/addons/oj-physical-computing/assessments?sheet_id='.$idFilter]];
            }
        }
        if (!$limit || !is_array($q['group_ids'] ?? null)) { return []; }
        $groups = array_unique(array_filter($q['group_ids'], static fn ($id) => is_int($id) && $id > 0));
        sort($groups, SORT_NUMERIC);
        if (!$teacher && $groups) {
            $learning = $access->learnerGroupIds();
            if ($learning === null) { throw new \UnexpectedValueException(); }
            $groups = array_intersect($groups, $learning);
        }
        $out = $keys = $rosters = [];
        foreach ($groups as $group) {
            $context = 'group:' . $group;
            $decision = Plugin::runtime()->contexts()->authorize(new AddonContextAccessRequestV1(
                $actor, 'group', $context, $teacher ? 'manage' : 'participate'));
            if ($decision->code() === 'addon_context_unavailable') { throw new \UnexpectedValueException(); }
            $snapshot = $decision->snapshot();
            if (!$decision->isAllowed() || !$snapshot || $snapshot->type() !== 'group' || $snapshot->id() !== $context
                || $snapshot->lifecycleState() !== 'active' || ($snapshot->attributes()['enabled'] ?? null) !== true) { continue; }
            $table = $wpdb->prefix . 'oj_physical_computing_pc_records';
            $history = $teacher && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true);
            $from = "FROM {$table} WHERE kind='deployment' AND state IN (".($history?"'open','closed','archived'":"'open','closed'").") AND group_id=%d";
            $args = [$group];
            if ($teacher) { $from .= ' AND teacher_id=%d'; $args[] = $actor; }
            $key = 'id';
            $columns = "id, title, state,CAST(JSON_EXTRACT(data_json,'$.sheetRevision') AS CHAR) AS assessment_version";
            if ($idFilter !== null) { $from .= $design ? ' AND parent_id=%d' : ' AND id=%d'; $args[] = $idFilter; }
            $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$from}", ...$args));
            if ($wpdb->last_error || !is_numeric($count)) { throw new \UnexpectedValueException(); }
            $count = (int) $count;
            if (!$count) { continue; }
            if ($assess && $teacher && ($q['view']??null)==='gradebook_candidates') {
                if ($offset >= $count) { $offset-=$count;continue; }
                $take=min($limit-count($out),$count-$offset);
                $items=$wpdb->get_results($wpdb->prepare("SELECT id,title,state {$from} ORDER BY {$key} DESC LIMIT %d OFFSET %d",...[...$args,$take,$offset]),ARRAY_A);
                if (!is_array($items)||$wpdb->last_error) throw new \UnexpectedValueException();
                foreach ($items as $item) $out[]=['ref'=>'physical.deployment:'.$item['id'],'group_id'=>$group,'kind'=>'피지컬 평가',
                    'title'=>$item['title'],'gradebook_default'=>$item['state']!=='archived',
                    'gradebook_note'=>$item['state']==='archived'?'보관한 평가입니다. 직접 선택한 교사 성적표에서만 표시합니다.':'',
                    'url'=>'/oj-console/addons/oj-physical-computing/assessments?deployment_id='.$item['id']];
                $offset=0;
                if (count($out)===$limit) return $out;
                continue;
            }
            // Member-major ordering lets an offset skip whole activity sets without reading evidence.
            $revision = null;
            $members = $assess && $teacher ? self::members($access, $group, $revision) : [$actor];
            $windows = $page = [];
            $remaining = $limit - count($out);
            foreach ($members as $student) {
                if ($offset >= $count) { $offset -= $count; continue; }
                // At most two bounded windows: the initial offset and, after wrapping, zero.
                if (!isset($windows[$offset])) {
                    $sql = "SELECT {$columns} {$from} ORDER BY {$key} DESC LIMIT %d OFFSET %d";
                    $items = $wpdb->get_results($wpdb->prepare($sql, ...[...$args, $remaining - count($page), $offset]), ARRAY_A);
                    if (!is_array($items) || $wpdb->last_error) { throw new \UnexpectedValueException(); }
                    $windows[$offset] = $items;
                }
                $items = $windows[$offset];
                $offset = 0;
                foreach ($items as $item) {
                    $id = (int) $item['id'];
                    $row = ['ref' => $design ? $ref : 'physical.deployment:' . $id, 'group_id' => $group, 'kind' => '피지컬 평가',
                        'title' => $item['title'], 'url' => ($teacher ? '/oj-console/addons/' : '/oj-addons/')
                            . 'oj-physical-computing/assessments?deployment_id=' . $id];
                    if ($assess) {
                        $row['student_id'] = $student;
                        if (isset($item['assessment_version'])) $row['assessment_version']=(string)$item['assessment_version'];
                        $keys[] = [$id, $student, $group];
                    }
                    $page[] = $row;
                    if (count($page) === $remaining) { break 2; }
                }
            }
            if ($page && $revision !== null) { $rosters[$group] = $revision; }
            array_push($out, ...$page);
            if (count($out) === $limit) { break; }
        }
        if ($keys) {
            $grades = Module::service()->workspaceGrades($keys, $teacher, $actor, static function () use ($access, $rosters): void {
                // One final report/revision probe per contributing group; only the digest is compared.
                foreach ($rosters as $group => [$contextRevision, $rosterRevision]) {
                    $check = $access->groupRoster($group, '', 1, $contextRevision);
                    if ($check['rosterRevision'] !== $rosterRevision) { throw new \UnexpectedValueException('Roster changed'); }
                }
            });
            foreach ($grades as $i => $grade) { $out[$i] += $grade; }
        }
        return $out;
    }

    private static function members(PlatformAccess $access, int $group, ?array &$revision): \Generator
    {
        $cursor = ''; $contextRevision = $rosterRevision = null; $seen = [];
        do {
            $page = $access->groupRoster($group, $cursor, 50, $contextRevision, $rosterRevision);
            $revision = [$page['contextRevision'], $page['rosterRevision']];
            foreach ($page['items'] as $member) { yield (int) $member['userId']; }
            $contextRevision = $page['contextRevision']; $rosterRevision = $page['rosterRevision'];
            $cursor = $page['nextCursor'];
            if ($cursor !== null && isset($seen[$cursor])) { throw new \RuntimeException('Repeated roster cursor'); }
            $seen[$cursor] = true;
        } while ($cursor !== null);
    }
}
