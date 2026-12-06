<?php
declare(strict_types=1);

namespace FocusTracker\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;

/**
 * Teacher console dashboard (see docs/DESIGN.md §7, §10 Phase 1): create an
 * activity, pick one, see its roster+score table, drill into one learner's
 * timeline. All the actual data fetching/rendering happens in
 * resources/js/dashboard.js against the REST endpoints in
 * Rest\Controllers\{Activities,Scores,Contexts}_Controller — this handler
 * only emits the markup skeleton plus the `data-config` bootstrap payload,
 * following the same pattern as teaching-tools' host page handlers.
 *
 * The markup uses the platform's shared ojp-* parts (D-010); the addon CSS
 * only lays them out.
 */
final class Console_Dashboard_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $config = array(
            'restUrl' => esc_url_raw(rest_url('focus-tracker/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'workflowResultUrl' => home_url('/assessments/result'),
            'workflowAvailable' => interface_exists('\\CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonAssessmentWorkflowManifestBuilderV1'),
            'serverNowMs' => \FocusTracker\Support\Clock::now_ms(),
            'canManage' => \FocusTracker\Support\Capabilities::can_manage(),
            'teacherJournal' => \FocusTracker\Support\Capabilities::can_manage() && \FocusTracker\Support\Capabilities::can_view(),
        );

        // D-013: the teacher's own version or school default (site value on older platforms).
        $defaults = \FocusTracker\Support\School_Defaults::for_teacher($request->actorUserId());

        ob_start();
        ?>
        <div class="ftk-console ftk-workspace ojp-workspace ojp-workspace--review" data-ojp-density="compact" data-ojp-teacher-workspace="compact" data-ftk-dashboard data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>">
            <header class="ojp-workspace__header ftk-workbar" data-ojp-item-nav>
                <div class="ojp-workspace__identity"><nav class="ftk-location" aria-label="현재 위치"><a href="?" class="ojp-button ojp-button--plain" data-action="activity-list" hidden>관찰 목록</a><span data-field="crumb-divider" aria-hidden="true" hidden>›</span><h1 data-field="current-title">관찰 목록</h1><span data-field="current-stage" class="ojp-muted" aria-current="page" hidden></span></nav></div>
                <div class="ojp-workspace__actions"><button type="button" class="ojp-button ojp-button--plain" popovertarget="ftk-view-options">설정</button></div>
            </header>
            <section popover id="ftk-view-options" class="ftk-view-options" aria-label="관찰 화면 설정"><h2>화면과 기본값</h2>
                    <label><input class="ojp-input" type="checkbox" data-field="wide"> 넓게 보기</label>
                    <nav class="ojp-navigation-list" aria-label="관찰 설정 이동">
                    <?php if ($config['canManage'] && interface_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1::class)): ?>
                    <a class="ojp-navigation-item" href="<?php echo esc_url(home_url(Console_Defaults_Page_Handler::PATH)); ?>">관찰 기본값</a>
                    <?php endif; if (\FocusTracker\Support\Capabilities::can_manage_settings()): ?>
                    <a class="ojp-navigation-item" href="<?php echo esc_url(home_url('/oj-console/addons/focus-tracker/settings')); ?>">사이트 설정</a>
                    <?php endif; ?>
                    </nav>
                <button type="button" class="ojp-button" popovertarget="ftk-view-options" popovertargetaction="hide">닫기</button>
            </section>
            <nav class="ojp-assessment-steps" data-ojp-teacher-phases="v1" aria-label="평가 단계" data-field="stage">
                <?php $steps = ($config['canManage'] ? ['criteria'=>'평가 기준','design'=>'활동 설계','review'=>'검토','deploy'=>'배포'] : []) + ['receipts'=>'제출 현황','roster'=>'평가'] + ($config['teacherJournal'] ? ['report'=>'보고서'] : []);
                foreach ($steps as $step=>$label): ?>
                    <button type="button" data-stage="<?php echo esc_attr($step); ?>"><?php echo esc_html($label); ?></button>
                <?php endforeach; ?>
            </nav>
            <div class="ftk-scope-bar" data-field="assignment-bar" hidden>
                <span data-field="assignment-context"></span>
                <details data-field="assignment-choice" hidden><summary>배정 선택</summary>
                    <label for="ftk-assignment">배정 그룹·관찰 기간</label>
                    <select class="ojp-select" id="ftk-assignment" data-field="assignment"></select>
                </details>
                <button type="button" class="ojp-button" data-action="refresh-status" hidden>현황 새로고침</button>
            </div>
            <div class="ftk-messages" data-field="messages" aria-live="polite"></div>
            <section class="ftk-section" data-field="overview-panel" aria-labelledby="ftk-overview-title" hidden>
                <h2 id="ftk-overview-title" tabindex="-1">활동 개요</h2>
                <dl class="ftk-scope" data-field="overview-scope"></dl>
                <button type="button" class="ojp-button" data-action="overview-receipts"></button>
                <button type="button" class="ojp-button" data-action="view-scores">전체 관찰 현황</button>
            </section>
            <section class="ftk-section" data-field="receipts-panel" aria-labelledby="ftk-receipts-title" hidden>
                <h2 id="ftk-receipts-title" tabindex="-1">참여 기록</h2>
                <div class="ojp-table-wrap"><table class="ojp-table ftk-receipts" data-ojp-teacher-receipts aria-labelledby="ftk-receipts-title">
                    <thead><tr><th scope="col">학생</th><th scope="col">기록 상태·근거</th><th scope="col">관찰 원본</th></tr></thead>
                    <tbody data-field="receipts-body"></tbody>
                </table></div>
            </section>

            <section class="ojp-workspace__main ftk-section ftk-design-editor" data-field="design-panel" aria-labelledby="ftk-create-title" hidden>
                <h2 id="ftk-create-title" data-field="design-heading">관찰 범위</h2>
                <p data-field="design-version" role="status"></p>
                <form data-field="create-form" class="ojp-form-stack ftk-form" novalidate>
                    <div class="ojp-form-grid">
                        <div class="ojp-field">
                            <label for="ftk-name"><?php esc_html_e('활동 이름', 'focus-tracker'); ?></label>
                            <input class="ojp-input" id="ftk-name" type="text" data-field="name" maxlength="191" required placeholder="<?php esc_attr_e('예: 2학기 중간 수행평가', 'focus-tracker'); ?>">
                        </div>
                    </div>
                    <div data-field="scope-fields">
                    <div class="ojp-field">
                        <label for="ftk-problem-ids"><?php esc_html_e('대상 문제 번호 (선택)', 'focus-tracker'); ?></label>
                        <input class="ojp-input" id="ftk-problem-ids" type="text" data-field="problem-ids" placeholder="1001, 1002" aria-describedby="ftk-problem-ids-help">
                        <p class="ojp-field-help" id="ftk-problem-ids-help"><?php esc_html_e('쉼표로 구분하며 비우면 모든 문제를 기록합니다. 문제 번호가 확인되는 페이지에만 적용하고, 같은 활동의 허용된 자료·실습·게임·토론 등 페이지는 계속 기록합니다.', 'focus-tracker'); ?></p>
                    </div>
                    <div data-target-pages="create"></div>
                    <p>문제 페이지 자동 학습 확인 (교사 기본값): <strong><?php echo $defaults['checks_enabled'] ? '사용' : '사용 안 함'; ?></strong></p>
                    </div>
                    <fieldset class="ojp-fieldset" data-field="criteria-fields">
                        <legend><?php esc_html_e('가중치', 'focus-tracker'); ?></legend>
                        <p class="ojp-field-help"><?php echo esc_attr(sprintf(__('비워 두면 내 기본값(화면 활성 %1$s, 복귀 %2$s, 입력·제출 %3$s)을 씁니다. 읽기·생각하기 중심 수업은 입력·제출 가중치를 0으로 설정할 수 있습니다. 자동 지표를 성적 확정에 단독 사용하지 마세요.', 'focus-tracker'), (string) $defaults['weight_focus'], (string) $defaults['weight_selfreg'], (string) $defaults['weight_activity'])); ?></p>
                        <div class="ftk-weights">
                            <div class="ojp-field">
                                <label for="ftk-weight-focus"><?php esc_html_e('화면 활성', 'focus-tracker'); ?></label>
                                <input class="ojp-input" id="ftk-weight-focus" type="number" step="0.5" min="0" max="100" data-field="weight-focus" placeholder="<?php echo esc_attr((string) $defaults['weight_focus']); ?>">
                            </div>
                            <div class="ojp-field">
                                <label for="ftk-weight-selfreg"><?php esc_html_e('복귀', 'focus-tracker'); ?></label>
                                <input class="ojp-input" id="ftk-weight-selfreg" type="number" step="0.5" min="0" max="100" data-field="weight-selfreg" placeholder="<?php echo esc_attr((string) $defaults['weight_selfreg']); ?>">
                            </div>
                            <div class="ojp-field">
                                <label for="ftk-weight-activity"><?php esc_html_e('입력·제출', 'focus-tracker'); ?></label>
                                <input class="ojp-input" id="ftk-weight-activity" type="number" step="0.5" min="0" max="100" data-field="weight-activity" placeholder="<?php echo esc_attr((string) $defaults['weight_activity']); ?>">
                            </div>
                        </div>
                    </fieldset>
                    <div class="ojp-form-actions">
                        <button type="button" class="ojp-button" data-action="save-design">작업본 저장</button>
                        <button type="submit" class="ojp-button ojp-button--primary">저장 후 검토</button>
                    </div>
                </form>
            </section>
            <section class="ojp-workspace__main ftk-section ftk-review-editor" data-field="review-panel" hidden>
                <h2 data-field="review-heading"></h2>
                <p data-field="review-version"></p>
                <dl class="ftk-scope" data-field="review-summary"></dl>
                <button type="button" class="ojp-button" data-action="open-deploy" aria-haspopup="dialog">그룹 배포</button>
            </section>
                    <dialog class="ftk-deploy" aria-labelledby="ftk-deploy-title" data-field="deploy-dialog">
                        <h2 id="ftk-deploy-title">그룹 배포</h2>
                        <p data-field="deploy-design"></p>
                        <div data-field="deploy-inputs" class="ojp-form-stack">
                            <div class="ojp-field"><label for="ftk-context">대상 그룹</label>
                                <select class="ojp-select" id="ftk-context" data-field="context" required aria-describedby="ftk-context-help"><option value="">불러오는 중…</option></select>
                                <p id="ftk-context-help" data-field="context-help" hidden></p></div>
                            <div class="ojp-field"><label for="ftk-starts-at">시작 시각</label><input class="ojp-input" id="ftk-starts-at" type="datetime-local" step="1" data-field="starts-at" required></div>
                            <div class="ojp-field"><label for="ftk-ends-at">종료 시각</label><input class="ojp-input" id="ftk-ends-at" type="datetime-local" step="1" data-field="ends-at" required aria-describedby="ftk-schedule-policy"></div>
                            <p data-field="schedule-timezone"></p>
                            <?php if ($config['workflowAvailable']): ?>
                            <label><input class="ojp-input" type="checkbox" data-field="assessment-mode"> 공통 루브릭 평가로 배포</label>
                            <p class="ojp-field-help">선택한 평가만 공통 검토·루브릭 판을 고정합니다. 일반 관찰은 기존 방식으로 배포합니다.</p>
                            <?php endif; ?>
                        </div>
                        <dl class="ftk-scope" data-field="deploy-summary" hidden></dl>
                        <p data-field="deploy-error" role="alert"></p>
                        <div class="ojp-form-actions">
                            <button type="button" class="ojp-button" data-action="cancel-deploy">닫기</button>
                            <button type="button" class="ojp-button" data-action="back-deploy" hidden>이전</button>
                            <button type="button" class="ojp-button ojp-button--primary" data-action="review-deploy">배포 내용 확인</button>
                            <button type="button" class="ojp-button ojp-button--primary" data-action="confirm-deploy" hidden>배포 확정</button>
                        </div>
                    </dialog>
            <section class="ftk-section" data-field="report-panel" data-ojp-teacher-report hidden>
                <h2 data-field="report-title"></h2>
                <dl class="ftk-scope" data-field="report-scope"></dl>
                <div data-field="report-tools"></div>
            </section>

            <section class="ftk-section" data-field="list-panel" aria-labelledby="ftk-list-title">
                <h2 id="ftk-list-title" data-field="list-heading">배포한 관찰 활동</h2>
                <p id="ftk-schedule-policy" class="ojp-field-help">지정한 활동 시간에만 기록하고 학습 확인 문항을 제시합니다. 활동이 끝나면 기록과 문항 제시를 중단합니다.</p>
                <div class="ojp-field ftk-schedule-filter">
                    <label for="ftk-activity-context-filter"><?php esc_html_e('대상별 일정', 'focus-tracker'); ?></label>
                    <select class="ojp-select" id="ftk-activity-context-filter" data-field="activity-context-filter">
                        <option value=""><?php esc_html_e('모든 대상', 'focus-tracker'); ?></option>
                    </select>
                </div>
                <div data-field="activity-list">
                    <p class="ojp-muted"><?php esc_html_e('불러오는 중…', 'focus-tracker'); ?></p>
                </div>
                <?php if ($config['canManage']): ?>
                    <section class="ftk-design-library" data-field="designs-list"><h2>내 관찰 설계</h2>
                    <?php if (function_exists('has_action') && has_action('oj_assessment_share_upload_button')) { do_action('oj_assessment_share_upload_button', 'focus-tracker'); } ?>
                    <ul data-field="shared-observations"></ul>
                    </section>
                <?php endif; ?>
            </section>

            <section class="ojp-workspace__section ftk-section ftk-schedule-editor" data-field="edit-panel" aria-labelledby="ftk-edit-title" hidden>
                <h2 id="ftk-edit-title"><?php esc_html_e('활동 시간 수정', 'focus-tracker'); ?></h2>
                <p class="ojp-muted" data-field="edit-context"></p>
                <form class="ojp-form-stack ftk-form" data-field="edit-form">
                    <div class="ojp-field">
                        <label for="ftk-edit-name"><?php esc_html_e('활동 이름', 'focus-tracker'); ?></label>
                        <input class="ojp-input" id="ftk-edit-name" type="text" data-field="edit-name" maxlength="191" required>
                    </div>
                    <div class="ojp-form-grid">
                        <div class="ojp-field">
                            <label for="ftk-edit-starts-at"><?php esc_html_e('시작 시각', 'focus-tracker'); ?></label>
                            <input class="ojp-input" id="ftk-edit-starts-at" type="datetime-local" step="1" data-field="edit-starts-at" required>
                        </div>
                        <div class="ojp-field">
                            <label for="ftk-edit-ends-at"><?php esc_html_e('종료 시각', 'focus-tracker'); ?></label>
                            <input class="ojp-input" id="ftk-edit-ends-at" type="datetime-local" step="1" data-field="edit-ends-at" required>
                        </div>
                    </div>
                    <p class="ojp-field-help" data-field="schedule-timezone"></p>
                    <div class="ojp-field">
                        <label for="ftk-edit-problem-ids"><?php esc_html_e('대상 문제 번호 (선택)', 'focus-tracker'); ?></label>
                        <input class="ojp-input" id="ftk-edit-problem-ids" type="text" data-field="edit-problem-ids" placeholder="1001, 1002" aria-describedby="ftk-edit-problem-ids-help">
                        <p class="ojp-field-help" id="ftk-edit-problem-ids-help"><?php esc_html_e('문제 번호가 확인되는 페이지에만 적용합니다. 같은 활동의 허용된 자료·실습·게임·토론 등 페이지는 계속 기록합니다.', 'focus-tracker'); ?></p>
                    </div>
                    <div data-target-pages="edit"></div>
                    <fieldset class="ojp-fieldset">
                        <legend><?php esc_html_e('가중치', 'focus-tracker'); ?></legend>
                        <div class="ftk-weights">
                            <?php foreach (array('focus' => '화면 활성', 'selfreg' => '복귀', 'activity' => '입력·제출') as $key => $label): ?>
                            <div class="ojp-field">
                                <label for="ftk-edit-weight-<?php echo esc_attr($key); ?>"><?php echo esc_attr($label); ?></label>
                                <input class="ojp-input" id="ftk-edit-weight-<?php echo esc_attr($key); ?>" type="number" step="0.5" min="0" max="100" data-field="edit-weight-<?php echo esc_attr($key); ?>" required>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <div class="ojp-form-actions">
                        <button type="submit" class="ojp-button ojp-button--primary" data-action="save-activity"><?php esc_html_e('변경 저장', 'focus-tracker'); ?></button>
                        <button type="button" class="ojp-button ojp-button--plain" data-action="cancel-edit"><?php esc_html_e('취소', 'focus-tracker'); ?></button>
                    </div>
                </form>
            </section>

            <section class="ojp-workspace__main ftk-section ftk-observation-roster" data-field="scores-panel" aria-labelledby="ftk-scores-title" hidden>
                <h2 id="ftk-scores-title" data-field="scores-title"></h2>
                <p class="ojp-muted">화면 활성·복귀·입력 신호는 관찰 근거입니다. 기록만으로 집중력이나 풀이의 질을 판단할 수 없습니다.</p>
                <details><summary>배포 범위와 관찰 지표 해석</summary>
                <dl class="ftk-scope" data-field="roster-scope"></dl>
                <p class="ojp-muted"><?php esc_html_e('진행 중 지표는 변합니다. 관측 자료가 없거나 일부 누락된 경우 성적으로 해석하지 마세요. 자료·실습·게임·토론 등 코드 편집 신호를 지원하지 않는 페이지의 입력·제출 활동률은 미평가입니다. 유효한 가중치가 있는 화면 활성·복귀 기록으로 참여 지표를 계산하며, 평가할 항목이 없으면 참여 지표도 미평가입니다.', 'focus-tracker'); ?></p>
                </details>
                <div class="ojp-form-actions" data-field="roster-tools"></div>
                <div class="ojp-table-wrap">
                    <table class="ojp-table">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('학생', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('화면 활성률', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('이탈 횟수', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('평균 복귀시간', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('입력·제출 활동률', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('참여 지표', 'focus-tracker'); ?></th>
                                <th scope="col"><?php esc_html_e('기록 상태', 'focus-tracker'); ?></th>
                                <th scope="col"><span class="ojp-visually-hidden"><?php esc_html_e('작업', 'focus-tracker'); ?></span></th>
                            </tr>
                        </thead>
                        <tbody data-field="scores-body"></tbody>
                    </table>
                </div>
            </section>

            <section class="ojp-workspace__inspector ftk-section ftk-observation-evidence" id="ftk-inline-record" data-field="timeline-panel" aria-labelledby="ftk-timeline-title" hidden>
                <div class="ojp-section-heading">
                    <h2 id="ftk-timeline-title" data-field="timeline-title"></h2>
                    <button type="button" class="ojp-button ojp-button--plain ojp-button--small" data-action="close-timeline"><?php esc_html_e('닫기', 'focus-tracker'); ?></button>
                </div>
                <div data-field="timeline-chart" class="ftk-timeline-chart"></div>
            </section>
            <section id="ftk-teacher-statistics" class="ftk-section ftk-statistics" data-ftk-statistics data-mode="teacher" data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>" hidden></section>
        </div>
        <?php

        return Page_Response::make(__('집중도 관찰', 'focus-tracker'), (string) ob_get_clean());
    }
}
