<?php
declare(strict_types=1);

namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Games\Game_Category_Labels;
use EduGames\Games\Game_Visibility;

/**
 * OJ Console screen replacing the old standalone WordPress admin menu
 * (src/Admin/Menu.php). Read-only shell; all writes go through this
 * plugin's own REST API (see Games_Admin_Controller).
 */
final class Console_Manage_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $category_labels = array();
        $games = function_exists('edu_games_registry') ? \edu_games_registry()->catalog(false) : array();
        foreach ($games as $game) {
            $category = (string) ($game['category'] ?? '');
            if ('' !== $category) {
                $category_labels[$category] = Game_Category_Labels::label($category);
            }
        }

        // D-013: game visibility is a school default with teacher versions.
        $user_id = (int) get_current_user_id();
        $school = Game_Visibility::editor_school($user_id, $request->query()['school'] ?? null);
        $school_html = self::school_context_html($user_id, $school);

        $config = array(
            'restUrl' => esc_url_raw(rest_url('edu-games/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'categoryLabels' => $category_labels,
            'school' => $school,
        );
        $ranking_page_url = home_url('/oj-addons/edu-games/ranking');
        $ranking_link = '<a class="ojp-button ojp-button--tinted" href="' . esc_url($ranking_page_url) . '" target="_blank" rel="noopener noreferrer">'
            . esc_html__('게임 순위 열기', 'edu-games') . '</a>';

        ob_start();
        ?>
        <div class="edu-games-console ojp-workspace ojp-workspace--editor" data-ojp-density="compact" data-edu-games-console data-config="<?php echo esc_attr(wp_json_encode($config)); ?>">
            <?php
            ?>
            <header class="ojp-workspace__header" data-ojp-workbar><div class="ojp-workspace__identity">
                <h1>게임 공개</h1>
                </div><div class="ojp-workspace__actions">
                    <?php echo $ranking_link; ?>
                    <span class="ojp-form-status" id="edu-games-save-status" data-field="save-status" role="status"></span>
                    <button type="button" class="ojp-button ojp-button--primary" data-click-action="save-visibility" hidden><?php echo esc_html(null === $school ? __('공개 설정 저장', 'edu-games') : (Game_Visibility::edits_school_default($user_id, $school) ? __('학교 기본값으로 저장', 'edu-games') : __('내 버전으로 저장', 'edu-games'))); ?></button>
                </div>
            </header>
            <?php echo $school_html; ?>
            <section class="ojp-workspace__section eg-console-section" aria-labelledby="edu-games-visibility-title">
                <div class="ojp-section-heading">
                    <div>
                        <h2 id="edu-games-visibility-title"><?php esc_html_e('게임 공개', 'edu-games'); ?></h2>
                        <p><?php esc_html_e('공개하지 않은 게임은 학생 화면에서 숨겨지고, 점수 저장과 순위 조회도 막힙니다.', 'edu-games'); ?></p>
                    </div>
                </div>
                <div data-field="games-table"></div>
            </section>


            <div class="ojp-notice ojp-notice--info eg-console-notice">
                <strong><?php esc_html_e('학생 메뉴의 "게임 순위"', 'edu-games'); ?></strong>
                <p><?php esc_html_e('개인 순위와 사용 중인 그룹 순위를 한 화면에서 볼 수 있습니다. 이 메뉴는 "교육 게임 플레이" 권한을 배정한 역할에만 보이며, 관리자에게도 자동으로 배정되지 않습니다. 역할과 권한 화면에서 확인해 주세요.', 'edu-games'); ?></p>
            </div>
        </div>
        <?php

        return Page_Response::console(__('교육 게임', 'edu-games'), (Game_Assessment_Share::host()?->controls($user_id)??'').(string) ob_get_clean());
    }

    /** Same-site address of this screen for the platform's fork buttons. */
    public static function return_path(int $user_id, int $school): string {
        $path = '/oj-console/addons/edu-games/manage';
        $schools = Runtime_Bridge::schools();
        try {
            if (null !== $schools && count($schools->schoolKeysOf($user_id)) > 1) {
                $path .= '?school=' . $school;
            }
        } catch (\Throwable $error) {
            // Keep the plain address.
        }

        return $path;
    }

    /**
     * School admins see which school default they edit; other managers get the
     * platform fork banner (their version or the school default). A person in
     * several schools picks the school with plain links.
     */
    private static function school_context_html(int $user_id, ?int $school): string {
        $schools = Runtime_Bridge::schools();
        if (null === $schools || null === $school) {
            return '';
        }
        try {
            $html = '';
            $keys = $schools->schoolKeysOf($user_id);
            if (count($keys) > 1) {
                $links = array();
                foreach ($keys as $key) {
                    $name = $schools->schoolName((int) $key);
                    $name = '' !== $name ? $name : __('기본 학교', 'edu-games');
                    $links[] = (int) $key === $school
                        ? '<strong aria-current="true">' . esc_html($name) . '</strong>'
                        : '<a href="' . esc_url(home_url('/oj-console/addons/edu-games/manage?school=' . (int) $key)) . '">' . esc_html($name) . '</a>';
                }
                $html .= '<nav class="eg-console-schools" aria-label="' . esc_attr__('학교 선택', 'edu-games') . '">' . implode(' · ', $links) . '</nav>';
            }
            if (Game_Visibility::edits_school_default($user_id, $school)) {
                $revision = $schools->schoolDefault(Game_Visibility::SCHOOL_KEY, $school, Game_Visibility::built_in())->revision();
                $label = $revision > 0
                    /* translators: %d: school default revision. */
                    ? sprintf(__('학교 기본값 v%d를 고칩니다. 저장하면 이 학교의 새 기본값이 되고, 자기 버전을 쓰는 교사에게 알림이 갑니다.', 'edu-games'), $revision)
                    : __('학교 기본값을 고칩니다. 아직 저장한 적이 없어 사이트 기존 설정을 따릅니다.', 'edu-games');

                return $html . '<div class="ojp-fork-banner" role="status"><span>' . esc_html($label) . '</span></div>';
            }

            return $html . '<div data-field="fork-banner">' . $schools->teacherDefaultBannerHtml($user_id, Game_Visibility::SCHOOL_KEY, $school, Game_Visibility::built_in(), self::return_path($user_id, $school)) . '</div>';
        } catch (\Throwable $error) {
            return '';
        }
    }
}
