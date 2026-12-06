<?php
declare(strict_types=1);

namespace LearningMaterials\Materials;

use LearningMaterials\Database\Installer;
use RuntimeException;
use Throwable;

final class Material_Repository {
    public function find(int $material_id): ?Material {
        global $wpdb;

        $table = Installer::materials_table();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $material_id),
            ARRAY_A
        );

        return is_array($row) ? Material::from_row($row) : null;
    }

    /** Yield bounded, display-ordered batches; school ACLs are an external gateway, not a SQL predicate. */
    public function catalog_rows(bool $console, int $now, bool $searching, bool $filter_type = false): iterable {
        global $wpdb;
        $table = Installer::materials_table();
        $columns = 'id,uploaded_by_user_id,created_at,category,tags_json,is_pinned,publication_status,publish_from,publish_until';
        if ($searching) $columns .= ',title,description,original_filename';
        if ($filter_type) $columns .= ',extension,source_url';
        $cursor = null;
        do {
            $where = $console ? '1=1' : $this->available_sql($now);
            if ($cursor !== null) {
                $where .= $wpdb->prepare(' AND (is_pinned,created_at,id) < (%d,%s,%d)', ...$cursor);
            }
            $rows = $wpdb->get_results("SELECT $columns FROM $table WHERE $where ORDER BY is_pinned DESC,created_at DESC,id DESC LIMIT 64", ARRAY_A);
            if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') throw new RuntimeException('자료 목록을 확인하지 못했습니다.');
            $groups = $this->group_ids_map(array_column($rows, 'id'));
            foreach ($rows as $row) {
                $material = Material::from_row($row);
                yield [$material, $groups[$material->id] ?? []];
            }
            if (count($rows) === 64) $cursor = [(int)$row['is_pinned'], $row['created_at'], (int)$row['id']];
        } while (count($rows) === 64);
    }

    /** Hydrate only the selected page, preserving candidate order for cards and activity DTOs. */
    public function selected_rows(array $ids): iterable {
        global $wpdb;
        if (!$ids) return;
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        $table = Installer::materials_table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id IN ($marks)", ...$ids), ARRAY_A);
        if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') throw new RuntimeException('자료 목록을 확인하지 못했습니다.');
        $by_id = array_column($rows, null, 'id');
        $groups = $this->group_ids_map($ids);
        foreach ($ids as $id) {
            if (isset($by_id[$id])) yield [Material::from_row($by_id[$id]), $groups[$id] ?? []];
        }
    }

    private function available_sql(int $now): string {
        global $wpdb;
        $utc = gmdate('Y-m-d H:i:s', $now);
        return $wpdb->prepare("publication_status = 'published' AND (publish_from IS NULL OR publish_from <= %s)
            AND (publish_until IS NULL OR publish_until > %s)", $utc, $utc);
    }

    /** Only public candidates; the caller must still check current sharing and target groups. */
    public function workspace_page(int $after, int $limit, int $now): array {
        global $wpdb;
        $sql = 'SELECT id,title,uploaded_by_user_id,publication_status,publish_from,publish_until FROM '
            . Installer::materials_table() . ' WHERE ' . $this->available_sql($now)
            . $wpdb->prepare(' AND id > %d ORDER BY id LIMIT %d', $after, $limit);
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { throw new RuntimeException('자료 목록을 확인하지 못했습니다.'); }
        return array_map([Material::class, 'from_row'], $rows);
    }

    /**
     * @param callable(Material):bool|null $visible extra per-material check (D-013 sharing scope)
     * @return list<string>
     */
    public function public_titles(array $ids, ?callable $visible = null): array {
        global $wpdb;
        $ids = array_slice(array_unique(array_map('intval', $ids)), 0, 12);
        if (!$ids) { return []; }
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        $sql = 'SELECT m.id,m.title,m.uploaded_by_user_id,m.publication_status,m.publish_from,m.publish_until FROM '.Installer::materials_table()
            ." m WHERE m.id IN ($marks) AND NOT EXISTS (SELECT 1 FROM ".Installer::material_groups_table().' g WHERE g.material_id=m.id)';
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...array_values($ids)), ARRAY_A);
        if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') { throw new \RuntimeException('자료 공개 범위를 확인하지 못했습니다.'); }
        $titles = [];
        foreach ($rows as $row) { $material = Material::from_row($row); if ($material->is_available() && (null === $visible || $visible($material))) { $titles[$material->id] = $material->title; } }
        $ordered = [];
        foreach ($ids as $id) { if (isset($titles[$id])) { $ordered[] = $titles[$id]; } }
        return $ordered;
    }

    /** @return list<string> */
    public function group_ids_for(int $material_id): array {
        global $wpdb;

        $table = Installer::material_groups_table();
        $rows = $wpdb->get_col(
            $wpdb->prepare("SELECT group_id FROM {$table} WHERE material_id = %d ORDER BY id", $material_id)
        );

        if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') { throw new \RuntimeException('자료 공개 범위를 확인하지 못했습니다.'); }
        return array_values(array_map('strval', $rows));
    }

    /** @return array<int, list<string>> */
    public function group_ids_map(array $ids): array {
        global $wpdb;
        if (!$ids) return [];
        $table = Installer::material_groups_table();
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT material_id, group_id FROM {$table} WHERE material_id IN ($marks) ORDER BY id", ...$ids), ARRAY_A);
        if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') { throw new \RuntimeException('자료 공개 범위를 확인하지 못했습니다.'); }
        $map = array();
        foreach (is_array($rows) ? $rows : array() as $row) $map[(int) $row['material_id']][] = (string) $row['group_id'];
        return $map;
    }

    /**
     * @param array{storage_filename:string,original_filename:string,extension:string,mime_type:string,file_size:int} $file
     * @param list<string> $group_ids
     */
    public function create(string $title, string $description, array $file, int $actor_user_id, array $group_ids, ?Material_Settings $settings = null, bool $within_transaction = false): int {
        $insert = function () use ($title, $description, $file, $actor_user_id, $group_ids, $settings): int {
            global $wpdb;

            $now = current_time('mysql', true);
            $inserted = $wpdb->insert(
                Installer::materials_table(),
                array_merge(array(
                    'title' => $title,
                    'description' => $description,
                    'source_url' => $file['source_url'] ?? '',
                    'storage_filename' => $file['storage_filename'],
                    'original_filename' => $file['original_filename'],
                    'extension' => $file['extension'],
                    'mime_type' => $file['mime_type'],
                    'file_size' => $file['file_size'],
                    'uploaded_by_user_id' => $actor_user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ), ($settings ?? new Material_Settings())->row()),
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s')
            );
            if ($inserted === false) {
                throw new RuntimeException(__('학습자료를 저장하지 못했습니다.', 'learning-materials'));
            }
            $material_id = (int) $wpdb->insert_id;
            $this->replace_group_access($material_id, $group_ids);

            return $material_id;
        };
        return $within_transaction ? $insert() : $this->transaction($insert);
    }

    /**
     * @param array{storage_filename:string,original_filename:string,extension:string,mime_type:string,file_size:int}|null $file
     * @param list<string> $group_ids
     */
    public function update(int $material_id, string $title, string $description, ?array $file, array $group_ids, ?Material_Settings $settings = null): void {
        $this->transaction(function () use ($material_id, $title, $description, $file, $group_ids, $settings): void {
            global $wpdb;

            $data = array(
                'title' => $title,
                'description' => $description,
                'updated_at' => current_time('mysql', true),
            );
            $formats = array('%s', '%s', '%s');

            if (null !== $file) {
                $data['source_url'] = $file['source_url'] ?? '';
                $data['storage_filename'] = $file['storage_filename'];
                $data['original_filename'] = $file['original_filename'];
                $data['extension'] = $file['extension'];
                $data['mime_type'] = $file['mime_type'];
                $data['file_size'] = $file['file_size'];
                $formats = array_merge($formats, array('%s', '%s', '%s', '%s', '%s', '%d'));
            }

            if ($settings !== null) {
                $data = array_merge($data, $settings->row());
                $formats = array_merge($formats, array('%s', '%s', '%d', '%s', '%s', '%s'));
            }
            if ($wpdb->update(Installer::materials_table(), $data, array('id' => $material_id), $formats, array('%d')) === false) {
                throw new RuntimeException(__('학습자료를 저장하지 못했습니다.', 'learning-materials'));
            }
            $this->replace_group_access($material_id, $group_ids);
        });
    }

    public function delete(int $material_id): void {
        $this->transaction(function () use ($material_id): void {
            global $wpdb;

            if ($wpdb->delete(Installer::material_groups_table(), array('material_id' => $material_id), array('%d')) === false
                || $wpdb->delete(Installer::materials_table(), array('id' => $material_id), array('%d')) === false) {
                throw new RuntimeException(__('학습자료를 삭제하지 못했습니다.', 'learning-materials'));
            }
        });
    }

    /** @param list<string> $group_ids */
    private function replace_group_access(int $material_id, array $group_ids): void {
        global $wpdb;

        $table = Installer::material_groups_table();
        if ($wpdb->delete($table, array('material_id' => $material_id), array('%d')) === false) {
            throw new RuntimeException(__('자료의 그룹 설정을 저장하지 못했습니다.', 'learning-materials'));
        }
        foreach (array_values(array_unique($group_ids)) as $group_id) {
            if ($wpdb->insert($table, array('material_id' => $material_id, 'group_id' => $group_id), array('%d', '%s')) === false) {
                throw new RuntimeException(__('자료의 그룹 설정을 저장하지 못했습니다.', 'learning-materials'));
            }
        }
    }

    private function transaction(callable $operation): mixed {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException(__('자료 저장을 시작하지 못했습니다.', 'learning-materials'));
        try {
            $result = $operation();
            if ($wpdb->query('COMMIT') === false) throw new RuntimeException(__('자료 저장을 완료하지 못했습니다.', 'learning-materials'));
            return $result;
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }
}
