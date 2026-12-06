<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use WP_Error;

/**
 * Notebook format 3, used only by project notebooks. A format 2 cell
 * {id, type, code, outputs} gains:
 *
 * - role: guide (teacher explanation, always locked), work (learner code)
 *   or check (learner-run self check; its result is feedback only);
 * - locked: the learner cannot change the code.
 *
 * Roles and locks of starter cells always come from the teacher's starter,
 * never from the client, and a locked starter cell must reach the server
 * unchanged. The free notebook keeps format 2.
 */
final class Project_Cells {
    public const FORMAT_VERSION = 3;
    public const MAX_CELLS = 100;
    public const MAX_PAYLOAD_BYTES = 4_000_000;
    public const MAX_AUTHOR_BYTES = 1_000_000;
    public const MAX_CODE_CHARS = 100_000;
    public const MAX_OUTPUT_TEXT_BYTES = 262_144;
    public const MAX_IMAGES_PER_CELL = 5;
    public const ROLES = array('guide', 'work', 'check');
    private const TRUNCATED = "\n… (출력이 길어 앞부분만 저장했습니다)";

    /**
     * Teacher-authored starter or sample-solution cells: outputs are never kept.
     *
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function sanitize_authored(mixed $cells, string $field): array|WP_Error {
        if (! is_array($cells) || ! array_is_list($cells)) {
            return self::error('oj_code_lab_project_invalid_cells', $field . ' 셀 목록 형식이 올바르지 않습니다.', 400);
        }
        if (count($cells) > self::MAX_CELLS) {
            return self::error('oj_code_lab_project_too_many_cells', $field . ' 셀은 최대 ' . self::MAX_CELLS . '개입니다.', 400);
        }
        $result = array();
        $ids = array();
        foreach ($cells as $cell) {
            $base = self::base_cell($cell);
            if (is_wp_error($base)) {
                return $base;
            }
            if (isset($ids[$base['id']])) {
                return self::error('oj_code_lab_project_duplicate_cell', '같은 셀 ID가 두 번 있습니다.', 400);
            }
            $ids[$base['id']] = true;
            $role = is_string($cell['role'] ?? null) && in_array($cell['role'], self::ROLES, true) ? $cell['role'] : 'work';
            if ('text' === $base['type'] && 'check' === $role) {
                $role = 'guide';
            }
            $base['role'] = $role;
            $base['locked'] = 'guide' === $role ? true : ! empty($cell['locked']);
            $base['outputs'] = array();
            $result[] = $base;
        }
        $encoded = wp_json_encode($result);
        if (false === $encoded || strlen($encoded) > self::MAX_AUTHOR_BYTES) {
            return self::error('oj_code_lab_project_payload_too_large', $field . ' 내용이 너무 큽니다 (최대 1MB).', 413);
        }
        return $result;
    }

    /**
     * Learner work: roles and locks come from $starter, locked code must be intact.
     *
     * @param list<array<string, mixed>> $starter
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function sanitize_work(mixed $cells, array $starter): array|WP_Error {
        if (! is_array($cells) || ! array_is_list($cells)) {
            return self::error('oj_code_lab_project_invalid_cells', '셀 목록 형식이 올바르지 않습니다.', 400);
        }
        if (count($cells) > self::MAX_CELLS) {
            return self::error('oj_code_lab_project_too_many_cells', '프로젝트 노트북의 셀은 최대 ' . self::MAX_CELLS . '개입니다.', 400);
        }
        $starter_by_id = array();
        foreach ($starter as $item) {
            $starter_by_id[(string) $item['id']] = $item;
        }
        $result = array();
        $seen = array();
        foreach ($cells as $cell) {
            $base = self::base_cell($cell);
            if (is_wp_error($base)) {
                return $base;
            }
            $id = $base['id'];
            if (isset($seen[$id])) {
                return self::error('oj_code_lab_project_duplicate_cell', '같은 셀 ID가 두 번 있습니다. 새로고침해 주세요.', 400);
            }
            $seen[$id] = true;
            $origin = $starter_by_id[$id] ?? null;
            if (null !== $origin) {
                $base['role'] = (string) $origin['role'];
                $base['locked'] = (bool) $origin['locked'];
                if ($base['locked'] && ($base['type'] !== $origin['type'] || $base['code'] !== $origin['code'])) {
                    return self::error('oj_code_lab_project_locked_cell', '선생님이 고정한 셀은 수정할 수 없습니다. 최신 내용을 불러와 주세요.', 409);
                }
            } else {
                $base['role'] = 'work';
                $base['locked'] = false;
            }
            $base['outputs'] = 'code' === $base['type'] ? self::sanitize_outputs($cell['outputs'] ?? array()) : array();
            $result[] = $base;
        }
        foreach ($starter_by_id as $id => $origin) {
            if (! empty($origin['locked']) && ! isset($seen[$id])) {
                return self::error('oj_code_lab_project_locked_cell', '선생님이 고정한 셀은 삭제할 수 없습니다. 최신 내용을 불러와 주세요.', 409);
            }
        }
        $encoded = wp_json_encode($result);
        if (false === $encoded || strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            return self::error('oj_code_lab_payload_too_large', '저장할 내용이 너무 큽니다 (최대 4MB). 그래프가 많은 셀의 출력을 지우고 다시 시도해 주세요.', 413);
        }
        return $result;
    }

    /**
     * A fresh learner notebook: the starter without outputs.
     *
     * @param list<array<string, mixed>> $starter
     * @return list<array<string, mixed>>
     */
    public static function from_starter(array $starter): array {
        return array_map(static function (array $cell): array {
            $cell['outputs'] = array();
            return $cell;
        }, $starter);
    }

    /**
     * Duplicate-submission key: code and structure only, outputs excluded.
     *
     * @param list<array<string, mixed>> $cells
     */
    public static function content_hash(array $cells): string {
        $shape = array_map(static fn (array $cell): array => array($cell['id'], $cell['type'], $cell['code']), $cells);
        return hash('sha256', (string) wp_json_encode($shape));
    }

    /** @param list<array<string, mixed>> $cells */
    public static function has_error(array $cells): bool {
        foreach ($cells as $cell) {
            foreach ($cell['outputs'] ?? array() as $output) {
                if ('error' === ($output['type'] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array{id: string, type: string, code: string}|WP_Error */
    private static function base_cell(mixed $cell): array|WP_Error {
        if (! is_array($cell)) {
            return self::error('oj_code_lab_project_invalid_cells', '셀 형식이 올바르지 않습니다.', 400);
        }
        $type = $cell['type'] ?? 'code';
        if (! in_array($type, array('code', 'text'), true)) {
            return self::error('oj_code_lab_invalid_cell_type', '지원하지 않는 셀 종류입니다.', 400);
        }
        $code = $cell['code'] ?? '';
        if (! is_string($code)) {
            return self::error('oj_code_lab_project_invalid_cells', '셀 내용 형식이 올바르지 않습니다.', 400);
        }
        if (mb_strlen($code, 'UTF-8') > self::MAX_CODE_CHARS) {
            return self::error('oj_code_lab_project_cell_too_long', '셀 하나의 내용은 최대 10만 자입니다.', 400);
        }
        $id = $cell['id'] ?? '';
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            $id = 'c' . str_replace('-', '', wp_generate_uuid4());
        }
        return array('id' => $id, 'type' => $type, 'code' => $code);
    }

    /** @return list<array<string, string>> */
    private static function sanitize_outputs(mixed $outputs): array {
        if (! is_array($outputs)) {
            return array();
        }
        $result = array();
        $text_bytes = 0;
        $images = 0;
        $truncated = false;
        foreach ($outputs as $output) {
            if (! is_array($output)) {
                continue;
            }
            $type = is_string($output['type'] ?? null) ? $output['type'] : '';
            if ('image' === $type) {
                $image = is_string($output['image'] ?? null) ? $output['image'] : '';
                if ('' === $image || $images >= self::MAX_IMAGES_PER_CELL || ! preg_match('/^[A-Za-z0-9+\/=]+$/', $image)) {
                    continue;
                }
                $images++;
                $result[] = array('type' => 'image', 'image' => $image);
                continue;
            }
            if (! in_array($type, array('stream', 'error', 'input'), true) || $truncated) {
                continue;
            }
            $text = is_string($output['text'] ?? null) ? $output['text'] : '';
            $remaining = self::MAX_OUTPUT_TEXT_BYTES - $text_bytes;
            if (strlen($text) > $remaining) {
                $text = mb_strcut($text, 0, max(0, $remaining), 'UTF-8') . self::TRUNCATED;
                $truncated = true;
            }
            $text_bytes += strlen($text);
            $result[] = array('type' => $type, 'text' => $text);
        }
        return $result;
    }

    private static function error(string $code, string $message, int $status): WP_Error {
        return new WP_Error($code, $message, array('status' => $status));
    }
}
