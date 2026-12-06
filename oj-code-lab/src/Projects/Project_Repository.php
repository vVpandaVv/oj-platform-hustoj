<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Database\Installer;
use WP_Error;

/**
 * Templates (kind=template) and assigned projects (kind=assignment).
 *
 * An assignment is a frozen copy of a template bound to one class or group;
 * after publishing only its title, summary and submission settings change.
 * List queries never read the starter or solution notebooks.
 */
final class Project_Repository {
    private const LIST_COLUMNS = 'id, uuid, kind, source_id, sample_key, owner_user_id, context_type, context_id, context_label, visibility, status, title, summary, brief, rubric, settings, revision, created_at, updated_at, published_at';

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|WP_Error
     */
    public static function create(array $data): array|WP_Error {
        $managed=$data['kind']==='assignment'&&\OjCodeLab\Addon\Participation::gateway()!==null;
        if($managed){
            global $wpdb;
            $data['settings']['participationRequired']=true;
            if($wpdb->query('START TRANSACTION')===false)return self::failure();
            try{
                $uuid=self::insert($data);if(is_wp_error($uuid)){$wpdb->query('ROLLBACK');return $uuid;}
                $project=self::find($uuid);if(!is_array($project)){$wpdb->query('ROLLBACK');return is_wp_error($project)?$project:self::failure();}
                \OjCodeLab\Addon\Participation::pin($project,(int)$data['ownerUserId']);
                if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Commit failed.');
                return $project;
            }catch(\Throwable $e){$wpdb->query('ROLLBACK');return \OjCodeLab\Addon\Participation::error($e);}
        }
        $uuid = self::insert($data);
        if (is_wp_error($uuid)) {
            return $uuid;
        }
        $project = self::find($uuid);
        return null === $project ? self::failure() : $project;
    }

    /**
     * Inserts a project and returns its public id without reading it back.
     *
     * @param array<string, mixed> $data
     */
    public static function insert(array $data): string|WP_Error {
        global $wpdb;
        $now = current_time('mysql');
        $uuid = wp_generate_uuid4();
        $row = array(
            'uuid' => $uuid,
            'kind' => $data['kind'],
            'source_id' => $data['sourceId'] ?? null,
            'sample_key' => $data['sampleKey'] ?? null,
            'owner_user_id' => (int) $data['ownerUserId'],
            'context_type' => $data['contextType'] ?? null,
            'context_id' => $data['contextId'] ?? null,
            'context_label' => $data['contextLabel'] ?? null,
            'visibility' => $data['visibility'] ?? 'private',
            'status' => $data['status'],
            'title' => $data['title'],
            'summary' => $data['summary'] ?? '',
            'brief' => (string) wp_json_encode($data['brief']),
            'starter' => (string) wp_json_encode($data['starter']),
            'rubric' => (string) wp_json_encode($data['rubric']),
            'solution' => (string) wp_json_encode($data['solution']),
            'settings' => (string) wp_json_encode($data['settings']),
            'revision' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'published_at' => 'assignment' === $data['kind'] ? $now : null,
        );
        if (false === $wpdb->insert(Installer::projects_table(), $row)) {
            return self::failure();
        }
        return $uuid;
    }

    /** @return array<string, mixed>|null|WP_Error */
    public static function find(string $uuid): array|null|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT ' . self::LIST_COLUMNS . ", starter, solution FROM {$table} WHERE uuid = %s", $uuid), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row, true);
    }

    /** @return array<string, mixed>|null|WP_Error The bundled sample template with this key. */
    public static function find_sample(string $key): array|null|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE sample_key = %s AND visibility = 'sample' ORDER BY id ASC LIMIT 1", $key), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row, true);
    }

    /** @return array<string, mixed>|null|WP_Error */
    public static function find_by_id(int $id): array|null|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row, true);
    }

    /**
     * Templates visible to a teacher: their own, site-shared and samples.
     *
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function templates_for(int $user_id, bool $include_archived, bool $only_archived = false): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $status = $only_archived ? " AND status = 'archived'" : ($include_archived ? '' : " AND status <> 'archived'");
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::LIST_COLUMNS . " FROM {$table} WHERE kind = 'template' AND (owner_user_id = %d OR visibility IN ('site', 'sample')){$status} ORDER BY visibility = 'sample', updated_at DESC LIMIT 300",
            $user_id
        ), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(static fn (array $row): array => self::decode($row, false), $rows);
    }

    /**
     * Templates by internal id (D-013: registered templates another teacher
     * shared with this school or site). Callers still check can_view_template.
     *
     * @param list<int> $internal_ids
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function templates_by_ids(array $internal_ids, bool $include_archived, bool $only_archived = false): array|WP_Error {
        $internal_ids = array_values(array_unique(array_filter(array_map('intval', $internal_ids), static fn (int $id): bool => $id > 0)));
        if (array() === $internal_ids) {
            return array();
        }
        global $wpdb;
        $table = Installer::projects_table();
        $status = $only_archived ? " AND status = 'archived'" : ($include_archived ? '' : " AND status <> 'archived'");
        $marks = implode(',', array_fill(0, count(array_slice($internal_ids, 0, 300)), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::LIST_COLUMNS . " FROM {$table} WHERE kind = 'template' AND id IN ({$marks}){$status} ORDER BY updated_at DESC LIMIT 300",
            ...array_slice($internal_ids, 0, 300)
        ), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(static fn (array $row): array => self::decode($row, false), $rows);
    }

    /**
     * Assignments for the given class/group contexts.
     *
     * @param list<array{type: string, id: string}> $contexts
     * @param list<string> $statuses
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function publication_scopes(array $ids): array|WP_Error {
        if (!$ids || count($ids)>100) { return self::failure(); }
        global $wpdb;$table=Installer::projects_table();$marks=implode(',',array_fill(0,count($ids),'%s'));
        $rows=$wpdb->get_results($wpdb->prepare("SELECT uuid,context_type,context_id FROM {$table} WHERE kind='assignment' AND status='published' AND uuid IN ({$marks}) LIMIT 100",$ids),ARRAY_A);
        return is_array($rows)&&$wpdb->last_error===''?$rows:self::failure();
    }

    public static function assignments_for_contexts(array $contexts, array $statuses): array|WP_Error {
        if (array() === $contexts || array() === $statuses) {
            return array();
        }
        global $wpdb;
        $table = Installer::projects_table();
        $pairs = array();
        $args = array();
        foreach (array_slice($contexts, 0, 200) as $context) {
            $pairs[] = '(context_type = %s AND context_id = %s)';
            $args[] = $context['type'];
            $args[] = $context['id'];
        }
        $status_in = implode(',', array_fill(0, count($statuses), '%s'));
        $args = array_merge($args, $statuses);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::LIST_COLUMNS . " FROM {$table} WHERE kind = 'assignment' AND (" . implode(' OR ', $pairs) . ") AND status IN ({$status_in}) ORDER BY published_at DESC LIMIT 300",
            $args
        ), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(static fn (array $row): array => self::decode($row, false), $rows);
    }

    /** Narrow inventory, not the capped global list. An unlinked assignment stands alone. */
    public static function deployments(array $anchor): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $source = $anchor['kind'] === 'template' ? $anchor['internalId'] : $anchor['sourceId'];
        $match = $source ? 'source_id' : 'id';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,uuid,title,status,context_type,context_id,context_label,settings,published_at,revision FROM {$table}
             WHERE kind='assignment' AND {$match}=%d AND status IN ('published','archived')
             ORDER BY published_at DESC,id DESC", $source ?: $anchor['internalId']
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { return self::failure(); }
        return array_map(static fn(array $r): array => [
            'internalId'=>(int)$r['id'], 'kind'=>'assignment', 'id'=>$r['uuid'], 'title'=>$r['title'], 'status'=>$r['status'],
            'context'=>['type'=>$r['context_type'], 'id'=>(string)$r['context_id'], 'label'=>(string)$r['context_label']],
            // D-017: schedule for the deployment table (due time only, never notebooks).
            'dueAt'=>(json_decode((string) $r['settings'], true)['dueAt'] ?? null), 'publishedAt'=>$r['published_at'], 'revision'=>(int) $r['revision'],
        ], $rows);
    }

    /**
     * Distinct contexts that have a published assignment (learner fallback lookup).
     *
     * @return list<array{type: string, id: string}>|WP_Error
     */
    public static function published_contexts(): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $rows = $wpdb->get_results("SELECT DISTINCT context_type, context_id FROM {$table} WHERE kind = 'assignment' AND status = 'published' LIMIT 200", ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(static fn (array $row): array => array('type' => (string) $row['context_type'], 'id' => (string) $row['context_id']), $rows);
    }

    /**
     * Compare-and-set update of selected columns.
     *
     * @param array<string, mixed> $fields Column => already-normalized value.
     * @return array<string, mixed>|WP_Error
     */
    public static function update(string $uuid, int $expected_revision, array $fields): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $sets = array();
        $args = array();
        foreach ($fields as $column => $value) {
            if (! in_array($column, array('title', 'summary', 'brief', 'starter', 'rubric', 'solution', 'settings', 'visibility', 'status', 'context_type', 'context_id', 'context_label'), true)) {
                continue;
            }
            $sets[] = "{$column} = %s";
            $args[] = is_array($value) ? (string) wp_json_encode($value) : (string) $value;
        }
        $sets[] = 'updated_at = %s';
        $args[] = current_time('mysql');
        $args[] = $uuid;
        $args[] = $expected_revision;
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET " . implode(', ', $sets) . ', revision = revision + 1 WHERE uuid = %s AND revision = %d',
            $args
        ));
        if (false === $result) {
            return self::failure();
        }
        if (0 === $result) {
            return new WP_Error('oj_code_lab_project_conflict', '다른 화면에서 프로젝트가 바뀌었습니다. 다시 불러온 뒤 수정해 주세요.', array('status' => 409));
        }
        $project = self::find($uuid);
        return null === $project ? self::failure() : $project;
    }

    /** @return list<string>|WP_Error */
    public static function sample_keys(): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $keys = $wpdb->get_col("SELECT sample_key FROM {$table} WHERE sample_key IS NOT NULL");
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map('strval', $keys);
    }

    /** Authored templates stay shared after an account is erased; only the owner link is removed. */
    public static function unlink_owner(int $user_id): int|false {
        global $wpdb;
        return $wpdb->update(Installer::projects_table(), array('owner_user_id' => 0), array('owner_user_id' => $user_id), array('%d'), array('%d'));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function decode(array $row, bool $full): array {
        $json = static function (mixed $value, mixed $fallback): mixed {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            return is_array($decoded) ? $decoded : $fallback;
        };
        $project = array(
            'internalId' => (int) $row['id'],
            'id' => (string) $row['uuid'],
            'kind' => (string) $row['kind'],
            'sourceId' => null === $row['source_id'] ? null : (int) $row['source_id'],
            'sampleKey' => $row['sample_key'] ?? null,
            'ownerUserId' => (int) $row['owner_user_id'],
            'context' => null === $row['context_type'] ? null : array('type' => (string) $row['context_type'], 'id' => (string) $row['context_id'], 'label' => (string) ($row['context_label'] ?? '')),
            'visibility' => (string) $row['visibility'],
            'status' => (string) $row['status'],
            'title' => (string) $row['title'],
            'summary' => (string) $row['summary'],
            'brief' => $json($row['brief'] ?? null, array()),
            'rubric' => $json($row['rubric'] ?? null, array('mode' => 'points', 'maxPoints' => 100)),
            'settings' => $json($row['settings'] ?? null, array()),
            'revision' => (int) $row['revision'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'publishedAt' => $row['published_at'],
        );
        if ($full) {
            $project['starter'] = $json($row['starter'] ?? null, array());
            $project['solution'] = $json($row['solution'] ?? null, array());
        }
        return $project;
    }

    private static function failure(): WP_Error {
        return new WP_Error('oj_code_lab_project_failed', '프로젝트를 처리하지 못했습니다. 잠시 뒤 다시 시도해 주세요.', array('status' => 500));
    }
}
