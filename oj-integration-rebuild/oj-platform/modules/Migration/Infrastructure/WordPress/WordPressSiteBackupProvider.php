<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

final class WordPressSiteBackupProvider
{
    private const PLUGIN = 'wpvivid-backuprestore/wpvivid-backuprestore.php';
    private const VERIFIED_VERSION = '0.9.140';

    /**
     * Read-only handoff for the site mode. A ready provider is not a verified backup.
     * @return array{state:string, message:string, backup_url:?string, restore_url:?string, setup_url:?string}
     */
    public static function status(): array
    {
        if (! function_exists('current_user_can') || ! function_exists('admin_url')
            || ! defined('ABSPATH') || ! current_user_can('manage_options') || ! current_user_can('administrator')) {
            return self::result('forbidden', 'WordPress 사이트 관리자만 백업과 복원 화면을 열 수 있습니다.');
        }
        if (is_multisite()) {
            return self::result('unsupported', '이 연결은 WordPress 단일 사이트의 WPvivid 무료판만 지원합니다.');
        }

        if (! function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (is_plugin_active('wpvivid-backup-pro/wpvivid-backup-pro.php')) {
            return self::result('unsupported', 'WPvivid Pro의 백업 관리자는 WordPress 관리자 메뉴에서 직접 여세요.');
        }
        if (! is_plugin_active(self::PLUGIN)) {
            if (isset(get_plugins()[self::PLUGIN])) {
                return self::result('inactive', 'WPvivid Backup이 비활성 상태입니다.',
                    setup: current_user_can('activate_plugins') ? admin_url('plugins.php') : null);
            }
            return self::result('missing', '전체 사이트 경로를 사용하려면 선택 플러그인 WPvivid Backup이 필요합니다.',
                setup: current_user_can('install_plugins') ? admin_url('plugin-install.php?s=wpvivid-backuprestore&tab=search&type=term') : null);
        }

        if (! defined('WPVIVID_PLUGIN_VERSION') || ! defined('WPVIVID_PLUGIN_SLUG') || WPVIVID_PLUGIN_SLUG !== 'WPvivid'
            || version_compare(WPVIVID_PLUGIN_VERSION, self::VERIFIED_VERSION, '<')) {
            return self::result('unavailable', 'WPvivid 무료판의 로드 상태와 업데이트를 확인하세요.',
                setup: current_user_can('activate_plugins') ? admin_url('plugins.php') : null);
        }

        // Backup, Upload and Restore are controls on the same provider page, not action URLs.
        return self::result('ready', 'DB와 파일을 함께 선택하세요. WP 접두사가 다른 OJ 테이블과 서버 설정은 별도 백업이 필요합니다.',
            page: admin_url('admin.php?page=WPvivid'));
    }

    private static function result(string $state, string $message, ?string $page = null, ?string $setup = null): array
    {
        return ['state' => $state, 'message' => $message, 'backup_url' => $page, 'restore_url' => $page, 'setup_url' => $setup];
    }
}
