<?php
declare(strict_types=1);

namespace TeachingTools\Addon\Timer;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use TeachingTools\Addon\Ui;

final class Timer_Host_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $config = array(
            'restUrl' => esc_url_raw(rest_url('teaching-tools/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'joinUrl' => home_url('/oj-addons/teaching-tools/join'),
        );

        ob_start();
        ?>
        <div class="htt-timer-host htt-workspace ojp-workspace ojp-workspace--lab" data-htt-timer-host data-htt-host data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>">
            <?php echo Ui::tool_header(__('타이머', 'teaching-tools'), __('수업 활동 시간을 재고 화면에 크게 표시합니다.', 'teaching-tools')); ?>
            <section class="ojp-workspace__body htt-timer-setup" data-field="setup" aria-label="타이머 준비">
                <div class="ojp-workspace__main htt-timer-duration"><h2>활동 시간</h2>
                    <div class="htt-timer-duration-fields"><label><span>분</span><input class="ojp-input" type="number" min="0" max="180" value="5" data-field="minutes"></label><span aria-hidden="true">:</span><label><span>초</span><input class="ojp-input" type="number" min="0" max="59" value="0" data-field="seconds"></label></div>
                    <button type="button" class="ojp-button ojp-button--primary htt-primary-action" data-action="start"><?php esc_html_e('시작', 'teaching-tools'); ?></button>
                </div>
                <aside class="ojp-workspace__inspector htt-timer-preferences" aria-label="진행과 알림">
                    <fieldset><legend>진행 방식</legend><div class="htt-mode-toggle">
                        <label><input class="ojp-input" type="radio" name="htt-timer-mode" value="solo" checked><span class="htt-mode-toggle-icon" aria-hidden="true"><?php echo Ui::icon('user',22); ?></span><span class="htt-mode-toggle-text"><strong>교사 화면만</strong><span>단일 화면</span></span></label>
                        <label><input class="ojp-input" type="radio" name="htt-timer-mode" value="live"><span class="htt-mode-toggle-icon" aria-hidden="true"><?php echo Ui::icon('users',22); ?></span><span class="htt-mode-toggle-text"><strong>학생 기기에도 표시</strong><span>동시 참여</span></span></label>
                    </div></fieldset>
                    <label class="htt-timer-sound-field"><span>종료 알림음</span><select class="ojp-select" data-field="sound"><option value="none">없음(무음)</option><option value="chime" selected>차임벨</option><option value="bell">종소리</option><option value="alarm">알람</option><option value="ding">딩동</option></select></label>
                    <button type="button" class="ojp-button ojp-button--plain" data-action="preview-sound">미리듣기</button>
                </aside>
            </section>
            <section class="ojp-workspace__main htt-timer-display" data-field="display" aria-label="진행 중인 타이머" hidden>
                <div class="htt-timer-code" data-field="join-info" hidden><span>참여 코드</span><strong data-field="join-code"></strong><span data-field="participant-count"></span><button type="button" class="ojp-button htt-join-link" data-action="copy-link">참여 링크 복사</button></div>
                <div class="htt-timer-clock" data-field="clock">00:00</div>
                <p class="htt-timer-ended" data-field="ended-message" hidden>시간이 종료되었습니다</p>
                <div class="htt-timer-controls"><button type="button" class="ojp-button" data-action="toggle">일시정지</button><button type="button" class="ojp-button ojp-button--plain" data-action="reset">새 타이머</button></div>
            </section>
        </div>
        <?php

        return Ui::page(__('타이머', 'teaching-tools'), (string) ob_get_clean(), 'wide', true);
    }
}
