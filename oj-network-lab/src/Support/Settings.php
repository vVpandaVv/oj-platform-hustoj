<?php
declare(strict_types=1);
namespace OjNetworkLab\Support;
use OjNetworkLab\Storage\Installer;
final class Settings
{
    public static function register(): void
    {
        // Settings live in the OJ console (네트워크 실습 › 설정); there is no wp-admin settings screen.
        add_action('admin_post_oj_network_lab_save_settings', [self::class, 'save']);
        add_filter('plugin_action_links_' . plugin_basename(OJ_NETWORK_LAB_FILE), static function (array $links): array { if (!self::canManage()) { return $links; } array_unshift($links, '<a href="' . esc_url(self::url()) . '">설정</a>'); return $links; });
        add_action('admin_init', static function (): void {
            register_setting('oj_network_lab', 'oj_network_lab_retention_days', ['type' => 'integer', 'default' => 0, 'sanitize_callback' => static fn ($v) => max(0, min(3650, (int) $v))]);
            register_setting('oj_network_lab', 'oj_network_lab_delete_on_uninstall', ['type' => 'boolean', 'default' => false, 'sanitize_callback' => static fn ($v) => (bool) $v]);
        });
        add_filter('site_status_tests', static function (array $tests): array { $tests['direct']['oj_network_lab'] = ['label' => '네트워크 실습 저장소', 'test' => [self::class, 'health']]; return $tests; });
        foreach (['oj_network_lab_retention_days', 'oj_network_lab_delete_on_uninstall'] as $option) { add_action('update_option_' . $option, static function (): void { \OjNetworkLab\Core\Plugin::audit('settings'); }, 10, 0); }
    }
    /** Site policy values (D-013: one per site, logged on save). @return array{retention_days: int, delete_on_uninstall: bool} */
    public static function policy(): array { return ['retention_days' => self::retention(), 'delete_on_uninstall' => (bool) get_option('oj_network_lab_delete_on_uninstall', false)]; }
    public static function retention(): int { return max(0, min(3650, (int) get_option('oj_network_lab_retention_days', 0))); }
    public static function health(): array
    {
        $ok = get_option('oj_network_lab_schema', '') === '1';
        return ['label' => $ok ? '네트워크 실습 저장소가 준비되었습니다.' : '네트워크 실습 저장소 준비가 필요합니다.', 'status' => $ok ? 'good' : 'critical', 'badge' => ['label' => 'OJ Network Lab', 'color' => 'blue'], 'description' => '<p>패킷 계산은 브라우저에서 수행하며 별도 Linux 실습 서버는 필요하지 않습니다.</p>', 'actions' => '', 'test' => 'oj_network_lab'];
    }
    public const PATH = '/oj-console/addons/oj-network-lab/settings';
    public static function url(array $args = []): string { return add_query_arg($args, home_url(self::PATH)); }
    public static function canManage(): bool
    {
        return is_user_logged_in() && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class) && current_user_can(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(\OjNetworkLab\Addon\Registration::SETTINGS));
    }
    public static function save(): void
    {
        if (!self::canManage()) { wp_die('네트워크 실습 설정 권한이 없습니다.', '', ['response' => 403]); }
        check_admin_referer('oj_network_lab_save_settings');
        $before = self::policy();
        update_option('oj_network_lab_retention_days', max(0, min(3650, isset($_POST['oj_network_lab_retention_days']) ? (int) $_POST['oj_network_lab_retention_days'] : 0)));
        update_option('oj_network_lab_delete_on_uninstall', !empty($_POST['oj_network_lab_delete_on_uninstall']));
        \OjNetworkLab\Core\Plugin::recordSiteChanges($before, self::policy(), ['retention_days' => '네트워크 실습 서버 프로젝트 보관 일수', 'delete_on_uninstall' => '네트워크 실습 삭제 시 데이터 삭제']);
        wp_safe_redirect(self::url(['saved' => '1'])); exit;
    }
    /** Body of the console settings page (네트워크 실습 › 설정). */
    public static function form(bool $saved): string
    {
        $html = $saved ? '<div class="ojp-notice ojp-notice--success" role="status" data-ojp-flash><strong>설정을 저장했습니다</strong></div>' : '';
        $html .= '<p>별도 실습 서버 없이 브라우저에서 실행합니다. 계정당 서버 프로젝트 20개, 장비 20개, 링크 40개입니다. 역할·권한에서 학생에게 네트워크 실습 참여 권한을 배정하세요.</p>';
        $html .= '<form class="ojp-form-stack ojp-workspace__body" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="oj_network_lab_save_settings">' . wp_nonce_field('oj_network_lab_save_settings', '_wpnonce', true, false).'<section class="ojp-workspace__section"><h2 class="ojp-workspace__section-heading">서버 보관 정책</h2>';
        $html .= '<div class="ojp-field"><label for="ojnl-retention">서버 프로젝트 보관 일수 (0은 무기한, 최대 3650)</label><input class="ojp-input" id="ojnl-retention" type="number" min="0" max="3650" name="oj_network_lab_retention_days" value="' . esc_attr((string) self::retention()) . '"><p class="ojp-field-help">보관 기간이 지난 서버 기록은 매일 최대 500개씩 정리합니다. 브라우저 초안은 실습 화면의 로컬 초안 삭제로 별도 정리합니다.</p></div>';
        $html .= '</section><section class="ojp-workspace__section"><h2 class="ojp-workspace__section-heading">플러그인 삭제</h2><label class="ojp-toggle-row"><input type="checkbox" name="oj_network_lab_delete_on_uninstall" value="1" ' . checked((bool) get_option('oj_network_lab_delete_on_uninstall', false), true, false) . '> <span>플러그인 삭제 시 이 사이트의 서버 프로젝트와 설정도 삭제</span></label>';
        $html .= '<p class="ojp-field-help">사이트 전체에 한 번 적용되는 운영 정책입니다.' . (\OjNetworkLab\Core\Plugin::schools() !== null ? ' 저장하면 운영 › 변경 기록에 남고 다른 사이트 관리자에게 알림이 갑니다.' : '') . '</p>';
        $html .= '</section><footer class="ojp-workspace__footer ojp-workspace__actions"><button type="reset" class="ojp-button">변경 취소</button><button type="submit" class="ojp-button ojp-button--primary">설정 저장</button></footer></form>';
        return $html;
    }
}
