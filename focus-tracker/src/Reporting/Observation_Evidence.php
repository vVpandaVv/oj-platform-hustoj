<?php
declare(strict_types=1);

namespace FocusTracker\Reporting;

final class Observation_Evidence {
    public const DEFAULTS = ['prepare' => false, 'sources' => ['pages', 'actions'], 'direction' => 'pages'];

    public static function settings(mixed $value): ?array {
        if (!is_array($value) || !is_bool($value['prepare'] ?? null) || !is_array($value['sources'] ?? null)
            || !in_array($value['direction'] ?? null, ['pages', 'actions'], true)) { return null; }
        $sources = [];
        foreach ($value['sources'] as $key) {
            if (!in_array($key, ['pages', 'actions'], true) || in_array($key, $sources, true)) { return null; }
            $sources[] = $key;
        }
        sort($sources);
        return ['prepare' => $value['prepare'], 'sources' => $sources, 'direction' => $value['direction']];
    }

    /** Hash dated observations, not rounded totals, wall-clock gaps or inferred performance. */
    public static function project(array $timeline, array $settings): array {
        $facts = $lines = $pages = $markers = [];
        if (in_array('pages', $settings['sources'], true)) {
            foreach ($timeline['categorySpans'] as $span) {
                $ms = $span['endedAt'] - $span['startedAt'];
                if ($ms <= 0) { continue; }
                $key = $span['pageKey'] ?: '미분류';
                $facts[] = [$span['startedAt'], $span['endedAt'], $key, $span['category'], $span['active']];
                $pages[$key] = ($pages[$key] ?? 0) + $ms;
            }
            if ($pages) {
                $parts = [];
                foreach (array_slice($pages, 0, 5, true) as $key => $ms) { $parts[] = $key . ' (' . round($ms / 1000, 1) . '초)'; }
                $lines['pages'] = '관측된 페이지: ' . implode(', ', $parts) . (count($pages) > 5 ? ' 외 ' . (count($pages) - 5) . '개' : '') . '.';
            }
        }
        if (in_array('actions', $settings['sources'], true)) {
            foreach ($timeline['markers'] as $marker) {
                if (in_array($marker['type'], ['run', 'submit'], true)) {
                    $facts[] = [$marker['occurredAt'], $marker['type']];
                    $markers[] = $marker['type'];
                }
            }
            if ($markers) {
                $parts = [];
                foreach (array_count_values($markers) as $type => $count) { $parts[] = ($type === 'run' ? '실행' : '제출') . ' ' . $count . '회'; }
                $lines['actions'] = '관측된 동작: ' . implode(', ', $parts) . '.';
            }
        }
        if ($settings['direction'] === 'actions') { $lines = array_reverse($lines); }
        return ['hash' => $facts ? hash('sha256', wp_json_encode($facts)) : '', 'text' => implode(' ', $lines)];
    }
}
