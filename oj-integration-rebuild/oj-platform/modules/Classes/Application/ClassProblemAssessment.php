<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblemRubric;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionQuery;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

final class ClassProblemAssessment
{
    private ?\Closure $publicationReader=null;
    private ?\Closure $participationPublisher=null;
    private ?\Closure $participationView=null;
    public function attachParticipation(callable $publisher,callable $view):void
    {if($this->participationPublisher!==null){throw new \LogicException('참여 연결은 한 번만 설정합니다.');}$this->participationPublisher=\Closure::fromCallable($publisher);$this->participationView=\Closure::fromCallable($view);}
    public function participationPanel(int $actor,int $classId,bool $teacher=false):string
    {return $this->participationView===null?'':($this->participationView)($actor,$classId,$teacher);}
    /** Immutable assigned version; this read never fetches answers or scores. */
    public function participationSnapshot(int $actor,int $classId,int $student=0,?int $version=null):array
    {
        $class=$this->classes->findVisible($classId,$actor);$teacher=$this->classes->canManage($actor,$class);
        if(!$teacher&&($student!==$actor||!$this->classes->isActiveLearner($classId,$actor))){throw new DomainException('배정된 본인 평가만 참여할 수 있습니다.',403);}
        $current=$this->state($classId);$row=$student>0?$this->db->row('SELECT assessment_revision FROM class_assessment_results WHERE class_id=%d AND user_id=%d',[$classId,$student]):null;
        if($student>0&&$row===null){throw new DomainException('해당 학생에게 배포한 평가가 없습니다.',403);}
        $version??=$row===null?$current['revision']:(int)$row['assessment_revision'];
        if($student>0&&(int)$row['assessment_revision']!==$version){$history=$this->db->row('SELECT id FROM class_assessment_history WHERE class_id=%d AND assessment_revision=%d AND user_id=%d AND event=%s LIMIT 1',[$classId,$version,$student,'assign']);if($history===null){throw new DomainException('해당 학생의 배포 이력이 없습니다.',403);}}
        $definition=$version===$current['revision']?$current:$this->version($classId,$version);
        if(!is_array($definition)||empty($definition['active'])){throw new DomainException('실제로 배포한 평가 판만 참여할 수 있습니다.',409);}
        return ['class'=>$class,'teacher'=>$teacher,'version'=>$version,'currentRevision'=>$current['revision'],'assignedRevision'=>$row===null?null:(int)$row['assessment_revision'],'definition'=>$definition];
    }

    public function setPublicationReader(callable $reader):void
    {
        if($this->publicationReader!==null){throw new \LogicException('평가 공개 reader는 한 번만 연결할 수 있습니다.');}
        $this->publicationReader=\Closure::fromCallable($reader);
    }
    public function __construct(
        private readonly ApplicationDatabase $db,
        private readonly ClassService $classes,
        private readonly ClassRepository $repository,
        private readonly SubmissionProjectionProvider $submissions,
        private readonly WordPressUserGateway $users,
        private readonly Clock $clock
    ) {}

    private function lockRevision(int $classId, int $revision): void
    {
        $record = $this->db->row('SELECT assessment_revision, deleted_at FROM classes WHERE id = %d FOR UPDATE', [$classId]);
        if (!$record || $record['deleted_at'] !== null || (int) $record['assessment_revision'] !== $revision) {
            throw new DomainException('수업 또는 평가가 변경되었습니다. 새로고침하세요.');
        }
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function state(int $id): array
    {
        $row = $this->db->row('SELECT assessment_revision, assessment_config FROM classes WHERE id = %d', [$id]);
        return ['revision'=>(int) ($row['assessment_revision'] ?? 0)]
            + (isset($row['assessment_config']) ? json_decode($row['assessment_config'], true, 512, JSON_THROW_ON_ERROR) : []);
    }

    private function utc(?string $date): ?string
    {
        if ($date === null || $date === '') { return null; }
        $normalized = str_replace('T', ' ', $date);
        if (strlen($normalized) === 16) { $normalized .= ':00'; }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, $this->clock->now()->getTimezone());
        if (!$local || $local->format('Y-m-d H:i:s') !== $normalized) { throw new DomainException('인정 기간의 날짜와 시간을 확인하세요.'); }
        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function problemWindows(int $id, int $actor, string $start, string $end, ?array $links = null, bool $history = false): array
    {
        $class = $this->classes->findManaged($id, $actor);
        if ($class->isDeleted() && !$history) { throw new DomainException('보관한 수업입니다.'); }
        $start = $this->utc($start);
        $end = $this->utc($end);
        if ($start !== null && $end !== null && $start > $end) { throw new DomainException('인정 기간을 확인하세요.'); }
        $windows = [];
        foreach ($links ?? $this->classes->classProblems($id) as $link) {
            if (!$link->isVisible()) { continue; }
            $starts = array_filter([$start, $this->utc($class->startsAt()), $this->utc($link->availableFrom())]);
            $ends = array_filter([$end, $this->utc($class->endsAt()), $this->utc($link->availableUntil())]);
            $from = $starts ? max($starts) : null;
            $until = $ends ? min($ends) : null;
            if ($from === null || $until === null || $from <= $until) {
                $windows[$link->problemId()] = ['from'=>$from, 'until'=>$until];
            }
        }
        return $windows;
    }

    /** Refreshing an editor reads the current catalogue; it never updates a deployed definition or its grades. */
    public function editorInventory(int $actor, int $id): array
    {
        $class = $this->classes->findManaged($id,$actor);
        $links = $this->classes->classProblems($id);
        $windows = $this->problemWindows($id,$actor,'','',$links, history: true);
        $local = $this->clock->now()->getTimezone();
        foreach ($windows as &$window) {
            foreach ($window as &$value) {
                if ($value !== null) { $value = (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone($local)->format('Y-m-d\TH:i:s'); }
            }
            unset($value);
        }
        unset($window);
        $bundles = [];
        if (method_exists($class,'workspaceSections')) {
            foreach (\CodingPanda\OjPlatform\Modules\Classes\Domain\ClassBlocks::fromSections($class->workspaceSections()) as $block) {
                if ($block['type']==='problems') { $bundles[] = ['title'=>$block['title'],'problems'=>array_column($block['items'],'problem')]; }
            }
        }
        return ['courseCount'=>count($links),'visibleCount'=>count(array_filter($links,static fn($p)=>$p->isVisible())),
            'editorWindows'=>$windows,'bundles'=>$bundles];
    }

    /** Read only the current teacher's own saved class rubrics, without learners or assignments. */
    public function rubricPage(int $actor, int $id, int $before = 0): array
    {
        $this->classes->findManaged($id, $actor);
        $values = [$actor];
        $cursor = '';
        if ($before > 0) { $cursor = ' AND id < %d'; $values[] = $before; }
        $rows = $this->db->rows('SELECT id, name, assessment_config FROM classes WHERE owner_user_id = %d'
            .' AND assessment_config IS NOT NULL'.$cursor.' ORDER BY id DESC LIMIT 11', $values);
        $more = count($rows) > 10;
        $rows = array_slice($rows, 0, 10);
        $items = [];
        foreach ($rows as $row) {
            $saved = json_decode($row['assessment_config'], true, 512, JSON_THROW_ON_ERROR);
            $criteria = [];
            foreach ($saved['definition']['criteria'] ?? [] as $c) {
                $levels = [];
                foreach ($c['levels'] as $l) { $levels[] = ['score'=>$l['score'], 'label'=>$l['label']]; }
                $criteria[] = ['name'=>$c['name'], 'levels'=>$levels];
            }
            if ($criteria) { $items[] = ['title'=>$row['name'], 'criteria'=>$criteria]; }
        }
        return ['items'=>$items, 'next'=>$more ? (int)end($rows)['id'] : null];
    }

    public function exportDefinition(int $actor, int $id): ?array
    {
        $this->classes->findManaged($id, $actor);
        return $this->state($id)['definition'] ?? null;
    }

    public function importDefinition(int $actor, int $id, array $definition, array $problemMap): void
    {
        $keys = [];
        foreach ($definition['criteria'] ?? [] as $criterion) {
            foreach ($criterion['problems'] ?? [] as $number) { if (is_int($number)) { $keys[$number] = true; } }
        }
        foreach ($definition['practice'] ?? [] as $number) { if (is_int($number)) { $keys[$number] = true; } }
        $mapped = ClassProblemRubric::remap($definition, array_intersect_key($problemMap, $keys));
        $windows = $this->problemWindows($id, $actor, '', '');
        $mappedIds = array_values(array_intersect_key($problemMap, $keys));
        if (array_diff($mappedIds, array_keys($windows))) { throw new DomainException('수업에서 복원된 평가 대상 문제를 확인하세요.'); }
        // The composite package importer owns the transaction and rolls back all modules together.
        $config = ['definition'=>$mapped, 'start'=>'', 'end'=>'', 'windows'=>array_intersect_key($windows, array_flip($mappedIds)), 'active'=>false];
        if ($this->db->update('classes', ['assessment_config'=>self::json($config),'assessment_revision'=>1], ['id'=>$id,'assessment_revision'=>0]) !== 1) {
            throw new DomainException('이미 평가가 있는 수업에는 가져올 수 없습니다.');
        }
    }

    private function logEvent(int $classId, int $version, int $student, int $actor, string $event, string $reason, array $payload): void
    {
        $this->db->insert('class_assessment_history', ['class_id'=>$classId,'assessment_revision'=>$version,
            'user_id'=>$student,'actor_id'=>$actor,'event'=>$event,'reason'=>$reason,'payload'=>self::json($payload),
            'created_at'=>$this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
    }

    private function version(int $classId, int $version): ?array
    {
        $row = $this->db->row('SELECT payload FROM class_assessment_history WHERE class_id = %d AND assessment_revision = %d AND event = %s ORDER BY id DESC LIMIT 1',
            [$classId,$version,'version']);
        return $row ? json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function save(int $actor, int $id, int $revision, array $input, string $start, string $end, bool $deploy, string $reason = '', ?array $selected = null): void
    {
        $windows = $this->problemWindows($id, $actor, $start, $end);
        $definition = ClassProblemRubric::validate($input, array_keys($windows));
        $config = ['definition'=>$definition, 'start'=>$start, 'end'=>$end, 'windows'=>$windows, 'active'=>$deploy];
        if ($deploy) { $config['rosterVerifiedAt'] = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
        $reason = trim($reason);
        if (strlen($reason) > 2000) { throw new DomainException('정정 사유를 더 짧게 입력하세요.'); }
        $this->db->beginTransaction();
        try {
            $this->lockRevision($id, $revision);
            $previous = $this->state($id);
            if (!empty($previous['active']) && !$this->version($id,$revision)) {
                // Preserve assignments first deployed before immutable version history was available.
                $this->logEvent($id,$revision,0,0,'version','기존 배포판', $previous);
            }
            if ($this->db->update('classes', ['assessment_config'=>self::json($config),'assessment_revision'=>$revision+1],
                ['id'=>$id,'assessment_revision'=>$revision]) !== 1) {
                throw new DomainException('평가가 변경되었습니다. 새로고침한 뒤 다시 확인하세요.');
            }
            if ($deploy) {
                $approved = $this->classes->learnerApprovalDates($id);
                $existing = array_column($this->db->rows('SELECT * FROM class_assessment_results WHERE class_id = %d', [$id]), null, 'user_id');
                if ($existing && $reason === '') { throw new DomainException('기존 배포를 정정하는 사유를 입력하세요.'); }
                // Class-scoped submissions are accepted only after the submitting user's participation check.
                $students = $this->classes->activeLearnerUserIds($id);
                if ($selected !== null) {
                    if (!$existing || !$selected || count($selected) !== count(array_unique($selected)) || array_diff($selected,$students)) {
                        throw new DomainException('정정할 현재 수업 학생을 한 명 이상 선택하세요.');
                    }
                    $students = $selected;
                }
                if (!$students) { throw new DomainException('수업에 참여 학생을 추가한 뒤 배포하세요.'); }
                $this->logEvent($id,$revision+1,0,$actor,'version',$reason,$config);
                foreach ($students as $student) {
                    $prior = $existing[$student] ?? null;
                    $this->logEvent($id,$revision+1,$student,$actor,'assign',$reason,['previous_version'=>(int)($prior['assessment_revision'] ?? 0)]);
                    $data = ['assessment_revision'=>$revision+1, 'eligible_from'=>$this->utc($approved[$student] ?? null),
                        'confirmed'=>null, 'revision'=>0];
                    if (isset($prior['feedback'])) {
                        // A new version needs a new score approval; written feedback and 특기사항 stay as unapproved drafts.
                        $note = self::noteOf($prior['feedback']);
                        $data['feedback'] = self::feedbackColumn(['approved'=>false,'approvedAt'=>null] + self::feedbackOf($prior['feedback']),
                            ['approved'=>false,'approvedAt'=>null,'recheck'=>false] + $note);
                    }
                    if (isset($existing[$student])) { $this->db->update('class_assessment_results', $data, ['id'=>$existing[$student]['id']]); }
                    else { $this->db->insert('class_assessment_results', ['class_id'=>$id, 'user_id'=>$student] + $data); }
                }
            }
            if($deploy&&$this->participationPublisher!==null){($this->participationPublisher)($actor,$id,$revision+1,$config,$students);}
            $this->db->commit();
        } catch (Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    public function teacher(int $actor, int $id, int $historyPage = 0, int $historyStudent = 0, bool $receipts = false): array
    {
        $this->classes->findManaged($id, $actor);
        $state = $this->state($id);
        if (!$receipts) {
            $state += $this->editorInventory($actor,$id);
            $state['available'] = array_keys($this->problemWindows($id, $actor, $state['start'] ?? '', $state['end'] ?? '', history: true));
        }
        $state['rows'] = [];
        $state['historyPage'] = max(0,min(1000000,$historyPage));
        $state['historyStudent'] = max(0,$historyStudent);
        $historyWhere = $historyStudent > 0 ? ' AND user_id = %d' : '';
        $historyArgs = $historyStudent > 0 ? [$id,$historyStudent] : [$id];
        $state['history'] = $receipts ? [] : $this->db->rows('SELECT id, user_id, actor_id, assessment_revision, event, reason, payload, created_at FROM class_assessment_history WHERE class_id = %d'
            .$historyWhere.' ORDER BY id DESC LIMIT 31 OFFSET %d',[...$historyArgs,30*$state['historyPage']]);
        $state['moreHistory'] = count($state['history']) > 30;
        $state['history'] = array_slice($state['history'],0,30);
        $versions = [];
        $state['deployments'] = [];
        $columns =$receipts ? 'user_id,assessment_revision,eligible_from,revision' : '*';
        foreach ($this->db->rows('SELECT '.$columns.' FROM class_assessment_results WHERE class_id = %d ORDER BY user_id', [$id]) as $assigned) {
            $versions[(int)$assigned['assessment_revision']][] = $assigned;
        }
        foreach ($versions as $version=>$rows) {
            $frozen = $this->version($id,$version);
            if (!$frozen && !empty($state['active']) && $version === $state['revision']) { $frozen = $state; }
            if (!$frozen) {
                // Older installations could replace an assigned definition with an unassigned draft.
                // Keep existing published scores and require a reasoned new version before regrading.
                $state['deployments'][$version] = ['start'=>'','end'=>'','students'=>count($rows),'legacy'=>true];
                $users = $this->users->findMany(array_map('intval',array_column($rows,'user_id')));
                $names = [];
                foreach ($users as $user) { $names[$user->userId()]=$user->displayName(); }
                foreach ($rows as $row) {
                    $student=(int)$row['user_id'];
                    $state['rows'][$student]=['name'=>$names[$student]??('#'.$student),'version'=>$version,
                        'status'=>'이전 배포판 확인 필요','result'=>null,'confirmed'=>$row['confirmed'] ?? null,
                        'published'=>$row['published'] ?? null,'revision'=>(int)($row['revision'] ?? 0),
                        'feedback'=>self::feedbackOf($row['feedback'] ?? null),'note'=>self::noteOf($row['feedback'] ?? null)];
                }
                continue;
            }
            // D-017: one deployment row per assigned version (판) of this class assessment.
            $state['deployments'][$version] = ['start'=>(string) ($frozen['start'] ?? ''),'end'=>(string) ($frozen['end'] ?? ''),
                'students'=>count($rows),'legacy'=>false];
            if (!$receipts) { $frozen['available'] = array_keys($this->problemWindows($id,$actor,$frozen['start'],$frozen['end'], history: true)); }
            $state['rows'] += $this->gradeRows($id,$version,$frozen,$rows,$receipts);
        }
        ksort($state['rows'], SORT_NUMERIC);
        krsort($state['deployments'], SORT_NUMERIC);
        $state['today'] = $this->clock->now()->format('Y-m-d');
        return $state;
    }

    /** Read submitted originals only for an explicit print request, through the existing source authorization gateway. */
    public function reportStudentWork(int $actor, int $id, array $students, callable $source, array $snapshots): array
    {
        $class = $this->classes->findManaged($id, $actor);
        if (!$this->classes->canManage($actor, $class)) { throw new DomainException('학생 작성 내용을 볼 권한이 없습니다.'); }
        if (!$students || count($students) > 100 || count($students) !== count(array_unique($students))
            || array_filter($students, static fn($student): bool => !is_int($student) || $student < 1)) {
            throw new DomainException('출력할 학생을 확인하세요.');
        }
        $report = $this->teacher($actor, $id);
        foreach ($students as $student) {
            $row = $report['rows'][$student] ?? null;
            if ($row && empty($row['result']) && ($row['confirmed'] ?? null) !== null) {
                throw new DomainException('과거 확정 점수의 제출 원문 묶음을 확인할 수 없습니다. 학생 작성 내용을 끄고 요약만 출력하세요.');
            }
        }
        $state = $this->teacher($actor, $id, receipts: true);
        if (array_diff($students, array_keys($state['rows']))) { throw new DomainException('배정된 학생을 확인하세요.'); }
        foreach ($students as $student) {
            if (!isset($snapshots[$student], $state['rows'][$student]['workSnapshot'])
                || !hash_equals($state['rows'][$student]['workSnapshot'], $snapshots[$student])) {
                throw new DomainException('평가나 제출이 변경되었습니다. 새로고침한 뒤 다시 출력하세요.');
            }
        }
        $work = [];
        $sourceChecks = [];
        foreach ($students as $student) {
            $row = $state['rows'][$student];
            $receipts = $row['receipts'] ?? [];
            uasort($receipts, static fn(array $a, array $b): int => [$a['problem'], $a['at']] <=> [$b['problem'], $b['at']]);
            $sections = [];
            foreach ($receipts as $sid=>$receipt) {
                $text = $source((int) $sid, $receipt);
                $sourceChecks[] = [(int)$sid, $receipt, $text === null ? null : hash('sha256',$text)];
                $sections[] = ['label'=>'문제 #'.$receipt['problem'].' · 제출 #'.$sid.' · '.$receipt['at'].' (UTC)',
                    'text'=>$text === null ? '제출 원문이 없거나 조회 권한이 없습니다.' : ($text === '' ? '저장된 제출 원문이 없습니다.' : $text)];
            }
            $work[$student] = ['student'=>$row['name'], 'activity'=>$class->name().' · 문제 풀이 평가 ('.$row['version'].'판)', 'sections'=>$sections];
        }
        foreach ($sourceChecks as [$sid,$receipt,$expected]) {
            $text = $source($sid,$receipt);
            if ($expected !== ($text === null ? null : hash('sha256',$text))) {
                throw new DomainException('제출 원문이 변경되었습니다. 새로고침한 뒤 다시 출력하세요.');
            }
        }
        $latest = $this->teacher($actor, $id, receipts: true);
        foreach ($students as $student) {
            if (!isset($latest['rows'][$student]['workSnapshot']) || !hash_equals($snapshots[$student], $latest['rows'][$student]['workSnapshot'])) {
                throw new DomainException('평가나 제출이 변경되었습니다. 새로고침한 뒤 다시 출력하세요.');
            }
        }
        return $work;
    }

    private function gradeRows(int $id, int $version, array $state, array $rows, bool $receipts = false): array
    {
        $gradedRows = [];
        $identities = $rows ? $this->users->findMany(array_map('intval', array_column($rows, 'user_id'))) : [];
        $byId = [];
        $byLogin = [];
        foreach ($identities as $identity) {
            $byId[$identity->userId()] = $identity;
            $byLogin[$identity->userLogin()] = $identity->userId();
        }
        $graded = [];
        foreach ($state['definition']['criteria'] as $criterion) {
            foreach ($criterion['problems'] as $number) { $graded[$number] = true; }
        }
        $now=$this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $endTimes=array_column(array_intersect_key($state['windows'],$graded),'until');
        $closed=$endTimes && !in_array(null,$endTimes,true) && max($endTimes)<$now;
        $eligibleFrom = array_column($rows, 'eligible_from', 'user_id');
        $accepted = $pending = $attempted = $uncertain = $received = $snapshotItems = [];
        $verifiedAt = $state['rosterVerifiedAt'] ?? null;
        if ($byLogin && $graded) {
            $items = $this->submissions->reportAll(new SubmissionProjectionQuery(array_keys($byLogin), array_keys($graded), 0, $id));
            foreach ($items as $submission) {
                $student = $byLogin[$submission->userLogin()] ?? null;
                $number = $submission->problemId();
                if (!$student || !isset($graded[$number]) || !$submission->isValid() || $submission->contestId() !== 0) { continue; }
                $window = $state['windows'][$number];
                $submitted = $submission->submittedAt();
                if (($eligibleFrom[$student] !== null && $submitted < $eligibleFrom[$student])
                    || ($window['from'] !== null && $submitted < $window['from'])
                    || ($window['until'] !== null && $submitted > $window['until'])) { continue; }
                if ($eligibleFrom[$student] === null && ($verifiedAt === null || $submitted < $verifiedAt)) {
                    $uncertain[$student][$number] = true;
                    continue;
                }
                $snapshotItems[$student][$submission->submissionId()] = [$number, $submission->userLogin(), $submitted,
                    $submission->classId(), $submission->resultCode(), $submission->isProcessing()];
                if ($receipts) {
                    if ($submission->classId() === $id) {
                        $received[$student][$submission->submissionId()] = ['problem'=>$number,'at'=>$submitted,'login'=>$submission->userLogin()];
                    }
                    continue;
                }
                $attempted[$student] = true;
                if ($submission->isProcessing() || $submission->resultCode()===18) { $pending[$student][$number] = true; }
                elseif ($submission->resultCode() === 4) {
                    $accepted[$student][$number] = min($accepted[$student][$number] ?? PHP_INT_MAX, $submission->submissionId());
                }
            }
        }
        // Removed or hidden links may have denied the student a chance to solve them.
        foreach ($rows as $row) {
            $student = (int) $row['user_id'];
            $snapshot = $snapshotItems[$student] ?? [];
            ksort($snapshot, SORT_NUMERIC);
            $workSnapshot = hash('sha256', self::json([$id, $version, $student, (int)($row['revision'] ?? 0),
                $state['definition'], $state['windows'], $eligibleFrom[$student], $snapshot]));
            if ($receipts) {
                $gradedRows[$student] = ['name'=>isset($byId[$student]) ? $byId[$student]->displayName() : '#'.$student,
                    'version'=>$version,'workSnapshot'=>$workSnapshot,'receipts'=>$received[$student] ?? [],'status'=>!isset($byId[$student]) ? '계정 확인 필요'
                        : (($eligibleFrom[$student] === null || isset($uncertain[$student])) ? '참여 자격 확인 필요' : '')];
                continue;
            }
            if (!isset($byId[$student])) { continue; }
            $solved = $accepted[$student] ?? [];
            $awaiting = array_diff_key($pending[$student] ?? [], $solved);
            $missing = array_diff(array_keys($graded), $state['available'], array_keys($solved));
            foreach ($graded as $pid=>$_) {
                $window=$state['windows'][$pid];
                if(!isset($solved[$pid]) && $window['until']!==null && $eligibleFrom[$student]!==null && $window['until']<$eligibleFrom[$student]) { $missing[]=$pid; }
            }
            $unknownAccess = array_diff_key($uncertain[$student] ?? [], $solved);
            if ($eligibleFrom[$student] === null) {
                foreach (array_diff_key($graded,$solved) as $pid=>$_) {
                    $until = $state['windows'][$pid]['until'];
                    if ($verifiedAt === null || ($until !== null && $until < $verifiedAt)) { $unknownAccess[$pid] = true; }
                }
            }
            $status = match (true) {
                (bool)$unknownAccess => '참여 자격 확인 필요',
                (bool)$missing => '문제 제공 여부 확인',
                (bool)$awaiting => '채점 중',
                isset($attempted[$student]) => '채점 가능',
                $closed => '미응시',
                default => '미제출',
            };
            $result = $status === '채점 가능' ? ClassProblemRubric::score($state['definition'], $solved) : null;
            if($status==='미응시' && isset($state['definition']['absenceScore'])) {
                $maximum=ClassProblemRubric::score($state['definition'],[])['maximum'];
                $result=['total'=>$state['definition']['absenceScore'],'maximum'=>$maximum,'criteria'=>[],'exception'=>'미응시'];
            }
            $gradedRows[$student] = ['name'=>$byId[$student]->displayName(), 'version'=>$version, 'status'=>$status, 'result'=>$result,
                'workSnapshot'=>$workSnapshot,
                'confirmed'=>$row['confirmed'], 'published'=>$row['published'], 'revision'=>(int) $row['revision'],
                'feedback'=>self::feedbackOf($row['feedback'] ?? null), 'note'=>self::noteOf($row['feedback'] ?? null)];
            $submissionVersion=hash('sha256',self::json([$id,$version,$student,$state['definition'],$state['windows'],$eligibleFrom[$student],$snapshot]));
            $gradedRows[$student]=ClassTeacherAssessment::project($gradedRows[$student],$row['teacher_grade']??null,$state['definition'],$submissionVersion);
        }
        return $gradedRows;
    }

    public static function fingerprint(int $version, array $result): string
    {
        return hash('sha256', self::json([$version, $result]));
    }

    /** @param array{scope?:string,feedback?:bool,notes?:bool} $options publication choices (D-017) */
    public function record(int $actor, int $classId, int $student, int $version, int $revision, string $fingerprint, bool $publish, array $options = []): void
    {
        $state = $this->teacher($actor, $classId);
        $row = $state['rows'][$student] ?? [];
        $result = $row['result'] ?? null;
        if (!empty($row['teacherGradeStale'])) { throw new DomainException('직접 채점의 제출·기준 판이 바뀌었습니다. 새 초안을 검토·확정하세요.'); }
        if (($row['version'] ?? -1) !== $version || ($row['revision'] ?? -1) !== $revision || !$result
            || !hash_equals(self::fingerprint($version, $result), $fingerprint)) {
            throw new DomainException('채점 근거나 평가가 변경되었습니다. 결과를 다시 확인하세요.');
        }
        $snapshot = self::scoreSnapshot($row);
        if ($publish && $row['confirmed'] !== $snapshot) { throw new DomainException('현재 계산된 점수를 먼저 확정하세요.'); }
        // D-016/D-017: approved feedback (and, when chosen, approved 특기사항) is published with the approved score.
        $this->write($actor, $classId, (int) $state['revision'], $student, $row,
            [$publish ? 'published' : 'confirmed'=>$publish ? self::publishedSnapshot($row, $options) : $snapshot],
            $publish ? 'publish' : 'confirm', $publish ? $result + ['notesIncluded'=>self::publishOptions($options)['notes']] : $result);
    }

    public const BULK_LIMIT = 100;
    public const FEEDBACK_FIELDS = ['feedback'=>'피드백','strengths'=>'잘한 점','next'=>'다음에 해볼 것','overall'=>'종합 의견'];
    public const NOTE_LIMIT = 500;
    public const NOTE_BASIS_LIMIT = 4000;
    /** D-017 특기사항 작성 방법 (ML 실습의 과목별 세부능력 특기사항 기준). Shown as the teacher's writing guide. */
    public const NOTE_GUIDE = [
        '학생참여형 수업과 수업 연계 수행평가에서 교사가 관찰·평가한 내용만 기록합니다.',
        '성취기준에 따른 성취 특성, 참여 정도, 자기주도적 학습의 변화와 성장을 근거가 있는 범위에서 서술합니다.',
        '실제로 이해·수행한 내용과 학습 특성을 적습니다. 보고서의 자기 진술만으로 참여 태도나 성장을 단정하지 않습니다.',
        '명사형으로 종결합니다. 예: 설명함. 비교하여 분석함. 오류를 찾아 수정함. 문제 해결 과정이 체계적임.',
        '‘하였음’, ‘할 수 있음’을 일괄 금지하지 않습니다. 실제 관찰·평가 근거가 있어야 합니다.',
        '한글 표기를 원칙으로 하고 아라비아 숫자를 사용합니다. 총 500자 안에서 이 활동의 분량만 배정합니다.',
    ];

    /** @return array{basis:string,text:string,approved:bool,approvedAt:?string,recheck:bool} */
    public static function noteOf(?string $json): array
    {
        $saved = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $note = is_array($saved) && is_array($saved['note'] ?? null) ? $saved['note'] : [];
        return ['basis'=>is_string($note['basis'] ?? null) ? $note['basis'] : '', 'text'=>is_string($note['text'] ?? null) ? $note['text'] : '',
            'approved'=>($note['approved'] ?? false) === true, 'approvedAt'=>is_string($note['approvedAt'] ?? null) ? $note['approvedAt'] : null,
            'recheck'=>($note['recheck'] ?? false) === true];
    }

    /** The feedback column keeps the D-016 feedback keys and adds the 특기사항 under "note" (D-017, no schema change). */
    private static function feedbackColumn(array $feedback, array $note): string
    {
        $value = array_intersect_key($feedback, self::FEEDBACK_FIELDS + ['approved'=>true,'approvedAt'=>true]);
        if ($note['basis'] !== '' || $note['text'] !== '' || $note['approved'] || $note['recheck']) {
            $value['note'] = ['basis'=>$note['basis'],'text'=>$note['text'],'approved'=>$note['approved'],
                'approvedAt'=>$note['approvedAt'],'recheck'=>$note['recheck']];
        }
        return self::json($value);
    }

    public static function hasNote(array $row): bool
    {
        return trim((string) ($row['note']['text'] ?? '')) !== '';
    }

    public static function noteApproved(array $row): bool
    {
        return self::scoreApproved($row) && ($row['note']['approved'] ?? false) === true && self::hasNote($row);
    }

    /** none | draft | approved | recheck (근거가 바뀌어 다시 확인해야 함) */
    public static function noteState(array $row): string
    {
        if (!self::hasNote($row)) { return 'none'; }
        if (($row['note']['approved'] ?? false) === true) { return 'approved'; }
        return ($row['note']['recheck'] ?? false) === true ? 'recheck' : 'draft';
    }

    /**
     * Publication choices. Defaults (총점+기준별, 승인된 피드백 포함, 특기사항 제외) keep the D-016 snapshot unchanged,
     * so results published before D-017 are read as published without 특기사항.
     *
     * @return array{scope:string,feedback:bool,notes:bool}
     */
    public static function publishOptions(array $options): array
    {
        return ['scope'=>($options['scope'] ?? 'criteria') === 'total' ? 'total' : 'criteria',
            'feedback'=>($options['feedback'] ?? true) !== false, 'notes'=>($options['notes'] ?? false) === true];
    }

    /** @return array{scope:string,feedback:bool,notes:bool} the choices recorded with a published snapshot */
    public static function storedPublishOptions(?string $published): array
    {
        $value = is_string($published) && $published !== '' ? json_decode($published, true) : null;
        return self::publishOptions(is_array($value) && is_array($value['publish'] ?? null) ? $value['publish'] : []);
    }

    /** @return array{feedback:string,strengths:string,next:string,overall:string,approved:bool,approvedAt:?string} */
    public static function feedbackOf(?string $json): array
    {
        $saved = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $saved = is_array($saved) ? $saved : [];
        $feedback = [];
        foreach (array_keys(self::FEEDBACK_FIELDS) as $key) {
            $feedback[$key] = is_string($saved[$key] ?? null) ? $saved[$key] : '';
        }
        return $feedback + ['approved'=>($saved['approved'] ?? false) === true,
            'approvedAt'=>is_string($saved['approvedAt'] ?? null) ? $saved['approvedAt'] : null];
    }

    public static function hasFeedback(array $feedback): bool
    {
        foreach (array_keys(self::FEEDBACK_FIELDS) as $key) {
            if (trim((string) ($feedback[$key] ?? '')) !== '') { return true; }
        }
        return false;
    }

    private static function scoreSnapshot(array $row): string
    {
        return self::json(['version'=>(int) $row['version'], 'result'=>$row['result']]);
    }

    /** 점수 승인: the teacher confirmed exactly the currently computed score. */
    public static function scoreApproved(array $row): bool
    {
        return empty($row['teacherGradeStale']) && !empty($row['result']) && ($row['confirmed'] ?? null) === self::scoreSnapshot($row);
    }

    public static function feedbackApproved(array $row): bool
    {
        $feedback = $row['feedback'] ?? [];
        return self::scoreApproved($row) && ($feedback['approved'] ?? false) === true && self::hasFeedback($feedback);
    }

    public static function publishedSnapshot(array $row, array $options = []): string
    {
        $options = self::publishOptions($options);
        $value = ['version'=>(int) $row['version'], 'result'=>$row['result']];
        if ($options['feedback'] && self::feedbackApproved($row)) {
            $value['feedback'] = array_intersect_key($row['feedback'], self::FEEDBACK_FIELDS);
        }
        if ($options['notes'] && self::noteApproved($row)) {
            $value['note'] = (string) $row['note']['text'];
        }
        if ($options !== self::publishOptions([])) { $value['publish'] = $options; }
        return self::json($value);
    }

    /** Public copy matches the current approved content under the choices it was published with. */
    public static function publishedCurrent(array $row): bool
    {
        $published = $row['published'] ?? null;
        return self::scoreApproved($row) && $published !== null
            && $published === self::publishedSnapshot($row, self::storedPublishOptions($published));
    }

    /** Token a bulk form carries per student so a stale screen is skipped instead of overwriting newer work. */
    public static function bulkToken(array $row): string
    {
        return (int) $row['version'].':'.(int) $row['revision'].':'
            .(!empty($row['result']) ? self::fingerprint((int) $row['version'], $row['result']) : '-');
    }

    private function write(int $actor, int $classId, int $stateRevision, int $student, array $row, array $data, string $event, array $payload): void
    {
        $this->db->beginTransaction();
        try {
            $this->lockRevision($classId, $stateRevision);
            $updated = $this->db->update('class_assessment_results', $data + ['revision'=>(int) $row['revision'] + 1],
                ['class_id'=>$classId,'user_id'=>$student,'assessment_revision'=>(int) $row['version'],'revision'=>(int) $row['revision']]);
            if ($updated !== 1) { throw new DomainException('다른 창에서 평가가 변경되었습니다. 새로고침하세요.'); }
            $this->logEvent($classId,(int) $row['version'],$student,$actor,$event,'', $payload);
            $this->db->commit();
        } catch (Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    private function utcNow(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Saves the four feedback fields. Changing the text withdraws an earlier feedback approval;
     * approving requires the current score to be approved first.
     *
     * @param array<string,string> $fields
     */
    public function saveFeedback(int $actor, int $classId, int $student, int $version, int $revision, array $fields, bool $approve): void
    {
        $state = $this->teacher($actor, $classId);
        $row = $state['rows'][$student] ?? null;
        if (!$row || $row['version'] !== $version || $row['revision'] !== $revision) {
            throw new DomainException('다른 창에서 평가가 변경되었습니다. 새로고침하세요.');
        }
        $current = $row['feedback'];
        $next = [];
        foreach (self::FEEDBACK_FIELDS as $key=>$label) {
            $value = trim(str_replace("\r\n", "\n", (string) ($fields[$key] ?? '')));
            if (mb_strlen($value, 'UTF-8') > 4000) { throw new DomainException($label.' 항목은 4,000자 이내로 입력하세요.'); }
            $next[$key] = $value;
        }
        $changed = $next !== array_intersect_key($current, self::FEEDBACK_FIELDS);
        if ($approve) {
            if (!self::scoreApproved($row)) { throw new DomainException('점수를 먼저 승인하세요.'); }
            if (!self::hasFeedback($next)) { throw new DomainException('피드백을 입력한 뒤 승인하세요.'); }
        }
        $approved = $approve || (!$changed && $current['approved']);
        $next += ['approved'=>$approved, 'approvedAt'=>$approve ? $this->utcNow() : ($approved ? $current['approvedAt'] : null)];
        $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['feedback'=>self::feedbackColumn($next, $row['note'])],
            $approve ? 'feedback_approve' : 'feedback', ['approved'=>$approved, 'changed'=>$changed]);
    }

    /**
     * D-017 특기사항: the teacher's observation basis and the sentence (500자 이내), approved separately from feedback.
     * Changing the sentence withdraws its approval; changing only the basis of an approved sentence marks it 재확인 필요.
     */
    public function saveNote(int $actor, int $classId, int $student, int $version, int $revision, string $basis, string $text, bool $approve): void
    {
        $state = $this->teacher($actor, $classId);
        $row = $state['rows'][$student] ?? null;
        if (!$row || $row['version'] !== $version || $row['revision'] !== $revision) {
            throw new DomainException('다른 창에서 평가가 변경되었습니다. 새로고침하세요.');
        }
        $basis = trim(str_replace("\r\n", "\n", $basis));
        $text = trim(str_replace("\r\n", "\n", $text));
        if (mb_strlen($basis, 'UTF-8') > self::NOTE_BASIS_LIMIT) { throw new DomainException('교사 관찰·평가 근거는 4,000자 이내로 입력하세요.'); }
        if (mb_strlen($text, 'UTF-8') > self::NOTE_LIMIT) { throw new DomainException('특기사항은 500자 이내로 입력하세요.'); }
        $current = $row['note'];
        if ($approve) {
            if (!self::scoreApproved($row)) { throw new DomainException('점수를 먼저 승인하세요.'); }
            if ($text === '') { throw new DomainException('특기사항을 입력한 뒤 승인하세요.'); }
        }
        $textChanged = $text !== $current['text'];
        $basisChanged = $basis !== $current['basis'];
        $approved = $approve || (!$textChanged && !$basisChanged && $current['approved']);
        $recheck = !$approve && !$textChanged && $basisChanged && ($current['approved'] || $current['recheck']);
        if (!$approve && !$textChanged && !$basisChanged) { $recheck = $current['recheck']; }
        $note = ['basis'=>$basis, 'text'=>$text, 'approved'=>$approved,
            'approvedAt'=>$approve ? $this->utcNow() : ($approved ? $current['approvedAt'] : null), 'recheck'=>$recheck && $text !== ''];
        $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['feedback'=>self::feedbackColumn($row['feedback'], $note)],
            $approve ? 'note_approve' : 'note', ['approved'=>$approved, 'changed'=>$textChanged || $basisChanged]);
    }

    /**
     * D-016 bulk actions. Each student is re-checked against the same teacher scope, version,
     * revision and score fingerprint as the single-student forms; the three actions never touch each other's state.
     *
     * @param list<int> $selected checked students; empty means every student on the screen
     * @param array<int,string> $expected bulk tokens rendered on the screen
     * @return list<array{student:int,name:string,outcome:string,reason:string}>
     */
    public function bulk(int $actor, int $classId, string $operation, array $selected, array $expected, array $options = []): array
    {
        if (!in_array($operation, ['confirm','feedback_approve','note_approve','publish'], true)) { throw new DomainException('일괄 작업을 선택하세요.'); }
        $state = $this->teacher($actor, $classId);
        $targets = $selected ? array_values(array_unique($selected)) : array_map('intval', array_keys($expected));
        if (!$targets) { throw new DomainException('처리할 학생이 없습니다.'); }
        $results = [];
        foreach ($targets as $index=>$student) {
            $row = $state['rows'][$student] ?? null;
            $name = $row['name'] ?? ('#'.$student);
            $outcome = static function (string $kind, string $reason = '') use (&$results, $student, $name): void {
                $results[] = ['student'=>$student,'name'=>$name,'outcome'=>$kind,'reason'=>$reason];
            };
            if ($index >= self::BULK_LIMIT) { $outcome('skipped', '한 번에 '.self::BULK_LIMIT.'명까지 처리합니다. 다시 실행하세요.'); continue; }
            if (!$row) { $outcome('failed', '이 수업 평가의 대상이 아닙니다.'); continue; }
            if (!isset($expected[$student]) || !hash_equals(self::bulkToken($row), (string) $expected[$student])) {
                $outcome('skipped', '화면을 연 뒤 점수나 평가가 바뀌었습니다. 새로고침하세요.'); continue;
            }
            $reason = self::bulkSkipReason($operation, $row, $options);
            if ($reason !== '') { $outcome('skipped', $reason); continue; }
            try {
                if ($operation === 'confirm') {
                    $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['confirmed'=>self::scoreSnapshot($row)], 'confirm', $row['result']);
                } elseif ($operation === 'feedback_approve') {
                    $feedback = ['approved'=>true, 'approvedAt'=>$this->utcNow()] + $row['feedback'];
                    $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['feedback'=>self::feedbackColumn($feedback, $row['note'])],
                        'feedback_approve', ['approved'=>true, 'changed'=>false]);
                } elseif ($operation === 'note_approve') {
                    $note = ['approved'=>true, 'approvedAt'=>$this->utcNow(), 'recheck'=>false] + $row['note'];
                    $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['feedback'=>self::feedbackColumn($row['feedback'], $note)],
                        'note_approve', ['approved'=>true, 'changed'=>false]);
                } else {
                    $this->write($actor, $classId, (int) $state['revision'], $student, $row, ['published'=>self::publishedSnapshot($row, $options)], 'publish',
                        $row['result'] + ['notesIncluded'=>self::publishOptions($options)['notes']]);
                }
                $outcome('done');
            } catch (DomainException $error) {
                $outcome('failed', $error->getMessage());
            }
        }
        return $results;
    }

    /** Why a student cannot take part in a bulk action, or '' when the action applies. */
    public static function bulkSkipReason(string $operation, array $row, array $options = []): string
    {
        if (!empty($row['teacherGradeStale'])) { return '직접 채점 이후 제출·기준 판이 변경되었습니다.'; }
        if (empty($row['result'])) { return (string) ($row['status'] ?? '점수 없음'); }
        return match ($operation) {
            'confirm' => self::scoreApproved($row) ? '이미 승인됨' : '',
            'feedback_approve' => match (true) {
                !self::scoreApproved($row) => '점수 미승인',
                !self::hasFeedback($row['feedback']) => '피드백 없음',
                self::feedbackApproved($row) => '이미 승인됨',
                default => '',
            },
            'note_approve' => match (true) {
                !self::scoreApproved($row) => '점수 미승인',
                !self::hasNote($row) => '특기사항 없음',
                self::noteApproved($row) => '이미 승인됨',
                default => '',
            },
            'publish' => match (true) {
                !self::scoreApproved($row) => '점수 미승인',
                ($row['published'] ?? null) === self::publishedSnapshot($row, $options) => '이미 공개됨',
                default => '',
            },
            default => '알 수 없는 작업',
        };
    }

    /** Reads recorded rubric snapshots. The group gradebook verifies group membership. */
    public function groupRows(array $query, ?int &$consumed = null): array
    {
        if (($query['teacher'] ?? false) === true && ($query['view'] ?? null) === 'gradebook_candidates') {
            return $this->groupCandidates($query, $consumed);
        }
        $actor = (int) $query['actor_id'];
        $teacher = $query['teacher'];
        $groups = array_values(array_filter($query['group_ids'], static fn($id): bool => is_int($id) && $id > 0));
        $consumed = 0;
        if (!$groups || $actor < 1) { return []; }
        $slots = implode(',', array_fill(0, count($groups), '%d'));
        $bounds = [max(1, min(100, (int) $query['limit'])), max(0, (int) $query['offset'])];
        $filter = $teacher ? ' AND (r.confirmed IS NOT NULL OR r.published IS NOT NULL)' : ' AND r.user_id = %d AND r.published IS NOT NULL';
        $records = $this->db->rows('SELECT r.class_id, r.user_id, r.confirmed, r.published, r.feedback, r.teacher_grade, l.group_id'
            . ' FROM class_assessment_results r INNER JOIN class_group_links l ON r.class_id = l.class_id'
            . ' INNER JOIN classes c ON r.class_id = c.id WHERE c.deleted_at IS NULL AND c.enabled = 1'
            . ' AND l.group_id IN ('.$slots.')'.$filter.' ORDER BY r.class_id, l.group_id, r.user_id LIMIT %d OFFSET %d',
            array_merge($groups, $teacher ? [] : [$actor], $bounds));
        $consumed = count($records);
        $titles = [];
        $rows = [];
        foreach ($records as $record) {
            $id = (int) $record['class_id'];
            if (!array_key_exists($id, $titles)) {
                $class = $this->repository->find($id);
                $allowed = $class && ($teacher ? $this->classes->canManage($actor, $class) : $this->classes->isActiveLearner($id, $actor));
                $titles[$id] = $allowed ? $class->name() : null;
            }
            if ($titles[$id] === null) { continue; }
            // The published snapshot may also carry approved feedback; only the score decides which copy is private.
            $private = $teacher && $record['confirmed'] !== null && self::scorePart($record['confirmed']) !== self::scorePart($record['published']);
            $chosen=json_decode($private ? $record['confirmed'] : $record['published'], true, 512, JSON_THROW_ON_ERROR);
            $data = $chosen['result'];
            // D-017: a result published as 총점 only does not expose the per-criterion rubric to the student.
            $totalOnly = !$teacher && self::storedPublishOptions($record['published'])['scope'] === 'total';
            $rubric = [];
            foreach ($totalOnly ? [] : $data['criteria'] as $criterion) {
                $rubric[] = ['label'=>$criterion['name'], 'score'=>$criterion['level']['score'], 'max_score'=>$criterion['maximum']];
            }
            $feedback=$chosen['feedback']??null;$note=$chosen['note']??null;
            if($private){$saved=self::feedbackOf($record['feedback']);$savedNote=self::noteOf($record['feedback']);
                if($saved['approved']&&self::hasFeedback($saved)){$feedback=array_intersect_key($saved,self::FEEDBACK_FIELDS);}
                if($savedNote['approved']&&!$savedNote['recheck']&&$savedNote['text']!==''){$note=$savedNote['text'];}}
            $native=ClassTeacherAssessment::data($record['teacher_grade']??null)['confirmed']??null;
            $at=null;
            if($private&&$native!==null&&$native['result']===$data){$at=$native['confirmedAt'];}
            if($at===null){$stamp=$this->db->row('SELECT created_at FROM class_assessment_history WHERE class_id = %d AND user_id = %d AND assessment_revision = %d AND event = %s ORDER BY id DESC LIMIT 1',[$id,(int)$record['user_id'],(int)$chosen['version'],$private?'confirm':'publish']);$at=$stamp['created_at']??null;}
            $evidence=array_map(static fn($c)=>$c['evidence']??[],$data['criteria']);
            $rows[] = ['ref'=>'class-assessment:'.$id, 'group_id'=>(int) $record['group_id'], 'student_id'=>(int) $record['user_id'],
                'state'=>$private ? 'confirmed' : 'published', 'title'=>$titles[$id].' 문제 풀이 평가', 'kind'=>'수업 문제 풀이',
                'score'=>$data['total'], 'max_score'=>$data['maximum'], 'rubric'=>$rubric, 'metrics'=>[],
                'url'=>($teacher ? '/oj-console' : '').'/classes/'.$id.'/progress',
                'assessment_version'=>(string)$chosen['version'],'submission_version'=>hash('sha256',self::json($evidence)),
                'source_hash'=>hash('sha256',self::json([$chosen,$feedback,$note])),'occurred_at'=>$at,
                'approved_feedback'=>$feedback,'approved_note'=>$note];
        }
        return $rows;
    }

    /** Actual deployed class evaluations, independent of confirmed learner marks. */
    private function groupCandidates(array $query, ?int &$consumed): array
    {
        $actor = (int) ($query['actor_id'] ?? 0);
        $groups = array_values(array_unique(array_filter($query['group_ids'] ?? [], static fn($id): bool => is_int($id) && $id > 0)));
        $consumed = 0;
        if ($actor < 1 || !$groups) { return []; }
        $slots = implode(',', array_fill(0, count($groups), '%d'));
        $records = $this->db->rows('SELECT c.id, c.assessment_config, l.group_id FROM classes c'
            .' INNER JOIN class_group_links l ON l.class_id = c.id'
            .' WHERE c.deleted_at IS NULL AND c.enabled = 1 AND l.group_id IN ('.$slots.')'
            .' AND (EXISTS (SELECT 1 FROM class_assessment_results r WHERE r.class_id = c.id)'
            .' OR EXISTS (SELECT 1 FROM class_assessment_history h WHERE h.class_id = c.id AND h.event = %s'
            .' AND JSON_EXTRACT(h.payload, \'$.active\') = 1))'
            .' ORDER BY c.id, l.group_id LIMIT %d OFFSET %d',
            [...$groups, 'version', max(1, min(100, (int) ($query['limit'] ?? 100))), max(0, (int) ($query['offset'] ?? 0))]);
        $consumed = count($records);
        $rows = [];
        foreach ($records as $record) {
            $class = $this->repository->find((int) $record['id']);
            if (!$class || !$this->classes->canManage($actor, $class)) { continue; }
            $rows[] = ['ref'=>'class-assessment:'.$class->id(), 'group_id'=>(int) $record['group_id'],
                'title'=>$class->name().' 문제 풀이 평가', 'kind'=>'수업 문제 풀이',
                'url'=>'/oj-console/classes/'.$class->id().'/progress', 'gradebook_default'=>true];
        }
        return $rows;
    }

    private static function scorePart(?string $snapshot): ?array
    {
        if ($snapshot === null) { return null; }
        $value = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        return [$value['version'] ?? null, $value['result'] ?? null];
    }

    public function student(int $student, int $classId): array
    {
        if (!$this->classes->isActiveLearner($classId, $student)) { return []; }
        $row = $this->db->row('SELECT assessment_revision, published FROM class_assessment_results WHERE class_id = %d AND user_id = %d',
            [$classId,$student]);
        if (!$row) { return []; }
        $state = $this->state($classId);
        $version = (int)$row['assessment_revision'];
        $workflow=[];
        if($this->publicationReader!==null){
            try{$public=($this->publicationReader)($student,['source'=>'core-classes','evaluation'=>(string)$classId,'assignment'=>(string)$version,'student'=>$student]);
                if(($public['publicationManaged']??false)===true){$workflow=['workflowManaged'=>true,'workflowPublication'=>$public['publication']??null];}
            }catch(\Throwable){$workflow=['workflowManaged'=>true,'workflowPublication'=>null];}
        }
        $assigned = $this->version($classId,$version) ?? (!empty($state['active']) && $state['revision'] === $version ? $state : []);
        $published = isset($row['published']) ? json_decode($row['published'], true, 512, JSON_THROW_ON_ERROR) : null;
        $result = $published['result'] ?? null;
        $scope = self::storedPublishOptions($row['published'] ?? null)['scope'];
        if (is_array($result) && $scope === 'total') { $result['criteria'] = []; }
        return $workflow+['version'=>$version,'definition'=>$assigned['definition'] ?? null, 'start'=>$assigned['start']??'', 'end'=>$assigned['end']??'',
            'published'=>$result, 'scope'=>$scope,
            // Only feedback the teacher approved before publishing is part of the published snapshot.
            'feedback'=>is_array($published['feedback'] ?? null) ? array_intersect_key($published['feedback'], self::FEEDBACK_FIELDS) : null,
            // D-017: 특기사항 only when it was approved and the teacher chose "특기사항도 공개" when publishing.
            'note'=>is_string($published['note'] ?? null) && trim($published['note']) !== '' ? $published['note'] : null];
    }
}
