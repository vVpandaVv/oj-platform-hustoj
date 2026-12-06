<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use LogicException;
use Throwable;

/** Display metadata only; this filter grants no learning or management access. */
final class WordPressVisibleGroupLabelsHookHandler
{
    public const FILTER = 'oj_platform_visible_group_labels';
    public const MAX_CANDIDATES = 200;

    private bool $connected = false;

    /** @param array<string, mixed> $configuration */
    public function __construct(
        private readonly GroupService $groups,
        private readonly CurrentAccountProvider $accounts,
        private readonly array $configuration
    ) {
    }

    public function connect(): void
    {
        if ($this->connected || ! function_exists('add_filter')) {
            return;
        }
        $hook = $this->configuration['visible_group_labels'] ?? [];
        if (($hook['filter'] ?? null) !== self::FILTER
            || ($hook['accepted_args'] ?? null) !== 3
            || ! is_int($hook['priority'] ?? null)) {
            throw new LogicException('그룹 표시명 필터 설정을 확인해 주세요.');
        }
        add_filter(self::FILTER, [$this, 'labels'], $hook['priority'], 3);
        $this->connected = true;
    }

    /**
     * Discard the incoming map: only the current actor's fresh visibleFor result
     * can supply labels. Invalid or over-limit requests fail as a whole.
     *
     * @return array<string, string> requested group:N => normalized ledger name
     */
    public function labels(mixed $initial, mixed $actor, mixed $candidateIds): array
    {
        try {
            if (! is_int($actor) || $actor < 1 || ! is_array($candidateIds)
                || ! array_is_list($candidateIds) || count($candidateIds) > self::MAX_CANDIDATES) {
                return [];
            }
            $account = $this->accounts->current();
            if (! $account->isLoggedIn() || ! $account->isActive() || $account->mustChangePassword()
                || $account->identity()?->userId() !== $actor) {
                return [];
            }
            $requested = [];
            foreach ($candidateIds as $contextId) {
                if (! is_string($contextId) || preg_match('/\Agroup:([1-9][0-9]*)\z/D', $contextId, $match) !== 1
                    || filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    return [];
                }
                $requested[$contextId] = true;
            }
            if ($requested === []) {
                return [];
            }
            $labels = [];
            foreach ($this->groups->visibleFor($actor) as $group) {
                $contextId = 'group:' . $group->id();
                if (! isset($requested[$contextId]) || ! $group->isEnabled() || $group->isDeleted()) {
                    continue;
                }
                // The ledger permits 200-character names. Do not apply the SDK's
                // separate 80-character context-label projection here.
                $name = preg_replace('/[\p{Cc}\p{Z}\s]+/u', ' ', strip_tags($group->name()));
                if ($name !== null && trim($name) !== '') {
                    $labels[$contextId] = trim($name);
                }
            }

            return $labels;
        } catch (Throwable) {
            return [];
        }
    }
}
