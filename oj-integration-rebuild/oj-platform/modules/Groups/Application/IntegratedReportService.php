<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Application;

use CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentSourceReader;
use CodingPanda\OjPlatform\Modules\Groups\Contract\StudentAssessmentVisibility;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;
use DomainException;

/** Separate stored student/group reports built directly from authorized original evidence. */
final class IntegratedReportService
{
    public function __construct(private readonly AssessmentLedger $ledger, private readonly AssessmentSourceReader $sources,
        private readonly ManualAssessmentService $manual) {}

    public static function selection(array $input): array
    {
        if (isset($input['includeFields']) && !is_array($input['includeFields'])) { throw new DomainException('보고서 포함 항목 형식을 확인하세요.'); }
        if (isset($input['weights']) && !is_array($input['weights'])) { throw new DomainException('가중치 형식을 확인하세요.'); }
        $out = ['includeManual'=>($input['includeManual'] ?? true) === true,
            'includeFields'=>['score'=>true,'feedback'=>false,'note'=>false],
            'requiredFields'=>[], 'excludedRefs'=>[], 'aggregation'=>$input['aggregation'] ?? 'separate', 'weights'=>[]];
        foreach (['providers','refs','excludedRefs','requiredFields'] as $key) {
            if (!isset($input[$key])) { continue; }
            if (!is_array($input[$key]) || !array_is_list($input[$key]) || count($input[$key]) > 500
                || array_filter($input[$key], static fn($v)=>!is_string($v) || $v === '' || strlen($v) > 500 || str_contains($v, "\0"))) {
                throw new DomainException('보고서의 도구·평가·제외 범위를 확인하세요.');
            }
            $out[$key] = array_values(array_unique($input[$key])); sort($out[$key], SORT_STRING);
        }
        if (isset($input['students'])) {
            if (!is_array($input['students']) || !array_is_list($input['students']) || count($input['students']) > 5000
                || array_filter($input['students'], static fn($v)=>!is_int($v) || $v < 1)) { throw new DomainException('보고서 대상 학생을 확인하세요.'); }
            $out['students'] = array_values(array_unique($input['students'])); sort($out['students'], SORT_NUMERIC);
        }
        foreach (['from','to'] as $key) {
            if (($input[$key] ?? '') === '') { continue; }
            $date = $input[$key];
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) { throw new DomainException('보고서 기간을 확인하세요.'); }
            $out[$key] = $date;
        }
        if (isset($out['from'],$out['to']) && $out['from'] > $out['to']) { throw new DomainException('시작 날짜가 끝 날짜보다 늦습니다.'); }
        if (!in_array($out['aggregation'], ['separate','weighted'], true)) { throw new DomainException('집계 방법을 확인하세요.'); }
        foreach ($input['includeFields'] ?? [] as $field=>$selected) {
            if (!array_key_exists($field, $out['includeFields']) || !is_bool($selected)) { throw new DomainException('보고서 포함 항목을 확인하세요.'); }
            $out['includeFields'][$field] = $selected;
        }
        if (array_diff($out['requiredFields'], array_keys($out['includeFields']))) { throw new DomainException('필수 포함 항목을 확인하세요.'); }
        foreach ($out['requiredFields'] as $field) { if (!$out['includeFields'][$field]) { throw new DomainException('필수 항목은 포함 선택도 켜야 합니다.'); } }
        foreach ($input['weights'] ?? [] as $key=>$weight) { $out['weights'][R::text($key, 500, '집계 항목', true)] = R::number(R::units($weight, '명시 가중치', true)); }
        ksort($out['weights']);
        return $out;
    }

    private static function key(array $record): string { return $record['provider'].'|'.$record['ref']; }

    private static function text(mixed $value): string
    {
        if (is_string($value)) { return trim($value); }
        if (!is_array($value)) { return ''; }
        $parts = [];
        foreach (['feedback','strengths','improvements','next','nextSteps','next_steps','overall','text','body'] as $key) {
            $item = $value[$key] ?? null;
            if (is_string($item) && trim($item) !== '') { $parts[] = trim($item); }
            elseif (is_array($item)) { foreach ($item as $line) { if (is_string($line) && trim($line) !== '') { $parts[] = trim($line); } } }
        }
        return implode("\n", $parts);
    }

    public function prepare(int $actor, int $group, string $scope, int $student, array $selection): array
    {
        $g = $this->ledger->group($actor, $group); $names = $this->ledger->roster($actor, $group);
        if (!in_array($scope, ['student','group'], true)) { throw new DomainException('학생별 또는 그룹별 보고서를 선택하세요.'); }
        $selection = self::selection($selection);
        if ($scope === 'student') { $this->ledger->student($actor, $group, $student); $selection['students'] = [$student]; }
        elseif ($student !== 0) { throw new DomainException('그룹 보고서에는 개별 학생 식별자를 사용하지 않습니다.'); }
        $targetIds = $selection['students'] ?? array_map('intval', array_keys($names));
        if (!$targetIds || array_diff($targetIds, array_keys($names))) { throw new DomainException('현재 그룹의 대상 학생을 명시적으로 선택하세요.'); }
        $query = array_intersect_key($selection, array_flip(['providers','students','refs','from','to']));
        if (isset($query['providers'])) { $query['providers'] = array_values(array_diff($query['providers'], ['core-manual'])); }
        $source = $this->sources->group($actor, $group, $query);
        if (($source['complete'] ?? false) !== true) { throw new DomainException('원본 평가를 완전히 확인하지 못했습니다. '.implode(' ', $source['issues'] ?? [])); }
        $records = $source['records'];
        if ($selection['includeManual'] && (!isset($selection['providers']) || in_array('core-manual', $selection['providers'], true))) {
            foreach ($this->manual->records($actor, $group) as $record) {
                if (!in_array($record['studentId'], $targetIds, true)) { continue; }
                if (isset($selection['refs']) && !in_array($record['ref'], $selection['refs'], true)) { continue; }
                $day = substr($record['occurredAt'], 0, 10);
                if ((isset($selection['from']) && $day < $selection['from']) || (isset($selection['to']) && $day > $selection['to'])) { continue; }
                if ($record['corrects'] !== null) {
                    $found = false;
                    foreach ($records as $index=>$original) {
                        if ($original['provider'] === $record['corrects']['provider'] && $original['ref'] === $record['corrects']['ref'] && $original['studentId'] === $record['studentId']) {
                            if (!hash_equals($record['original']['sourceHash'], $original['sourceHash'])) { throw new DomainException('수기 정정 이후 원본 점수가 바뀌었습니다. 정정 근거를 다시 확인하세요.'); }
                            unset($records[$index]); $found = true;
                        }
                    }
                    if (!$found) { throw new DomainException('정정 원본을 보고서 범위에 함께 포함하세요. 원본과 정정을 중복 합산하지 않습니다.'); }
                }
                $records[] = $record;
            }
        }
        $clean = []; $seen = []; $excluded = [];
        foreach ($records as $record) {
            if (!in_array($record['studentId'], $targetIds, true)) { continue; }
            $key = self::key($record);
            if (in_array($key, $selection['excludedRefs'], true)) { $excluded[] = ['key'=>$key,'student'=>$record['studentId'],'reason'=>'교사 명시 제외']; continue; }
            if (($record['stale'] ?? false) === true || !in_array($record['state'], ['confirmed','published'], true)) { throw new DomainException('확정 기준이 오래되었거나 미확정인 자료가 있습니다. 재확인하거나 명시 제외하세요.'); }
            $identity = $key.'|'.$record['studentId'];
            if (isset($seen[$identity])) { throw new DomainException('같은 평가가 보고서 범위에 중복되었습니다.'); }
            $seen[$identity] = true;
            foreach ($selection['requiredFields'] as $field) {
                if ($field === 'score' ? $record['total'] === null : self::text($record[$field] ?? null) === '') {
                    throw new DomainException('필수 포함 요청한 '.$field.' 자료가 없습니다. 해당 평가를 명시 제외하거나 원본 승인을 완료하세요.');
                }
            }
            $record['studentName'] = $names[$record['studentId']]; $clean[] = $record;
        }
        if (!$clean) { throw new DomainException('이 범위에 확인된 확정 평가 자료가 없습니다. 빈 보고서는 생성하지 않습니다.'); }
        usort($clean, static fn($a,$b)=>[$a['studentId'],$a['provider'],$a['ref']] <=> [$b['studentId'],$b['provider'],$b['ref']]);
        $statuses = array_values(array_filter($source['statuses'] ?? [], static fn($s)=>in_array($s['studentId'], $targetIds, true)));
        usort($statuses, static fn($a,$b)=>[$a['studentId'],$a['provider'],$a['ref']] <=> [$b['studentId'],$b['provider'],$b['ref']]);
        $basis = ['group'=>$group,'scope'=>$scope,'student'=>$student,'selection'=>$selection,'roster'=>array_intersect_key($names,array_flip($targetIds)),
            'records'=>$clean,'statuses'=>$statuses,'excluded'=>$excluded];
        return ['sourceHash'=>R::hash($basis),'basis'=>$basis,'groupName'=>$g->name(),'providers'=>($source['providers'] ?? []) + ['core-manual'=>'외부·수기 평가']];
    }

    private function document(array $prepared): array
    {
        $basis = $prepared['basis']; $selection = $basis['selection']; $rows = $basis['records'];
        $withFinal = array_unique(array_column($rows, 'studentId'));
        $counts = ['students'=>count($basis['roster']),'studentsWithFinal'=>count($withFinal),'finalRecords'=>count($rows),
            'numericRecords'=>0,'nonNumericRecords'=>0,'unsubmitted'=>0,'notEvaluated'=>0,'failed'=>0,'otherStatus'=>0,
            'noStatusEvidence'=>count(array_diff(array_keys($basis['roster']), array_unique(array_merge($withFinal,array_column($basis['statuses'],'studentId')))))];
        foreach ($basis['statuses'] as $state) {
            $key = match ($state['state']) { 'not_started','not_submitted'=>'unsubmitted','submitted','draft','queued','running'=>'notEvaluated','failed','unavailable'=>'failed', default=>'otherStatus' };
            ++$counts[$key];
        }
        $lines = [$prepared['groupName'].' · '.($basis['scope'] === 'student' ? $basis['roster'][$basis['student']].' 통합 평가 보고서' : '그룹 통합 평가 보고서'),
            '대상 '.$counts['students'].'명 · 확정 자료 '.$counts['finalRecords'].'건 · 자료가 있는 학생 '.$counts['studentsWithFinal'].'명',
            '범위: '.($selection['from'] ?? '시작 제한 없음').' ~ '.($selection['to'] ?? '끝 제한 없음')];
        $numerator = 0.0; $denominator = 0.0; $weightedRecords = 0;
        foreach ($rows as $row) {
            $key = self::key($row); $label = $row['studentName'].' · '.$row['title'].' ('.$row['provider'].')';
            if ($row['total'] === null) { ++$counts['nonNumericRecords']; $score = '정량 점수 없음'; }
            else {
                ++$counts['numericRecords']; $score = $row['total'].' / '.$row['maximum'];
                if (array_key_exists('rawTotal', $row)) { $score = '원점수 '.$row['rawTotal'].' / '.$row['rawMaximum'].' → 반영 '.$score; }
                if ($selection['aggregation'] === 'weighted') {
                    if (!array_key_exists($key, $selection['weights'])) { throw new DomainException('가중 집계의 모든 평가에 명시 가중치를 입력하세요: '.$key); }
                    $weight = $selection['weights'][$key]; $numerator += ($row['total'] / $row['maximum']) * $weight;
                    $denominator += $weight; ++$weightedRecords;
                }
            }
            $lines[] = ''; $lines[] = $label;
            if ($selection['includeFields']['score']) { $lines[] = '확정 결과: '.$score; }
            foreach (['feedback'=>'승인 피드백','note'=>'승인 특기사항'] as $field=>$name) {
                if (!$selection['includeFields'][$field]) { continue; }
                $text = self::text($row[$field] ?? null); $lines[] = $name.': '.($text === '' ? '자료 없음 · 포함하지 않음' : $text);
            }
            $lines[] = '근거 판: '.AssessmentLedger::json(is_array($row['version']) ? $row['version'] : ['version'=>$row['version']]);
        }
        $aggregate = null;
        if ($selection['aggregation'] === 'weighted') {
            if ($denominator <= 0) { throw new DomainException('가중 집계에 사용할 정량 확정 점수가 없습니다.'); }
            $aggregate = ['value'=>round($numerator / $denominator * 100, 4),'maximum'=>100,'weightDenominator'=>$denominator,'recordDenominator'=>$weightedRecords,'policy'=>'명시 가중치 · 점수 있는 확정 기록만'];
            $lines[] = ''; $lines[] = '가중 환산 '.$aggregate['value'].' / 100 · 유효 기록 '.$weightedRecords.'건 · 가중치 합 '.$denominator;
        } else { $lines[] = ''; $lines[] = '도구·루브릭·만점이 다른 점수는 합산하지 않았습니다.'; }
        $lines[] = '원본에서 확인한 미제출 '.$counts['unsubmitted'].'건 · 미평가 '.$counts['notEvaluated'].'건 · 실패/조회불가 '.$counts['failed'].'건 · 상태 근거 없는 학생 '.$counts['noStatusEvidence'].'명';
        if ($basis['excluded']) { $lines[] = '교사 명시 제외 '.count($basis['excluded']).'건 (근거 목록에 보관)'; }
        return ['body'=>implode("\n", $lines),'counts'=>$counts,'aggregate'=>$aggregate,'fields'=>$selection['includeFields']];
    }

    public function generate(int $actor, int $group, string $scope, int $student, array $selection, string $expectedSourceHash, string $command): array
    {
        $selection = self::selection($selection);
        return $this->ledger->write($actor, $group, $command, 'report_generate', compact('scope','student','selection','expectedSourceHash'), function () use ($actor,$group,$scope,$student,$selection,$expectedSourceHash): array {
            $prepared = $this->prepare($actor, $group, $scope, $student, $selection);
            if ($expectedSourceHash === '' || !hash_equals($prepared['sourceHash'], $expectedSourceHash)) { throw new DomainException('대상·기간·원본 판이 바뀌었습니다. 미리보기를 다시 확인하세요.'); }
            $document = $this->document($prepared);
            $draft = $document + ['version'=>1,'sourceHash'=>$prepared['sourceHash'],'basis'=>$prepared['basis'],'savedBy'=>$actor,'savedAt'=>$this->ledger->now(),'manuallyEdited'=>false];
            $title = $prepared['groupName'].' · '.($scope === 'group' ? '그룹 보고서' : $prepared['basis']['roster'][$student].' 보고서');
            $id = $this->ledger->db->insert('group_assessment_reports', ['group_id'=>$group,'user_id'=>$student,'scope'=>$scope,'title'=>$title,
                'revision'=>1,'payload'=>AssessmentLedger::json(['draft'=>$draft,'approved'=>null,'published'=>null]),'created_by'=>$actor,'created_at'=>$this->ledger->now(),'updated_at'=>$this->ledger->now()]);
            if ($id < 1) { throw new DomainException('보고서를 저장하지 못했습니다.'); }
            return ['id'=>$id,'revision'=>1,'draft'=>$draft,'approved'=>false,'published'=>false];
        });
    }

    private function stored(int $id, bool $lock = false): array
    {
        $row = $this->ledger->db->row('SELECT * FROM group_assessment_reports WHERE id = %d'.($lock ? ' FOR UPDATE' : ''), [$id]);
        if (!$row) { throw new DomainException('보고서를 찾을 수 없습니다.'); }
        foreach (['id','group_id','user_id','revision'] as $key) { $row[$key] = (int) $row[$key]; }
        $row['payload'] = AssessmentLedger::data($row['payload']); return $row;
    }

    public function read(int $actor, int $id): array
    {
        $row = $this->stored($id); $this->ledger->group($actor, $row['group_id']); return $row;
    }

    public function listing(int $actor, int $group): array
    {
        $this->ledger->group($actor, $group);
        return array_map(function ($row) { $row['payload'] = AssessmentLedger::data($row['payload']); return $row; },
            $this->ledger->db->rows('SELECT * FROM group_assessment_reports WHERE group_id = %d ORDER BY id DESC LIMIT 200', [$group]));
    }

    /** Exact stored report only. A student request cannot select a private teacher version. */
    public function exportSnapshot(int $actor, int $id, string $version, bool $student = false, ?int $expectedVersion = null): array
    {
        if (!in_array($version, ['draft','approved','published'], true) || ($student && $version !== 'published')) {
            throw new DomainException('다운로드할 보고서 판을 확인하세요.', 403);
        }
        if ($student) {
            $data = $this->student($actor, $id); $publication = $data['publication'];
            $body = self::publicationText($publication);
            $document = ['revision'=>$publication['reportVersion'],'body'=>$body];
            $name = $publication['studentName'] ?? ('학생 #'.$actor); $title = $data['title'];
        } else {
            $row = $this->read($actor, $id); $title = $row['title'];
            $document = $row['payload'][$version === 'published' ? 'published' : $version] ?? null;
            if (!$document) { throw new DomainException('선택한 보고서 판이 없습니다.', 404); }
            if ($version === 'published') {
                $name = $document['studentName'] ?? ('학생 #'.$row['user_id']);
                $document = ['revision'=>$document['reportVersion'],'body'=>self::publicationText($document)];
            } else {
                $name = $row['scope'] === 'group' ? '그룹 집계' : ($document['basis']['roster'][$row['user_id']] ?? '학생 #'.$row['user_id']);
                $document = ['revision'=>$document['version'],'body'=>$document['body']];
            }
        }
        if ($expectedVersion !== null && $expectedVersion !== $document['revision']) { throw new DomainException('선택한 보고서 판이 바뀌었습니다. 다시 열어 주세요.', 409); }
        if (trim($document['body']) === '') { throw new DomainException('선택한 판에는 보고서 본문이 없습니다.', 404); }
        return ['studentName'=>$name,'evaluationTitle'=>'통합 평가','worksheetTitle'=>$title,'versionKind'=>$version,'document'=>$document];
    }

    public static function publicationText(array $publication):string
    {
        if(($publication['body']??'')!==''){return $publication['body'];}
        $parts=[];
        foreach($publication['entries']??[] as $entry){$text=$entry['title'];
            if(array_key_exists('total',$entry)){$text.="\n".($entry['total']===null?'정량 점수 없음':$entry['total'].' / '.$entry['maximum'].'점');}
            foreach(['feedback'=>'피드백','note'=>'특기사항'] as $key=>$label){if(!empty($entry[$key])){$text.="\n".$label.': '.$entry[$key];}}
            $parts[]=$text;
        }
        return implode("\n\n",$parts);
    }

    public function history(int $actor, int $id, int $before = 0): array
    {
        $row = $this->read($actor, $id);
        return $this->ledger->db->rows('SELECT id, actor_id, operation, payload, created_at FROM group_assessment_events WHERE group_id = %d AND entity_type = %s AND entity_id = %d'
            .($before > 0 ? ' AND id < %d' : '').' ORDER BY id DESC LIMIT 51',
            $before > 0 ? [$row['group_id'],'report',$id,$before] : [$row['group_id'],'report',$id]);
    }

    private function update(array $row, array $payload): void
    {
        if ($this->ledger->db->update('group_assessment_reports', ['revision'=>$row['revision'] + 1,'payload'=>AssessmentLedger::json($payload),'updated_at'=>$this->ledger->now()], ['id'=>$row['id'],'revision'=>$row['revision']]) !== 1) {
            throw new DomainException('보고서를 다른 창에서 수정했습니다. 작성 내용을 보존하고 최신 판을 비교하세요.');
        }
    }

    public function save(int $actor, int $id, int $revision, string $body, string $command): array
    {
        $initial = $this->read($actor, $id); $body = R::text($body, 60000, '보고서 본문', true);
        return $this->ledger->write($actor, $initial['group_id'], $command, 'report_save', compact('id','revision','body'), function () use ($actor,$id,$revision,$body): array {
            $row = $this->stored($id, true); $this->ledger->group($actor, $row['group_id']);
            if ($row['revision'] !== $revision) { throw new DomainException('보고서 판이 바뀌었습니다.'); }
            $payload = $row['payload']; $draft = $payload['draft'];
            $draft['body'] = $body; $draft['version'] = $revision + 1; $draft['savedBy'] = $actor; $draft['savedAt'] = $this->ledger->now(); $draft['manuallyEdited'] = true;
            $payload['draft'] = $draft; $this->update($row, $payload);
            return ['id'=>$id,'revision'=>$revision + 1,'draft'=>$draft,'approved'=>$payload['approved'],'published'=>$payload['published']];
        });
    }

    public function approve(int $actor, int $id, int $revision, string $draftHash, string $command): array
    {
        $initial = $this->read($actor, $id);
        return $this->ledger->write($actor, $initial['group_id'], $command, 'report_approve', compact('id','revision','draftHash'), function () use ($actor,$id,$revision,$draftHash): array {
            $row = $this->stored($id, true); $this->ledger->group($actor, $row['group_id']); $draft = $row['payload']['draft'];
            if ($row['revision'] !== $revision || !hash_equals(R::hash($draft), $draftHash) || trim($draft['body']) === '') { throw new DomainException('승인할 보고서 판과 본문을 확인하세요.'); }
            $source = $this->prepare($actor, $row['group_id'], $row['scope'], $row['user_id'], $draft['basis']['selection']);
            if (!hash_equals($source['sourceHash'], $draft['sourceHash'])) { throw new DomainException('보고서 근거가 오래되었습니다. 이전 승인·공개본은 유지되며 새 근거로 다시 생성해야 합니다.'); }
            $approved = $draft + ['approvedBy'=>$actor,'approvedAt'=>$this->ledger->now()];
            $payload = $row['payload']; $payload['approved'] = $approved; $this->update($row, $payload);
            return ['id'=>$id,'revision'=>$revision + 1,'approved'=>$approved,'published'=>$payload['published']];
        });
    }

    public function publish(int $actor, int $id, int $revision, array $fields, string $command, bool $revoke = false): array
    {
        $initial = $this->read($actor, $id);
        if ($initial['scope'] !== 'student') { throw new DomainException('그룹 보고서는 다른 학생의 자료를 포함하므로 학생에게 공개할 수 없습니다.'); }
        foreach ($fields as $key=>$value) { if (!in_array($key, ['score','feedback','note','report'], true) || !is_bool($value)) { throw new DomainException('학생 공개 범위를 확인하세요.'); } }
        return $this->ledger->write($actor, $initial['group_id'], $command, $revoke ? 'report_revoke' : 'report_publish', compact('id','revision','fields','revoke'), function () use ($actor,$id,$revision,$fields,$revoke): array {
            $row = $this->stored($id, true); $this->ledger->student($actor, $row['group_id'], $row['user_id']);
            if ($row['revision'] !== $revision) { throw new DomainException('공개할 보고서 판이 바뀌었습니다.'); }
            $payload = $row['payload']; $approved = $payload['approved'];
            if ($revoke) { $payload['published'] = null; $payload['publishedSources'] = null; }
            else {
                if (!$approved || !array_filter($fields)) { throw new DomainException('저장된 보고서 승인과 공개할 항목 선택이 필요합니다.'); }
                $source = $this->prepare($actor, $row['group_id'], 'student', $row['user_id'], $approved['basis']['selection']);
                if (!hash_equals($source['sourceHash'], $approved['sourceHash'])) { throw new DomainException('승인된 보고서의 근거가 바뀌었습니다. 새 판을 확인·승인하세요.'); }
                if ($fields['report'] ?? false) {
                    foreach ($approved['fields'] as $field=>$included) { if ($included && !($fields[$field] ?? false)) { throw new DomainException('보고서 본문에 포함한 '.$field.'도 공개 범위에 포함하거나 본문 공개를 끄세요.'); } }
                }
                $entries = [];
                foreach ($approved['basis']['records'] as $record) {
                    if ($record['studentId'] !== $row['user_id']) { throw new DomainException('다른 학생의 근거가 섞인 보고서는 공개하지 않습니다.'); }
                    $entry = ['title'=>$record['title'],'provider'=>$record['provider']];
                    if ($fields['score'] ?? false) { $entry += ['total'=>$record['total'],'maximum'=>$record['maximum']]; }
                    foreach (['feedback','note'] as $field) { if ($fields[$field] ?? false) { $entry[$field] = self::text($record[$field] ?? null); } }
                    $entries[] = $entry;
                }
                $payload['published'] = ['reportVersion'=>$approved['version'],'studentName'=>$approved['basis']['roster'][$row['user_id']]??('학생 #'.$row['user_id']),'fields'=>$fields,'entries'=>$entries,
                    'body'=>($fields['report'] ?? false) ? $approved['body'] : '', 'publishedAt'=>$this->ledger->now()];
                $payload['publishedSources'] = array_map(static fn(array $record): array => array_intersect_key($record,
                    array_flip(['provider','ref','studentId'])) + ['corrects'=>$record['corrects'] ?? null], $approved['basis']['records']);
            }
            $this->update($row, $payload); return ['id'=>$id,'revision'=>$revision + 1,'published'=>$payload['published']];
        });
    }

    public function student(int $actor, int $id): array
    {
        $row = $this->stored($id);
        if ($row['scope'] !== 'student') { throw new DomainException('본인 보고서만 확인할 수 있습니다.'); }
        $this->ledger->self($actor, $row['group_id'], $row['user_id']);
        if (!$row['payload']['published']) { throw new DomainException('공개된 보고서가 없습니다.'); }
        $records = $this->publishedRecords($row);
        if (!is_array($records) || !$records || !$this->sources instanceof StudentAssessmentVisibility) {
            throw new DomainException('보고서의 원본 평가 열람 범위를 확인할 수 없습니다.', 404);
        }
        $this->sources->assertStudentVisible($actor, $row['group_id'], [...$records, ...$this->manual->studentSources($actor, $row['group_id'], $records)]);
        return ['id'=>$id,'title'=>$row['title'],'publication'=>$row['payload']['published']];
    }

    /** An older published version keeps its own basis even after a newer draft is approved. */
    private function publishedRecords(array $row): ?array
    {
        if (array_key_exists('publishedSources', $row['payload'])) {
            return is_array($row['payload']['publishedSources']) ? $row['payload']['publishedSources'] : null;
        }
        $version = $row['payload']['published']['reportVersion'] ?? null;
        $approved = $row['payload']['approved'] ?? null;
        if (($approved['version'] ?? null) === $version) { return $approved['basis']['records'] ?? null; }
        $offset = 0;
        do {
            $events = $this->ledger->db->rows('SELECT payload FROM group_assessment_events WHERE group_id = %d AND entity_type = %s AND entity_id = %d AND operation = %s ORDER BY id DESC LIMIT 100 OFFSET %d',
                [$row['group_id'], 'report', $row['id'], 'report_approve', $offset]);
            foreach ($events as $event) {
                $approved = AssessmentLedger::data($event['payload'])['response']['approved'] ?? null;
                if (($approved['version'] ?? null) === $version) { return $approved['basis']['records'] ?? null; }
            }
            $offset += count($events);
        } while (count($events) === 100);
        return null;
    }

    /** The batch is the same single-target service, with frozen target/source or draft versions. */
    public function bulk(int $actor, string $operation, array $targets, array $selection, string $command): array
    {
        if (!in_array($operation, ['generate','approve'], true) || !$targets || !array_is_list($targets) || count($targets) > 100
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,90}$/D', $command)) { throw new DomainException('개별 보고서 대상 1~100개와 일괄 작업을 확인하세요.'); }
        $results = []; $seen = [];
        foreach ($targets as $target) {
            if (!is_array($target)) { throw new DomainException('보고서 대상 형식을 확인하세요.'); }
            $identity = $operation === 'approve' ? 'report:'.($target['id'] ?? '') : ($target['scope'] ?? '').':'.($target['group'] ?? '').':'.($target['student'] ?? 0);
            if (isset($seen[$identity])) { $results[] = ['target'=>$identity,'outcome'=>'skipped','reason'=>'중복 선택']; continue; }
            $seen[$identity] = true;
            try {
                $key = $command.':'.substr(hash('sha256', $identity), 0, 24);
                if ($operation === 'generate') { $saved = $this->generate($actor, (int) ($target['group'] ?? 0), (string) ($target['scope'] ?? ''), (int) ($target['student'] ?? 0), $selection, (string) ($target['sourceHash'] ?? ''), $key); }
                else { $saved = $this->approve($actor, (int) ($target['id'] ?? 0), (int) ($target['revision'] ?? -1), (string) ($target['draftHash'] ?? ''), $key); }
                $results[] = ['target'=>$identity,'outcome'=>'done','id'=>$saved['id'],'revision'=>$saved['revision']];
            } catch (DomainException $error) { $results[] = ['target'=>$identity,'outcome'=>'failed','reason'=>$error->getMessage(),'retry'=>$target]; }
        }
        return $results;
    }
}
