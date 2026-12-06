<?php
declare(strict_types=1);
namespace OjOsLab\Support;
use OjOsLab\Storage\Installer;
final class Settings
{
    public static function register(): void
    {
        // Settings live in the OJ console (운영체제 실습 › 설정); there is no wp-admin settings screen.
        add_action('admin_post_oj_os_lab_save_settings', [self::class, 'save']);
        add_filter('plugin_action_links_' . plugin_basename(OJ_OS_LAB_FILE), static function (array $links): array { if (!self::canManage()) { return $links; } array_unshift($links, '<a href="' . esc_url(self::url()) . '">설정</a>'); return $links; });
        add_action('admin_init', static function (): void {
            register_setting('oj_os_lab', 'oj_os_lab_retention_days', ['type' => 'integer', 'default' => 0, 'sanitize_callback' => static fn ($v) => max(0, min(3650, (int) $v))]);
            register_setting('oj_os_lab', 'oj_os_lab_delete_on_uninstall', ['type' => 'boolean', 'default' => false, 'sanitize_callback' => static fn ($v) => (bool) $v]);
            register_setting('oj_os_lab', 'oj_os_lab_project_limit', ['type' => 'integer', 'default' => 20, 'sanitize_callback' => static fn ($v) => max(1, min(100, (int) $v))]);
            register_setting('oj_os_lab', 'oj_os_lab_project_bytes', ['type' => 'integer', 'default' => 2097152, 'sanitize_callback' => static fn ($v) => max(32768, min(2097152, (int) $v))]);
        });
        add_filter('site_status_tests', static function (array $tests): array { $tests['direct']['oj_os_lab'] = ['label' => '운영체제 실습 저장소', 'test' => [self::class, 'health']]; return $tests; });
        foreach (['oj_os_lab_retention_days', 'oj_os_lab_delete_on_uninstall', 'oj_os_lab_project_limit', 'oj_os_lab_project_bytes'] as $option) { add_action('update_option_' . $option, static function (): void { \OjOsLab\Core\Plugin::audit('settings'); }, 10, 0); }
    }
    /** Site policy values (D-013: one per site, logged on save). @return array{retention_days: int, project_limit: int, project_bytes: int, delete_on_uninstall: bool} */
    public static function policy(): array { return ['retention_days' => self::retention(), 'project_limit' => self::limit(), 'project_bytes' => self::bytes(), 'delete_on_uninstall' => (bool) get_option('oj_os_lab_delete_on_uninstall', false)]; }
    public static function retention(): int { return max(0, min(3650, (int) get_option('oj_os_lab_retention_days', 0))); }
    public static function limit(): int { return max(1, min(100, (int) get_option('oj_os_lab_project_limit', 20))); }
    public static function bytes(): int { return max(32768, min(2097152, (int) get_option('oj_os_lab_project_bytes', 2097152))); }
    public static function health(): array
    {
        $ok = get_option('oj_os_lab_schema', '') === '1';
        return ['label' => $ok ? '운영체제 실습 저장소가 준비되었습니다.' : '운영체제 실습 저장소 준비가 필요합니다.', 'status' => $ok ? 'good' : 'critical', 'badge' => ['label' => 'OJ OS Lab', 'color' => 'blue'], 'description' => '<p>운영체제 계산은 브라우저에서 수행하며 별도 Linux 실습 서버는 필요하지 않습니다.</p>', 'actions' => '', 'test' => 'oj_os_lab'];
    }
    public const PATH = '/oj-console/addons/oj-os-lab/settings';
    public static function url(array $args = []): string { return add_query_arg($args, home_url(self::PATH)); }
    public static function canManage(): bool
    {
        return is_user_logged_in() && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class) && current_user_can(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(\OjOsLab\Addon\Registration::SETTINGS));
    }
    public static function save(): void
    {
        if (!self::canManage()) { wp_die('운영체제 실습 설정 권한이 없습니다.', '', ['response' => 403]); }
        check_admin_referer('oj_os_lab_save_settings');
        $before = self::policy();
        $value = static fn (string $name, int $fallback): int => isset($_POST[$name]) ? (int) $_POST[$name] : $fallback;
        update_option('oj_os_lab_retention_days', max(0, min(3650, $value('oj_os_lab_retention_days', 0))));
        update_option('oj_os_lab_project_limit', max(1, min(100, $value('oj_os_lab_project_limit', 20))));
        update_option('oj_os_lab_project_bytes', max(32768, min(2097152, $value('oj_os_lab_project_bytes', 2097152))));
        update_option('oj_os_lab_delete_on_uninstall', !empty($_POST['oj_os_lab_delete_on_uninstall']));
        \OjOsLab\Core\Plugin::recordSiteChanges($before, self::policy(), ['retention_days' => '운영체제 실습 서버 프로젝트 보관 일수', 'project_limit' => '운영체제 실습 사용자당 서버 프로젝트 수', 'project_bytes' => '운영체제 실습 프로젝트 최대 바이트', 'delete_on_uninstall' => '운영체제 실습 삭제 시 데이터 삭제']);
        wp_safe_redirect(self::url(['saved' => '1'])); exit;
    }
    /** Body of the console settings page (운영체제 실습 › 설정). */
    public static function form(bool $saved): string
    {
        $html = $saved ? '<div class="ojp-notice ojp-notice--success" role="status" data-ojp-flash><strong>설정을 저장했습니다</strong></div>' : '';
        $html .= '<p>32개 실습과 틱 단위 운영체제 모델을 브라우저에서 실행합니다. 별도 Linux 실습 서버는 필요하지 않습니다. 역할·권한에서 학생에게 운영체제 실습 참여, 교사에게 운영체제 실습 교사 권한을 배정하세요.</p>';
        $html .= '<form class="ojp-form-stack ojp-workspace__main" data-ojp-native-form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="oj_os_lab_save_settings">' . wp_nonce_field('oj_os_lab_save_settings', '_wpnonce', true, false);
        $html .= '<section class="ojp-workspace__section"><h2 class="ojp-workspace__section-heading">프로젝트 보관·용량</h2>';
        $html .= '<div class="ojp-field"><label for="ojos-retention">서버 프로젝트 보관 일수 (0은 무기한, 최대 3650)</label><input class="ojp-input" id="ojos-retention" type="number" min="0" max="3650" name="oj_os_lab_retention_days" value="' . esc_attr((string) self::retention()) . '"><p class="ojp-field-help">보관 기간이 지난 서버 기록은 매일 최대 500개씩 정리합니다. 브라우저 초안은 실습 화면의 로컬 초안 삭제로 별도 정리합니다.</p></div>';
        $html .= '<div class="ojp-field"><label for="ojos-limit">사용자당 서버 프로젝트 수 (1~100)</label><input class="ojp-input" id="ojos-limit" type="number" min="1" max="100" name="oj_os_lab_project_limit" value="' . esc_attr((string) self::limit()) . '"></div>';
        $html .= '<div class="ojp-field"><label for="ojos-bytes">프로젝트 최대 바이트 (32768~2097152)</label><input class="ojp-input" id="ojos-bytes" type="number" min="32768" max="2097152" name="oj_os_lab_project_bytes" value="' . esc_attr((string) self::bytes()) . '"></div>';
        $html .= '</section><section class="ojp-workspace__section"><h2 class="ojp-workspace__section-heading">사이트 삭제 정책</h2><label class="ojp-toggle-row"><input type="checkbox" name="oj_os_lab_delete_on_uninstall" value="1" ' . checked((bool) get_option('oj_os_lab_delete_on_uninstall', false), true, false) . '> <span>플러그인 삭제 시 이 사이트의 서버 프로젝트와 설정도 삭제</span></label>';
        $html .= '<p class="ojp-field-help">사이트 전체에 한 번 적용되는 운영 정책입니다.' . (\OjOsLab\Core\Plugin::schools() !== null ? ' 저장하면 운영 › 변경 기록에 남고 다른 사이트 관리자에게 알림이 갑니다.' : '') . '</p>';
        $html .= '</section><footer class="ojp-workspace__footer"><a class="ojp-button ojp-button--plain" href="' . esc_url(home_url('/oj-console/addons/oj-os-lab')) . '">취소</a><button type="submit" class="ojp-button ojp-button--primary">저장</button></footer></form>';
        return $html;
    }
}
