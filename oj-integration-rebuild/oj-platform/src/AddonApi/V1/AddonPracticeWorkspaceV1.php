<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Opt-in link to a public practice surface. A visit is not an assignment, grade or submission. */
final class AddonPracticeWorkspaceV1
{
    public static function page(string $label, string $path, string $kind = '실습'): \Closure
    {
        return static function (array $q) use ($label, $path, $kind): array {
            if (($q['scope'] ?? '') === 'choices' && !empty($q['teacher']) && ($q['offset'] ?? 0) === 0
                || ($q['scope'] ?? '') === 'resolve' && ($q['ref'] ?? '') === 'workbench') {
                return [['ref' => 'workbench', 'title' => $label, 'kind' => $kind, 'url' => $path, 'group_id' => 0]];
            }
            return [];
        };
    }
}
