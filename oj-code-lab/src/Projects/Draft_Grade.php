<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

/**
 * Combines the suggestions a teacher can approve in bulk (1.7.0):
 * the correctness criterion from the execution-check rule, the other
 * criteria from an AI draft's exact level matches. A grade is proposed only
 * when every criterion has a suggestion; nothing here saves anything.
 *
 * Pure function: no database or platform access.
 */
final class Draft_Grade {
    /**
     * @param array<string, mixed> $rubric
     * @param array<string, mixed>|null $check_suggestion Verification::suggest() result.
     * @param array<string, mixed>|null $ai_draft Ai_Evidence::suggest() result.
     * @return array{grade: array<string, mixed>|null, missing: list<string>, sources: array<string, string>, summary: string}
     */
    public static function compose(array $rubric, ?array $check_suggestion, ?array $ai_draft): array {
        $ai = array();
        foreach (is_array($ai_draft['criteria'] ?? null) ? $ai_draft['criteria'] : array() as $item) {
            $ai[(string) $item['id']] = $item;
        }
        $summary = is_string($ai_draft['summary'] ?? null) ? $ai_draft['summary'] : '';
        if ('levels' !== ($rubric['mode'] ?? '')) {
            $score = $ai['total']['score'] ?? null;
            return null === $score
                ? array('grade' => null, 'missing' => array('총점'), 'sources' => array(), 'summary' => $summary)
                : array('grade' => array('points' => (float) $score), 'missing' => array(), 'sources' => array('total' => 'ai'), 'summary' => $summary);
        }
        $levels = array();
        $sources = array();
        $missing = array();
        foreach ($rubric['criteria'] as $criterion) {
            $id = (string) $criterion['id'];
            if (null !== $check_suggestion && $check_suggestion['criterionId'] === $id) {
                $levels[$id] = (int) $check_suggestion['level'];
                $sources[$id] = 'check';
            } elseif (isset($ai[$id]) && is_int($ai[$id]['level'] ?? null)) {
                $levels[$id] = $ai[$id]['level'];
                $sources[$id] = 'ai';
            } else {
                $missing[] = (string) $criterion['title'];
            }
        }
        return array('grade' => array() === $missing ? array('levels' => $levels) : null, 'missing' => $missing, 'sources' => $sources, 'summary' => $summary);
    }
}
