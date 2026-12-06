<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemCategoryStore;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategory;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategoryTree;
use RuntimeException;

final class WordPressProblemCategoryStore implements ProblemCategoryStore
{
    private const OPTION = 'oj_platform_problem_categories';

    public function load(bool $fresh = false): ProblemCategoryTree
    {
        if ($fresh && function_exists('wp_cache_delete')) {
            wp_cache_delete(self::OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        $rows = get_option(self::OPTION, []);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('문제 카테고리 저장 형식이 올바르지 않습니다.');
        }
        $categories = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['start'] ?? null) || ! is_string($row['label'] ?? null)
                || ! array_key_exists('parent_start', $row)
                || ($row['parent_start'] !== null && ! is_int($row['parent_start']))
                || (array_key_exists('starts', $row) && (! is_array($row['starts']) || $row['starts'] === []))) {
                throw new RuntimeException('문제 카테고리 저장 항목이 올바르지 않습니다.');
            }
            $categories[] = new ProblemCategory($row['start'], $row['label'], $row['parent_start'], $row['starts'] ?? []);
        }
        return new ProblemCategoryTree($categories);
    }

    public function save(ProblemCategoryTree $tree): void
    {
        $rows = array_map(static fn (ProblemCategory $c): array => $c->toArray(), $tree->all());
        if (! update_option(self::OPTION, $rows, false) && get_option(self::OPTION, []) !== $rows) {
            throw new RuntimeException('문제 카테고리를 저장하지 못했습니다.');
        }
    }
}
