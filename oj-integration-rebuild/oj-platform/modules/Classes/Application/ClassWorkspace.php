<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Classes\Contract\ClassWorkspaceStore;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassBlocks;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use DomainException;

final class ClassWorkspace
{
    public function __construct(
        private readonly ClassService $classes,
        private readonly ClassWorkspaceStore $store,
        private readonly ?WorkspaceCatalog $catalog,
        private readonly ?\Closure $logPickerFailure = null
    ) {}

    public function materials(LearningClass $class, int $actor, bool $teacher): WorkspaceMaterials
    {
        if ($class->isDeleted() || $actor <= 0 || ($teacher
            ? !$this->classes->canManage($actor, $class) : !$this->classes->isActiveLearner($class->id(), $actor))) {
            throw new DomainException('이 수업의 자료를 열 수 없습니다.');
        }
        return $this->catalogFor($class, $actor, $teacher);
    }

    public function publicMaterials(LearningClass $class, int $actor): WorkspaceMaterials
    {
        $learner = $this->classes->isActiveLearner($class->id(), $actor);
        if ($actor <= 0 || !$class->isEnabled() || $class->isDeleted() || (!$learner && !$this->classes->canManage($actor, $class))) {
            throw new DomainException('이 수업의 자료를 열 수 없습니다.');
        }
        $assigned = [];
        foreach ($class->workspaceSections() as $section) {
            foreach ($section['items'] as $item) {
                if (isset($item['provider'], $item['ref'])) { $assigned[$item['provider']][$item['ref']] = true; }
            }
        }
        return $this->catalogFor($class, $actor, !$learner, $assigned);
    }

    private function catalogFor(LearningClass $class, int $actor, bool $teacher, ?array $assigned = null): WorkspaceMaterials
    {
        return new WorkspaceMaterials($this->catalog, $class->id(), $actor, $teacher,
            $this->classes->workspaceGroupIds($class, $actor, $teacher), $this->logPickerFailure, $assigned);
    }

    public function prepareBlocks(ClassSaveCommand $command, int $actor, int $revision, string $json): ClassSaveCommand
    {
        $class = $command->classId() > 0 ? $this->classes->findManaged($command->classId(), $actor) : null;
        if (($class?->workspaceRevision() ?? 0) !== $revision || $class?->isDeleted()) {
            throw new DomainException('수업 구성이 변경되었습니다. 다시 열어 확인해 주세요.');
        }
        $blocks = strlen($json) <= 96000 ? json_decode($json, true, 8) : null;
        if (!is_array($blocks) || !str_starts_with(ltrim($json),'[')) { throw new DomainException('수업 블록을 읽지 못했습니다.'); }
        $materials = null;
        $canLink = function (string $provider,string $ref) use ($class,$actor,$command,&$materials): bool {
            if (!$class) { return false; }
            $materials ??= $this->materials($class,$actor,true);
            $row = $materials->resolve($provider,$ref, forNewLink: true);
            return $row !== null && (!$row['group_id'] || in_array($row['group_id'],$command->groupIds(),true));
        };
        return $command->withBlocks($revision, ClassBlocks::validate($blocks,$class?->workspaceSections() ?? [],$command->problemIds(),$canLink));
    }

    /** Client indices address the revision, never a provider/group on behalf of the server. */
    public function save(int $classId, int $actor, int $revision, array $form): void
    {
        $class = $this->classes->findManaged($classId, $actor);
        if ($class->isDeleted() || $revision !== $class->workspaceRevision()) {
            throw new DomainException('수업 구성이 변경되었습니다. 다시 열어 확인해 주세요.');
        }
        $saved = $class->workspaceSections();
        if (array_column($saved,'type')) { throw new DomainException('현재 수업 설정 화면을 다시 열어 주세요.'); }
        $sections = $positions = [];
        $seen = [];
        $move = $form['workspace_move'] ?? '';
        $shift = [];
        if ($move !== '' && (!is_string($move) || !preg_match('/\A(s|i\d+):(\d+):(up|down)\z/', $move, $shift))) {
            throw new DomainException('이동할 위치를 다시 확인해 주세요.');
        }
        foreach ($saved as $s => $section) {
            $change = $form['sections'][$s] ?? [];
            if (($change['remove'] ?? '') === '1') {
                continue;
            }
            $items = $orders = [];
            foreach ($section['items'] as $i => $item) {
                $edit = $change['items'][$i] ?? [];
                if (($edit['remove'] ?? '') !== '1') {
                    $items[$i] = $item;
                    $orders[$i] = self::position($edit['order'] ?? $i + 1);
                    $seen[self::key($item)] = true;
                }
            }
            $positions[$s] = self::position($change['order'] ?? $s + 1);
            $sections[$s] = ['title' => self::title($change['title'] ?? $section['title']),
                'items' => self::ordered($items, $orders, $shift, 'i' . $s)];
        }
        $new = $form['new_title'] ?? '';
        if ($new !== '') {
            $s = count($saved);
            $sections[$s] = ['title' => self::title($new), 'items' => []];
            $positions[$s] = max([0, ...array_values($positions)]) + 1;
        }
        $problems = $form['problems'] ?? [];
        $refs = $form['refs'] ?? [];
        if (!is_array($refs) || !is_array($problems) || count($refs) > WorkspaceMaterials::PAGE || count($problems) > 100) {
            throw new DomainException('추가할 자료 선택을 확인해 주세요.');
        }
        if ($refs !== [] || $problems !== []) {
            $target = $form['target'] ?? 'new';
            if ($target === 'loose' || ($target === 'new' && $new === '')) {
                // An unnamed run holds loose items without introducing a student-visible heading.
                asort($positions, SORT_NUMERIC);
                $last = array_key_last($positions);
                if ($last !== null && $sections[$last]['title'] === '') {
                    $target = $last;
                } else {
                    $target = count($saved) + 1;
                    $sections[$target] = ['title' => '', 'items' => []];
                    $positions[$target] = max([0, ...array_values($positions)]) + 1;
                }
            } else {
                $target = $target === 'new' ? count($saved) : filter_var($target, FILTER_VALIDATE_INT);
            }
            if ($target === false || !isset($sections[$target])) {
                throw new DomainException('자료를 추가할 단원을 선택하거나 새 단원 이름을 입력해 주세요.');
            }
            $linked = array_map(static fn ($p): int => $p->problemId(), $this->classes->classProblems($classId));
            foreach ($problems as $value) {
                $id = filter_var($value, FILTER_VALIDATE_INT);
                if (!in_array($id, $linked, true)) {
                    throw new DomainException('현재 수업에 연결된 문제만 추가할 수 있습니다.');
                }
                self::append($sections[$target]['items'], $seen, ['problem' => $id]);
            }
            if ($refs !== []) {
                $provider = $form['provider'] ?? '';
                $materials = $this->materials($class, $actor, true);
                foreach ($refs as $ref) {
                    if (!is_string($ref) || !is_string($provider) || $materials->resolve($provider, $ref, forNewLink: true) === null) {
                        throw new DomainException('선택한 자료를 현재 사용할 수 없습니다. 목록을 다시 확인해 주세요.');
                    }
                    self::append($sections[$target]['items'], $seen, ['provider' => $provider, 'ref' => $ref]);
                }
            }
        }
        foreach ($sections as $s => $section) {
            if ($section['title'] === '' && $section['items'] === []) {
                unset($sections[$s], $positions[$s]);
            }
        }
        if (count($sections) > 30 || count($seen) > 100) {
            throw new DomainException('한 수업에는 단원 30개, 자료와 문제는 합계 100개까지 배치할 수 있습니다.');
        }
        if (!$this->store->saveSections($classId, $revision, self::ordered($sections, $positions, $shift, 's'))) {
            throw new DomainException('다른 변경이 먼저 저장되었습니다. 다시 열어 확인해 주세요.');
        }
    }

    private static function key(array $item): string
    {
        return isset($item['problem']) ? 'p/' . $item['problem'] : 'r/' . $item['provider'] . '/' . $item['ref'];
    }

    private static function append(array &$items, array &$seen, array $item): void
    {
        $key = self::key($item);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $items[] = $item;
        }
    }

    private static function ordered(array $items, array $positions, array $shift, string $list): array
    {
        asort($positions, SORT_NUMERIC);
        $keys = array_keys($positions);
        if (($shift[1] ?? '') === $list) {
            $from = array_search((int) $shift[2], $keys, true);
            if ($from !== false) {
                $to = $from + ($shift[3] === 'up' ? -1 : 1);
                if (isset($keys[$to])) {
                    [$keys[$from], $keys[$to]] = [$keys[$to], $keys[$from]];
                }
            }
        }
        return array_map(static fn ($key) => $items[$key], $keys);
    }

    private static function title(mixed $text): string
    {
        if (!is_string($text) || !preg_match('/\A[^<>\p{C}]{0,100}\z/u', trim($text))) {
            throw new DomainException('단원 이름은 태그 없이 100자 이내로 입력해 주세요.');
        }
        return trim($text);
    }

    private static function position(mixed $value): int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);
        if ($n === false || $n < 1 || $n > 999) {
            throw new DomainException('순서는 1~999 사이의 숫자로 입력해 주세요.');
        }
        return $n;
    }
}
