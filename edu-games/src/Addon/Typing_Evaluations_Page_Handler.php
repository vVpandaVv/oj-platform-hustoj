<?php
declare(strict_types=1);

namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;

final class Typing_Evaluations_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $config = array(
            'restUrl' => esc_url_raw(rest_url('edu-games/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'workflowResultUrl' => home_url('/assessments/result'),
            'workflowAvailable' => interface_exists('\\CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonAssessmentWorkflowManifestBuilderV1'),
            'iconsUrl' => EDU_GAMES_URL . 'assets/shell/icons.svg',
            'studentUrl' => home_url('/oj-addons/edu-games/games/code-typing'),
            'timezone' => function_exists('wp_timezone_string') ? (string) wp_timezone_string() : 'UTC',
            'participationAssets' => \EduGames\Typing\Participation::assets(),
        );

        return Page_Response::console(__('코드 타이핑 평가', 'edu-games'), self::render($config));
    }

    /** D-017 배포본 선택: options are filled by the script (전체 그룹 + each deployed group of this evaluation). */
    private static function deployment_select(string $scope): string {
        $extra = $scope === 'evaluate' ? ' data-result-group' : '';
        return '<label class="ete-deployment"><span>배포본</span><select class="ojp-select" data-deployment-select' . $extra . '><option value="">전체 그룹</option></select></label>';
    }

    /** Static shell only; the registered REST endpoints own authorization and data. */
    public static function render(array $config): string {
        ob_start();
        ?>
        <section class="edu-typing-evaluations ojp-workspace ojp-workspace--review" data-ojp-density="compact" data-typing-evaluations data-config="<?php echo esc_attr(wp_json_encode($config)); ?>">
            <header class="ojp-workspace__header ete-workspace-header" data-ojp-workbar>
                <div class="ojp-workspace__identity ete-heading" data-view-toolbar="list" data-assessment-toolbar>
                    <h2 id="ete-list-title" tabindex="-1">코드 타이핑 평가</h2>
                    <div class="ojp-workspace__actions ete-actions">
                        <button type="button" class="ojp-button ojp-button--primary" data-action="new">새 평가</button>
                        <button type="button" class="ojp-button" data-action="refresh-list" aria-label="평가 목록 새로고침" title="평가 목록 새로고침" data-icon="refresh-cw"></button>
                    </div>
                </div>
                <div class="ojp-workspace__identity ete-heading" data-view-toolbar="create" hidden>
                    <a class="ojp-back-link" href="<?php echo esc_url(home_url('/oj-console/addons/edu-games/typing-evaluations')); ?>" data-editor-back><span aria-hidden="true">←</span> 평가 목록</a>
                    <h2 id="ete-create-title" data-field="create-title" tabindex="-1">새 평가</h2>
                </div>
                <div class="ojp-workspace__identity ete-heading" data-view-toolbar="results" hidden>
                    <a class="ojp-back-link" href="<?php echo esc_url(home_url('/oj-console/addons/edu-games/typing-evaluations')); ?>" data-header-back><span aria-hidden="true">←</span> <span data-field="back-label">평가 목록</span></a>
                    <div class="ete-result-heading"><h2 id="ete-results-title" data-field="results-title" tabindex="-1">평가 결과</h2><span data-field="evaluation-status"></span></div>
                    <div class="ojp-workspace__actions ete-actions">
                        <button type="button" class="ojp-button ojp-button--tinted" data-action="edit-evaluation" aria-label="평가 수정" title="평가 수정"><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#edit"></use></svg><span>평가 수정</span></button>
                        <button type="button" class="ojp-button ojp-button--tinted" data-action="change-status" data-field="status-button" disabled>배포</button>
                        <button type="button" class="ojp-button" popovertarget="ete-result-tools" aria-label="결과 도구" title="결과 도구" data-icon="ellipsis"></button>
                        <div id="ete-result-tools" class="ete-tool-menu" popover="auto" role="group" aria-label="결과 도구">
                        <strong data-field="result-tool-title"></strong>
                        <button type="button" class="ojp-button" data-action="publish-results">공개 상태·참여 링크</button>
                        <button type="button" class="ojp-button" data-action="copy-evaluation">새 평가로 복사</button>
                        <button type="button" class="ojp-button ojp-button--tinted" data-action="compare"><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#list"></use></svg>새 기준 비교</button>
                        </div>
                    </div>
                </div>
            </header>
            <?php /* D-017: the standard seven phases. 평가 = automatic score per learner and score approval; 보고서 = feedback, 특기사항, publishing and printing. */ ?>
            <nav class="ojp-assessment-steps" data-ojp-teacher-phases="v1" data-assessment-steps aria-label="평가 단계" hidden>
                <button type="button" data-action="stage" data-stage="criteria" aria-controls="ete-criteria" aria-current="step">평가 기준</button>
                <button type="button" data-action="stage" data-stage="design" aria-controls="ete-design" disabled>활동 설계</button>
                <button type="button" data-action="stage" data-stage="overview" disabled>검토</button>
                <button type="button" data-action="stage" data-stage="deploy" disabled>배포</button>
                <button type="button" data-action="stage" data-stage="receipts" disabled>제출 현황</button>
                <button type="button" data-action="stage" data-stage="evaluate" disabled>평가</button>
                <button type="button" data-action="stage" data-stage="results" disabled>보고서</button>
            </nav>
            <noscript><p class="ojp-notice ojp-notice--warning">평가 화면을 불러오려면 JavaScript가 필요합니다.</p></noscript>
            <p class="ete-message" data-field="message" role="status" aria-live="polite" aria-atomic="true"></p>

            <section class="ojp-workspace__section ete-section" data-view="list" aria-labelledby="ete-list-title">
                <div class="ojp-workspace__toolbar ete-shelf-tools">
                <nav class="ojp-tabs ete-shelves" aria-label="평가 보관함">
                    <?php foreach (['draft'=>'작업본','deployed'=>'배포','archive'=>'보관'] as $key=>$label): ?>
                    <a class="ojp-tab" data-action="list-shelf" data-shelf="<?php echo esc_attr($key); ?>" href="?typingShelf=<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?> <b></b></a>
                    <?php endforeach; ?>
                </nav>
                <?php if (function_exists('do_action')) do_action('oj_assessment_share_upload_button', 'edu-games-typing'); ?>
                </div>
                <div data-field="evaluations" aria-busy="true"><p class="ete-state" role="status">평가 목록을 불러오는 중입니다.</p></div>
                <nav class="ete-pagination" data-field="list-pagination" aria-label="평가 목록 페이지" hidden></nav>
            </section>

            <section class="ojp-workspace__section ete-section" data-view="create" aria-labelledby="ete-create-title" hidden>
                <p class="ete-edit-policy" data-field="edit-policy" role="status" hidden></p>
                <form id="ete-create-form" data-field="create-form">
                    <fieldset class="ete-form-controls" data-field="create-controls">
                        <legend data-field="editor-legend">평가 기준</legend>
                        <div class="ojp-form-stack ete-settings" id="ete-criteria" data-editor-pane="criteria">
                            <div class="ojp-field ete-title-field"><label for="ete-title">평가명</label><input class="ojp-input" id="ete-title" name="title" type="text" maxlength="191" required></div>
                            <div class="ojp-field"><label for="ete-language">언어</label><select class="ojp-select" id="ete-language" name="language" required disabled><option value="">불러오는 중</option></select></div>
                            <div class="ojp-field"><label for="ete-duration">평가 시간</label><select class="ojp-select" id="ete-duration" name="durationSeconds"><option value="60">1분</option><option value="180">3분</option><option value="300">5분</option><option value="600">10분</option></select></div>
                            <div class="ojp-field"><label for="ete-accuracy">최소 정확도 (%)</label><input class="ojp-input" id="ete-accuracy" name="minAccuracy" type="number" min="70" max="100" step="1" value="95" required></div>
                            <div class="ojp-field"><label for="ete-attempts">최대 응시 횟수</label><select class="ojp-select" id="ete-attempts" name="maxAttempts"><option value="1">1회</option><option value="2">2회</option><option value="3">3회</option></select></div>
                            <div class="ojp-field"><label for="ete-scoring">채점 기준</label><select class="ojp-select" id="ete-scoring" name="version"><option value="typing-verified-v5">v5 · 줄별 공백 반영·수정 후 정확도</option><option value="typing-verified-v4">v4 · 공백 포함·수정 후 정확도</option><option value="typing-verified-v3">v3 · 공백 제외·수정 전 정확도</option><option value="typing-verified-v2">v2 · 이전 연속 일치</option></select></div>
                            <div class="ojp-field"><label for="ete-line-ending">줄 끝 입력</label><select class="ojp-select" id="ete-line-ending" name="lineEnding"><option value="enter">Enter만</option><option value="space-enter">Enter·Space 동일</option></select></div>
                            <fieldset class="ete-rubric" data-field="rubric"><legend>루브릭 점수 (선택)</legend>
                                <div data-field="rubric-criteria"></div>
                            </fieldset>
                        </div>
                        <div class="ojp-workspace__body ete-selection-grid" id="ete-design" data-editor-pane="design" hidden>
                            <div class="ete-picker ete-target-summary">
                                <div><strong>배포 대상</strong><p data-field="target-summary" role="status">그룹을 고르지 않았습니다.</p></div>
                                <button type="button" class="ojp-button" data-action="open-targets" data-field="targets-button" aria-haspopup="dialog" aria-controls="ete-deploy-sheet">배포 대상 고르기</button>
                            </div>
                            <fieldset class="ete-picker" data-field="samples-picker">
                                <legend>평가 지문 <span class="ete-count" data-field="sample-count">0개 선택</span></legend>
                                <div class="ete-check-list" data-field="samples" aria-busy="true"></div>
                                <p class="ete-message" data-field="samples-message" role="status"></p>
                                <div class="ete-order" data-field="sample-order"></div>
                            </fieldset>
                        </div>
                        <div class="ete-actions ete-form-actions">
                            <button type="button" class="ojp-button ojp-button--plain" data-action="cancel-create">취소</button>
                            <button type="button" class="ojp-button ojp-button--primary" data-action="editor-next">다음</button>
                            <button type="submit" class="ojp-button ojp-button--primary" data-field="create-submit" hidden disabled>저장</button>
                        </div>
                    </fieldset>
                    <p class="ete-message" data-field="create-message" role="status" aria-live="polite"></p>
                </form>
            </section>

            <?php /* D-015 T3 deploy sheet: group → period → confirm. Period inputs stay part of the editor form for the existing save contract. */ ?>
            <dialog class="ojp-side-sheet ete-deploy-sheet" id="ete-deploy-sheet" data-field="deploy-sheet" aria-labelledby="ete-deploy-title">
                <div class="ojp-side-sheet__head"><h2 id="ete-deploy-title" data-field="deploy-sheet-title">배포 대상과 기간</h2><button type="button" class="ojp-icon-button ete-sheet-close" data-ojp-dialog-close data-action="cancel-deploy" aria-label="닫기">✕</button></div>
                <div class="ojp-side-sheet__body">
                    <fieldset class="ete-sheet-section ete-picker" data-field="contexts-picker">
                        <legend>그룹 <small>(여러 개 고를 수 있음)</small> <span class="ete-count" data-field="context-count">0개 선택</span></legend>
                        <div class="ete-check-list" data-field="contexts" aria-busy="true"></div>
                        <p class="ete-message" data-field="contexts-message" role="status"></p>
                        <button type="button" class="ojp-button ojp-button--small" data-action="more-contexts" hidden>그룹 더 보기</button>
                    </fieldset>
                    <fieldset class="ete-sheet-section ete-entry-window"><legend>기간 (선택)</legend>
                        <label>시작 <input class="ojp-input" type="datetime-local" name="opensLocal" form="ete-create-form"></label>
                        <label>마감 <input class="ojp-input" type="datetime-local" name="closesLocal" form="ete-create-form"></label>
                        <small>비워 두면 직접 열고 마감할 때까지 응시할 수 있습니다. 모든 그룹이 같은 기간을 씁니다. 사이트 시간대: <?php echo esc_html($config['timezone']??'UTC'); ?></small>
                    </fieldset>
                    <section class="ete-sheet-section" aria-labelledby="ete-deploy-confirm-title">
                        <h3 id="ete-deploy-confirm-title">확인</h3>
                        <p class="ojp-notice" data-field="deploy-details" role="status"></p>
                        <p class="ete-message" data-field="deploy-message" role="status" aria-live="polite"></p>
                    </section>
                </div>
                <div class="ojp-side-sheet__foot">
                    <button type="button" class="ojp-button" data-ojp-dialog-close data-action="cancel-deploy">취소</button>
                    <button type="button" class="ojp-button ojp-button--primary" data-action="confirm-deploy" data-field="deploy-confirm">확인</button>
                </div>
            </dialog>

            <section class="ojp-workspace__section ete-section" data-view="overview" aria-label="활동 개요" hidden>
                <h3>활동 개요</h3><dl class="ete-overview" data-field="overview"></dl>
            </section>
            <?php /* D-017 deploy step: every group this evaluation is deployed to, one row each. All groups share the evaluation's window and status. */ ?>
            <section class="ojp-workspace__section ete-section" data-view="deploy" aria-labelledby="ete-deploy-list-title" hidden>
                <div class="ete-stage-head">
                    <div class="ete-stage-title"><h3 id="ete-deploy-list-title">배포</h3><span class="ete-meta" data-field="deploy-count" role="status"></span></div>
                    <div class="ojp-workspace__actions ete-actions">
                        <button type="button" class="ojp-button" data-action="refresh-deployments" data-icon="refresh-cw" title="배포 목록 새로고침" aria-label="배포 목록 새로고침"></button>
                        <button type="button" class="ojp-button ojp-button--primary" data-action="new-deployment" aria-haspopup="dialog" aria-controls="ete-deploy-sheet">새 배포</button>
                    </div>
                </div>
                <div data-field="deployments" aria-busy="false"></div>
            </section>
            <section class="ojp-workspace__section ete-section" data-view="receipts" aria-labelledby="ete-receipts-title" hidden>
                <h3 id="ete-receipts-title" class="ete-sr-only">제출 현황</h3>
                <div class="ete-filter-row" role="group" aria-label="제출 현황 조회 조건">
                    <?php echo self::deployment_select('receipts'); ?>
                    <label class="ete-search"><span class="ete-sr-only">학생 이름 검색</span><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#search"></use></svg><input class="ojp-input" type="search" data-receipt-search maxlength="100" placeholder="학생 이름 검색"></label>
                    <label><span class="ete-sr-only">제출 여부</span><select class="ojp-select" data-receipt-status><option value="all">전체</option><option value="submitted">제출</option><option value="running">진행 중</option><option value="absent">미제출</option></select></label>
                    <button type="button" class="ojp-button" data-action="refresh-receipts" data-icon="refresh-cw" title="제출 현황 새로고침" aria-label="제출 현황 새로고침"></button>
                </div>
                <p class="ete-meta" data-field="receipt-count" role="status"></p>
                <div data-field="receipts" aria-busy="false"></div>
                <nav class="ete-pagination" data-field="receipt-pages" aria-label="제출 현황 페이지" hidden></nav>
            </section>
            <section class="ojp-workspace__section ete-section" data-project-controls aria-labelledby="ete-results-title" hidden>
                <p class="ete-meta" data-field="evaluation-meta"></p>
                <p class="ete-archive-banner" data-field="archive-banner" hidden>보관한 평가 · 학생에게 숨김</p>
                <div class="ete-sharebar" data-field="sharebar" role="group" aria-label="학생 참여 링크">
                    <button type="button" class="ojp-button" data-action="copy-student-link" data-field="share-button" disabled><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#copy"></use></svg>참여 링크 복사</button>
                    <a class="ojp-button ojp-button--plain" data-field="student-link" target="_blank" rel="noopener" hidden><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#external-link"></use></svg>참여 페이지</a>
                    <span class="ete-message" data-field="share-status" role="status" aria-live="polite"></span>
                    <input class="ojp-input ete-share-url" data-field="share-url" type="text" readonly aria-label="학생 참여 주소" hidden>
                </div>
            </section>
            <?php /* Typing results are scored automatically and each learner sees only their own record; this dialog explains that rule and holds the share link. */ ?>
            <dialog class="ete-attempts ete-publish-dialog" data-field="publish-dialog" aria-labelledby="ete-publish-title">
                <div class="ete-heading"><h3 id="ete-publish-title" tabindex="-1">공개 상태·참여 링크</h3><button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="close-publish" data-icon="x" title="닫기" aria-label="닫기"></button></div>
                <p class="ojp-notice" data-field="publish-state"></p>
                <div data-field="publish-share"></div>
            </dialog>

            <?php /* D-017 평가: automatic score per learner (scoring unchanged) and score approval only. Feedback and 특기사항 are written in 보고서. */ ?>
            <section class="ojp-workspace__section ete-section" data-view="evaluate" aria-labelledby="ete-evaluate-title" hidden>
                <div class="ete-filter-row" role="group" aria-label="배포본 선택"><?php echo self::deployment_select('evaluate'); ?></div>
                <div class="ete-stage-head">
                    <div class="ete-stage-title"><h3 id="ete-evaluate-title">학생 제출 평가</h3><span class="ete-meta" data-field="evaluate-meta" role="status"></span></div>
                    <div class="ojp-bulk-approve ete-bulk" role="toolbar" aria-label="점수 일괄 처리" data-field="bulk-bar">
                        <button type="button" class="ojp-button" data-action="bulk-score" data-bulk-button>점수 일괄 승인</button>
                        <button type="button" class="ojp-button" data-action="export" data-field="export-button" disabled><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#download"></use></svg>점수 다운로드 (CSV)</button>
                        <button type="button" class="ojp-button" data-action="refresh-results" data-icon="refresh-cw" title="평가 결과 새로고침" aria-label="평가 결과 새로고침"></button>
                        <span class="ojp-bulk-approve__count" data-field="bulk-count" role="status" aria-live="polite">선택 0명 / 전체 0명</span>
                        <button type="button" class="ojp-button ojp-button--plain" data-action="clear-selection" hidden>선택 해제</button>
                    </div>
                </div>
                <div class="ete-summary" data-field="summary" role="group" aria-label="전체 평가 현황"></div>
                <div class="ojp-workspace__toolbar ete-result-tools" aria-label="결과 조회 조건">
                    <label class="ete-search"><span class="ete-sr-only">학생 검색</span><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#search"></use></svg><input class="ojp-input" type="search" data-result-search maxlength="100" placeholder="학생 이름 · ID 검색"></label>
                    <label><span class="ete-sr-only">결과 판정</span><select class="ojp-select" data-result-quality><option value="all">모든 판정</option><option value="qualified">기준 충족</option><option value="below">기준 미달</option><option value="review">전송 확인</option></select></label>
                    <label class="ete-mobile-sort"><span class="ete-sr-only">정렬</span><select class="ojp-select" data-result-order><option value="name:asc">이름순</option><option value="name:desc">이름 역순</option><option value="cpm:desc">CPM 높은 순</option><option value="cpm:asc">CPM 낮은 순</option><option value="accuracy:desc">정확도 높은 순</option><option value="accuracy:asc">정확도 낮은 순</option><option value="status:asc">응시 상태순</option><option value="status:desc">응시 상태 역순</option></select></label>
                    <button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="reset-filters" data-icon="x" title="조회 조건 초기화" aria-label="조회 조건 초기화"></button>
                    <span class="ete-result-stamp" data-field="result-stamp" role="status" aria-live="polite"></span>
                </div>
                <div data-field="results" aria-busy="false"></div>
                <nav class="ete-pagination" data-field="pagination" aria-label="참여자 페이지" hidden></nav>
            </section>

            <?php /* D-017 보고서: feedback and 특기사항 are written and approved separately per learner, then published; one printed sheet per learner. */ ?>
            <section class="ojp-workspace__section ete-section" data-view="results" aria-labelledby="ete-report-title" hidden>
                <div class="ete-filter-row" role="group" aria-label="배포본 선택"><?php echo self::deployment_select('report'); ?></div>
                <div class="ete-stage-head">
                    <div class="ete-stage-title"><h3 id="ete-report-title">학생별 보고서</h3><span class="ete-meta" data-field="report-meta" role="status"></span></div>
                    <div class="ojp-bulk-approve ete-bulk" role="toolbar" aria-label="보고서 일괄 처리" data-field="report-bar">
                        <button type="button" class="ojp-button" data-action="bulk-feedback" data-bulk-button>피드백 일괄 승인</button>
                        <button type="button" class="ojp-button" data-action="bulk-note" data-bulk-button>특기사항 일괄 승인</button>
                        <button type="button" class="ojp-button ojp-button--primary" data-action="bulk-publish" data-field="publish-button" data-bulk-button disabled>결과 일괄 공개</button>
                        <label class="ete-check-row"><input class="ojp-input" type="checkbox" data-include-student-work> <span>학생 작성 내용 포함</span></label>
                        <button type="button" class="ojp-button" data-action="print-reports" data-bulk-button>학생별 보고서 출력</button>
                        <button type="button" class="ojp-button" data-action="refresh-results" data-icon="refresh-cw" title="보고서 새로고침" aria-label="보고서 새로고침"></button>
                        <span class="ojp-bulk-approve__count" data-field="report-count" role="status" aria-live="polite">선택 0명 / 전체 0명</span>
                        <button type="button" class="ojp-button ojp-button--plain" data-action="clear-selection" hidden>선택 해제</button>
                    </div>
                </div>
                <div class="ojp-workspace__body ete-report-layout">
                    <div class="ete-report-list" role="group" aria-label="학생 목록">
                        <div class="ete-report-list__tools">
                            <label class="ete-search"><span class="ete-sr-only">학생 이름 검색</span><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#search"></use></svg><input class="ojp-input" type="search" data-report-search maxlength="100" placeholder="학생 이름 검색"></label>
                            <label><span class="ete-sr-only">보고서 상태</span><select class="ojp-select" data-report-filter><option value="all">모든 학생</option><option value="score">점수 미승인</option><option value="feedback">피드백 미승인</option><option value="note">특기사항 미승인</option><option value="publish">미공개 · 공개 후 수정</option></select></label>
                            <label class="ete-check-row"><input class="ojp-input" type="checkbox" data-select-report-all> <span>보이는 학생 모두 선택</span></label>
                        </div>
                        <ul class="ete-report-students" data-field="report-students" aria-label="학생별 보고서 상태" aria-busy="false"></ul>
                    </div>
                    <div class="ete-report-panel" data-field="report-panel"></div>
                </div>
            </section>
            <dialog class="ete-attempts ete-bulk-dialog" data-field="bulk-dialog" aria-labelledby="ete-bulk-title">
                <div class="ete-heading"><h3 id="ete-bulk-title" data-field="bulk-title" tabindex="-1">일괄 처리</h3><button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="bulk-cancel" data-icon="x" title="닫기" aria-label="닫기"></button></div>
                <div data-field="bulk-body"></div>
                <div class="ete-actions ete-bulk-actions"><button type="button" class="ojp-button" data-action="bulk-cancel" data-field="bulk-cancel">취소</button><button type="button" class="ojp-button ojp-button--primary" data-action="bulk-confirm" data-field="bulk-confirm">확인</button></div>
            </dialog>
            <dialog class="ete-attempts" data-field="attempts-section" aria-labelledby="ete-attempts-title">
                <div class="ete-heading"><h3 id="ete-attempts-title" data-field="attempts-title" tabindex="-1">응시 기록</h3><button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="close-attempts" data-icon="x" title="응시 기록 닫기" aria-label="응시 기록 닫기"></button></div>
                <div data-field="attempts" aria-busy="false"></div>
            </dialog>
            <dialog class="ete-attempts ete-comparison-dialog" data-field="comparison-dialog" aria-labelledby="ete-comparison-title">
                <div class="ete-heading"><div><h3 id="ete-comparison-title" tabindex="-1" data-field="comparison-title">새 기준 비교</h3><p class="ete-meta">v5 줄별 공백 반영 · 수정 후 정확도 · 기존 성적 변경 없음</p></div><button type="button" class="ojp-button ojp-button--plain ete-icon-button" data-action="close-comparison" data-icon="x" title="비교 닫기" aria-label="비교 닫기"></button></div>
                <div class="ojp-workspace__actions ete-actions"><span class="ete-message" data-field="comparison-progress" role="status" aria-live="polite"></span><button type="button" class="ojp-button ojp-button--tinted" data-action="export-comparison"><svg class="ete-icon" aria-hidden="true"><use href="<?php echo esc_url($config['iconsUrl']); ?>#download"></use></svg>비교 CSV</button></div>
                <p class="ete-meta">현재 페이지 비교 · CSV는 전체 학생. 원래 시간·줄 끝 설정과 저장된 입력을 사용합니다. 미수신 입력·멈춘 시간은 복구하지 않습니다.</p>
                <div class="ete-comparison-scroll" data-field="comparison-results"></div>
            </dialog>
        </section>
        <?php
        return (string) ob_get_clean().\EduGames\Typing\Participation::assetsHtml();
    }
}
