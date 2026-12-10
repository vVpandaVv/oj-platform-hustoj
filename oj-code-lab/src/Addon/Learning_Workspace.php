<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Addon;

use OjCodeLab\Database\Installer;
use OjCodeLab\Projects\Project_Schema;
use OjCodeLab\Projects\Submission_Repository;
use OjCodeLab\Support\Capabilities;

/** Project deployments only: never expose free notebooks, templates, submissions or private notes. */
final class Learning_Workspace {
    private const UNAVAILABLE = '코드랩 프로젝트 자료를 조회할 수 없습니다.';

    public static function query(array $q): array {
        try { return self::read($q); }
        catch (\Throwable) { throw new \RuntimeException(self::UNAVAILABLE); }
    }

    private static function read(array $q): array {
        global $wpdb;
        $actor = get_current_user_id();
        $scope = $q['scope'] ?? '';
        $teacher = $q['teacher'] ?? null;
        if (!$teacher && in_array($q['view']??null,['gradebook_candidates','gradebook_selected'],true)) return [];
        $today = $scope === 'assessments' && $teacher === false && ($q['view'] ?? null) === 'today';
        if (!$actor || $actor !== ($q['actor_id'] ?? null) || !is_bool($teacher)
            || !in_array($scope,['choices','resolve','assessments'],true)
            || !($teacher ? Capabilities::can_manage_projects() : Capabilities::can_use())) { return []; }
        $left = min(100,max(0,(int)($q['limit'] ?? 0)));
        $skip = max(0,(int)($q['offset'] ?? 0));
        if (!$left) { return []; }
        $exact = '';
        if ($scope === 'resolve') {
            if (!is_string($q['ref'] ?? null) || !preg_match('/^code-lab:([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/D',$q['ref'],$m)) { return []; }
            $exact = $m[1]; $skip = 0; $left = 1;
            $table = Installer::projects_table();
            $template = $wpdb->get_row($wpdb->prepare("SELECT id,uuid,title,owner_user_id FROM {$table} WHERE kind='template' AND uuid=%s",$exact), ARRAY_A);
            if ($wpdb->last_error !== '') { throw new \RuntimeException(self::UNAVAILABLE); }
            if ($template !== null) { return self::resolveTemplate($q,$actor,$teacher,$template); }
        }
        $out = []; $pairs = []; $rubrics = [];
        $groups = array_values(array_unique(array_filter($q['group_ids'] ?? [], static fn($id) => is_int($id) && $id > 0)));
        sort($groups, SORT_NUMERIC);
        foreach (['group'=>$groups,'class'=>$scope === 'assessments' ? [] : [$q['class_id'] ?? 0]] as $type=>$ids) {
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) { continue; }
                $key = "$type:$id";
                $rev = Context_Resolver::authorize($actor,$type,$key,$teacher ? 'evaluate' : 'participate',$teacher ? null : $actor,true);
                if ($rev === null) { continue; }
                $table = Installer::projects_table();
                $where = $wpdb->prepare("FROM {$table} WHERE kind='assignment' AND status='published'
                    AND published_at IS NOT NULL AND context_type=%s AND context_id=%s",$type,$key);
                if ($exact !== '') { $where .= $wpdb->prepare(' AND uuid=%s',$exact); }
                $count = $wpdb->get_var("SELECT COUNT(*) ".$where);
                if ($wpdb->last_error !== '' || !is_numeric($count)) { throw new \RuntimeException(self::UNAVAILABLE); }
                $count = (int)$count;
                if (!$count) { continue; }
                if ($scope==='assessments' && ($q['view']??null)==='gradebook_candidates') {
                    if ($skip >= $count) { $skip-=$count;continue; }
                    $take=min($left,$count-$skip);
                    $rows=$wpdb->get_results('SELECT uuid,title '.$where.$wpdb->prepare(' ORDER BY id LIMIT %d OFFSET %d',$take,$skip),ARRAY_A);
                    if (!is_array($rows)||$wpdb->last_error!=='') throw new \RuntimeException(self::UNAVAILABLE);
                    foreach ($rows as $p) $out[]=['ref'=>'code-lab:'.$p['uuid'],'title'=>$p['title'],'group_id'=>$id,
                        'kind'=>'코드랩 프로젝트','gradebook_default'=>true,
                        'url'=>'/oj-console/addons/oj-code-lab/projects?view=assignment&id='.rawurlencode($p['uuid'])];
                    $skip=0;$left-=count($rows);
                    if (!$left) return $out;
                    continue;
                }
                $assess = $scope === 'assessments';
                $roster = $assess && $teacher;
                // Offset counts output rows, not projects: one learner's projects are contiguous.
                $cursor = ''; $snapshot = null; $seen = []; $windows = [];
                do {
                    if (isset($seen[$cursor])) { throw new \RuntimeException(self::UNAVAILABLE); }
                    $seen[$cursor] = true;
                    $page = $roster ? Context_Resolver::learner_page($actor,$type,$key,$rev,$cursor,$snapshot,true)
                        : ['ids'=>[$actor],'nextCursor'=>'','rosterRevision'=>null];
                    if (is_wp_error($page)) {
                        if ($page->get_error_code() === 'oj_code_lab_roster_denied') { return []; }
                        throw new \RuntimeException(self::UNAVAILABLE);
                    }
                    $next = $page['nextCursor'];
                    if ($next !== '' && !$page['ids']) { throw new \RuntimeException(self::UNAVAILABLE); }
                    $cursor = $next; $snapshot = $page['rosterRevision'];
                    if ($skip >= count($page['ids'])*$count) { $skip -= count($page['ids'])*$count; continue; }
                    foreach ($page['ids'] as $student) {
                        if ($skip >= $count) { $skip -= $count; continue; }
                        $take = min($left,$count-$skip); $window = "$skip:$take";
                        if (!isset($windows[$window])) {
                            $fields = $assess && !$today ? ',rubric,revision' : '';
                            $rows = $wpdb->get_results('SELECT id,uuid,title,context_label,settings'.$fields.' '.$where
                                .$wpdb->prepare(' ORDER BY id LIMIT %d OFFSET %d',$take,$skip), ARRAY_A);
                            if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) !== $take) { throw new \RuntimeException(self::UNAVAILABLE); }
                            $windows[$window] = $rows;
                        }
                        $skip = 0;
                        foreach ($windows[$window] as $p) {
                            $urlId = rawurlencode($p['uuid']);
                            $row = ['ref'=>'code-lab:'.$p['uuid'],'title'=>$p['title'],'kind'=>'코드랩 프로젝트',
                                'url'=>$teacher ? '/oj-console/addons/oj-code-lab/projects?view=assignment&id='.$urlId : '/oj-addons/oj-code-lab/project?id='.$urlId,
                                'group_id'=>$type === 'group' ? $id : 0,'context'=>(string)$p['context_label']];
                            $due = json_decode($p['settings'],true,512,JSON_THROW_ON_ERROR)['dueAt'] ?? null;
                            if ($due) { $row['due_at'] = $due; } // Code Lab stores WordPress-local time.
                            if ($assess) {
                                if (!$today && isset($p['revision'])) $row['assessment_version']=(string)$p['revision'];
                                $pairs[] = [(int)$p['id'], $student];
                                if (!$today) { $rubrics[$p['id']] ??= json_decode($p['rubric'],true,512,JSON_THROW_ON_ERROR); }
                            }
                            $out[] = $row;
                            if (--$left === 0) { return self::finish($out,$pairs,$rubrics,$teacher,$today); }
                        }
                    }
                } while ($cursor !== '');
            }
        }
        return self::finish($out,$pairs,$rubrics,$teacher,$today);
    }

    /** A restored class keeps the new template's stable identity across later group deployments. */
    private static function resolveTemplate(array $q, int $actor, bool $teacher, array $template): array {
        global $wpdb;
        $groups = array_values(array_unique(array_filter($q['group_ids'] ?? [], static fn($id)=>is_int($id) && $id>0)));
        $scopes = $args = [];
        foreach (['group'=>$groups,'class'=>[$q['class_id'] ?? 0]] as $type=>$ids) {
            foreach ($ids as $id) {
                if (!is_int($id) || $id<1) { continue; }
                $key = $type.':'.$id;
                if (Context_Resolver::authorize($actor,$type,$key,$teacher ? 'evaluate' : 'participate',$teacher ? null : $actor,true) === null) { continue; }
                $scopes[] = '(context_type=%s AND context_id=%s)';
                array_push($args,$type,$key);
            }
        }
        if ($scopes) {
            $table = Installer::projects_table();
            $row = $wpdb->get_row($wpdb->prepare("SELECT uuid,title,context_type,context_id,context_label,settings FROM {$table}
                WHERE source_id=%d AND kind='assignment' AND status='published' AND published_at IS NOT NULL AND ("
                .implode(' OR ',$scopes).') ORDER BY published_at DESC,id DESC LIMIT 1',(int)$template['id'],...$args),ARRAY_A);
            if ($wpdb->last_error !== '') { throw new \RuntimeException(self::UNAVAILABLE); }
            if (is_array($row)) {
                $urlId = rawurlencode($row['uuid']);
                $result = ['ref'=>$q['ref'],'title'=>$row['title'],'kind'=>'코드랩 프로젝트','context'=>$row['context_label'],
                    'group_id'=>$row['context_type']==='group' ? (int)substr($row['context_id'],6) : 0,
                    'url'=>($teacher ? '/oj-console/addons/oj-code-lab/projects?view=assignment&id=' : '/oj-addons/oj-code-lab/project?id=').$urlId];
                $due = json_decode($row['settings'],true,512,JSON_THROW_ON_ERROR)['dueAt'] ?? null;
                if ($due) { $result['due_at']=$due; }
                return [$result];
            }
        }
        if ($teacher && (int)$template['owner_user_id']===$actor) {
            return [['ref'=>$q['ref'],'title'=>$template['title'],'kind'=>'코드랩 프로젝트 작업본','context'=>'배정 전',
                'group_id'=>0,'url'=>'/oj-console/addons/oj-code-lab/projects/templates?view=editor&id='.rawurlencode($template['uuid'])]];
        }
        return [];
    }

    private static function finish(array $out, array $pairs, array $rubrics, bool $teacher, bool $today): array {
        if ($pairs) {
            $grades = Submission_Repository::workspace_page($pairs,$teacher,$today);
            foreach ($pairs as $i=>[$project,$student]) {
                $out[$i] += self::assessment($grades[$i],$rubrics[$project] ?? [],$student,$teacher,$today);
            }
            if (!$teacher && !$today) {
                $publications=Runtime_Bridge::publications(array_map(static fn($r)=>substr($r['ref'],9),$out),get_current_user_id());
                foreach($out as &$row){
                    $publication=$publications[substr($row['ref'],9)]??null;
                    if(($publication['publicationManaged']??false)!==true)continue;
                    unset($row['score'],$row['max_score'],$row['rubric'],$row['approved_feedback'],$row['approved_note']);
                    $row['state']=$publication['published']?'published':(($row['state']??'')==='published'?'submitted':$row['state']);
                    $snapshot=$publication['publication']??[];
                    if(isset($snapshot['score'])){$row['score']=$snapshot['score']['total'];$row['max_score']=$snapshot['score']['maximum'];}
                    foreach($snapshot['rubric']??[] as $c)$row['rubric'][]=['label'=>$c['title'],'score'=>$c['score'],'max_score'=>$c['maximum']];
                    foreach(['feedback','note'] as $kind)if(isset($snapshot[$kind]['body']))$row['approved_'.$kind]=$snapshot[$kind]['body'];
                }
                unset($row);
            }
        }
        return $out;
    }

    private static function assessment(array $s, array $rubric, int $student, bool $teacher, bool $today): array {
        $row = ['student_id'=>$student,'state'=>'submitted'];
        if ($s['submission_id'] === null) {
            $row['state'] = $s['work_id'] === null ? 'not_started' : 'not_submitted'; return $row;
        }
        if ($today) { return $row; }
        if ($teacher) {
            if ($s['graded_at'] === null || !is_numeric($s['score'])) { return $row; }
            $row['state'] = $s['released_at'] === null ? 'confirmed' : 'published';
            $grade = ['score'=>$s['score'],'grade'=>json_decode($s['grade'],true,512,JSON_THROW_ON_ERROR)];
        } else {
            $grade = Submission_Repository::public_snapshot($s,true);
            if (!is_numeric($grade['score'] ?? null)) { return $row; }
            $row['state'] = 'published';
        }
        $row['score'] = (float)$grade['score'];
        if (isset($s['attempt_no'])) $row['submission_version']=(string)$s['attempt_no'];
        if (is_string($s['content_hash']??null) && preg_match('/^[a-f0-9]{64}$/D',$s['content_hash'])) $row['source_hash']=$s['content_hash'];
        if (!empty($s['submitted_at'])) $row['occurred_at']=$s['submitted_at'];
        $public=Submission_Repository::public_snapshot($s,true);
        if ($teacher) {
            $raw=json_decode($s['grade'],true,512,JSON_THROW_ON_ERROR);
            if (($raw['feedbackApproved']??true)===true && is_string($s['feedback']??null)) $row['approved_feedback']=$s['feedback'];
            if ($s['released_at']!==null && is_string($public['note']??null)) $row['approved_note']=$public['note'];
        } else {
            if (($public['feedbackApproved']??false)===true && is_string($public['feedback']??null)) $row['approved_feedback']=$public['feedback'];
            if (is_string($public['note']??null)) $row['approved_note']=$public['note'];
        }
        $row['max_score'] = Project_Schema::max_score($rubric);
        foreach ($rubric['criteria'] ?? [] as $c) {
            $idx = $grade['grade']['levels'][$c['id']] ?? null;
            if ($idx !== null && isset($c['levels'][$idx]['points'],$c['levels'][0]['points'])) {
                $row['rubric'][] = ['label'=>$c['title'],'score'=>(float)$c['levels'][$idx]['points'],'max_score'=>(float)$c['levels'][0]['points']];
            }
        }
        return $row;
    }
}
