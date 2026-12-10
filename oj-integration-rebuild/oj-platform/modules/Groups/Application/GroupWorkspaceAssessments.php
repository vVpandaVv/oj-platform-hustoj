<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupGradebookReader;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use Throwable;

final class GroupWorkspaceAssessments implements GroupAssessmentReader, GroupGradebookReader
{
    private const LABELS = ['not_started'=>'시작 전', 'not_submitted'=>'미제출', 'submitted'=>'제출',
        'draft'=>'평가 초안', 'confirmed'=>'확정 · 비공개', 'published'=>'공개', 'unavailable'=>'조회 불가'];

    public function __construct(
        private readonly WorkspaceCatalog $workspace,
        private readonly GroupContextAccess $groups,
        private readonly FeatureFlags $features,
        private readonly WordPressUserGateway $users,
        private readonly Clock $clock,
        private readonly CurrentAccountProvider $accounts,
        private readonly ?\Closure $classResults = null,
        private readonly array $nativeSources = []
    ) {}

    public function page(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage = 0, int $rosterSize = self::MATRIX_STUDENTS): array
    {
        return $this->safeRead($actor, $teacher, $groupId, $page, $size, $rosterPage, false, false, $rosterSize);
    }

    public function gradebookCandidates(int $actor, int $group): array
    {
        return $this->safeRead($actor, true, $group, 0, self::ALL_MATRIX_ACTIVITIES, 0, false, false,
            self::MATRIX_STUDENTS, 'gradebook_candidates');
    }

    public function gradebookSelected(int $actor, int $group, array $providers): array
    {
        return $this->safeRead($actor, true, $group, 0, self::ALL_MATRIX_ACTIVITIES, 0, false, false,
            self::MATRIX_STUDENTS, 'gradebook_selected', $providers);
    }

    public function studentToday(int $actor): array
    {
        return $this->safeRead($actor, false, null, 0, 8, 0, true);
    }

    public function submissions(int $actor, int $groupId, int $page, int $size): array
    {
        return $this->safeRead($actor, true, $groupId, $page, $size, 0, false, true);
    }

    public function teacherToday(int $actor): array
    {
        return $this->safeRead($actor, true, null, 0, 8, 0, true);
    }

    private function safeRead(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage, bool $today, bool $statusOnly = false, int $rosterSize = self::MATRIX_STUDENTS, string $view = '', array $providerIds = []): array
    {
        try {
            return $this->read($actor, $teacher, $groupId, $page, $size, $rosterPage, $today, $statusOnly, $rosterSize, $view, $providerIds);
        } catch (Throwable) {
            // Never replace an unavailable membership or directory read with a wider scope.
            return ['enabled'=>$actor > 0, 'rows'=>[], 'warnings'=>['그룹 평가 조회'], 'more'=>false];
        }
    }

    private function read(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage, bool $today, bool $statusOnly, int $rosterSize, string $view = '', array $providerIds = []): array
    {
        $result = ['enabled'=>false, 'rows'=>[], 'warnings'=>[], 'more'=>false];
        if ($actor < 1 || !$this->features->isEnabled('groups')) { return $result; }
        $account = $this->accounts->current();
        if ($account->identity()?->userId() !== $actor || $account->profile()?->userId() !== $actor
            || !$account->isActive() || $account->mustChangePassword()) { return $result; }
        $providers = $this->workspace->providers($teacher, true);
        unset($providers['core-classes']);
        if ($this->classResults && $this->features->isEnabled('classes')) { $providers['core-classes'] = '수업 문제 풀이'; }
        if ($teacher) {
            foreach ($this->nativeSources as $id=>$source) {
                if (!isset($source['feature']) || $this->features->isEnabled($source['feature'])) { $providers[$id] = $source['label']; }
            }
        }
        if ($view === 'gradebook_selected') { $providers = array_intersect_key($providers, array_fill_keys($providerIds, true)); }
        if (!$providers) { return $result; }
        $candidates = $groupId === null
            ? ($teacher ? $this->groups->managedBy($actor) : $this->groups->learningBy($actor))
            : [$this->groups->findById($groupId)];
        $scope = [];
        foreach ($candidates as $g) {
            if ($g && $g->isEnabled() && !$g->isDeleted() && ($teacher
                ? $this->groups->canManage($actor, $g) : $this->groups->isActiveMember($g->id(), $actor))) {
                $scope[$g->id()] = $g->name();
            }
        }
        if (!$scope) { return $result; }
        $result['enabled'] = true;
        $allColumns = $teacher && $groupId !== null && !$today && !$statusOnly && $size === self::ALL_MATRIX_ACTIVITIES;
        $size = max(1, min(99, $size));
        $offset = min(max(0, $page), intdiv(PHP_INT_MAX, $size)) * $size;
        $matrix = $teacher && $groupId !== null && !$today && !$statusOnly;
        $candidateMode = $matrix && $view === 'gradebook_candidates';
        if ($candidateMode) { $result['gradebookCandidates'] = []; $result['gradebookProviders'] = []; }
        if ($matrix) {
            $rosterSize = in_array($rosterSize, self::MATRIX_STUDENT_SIZES, true) ? $rosterSize : self::MATRIX_STUDENTS;
            $result['matrixRoster'] = ['page'=>0, 'size'=>$rosterSize, 'total'=>0, 'students'=>[]];
            $result['matrixGroup'] = $groupId;
            $result['matrixActor'] = $actor;
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $rosters = $seen = [];
        foreach ($providers as $id => $label) {
            try {
                $items = [];
                $query = ['scope'=>'assessments', 'actor_id'=>$actor, 'teacher'=>$teacher,
                    'class_id'=>0, 'group_ids'=>array_keys($scope), 'ref'=>'', 'offset'=>$offset, 'limit'=>$size+1];
                if ($today) { $query['view'] = $teacher ? 'teacher_today' : 'today'; }
                if ($statusOnly) { $query['view'] = 'submissions'; }
                if ($matrix && $view !== '') { $query['view'] = $view; }
                $providerMore = false;
                $activities = [];
                foreach ($this->sourceRows($id, $query, $matrix, $providerMore) as $r) {
                    $gid = $r['group_id'] ?? 0;
                    if ($candidateMode) {
                        $ref = $r['ref'] ?? '';
                        if (!is_int($gid) || !isset($scope[$gid]) || !is_string($ref)
                            || !preg_match('/^[A-Za-z0-9._:-]{1,160}$/D', $ref)
                            || !is_string($r['title'] ?? null) || trim($r['title']) === ''
                            || !self::sourceUrl($id, true, $r['url'] ?? null)) { continue; }
                        $default = $r['gradebook_default'] ?? true;
                        if (!is_bool($default)) { throw new \UnexpectedValueException('Invalid gradebook candidate policy.'); }
                        $key = $id.'|'.$ref;
                        $due = $r['due_at'] ?? '';
                        $deadline = self::deadline($due, $now);
                        if (isset($activities[$key])) {
                            if ($activities[$key]['deadline'] !== $deadline) { $activities[$key]['deadline'] = '학생별 마감'; }
                            // Conflicting classification must not opt an activity into automatic display.
                            $activities[$key]['defaultIncluded'] = $activities[$key]['defaultIncluded'] && $default;
                            continue;
                        }
                        $activities[$key] = ['key'=>hash('sha256', $key), 'provider_id'=>$id, 'ref'=>$ref,
                            'provider'=>$label, 'title'=>$r['title'], 'group_id'=>$gid, 'url'=>$r['url'],
                            'deadline'=>$deadline, 'defaultIncluded'=>$default, 'note'=>(string) ($r['gradebook_note'] ?? '')];
                        continue;
                    }
                    $sid = $r['student_id'] ?? 0;
                    if (!is_int($gid) || !isset($scope[$gid]) || !is_int($sid) || $sid < 1) { continue; }
                    if (!$teacher && $sid !== $actor) { continue; }
                    $state = $r['state'] ?? '';
                    $ref = $r['ref'] ?? '';
                    if (!isset(self::LABELS[$state]) || !is_string($ref) || !preg_match('/^[A-Za-z0-9._:-]{1,160}$/D', $ref)
                        || !self::sourceUrl($id, $teacher, $r['url'] ?? null)) { continue; }
                    if ($teacher) {
                        // Reuse this read only within the current page, including across providers.
                        if (!isset($rosters[$gid])) {
                            try {
                                $rosters[$gid] = array_fill_keys($this->groups->activeLearnerUserIds($gid), true);
                            } catch (Throwable) {
                                $rosters[$gid] = [];
                                $result['warnings'][] = '구성원 명단 · '.$scope[$gid];
                            }
                        }
                        if (!isset($rosters[$gid][$sid])) { continue; }
                    }
                    if ($matrix && !$allColumns) {
                        // Page by deployments, not students. Sources may interleave the same deployment across batches.
                        $slot = $activities[$ref] ??= count($activities);
                        if ($slot < $offset) { continue; }
                        if ($slot - $offset >= $size) {
                            $providerMore = true;
                            if (count($items) === $size * count($rosters[$gid])) { break; }
                            continue;
                        }
                    }
                    $key = implode('|', [$id, $gid, $sid, $ref]);
                    if (isset($seen[$key])) { continue; }
                    $seen[$key] = true;
                    if (!$teacher && in_array($state, ['draft','confirmed'], true)) { $state = 'submitted'; }
                    $visible = $state === 'published' || ($teacher && in_array($state, ['draft','confirmed'], true));
                    $due = $r['due_at'] ?? '';
                    $closed = $due !== '' && $due <= $now;
                    $pending = in_array($state, ['not_started','not_submitted'], true);
                    if ($today && ($teacher ? $state === 'published' : (!$pending && $state !== 'unavailable'))) { continue; }
                    $review = $teacher && in_array($state, ['submitted','draft'], true);
                    $task = match (true) {
                        $state === 'unavailable' => '조회 불가',
                        $review => '평가 검토',
                        $teacher && $state === 'confirmed' => '공개 검토',
                        $pending && $closed => '마감 · 미완료',
                        $pending => '제출 예정',
                        default => self::LABELS[$state],
                    };
                    $row = ['provider'=>$label, 'provider_id'=>$id, 'ref'=>$ref, 'group'=>$scope[$gid], 'group_id'=>$gid,
                        'student_id'=>$sid, 'title'=>$r['title'], 'url'=>$r['url'],
                        'state'=>$state, 'label'=>self::LABELS[$state], 'task'=>$task, 'due'=>$due,
                        'deadline'=>self::deadline($due, $now),
                        'priority'=>($review || ($teacher && $state === 'confirmed')) ? 0 : ($pending && !$closed && $due !== '' ? 1 : ($pending ? 2 : 3))];
                    if ($statusOnly) {
                        // Grading states can also represent an absence grade. Do not infer a submission.
                        $row = ['student_id'=>$sid, 'title'=>$row['title'], 'provider'=>$label,
                            'deadline'=>$row['deadline'], 'label'=>match ($state) {
                                'draft','confirmed','published' => '평가 기록 있음',
                                default => self::LABELS[$state],
                            }, 'due'=>$due, 'group'=>$scope[$gid], 'priority'=>0, 'ref'=>$ref];
                    } elseif (!$today) {
                        $row += ['kind'=>$r['kind'] ?? '',
                            'score'=>$visible ? self::value($r['score'] ?? null) : '',
                            'max'=>$visible ? self::value($r['max_score'] ?? null) : '',
                            'rubric'=>$visible ? self::details($r['rubric'] ?? [], true) : '',
                            'metrics'=>self::progress($r['progress_steps'] ?? []) . ($visible ? self::details($r['metrics'] ?? [], false) : '')];
                    }
                    $items[] = $row;
                }
                if ($candidateMode) {
                    array_push($result['gradebookCandidates'], ...array_values($activities));
                    $result['gradebookProviders'][] = ['id'=>$id, 'label'=>$label,
                        'status'=>$activities ? 'ready' : 'empty', 'count'=>count($activities)];
                }
                array_push($result['rows'], ...$items);
                $result['more'] = $result['more'] || $providerMore;
            } catch (Throwable) {
                $result['warnings'][] = (string) $label;
                if ($candidateMode) { $result['gradebookProviders'][] = ['id'=>$id, 'label'=>$label, 'status'=>'unavailable', 'count'=>0]; }
            }
        }
        usort($result['rows'], static fn(array $a, array $b): int =>
            [$a['priority'], $a['due'] ?: '~', $a['group'], $a['title'], $a['student_id'], $a['provider'], $a['ref']]
            <=> [$b['priority'], $b['due'] ?: '~', $b['group'], $b['title'], $b['student_id'], $b['provider'], $b['ref']]);
        if ($today && !$teacher) { $result['rows'] = array_slice($result['rows'], 0, 6); }
        if ($teacher && !$today && !$candidateMode && ($result['rows'] || $matrix)) {
            $visibleIds = [];
            if ($groupId !== null && !$statusOnly) {
                $rosters[$groupId] ??= array_fill_keys($this->groups->activeLearnerUserIds($groupId), true);
                $roster = array_keys($rosters[$groupId]);
                sort($roster, SORT_NUMERIC);
                $total = count($roster);
                $rosterPage = min(max(0, $rosterPage), max(0, intdiv($total - 1, $rosterSize)));
                $visibleIds = array_slice($roster, $rosterPage * $rosterSize, $rosterSize);
                $result['matrixRoster']['page'] = $rosterPage;
                $result['matrixRoster']['total'] = $total;
            }
            $ids = array_values(array_unique(array_merge(array_column($result['rows'], 'student_id'), $visibleIds)));
            $names = [];
            foreach ($this->users->findMany($ids) as $user) { $names[$user->userId()] = $user->displayName(); }
            foreach ($result['rows'] as &$row) { $row['student'] = $names[$row['student_id']] ?? ('#'.$row['student_id']); }
            unset($row);
            foreach ($visibleIds as $sid) { $result['matrixRoster']['students'][$sid] = $names[$sid] ?? ('#'.$sid); }
        }
        return $result;
    }

    private function sourceRows(string $id, array $query, bool $matrix, bool &$more): iterable
    {
        if (!$matrix) {
            $consumed = null;
            $batch = $id === 'core-classes' || isset($this->nativeSources[$id])
                ? $this->sourcePage($id, $query, $consumed) : $this->workspace->query($id, $query);
            $more = ($consumed ?? count($batch)) === $query['limit'];
            yield from array_slice($batch, 0, $query['limit'] - 1);
            return;
        }
        $query['limit'] = 100;
        $query['offset'] = 0;
        $previous = null;
        do {
            $consumed = null;
            $batch = $this->sourcePage($id, $query, $consumed);
            if ($consumed === null || $consumed < count($batch) || $consumed > $query['limit']) {
                throw new \UnexpectedValueException('Invalid group gradebook cursor.');
            }
            if ($consumed === $query['limit'] && $batch !== []) {
                $keys = array_map(static fn(array $r): array => [$r['ref'], $r['_cursor_key'] ?? $r['student_id'] ?? 0], $batch);
                if ($keys === $previous) { throw new \UnexpectedValueException('Non-advancing group gradebook cursor.'); }
                $previous = $keys;
            } else { $previous = null; }
            yield from $batch;
            $query['offset'] += $consumed;
        } while ($consumed === $query['limit']);
    }

    private function sourcePage(string $id, array $query, ?int &$consumed): array
    {
        if ($id === 'core-classes') { return ($this->classResults)($query, $consumed); }
        if (isset($this->nativeSources[$id])) { return ($this->nativeSources[$id]['query'])($query, $consumed); }
        return $this->workspace->query($id, $query, $consumed);
    }

    private static function deadline(string $due, string $now): string
    {
        return $due === '' ? '마감 없음' : ($due <= $now ? '마감됨 · ' :
            (substr($due, 0, 10) === substr($now, 0, 10) ? '오늘 마감 · ' : '마감 · ')).$due;
    }

    // The prefix is the accepted manifest ID, not the label or the activity ref.
    // The catalog checks the actual registered route template and its current capability.
    private static function sourceUrl(string $id, bool $teacher, mixed $url): bool
    {
        if (!is_string($url) || str_contains($url, '\\') || preg_match('/[[:cntrl:]]/', rawurldecode($url))) { return false; }
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($url, '/') || str_starts_with($url, '//')
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)|%2f|%5c|%25~i', rawurldecode($path))
            || preg_match('~%2f|%5c|%25~i', $path)) { return false; }
        if ($id === 'core-classes') {
            return preg_match($teacher ? '~^/oj-console/classes/[1-9][0-9]*/progress$~D' : '~^/classes/[1-9][0-9]*/progress$~D', $url) === 1;
        }
        if ($teacher && $id === 'core-manual') {
            return preg_match('~^/oj-console/assessments/manual/[1-9][0-9]*$~D', $path) === 1;
        }
        if ($teacher && $id === 'core-contests') {
            return preg_match('~^/oj-console/contests/[1-9][0-9]*/ranking$~D', $path) === 1;
        }
        foreach ($teacher ? ['/oj-addons/', '/oj-console/addons/'] : ['/oj-addons/'] as $base) {
            if ($path === $base.$id || str_starts_with($path, $base.$id.'/')) { return true; }
        }
        return false;
    }

    private static function progress(array $steps): string
    {
        $n = $steps['completed'] ?? null;
        $total = $steps['total'] ?? null;
        return is_int($n) && is_int($total) && $total > 0 && $n >= 0 && $n <= $total ? "단계 완료: {$n}/{$total} " : '';
    }

    private static function value(mixed $v): string
    {
        return is_numeric($v) && is_finite((float)$v) ? (string)$v : '';
    }

    private static function details(array $items, bool $rubric): string
    {
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['label'] ?? null)) { continue; }
            $score = self::value($item['score'] ?? null);
            $max = self::value($item['max_score'] ?? null);
            $value = $rubric ? (($score !== '' ? $score : '미기록').($max !== '' ? '/'.$max : ''))
                : (is_scalar($item['value'] ?? null) ? (string)$item['value'].($item['unit'] ?? '') : '미기록');
            $lines[] = $item['label'].': '.$value;
        }
        return implode('; ', $lines);
    }
}
