<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use mysqli;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;
use Throwable;

final class AiDashboardBackupBinding
{
    private const PIN = 'OJ_AI_DASHBOARD_BACKUP_PIN';
    private const UNVERIFIED = 'AI 대시보드 설치 원장과 최초 설정 기록을 확인할 수 없습니다. 개별 백업·복구를 중단합니다.';

    /** Recheck inside each AI snapshot transaction. The approved digest can also bind the archive and restore plan. */
    public static function assertBound(mysqli $db, string $installationId, string $sitePrefix, bool $lock = false): string
    {
        $pin = defined(self::PIN) ? constant(self::PIN) : null;
        if (!is_string($pin) || !preg_match('/^v1:[a-f0-9]{64}$/D', $pin)) {
            throw new DomainException('AI 대시보드 백업 승인이 없습니다. 설치 안내에 따라 소유권을 별도로 확인한 뒤 wp-config.php에 OJ_AI_DASHBOARD_BACKUP_PIN을 지정하세요.');
        }
        if (!hash_equals($pin, self::fingerprint($db, $installationId, $sitePrefix, $lock))) {
            throw new DomainException('AI 대시보드 백업 승인값이 현재 설치와 다릅니다. 자료의 출처를 다시 확인하기 전에는 승인값을 교체하지 마세요.');
        }
        return $pin;
    }

    /** Read-only operator tool. Never register the returned candidate as a default or write it to an option. */
    public static function pinForReview(mysqli $db, string $installationId, string $sitePrefix): string
    {
        return self::fingerprint($db, $installationId, $sitePrefix, false);
    }

    private static function fingerprint(mysqli $db, string $installationId, string $sitePrefix, bool $lock): string
    {
        global $wpdb;
        if (!function_exists('is_multisite') || is_multisite() || !defined('DB_HOST') || !defined('DB_NAME')
            || DB_HOST === '' || DB_NAME === '' || !is_object($wpdb) || $wpdb->dbh !== $db || $wpdb->prefix !== $sitePrefix
            || !preg_match('/^[a-zA-Z0-9_]*$/D', $sitePrefix) || !preg_match('/^[a-f0-9]{32}$/D', $installationId)) {
            throw new DomainException('단일 WordPress 사이트와 현재 OJ 설치의 DB 연결을 확인하세요.');
        }
        try {
            $catalog = new Schema_Catalog();
            $suffix = $lock ? ' FOR UPDATE' : '';
            $rows = $db->query("SELECT DATABASE() AS db_name, id, created_at_utc, addon_id, owner_marker, schema_version, schema_fingerprint, state
                FROM oj_ai_installations WHERE addon_id = 'oj-ai-dashboard' LIMIT 2" . $suffix)->fetch_all(MYSQLI_ASSOC);
            $row = $rows[0] ?? [];
            if (count($rows) !== 1 || $row['db_name'] !== DB_NAME || $row['addon_id'] !== Schema_Catalog::ADDON_ID
                || $row['owner_marker'] !== $catalog->owner_marker() || $row['schema_version'] !== Schema_Catalog::SCHEMA_VERSION
                || $row['schema_fingerprint'] !== $catalog->fingerprint() || !in_array($row['state'], ['registration_pending', 'runtime_ready'], true)
                || !preg_match('/^[1-9][0-9]*$/D', (string)$row['id'])
                || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', (string)$row['created_at_utc'])) {
                throw new DomainException(self::UNVERIFIED);
            }
            // The first seed audit public ID is generated from random bytes, unlike the universal schema marker.
            $seed = $db->query("SELECT public_id FROM oj_ai_audit_events
                WHERE action_key = 'assessment_configuration.seeded' AND object_type = 'assessment_configuration'
                ORDER BY id ASC LIMIT 1" . $suffix)->fetch_row();
            if (!is_string($seed[0] ?? null) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $seed[0])) {
                throw new DomainException(self::UNVERIFIED);
            }
            return 'v1:' . hash('sha256', json_encode([
                'oj-ai-dashboard-backup-binding-v1', $installationId, DB_HOST, $row['db_name'], $sitePrefix,
                (string)$row['id'], $row['created_at_utc'], $row['owner_marker'], $row['schema_fingerprint'], $seed[0],
            ], JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new DomainException(self::UNVERIFIED);
        }
    }
}
