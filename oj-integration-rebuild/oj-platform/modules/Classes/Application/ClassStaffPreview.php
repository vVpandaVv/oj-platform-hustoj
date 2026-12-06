<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

/** A resolved staff row is not necessarily a learner-facing page. Fail closed for unknown destinations. */
final class ClassStaffPreview
{
    public static function project(string $provider, array $row, int $actor): array
    {
        $url = $row['url'];
        $base = '/oj-addons/' . $provider . '/';
        $allowed = false;
        if ($provider === 'oj-ai-dashboard' && $row['group_id'] > 0) {
            $allowed = preg_match('~^' . $base . 'assignment-previews/' . $row['group_id'] . '/[0-9A-HJKMNP-TV-Z]{26}$~D', $url) === 1;
        } elseif ($row['group_id'] === 0 && str_starts_with($url, $base)) {
            $route = substr($url, strlen($base));
            if ($provider === 'readcontents-library') {
                // Allow a UTF-8 slug but never an encoded slash, dot segment or URL delimiter.
                [$path, $query] = array_pad(explode('?', $route, 2), 2, '');
                $slugText = rawurldecode(str_starts_with($path, 'topic/') ? substr($path, 6) : $path);
                $isSlug = preg_match('/^[\pL\pN_-]+$/uD', $slugText) === 1;
                $allowed = $isSlug && (str_starts_with($path, 'topic/')
                    ? preg_match('/^topic_id=[1-9]\d*(?:&unit_id=[1-9]\d*)?$/D', $query)
                    : preg_match('/^lesson_id=[1-9]\d*$/D', $query));
            } elseif (in_array($provider, ['oj-concept-lab','oj-logic-lab','oj-network-lab','oj-os-lab'], true)) {
                [$path, $query] = array_pad(explode('?', $route, 2), 2, '');
                $activity = $provider === 'oj-concept-lab' ? preg_match('~^activities/[a-z0-9_-]+$~D', $path) : $path === 'learn';
                $allowed = $activity && ($query === '' || preg_match('~^lab_ref=' . preg_quote(rawurlencode($row['ref']), '~')
                    . '&lab_owner=' . $actor . '&lab_ticket=[a-zA-Z0-9]+$~D', $query));
            }
        }
        return ['title'=>$row['title'], 'kind'=>$row['kind'], 'url'=>$allowed ? $url : null];
    }
}
