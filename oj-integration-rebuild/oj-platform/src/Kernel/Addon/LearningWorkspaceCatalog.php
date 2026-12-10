<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use UnexpectedValueException;

final class LearningWorkspaceCatalog implements WorkspaceCatalog
{
    private ?\Closure $research = null;

    /** Only the native research runtime supplies this source and its routes. */
    public function attachResearch(\Closure $query): void
    {
        if ($this->research) { throw new \LogicException('Research material source already attached.'); }
        $this->research = $query;
    }

    public function __construct(
        private readonly AcceptedAddonCatalog $catalog,
        private readonly CurrentAccountProvider $accounts,
        private readonly Authorization $permissions,
        private readonly FeatureFlags $features
    ) {}

    public function providers(bool $teacher, bool $assessmentsOnly = false): array
    {
        $out = [];
        foreach ($this->entries($teacher) as $id => $manifest) {
            if ($id === 'oj-research') { continue; }
            if ($assessmentsOnly && !$manifest->learningWorkspace()['assessments']) { continue; }
            $out[$id] = $manifest->learningWorkspace()['label'];
        }
        if (!$assessmentsOnly && $this->research && $this->features->isEnabled('research')) {
            $actor=$this->accounts->current()->identity()?->userId() ?? 0;
            if ($actor>0 && (!$teacher || $this->permissions->can($actor,'oj_access_console'))) { $out['oj-research']='수업 연구'; }
        }
        return $out;
    }

    public function query(string $provider, array $q, ?int &$sourceCount = null): array
    {
        $sourceCount = 0;
        $teacher = ($q['teacher'] ?? false) === true;
        $scope = $q['scope'] ?? '';
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        $entry = $this->available($actor, $teacher) ? $this->catalog->find($provider) : null;
        $manifest = $entry?->isAccepted() ? $entry->manifest() : null;
        $native = $provider === 'oj-research';
        if ($native && (!$this->research || !$this->features->isEnabled('research') || $actor<1 || $scope==='assessments'
            || ($teacher && !$this->permissions->can($actor,'oj_access_console')))) { return []; }
        if ((!$native && (!$manifest || !$this->accessible($manifest, $actor, $teacher))) || !in_array($scope, ['choices', 'resolve', 'assessments'], true)
            || (isset($q['actor_id']) && (int)$q['actor_id'] !== $actor) || ($scope === 'choices' && !$teacher)) {
            return [];
        }
        $groups = [];
        foreach (($q['group_ids'] ?? []) as $id) {
            if (is_int($id) && $id > 0) { $groups[$id] = $id; }
        }
        if ($scope === 'assessments' && (!$groups || !$manifest->learningWorkspace()['assessments'])) { return []; }
        $ref = (string)($q['ref'] ?? '');
        if ($scope === 'resolve' && !self::validRef($ref)) { return []; }
        $query = ['scope' => $scope, 'actor_id' => $actor, 'teacher' => $teacher,
            'class_id' => max(0, (int)($q['class_id'] ?? 0)), 'group_ids' => array_values($groups),
            'ref' => $ref, 'offset' => max(0, (int)($q['offset'] ?? 0)),
            'limit' => $scope === 'resolve' ? 1 : max(1, min(100, (int)($q['limit'] ?? 50)))];
        $browse = $teacher && $scope === 'choices' && $provider === 'readcontents-library' && array_key_exists('browse_parent', $q);
        if ($browse) {
            $parent = $q['browse_parent'];
            if (!is_string($parent) || ($parent !== '' && !preg_match('/^rc:(topic|chapter):[1-9][0-9]{0,17}$/D', $parent))) { return []; }
            $query['browse_parent'] = $parent;
        }
        $today = !$teacher && $scope === 'assessments' && ($q['view'] ?? null) === 'today';
        $submissions = $teacher && $scope === 'assessments' && ($q['view'] ?? null) === 'submissions';
        $teacherToday = $teacher && $scope === 'assessments' && ($q['view'] ?? null) === 'teacher_today';
        $gradebookCandidates = $teacher && $scope === 'assessments' && ($q['view'] ?? null) === 'gradebook_candidates';
        $gradebookSelected = $teacher && $scope === 'assessments' && ($q['view'] ?? null) === 'gradebook_selected';
        if ($today) { $query['view'] = 'today'; }
        if ($teacherToday) { $query['view'] = 'teacher_today'; }
        if ($teacher && $scope === 'resolve' && ($q['view'] ?? null) === 'link_candidate') { $query['view'] = 'link_candidate'; }
        if ($submissions) { $query['view'] = 'submissions'; }
        if ($gradebookCandidates || $gradebookSelected) { $query['view'] = $q['view']; }
        $rows = $native ? ($this->research)($query) : ($manifest->learningWorkspace()['query'])($query);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > $query['limit']) {
            throw new UnexpectedValueException('Learning workspace provider returned an invalid page.');
        }
        $sourceCount = count($rows);
        $out = [];
        foreach ($rows as $item) {
            if ($browse && $item === null) { continue; }
            if (($gradebookCandidates || $gradebookSelected) && $item === null) { continue; }
            if (!is_array($item) || !self::validRef($item['ref'] ?? null) || !is_string($item['title'] ?? null)
                || trim($item['title']) === '' || !is_string($item['url'] ?? null)) {
                throw new UnexpectedValueException('Invalid learning workspace item.');
            }
            $group = array_key_exists('group_id', $item) ? $item['group_id'] : 0;
            if (is_string($group) && ctype_digit($group)) { $group = filter_var($group, FILTER_VALIDATE_INT); }
            if (!is_int($group) || $group < 0) { continue; }
            if (($group !== 0 && !isset($groups[$group])) || ($scope === 'resolve' && $ref !== $item['ref'])) { continue; }
            if ($native) {
                $valid = $teacher ? preg_match('~^/oj-console/research(?:/[1-9][0-9]*|\\?shared_design=[1-9][0-9]*)$~D',$item['url']) : $item['url']==='/research';
                if (!$valid) { continue; }
            } elseif (!$this->allowsLink($manifest, $actor, $teacher, $item['url'])) { continue; }
            $result = ['ref' => $item['ref'], 'title' => $item['title'], 'url' => $item['url'], 'group_id' => $group];
            if ($browse && ($item['browse_ref'] ?? null) === $item['ref']
                && preg_match('/^rc:(topic|chapter):[1-9][0-9]{0,17}$/D', $item['ref'])) {
                $result['browse_ref'] = $item['ref'];
            }
            if (!$today && !$submissions && !$teacherToday) {
                $result['kind'] = (string)($item['kind'] ?? '');
                $result['context'] = (string)($item['context'] ?? '');
            }
            if (isset($item['due_at']) && $item['due_at'] !== '') {
                if (!is_string($item['due_at']) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $item['due_at'])) {
                    throw new UnexpectedValueException('Invalid learning workspace deadline.');
                }
                $result['due_at'] = $item['due_at'];
            }
            if ($scope === 'assessments') {
                if ($gradebookCandidates) {
                    if ($group < 1) { continue; }
                    $default = $item['gradebook_default'] ?? true;
                    if (!is_bool($default)) { throw new UnexpectedValueException('Invalid gradebook inclusion policy.'); }
                    $result['gradebook_default'] = $default;
                    unset($result['context']);
                    if (isset($item['gradebook_note'])) {
                        if (!is_string($item['gradebook_note']) || strlen($item['gradebook_note']) > 1200
                            || preg_match('/[[:cntrl:]]/', $item['gradebook_note'])) {
                            throw new UnexpectedValueException('Invalid gradebook candidate note.');
                        }
                        $result['gradebook_note'] = $item['gradebook_note'];
                    }
                    // Legacy providers may still return one row per learner. Keep only an opaque
                    // cursor identity internally so those pages advance without exposing learners.
                    $result['_cursor_key'] = hash('sha256', json_encode([$item['ref'], $group, $item['student_id'] ?? 0], JSON_THROW_ON_ERROR));
                    $out[] = $result;
                    continue;
                }
                $student = (int)($item['student_id'] ?? 0);
                if ($group < 1 || $student < 1 || (!$teacher && $student !== $actor)) { continue; }
                $state = $item['state'] ?? '';
                if (!in_array($state, ['not_started', 'not_submitted', 'submitted', 'draft', 'confirmed', 'published', 'unavailable'], true)) {
                    throw new UnexpectedValueException('Invalid learning workspace assessment state.');
                }
                $result['student_id'] = $student;
                $result['state'] = !$teacher && in_array($state, ['draft','confirmed'], true) ? 'submitted' : $state;
                if ($today || $submissions || $teacherToday) {
                    // Keep even completed rows in the source page; they still occupy a preview slot.
                    $out[] = $result;
                    continue;
                }
                if (!$teacher && $state !== 'published') { $result['context'] = ''; }
                $steps = $item['progress_steps'] ?? null;
                if (is_array($steps) && is_int($steps['completed'] ?? null) && is_int($steps['total'] ?? null)
                    && $steps['total'] > 0 && $steps['completed'] >= 0 && $steps['completed'] <= $steps['total']) {
                    $result['progress_steps'] = ['completed'=>$steps['completed'], 'total'=>$steps['total']];
                }
                if ($state === 'published' || ($teacher && in_array($state, ['confirmed','draft'], true))) {
                    foreach (['assessment_version','submission_version'] as $field) {
                        if (!array_key_exists($field,$item)) { continue; }
                        $version=$item[$field];
                        if ((!is_string($version)&&!is_int($version)) || strlen((string)$version)>192 || preg_match('/[[:cntrl:]]/',(string)$version)) {
                            throw new UnexpectedValueException('Invalid assessment source version.');
                        }
                        $result[$field]=$version;
                    }
                    if (isset($item['source_hash'])) {
                        if (!is_string($item['source_hash']) || preg_match('/^[a-f0-9]{64}$/D',$item['source_hash'])!==1) { throw new UnexpectedValueException('Invalid assessment source hash.'); }
                        $result['source_hash']=$item['source_hash'];
                    }
                    if (isset($item['occurred_at']) && $item['occurred_at']!=='') {
                        if (!is_string($item['occurred_at']) || preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)?$/D',$item['occurred_at'])!==1) { throw new UnexpectedValueException('Invalid assessment source date.'); }
                        $result['occurred_at']=$item['occurred_at'];
                    }
                    foreach (['approved_feedback','approved_note'] as $field) {
                        if (!isset($item[$field])) { continue; }
                        $text=$item[$field];
                        if (is_array($text) && $field==='approved_feedback') {
                            if (array_diff(array_keys($text),['feedback','strengths','next','overall','body'])) { throw new UnexpectedValueException('Invalid approved assessment fields.'); }
                            foreach ($text as $value) { if (!is_string($value) || strlen($value)>48000) { throw new UnexpectedValueException('Invalid approved assessment text.'); } }
                        } elseif (!is_string($text) || strlen($text)>48000) { throw new UnexpectedValueException('Invalid approved assessment text.'); }
                        $result[$field]=$text;
                    }
                    foreach (['score','max_score'] as $key) {
                        if (isset($item[$key]) && is_numeric($item[$key]) && is_finite((float)$item[$key])) { $result[$key] = $item[$key] + 0; }
                    }
                    $result['rubric'] = [];
                    foreach (array_slice($item['rubric'] ?? [], 0, 100) as $rubric) {
                        if (!is_array($rubric) || !is_string($rubric['label'] ?? null)) { continue; }
                        $result['rubric'][] = ['label' => $rubric['label'], 'score' => is_numeric($rubric['score'] ?? null) ? $rubric['score'] + 0 : null,
                            'max_score' => is_numeric($rubric['max_score'] ?? null) ? $rubric['max_score'] + 0 : null];
                    }
                    $result['metrics'] = [];
                    foreach (array_slice($item['metrics'] ?? [], 0, 20) as $metric) {
                        if (!is_array($metric) || !is_string($metric['label'] ?? null) || !is_scalar($metric['value'] ?? null)) { continue; }
                        $result['metrics'][] = ['label' => $metric['label'], 'value' => $metric['value'], 'unit' => (string)($metric['unit'] ?? '')];
                    }
                }
            }
            $out[] = $result;
        }
        return $out;
    }

    private static function validRef(mixed $ref): bool
    {
        return is_string($ref) && preg_match('/^[a-zA-Z0-9._:-]{1,160}$/D', $ref) === 1;
    }

    /** @return array<string,AddonManifest> */
    private function entries(bool $teacher): array
    {
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        if (!$this->available($actor, $teacher)) { return []; }
        $out = [];
        foreach ($this->catalog->accepted() as $id => $entry) {
            $m = $entry->manifest();
            if ($m && $this->accessible($m, $actor, $teacher)) { $out[$id] = $m; }
        }
        return $out;
    }

    private function available(int $actor, bool $teacher): bool
    {
        return $actor > 0 && $this->catalog->isFrozen() && $this->catalog->accepted() !== [] && $this->features->isEnabled(AddonCapabilityKeys::FEATURE_KEY)
            && (!$teacher || $this->permissions->can($actor, 'oj_access_console'));
    }

    private function accessible(AddonManifest $manifest, int $actor, bool $teacher): bool
    {
        if (!$manifest->learningWorkspace()) { return false; }
        foreach ($teacher ? array_merge($manifest->publicPages(), $manifest->consolePages()) : $manifest->publicPages() as $page) {
            if ($this->permissions->can($actor, AddonCapabilityKeys::capabilityKey($page->capability()))) { return true; }
        }
        return false;
    }

    private function allowsLink(AddonManifest $m, int $actor, bool $teacher, string $url): bool
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//') || strlen($url)>4096 || str_contains($url, '\\')
            || preg_match('/[[:cntrl:]]/', rawurldecode($url))) { return false; }
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || preg_match('~(?:^|/)[.]{1,2}(?:/|$)|%2f|%5c|%25~i', $path)
            || preg_match('~(?:^|/)[.]{1,2}(?:/|$)~', rawurldecode($path))) { return false; }
        foreach ($teacher ? array_merge($m->publicPages(), $m->consolePages()) : $m->publicPages() as $page) {
            $tokens = explode('/', trim($page->path(), '/'));
            $pattern = implode('/', array_map(static fn(string $t): string => preg_match('/^\{[a-z][a-z0-9_]*\}$/iD', $t) ? '[^/]+' : preg_quote($t, '~'), $tokens));
            if (preg_match('~^/' . $pattern . '/?$~D', $path) && $this->permissions->can($actor, AddonCapabilityKeys::capabilityKey($page->capability()))) { return true; }
        }
        return false;
    }
}
