<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/**
 * Figures taken from a PDF: embedded images and pages rendered for their tables or graphs. Each figure has
 * a teacher-checked text description that the interview engine reads (student turns stay text-only), and
 * may be shown to students under "자료 보기". Images live in their own table so session queries stay small.
 */
final class Figures
{
    public const MAX_FIGURES = 40;
    private const MAX_DATA = 2_800_000;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'oj_essay_figures';
    }

    private static function invalid(string $message, int $status = 400, string $code = 'essay_invalid'): WP_Error
    {
        return new WP_Error($code, $message, ['status' => $status]);
    }

    private static function view(array $row): array
    {
        return ['id' => (int) $row['id'], 'kind' => $row['kind'], 'page' => (int) $row['page'], 'title' => $row['title'],
            'description' => (string) ($row['description'] ?? ''), 'public' => (bool) $row['public'],
            'width' => (int) $row['width'], 'height' => (int) $row['height']];
    }

    /** Figures without image data, for the teacher's step 1. */
    public static function listing(int $assignmentId): array|WP_Error
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, kind, page, title, description, public, width, height FROM ' . self::table()
            . ' WHERE assignment_id = %d ORDER BY page, id', $assignmentId), ARRAY_A);
        return $wpdb->last_error ? Store::dbError() : array_map([self::class, 'view'], $rows);
    }

    /** "자료 1", "자료 2"… for the student screen and the interview engine. */
    public static function publicFor(int $assignmentId): array
    {
        $figures = self::listing($assignmentId);
        if (is_wp_error($figures)) {
            return [];
        }
        $public = array_values(array_filter($figures, static fn (array $figure): bool => $figure['public']));
        return array_map(static fn (array $figure, int $index): array => ['id' => $figure['id'], 'label' => '자료 ' . ($index + 1), 'title' => $figure['title']],
            $public, array_keys($public));
    }

    /** Private text the engine reads: one line per described figure. */
    public static function material(int $assignmentId): string
    {
        $figures = self::listing($assignmentId);
        if (is_wp_error($figures)) {
            return '';
        }
        $labels = array_column(self::publicFor($assignmentId), 'label', 'id');
        $lines = [];
        foreach ($figures as $figure) {
            if (trim($figure['description']) !== '') {
                $lines[] = '- ' . ($labels[$figure['id']] ?? '그림') . ' (p.' . $figure['page'] . ' · ' . $figure['title'] . ")\n  " . $figure['description'];
            }
        }
        return $lines ? "[그림·도표 설명]\n" . implode("\n", $lines) : '';
    }

    private static function editable(int $assignmentId, int $teacherId): array|WP_Error
    {
        $row = Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        return $row['status'] === 'deployed' ? self::invalid('배포한 평가는 고칠 수 없습니다. 복제해서 새 평가로 고쳐 주세요.', 409, 'essay_locked') : $row;
    }

    /** @return array{0:string,1:string}|null mime and base64 data */
    private static function decodeDataUrl(mixed $value): ?array
    {
        if (!is_string($value) || strlen($value) > self::MAX_DATA || !preg_match('#\Adata:(image/(?:png|jpeg|webp));base64,#', $value, $match)) {
            return null;
        }
        $data = substr($value, strlen($match[0]));
        if ($data === '' || strspn($data, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=') !== strlen($data)) {
            return null;
        }
        return [$match[1], $data];
    }

    public static function add(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        global $wpdb;
        $row = self::editable($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $kind = $body['kind'] ?? null;
        $page = $body['page'] ?? null;
        $title = $body['title'] ?? null;
        $image = self::decodeDataUrl($body['data'] ?? null);
        $width = $body['width'] ?? 0;
        $height = $body['height'] ?? 0;
        if (!in_array($kind, ['image', 'page'], true) || !is_int($page) || $page < 1 || $page > 2000 || !AssignmentInput::validText($title, 120)
            || $image === null || !is_int($width) || !is_int($height) || $width < 1 || $height < 1 || $width > 8000 || $height > 8000) {
            return self::invalid('그림 형식(PNG·JPEG·WebP, 약 2MB 이하)과 쪽 번호를 확인해 주세요.');
        }
        $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE assignment_id = %d', $assignmentId));
        if ($count >= self::MAX_FIGURES) {
            return self::invalid('그림·도표는 평가 하나에 40개까지 넣을 수 있습니다.');
        }
        if (!$wpdb->insert(self::table(), ['assignment_id' => $assignmentId, 'kind' => $kind, 'page' => $page, 'title' => trim($title),
            'mime' => $image[0], 'data' => $image[1], 'width' => $width, 'height' => $height, 'description' => '', 'public' => 0,
            'created_at' => gmdate('Y-m-d H:i:s')])) {
            return Store::dbError();
        }
        return ['id' => (int) $wpdb->insert_id, 'figures' => self::listing($assignmentId)];
    }

    /** Title, description and visibility. A description change is a step-1 change and withdraws confirmations. */
    public static function update(int $assignmentId, int $teacherId, int $figureId, array $body): array|WP_Error
    {
        global $wpdb;
        $row = self::editable($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $title = $body['title'] ?? null;
        $description = $body['description'] ?? '';
        $public = $body['public'] ?? false;
        if (!AssignmentInput::validText($title, 120) || !is_string($description) || ($description !== '' && !AssignmentInput::validText($description, 2000))
            || !is_bool($public)) {
            return self::invalid('그림 제목(120자)과 설명(2,000자)을 확인해 주세요.');
        }
        if ($public && trim($description) === '') {
            return self::invalid('학생에게 보일 그림에는 AI가 읽을 설명이 필요합니다. 설명을 적거나 AI로 읽어 주세요.');
        }
        $updated = $wpdb->update(self::table(), ['title' => trim($title), 'description' => trim($description), 'public' => (int) $public],
            ['id' => $figureId, 'assignment_id' => $assignmentId]);
        if ($updated === false) {
            return Store::dbError();
        }
        $refreshed = Authoring::refreshMaterial($row);
        return is_wp_error($refreshed) ? $refreshed : ['figures' => self::listing($assignmentId), 'status' => $refreshed];
    }

    public static function remove(int $assignmentId, int $teacherId, int $figureId): array|WP_Error
    {
        global $wpdb;
        $row = self::editable($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE id = %d AND assignment_id = %d', $figureId, $assignmentId)) === false) {
            return Store::dbError();
        }
        $refreshed = Authoring::refreshMaterial($row);
        return is_wp_error($refreshed) ? $refreshed : ['figures' => self::listing($assignmentId), 'status' => $refreshed];
    }

    /** @return array{mime:string,data:string,row:array}|WP_Error */
    private static function load(int $assignmentId, int $figureId): array|WP_Error
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d AND assignment_id = %d', $figureId, $assignmentId), ARRAY_A);
        if ($wpdb->last_error || !$row) {
            return $wpdb->last_error ? Store::dbError() : Store::missing();
        }
        return ['mime' => $row['mime'], 'data' => $row['data'], 'row' => $row];
    }

    /** The image for the owner teacher, or for an assigned student when the teacher made it public. */
    public static function image(int $assignmentId, int $figureId, int $userId): array|WP_Error
    {
        $figure = self::load($assignmentId, $figureId);
        if (is_wp_error($figure)) {
            return $figure;
        }
        if (is_wp_error(Authoring::own($assignmentId, $userId))) {
            $session = Store::row($assignmentId, $userId, studentView: true);
            if (is_wp_error($session) || $session['assignment_status'] !== 'deployed' || !$figure['row']['public'] || Store::window($session) === 'upcoming') {
                return Store::missing();
            }
        }
        return ['id' => $figureId, 'title' => $figure['row']['title'], 'dataUrl' => 'data:' . $figure['mime'] . ';base64,' . $figure['data']];
    }

    /** The AI reads one figure: a text description plus proposed content units for the teacher to check. */
    public static function describe(int $assignmentId, int $teacherId, int $figureId, array $body): array|WP_Error
    {
        $row = self::editable($assignmentId, $teacherId);
        $figure = is_wp_error($row) ? $row : self::load($assignmentId, $figureId);
        if (is_wp_error($figure)) {
            return $figure;
        }
        $pageText = $body['pageText'] ?? '';
        return AuthoringAI::describeFigure($row, $figure['row'], $figure['mime'], $figure['data'], is_string($pageText) ? mb_substr($pageText, 0, 4000, 'UTF-8') : '');
    }

    /** Copies figures to a copied assessment. */
    public static function copy(int $fromId, int $toId): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("INSERT INTO {$table} (assignment_id, kind, page, title, mime, data, width, height, description, public, created_at)
            SELECT %d, kind, page, title, mime, data, width, height, description, public, %s FROM {$table} WHERE assignment_id = %d",
            $toId, gmdate('Y-m-d H:i:s'), $fromId));
    }
}
