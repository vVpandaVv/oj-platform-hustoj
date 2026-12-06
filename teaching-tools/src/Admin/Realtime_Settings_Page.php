<?php
declare(strict_types=1);

namespace TeachingTools\Admin;

use TeachingTools\Addon\Oj_Platform_Registration;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Support\Capabilities;
use TeachingTools\Support\Realtime_Settings;

final class Realtime_Settings_Page {
    public static function register(): void {
        add_action('admin_post_teaching_tools_realtime_save', array(__CLASS__, 'save'));
        add_filter('plugin_action_links_' . plugin_basename(TEACHING_TOOLS_FILE), array(__CLASS__, 'action_links'));
    }

    /** @param array<string, string> $links */
    public static function action_links(array $links): array {
        array_unshift($links, '<a href="' . esc_url(self::console_url()) . '">' . esc_html__('실시간 설정', 'teaching-tools') . '</a>');

        return $links;
    }

    /** @param array<string, string> $args */
    public static function console_url(array $args = array()): string {
        return add_query_arg($args, home_url(Oj_Platform_Registration::SETTINGS_PATH));
    }

    /**
     * Site policy as stored (one per site, D-013). The secret is compared only
     * to tell whether it changed; it is never written to the change log.
     *
     * @return array{realtime: array{enabled: bool, public_url: string}, secret: string, retention_days: int, active_session_hours: int}
     */
    public static function policy(): array {
        $realtime = Realtime_Settings::all();

        return array(
            'realtime' => array('enabled' => $realtime['enabled'], 'public_url' => $realtime['public_url']),
            'secret' => $realtime['secret'],
            'retention_days' => max(1, min(365, (int) get_option('teaching_tools_retention_days', 30))),
            'active_session_hours' => max(1, min(168, (int) get_option('teaching_tools_active_session_hours', 12))),
        );
    }

    /**
     * Records each changed site-policy value in 운영 › 변경 기록 (Addon API
     * 1.14); other site admins are notified. Older platforms: nothing.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function record_changes(array $before, array $after): void {
        $schools = Runtime_Bridge::schools();
        $actor = (int) get_current_user_id();
        if (null === $schools || $actor < 1) {
            return;
        }
        $labels = array(
            'realtime' => array('교실 도구 실시간 서버', false),
            'secret' => array('교실 도구 실시간 서버 인증키', true),
            'retention_days' => array('교실 도구 종료 세션 보관 기간(일)', false),
            'active_session_hours' => array('교실 도구 진행 세션 유지 시간(시간)', false),
        );
        foreach ($labels as $key => [$label, $sensitive]) {
            if (($before[$key] ?? null) === ($after[$key] ?? null)) {
                continue;
            }
            try {
                $schools->recordSiteChange(
                    $actor,
                    'realtime' === $key ? 'realtime' : ('secret' === $key ? 'realtime.secret' : $key),
                    $label,
                    $sensitive ? null : $before[$key],
                    $sensitive ? null : $after[$key],
                    $sensitive
                );
            } catch (\Throwable $error) {
                error_log('[Teaching Tools] change log: ' . $error->getMessage());
            }
        }
    }

    public static function save(): void {
        if (! Capabilities::can_manage_settings()) {
            wp_die(esc_html__('교실 도구 설정 권한이 없습니다.', 'teaching-tools'), '', array('response' => 403));
        }

        check_admin_referer('teaching_tools_realtime_save');
        $before = self::policy();
        $values = array(
            'enabled' => ! empty($_POST['enabled']),
            'public_url' => isset($_POST['public_url'])
                ? sanitize_text_field(wp_unslash($_POST['public_url']))
                : '',
        );
        if (! empty($_POST['new_secret'])) {
            $values['secret'] = Realtime_Settings::new_secret();
        }
        Realtime_Settings::save($values);
        update_option('teaching_tools_retention_days', max(1, min(365, absint($_POST['retention_days'] ?? 30))));
        update_option('teaching_tools_active_session_hours', max(1, min(168, absint($_POST['active_session_hours'] ?? 12))));
        self::record_changes($before, self::policy());

        wp_safe_redirect(self::console_url(array('saved' => '1')));
        exit;
    }
}
