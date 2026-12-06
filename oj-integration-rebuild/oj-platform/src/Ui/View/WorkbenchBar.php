<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\View;

/** Composes already-authorized destinations without taking ownership of an addon's dynamic header. */
final class WorkbenchBar
{
    public static function addon(string $body, string $authorizedNav, string $secondaryActions = ''): ?string
    {
        if (!preg_match('/<header\b[^>]*>/i', $body, $tag, PREG_OFFSET_CAPTURE)) { return null; }
        [$open, $start] = $tag[0];
        if (!preg_match('/\bdata-ojp-workbar(?:[\s=>])/i', $open)
            && !(preg_match('/\sclass="([^"]*)"/i', $open, $attrs)
                && preg_match('/(?:^|\s)[a-z0-9_-]+-workbar(?:\s|$)/i', $attrs[1]))) { return null; }
        $end = stripos($body, '</header>', $start + strlen($open));
        if ($end === false) { return null; }
        $end += strlen('</header>');
        $header = substr($body, $start, $end - $start);
        $attributeValue = '(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+)';
        $attributes = '(?:\s+[a-z_:][a-z0-9_.:-]*(?:\s*=\s*' . $attributeValue . ')?)*';
        $hasReturn = str_contains($header, 'data-ojp-return');
        if (!$hasReturn && preg_match_all('/<a\b' . $attributes . '\s+class\s*=\s*(?:"([^"]*)"|\'([^\']*)\')' . $attributes . '\s*>/i', $header, $anchors, PREG_SET_ORDER)) {
            foreach ($anchors as $anchor) {
                if (preg_match('/(?:^|\s)ojp-(?:back-link|workbar-back)(?:\s|$)/', ($anchor[1] ?? '') . ($anchor[2] ?? ''))) {
                    $hasReturn = true;
                    break;
                }
            }
        }
        $back = $hasReturn ? '' : '<a class="ojp-workbar-back" data-ojp-return href="/oj-console" aria-label="콘솔 대시보드" title="콘솔 대시보드"><span aria-hidden="true">←</span></a>';
        $views = $authorizedNav === '' ? '' : '<div class="ojp-addon-views">' . $authorizedNav . '</div>';
        $actions = $secondaryActions === '' ? '' : '<div class="ojp-heading-actions">' . $secondaryActions . '</div>';
        $emptySlot = '/(<div\b' . $attributes . '\s+data-ojp-workbar-secondary(?:\s*=\s*' . $attributeValue . ')?' . $attributes . '\s*>)\s*<\/div\s*>/i';
        if ($secondaryActions !== '' && preg_match($emptySlot, $header, $slot, PREG_OFFSET_CAPTURE)) {
            $header = substr_replace($header, $secondaryActions, $slot[1][1] + strlen($slot[1][0]), 0);
            $actions = '';
        }
        return substr($body, 0, $start) . '<div class="ojp-addon-workbench" data-ojp-workbench-nav>'
            . '<div class="ojp-addon-heading">' . $back . $header . $actions . '</div>' . $views . '</div>' . substr($body, $end);
    }

    public static function item(string $name, string $listPath, string $listLabel, string $view,
        string $navigation, string $status = '', string $actions = ''): string
    {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $nav = $navigation === '' ? '' : '<div class="ojp-addon-views"' . (str_contains($navigation, 'data-ojp-item-nav') ? '' : ' data-ojp-item-nav') . '>' . $navigation . '</div>';
        return '<header class="ojp-page-header ojp-workbar ojp-workspace__header" data-ojp-workbar>'
            . '<a class="ojp-workbar-back" data-ojp-return href="' . $e($listPath) . '" aria-label="' . $e($listLabel) . '" title="' . $e($listLabel) . '"><span aria-hidden="true">←</span></a>'
            . '<div><h1>' . $e($name) . '</h1><p>' . $e($view) . '</p></div>'
            . '<div class="ojp-heading-actions">' . ($status === '' ? '' : '<span class="ojp-status-badge">' . $e($status) . '</span>') . $actions . '</div></header>' . $nav;
    }
}
