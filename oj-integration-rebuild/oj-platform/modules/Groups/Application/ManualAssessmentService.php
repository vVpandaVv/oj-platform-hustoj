<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Application;

use CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentSourceReader;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;
use DomainException;

/** External totals and teacher rubric marks have distinct stored representations. */
final class ManualAssessmentService
{
    public function __construct(private readonly AssessmentLedger $ledger, private readonly AssessmentSourceReader $sources) {}

    private function definition(array $input): array
    {
        $mode = $input['mode'] ?? '';
        if (!in_array($mode, ['total','rubric'], true)) { throw new DomainException('외부 총점 또는 루브릭 직접 채점을 선택하세요.'); }
        $date = $input['date'] ?? '';
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new DomainException('평가를 수행한 날짜를 확인하세요.');
        }
        $corrects = $input['corrects'] ?? null;
        if ($corrects !== null) {
            if (!is_array($corrects)) { throw new DomainException('정정할 원본 평가를 확인하세요.'); }
            $corrects = ['provider'=>R::text($corrects['provider'] ?? '', 96, '원본 도구', true),
                'ref'=>R::text($corrects['ref'] ?? '', 191, '원본 평가 식별자', true)];
        }
        $rubric = $mode === 'rubric' ? R::definition($input['rubric'] ?? []) : null;
        return ['title'=>R::text($input['title'] ?? '', 200, '평가 이름', true),
            'reference'=>R::text($input['reference'] ?? '', 191, '외부 평가 식별자', true),
            'mode'=>$mode, 'date'=>$date, 'maximum'=>R::number(R::units($input['maximum'] ?? null, '반영 배점', true)),
            'rawMaximum'=>$mode === 'total' ? R::number(R::units($input['rawMaximum'] ?? null, '원만점', true)) : $rubric['maximum'],
            'rubric'=>$rubric, 'corrects'=>$corrects];
    }

    public function activities(int $actor, int $group): array
    {
        $this->ledger->group($actor, $group);
        $rows = $this->ledger->db->rows('SELECT * FROM group_assessment_manual WHERE group_id = %d ORDER BY id DESC LIMIT 1000', [$group]);
        return array_map($this->activityData(...), $rows);
    }

    /** Teacher gradebook projection only; reads never create a mark or interpret an empty score as zero. */
    public function groupRows(array $query, ?int &$consumed = null): array
    {
        $consumed=0;
        $actor=$query['actor_id']??0;
        if (!is_int($actor)||$actor<1||($query['teacher']??null)!==true||($query['scope']??null)!=='assessments'
            ||!is_array($query['group_ids']??null)) return [];
        $groups=array_values(array_unique(array_filter($query['group_ids'],static fn($g)=>is_int($g)&&$g>0)));
        sort($groups,SORT_NUMERIC);
        $limit=max(1,min(100,(int)($query['limit']??100)));$offset=max(0,(int)($query['offset']??0));
        $candidate=($query['view']??null)==='gradebook_candidates';$out=[];
        $ref=$query['ref']??'';$id=null;
        if ($ref!=='') {
            if (!is_string($ref)||!preg_match('/^manual:([1-9][0-9]*)$/D',$ref,$m)) return [];
            $id=(int)$m[1];
        }
        foreach ($groups as $group) {
            $this->ledger->group($actor,$group);
            if ($candidate) {
                $where='group_id = %d'.($id===null?'':' AND id = %d');$args=$id===null?[$group]:[$group,$id];
                $count=(int)$this->ledger->db->value('SELECT COUNT(*) FROM group_assessment_manual WHERE '.$where,$args);
                if ($offset>=$count) { $offset-=$count;continue; }
                $rows=$this->ledger->db->rows('SELECT id,title FROM group_assessment_manual WHERE '.$where.' ORDER BY id DESC LIMIT %d OFFSET %d',
                    [...$args,$limit-count($out),$offset]);
                foreach ($rows as $row) {
                    $archive = $this->archiveState((int)$row['id'], $group);
                    $out[]=['ref'=>'manual:'.$row['id'],'title'=>$row['title'],'group_id'=>$group,
                        'kind'=>'수기 평가','gradebook_default'=>!$archive['archived'],'url'=>'/oj-console/assessments/manual/'.$row['id']]
                        + ($archive['archived'] ? ['gradebook_note'=>'보관한 평가입니다. 교사가 직접 선택한 기록은 유지되며 학생에게는 숨겨집니다.'] : []);
                }
                $offset=0;
            } else {
                foreach ($this->records($actor,$group) as $record) {
                    if ($id!==null&&$record['ref']!=='manual:'.$id) continue;
                    if ($offset-- > 0) continue;
                    $row=['ref'=>$record['ref'],'group_id'=>$group,'student_id'=>$record['studentId'],'title'=>$record['title'],
                        'kind'=>'수기 평가','state'=>'confirmed','score'=>$record['total'],'max_score'=>$record['maximum'],
                        'url'=>$record['sourceUrl'],'assessment_version'=>$record['version'],'source_hash'=>$record['sourceHash'],
                        'occurred_at'=>$record['occurredAt']];
                    foreach ($record['rubric'] as $item) $row['rubric'][]=['label'=>$item['title']??$item['id'],
                        'score'=>$item['score'],'max_score'=>$item['maximum']];
                    $out[]=$row;
                    if (count($out)===$limit) break;
                }
            }
            if (count($out)===$limit) break;
        }
        $consumed=count($out);
        return $out;
    }

    public function sources(int $actor,int $group):array
    {
        $this->ledger->group($actor,$group);return $this->sources->group($actor,$group,[]);
    }

    private function activityData(array $row): array
    {
        $row['id'] = (int) $row['id']; $row['group_id'] = (int) $row['group_id']; $row['revision'] = (int) $row['revision'];
        $row['definition'] = AssessmentLedger::data($row['definition']);
        return $row + $this->archiveState($row['id'], $row['group_id']);
    }

    private function archiveState(int $id, int $group): array
    {
        $event = $this->ledger->db->row('SELECT payload FROM group_assessment_events WHERE group_id = %d AND entity_type = %s AND entity_id = %d AND operation = %s ORDER BY id DESC LIMIT 1',
            [$group, 'manual', $id, 'manual_archive']);
        if (!$event) { return ['archived'=>false, 'archiveRevision'=>0]; }
        $state = AssessmentLedger::data($event['payload'])['response'] ?? [];
        if (!is_bool($state['archived'] ?? null) || !is_int($state['archiveRevision'] ?? null)) {
            throw new DomainException('수기 평가의 보관 상태를 확인할 수 없습니다.');
        }
        return array_intersect_key($state, array_flip(['archived','archiveRevision']));
    }

    public function setArchived(int $actor, int $id, int $revision, bool $archived, string $command): array
    {
        $initial = $this->activity($actor, $id);
        return $this->ledger->write($actor, $initial['group_id'], $command, 'manual_archive', compact('id','revision','archived'), function () use ($actor,$id,$revision,$archived): array {
            $activity = $this->activity($actor, $id, true);
            if ($activity['archiveRevision'] !== $revision) { throw new DomainException('수기 평가의 보관 상태가 바뀌었습니다. 새로고침해 주세요.', 409); }
            return ['id'=>$id, 'archived'=>$archived, 'archiveRevision'=>$revision + 1];
        });
    }

    /** Current manual visibility and any original evaluation behind a teacher correction. */
    public function studentSources(int $actor, int $group, array $records): array
    {
        $this->ledger->self($actor, $group, $actor);
        $sources = []; $seen = [];
        foreach ($records as $record) {
            if (($record['provider'] ?? null) !== 'core-manual') { continue; }
            if (($record['studentId'] ?? null) !== $actor || preg_match('/^manual:([1-9][0-9]*)$/D', $record['ref'] ?? '', $match) !== 1) {
                throw new DomainException('본인의 수기 평가 원본을 확인할 수 없습니다.', 403);
            }
            $id = (int)$match[1];
            if (isset($seen[$id])) { continue; }
            $seen[$id] = true;
            $row = $this->ledger->db->row('SELECT group_id FROM group_assessment_manual WHERE id = %d', [$id]);
            if (!$row || (int)$row['group_id'] !== $group || $this->archiveState($id, $group)['archived']) {
                throw new DomainException('보관되었거나 현재 열람할 수 없는 수기 평가입니다.', 404);
            }
            // A later definition edit must never change the dependency of an older publication.
            if (!array_key_exists('corrects', $record)) { throw new DomainException('공개 당시 수기 평가의 정정 근거를 확인할 수 없습니다.', 404); }
            $original = $record['corrects'];
            if ($original !== null) {
                if (!is_array($original) || !is_string($original['provider'] ?? null) || !is_string($original['ref'] ?? null)
                    || $original['provider'] === 'core-manual') { throw new DomainException('공개 당시 정정 원본을 확인할 수 없습니다.', 404); }
                $sources[] = ['provider'=>$original['provider'], 'ref'=>$original['ref'], 'studentId'=>$actor];
            }
        }
        return $sources;
    }

    public function activity(int $actor, int $id, bool $lock = false): array
    {
        $row = $this->ledger->db->row('SELECT * FROM group_assessment_manual WHERE id = %d'.($lock ? ' FOR UPDATE' : ''), [$id]);
        if (!$row) { throw new DomainException('수기 평가를 찾을 수 없습니다.'); }
        $this->ledger->group($actor, (int) $row['group_id']);
        return $this->activityData($row);
    }

    public function saveActivity(int $actor, int $group, int $id, int $revision, array $input, string $command): array
    {
        $definition = $this->definition($input);
        return $this->ledger->write($actor, $group, $command, 'manual_definition', compact('id','revision','definition'), function () use ($actor,$group,$id,$revision,$definition): array {
            $now = $this->ledger->now();
            if($definition['corrects']!==null){foreach($this->activities($actor,$group) as $other){
                if($other['id']!==$id&&$other['definition']['corrects']===$definition['corrects']){throw new DomainException('이 원본을 정정하는 수기 평가가 이미 있습니다. 기존 정정 원장을 사용하세요.');}}}
            if ($id > 0) {
                $current = $this->activity($actor, $id, true);
                if ($current['group_id'] !== $group || $current['revision'] !== $revision) { throw new DomainException('평가 정의가 바뀌었습니다. 작성 내용과 최신 판을 비교하세요.'); }
                if ($current['reference'] !== $definition['reference']) { throw new DomainException('외부 평가 식별자는 바꾸지 않고 새 평가로 등록하세요.'); }
                $changed = $this->ledger->db->update('group_assessment_manual', ['title'=>$definition['title'], 'mode'=>$definition['mode'],
                    'definition'=>AssessmentLedger::json($definition), 'revision'=>$revision + 1, 'updated_by'=>$actor, 'updated_at'=>$now], ['id'=>$id,'revision'=>$revision]);
                if ($changed !== 1) { throw new DomainException('다른 저장과 충돌했습니다. 최신 판을 확인하세요.'); }
            } else {
                if ($revision !== 0) { throw new DomainException('새 평가의 판을 확인하세요.'); }
                if ($this->ledger->db->row('SELECT id FROM group_assessment_manual WHERE group_id = %d AND reference = %s', [$group,$definition['reference']])) {
                    throw new DomainException('같은 외부 평가 식별자가 있습니다. 기존 평가를 열어 정정하세요.');
                }
                $id = $this->ledger->db->insert('group_assessment_manual', ['group_id'=>$group,'reference'=>$definition['reference'],
                    'title'=>$definition['title'],'mode'=>$definition['mode'],'definition'=>AssessmentLedger::json($definition),
                    'revision'=>1,'created_by'=>$actor,'updated_by'=>$actor,'created_at'=>$now,'updated_at'=>$now]);
                if ($id < 1) { throw new DomainException('새 수기 평가를 저장하지 못했습니다.'); }
            }
            return ['id'=>$id,'revision'=>$revision + 1,'definition'=>$definition];
        });
    }

    private function mark(array $activity, int $student, bool $lock = false): ?array
    {
        $row = $this->ledger->db->row('SELECT * FROM group_assessment_marks WHERE assessment_id = %d AND user_id = %d'.($lock ? ' FOR UPDATE' : ''), [$activity['id'],$student]);
        if (!$row) { return null; }
        $row['id'] = (int) $row['id']; $row['revision'] = (int) $row['revision'];
        $row['payload'] = AssessmentLedger::data($row['payload']);
        return $row;
    }

    public function roster(int $actor, int $id): array
    {
        $activity = $this->activity($actor, $id); $rows = [];
        foreach ($this->ledger->roster($actor, $activity['group_id']) as $student=>$name) {
            $mark = $this->mark($activity, (int) $student);
            $rows[] = ['studentId'=>(int) $student,'name'=>$name,'revision'=>$mark['revision'] ?? 0,
                'draft'=>$mark['payload']['draft'] ?? null,'confirmed'=>$mark['payload']['confirmed'] ?? null,
                'stale'=>isset($mark['payload']['confirmed']) && $mark['payload']['confirmed']['definitionRevision'] !== $activity['revision']];
        }
        return ['activity'=>$activity,'rows'=>$rows];
    }

    private function original(int $actor, array $activity, int $student, string $expected): ?array
    {
        $corrects = $activity['definition']['corrects'];
        if ($corrects === null) { return null; }
        $read = $this->sources->group($actor, $activity['group_id'], ['providers'=>[$corrects['provider']]]);
        if (($read['complete'] ?? false) !== true) { throw new DomainException('정정할 원본 평가를 완전히 조회하지 못했습니다.'); }
        foreach ($read['records'] as $record) {
            if ($record['provider'] === $corrects['provider'] && $record['ref'] === $corrects['ref'] && $record['studentId'] === $student) {
                if (!in_array($record['state'], ['confirmed','published'], true) || $expected === '' || !hash_equals($record['sourceHash'], $expected)) {
                    throw new DomainException('원본의 확정 점수와 판이 바뀌었습니다. 원본을 다시 확인하세요.');
                }
                return $record;
            }
        }
        throw new DomainException('정정할 학생의 확정 원본이 이 그룹에 없습니다.');
    }

    private function grade(array $activity, array $input, bool $complete): array
    {
        $d = $activity['definition'];
        $evidence = R::text($input['evidence'] ?? '', 4000, '점수 출처·증빙 메모');
        if ($d['mode'] === 'total') {
            $result = R::conversion($input['rawTotal'] ?? null, $input['rawMaximum'] ?? $d['rawMaximum'], $d['maximum']);
            if ($complete && ($result['total'] === null || $evidence === '')) { throw new DomainException('원점수와 출처·증빙 메모를 입력하세요. 0점은 숫자 0으로 입력하세요.'); }
            $result += ['items'=>[], 'mode'=>'total'];
        } else {
            $items = $input['items'] ?? [];
            if (!is_array($items)) { throw new DomainException('항목별 점수를 확인하세요.'); }
            foreach ($items as &$item) { if (is_array($item)) { $item['source'] = 'teacher'; } }
            unset($item);
            $rubric = R::grade($d['rubric'], $items, $complete);
            $result = R::conversion($rubric['total'], $rubric['maximum'], $d['maximum']) + ['mode'=>'rubric','rubric'=>$rubric,'items'=>$rubric['items']];
        }
        return $result + ['evidence'=>$evidence,'source'=>'teacher'];
    }

    public function saveMark(int $actor, int $id, int $student, int $definitionRevision, int $revision, array $input, string $command): array
    {
        if (array_diff_key($input, array_flip(['rawTotal','rawMaximum','evidence','items','correctionReason','sourceHash']))) {
            throw new DomainException('지원하지 않는 점수 입력 항목이 있습니다.');
        }
        if (isset($input['sourceHash'])) { R::text($input['sourceHash'], 128, '원본 확인값'); }
        $activity = $this->activity($actor, $id);
        $this->ledger->student($actor, $activity['group_id'], $student);
        return $this->ledger->write($actor, $activity['group_id'], $command, 'manual_draft', compact('id','student','definitionRevision','revision','input'), function () use ($actor,$id,$student,$definitionRevision,$revision,$input): array {
            $a = $this->activity($actor, $id, true); $this->ledger->student($actor, $a['group_id'], $student);
            if ($a['revision'] !== $definitionRevision) { throw new DomainException('평가 기준 판이 바뀌었습니다. 최신 기준을 확인하세요.'); }
            $mark = $this->mark($a, $student, true);
            if (($mark['revision'] ?? 0) !== $revision) { throw new DomainException('이 학생의 점수가 바뀌었습니다. 현재 초안은 유지하고 최신 점수를 비교하세요.'); }
            $result = $this->grade($a, $input, false);
            $reason = R::text($input['correctionReason'] ?? '', 2000, '정정 사유');
            $old = $mark['payload']['confirmed'] ?? null;
            if ($old && R::hash($old['result']) !== R::hash($result) && $reason === '') { throw new DomainException('기존 확정 점수를 바꾸는 사유를 입력하세요.'); }
            $original = $this->original($actor, $a, $student, (string) ($input['sourceHash'] ?? ''));
            $draft = ['version'=>$revision + 1,'definitionRevision'=>$a['revision'],'definition'=>$a['definition'],
                'input'=>$input,'result'=>$result,'original'=>$original,'correctionReason'=>$reason,'savedBy'=>$actor,'savedAt'=>$this->ledger->now()];
            $payload = $mark['payload'] ?? []; $payload['draft'] = $draft;
            if ($mark) {
                if ($this->ledger->db->update('group_assessment_marks', ['payload'=>AssessmentLedger::json($payload),'revision'=>$revision + 1,'updated_at'=>$this->ledger->now()], ['id'=>$mark['id'],'revision'=>$revision]) !== 1) {
                    throw new DomainException('다른 점수 저장과 충돌했습니다.');
                }
            } else {
                if ($this->ledger->db->insert('group_assessment_marks', ['assessment_id'=>$id,'group_id'=>$a['group_id'],'user_id'=>$student,'revision'=>1,'payload'=>AssessmentLedger::json($payload),'updated_at'=>$this->ledger->now()]) < 1) {
                    throw new DomainException('학생 점수 초안을 저장하지 못했습니다.');
                }
            }
            return ['activity'=>$id,'student'=>$student,'revision'=>$revision + 1,'draft'=>$draft,'confirmed'=>$old];
        });
    }

    public function confirmMark(int $actor, int $id, int $student, int $revision, string $draftHash, string $command): array
    {
        $a = $this->activity($actor, $id);
        return $this->ledger->write($actor, $a['group_id'], $command, 'manual_confirm', compact('id','student','revision','draftHash'), function () use ($actor,$id,$student,$revision,$draftHash): array {
            $a = $this->activity($actor, $id, true); $this->ledger->student($actor, $a['group_id'], $student);
            $mark = $this->mark($a, $student, true); $draft = $mark['payload']['draft'] ?? null;
            if (!$draft || $mark['revision'] !== $revision || $draft['definitionRevision'] !== $a['revision'] || !hash_equals(R::hash($draft), $draftHash)) {
                throw new DomainException('승인할 학생 초안·기준 판이 바뀌었습니다. 다시 확인하세요.');
            }
            $result = $this->grade($a, $draft['input'], true);
            $this->original($actor, $a, $student, (string) ($draft['input']['sourceHash'] ?? ''));
            if(isset($mark['payload']['confirmed'])&&$mark['payload']['confirmed']['version']===$draft['version']){
                return ['activity'=>$id,'student'=>$student,'revision'=>$revision,'confirmed'=>$mark['payload']['confirmed'],'published'=>false];}
            $confirmed = $draft; $confirmed['result'] = $result; $confirmed['confirmedBy'] = $actor; $confirmed['confirmedAt'] = $this->ledger->now();
            $payload = $mark['payload']; $payload['confirmed'] = $confirmed;
            if ($this->ledger->db->update('group_assessment_marks', ['payload'=>AssessmentLedger::json($payload),'revision'=>$revision + 1,'updated_at'=>$this->ledger->now()], ['id'=>$mark['id'],'revision'=>$revision]) !== 1) {
                throw new DomainException('점수 확정 중 다른 변경이 저장되었습니다.');
            }
            return ['activity'=>$id,'student'=>$student,'revision'=>$revision + 1,'confirmed'=>$confirmed,'published'=>false];
        });
    }

    /** Confirmed raw records for integrated reporting, never fabricated rubric items. */
    public function records(int $actor, int $group): array
    {
        $names = $this->ledger->roster($actor, $group); $records = [];
        $rows = $this->ledger->db->rows('SELECT m.*, a.revision AS definition_revision FROM group_assessment_marks m INNER JOIN group_assessment_manual a ON m.assessment_id = a.id WHERE m.group_id = %d ORDER BY m.assessment_id, m.user_id', [$group]);
        foreach ($rows as $row) {
            $student = (int) $row['user_id']; if (!isset($names[$student])) { continue; }
            $approved = AssessmentLedger::data($row['payload'])['confirmed'] ?? null;
            if (!$approved) { continue; }
            $r = $approved['result']; $d = $approved['definition'];
            $records[] = ['provider'=>'core-manual','ref'=>'manual:'.$row['assessment_id'],'studentId'=>$student,'studentName'=>$names[$student],
                'title'=>$d['title'],'state'=>'confirmed','version'=>(string) $approved['version'],'sourceHash'=>R::hash($approved),
                'total'=>$r['total'],'maximum'=>$r['weight'],'rawTotal'=>$r['rawTotal'],'rawMaximum'=>$r['rawMaximum'],
                'rubric'=>$r['items'],'evidence'=>$r['evidence'],'occurredAt'=>$d['date'].' 00:00:00','datePrecision'=>'day',
                'sourceUrl'=>'/oj-console/assessments/manual/'.$row['assessment_id'].'?student='.$student,
                'stale'=>(int) $row['definition_revision'] !== $approved['definitionRevision'],
                'corrects'=>$d['corrects'],'original'=>$approved['original']];
        }
        return $records;
    }

    /** Preview is read-only; revision is mandatory so an older file cannot overwrite a newer mark. */
    public function previewCsv(int $actor, int $id, string $csv): array
    {
        $a = $this->activity($actor, $id);
        if (strlen($csv) > 1048576 || !mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw new DomainException('CSV는 UTF-8, 1MB 이내로 준비하세요.');
        }
        $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) { throw new DomainException('CSV를 읽을 수 없습니다.'); }
        fwrite($stream, $csv); rewind($stream);
        try {
            $headers = fgetcsv($stream, escape: '');
            if (!is_array($headers) || count($headers) !== count(array_unique($headers))) { throw new DomainException('CSV 머리글이 없거나 중복되었습니다.'); }
            $allowed = ['student_id','revision','evidence','source_hash','correction_reason'];
            if ($a['mode'] === 'total') { array_push($allowed, 'raw_total', 'raw_maximum'); }
            else {
                foreach ($a['definition']['rubric']['criteria'] as $criterion) {
                    array_push($allowed, 'level:'.$criterion['id'], 'score:'.$criterion['id'], 'evidence:'.$criterion['id']);
                }
            }
            if (array_diff($headers, $allowed) || array_diff(['student_id','revision'], $headers)) {
                throw new DomainException('CSV 머리글을 확인하세요. student_id와 revision이 필요하며 템플릿의 열만 사용할 수 있습니다.');
            }
            $names = $this->ledger->roster($actor, $a['group_id']); $rows = []; $seen = []; $line = 1;
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                ++$line; if ($values === [null] || $values === []) { continue; }
                if (count($rows) >= 1000) { throw new DomainException('CSV는 1,000행까지 미리 볼 수 있습니다. 파일을 나누세요.'); }
                $student = 0; $input = []; $revision = -1; $errors = []; $result = null;
                try {
                    if (count($values) !== count($headers)) { throw new DomainException('열 개수가 머리글과 다릅니다.'); }
                    $v = array_combine($headers, $values);
                    if (!preg_match('/^[1-9]\d*$/D', $v['student_id']) || !preg_match('/^\d+$/D', $v['revision'])) { throw new DomainException('학생 번호와 revision은 정수로 입력하세요.'); }
                    $student = (int) $v['student_id']; $revision = (int) $v['revision'];
                    if (!isset($names[$student])) { throw new DomainException('현재 그룹의 활성 학생이 아닙니다.'); }
                    if (isset($seen[$student])) { throw new DomainException('같은 학생이 CSV에 두 번 이상 포함되었습니다.'); }
                    $seen[$student] = count($rows);
                    $input = ['evidence'=>$v['evidence'] ?? '', 'sourceHash'=>$v['source_hash'] ?? '', 'correctionReason'=>$v['correction_reason'] ?? ''];
                    if ($a['mode'] === 'total') { $input += ['rawTotal'=>$v['raw_total'] ?? '', 'rawMaximum'=>$v['raw_maximum'] ?? $a['definition']['rawMaximum']]; }
                    else {
                        $input['items'] = [];
                        foreach ($a['definition']['rubric']['criteria'] as $criterion) {
                            $key = $criterion['id']; $score = $v['score:'.$key] ?? ''; $level = $v['level:'.$key] ?? '';
                            $input['items'][$key] = $score === '' && $level === '' ? null
                                : ($criterion['rule'] === 'fixed' ? ['level'=>$level] : ['score'=>$score]) + ['evidence'=>$v['evidence:'.$key] ?? ''];
                            if ($criterion['rule'] === 'fixed' && $score !== '' && $input['items'][$key] !== null) { $input['items'][$key]['score'] = $score; }
                        }
                    }
                    $result = $this->grade($a, $input, false);
                    if (($this->mark($a, $student)['revision'] ?? 0) !== $revision) { throw new DomainException('현재 점수 판과 CSV의 revision이 다릅니다. 최신 템플릿을 사용하세요.'); }
                } catch (DomainException $error) { $errors[] = $error->getMessage(); }
                $rows[] = ['row'=>$line,'studentId'=>$student,'name'=>$names[$student] ?? '', 'revision'=>$revision,
                    'input'=>$input,'result'=>$errors ? null : $result,'errors'=>$errors];
            }
            $counts = array_count_values(array_column($rows, 'studentId'));
            foreach ($rows as &$row) { if ($row['studentId'] > 0 && $counts[$row['studentId']] > 1) { $row['errors'][] = '같은 학생의 중복 행입니다.'; } }
            unset($row);
            return ['activity'=>$a,'csvHash'=>hash('sha256', $csv),'rows'=>$rows];
        } finally { fclose($stream); }
    }

    public function importCsv(int $actor, int $id, int $definitionRevision, string $csv, array $students, string $command): array
    {
        $activity = $this->activity($actor, $id);
        $normalizedCsv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $receiptRequest = ['activity'=>$id,'definitionRevision'=>$definitionRevision,'csvHash'=>hash('sha256',$normalizedCsv),'students'=>$students];
        $receipt = $this->ledger->replay($actor, $activity['group_id'], $command, 'manual_csv', $receiptRequest);
        if ($receipt !== null) { return $receipt; }
        $preview = $this->previewCsv($actor, $id, $csv);
        if ($preview['activity']['revision'] !== $definitionRevision) { throw new DomainException('CSV 확인 후 평가 기준이 바뀌었습니다.'); }
        $students = array_values(array_unique($students));
        if (!$students || count($students) > 100 || array_filter($students, static fn($v)=>!is_int($v) || $v < 1)) {
            throw new DomainException('가져올 학생을 1~100명 명시적으로 선택하세요.');
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,100}$/D', $command)) { throw new DomainException('CSV 요청 식별자를 확인하세요.'); }
        $byStudent = [];
        foreach ($preview['rows'] as $row) { if ($row['studentId'] > 0) { $byStudent[$row['studentId']] = $row; } }
        $results = [];
        foreach ($students as $student) {
            $row = $byStudent[$student] ?? null;
            $childCommand = $command.':'.substr($preview['csvHash'], 0, 12).':'.$student;
            if ($row && $row['input']) {
                $prior = $this->ledger->replay($actor, $activity['group_id'], $childCommand, 'manual_draft',
                    ['id'=>$id,'student'=>$student,'definitionRevision'=>$definitionRevision,'revision'=>$row['revision'],'input'=>$row['input']]);
                if ($prior !== null) { $results[] = ['student'=>$student,'outcome'=>'saved','revision'=>$prior['revision'],'reason'=>'이미 저장한 초안 · 중복 저장 없음']; continue; }
            }
            if (!$row || $row['errors']) { $results[] = ['student'=>$student,'outcome'=>'failed','reason'=>implode(' ', $row['errors'] ?? ['CSV에 없는 학생입니다.'])]; continue; }
            try {
                $saved = $this->saveMark($actor, $id, $student, $definitionRevision, $row['revision'], $row['input'], $childCommand);
                $results[] = ['student'=>$student,'outcome'=>'saved','revision'=>$saved['revision'],'reason'=>'초안 저장 · 점수 미확정'];
            } catch (DomainException $error) { $results[] = ['student'=>$student,'outcome'=>'failed','reason'=>$error->getMessage()]; }
        }
        return $this->ledger->write($actor, $activity['group_id'], $command, 'manual_csv', $receiptRequest,
            static fn()=>['activity'=>$id,'csvHash'=>$preview['csvHash'],'results'=>$results]);
    }

    public function csvTemplate(int $actor, int $id): string
    {
        $roster = $this->roster($actor, $id); $a = $roster['activity'];
        $headers = ['student_id','revision','evidence','source_hash','correction_reason'];
        if ($a['mode'] === 'total') { array_push($headers, 'raw_total', 'raw_maximum'); }
        else { foreach ($a['definition']['rubric']['criteria'] as $c) { array_push($headers, ($c['rule'] === 'fixed' ? 'level:' : 'score:').$c['id'], 'evidence:'.$c['id']); } }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) { throw new DomainException('CSV를 만들 수 없습니다.'); }
        try {
            fputcsv($stream, $headers, escape: '');
            foreach ($roster['rows'] as $row) {
                $values = [$row['studentId'],$row['revision'],'','',''];
                if ($a['mode'] === 'total') { array_push($values, '', $a['definition']['rawMaximum']); }
                else { foreach ($a['definition']['rubric']['criteria'] as $_) { array_push($values, '', ''); } }
                fputcsv($stream, $values, escape: '');
            }
            rewind($stream); return (string) stream_get_contents($stream);
        } finally { fclose($stream); }
    }

    /** Download only; quote formula-like text without changing stored evidence or the import template. */
    public function exportCsv(int $actor,int $id):string
    {
        $roster=$this->roster($actor,$id);$stream=fopen('php://temp','r+');
        if($stream===false){throw new DomainException('CSV를 만들 수 없습니다.');}
        try{fputcsv($stream,['학생번호','학생명','학생행판','상태','원점수','원만점','반영점수','반영배점','승인시각','증빙'],escape:'');
            foreach($roster['rows'] as $row){$confirmed=$row['confirmed'];$result=$confirmed['result']??[];
                $values=[$row['studentId'],$row['name'],$row['revision'],$confirmed?'확정':'미채점',$result['rawTotal']??'',$result['rawMaximum']??'',
                    $result['total']??'',$result['weight']??'',$confirmed['confirmedAt']??'',$result['evidence']??''];
                foreach($values as &$value){if(is_string($value)&&preg_match('/^[=+@\-\t\r\n]/u',$value)){$value="'".$value;}}unset($value);
                fputcsv($stream,$values,escape:'');}
            rewind($stream);return (string)stream_get_contents($stream);
        }finally{fclose($stream);}
    }
}
