<?php
declare(strict_types=1);
namespace OjPrimm\Storage;

use DomainException;
use RuntimeException;
use OjPrimm\Application\ObservationReport;

final class ReportJournal
{
    public function __construct(private readonly object $db) {}
    private function table(): string { return $this->db->prefix . 'oj_primm_reports'; }
    private function members(array $s): string { return ',' . implode(',', $s['members']) . ','; }

    public function settings(int $id): array
    {
        // Real teacher IDs are positive. The reserved (0,0) stream holds deployment settings only.
        $row=$this->db->get_row($this->db->prepare('SELECT revision,body FROM '.$this->table().' WHERE activity_id=%d AND teacher_id=0 AND student_id=0 ORDER BY revision DESC LIMIT 1',$id),ARRAY_A);
        if ($this->db->last_error!=='') {throw new RuntimeException('세부 설정 조회 오류');}
        return $row ? ['revision'=>(int)$row['revision']]+json_decode($row['body'],true,8,JSON_THROW_ON_ERROR)+ObservationReport::defaults() : ['revision'=>0]+ObservationReport::defaults();
    }

    public function saveSettings(int $id,array $input): array
    {
        $before=$this->settings($id);
        if (($input['revision']??null)!==$before['revision']) {throw new DomainException('다른 창에서 설정을 변경했습니다. 다시 열어 주세요.');}
        $stages=$input['stages']??null;
        if (!is_bool($input['prepare']??null) || !in_array($input['direction']??null,['process','citation'],true) || !is_array($stages) ||
            count($stages)>5 || count(array_filter($stages,'is_string'))!==count($stages) || array_diff($stages,array_keys(ObservationReport::STAGES))) {throw new DomainException('기록 설정 값을 확인하세요.');}
        $data=['prepare'=>$input['prepare'],'direction'=>$input['direction'],'stages'=>array_values(array_intersect(array_keys(ObservationReport::STAGES),$stages))];
        foreach(['write_draft','design_review'] as $key){$value=$input[$key]??$before[$key];if(!is_bool($value)){throw new DomainException('기록·검토 설정 값을 확인하세요.');}$data[$key]=$value;}
        if (!$this->db->insert($this->table(),['activity_id'=>$id,'teacher_id'=>0,'student_id'=>0,'revision'=>$before['revision']+1,'members'=>'','body'=>json_encode($data,JSON_THROW_ON_ERROR),'saved_at'=>gmdate('Y-m-d H:i:s')])) {throw new DomainException('설정을 저장하지 못했습니다. 다시 열어 주세요.');}
        return $this->settings($id);
    }

    private static function valid(array $snapshot,array $sources): bool
    {
        return $snapshot!==[] && array_intersect_key($sources,$snapshot)===$snapshot;
    }

    /** Fingerprints of the stages this activity uses for 특기사항, and their token (null without completed evidence). */
    private static function evidence(array $s): array
    {
        $selected=array_intersect_key($s['sources'][$s['student']]??[],array_flip($s['policy']['stages']));
        return [$selected,$selected ? hash('sha256',json_encode($selected,JSON_THROW_ON_ERROR)) : null];
    }

    /**
     * 특기사항 (observation) state, independent of the result, feedback and release states.
     * `approved` keeps its pre-D-016 meaning here: the teacher approved this 특기사항 against the stored sources.
     * A saved draft is bulk-approvable only when it was saved while the teacher saw the current evidence.
     */
    public static function noteState(?array $body, array $s): array
    {
        [, $token]=self::evidence($s);
        $filled=trim((string)($body['observation']??''))!=='';
        $marked=!empty($body['approved']); $approved=$marked && self::valid($body['sources']??[],$s['sources'][$s['student']]??[]);
        $reason=match(true){
            !$filled=>'저장한 특기사항 없음',
            $approved=>'이미 승인됨',
            $token===null=>'과정 완료 근거 없음',
            !is_string($body['observation_token']??null)=>'최신 근거로 저장한 기록 없음(보고서에서 확인 후 저장)',
            !hash_equals($body['observation_token'],$token)=>'근거 변경으로 특기사항 재확인 필요',
            // D-017: 특기사항 approval follows the score (stage-completion result) approval, like 피드백 and 공개.
            !self::states($body ?? ['result_approved'=>false],$s)['result_approved']=>'점수(완료 결과) 미승인',
            default=>'',
        };
        $state=!$filled ? 'none' : ($approved ? 'approved' : ($marked ? 'stale' : 'draft'));
        return ['note_filled'=>$filled,'note_approved'=>$approved,'note_stale'=>$marked&&!$approved,'note_reason'=>$reason,'note_state'=>$state];
    }

    private function appendix(array $s): array
    {
        $table=$this->table();
        $sql="SELECT r.student_id,r.body FROM $table r JOIN (SELECT student_id,MAX(revision) AS rev FROM $table WHERE activity_id=%d AND teacher_id=%d AND student_id>0 GROUP BY student_id) latest ON latest.student_id=r.student_id AND latest.rev=r.revision WHERE r.activity_id=%d AND r.teacher_id=%d ORDER BY r.student_id";
        $rows=$this->db->get_results($this->db->prepare($sql,$s['activity'],$s['teacher'],$s['activity'],$s['teacher']),ARRAY_A);
        if (!is_array($rows)||$this->db->last_error!=='') {throw new RuntimeException('보고서 포함 기록 조회 오류');}
        $notes=[];
        foreach($rows as $row){
            $uid=(int)$row['student_id']; if(!isset($s['labels'][$uid])){continue;}
            $r=json_decode($row['body'],true,8,JSON_THROW_ON_ERROR);
            if(!empty($r['approved'])&&!empty($r['include'])&&self::valid($r['sources']??[],$s['sources'][$uid]??[])){$notes[]=['student_id'=>$uid,'label'=>$s['labels'][$uid],'note'=>$r['observation']];}
        }
        return $notes;
    }

    public function read(array $s): array
    {
        $rows = $this->db->get_results($this->db->prepare('SELECT revision,members,body,saved_at FROM ' . $this->table()
            . ' WHERE activity_id=%d AND teacher_id=%d AND student_id=%d ORDER BY revision DESC LIMIT 5',
            $s['activity'], $s['teacher'], $s['student']), ARRAY_A);
        if (!is_array($rows) || (string) $this->db->last_error !== '') { throw new RuntimeException('보고서 조회 오류'); }
        $visible = [];
        foreach ($rows as $row) {
            if ($row['members'] !== $this->members($s)) { continue; }
            $visible[] = ['revision'=>(int)$row['revision'],'saved_at'=>$row['saved_at'].'Z'] + json_decode($row['body'], true, 8, JSON_THROW_ON_ERROR);
        }
        $source=$s['sources'][$s['student']]??[];
        [, $evidence]=self::evidence($s);
        foreach($visible as &$r){if($s['student']){$r['states']=self::states($r,$s);}if($s['student']&&!empty($r['approved'])&&!self::valid($r['sources']??[],$source)){$r['approved']=$r['include']=false;$r['stale']=true;} unset($r['sources'],$r['result_token']);} unset($r);
        return ['revision'=>(int)($rows[0]['revision'] ?? 0), 'binding'=>hash('sha256',$this->members($s)),
            'evidence_token'=>$evidence,
            'included_notes'=>$s['student'] ? [] : $this->appendix($s),
            'label'=>$s['label'], 'title'=>$s['title'], 'current'=>(($visible[0]['revision'] ?? null) === (int)($rows[0]['revision'] ?? 0) ? $visible[0] : null), 'versions'=>$visible];
    }

    public function save(array $s, array $input): array
    {
        $current = $this->read($s);
        if (($input['revision'] ?? null) !== $current['revision'] || ($input['binding'] ?? null) !== $current['binding']) {
            throw new DomainException('다른 창에서 보고서나 명단이 변경되었습니다. 다시 열어 주세요.');
        }
        // 1.5.1 (D-017): the report step saves 피드백 and 특기사항 separately. A part keeps the other part's saved text and states.
        $part = $input['part'] ?? 'all';
        if (!in_array($part, ['all','feedback','note'], true) || ($part !== 'all' && !$s['student'])) { throw new DomainException('저장할 보고서 항목을 확인해 주세요.'); }
        $latest = $s['student'] ? $this->latest($s) : ['body'=>null,'saved_at'=>'','revision'=>0];
        $raw = $current['current'] ? $latest['body'] : null;
        $body = [];
        $limits = ['basis'=>120000,'observation'=>18000,'next'=>18000] + ($s['student'] ? ['strengths'=>18000,'try_next'=>18000,'summary'=>18000] : []);
        foreach ($limits as $field=>$limit) {
            $owned = $part === 'all' || ($part === 'note') === in_array($field, ['basis','observation'], true);
            if (!$owned) { $value = (string) ($raw[$field] ?? ''); }
            elseif ($part === 'all' && in_array($field, ['basis','observation','next'], true)) { $value = $input[$field] ?? null; }
            // Older clients and part saves may omit a field; keep the saved text instead of erasing it.
            else { $value = $input[$field] ?? ($raw[$field] ?? ''); }
            if (!is_string($value) || strlen($value) > $limit) { throw new DomainException('보고서 입력 형식이나 길이를 확인해 주세요.'); }
            $body[$field] = trim($value);
        }
        if (!array_filter($body, 'strlen')) { throw new DomainException('저장할 내용을 입력하세요.'); }
        if ($s['student']) {
            if ($body['observation'] !== trim((string) ($raw['observation'] ?? '')) && mb_strlen($body['observation'], 'UTF-8') > self::NOTE_LIMIT) {
                throw new DomainException('특기사항은 '.self::NOTE_LIMIT.'자 안으로 작성하세요.');
            }
            if ($part === 'feedback') {
                foreach (['approved'=>false,'include'=>false,'sources'=>[],'observation_token'=>null] as $key=>$default) { $body[$key] = $raw[$key] ?? $default; }
            } else {
                $approved=$input['approved']??false;$include=$input['include']??false;
                if(!is_bool($approved)||!is_bool($include)||($include&&!$approved)){throw new DomainException('특기사항 승인 후 보고서에 포함할 수 있습니다.');}
                if($approved && (!$current['evidence_token'] || ($input['evidence_token']??null)!==$current['evidence_token'] || $body['observation']==='')){throw new DomainException('완료된 활동의 최신 근거와 특기사항을 확인한 뒤 승인하세요.');}
                if($approved && !self::states($raw ?? ['result_approved'=>false],$s)['result_approved']){throw new DomainException('점수(완료 결과)를 먼저 승인한 학생만 특기사항을 승인할 수 있습니다.');}
                $body['approved']=$approved;$body['include']=$include;
                $body['sources']=$approved ? array_intersect_key($s['sources'][$s['student']]??[],array_flip($s['policy']['stages'])) : [];
                // 1.5.1: remember that this 특기사항 was saved against the evidence the teacher saw, for 특기사항 일괄 승인.
                $seen=$input['evidence_token']??null;
                $body['observation_token']=$body['observation']!=='' && $current['evidence_token'] && $seen===$current['evidence_token'] ? $current['evidence_token'] : null;
            }
            $body=self::carry($body,$raw,$s,$latest['saved_at']);
        }
        $ok = $this->db->insert($this->table(), ['activity_id'=>$s['activity'],'teacher_id'=>$s['teacher'],'student_id'=>$s['student'],
            'revision'=>$current['revision']+1,'members'=>$this->members($s),'body'=>json_encode($body, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'saved_at'=>gmdate('Y-m-d H:i:s')]);
        if (!$ok) {
            // The composite unique key makes concurrent writers of the same revision mutually exclusive.
            if ($this->read($s)['revision'] !== $current['revision']) { throw new DomainException('다른 창에서 보고서가 변경되었습니다.'); }
            throw new RuntimeException('보고서 저장 오류');
        }
        return $this->read($s);
    }
    /** D-016 teacher-confirmed fields shown to students after release, in the standard sheet order. */
    public const FEEDBACK_FIELDS = ['next'=>'피드백','strengths'=>'잘한 점','try_next'=>'다음에 해볼 것','summary'=>'종합 의견'];
    /** D-017: 특기사항 follows the ML guide (at most 500 characters for this activity). */
    public const NOTE_LIMIT = 500;
    private const STATE_KEYS = ['result_approved','result','result_token','result_approved_at','result_approved_by',
        'feedback_approved','feedback_approved_at','feedback_approved_by','released','released_at','released_by','release'];

    /** 특기사항 approval against the student's current evidence (the pre-D-016 meaning of `approved`). */
    private static function noteApproved(?array $body, array $s): bool
    {
        return $body !== null && !empty($body['approved']) && trim((string) ($body['observation'] ?? '')) !== ''
            && self::valid($body['sources'] ?? [], $s['sources'][$s['student']] ?? []);
    }

    /**
     * What the student sees now. 1.5.1 releases keep a snapshot: approved text reaches the student only as it was released,
     * and only while it is still approved and unchanged. Edits or new approvals need a new release (D-017).
     * Older saved releases have no snapshot: approved feedback stays visible and 특기사항 is never included.
     */
    private static function visible(array $body, array $s, array $state): array
    {
        $release = $body['release'] ?? null; $sections = [];
        foreach (array_keys(self::FEEDBACK_FIELDS) as $field) { $sections[$field] = trim((string) ($body[$field] ?? '')); }
        if (!is_array($release)) { return ['feedback'=>$state['feedback_approved'] ? $sections : null, 'note'=>null]; }
        $feedback = is_array($release['feedback'] ?? null) && $state['feedback_approved'] && $release['feedback'] === $sections ? $release['feedback'] : null;
        $note = is_string($release['note'] ?? null) && self::noteApproved($body, $s) && trim((string) $body['observation']) === $release['note'] ? $release['note'] : null;
        return ['feedback'=>$feedback, 'note'=>$note];
    }

    /**
     * Effective approval states of one student body against the current attempt.
     * Records saved before D-016 have no result_approved key: their single 특기사항 approval reads as
     * "result and feedback approved" while its evidence is unchanged. Nothing was ever released before D-016.
     */
    public static function states(array $body, array $s): array
    {
        $uid=$s['student']; $legacy=!array_key_exists('result_approved',$body);
        if ($legacy) {
            $marked=!empty($body['approved']); $valid=$marked && self::valid($body['sources']??[],$s['sources'][$uid]??[]); $feedback=$marked;
        } else {
            $marked=!empty($body['result_approved']); $token=$s['results'][$uid]['token']??null;
            $valid=$marked && is_string($token) && hash_equals((string)($body['result_token']??''),$token); $feedback=!empty($body['feedback_approved']);
        }
        $state=['result_approved'=>$valid,'result_stale'=>$marked&&!$valid,'feedback_approved'=>$valid&&$feedback,'feedback_marked'=>$feedback,
            'released'=>$valid&&!empty($body['released']),'release_marked'=>!empty($body['released']),'legacy'=>$legacy,
            'result_approved_at'=>$body['result_approved_at']??null,'feedback_approved_at'=>$body['feedback_approved_at']??null,'released_at'=>$body['released_at']??null];
        // D-017 공개 badge: none / released / changed (approved content differs from what the student sees: release again).
        $release=$body['release']??null; $releaseState='none'; $noteReleased=false;
        if ($state['released']) {
            $releaseState='released';
            if (is_array($release)) {
                $seen=self::visible($body,$s,$state); $noteReleased=$seen['note']!==null;
                $want=['feedback'=>!empty($release['include_feedback']) && $state['feedback_approved'],'note'=>!empty($release['include_note']) && self::noteApproved($body,$s)];
                if ((($release['feedback']??null)!==null)!==($seen['feedback']!==null) || (($release['note']??null)!==null)!==($seen['note']!==null)
                    || ($want['feedback'] && $seen['feedback']===null) || ($want['note'] && $seen['note']===null)) { $releaseState='changed'; }
            }
        }
        return $state+['release_state'=>$releaseState,'note_released'=>$noteReleased,'note_in_release'=>is_array($release) && !empty($release['include_note'])];
    }

    /** Carry approval states into a new revision; edited feedback text always needs approval again. */
    private static function carry(array $body, ?array $previous, array $s, string $savedAt): array
    {
        foreach (self::STATE_KEYS as $key) { unset($body[$key]); }
        if ($previous === null) { return $body + ['result_approved'=>false,'feedback_approved'=>false,'released'=>false]; }
        $state=self::states($previous,$s);
        if ($state['legacy']) {
            $previous['result_approved']=$state['result_approved']; $previous['feedback_approved']=$state['feedback_marked']; $previous['released']=false;
            if ($state['result_approved']) {
                $uid=$s['student']; $previous['result']=$s['results'][$uid]['result']; $previous['result_token']=$s['results'][$uid]['token'];
                $previous['result_approved_at']=$previous['feedback_approved_at']=$savedAt; $previous['result_approved_by']=$previous['feedback_approved_by']=$s['teacher'];
            }
        }
        foreach (self::STATE_KEYS as $key) { if (array_key_exists($key,$previous)) { $body[$key]=$previous[$key]; } }
        foreach (array_keys(self::FEEDBACK_FIELDS) as $field) {
            if (trim((string)($previous[$field]??''))!==trim((string)($body[$field]??''))) {
                $body['feedback_approved']=false; unset($body['feedback_approved_at'],$body['feedback_approved_by']); break;
            }
        }
        return $body;
    }

    /** Latest revision of one student stream; a body bound to another roster is not visible. */
    private function latest(array $s): array
    {
        $row=$this->db->get_row($this->db->prepare('SELECT revision,members,body,saved_at FROM '.$this->table().' WHERE activity_id=%d AND teacher_id=%d AND student_id=%d ORDER BY revision DESC LIMIT 1',
            $s['activity'],$s['teacher'],$s['student']),ARRAY_A);
        if ((string)$this->db->last_error!=='') { throw new RuntimeException('보고서 조회 오류'); }
        if (!$row) { return ['revision'=>0,'body'=>null,'saved_at'=>'']; }
        return ['revision'=>(int)$row['revision'],'saved_at'=>(string)$row['saved_at'],
            'body'=>$row['members']===$this->members($s) ? json_decode($row['body'],true,8,JSON_THROW_ON_ERROR) : null];
    }

    private function sectionText(?array $body): array
    {
        $out=[]; foreach (array_keys(self::FEEDBACK_FIELDS) as $field) { $out[$field]=trim((string)($body[$field]??'')); } return $out;
    }

    /** Teacher table states for every scope of a bulk bundle (one latest revision per student). */
    public function summaries(array $bundle): array
    {
        $items=[];
        foreach ($bundle['scopes'] as $uid=>$s) {
            $body=$this->latest($s)['body']; $result=$s['results'][$uid]??null;
            $state=self::states($body ?? ['result_approved'=>false],$s);
            $filled=(bool)array_filter($this->sectionText($body),'strlen');
            $items[]=['user_id'=>$uid,'display_name'=>$s['label'],'has_attempt'=>$result!==null,'has_report'=>$body!==null,
                'result'=>$result['result']??null,
                'result_label'=>$result ? ObservationReport::resultLabel($result['result']) : '활동 기록 없음',
                'feedback_filled'=>$filled,'feedback_state'=>!$filled ? 'none' : ($state['feedback_approved'] ? 'approved' : 'draft')]
                +array_diff_key($state,['legacy'=>1])+self::noteState($body,$s);
        }
        return $items;
    }

    /** Teacher print data: saved text only, including content not yet released, with its states. */
    public function sheets(array $bundle): array
    {
        $items=[];
        foreach ($bundle['scopes'] as $uid=>$s) {
            $latest=$this->latest($s); $body=$latest['body']; $current=$s['results'][$uid]['result']??null;
            if ($body===null && $current===null) { continue; }
            $state=self::states($body ?? ['result_approved'=>false],$s);
            $result=$state['result_approved'] && is_array($body['result']??null) ? $body['result'] : $current;
            $items[]=['user_id'=>$uid,'display_name'=>$s['label'],'result'=>$result,'source_token'=>$s['results'][$uid]['source_token']??null,
                'result_label'=>$result ? ObservationReport::resultLabel($result) : '활동 기록 없음',
                'sections'=>$this->sectionText($body),'note'=>trim((string)($body['observation']??'')),'note_approved'=>self::noteApproved($body,$s),
                'saved_at'=>$latest['saved_at']!=='' ? $latest['saved_at'].'Z' : null]+array_diff_key($state,['legacy'=>1]);
        }
        return ['title'=>$bundle['title'],'group'=>$bundle['group'],'items'=>$items];
    }

    /**
     * D-016 bulk action for one approval state; the other states are never changed.
     * D-017 release options: include approved feedback (default on) and approved 특기사항 (default off).
     */
    public function bulk(array $bundle, string $action, array $options=[]): array
    {
        if (!in_array($action,['result','feedback','release','note'],true)) { throw new DomainException('일괄 처리 종류를 확인하세요.'); }
        $options+=['include_feedback'=>true,'include_note'=>false];
        if (!is_bool($options['include_feedback']) || !is_bool($options['include_note'])) { throw new DomainException('공개 범위를 확인하세요.'); }
        $out=[];
        foreach ($bundle['missing'] as $uid) { $out[]=['user_id'=>$uid,'display_name'=>'학생 #'.$uid,'outcome'=>'skipped','reason'=>'현재 명단에 없음']; }
        foreach ($bundle['scopes'] as $uid=>$s) {
            try { $out[]=['user_id'=>$uid,'display_name'=>$s['label']]+$this->apply($s,$action,$options); }
            catch (DomainException $error) { $out[]=['user_id'=>$uid,'display_name'=>$s['label'],'outcome'=>'failed','reason'=>$error->getMessage()]; }
        }
        return $out;
    }

    private function apply(array $s, string $action, array $options): array
    {
        $uid=$s['student']; $result=$s['results'][$uid]??null;
        if ($result===null) { return ['outcome'=>'skipped','reason'=>'활동 기록 없음']; }
        $latest=$this->latest($s);
        $base=$latest['body'] ?? ['basis'=>'','observation'=>'','next'=>'','approved'=>false,'include'=>false,'sources'=>[]];
        $body=self::carry($base,$latest['body'],$s,$latest['saved_at']);
        $state=self::states($body,$s); $now=gmdate('Y-m-d H:i:s'); $reason='';
        if ($action==='note') {
            // Same evidence rule as the single approval; carry() above already pinned a legacy body's result/feedback meaning,
            // so setting `approved` here never approves the result, the feedback or a release.
            $note=self::noteState($body,$s);
            if ($note['note_reason']!=='') { return ['outcome'=>'skipped','reason'=>$note['note_reason']]; }
            [$selected]=self::evidence($s);
            $body['approved']=true; $body['include']=false; $body['sources']=$selected;
            $reason='특기사항 승인(학생 공개는 결과 공개 때 선택)';
        } elseif ($action==='result') {
            if ($state['result_approved']) { return ['outcome'=>'skipped','reason'=>'이미 승인됨']; }
            $body['result_approved']=true; $body['result']=$result['result']; $body['result_token']=$result['token'];
            $body['result_approved_at']=$now; $body['result_approved_by']=$s['teacher'];
            $reason=ObservationReport::resultLabel($result['result']);
        } elseif (!$state['result_approved']) {
            return ['outcome'=>'skipped','reason'=>$state['result_stale'] ? '기록 변경으로 완료 결과 재승인 필요' : '완료 결과(점수) 미승인'];
        } elseif ($action==='feedback') {
            if ($state['feedback_approved']) { return ['outcome'=>'skipped','reason'=>'이미 승인됨']; }
            if (!array_filter($this->sectionText($body),'strlen')) { return ['outcome'=>'skipped','reason'=>'저장한 피드백 없음']; }
            $body['feedback_approved']=true; $body['feedback_approved_at']=$now; $body['feedback_approved_by']=$s['teacher'];
        } else {
            // The snapshot is what the student will read; approving or editing later needs another release.
            $feedback=$options['include_feedback'] && $state['feedback_approved'] ? $this->sectionText($body) : null;
            $note=$options['include_note'] && self::noteApproved($body,$s) ? trim((string)$body['observation']) : null;
            if ($state['released'] && self::sameRelease($body,$state,$feedback,$note)) { return ['outcome'=>'skipped','reason'=>'이미 공개됨']; }
            $body['released']=true; $body['released_at']=$now; $body['released_by']=$s['teacher'];
            $body['release']=['feedback'=>$feedback,'note'=>$note,'include_feedback'=>$options['include_feedback'],'include_note'=>$options['include_note'],'at'=>$now,'by'=>$s['teacher']];
            $reason=$feedback!==null ? '완료 결과와 피드백 공개' : ($state['feedback_approved'] ? '완료 결과만 공개(피드백 제외)' : '완료 결과만 공개(피드백 미승인)');
            if ($note!==null) { $reason.=' · 특기사항 포함'; }
            elseif ($options['include_note']) { $reason.=' · 특기사항 미승인으로 제외'; }
        }
        $ok=$this->db->insert($this->table(),['activity_id'=>$s['activity'],'teacher_id'=>$s['teacher'],'student_id'=>$uid,'revision'=>$latest['revision']+1,
            'members'=>$this->members($s),'body'=>json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'saved_at'=>$now]);
        if (!$ok) { throw new DomainException('다른 창에서 보고서가 변경되었습니다.'); }
        return ['outcome'=>'done','reason'=>$reason];
    }

    /** A new release that would show the student exactly what is already shown is skipped as 이미 공개됨. */
    private static function sameRelease(array $body, array $state, ?array $feedback, ?string $note): bool
    {
        $previous=$body['release']??null;
        if (!is_array($previous)) { return $note===null && ($feedback!==null)===$state['feedback_approved']; }
        return $state['release_state']!=='changed' && ($previous['feedback']??null)===$feedback && ($previous['note']??null)===$note;
    }

    /**
     * Student view: the newest release among this student's teachers whose result still matches the attempt.
     * Only released, still-approved fields leave the journal; 근거 and unreleased 특기사항 stay teacher-only.
     */
    public function released(int $activity, int $student, ?array $attempt): ?array
    {
        if (!$attempt || $student<1) { return null; }
        $table=$this->table();
        $sql="SELECT r.members,r.body FROM $table r JOIN (SELECT teacher_id,MAX(revision) AS rev FROM $table WHERE activity_id=%d AND student_id=%d AND teacher_id>0 GROUP BY teacher_id) latest ON latest.teacher_id=r.teacher_id AND latest.rev=r.revision WHERE r.activity_id=%d AND r.student_id=%d";
        $rows=$this->db->get_results($this->db->prepare($sql,$activity,$student,$activity,$student),ARRAY_A);
        if (!is_array($rows)||(string)$this->db->last_error!=='') { throw new RuntimeException('결과 조회 오류'); }
        $token=ObservationReport::resultToken($attempt); $best=null;
        $s=['student'=>$student,'sources'=>[$student=>ObservationReport::fingerprints($attempt)],'results'=>[$student=>['token'=>$token]]];
        foreach ($rows as $row) {
            if ($row['members']!==','.$student.',') { continue; }
            $b=json_decode($row['body'],true,8,JSON_THROW_ON_ERROR);
            if (empty($b['released'])||empty($b['result_approved'])||!is_array($b['result']??null)||!hash_equals((string)($b['result_token']??''),$token)) { continue; }
            $seen=self::visible($b,$s,self::states($b,$s));
            $item=['released_at'=>(string)($b['released_at']??'').'Z','result'=>$b['result'],'result_label'=>ObservationReport::resultLabel($b['result']),
                'feedback'=>$seen['feedback'],'note'=>$seen['note']];
            if ($best===null || strcmp($item['released_at'],$best['released_at'])>0) { $best=$item; }
        }
        return $best;
    }

    /** Activities with a possible release for this student; callers confirm each with released(). */
    public function releaseCandidates(int $student, array $activityIds): array
    {
        $ids=array_values(array_filter(array_map('intval',$activityIds),static fn(int $v): bool=>$v>0));
        if (!$ids || $student<1) { return []; }
        $marks=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$this->db->get_results($this->db->prepare('SELECT DISTINCT activity_id FROM '.$this->table().' WHERE student_id=%d AND teacher_id>0 AND activity_id IN ('.$marks.') AND body LIKE %s',
            ...array_merge([$student],$ids,['%"released":true%'])),ARRAY_A);
        if (!is_array($rows)||(string)$this->db->last_error!=='') { return []; }
        return array_map(static fn(array $r): int=>(int)$r['activity_id'],$rows);
    }
}
