<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonCapabilityKeyV1, AddonContextAccessRequestV1, AddonAssignmentRosterGatewayV1, AddonAssignmentRosterQueryV1};
use OJ\EssayInterview\Core\Plugin;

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
            if ($error instanceof \DomainException && $error->getCode() === 403) { return []; }
            // Do not expose SQL, private source data or a chained storage exception to the catalog.
            throw new \RuntimeException('학습 작업공간 자료를 조회하지 못했습니다.');
        }
    }

    private static function read(array $q, int $actor, bool $teacher): array
    {
        global $wpdb;
        $runtime = Plugin::runtime();
        if (!$runtime || $runtime->snapshot()->status() !== 'accepted'
            || !current_user_can(AddonCapabilityKeyV1::wordpress($teacher ? Plugin::TEACH : Plugin::LEARN))) { return []; }
        $access = $runtime->contexts();
        $assess = $q['scope'] === 'assessments';
        $today = $assess && !$teacher && ($q['view'] ?? '') === 'today';
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $limit = min(200, max(0, (int) ($q['limit'] ?? 0)));
        $ref = $q['ref'] ?? '';
        $idFilter = null;
        $design = false;
        if ($q['scope'] === 'resolve' || $ref !== '') {
            if (!is_string($ref) || !preg_match('/\Aessay\.(target|design):([1-9][0-9]*)\z/', $ref, $m)
                || !($idFilter = filter_var($m[2], FILTER_VALIDATE_INT))) { return []; }
            $design = $m[1] === 'design';
        }
        if (!$limit || !is_array($q['group_ids'] ?? null)) { return []; }
        if ($design && $teacher && $q['scope'] === 'resolve') {
            $item = $wpdb->get_row($wpdb->prepare("SELECT title,topic FROM {$wpdb->prefix}oj_essay_assignments
                WHERE id=%d AND teacher_id=%d AND archived=0", $idFilter, $actor), ARRAY_A);
            if ($wpdb->last_error) { throw new \UnexpectedValueException(); }
            if (!$item) { return []; }
            return [['ref'=>$ref, 'group_id'=>0, 'kind'=>'논술 문답', 'title'=>$item['title'] ?: $item['topic'],
                'url'=>'/oj-console/addons/oj-essay-interview?assignment_id='.$idFilter]];
        }
        $groups = array_unique(array_filter($q['group_ids'], static fn ($id) => is_int($id) && $id > 0));
        sort($groups, SORT_NUMERIC);
        $out = [];
        foreach ($groups as $group) {
            $context = 'group:' . $group;
            $decision = $access->authorize(new AddonContextAccessRequestV1($actor, 'group', $context,
                $teacher ? 'assign' : 'participate', $teacher ? null : $actor));
            if ($decision->code() === 'addon_context_unavailable') { throw new \UnexpectedValueException(); }
            $snapshot = $decision->snapshot();
            if (!$decision->isAllowed() || !$snapshot || $snapshot->type() !== 'group' || $snapshot->id() !== $context
                || $snapshot->lifecycleState() !== 'active') { continue; }
            $revision = $snapshot->revision();
            $base = $wpdb->prefix . 'oj_essay_';
            $from = "FROM {$base}targets t JOIN {$base}assignments a ON a.id=t.assignment_id
                WHERE a.status='deployed' AND t.context_type='group' AND t.context_id=%s";
            $args = [$context];
            if ($teacher) {
                $from .= ' AND a.teacher_id=%d';
                $args[] = $actor;
                if ($q['scope'] === 'choices') { $from .= ' AND a.archived=0'; }
            }
            else {
                $from .= " AND a.archived=0 AND EXISTS (SELECT 1 FROM {$base}sessions s WHERE s.assignment_id=a.id AND s.target_id=t.id AND s.student_id=%d)";
                $args[] = $actor;
            }
            $key = $design ? 'a.id' : 't.id';
            $columns = 't.id, a.id AS assignment_id, a.revision AS assessment_version, a.title, a.topic, t.label, t.closes_at';
            if ($assess && $teacher && ($q['view']??null)==='gradebook_candidates') $columns.=',a.archived';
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
                foreach ($items as $item) {
                    $row=['ref'=>'essay.target:'.$item['id'],'group_id'=>$group,'kind'=>'논술 문답',
                        'title'=>$item['title']!==''?$item['title']:$item['topic'],'gradebook_default'=>!(bool)$item['archived'],
                        'url'=>'/oj-console/addons/oj-essay-interview?assignment_id='.$item['assignment_id'].'&target_id='.$item['id']];
                    if ($item['archived']) $row['gradebook_note']='보관한 평가입니다. 직접 선택하면 기존 평가 기록을 표시합니다.';
                    $out[]=$row;
                }
                $offset=0;
                if (count($out)===$limit) return $out;
                continue;
            }
            // Member-major ordering lets an offset skip whole activity sets without reading evidence.
            $members = $assess && $teacher ? self::members($access, $actor, $context, $revision) : [$actor];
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
            $evidence = $assess && $pairs ? self::sessions($base, $pairs, $teacher, $today) : [];
            $publications=[];
            if($assess&&!$teacher&&!$today){$contexts=[];foreach($pairs as [$student,$item])$contexts[]=WorkflowPublication::context((int)$item['assignment_id'],(int)$item['id'],$student);$publications=WorkflowPublication::many($actor,$contexts);}
            foreach ($pairs as [$student, $item]) {
                $assignment = (int) $item['assignment_id'];
                $row = ['ref' => $design ? $ref : 'essay.target:' . $item['id'], 'group_id' => $group, 'kind' => '논술 문답',
                    'title' => $item['title'] !== '' ? $item['title'] : $item['topic'], 'context' => $item['label'],
                    'url' => ($teacher ? '/oj-console/addons/oj-essay-interview' : '/oj-addons/oj-essay-interview/learn')
                        . '?assignment_id=' . $assignment];
                if ($item['closes_at'] !== null) { $row['due_at'] = get_date_from_gmt($item['closes_at']); }
                if ($assess) {
                    $session = $evidence[$item['id']][$student] ?? null;
                    $row += ['student_id' => $student] + self::evidence($session, $teacher, $item['closes_at'], $today);
                    $public=$publications['essay.target:'.$item['id']]??null;
                    if(!$teacher&&!$today&&($public['publicationManaged']??false)){
                        unset($row['score'],$row['max_score'],$row['rubric']);
                        $row['state']=$session&&$session['status']==='graded'?'submitted':($row['state']==='published'?'submitted':$row['state']);
                        if($public['published']&&is_array($public['publication']??null)){
                            $snapshot=$public['publication'];$row['state']='published';$row['url']='/assessments/result?'.http_build_query(WorkflowPublication::context($assignment,(int)$item['id'],$student));
                            if(in_array('score',$snapshot['fields']??[],true)&&isset($snapshot['score'])){$row['score']=$snapshot['score']['total'];$row['max_score']=$snapshot['score']['maximum'];}
                            if(in_array('rubric',$snapshot['fields']??[],true))foreach($snapshot['rubric']??[] as $i)$row['rubric'][]=['label'=>$i['title']??$i['label']??$i['id']??'평가 항목','score'=>$i['score']??null,'max_score'=>$i['maximum']??$i['max']??null];
                        }
                    }
                    if(!$today)$row['assessment_version']=(string)($item['assessment_version']??'');
                }
                $out[] = $row;
                if (count($out) === $limit) { return $out; }
            }
        }
        return $out;
    }

    /** Only page pairs from the authorized roster; never load newer drafts as a learner's published grade. */
    private static function sessions(string $base, array $pairs, bool $teacher, bool $today): array
    {
        global $wpdb;
        $targets = $where = $args = $out = [];
        foreach ($pairs as [$student, $item]) {
            $targets[(int)$item['id']]['assignment'] = (int)$item['assignment_id'];
            $targets[(int)$item['id']]['students'][] = $student;
        }
        foreach ($targets as $id => $target) {
            $slots = implode(',', array_fill(0, count($target['students']), '%d'));
            $where[] = "(s.assignment_id=%d AND s.target_id=%d AND s.student_id IN ($slots))";
            array_push($args, $target['assignment'], $id, ...$target['students']);
        }
        $marks = $teacher ? 's.reviewed_by, s.teacher_grade, s.grade,' : '';
        $transcript = $today ? "CASE WHEN s.status='graded' THEN s.transcript ELSE '[]' END AS transcript" : 's.transcript';
        $sql = "SELECT s.id AS session_id,s.attempt,s.finished_at,s.target_id,s.student_id,s.status,$transcript, {$marks} s.published_grade FROM {$base}sessions s
            WHERE (" . implode(' OR ', $where) . ") AND s.id=(SELECT latest.id FROM {$base}sessions latest
            WHERE latest.assignment_id=s.assignment_id AND latest.target_id=s.target_id AND latest.student_id=s.student_id
            ORDER BY latest.attempt DESC,latest.id DESC LIMIT 1)";
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) { throw new \UnexpectedValueException(); }
        foreach ($rows as $row) { $out[$row['target_id']][$row['student_id']] = $row; }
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

    private static function evidence(?array $session, bool $teacher, ?string $closes, bool $today): array
    {
        $missing = $closes !== null && $closes <= gmdate('Y-m-d H:i:s') ? 'not_submitted' : 'not_started';
        // Overlapping groups and late joins do not necessarily get a session for this target.
        if (!$session) { return ['state' => 'unavailable']; }
        $answers = count(array_filter(json_decode($session['transcript'], true) ?: [], static fn ($m) =>
            ($m['role'] ?? '') === 'student' && trim($m['text'] ?? '') !== ''));
        $state = $session['status'] === 'assigned' ? $missing : ($session['status'] === 'graded' && $answers ? 'submitted' : 'not_submitted');
        $result = ['state' => $state];
        if (!$today) { $result['metrics'] = [['label' => '학생 답변', 'value' => $answers, 'unit' => '개']]; }
        $public = json_decode($session['published_grade'] ?? '', true);
        $confirmed = $teacher && (int) $session['reviewed_by'] > 0 ? json_decode($session['teacher_grade'] ?? '', true) : null;
        $proposal = $teacher ? json_decode($session['grade'] ?? '', true) : null;
        $grade = $confirmed ?? $public ?? $proposal;
        if (($grade['mode'] ?? '') === 'socratic' && !Grading::gradeComplete($grade)) {
            $result['assessment_state'] = 'pending';
            return $result;
        }
        if (!is_array($grade) || !is_numeric($grade['total'] ?? null) || !is_numeric($grade['max'] ?? null)) { return $result; }
        // D-017: a published copy also records what was shared; compare the grade itself.
        $bare = is_array($public) ? array_diff_key($public, ['publish' => 1, 'note' => 1]) : null;
        $result['state'] = $public !== null && ($grade === $public || $grade === $bare) ? 'published' : ($confirmed !== null ? 'confirmed' : 'draft');
        if ($today) { return $result; }
        $result['submission_version']=(string)($session['session_id']??'').':'.(string)($session['attempt']??'');
        $result['source_hash']=hash('sha256',json_encode([$session['session_id']??null,$session['attempt']??null,$session['transcript'],$grade['total'],$grade['max'],$grade['items']??[]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $result['occurred_at']=$session['finished_at']??null;
        if($teacher&&$confirmed!==null&&Grading::feedbackApproved($confirmed))$result['approved_feedback']=implode("\n\n",array_filter(Grading::feedbackSummary($confirmed)));
        if (($grade['mode'] ?? '') === 'socratic') {
            $result['assessment_state'] = $grade['assessmentStatus'] ?? 'proposed';
            $result['base_score_count'] = (int) ($grade['baseScoreCount'] ?? 0);
        }
        $result['score'] = (float) $grade['total'];
        $result['max_score'] = (float) $grade['max'];
        // A learner never sees criterion scores the publication left out.
        $items = !$teacher && $grade === $public && Grading::publication($public)['scores'] === 'total' ? [] : ($grade['items'] ?? []);
        foreach ($items as $item) {
            if (isset($item['label']) && is_numeric($item['score'] ?? null) && is_numeric($item['max'] ?? null)) {
                $result['rubric'][] = ['label' => $item['label'], 'score' => (float) $item['score'], 'max_score' => (float) $item['max']];
            }
        }
        return $result;
    }
}
