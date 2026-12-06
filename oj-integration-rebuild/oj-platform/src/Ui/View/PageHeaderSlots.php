<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\View;

/**
 * D-011: one place for the page header's neighbours, shared by platform pages
 * and addon pages. Local navigation always sits right under the page header,
 * and task buttons (추가, 글쓰기) join the header's action area.
 */
final class PageHeaderSlots
{
    private const HEADER = '/<header\b[^>]*\sclass="(?:[^"]*\s)?(?:ojp-page-header[a-zA-Z0-9_-]*|ojp-workspace__header)(?:\s[^"]*)?"[^>]*>/';

    /** A page inside one item (a class, an assessment) draws its own item nav instead. */
    public static function hasItemNav(string $content): bool
    {
        return str_contains($content, 'data-ojp-item-nav') || str_contains($content, 'data-ojp-workbench-nav');
    }

    /** Puts $markup right after the first page header, or on top when there is none. */
    public static function afterHeader(string $content, string $markup): string
    {
        $close = self::headerClose($content);

        if ($close === null) { return $markup . $content; }
        $start = (int) self::headerStart($content);
        return substr($content, 0, $start)
            . '<div class="ojp-local-workbench">' . substr($content, $start, $close - $start)
            . $markup . '</div>' . substr($content, $close);
    }

    /**
     * Adds buttons to the page header's action area. Returns null when the
     * page has no page header, so the caller can show them elsewhere.
     */
    public static function withHeaderActions(string $content, string $buttons): ?string
    {
        $close = self::headerClose($content);
        if ($close === null) {
            return null;
        }
        $end = $close - strlen('</header>');
        $start = (int) self::headerStart($content);
        $header = substr($content, $start, $end - $start);
        preg_match_all('/<div\b[^>]*\sclass="(?:[^"]*\s)?(?:ojp-heading-actions[a-zA-Z0-9_-]*|ojp-workspace__actions)(?:\s[^"]*)?"[^>]*>/', $header, $slots, PREG_OFFSET_CAPTURE);
        if ($slots[0] !== []) {
            [$opening, $offset] = $slots[0][array_key_last($slots[0])];
            $at = $start + $offset + strlen($opening);

            return substr($content, 0, $at) . $buttons . substr($content, $at);
        }

        return substr($content, 0, $end)
            . '<div class="ojp-heading-actions">' . $buttons . '</div>'
            . substr($content, $end);
    }

    private static function headerStart(string $content): ?int
    {
        return preg_match(self::HEADER, $content, $match, PREG_OFFSET_CAPTURE) === 1
            ? (int) $match[0][1]
            : null;
    }

    /** Offset just after the first page header's own closing tag. */
    private static function headerClose(string $content): ?int
    {
        $start = self::headerStart($content);
        if ($start === null) {
            return null;
        }
        // Skip nested <header> elements inside the page header.
        $depth = 0;
        $offset = $start;
        while (preg_match('/<(\/?)header\b[^>]*>/i', $content, $tag, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = (int) $tag[0][1] + strlen($tag[0][0]);
            $depth += $tag[1][0] === '/' ? -1 : 1;
            if ($depth === 0) {
                return $offset;
            }
        }

        return null;
    }
}
