<?php
declare(strict_types=1);

namespace OjPrimm\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssignmentRosterGatewayV1, AddonAssignmentRosterQueryV1, AddonContextAccessRequestV1};
use OjPrimm\Application\ObservationReport;
use OjPrimm\Core\Plugin;
use OjPrimm\Support\PlatformGateway;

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
            $rows=self::read($q, $actor, $q['teacher']);
            return !$q['teacher']&&$q['scope']==='assessments'?WorkflowPublication::workspace($rows,$actor,in_array($q['view']??null,['today','submissions'],true)):$rows;
        } catch (\Throwable $error) {
            if ($error instanceof \DomainException && $error->getCode() === 403) { return []; }
            // Do not expose SQL, private source data or a chained storage exception to the catalog.
            throw new \RuntimeException('학습 작업공간 자료를 조회하지 못했습니다.');
        }
    }

    public static function resolveDesign(int $actor, bool $teacher, string $ref, int $id, array $groups, \OjPrimm\Application\PlatformAccess $access, \OjPrimm\Storage\Repository $records, object $wpdb): array
    {
        // A class stores the portable design; learners open their own group's published copy.
        $design=$records->findActivity($id);
        if (!$design || $design['context_type']!=='design') { return []; }
        foreach ($groups as $group) {
            if (!is_int($group)||$group<1) { continue; }
            $scope='group:'.$group;
            try { $access->authorize('group',$scope,$teacher?'report':'participate',$teacher?null:$actor); }
            catch (\DomainException) { continue; }
            $table=$wpdb->prefix.'oj_primm_activities';
            $sql=$wpdb->prepare("SELECT id FROM $table WHERE context_type='group' AND context_id=%s AND status='active' AND JSON_UNQUOTE(JSON_EXTRACT(data_json,'$.shared_design_id'))=%s ORDER BY id DESC LIMIT 1",$scope,$id);
            $copy=(int)$wpdb->get_var($sql);
            if ($copy) { return [['ref'=>$ref,'group_id'=>$group,'kind'=>'PRIMM 활동','title'=>$design['title'],
                'url'=>($teacher?'/oj-console/addons/oj-primm?primm_stage=criteria&primm_scope='.$scope.'&primm_item=':'/oj-addons/oj-primm/learn?activity=').$copy]]; }
        }
        if ($teacher && (int)$design['creator_user_id']===$actor) {
            return [['ref'=>$ref,'group_id'=>0,'kind'=>'PRIMM 설계','title'=>$design['title'],'url'=>'/oj-console/addons/oj-primm#primm-design-'.$id]];
        }
        return [];
    }

    private static function read(array $q, int $actor, bool $teacher): array
    {
        global $wpdb;
        $access = new PlatformGateway(Plugin::runtime(...));
        try { $access->assertRole($teacher ? 'teach' : 'learn'); }
        catch (\DomainException) { return []; }
        $assess = $q['scope'] === 'assessments';
        $today = $assess && !$teacher && ($q['view'] ?? '') === 'today';
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $limit = min(200, max(0, (int) ($q['limit'] ?? 0)));
        $ref = $q['ref'] ?? '';
        if ($q['scope'] === 'resolve' && is_string($ref) && preg_match('/^primm\.design:([1-9]\d*)$/D',$ref,$m)) {
            return self::resolveDesign($actor,$teacher,$ref,(int)$m[1],$q['group_ids']??[],$access,Plugin::repository(),$wpdb);
        }
        $idFilter = null;
        if ($q['scope'] === 'resolve' || $ref !== '') {
            if (!is_string($ref) || !preg_match('/\Aprimm\.activity:([1-9][0-9]*)\z/', $ref, $m)
                || !($idFilter = filter_var($m[1], FILTER_VALIDATE_INT))) { return []; }
        }
        if (!$limit || !is_array($q['group_ids'] ?? null)) { return []; }
        $groups = array_unique(array_filter($q['group_ids'], static fn ($id) => is_int($id) && $id > 0));
        sort($groups, SORT_NUMERIC);
        $out = [];
        foreach ($groups as $group) {
            $context = 'group:' . $group;
            $gateway = Plugin::runtime()->contexts();
            $decision = $gateway->authorize(new AddonContextAccessRequestV1($actor, 'group', $context,
                $teacher ? 'report' : 'participate', $teacher ? null : $actor));
            if ($decision->code() === 'addon_context_unavailable') { throw new \UnexpectedValueException(); }
            $snapshot = $decision->snapshot();
            if (!$decision->isAllowed() || !$snapshot || $snapshot->type() !== 'group' || $snapshot->id() !== $context
                || $snapshot->lifecycleState() !== 'active') { continue; }
            $revision = $snapshot->revision();
            $table = $wpdb->prefix . 'oj_primm_activities';
            $from = "FROM {$table} WHERE context_type='group' AND context_id=%s AND status='active'";
            $args = [$context];
            $key = 'id';
            $columns = 'id, title';
            if ($idFilter !== null) { $from .= " AND {$key}=%d"; $args[] = $idFilter; }
            $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$from}", ...$args));
            if ($wpdb->last_error || !is_numeric($count)) { throw new \UnexpectedValueException(); }
            $count = (int) $count;
            if (!$count) { continue; }
            if ($assess && $teacher && ($q['view']??null)==='gradebook_candidates') {
                if ($offset >= $count) { $offset-=$count;continue; }
                $take=min($limit-count($out),$count-$offset);
                $items=$wpdb->get_results($wpdb->prepare("SELECT {$columns} {$from} ORDER BY {$key} DESC LIMIT %d OFFSET %d",...[...$args,$take,$offset]),ARRAY_A);
                if (!is_array($items)||$wpdb->last_error) throw new \UnexpectedValueException();
                foreach ($items as $item) $out[]=['ref'=>'primm.activity:'.$item['id'],'group_id'=>$group,'kind'=>'PRIMM 활동',
                    'title'=>$item['title'],'gradebook_default'=>true,'url'=>'/oj-console/addons/oj-primm?activity='.$item['id']];
                $offset=0;
                if (count($out)===$limit) return $out;
                continue;
            }
            // Member-major ordering lets an offset skip whole activity sets without reading evidence.
            $members = $assess && $teacher ? self::members($gateway, $actor, $context, $revision) : [$actor];
            $windows = $pairs = [];
            $remaining = $limit - count($out);
            foreach ($members as $student) {
                if ($offset >= $count) { $offset -= $count; continue; }
                $take = min($remaining, $count - $offset);
                $window = $offset . ':' . $take;
                if (!isset($windows[$window])) {
                    $sql = "SELECT {$columns} {$from} ORDER BY {$key} DESC LIMIT %d OFFSET %d";
                    $items = $wpdb->get_results($wpdb->prepare($sql, ...[...$args, $take, $offset]), ARRAY_A);
                    if (!is_array($items) || count($items) !== $take || $wpdb->last_error) { throw new \UnexpectedValueException(); }
                    $windows[$window] = $items;
                }
                $offset = 0;
                foreach ($windows[$window] as $item) { $pairs[] = [$student, $item]; }
                $remaining -= $take;
                if (!$remaining) { break; }
            }
            $evidence = $assess && $pairs ? self::attempts($pairs, $today) : [];
            foreach ($pairs as [$student, $item]) {
                $id = (int) $item['id'];
                $row = ['ref' => 'primm.activity:' . $id, 'group_id' => $group, 'kind' => 'PRIMM 활동',
                    'title' => $item['title'], 'context' => $snapshot->label(), 'url' => ($teacher ? '/oj-console/addons/oj-primm' : '/oj-addons/oj-primm/learn') . '?activity=' . $id];
                if ($assess) {
                    $attempt = $evidence[$id][$student] ?? null;
                    $row['student_id'] = $student;
                    $row['state'] = !$attempt ? 'not_started' : (($attempt['status'] ?? '') === 'process_complete' ? 'submitted' : 'not_submitted');
                    if (!$today) {
                        $row['assessment_version']=(string)$id;$row['submission_version']=(string)($attempt['version']??'');
                        $row['source_hash']=hash('sha256',json_encode([$id,$attempt],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                        $row['occurred_at']=$attempt['updated_at']??null;
                        $completed = count(array_intersect(array_keys(ObservationReport::STAGES), $attempt['completed_stages'] ?? []));
                        $row['progress_steps'] = ['completed' => $completed, 'total' => count(ObservationReport::STAGES)];
                        if ($attempt) {
                            $row['metrics'][] = ['label' => '완료한 단계', 'value' => $completed, 'unit' => '단계'];
                            if (!empty($attempt['verified_at']) && !empty($attempt['submission_id'])) {
                                $row['metrics'][] = ['label' => '제작 단계 제출 확인', 'value' => 1, 'unit' => '건'];
                            }
                        }
                    }
                }
                $out[] = $row;
                if (count($out) === $limit) { return $out; }
            }
        }
        return $out;
    }

    private static function attempts(array $pairs, bool $today): array
    {
        global $wpdb;
        $byActivity = $where = $args = $out = [];
        foreach ($pairs as [$student, $item]) { $byActivity[(int)$item['id']][] = $student; }
        foreach ($byActivity as $id => $students) {
            $slots = implode(',', array_fill(0, count($students), '%d'));
            $where[] = "(activity_id=%d AND user_id IN ($slots))";
            array_push($args, $id, ...$students);
        }
        // Home needs a state, not the student's saved source code and answers.
        $fields = $today ? "UPPER(JSON_TYPE(state_json)) AS json_kind,
            JSON_EXTRACT(state_json,'$.status') = JSON_EXTRACT('\"process_complete\"','$') AS completed" : 'state_json';
        $sql = "SELECT activity_id,user_id,$fields FROM {$wpdb->prefix}oj_primm_attempts WHERE " . implode(' OR ', $where);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) { throw new \UnexpectedValueException(); }
        foreach ($rows as $row) {
            if ($today && !in_array($row['json_kind'], ['ARRAY','OBJECT'], true)) { throw new \UnexpectedValueException(); }
            $state = $today ? ['status'=>((int)$row['completed'] === 1 ? 'process_complete' : null)]
                : json_decode($row['state_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($state)) { throw new \UnexpectedValueException(); }
            $out[$row['activity_id']][$row['user_id']] = $state;
        }
        return $out;
    }

    private static function members(object $gateway, int $actor, string $context, string $revision): \Generator
    {
        if (!$gateway instanceof AddonAssignmentRosterGatewayV1) { throw new \RuntimeException('Roster unavailable'); }
        $cursor = ''; $roster = null; $seen = [];
        do {
            $page = $gateway->listAssignmentLearners(new AddonAssignmentRosterQueryV1($actor, 'group', $context,
                $revision, $roster, $cursor, 50));
            if (!$page->isSuccessful() && $page->problem()?->code() === 'addon_context_denied') { throw new \DomainException('', 403); }
            if (!$page->isSuccessful() || !$page->rosterRevision() || ($roster !== null && $page->rosterRevision() !== $roster)) {
                throw new \RuntimeException('Roster changed');
            }
            foreach ($page->items() as $item) { yield (int) $item->learnerUserId(); }
            $roster = $page->rosterRevision(); $cursor = $page->nextCursor();
            if ($cursor !== '' && isset($seen[$cursor])) { throw new \RuntimeException('Repeated roster cursor'); }
            $seen[$cursor] = true;
        } while ($cursor !== '');
    }
}
