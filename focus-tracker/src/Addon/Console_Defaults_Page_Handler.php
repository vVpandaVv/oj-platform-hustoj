<?php
declare(strict_types=1);

namespace FocusTracker\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1;
use FocusTracker\Support\Capabilities;
use FocusTracker\Support\School_Defaults;
use Throwable;

/**
 * OJ console › 수업 › 집중도 관찰 › 기본값 (D-013, Addon API 1.14): the
 * school-common teaching defaults. Teachers with the activity-management
 * capability open it; the school admin saves the school default, every other
 * teacher saves their own version (the platform fork banner sits right under
 * the header). Site policy stays on 설정.
 */
final class Console_Defaults_Page_Handler implements AddonPageHandlerV1 {
    public const PATH = '/oj-console/addons/focus-tracker/defaults';
    public const ACTION = 'focus_tracker_defaults_save';
    public const NONCE_ACTION = 'focus_tracker_defaults_save';
    public const NONCE_FIELD = 'focus_tracker_defaults_nonce';

    private const NOTICES = array(
        'saved_school' => array('success', '학교 기본값을 저장했습니다. 이 학교 교사 중 내 버전을 쓰는 교사에게 알림이 갑니다.'),
        'saved_own' => array('success', '내 버전을 저장했습니다. 학교 기본값은 바뀌지 않았습니다.'),
        'denied' => array('danger', '이 학교의 기본값을 저장할 수 없습니다. 소속 학교를 확인해 주세요.'),
        'failed' => array('danger', '기본값을 저장하지 못했습니다. 잠시 후 다시 시도해 주세요.'),
    );

    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $title = __('수업 기본값', 'focus-tracker');
        $user_id = $request->actorUserId();
        if (! Capabilities::can_manage()) {
            return Page_Response::make($title, self::empty_state(
                __('기본값을 바꿀 권한이 없습니다', 'focus-tracker'),
                __('집중도 관찰 활동을 관리하는 교사만 수업 기본값을 정할 수 있습니다.', 'focus-tracker')
            ));
        }
        try { $state = School_Defaults::editor_state($user_id); }
        catch (Throwable $error) { $state = null; }
        if (null === $state) {
            return Page_Response::make($title, self::empty_state(
                __('수업 기본값을 열 수 없습니다', 'focus-tracker'),
                __('학교 연결을 지원하는 OJ Platform에서만 학교 기본값을 씁니다. 지금은 설정 화면의 사이트 값이 적용됩니다.', 'focus-tracker')
            ));
        }

        $values = $state['values'];
        $admin = $state['isAdmin'];
        $notice = $request->query()['ftk_notice'] ?? '';
        $notice = is_string($notice) && isset(self::NOTICES[$notice]) ? self::NOTICES[$notice] : null;
        $banner = '';
        if (! $admin) {
            $schools = Runtime_Bridge::schools();
            try { $banner = null === $schools ? '' : $schools->teacherDefaultBannerHtml($user_id, School_Defaults::KEY, $state['school'], School_Defaults::built_in(), self::PATH); }
            catch (Throwable $error) { $banner = ''; }
        }

        ob_start();
        ?>
        <div class="ftk-console ftk-workspace ojp-workspace ojp-workspace--editor"<?php if (!$admin): ?> data-ojp-teacher-workspace="compact"<?php endif; ?>>
            <header class="ojp-workspace__header"><div class="ojp-workspace__identity">
                <p class="ojp-eyebrow"><?php echo esc_html($admin ? trim($state['schoolName'] . ' · ' . __('학교 관리', 'focus-tracker'), ' ·') : __('수업', 'focus-tracker')); ?></p>
                <h1><?php esc_html_e('수업 기본값', 'focus-tracker'); ?></h1>
                <p><?php echo esc_html($admin
                    ? __('이 학교 교사 모두의 출발점입니다. 교사가 고치면 그 교사의 버전이 생기고 학교 기본값은 그대로입니다.', 'focus-tracker')
                    : __('내가 만드는 새 활동의 가중치와 내가 진행하는 활동의 판정 구간·자동 학습 확인에 적용됩니다.', 'focus-tracker')); ?></p>
            </div></header>
            <?php echo $banner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- platform-rendered, escaped there. ?>

            <?php if (null !== $notice) : ?>
                <div class="ojp-notice ojp-notice--<?php echo esc_attr($notice[0]); ?>" role="status" data-ojp-flash><strong><?php echo esc_html($notice[1]); ?></strong></div>
            <?php endif; ?>
            <?php if ($admin && $state['forks'] > 0) : ?>
                <p class="ojp-muted"><?php echo esc_html(sprintf(__('이 학교 교사 %d명이 자기 버전을 쓰고 있습니다.', 'focus-tracker'), $state['forks'])); ?></p>
            <?php endif; ?>

            <form class="ojp-form-stack ftk-form" data-ojp-native-form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input class="ojp-input" type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD); ?>

                <fieldset class="ojp-fieldset">
                    <legend><?php esc_html_e('기본 가중치', 'focus-tracker'); ?></legend>
                    <p class="ojp-field-help"><?php esc_html_e('새 활동을 만들 때 채워지는 값입니다. 이미 만든 활동의 가중치는 바뀌지 않습니다.', 'focus-tracker'); ?></p>
                    <div class="ftk-weights">
                        <?php foreach (array('focus' => __('화면 활성', 'focus-tracker'), 'selfreg' => __('복귀', 'focus-tracker'), 'activity' => __('입력·제출', 'focus-tracker')) as $key => $label) : ?>
                            <div class="ojp-field">
                                <label for="ftk-def-weight-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                                <input class="ojp-input" id="ftk-def-weight-<?php echo esc_attr($key); ?>" type="number" step="0.5" min="0" max="100" name="weight_<?php echo esc_attr($key); ?>" value="<?php echo esc_attr((string) $values['weight_' . $key]); ?>" required>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>

                <fieldset class="ojp-fieldset">
                    <legend><?php esc_html_e('자동 학습 확인', 'focus-tracker'); ?></legend>
                    <label><input class="ojp-input" type="checkbox" name="checks_enabled" value="1" <?php checked((bool) $values['checks_enabled']); ?>> <?php esc_html_e('검증된 확인 문항을 자동으로 제시', 'focus-tracker'); ?></label>
                    <div class="ojp-field">
                        <label for="ftk-def-cooldown"><?php esc_html_e('문항 사이 최소 간격(초)', 'focus-tracker'); ?></label>
                        <input class="ojp-input" id="ftk-def-cooldown" type="number" min="60" max="3600" name="check_cooldown_seconds" value="<?php echo esc_attr((string) $values['check_cooldown_seconds']); ?>" required>
                    </div>
                    <div class="ojp-field">
                        <label for="ftk-def-daily-limit"><?php esc_html_e('학생별 하루 최대 문항 수', 'focus-tracker'); ?></label>
                        <input class="ojp-input" id="ftk-def-daily-limit" type="number" min="1" max="20" name="check_daily_limit" value="<?php echo esc_attr((string) $values['check_daily_limit']); ?>" required>
                    </div>
                    <p class="ojp-field-help"><?php esc_html_e('여러 활동이 겹치면 한 교사라도 켠 경우 제시하며, 켠 교사들 중 가장 긴 간격과 가장 적은 하루 문항 수를 씁니다.', 'focus-tracker'); ?></p>
                </fieldset>

                <div class="ojp-field">
                    <label for="ftk-def-activity-window"><?php esc_html_e('학습 활동 판정 구간(초)', 'focus-tracker'); ?></label>
                    <input class="ojp-input" id="ftk-def-activity-window" type="number" min="5" name="activity_window_seconds" value="<?php echo esc_attr((string) $values['activity_window_seconds']); ?>" aria-describedby="ftk-def-activity-window-help" required>
                    <p class="ojp-field-help" id="ftk-def-activity-window-help"><?php esc_html_e('이 구간 안에 코드 수정, 실행, 제출이 한 번이라도 있으면 활동 구간으로 계산합니다. 바꾸면 진행 중이거나 끝난 활동 점수를 다시 계산하며, 확정된 점수에는 검토 표시가 붙습니다.', 'focus-tracker'); ?></p>
                </div>

                <div class="ojp-form-actions">
                    <button type="submit" class="ojp-button ojp-button--primary"><?php echo esc_html($admin ? __('학교 기본값 저장', 'focus-tracker') : __('내 버전 저장', 'focus-tracker')); ?></button>
                </div>
                <?php if (! $admin) : ?>
                    <p class="ojp-field-help"><?php esc_html_e('저장하면 내 버전이 생기며 학교 기본값은 바뀌지 않습니다. 위 상태 줄에서 언제든 학교 기본값으로 돌아갈 수 있습니다.', 'focus-tracker'); ?></p>
                <?php endif; ?>
            </form>
        </div>
        <?php

        return Page_Response::make($title, (string) ob_get_clean());
    }

    public static function handle_save(): void {
        if (! Capabilities::can_manage()) {
            wp_die(esc_html__('집중도 관찰 기본값을 바꿀 권한이 없습니다.', 'focus-tracker'), esc_html__('권한 없음', 'focus-tracker'), array('response' => 403));
        }
        check_admin_referer(self::NONCE_ACTION, self::NONCE_FIELD);
        $notice = self::save((int) get_current_user_id(), wp_unslash($_POST));
        wp_safe_redirect(add_query_arg('ftk_notice', $notice, home_url(self::PATH)));
        exit;
    }

    /**
     * @param array<string, mixed> $post
     * @return string notice code
     */
    public static function save(int $actor_user_id, array $post): string {
        if (! School_Defaults::available()) { return 'failed'; }
        $input = array_intersect_key($post, array_flip(School_Defaults::FIELDS));
        // An unchecked box is absent from the form post.
        $input['checks_enabled'] = ! empty($post['checks_enabled']);
        try {
            return 'school' === School_Defaults::save($actor_user_id, $input) ? 'saved_school' : 'saved_own';
        } catch (AddonSchoolExceptionV1 $error) {
            return 'addon_access_denied' === $error->problem()->code() ? 'denied' : 'failed';
        } catch (Throwable $error) {
            return 'failed';
        }
    }

    private static function empty_state(string $title, string $message): string {
        return '<div class="ftk-console ftk-workspace ojp-workspace ojp-workspace--editor"><header class="ojp-workspace__header"><div class="ojp-workspace__identity">'
            . '<p class="ojp-eyebrow">' . esc_html__('수업', 'focus-tracker') . '</p>'
            . '<h1>' . esc_html__('수업 기본값', 'focus-tracker') . '</h1></div></header>'
            . '<div class="ojp-empty-state"><div><strong>' . esc_html($title) . '</strong><p>' . esc_html($message) . '</p></div></div></div>';
    }
}
