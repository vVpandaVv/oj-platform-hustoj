<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Addon\Context_Resolver;
use OjCodeLab\Database\Installer;
use WP_Error;

/** Teacher-only, per deployment and learner. Unsaved proposals are derived, never sent to a model. */
final class Special_Notes {
    private const SOURCES = ['code', 'output', 'reflection'];
    /** D-017: 특기사항 문장은 500자 안 (ML 실습 작성 방법). */
    public const TEXT_LIMIT = 500;

    /**
     * D-017: cheap per-learner note state for list badges (no evidence re-read):
     * none, draft (saved, not approved), approved, or stale when the latest
     * submission or its grade changed since the note was saved.
     *
     * @param array<int, array<string, mixed>|null> $latest Latest submission per learner.
     * @return array<int, array{state: string, text: string}>|WP_Error
     */
    public static function list_states(int $project, array $user_ids, array $latest): array|WP_Error {
        global $wpdb;
        $out = [];
        foreach ($user_ids as $uid) { $out[$uid] = ['state'=>'none', 'text'=>'']; }
        if (!$user_ids) { return $out; }
        $table = Installer::work_table();
        $in = implode(',', array_fill(0, count($user_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id, teacher_note FROM {$table} WHERE project_id=%d AND user_id IN ({$in}) AND note_revision > 0",
            array_merge([$project], $user_ids)), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { return self::error('교사 기록을 읽지 못했습니다.',500); }
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $doc = json_decode((string) $row['teacher_note'], true);
            if (!is_array($doc)) { continue; }
            $s = $latest[$uid] ?? null;
            $stale = !is_array($s) || (isset($doc['submission']) && ($doc['submission'] !== $s['id'] || $doc['gradeRevision'] !== $s['gradeRevision']));
            $state = $stale ? 'stale' : (!empty($doc['approved']) ? 'approved' : (trim((string) ($doc['text'] ?? '')) === '' ? 'none' : 'draft'));
            $out[$uid] = ['state'=>$state, 'text'=>(string) ($doc['text'] ?? '')];
        }
        return $out;
    }

    /** D-017: the approved, current note text a release may include, or null. */
    public static function releasable(array $p, int $learner, int $submission_id): ?string {
        if (($p['context']['type'] ?? '') !== 'group') { return null; }
        $s = self::inspect($p, $learner);
        if (is_wp_error($s) || $s['status'] !== 'saved' || !$s['approved'] || ($s['submission'] ?? null) !== $submission_id) { return null; }
        $text = trim((string) $s['text']);
        return $text === '' ? null : $text;
    }
    private const DIRECTIONS = ['process', 'implementation', 'reflection'];

    private static function error(string $message, int $status = 409): WP_Error {
        return new WP_Error('oj_code_lab_special_note', $message, ['status' => $status]);
    }

    public static function policy(mixed $input): array|WP_Error {
        if ($input === null) { return ['onClose'=>true, 'writeDraft'=>true, 'review'=>true, 'gradeHints'=>true, 'sources'=>self::SOURCES, 'direction'=>'process']; }
        if (!is_array($input) || !is_bool($input['onClose'] ?? null) || !is_bool($input['writeDraft'] ?? null)
            || !is_bool($input['review'] ?? true) || !is_bool($input['gradeHints'] ?? true)
            || !in_array($input['direction'] ?? null, self::DIRECTIONS, true) || !is_array($input['sources'] ?? null)
            || !array_is_list($input['sources']) || count($input['sources']) > 3) {
            return self::error('학생별 기록 설정을 확인하세요.', 400);
        }
        foreach ($input['sources'] as $key) {
            if (!in_array($key, self::SOURCES, true)) { return self::error('지원하지 않는 근거 종류입니다.', 400); }
        }
        return ['onClose'=>$input['onClose'], 'writeDraft'=>$input['writeDraft'],
            'review'=>$input['review'] ?? true,'gradeHints'=>$input['gradeHints'] ?? true,
            'sources'=>array_values(array_intersect(self::SOURCES, $input['sources'])), 'direction'=>$input['direction']];
    }

    private static function proof(array $project, array $s, array $policy): array {
        $hash = hash_init('sha256');
        hash_update($hash, wp_json_encode([$project['id'], $s['id'], $s['userId'], $s['gradeRevision'], $s['grade'], $s['score'], $policy['sources']]));
        $items = [];
        $add = static function (string $kind, string $label, string $text) use (&$items, $hash, $policy): void {
            if (!in_array($kind, $policy['sources'], true) || trim($text) === '') { return; }
            // Bind the complete original, even beyond the excerpts shown to the teacher.
            hash_update($hash, wp_json_encode([$kind,$label,hash('sha256',$text)]));
            if (count($items[$kind] ?? []) < 3) {
                $items[$kind][] = ['label'=>$label,'text'=>mb_strlen($text) > 240 ? mb_substr($text,0,240).'…' : $text];
            }
        };
        $starter = array_column($project['starter'], null, 'id');
        foreach ($s['snapshot'] as $i => $c) {
            if ($c['type'] !== 'code' || $c['role'] === 'guide') { continue; }
            $n = $i + 1;
            if ($c['role'] === 'work' && !$c['locked'] && $c['code'] !== ($starter[$c['id']]['code'] ?? null)) {
                $add('code', "코드 셀 {$n}", $c['code']);
            }
            foreach ($c['outputs'] as $out) {
                if (in_array($out['type'], ['stream','error'], true)) {
                    $add('output', "셀 {$n} 학생 실행 " . ($out['type'] === 'error' ? '오류' : '출력'), $out['text']);
                }
            }
        }
        foreach ($project['settings']['reflection'] ?? [] as $q) {
            $add('reflection', '회고 · '.$q['prompt'], $s['reflection'][$q['id']] ?? '');
        }
        $criteria = [];
        foreach ($project['rubric']['criteria'] ?? [] as $c) {
            $idx = $s['grade']['levels'][$c['id']] ?? null;
            if ($idx !== null && isset($c['levels'][$idx])) { $criteria[] = $c['title'].' · '.$c['levels'][$idx]['label']; }
        }
        $order = $policy['direction'] === 'reflection' ? ['reflection','code','output'] :
            ($policy['direction'] === 'implementation' ? ['code','output','reflection'] : ['output','code','reflection']);
        $proof = $sentences = [];
        foreach ($order as $kind) {
            if (empty($items[$kind])) { continue; }
            array_push($proof, ...$items[$kind]);
            $ex = $items[$kind][0];
            $sentences[] = match ($kind) {
                'code' => $ex['label'].'에 「'.$ex['text'].'」을 작성함.',
                'output' => $ex['label'].'으로 「'.$ex['text'].'」이 기록됨.',
                default => $ex['label'].'에 「'.$ex['text'].'」라고 기록함.',
            };
        }
        $evaluation = $criteria ? implode('; ', $criteria) : '총점 '.$s['score'].'점';
        if ($sentences) { $sentences[] = '이 제출의 교사 확정 평가: '.$evaluation.'.'; }
        return ['token'=>hash_final($hash), 'proof'=>$proof, 'evaluation'=>$evaluation,
            'proposal'=>$policy['writeDraft'] ? mb_substr(implode(' ', $sentences), 0, self::TEXT_LIMIT) : ''];
    }

    private static function stored(int $project, int $learner): array|WP_Error {
        global $wpdb;
        $table = Installer::work_table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT teacher_note, note_revision, note_included FROM {$table} WHERE project_id=%d AND user_id=%d",$project,$learner), ARRAY_A);
        if ($wpdb->last_error !== '') { return self::error('교사 기록을 읽지 못했습니다.',500); }
        $doc = isset($row['teacher_note']) ? json_decode($row['teacher_note'],true) : null;
        if (!is_array($doc) && (int)($row['note_revision'] ?? 0) > 0) { return self::error('저장된 기록을 확인할 수 없습니다.',500); }
        return ['revision'=>(int)($row['note_revision'] ?? 0),'doc'=>$doc,'included'=>!empty($row['note_included'])];
    }

    public static function inspect(array $p, int $learner, bool $prepare = false): array|WP_Error {
        $saved = self::stored($p['internalId'], $learner);
        if (is_wp_error($saved)) { return $saved; }
        $doc = $saved['doc'];
        $base = ['revision'=>$saved['revision'], 'approved'=>false, 'included'=>false, 'previousText'=>$doc['text'] ?? ''];
        $s = Submission_Repository::latest($p['internalId'], $learner);
        if (is_wp_error($s)) { return $s; }
        if (!$s) { return ['status'=>'missing'] + $base; }
        if (!Project_Schema::past_due($p['settings'], time())) { return ['status'=>'open'] + $base; }
        if ($s['gradedAt'] === null || $s['score'] === null) { return ['status'=>'ungraded'] + $base; }
        $s = Submission_Repository::find_with_snapshot($s['id']);
        if (!is_array($s)) { return self::error('최근 제출을 다시 확인하세요.'); }
        $base += ['submission'=>$s['id'],'attempt'=>$s['attemptNo'],'gradeRevision'=>$s['gradeRevision']];
        $policy = self::policy($p['settings']['specialNotes'] ?? null);
        if (is_wp_error($policy)) { return $policy; }
        if ($doc) {
            $ev = self::proof($p, $s, $doc['policy']);
            if ($ev['proof'] && hash_equals($doc['token'], $ev['token'])) {
                return ['status'=>'saved','text'=>$doc['text'],'observation'=>$doc['observation'],'policy'=>$doc['policy'],
                    'approved'=>$doc['approved'],'included'=>$doc['approved'] && $saved['included']] + $ev + $base;
            }
            if (!$prepare) { return ['status'=>'stale'] + $base; }
        }
        $ev = self::proof($p,$s,$policy);
        if (!$ev['proof']) { return ['status'=>'noEvidence'] + $base; }
        if (!$prepare && !$policy['onClose']) { return ['status'=>'waiting'] + $base; }
        return ['status'=>'draft','policy'=>$policy,'text'=>$ev['proposal'],'observation'=>''] + $ev + $base;
    }

    private const BULK_SKIP = ['missing'=>'제출한 노트북이 없습니다.','open'=>'활동이 아직 마감되지 않았습니다.',
        'ungraded'=>'최근 제출의 평가가 확정되지 않았습니다.','noEvidence'=>'선택한 종류의 학생 근거가 없습니다.',
        'waiting'=>'저장된 특기사항이 없습니다.','draft'=>'저장하지 않은 초안입니다. 학생별 특기사항에서 저장하세요.',
        'stale'=>'근거나 평가가 바뀌었습니다. 다시 대조해 저장하세요.'];

    /** D-016 bulk approval: '' for a saved, current, non-empty and unapproved note; otherwise why it is skipped. */
    public static function approval_block(array $s): string {
        if ($s['status'] !== 'saved') { return self::BULK_SKIP[$s['status']] ?? '승인할 수 없는 상태입니다.'; }
        if ($s['approved']) { return '이미 승인했습니다.'; }
        return trim((string) $s['text']) === '' ? '특기사항 본문이 비어 있습니다.' : '';
    }

    public static function change(array $p, int $learner, array $input, int $actor): array|WP_Error {
        global $wpdb;
        $action = $input['action'] ?? '';
        $s = self::inspect($p,$learner,true);
        if (is_wp_error($s)) { return $s; }
        if (!in_array($s['status'], ['draft','saved'],true) || $s['revision'] !== ($input['revision'] ?? null)
            || !is_string($input['token'] ?? null) || !hash_equals($s['token'],$input['token'])
            || $p['revision'] !== ($input['projectRevision'] ?? null)) {
            return self::error('설정·제출 근거·평가 또는 기록이 바뀌었습니다. 다시 열어 대조하세요.');
        }
        $text = $s['text']; $obs = $s['observation']; $approved = $s['approved']; $included = $s['included'];
        if ($action === 'save') {
            // D-017: editing an approved note is allowed and clears only its approval (and report inclusion).
            $text = $input['text'] ?? null; $obs = $input['observation'] ?? '';
            if (!is_string($text) || !is_string($obs) || mb_strlen($text)>self::TEXT_LIMIT || mb_strlen($obs)>1200
                || str_contains($text.$obs,"\0")) { return self::error('특기사항(500자)과 교사 관찰·평가 근거(1200자)를 확인하세요.',400); }
            $text = trim($text); $obs = trim($obs);
            if ($approved && ($text !== $s['text'] || $obs !== $s['observation'])) { $approved = $included = false; }
        } elseif ($action === 'approve' && $s['status'] === 'saved' && !$approved && $text !== '' && ($input['verified'] ?? false) === true) {
            $approved = true;
        } elseif ($action === 'withdraw' && $approved) {
            $approved = $included = false;
        } elseif (in_array($action,['include','exclude'],true) && $approved) {
            $included = $action === 'include';
        } else { return self::error('초안을 먼저 저장하고, 실제 근거를 대조하여 승인하세요.'); }
        $doc = wp_json_encode(['text'=>$text,'observation'=>$obs,'token'=>$s['token'],'policy'=>$s['policy'],
            'approved'=>$approved,'updatedBy'=>$actor,'updatedAt'=>current_time('mysql'),
            // D-017: lets list views spot a changed submission or grade without re-reading evidence.
            'submission'=>$s['submission'],'gradeRevision'=>$s['gradeRevision']], JSON_UNESCAPED_UNICODE);
        $work=Installer::work_table(); $subs=Installer::submissions_table(); $projects=Installer::projects_table();
        $changed = $wpdb->query($wpdb->prepare("UPDATE {$work} SET teacher_note=%s, note_included=%d, note_revision=note_revision+1
            WHERE project_id=%d AND user_id=%d AND submission_count=%d AND note_revision=%d
            AND EXISTS (SELECT 1 FROM {$subs} WHERE id=%d AND grade_revision=%d)
            AND EXISTS (SELECT 1 FROM {$projects} WHERE id=%d AND revision=%d AND context_type='group' AND context_id=%s)",
            $doc,(int)$included,$p['internalId'],$learner,$s['attempt'],$s['revision'],$s['submission'],$s['gradeRevision'],
            $p['internalId'],$p['revision'],$p['context']['id']));
        if ($changed === false) { return self::error('학생별 기록을 저장하지 못했습니다.',500); }
        return $changed === 1 ? self::inspect($p,$learner) : self::error('기록이 변경되었습니다. 다시 열어 대조하세요.');
    }

    /** The appendix is never embedded in the editable report body or served from a cached approval. */
    public static function included(array $p, int $actor, string $scope): array|WP_Error {
        global $wpdb;
        if (!Project_Schema::past_due($p['settings'], time())) { return []; }
        $table = Installer::work_table();
        $ids = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$table} WHERE project_id=%d AND note_included=1",$p['internalId']));
        if ($wpdb->last_error !== '') { return self::error('보고서 포함 기록을 읽지 못했습니다.',500); }
        if (!$ids) { return []; }
        $wanted=array_fill_keys($ids,true); $cursor=''; $rev=null; $seen=$result=[];
        do {
            if (isset($seen[$cursor]) || count($seen)>=100) { return self::error('전체 그룹 명단을 확인하지 못했습니다.'); }
            $seen[$cursor]=true;
            $page=Context_Resolver::learner_page($actor,'group',$p['context']['id'],$scope,$cursor,$rev);
            if (is_wp_error($page)) { return $page; }
            foreach ($page['ids'] as $uid) {
                if (!isset($wanted[$uid])) { continue; }
                $s=self::inspect($p,$uid);
                if (is_wp_error($s)) { return $s; }
                if ($s['included']) {
                    $user=get_userdata($uid);
                    $result[]=['userId'=>$uid,'name'=>$user ? $user->display_name : '#'.$uid,'text'=>$s['text']];
                }
            }
            $cursor=$page['nextCursor']; $rev=$page['rosterRevision'];
        } while ($cursor!=='');
        return $result;
    }
}
