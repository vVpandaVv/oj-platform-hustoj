<?php
declare(strict_types=1);
namespace OjPrimm\Support;

final class Settings
{
    /** D-012 operator capability (PRIMM 관리): settings and site-wide generation work. Granted only on the addon permission screen. */
    public const CAPABILITY = 'oj_primm_settings';
    public const CONSOLE_PATH = '/oj-console/addons/oj-primm/settings';

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'registerOptions']);
        add_action('admin_post_oj_primm_save_settings', [self::class, 'save']);
        add_action('updated_option', [self::class, 'updated'], 10, 3);
        add_action('added_option', [self::class, 'added'], 10, 2);
    }
    public static function canManage(): bool
    {
        return is_user_logged_in() && self::canOperate();
    }
    public static function canOperate(?int $userId = null): bool
    {
        if (! class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)) { return false; }
        $key = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(self::CAPABILITY);
        return $userId === null
            ? function_exists('current_user_can') && current_user_can($key)
            : function_exists('user_can') && user_can($userId, $key);
    }
    public static function consoleUrl(): string { return home_url(self::CONSOLE_PATH); }
    public static function registerOptions(): void
    {
        register_setting('oj_primm', 'oj_primm_retention_days', ['type' => 'integer', 'default' => 0, 'sanitize_callback' => [self::class, 'sanitizeRetention']]);
        register_setting('oj_primm', 'oj_primm_delete_on_uninstall', ['type' => 'boolean', 'default' => false, 'sanitize_callback' => [self::class, 'sanitizeDeletion']]);
        register_setting('oj_primm', GenerationPolicy::OPTION, ['type' => 'array', 'default' => GenerationPolicy::defaults(), 'sanitize_callback' => [GenerationPolicy::class, 'sanitize']]);
    }
    public static function sanitizeRetention(mixed $value): int { return max(0, min(3650, is_scalar($value) ? (int) $value : 0)); }
    public static function sanitizeDeletion(mixed $value): bool { return in_array($value, [true, 1, '1'], true); }
    public static function retentionDays(): int
    {
        return max(0, min(3650, (int) get_option('oj_primm_retention_days', 0)));
    }
    public static function deleteOnUninstall(): bool { return in_array(get_option('oj_primm_delete_on_uninstall', false), [true, 1, '1'], true); }
    /** Console settings form (교사 메뉴 › PRIMM 수업 › 설정). Saves through admin-post with the same option names. */
    public static function form(): string
    {
        if (! self::canManage()) { wp_die('PRIMM 설정을 변경할 권한이 없습니다.'); }
        $html = '<form class="ojp-form-stack ojprimm-settings-form" data-ojp-native-form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input class="ojp-input" type="hidden" name="action" value="oj_primm_save_settings">' . wp_nonce_field('oj_primm_save_settings', '_wpnonce', true, false)
            . '<fieldset class="ojp-fieldset"><legend>기록 보관</legend><div class="ojp-field"><label for="oj-primm-retention">개인 기록 보관 기간 (일)</label>'
            . '<input class="ojp-input" id="oj-primm-retention" type="number" min="0" max="3650" name="oj_primm_retention_days" value="' . self::retentionDays() . '">'
            . '<p class="ojp-field-help">기본값 0은 기간 제한 없이 보존합니다. 1~3650일을 지정하면 오래된 학생 응답·초안·진행 이력과 완료·실패한 생성 작업 이력을 매일 정리합니다. 활동과 생성된 수업 자료는 유지합니다.</p></div>'
            . '<input class="ojp-input" type="hidden" name="oj_primm_delete_on_uninstall" value="0">'
            . '<label class="ojp-toggle-row"><input class="ojp-input" type="checkbox" name="oj_primm_delete_on_uninstall" value="1"' . checked(self::deleteOnUninstall(), true, false)
            . '> <span>플러그인을 완전히 삭제할 때 PRIMM 활동·학습 기록·설정도 삭제</span></label>'
            . '<p class="ojp-field-help">기본값은 기록 보존입니다. 이 옵션을 켠 뒤 WordPress에서 플러그인을 삭제하면 복구할 수 없으므로 먼저 백업하세요. 비활성화만으로는 기록을 삭제하지 않습니다.</p></fieldset>';
        $policy = GenerationPolicy::get();
        $html .= '<fieldset class="ojp-fieldset"><legend>생성 작업 한도</legend>';
        foreach (['teacher_active_limit' => '교사별 활성 작업', 'site_active_limit' => '사이트 활성 작업', 'teacher_daily_ai_limit' => '교사별 일일 AI 호출',
            'site_daily_ai_limit' => '사이트 일일 AI 호출', 'job_ai_limit' => '작업별 AI 호출', 'transient_retry_limit' => '일시 오류 자동 재시도'] as $key => $label) {
            $id = 'oj-primm-' . str_replace('_', '-', $key);
            $html .= '<div class="ojp-field"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label><input class="ojp-input" id="' . esc_attr($id) . '" type="number" min="0" max="10000" name="'
                . GenerationPolicy::OPTION . '[' . esc_attr($key) . ']" value="' . (int) $policy[$key] . '"></div>';
        }
        $html .= '<input class="ojp-input" type="hidden" name="' . GenerationPolicy::OPTION . '[paused]" value="0"><label class="ojp-toggle-row"><input class="ojp-input" type="checkbox" name="' . GenerationPolicy::OPTION . '[paused]" value="1"'
            . checked($policy['paused'], true, false) . '> <span>사이트 생성 중지: 새 작업과 진행 중인 작업의 다음 단계를 일시 중지</span></label></fieldset>'
            . '<p class="ojp-field-help">사이트 전체에 한 번 적용되는 운영 정책입니다. 그룹별 PRIMM 기본 설정은 PRIMM 교사 화면에서 그룹을 골라 정합니다.'
            . (\OjPrimm\Core\Plugin::schools() !== null ? ' 저장하면 운영 › 변경 기록에 남고 다른 사이트 관리자에게 알림이 갑니다.' : '') . '</p>'
            . '<div><button type="submit" class="ojp-button ojp-button--primary">설정 저장</button></div></form>';
        return $html;
    }
    /** admin-post handler for the console form: same permission, nonce and sanitising as before. */
    public static function save(): void
    {
        if (! self::canManage()) { wp_die('PRIMM 설정을 변경할 권한이 없습니다.', '', ['response' => 403]); }
        check_admin_referer('oj_primm_save_settings');
        $post = wp_unslash($_POST);
        $before = self::policy();
        update_option('oj_primm_retention_days', self::sanitizeRetention($post['oj_primm_retention_days'] ?? 0));
        update_option('oj_primm_delete_on_uninstall', self::sanitizeDeletion($post['oj_primm_delete_on_uninstall'] ?? false));
        update_option(GenerationPolicy::OPTION, GenerationPolicy::sanitize($post[GenerationPolicy::OPTION] ?? []));
        self::recordSiteChanges(get_current_user_id(), $before, self::policy());
        wp_safe_redirect(add_query_arg('saved', '1', self::consoleUrl()));
        exit;
    }
    /** D-013 site policy: one value per site, every change recorded in 운영 › 변경 기록. */
    public const SITE_POLICY_LABELS = ['retention_days' => 'PRIMM 개인 기록 보관 기간', 'delete_on_uninstall' => 'PRIMM 삭제 시 데이터 삭제', 'generation_policy' => 'PRIMM 생성 작업 한도·일시 중지'];
    /** @return array{retention_days: int, delete_on_uninstall: bool, generation_policy: array} */
    public static function policy(): array
    {
        return ['retention_days' => self::retentionDays(), 'delete_on_uninstall' => self::deleteOnUninstall(), 'generation_policy' => GenerationPolicy::get()];
    }
    /** Records changed site-policy values through the Addon API 1.14 school gateway; older platforms skip it. */
    public static function recordSiteChanges(int $actor, array $before, array $after): void
    {
        $schools = \OjPrimm\Core\Plugin::schools();
        if ($schools === null || $actor < 1) { return; }
        foreach (self::SITE_POLICY_LABELS as $key => $label) {
            if (($before[$key] ?? null) === ($after[$key] ?? null)) { continue; }
            try { $schools->recordSiteChange($actor, $key, $label, $before[$key] ?? null, $after[$key] ?? null); } catch (\Throwable) { /* saved; the change log is best effort */ }
        }
    }
    public static function updated(string $option, mixed $old, mixed $new): void
    {
        if (in_array($option, ['oj_primm_retention_days', 'oj_primm_delete_on_uninstall', GenerationPolicy::OPTION], true) && $old !== $new) {
            do_action('oj_primm_settings_changed', get_current_user_id(), $option, $old, $new);
        }
    }
    public static function added(string $option, mixed $new): void { self::updated($option, null, $new); }
}
