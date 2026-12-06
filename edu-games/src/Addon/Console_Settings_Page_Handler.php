<?php
declare(strict_types=1);

namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;

/**
 * Console "설정" segment (D-011). Holds the realtime team-game WebSocket
 * settings that used to sit at the bottom of the manage page. The option
 * storage and REST endpoints are unchanged; the page and editing require
 * the addon operator capability (D-012).
 */
final class Console_Settings_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $config = array(
            'restUrl' => esc_url_raw(rest_url('edu-games/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
        );

        ob_start();
        ?>
        <div class="edu-games-console ojp-workspace ojp-workspace--editor" data-ojp-density="compact" data-edu-games-console data-config="<?php echo esc_attr(wp_json_encode($config)); ?>">
            <?php
            echo Page_Response::header( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
                __('교육 게임', 'edu-games'),
                __('설정', 'edu-games'),
                __('실시간 팀전에 쓰는 공용 WebSocket 서버 연결을 설정합니다.', 'edu-games')
            );
            ?>

            <?php if (\EduGames\Support\Capabilities::can_admin()) : ?>
            <section class="ojp-workspace__section eg-console-section" data-eg-realtime aria-labelledby="eg-realtime-title">
                <div class="ojp-section-heading"><h2 id="eg-realtime-title">실시간 팀전 WebSocket</h2></div>
                <form data-eg-realtime-form>
                    <label class="ojp-toggle-row"><input type="checkbox" name="enabled">공용 WebSocket 서버 사용</label>
                    <div class="ojp-field"><label for="eg-realtime-url">WebSocket 주소</label><input class="ojp-input" id="eg-realtime-url" name="public_url" type="text" required></div>
                    <div class="eg-console-actions"><button type="submit" class="ojp-button ojp-button--primary">연결 설정 저장</button><button type="button" class="ojp-button" data-eg-realtime-status>연결 상태 확인</button></div>
                </form>
                <p class="ojp-form-status" data-eg-realtime-message role="status"></p>
                <details><summary>공용 서버에 에듀게임 등록</summary>
                    <p>기존 티칭툴·아레나와 같은 공용 서버에 에듀게임을 추가합니다. 다른 플러그인 설치 여부와 관계없이 사용할 수 있습니다. 주소를 저장한 뒤 경기·수업이 없는 시간에 SSH에서 명령을 실행하세요.</p>
                    <label for="eg-realtime-command">서버 설치·등록 명령</label>
                    <textarea class="ojp-textarea" id="eg-realtime-command" readonly rows="2"><?php echo esc_textarea('sudo bash ' . escapeshellarg(rtrim(EDU_GAMES_PATH,'/\\').'/realtime-server/install.sh')); ?></textarea>
                    <label for="eg-realtime-code">설치기가 요청할 설정 코드</label><textarea class="ojp-textarea" id="eg-realtime-code" data-eg-realtime-code readonly rows="4"></textarea>
                    <p>설정 코드에는 인증키가 포함됩니다. 학생에게 공유하지 마세요. 기존 앱 등록은 유지되지만 공용 서비스 재시작 중에는 연결이 잠시 끊깁니다.</p>
                </details>
            </section>
            <?php else : ?>
            <div class="ojp-notice ojp-notice--info eg-console-notice">
                <strong><?php esc_html_e('교육 게임 관리 권한이 필요합니다', 'edu-games'); ?></strong>
                <p><?php esc_html_e('실시간 팀전 WebSocket 서버 연결은 애드온 권한 화면에서 관리 단계를 받은 역할이 설정합니다.', 'edu-games'); ?></p>
            </div>
            <?php endif; ?>
        </div>
        <?php

        return Page_Response::console(__('교육 게임 설정', 'edu-games'), (string) ob_get_clean());
    }
}
