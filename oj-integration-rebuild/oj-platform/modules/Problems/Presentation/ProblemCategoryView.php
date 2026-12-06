<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation;

use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCategoryService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategoryTree;

final class ProblemCategoryView
{
    private ?ProblemCategoryTree $snapshot = null;

    public function __construct(private readonly ProblemCategoryService $categories, private readonly ProblemHtml $html) {}

    public function tree(): ProblemCategoryTree { return $this->snapshot ??= $this->categories->tree(); }

    public function label(int $problemId): string
    {
        $path = $this->tree()->pathFor($problemId);
        return $path === [] ? '미분류' : implode(' / ', array_map(static fn ($c): string => $c->label(), $path));
    }

    public function selector(string $name, string $label, ?int $selected = null, string $empty = '전체 카테고리'): string
    {
        $options = '<option value="">' . $this->html->escape($empty) . '</option>';
        foreach ($this->tree()->all() as $category) {
            $options .= '<option value="' . $category->start() . '"'
                . ($selected === $category->start() ? ' selected' : '') . '>'
                . $this->html->escape(($category->parentStart() === null ? '' : '  └ ')
                    . $category->label() . ' (' . $category->rangeLabel() . ')') . '</option>';
        }
        return '<label class="ojp-field"><span class="ojp-label">' . $this->html->escape($label)
            . '</span><select class="ojp-select" name="' . $this->html->escape($name) . '">' . $options . '</select></label>';
    }

    public function badge(int $problemId): string
    {
        return $this->tree()->forProblem($problemId) === null ? ''
            : '<span class="ojp-table-subvalue">' . $this->html->escape($this->label($problemId)) . '</span>';
    }
}
