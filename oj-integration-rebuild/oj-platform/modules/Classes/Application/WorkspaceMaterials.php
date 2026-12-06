<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceSelectionDenied;
use Throwable;

/** Materials visible in one classroom. Never store catalog labels, group IDs or URLs as identity. */
final class WorkspaceMaterials
{
    public const PAGE = 20;
    private const LAST_PAGE = 100000;
    private const WINDOW_BUDGET = 8;
    public readonly array $providers;
    private array $discoveryIssue = [];
    private ?self $independentReader = null;

    public function __construct(
        private readonly ?WorkspaceCatalog $catalog,
        private readonly int $classId,
        private readonly int $actorId,
        private readonly bool $teacher,
        private readonly array $groups,
        private readonly ?\Closure $logPickerFailure = null,
        private readonly ?array $assigned = null
    ) {
        try {
            $providers = $catalog?->providers($teacher) ?? [];
        } catch (WorkspaceSelectionDenied) {
            $this->discoveryIssue = ['status' => 'denied'];
            $providers = [];
        } catch (Throwable $error) {
            $this->discoveryIssue = $this->failure($error);
            $providers = [];
        }
        $this->providers = $providers;
    }

    /** Compatibility for consumers that only need selectable rows and a continuation flag. */
    public function choices(string $provider, int $offset): array
    {
        $result = $this->readPage($provider, max(0, $offset));
        return [$result['choices'], $result['next_page'] !== null];
    }

    /** Page links are confirmed; range links start another bounded search. */
    public function pickerPage(string $provider, int $page, bool $backward = false, ?string $browseParent = null): array
    {
        return $this->readPage($provider, (max(1, min(self::LAST_PAGE, $page)) - 1) * self::PAGE, $backward, $browseParent);
    }

    private function readPage(string $provider, int $offset, bool $backward = false, ?string $browseParent = null): array
    {
        $page = intdiv($offset, self::PAGE) + 1;
        $blank = ['choices' => [], 'page' => $page, 'previous_page' => null, 'next_page' => null,
            'previous_range' => null, 'next_range' => null, 'first_page' => null];
        if (!$this->teacher || $this->assigned !== null || ($browseParent !== null && ($provider !== 'readcontents-library'
            || ($browseParent !== '' && !preg_match('/^rc:(topic|chapter):[1-9][0-9]{0,17}$/D', $browseParent))))) {
            return ['status' => 'denied'] + $blank;
        }
        if ($this->discoveryIssue) {
            return $this->discoveryIssue + $blank;
        }
        if (!isset($this->providers[$provider])) {
            return ['status' => $provider === '' && !$this->providers ? 'empty' : 'denied'] + $blank;
        }
        try {
            $result = $blank;
            $budget = self::WINDOW_BUDGET;
            $direction = $backward ? -1 : 1;
            $endsAtStart = false;
            // Find the displayed page and its neighbor, then use only the leftover budget on the other side.
            foreach ([$direction, -$direction] as $step) {
                $primary = $step === $direction;
                if (!$primary && $step > 0 && $endsAtStart) break;
                $side = $step > 0 ? 'next' : 'previous';
                $cursor = $primary ? $offset : $offset + $step * self::PAGE;
                for (; $cursor >= 0 && $cursor < self::LAST_PAGE * self::PAGE; $cursor += $step * self::PAGE) {
                    $at = intdiv($cursor, self::PAGE) + 1;
                    if ($budget === 0) {
                        $result[$side.'_range'] = $at;
                        break;
                    }
                    --$budget;
                    [$rows, $consumed] = $this->window($provider, $cursor, $browseParent);
                    if ($cursor === $offset) $endsAtStart = $consumed < self::PAGE;
                    if (!$backward && $cursor === $offset && $consumed === 0 && $page > 1) {
                        $result['previous_range'] = $page - 1;
                        $result['first_page'] = 1;
                        return ['status'=>'range'] + $result;
                    }
                    if ($rows) {
                        if (!$primary || $result['choices']) {
                            $result[$side.'_page'] = $at;
                            break;
                        }
                        $result['choices'] = $rows;
                        $result['page'] = $at;
                    }
                    if ($step > 0 && $consumed < self::PAGE) break;
                }
            }
            $hasNavigation = $result['next_range'] || $result['previous_range'] || $result['next_page'] || $result['previous_page'];
            return ['status' => $result['choices'] ? 'ok' : ($hasNavigation ? 'range' : 'empty')] + $result;
        } catch (WorkspaceSelectionDenied) {
            return ['status' => 'denied'] + $blank;
        } catch (Throwable $error) {
            return $this->failure($error) + $blank;
        }
    }

    private function window(string $provider, int $offset, ?string $browseParent): array
    {
        $count = null;
        $raw = $this->query($provider, 'choices', '', $offset, self::PAGE, $count, $browseParent);
        $rows = [];
        foreach ($raw as $row) {
            if ($this->valid($row)) {
                $rows[$row['ref']] ??= $row;
            }
        }
        return [array_values($rows), $count ?? count($raw)];
    }

    private function failure(Throwable $error): array
    {
        $trace = bin2hex(random_bytes(8));
        $this->logPickerFailure?->__invoke($trace, $error);
        return ['status' => 'unavailable', 'trace_id' => $trace];
    }

    public function resolve(string $provider, string $ref, bool $forNewLink = false): ?array
    {
        if (!self::validRef($ref) || ($forNewLink && (!$this->teacher || $this->assigned !== null))
            || ($this->assigned !== null && !isset($this->assigned[$provider][$ref]))) {
            return null;
        }
        if (!isset($this->providers[$provider])) {
            if (!$this->teacher || $this->assigned === null || $this->discoveryIssue) { return null; }
            // Staff without console access may already read a resource independently of this class.
            $this->independentReader ??= new self($this->catalog, 0, $this->actorId, false, [], null, $this->assigned);
            $row = $this->independentReader->resolve($provider, $ref);
            return $row === null ? null : ClassStaffPreview::project($provider, $row, $this->actorId);
        }
        try {
            $rows = $this->query($provider, 'resolve', $ref, 0, 1, forNewLink: $forNewLink);
        } catch (Throwable) {
            return null;
        }
        foreach ($rows as $row) {
            if ($this->valid($row) && $row['ref'] === $ref) {
                if ($this->teacher && $this->assigned !== null) { return ClassStaffPreview::project($provider, $row, $this->actorId); }
                return $row;
            }
        }
        return null;
    }

    private function query(string $provider, string $scope, string $ref, int $offset, int $limit, ?int &$count = null, ?string $browseParent = null, bool $forNewLink = false): array
    {
        return array_slice($this->catalog->query($provider, [
            'scope' => $scope, 'actor_id' => $this->actorId, 'teacher' => $this->teacher,
            'class_id' => $this->classId, 'group_ids' => $this->groups, 'ref' => $ref,
            'offset' => $offset, 'limit' => $limit,
        ] + ($browseParent === null ? [] : ['browse_parent' => $browseParent])
          + ($forNewLink ? ['view' => 'link_candidate'] : []), $count), 0, $limit);
    }

    private function valid(mixed $row): bool
    {
        return is_array($row) && self::validRef($row['ref'] ?? null)
            && is_string($row['title'] ?? null) && trim($row['title']) !== ''
            && is_string($row['kind'] ?? null)
            && is_int($row['group_id'] ?? null)
            && ($row['group_id'] === 0 || in_array($row['group_id'], $this->groups, true))
            && is_string($row['url'] ?? null) && str_starts_with($row['url'], '/')
            && ! str_starts_with($row['url'], '//') && ! str_contains($row['url'], '\\')
            && ! preg_match('/[\x00-\x20\x7f]/', $row['url']);
    }

    private static function validRef(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._:-]{1,160}\z/', $value) === 1;
    }
}
