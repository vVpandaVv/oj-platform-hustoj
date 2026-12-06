<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjCodeLab\Projects\Project_Access;
use OjCodeLab\Projects\Project_Repository;
use OjCodeLab\Support\Shared_Content;
use OjCodeLab\Support\Worker_Script_Route;

/**
 * Page shells for project assignments (1.5.0). All data comes from the
 * project REST routes; these handlers only emit markup and configuration.
 *
 * - list:      the learner's assigned projects;
 * - workspace: one project notebook (lab.js in format 3 + project-lab.js);
 * - console:   the teacher's templates, assignments, roster and grading.
 */
final class Project_Pages implements AddonPageHandlerV1 {
    public function __construct(private string $page) {}

    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        return match ($this->page) {
            'workspace' => self::workspace($request),
            'verify' => self::verify($request),
            'console' => self::console($request, 'assignments'),
            'console-templates' => self::console($request, 'templates'),
            default => self::learner_list(),
        };
    }

    private static function base_config(): array {
        return array(
            'userId' => get_current_user_id(),
            'restUrl' => esc_url_raw(rest_url('oj-code-lab/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'listUrl' => esc_url_raw(home_url('/oj-addons/oj-code-lab/projects')),
            'workspaceUrl' => esc_url_raw(home_url('/oj-addons/oj-code-lab/project')),
            'verifyUrl' => esc_url_raw(home_url('/oj-addons/oj-code-lab/verify')),
        );
    }

    private static function learner_list(): AddonPageResponseV1 {
        ob_start();
        ?>
        <div class="ocl-projects ojp-workspace ojp-workspace--list" data-ui-rebuild="20261204" data-ocl-projects data-config="<?php echo esc_attr((string) wp_json_encode(self::base_config())); ?>">
            <header class="ojp-workspace__header">
                <div>
                    <p class="ojp-eyebrow"><?php esc_html_e('코드 실습실', 'oj-code-lab'); ?></p>
                    <h1><?php esc_html_e('프로젝트', 'oj-code-lab'); ?></h1>
                </div>
            </header>
            <?php Notebook_Shell::learner_tabs('projects'); ?>
            <p class="ocl-status-line" data-field="status" role="status" aria-live="polite"><?php esc_html_e('불러오는 중…', 'oj-code-lab'); ?></p>
            <div class="ocl-project-grid" data-field="list"></div>
        </div>
        <?php
        return Page_Response::console(__('프로젝트', 'oj-code-lab'), (string) ob_get_clean());
    }

    private static function workspace(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $query = $request->query();
        $id = is_string($query['id'] ?? null) ? strtolower($query['id']) : '';
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            ob_start();
            ?>
            <div class="ocl-projects ojp-workspace ojp-workspace--list" data-ui-rebuild="20261204">
                <?php Notebook_Shell::learner_tabs('projects'); ?>
                <p class="ojp-notice"><?php esc_html_e('프로젝트를 찾을 수 없습니다.', 'oj-code-lab'); ?> <a class="ojp-action-link" href="<?php echo esc_url(home_url('/oj-addons/oj-code-lab/projects')); ?>"><?php esc_html_e('프로젝트 목록으로', 'oj-code-lab'); ?></a></p>
            </div>
            <?php
            return Page_Response::console(__('프로젝트', 'oj-code-lab'), (string) ob_get_clean());
        }
        $config = array_merge(self::base_config(), array(
            'editor' => Runtime_Bridge::editor_config(),
            'workerUrl' => esc_url_raw(Worker_Script_Route::url()),
            'notebookPath' => '/my-projects/' . $id,
            'projectId' => $id,
            'formatVersion' => 3,
            // Graded work: the learning chat is not attached to project notebooks.
            'chat' => false,
        ));
        ob_start();
        ?>
        <div class="ocl-lab ocl-project ojp-workspace ojp-workspace--editor" data-ui-rebuild="20261204" data-ocl-lab data-ocl-project data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>">
            <?php Notebook_Shell::toolbar(true); ?>
            <details class="ocl-mission-info"><summary>과제 정보 <span data-field="project-context"></span></summary>
                <dl class="ocl-mission-meta">
                    <div><dt><?php esc_html_e('마감', 'oj-code-lab'); ?></dt><dd data-field="due">-</dd></div>
                    <div><dt><?php esc_html_e('체크', 'oj-code-lab'); ?></dt><dd data-field="check-progress">-</dd></div>
                    <div><dt><?php esc_html_e('제출', 'oj-code-lab'); ?></dt><dd data-field="submit-count">-</dd></div>
                    <div><dt><?php esc_html_e('결과', 'oj-code-lab'); ?></dt><dd data-field="result">-</dd></div>
                </dl>
            </details>
            <?php // 1.5.1: the mission guide sits beside the notebook (one step at a time) instead of in a modal. ?>
            <div class="ocl-project-layout ojp-workspace__body" data-field="layout">
                <aside class="ocl-guide ojp-workspace__sidebar" id="ocl-project-guide" data-field="guide" aria-label="<?php esc_attr_e('미션 가이드', 'oj-code-lab'); ?>">
                    <p class="ocl-empty"><?php esc_html_e('불러오는 중…', 'oj-code-lab'); ?></p>
                </aside>
                <div class="ocl-project-main ojp-workspace__main">
                    <?php Notebook_Shell::workspace(); ?>
                </div>
            </div>
            <?php foreach (array('rubric' => __('평가 기준', 'oj-code-lab'), 'history' => __('제출 기록', 'oj-code-lab'), 'submit' => __('제출하기', 'oj-code-lab'), 'publication'=>__('공개된 평가 결과','oj-code-lab')) as $sheet => $title) : ?>
                <dialog class="ocl-sheet" data-sheet="<?php echo esc_attr($sheet); ?>" aria-labelledby="ocl-sheet-title-<?php echo esc_attr($sheet); ?>">
                    <div class="ocl-sheet-header">
                        <h2 id="ocl-sheet-title-<?php echo esc_attr($sheet); ?>"><?php echo esc_html($title); ?></h2>
                        <button type="button" class="ojp-button ojp-button--plain ojp-button--small" data-sheet-close><?php esc_html_e('닫기', 'oj-code-lab'); ?></button>
                    </div>
                    <div class="ocl-sheet-body" data-sheet-body></div>
                </dialog>
            <?php endforeach; ?>
        </div>
        <?php
        return Page_Response::console(__('프로젝트', 'oj-code-lab'), (string) ob_get_clean());
    }

    /** 1.7.0 teacher-browser execution check: runs queued submissions one by one in this tab. */
    private static function verify(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $query = $request->query();
        $id = is_string($query['project'] ?? null) ? strtolower($query['project']) : '';
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            return Page_Response::console(__('제출물 확인 실행', 'oj-code-lab'), '<p class="ojp-notice">' . esc_html__('과제를 찾을 수 없습니다.', 'oj-code-lab') . '</p>');
        }
        $config = array_merge(self::base_config(), array('projectId' => $id, 'workerUrl' => esc_url_raw(Worker_Script_Route::url())));
        ob_start();
        ?>
        <div class="ocl-verify" data-ocl-verify data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>">
            <header class="ojp-workspace__header">
                <div>
                    <p class="ojp-eyebrow" data-field="context"><?php esc_html_e('프로젝트 과제', 'oj-code-lab'); ?></p>
                    <h1><?php esc_html_e('제출물 확인 실행', 'oj-code-lab'); ?> · <span data-field="title"></span></h1>
                </div>
            </header>
            <div class="ocl-verify-bar">
                <button type="button" class="ojp-button ojp-button--primary ojp-button--small" data-action="start" disabled><?php esc_html_e('확인 시작', 'oj-code-lab'); ?></button>
                <button type="button" class="ojp-button ojp-button--small" data-action="stop" disabled><?php esc_html_e('멈추기', 'oj-code-lab'); ?></button>
                <span class="ocl-check"><input type="checkbox" id="ocl-verify-retry" data-field="retry"><label for="ocl-verify-retry"><?php esc_html_e('확인에 실패한 제출도 다시 실행', 'oj-code-lab'); ?></label></span>
            </div>
            <p class="ocl-status-line" data-field="status" role="status" aria-live="polite"></p>
            <ol class="ocl-verify-list" data-field="list"></ol>
            <p class="ocl-help"><?php esc_html_e('이 탭의 브라우저에서 학생 코드와 숨은 검증 코드를 차례로 실행합니다. 점수는 매기지 않으며, 결과는 평가 화면의 실행 정확성 제안과 AI 초안의 근거로 쓰입니다. 처음 실행할 때 외부 CDN에서 Python 실행 환경을 받습니다.', 'oj-code-lab'); ?></p>
        </div>
        <?php
        return Page_Response::console(__('제출물 확인 실행', 'oj-code-lab'), (string) ob_get_clean());
    }

    /**
     * D-011: the teacher console has two list segments, 프로젝트 과제
     * (assigned projects) and 과제 템플릿, on two console routes. One
     * template (?view=editor) or one assignment (?view=assignment, the
     * grading workbench) is an item page: a back link above the title and
     * data-ojp-item-nav so the platform draws no list segments there.
     */
    private static function console(AddonPageRequestV1 $request, string $list): AddonPageResponseV1 {
        $query = $request->query();
        $view = is_string($query['view'] ?? null) ? $query['view'] : '';
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        $item = '' !== $id && in_array($view, array('editor', 'assignment'), true) ? $view : '';
        $assignmentsUrl = home_url('/oj-console/addons/oj-code-lab/projects');
        $templatesUrl = home_url('/oj-console/addons/oj-code-lab/projects/templates');
        $listHeading = 'templates' === $list ? __('과제 템플릿', 'oj-code-lab') : __('프로젝트 과제', 'oj-code-lab');
        $config = array_merge(self::base_config(), array(
            'listView' => $list,
            'listHeading' => $listHeading,
            'assignmentsUrl' => esc_url_raw($assignmentsUrl),
            'templatesUrl' => esc_url_raw($templatesUrl),
        ));
        if ('editor' === $item) {
            $heading = ($query['stage'] ?? '') === 'overview' ? __('활동 개요', 'oj-code-lab') : __('템플릿 편집', 'oj-code-lab');
            $back = array($templatesUrl, __('과제 템플릿', 'oj-code-lab'));
        } elseif ('assignment' === $item) {
            $heading = __('프로젝트 과제', 'oj-code-lab');
            $back = array($assignmentsUrl, __('프로젝트 과제', 'oj-code-lab'));
        } else {
            $heading = $listHeading;
            $back = null;
        }
        $sharedWidth = class_exists(\CodingPanda\OjPlatform\Ui\View\AssessmentShell::class);
        $wide = !$sharedWidth && 'wide' === ($query['width'] ?? '');
        $classes = 'ocl-console ocl-projects-admin' . ($wide ? ' ocl-console--wide' : '');
        ob_start();
        ?>
        <div class="<?php echo esc_attr($classes); ?> ojp-workspace ojp-workspace--review" data-ui-rebuild="20261204" data-ocl-projects-admin data-ojp-teacher-workspace="compact" data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>"<?php echo '' !== $item ? ' data-ojp-item-nav' : ''; ?>>
            <header class="ojp-workspace__header ocl-project-workbar" data-ojp-workbar data-ojp-assessment-shell>
                <div>
                    <?php if ($back) : // D-017: one 「← 목록」 back link above the title, as on 활동지 평가. ?>
                        <a class="ojp-back-link ojp-action-link ocl-back-link" data-ojp-return href="<?php echo esc_url($back[0] . ($wide ? '?width=wide' : '')); ?>"><span aria-hidden="true">←</span> <?php echo esc_html($back[1]); ?></a>
                    <?php endif; ?>
                    <h1 data-field="heading"><?php echo esc_html($heading); ?></h1>
                </div>
                <div class="ojp-workspace__actions" data-field="primary-actions">
                    <?php if ('' === $item) : ?>
                        <button type="button" class="ojp-button ojp-button--primary" data-action="new-template"><?php esc_html_e('새 템플릿', 'oj-code-lab'); ?></button>
                    <?php endif; ?>
                    <details class="ocl-utilities"><summary>기타 작업</summary><div>
                        <?php if (!$sharedWidth) : ?><button type="button" class="ojp-button ojp-button--plain" data-ocl-width><?php echo $wide ? '기본 폭으로 보기' : '넓게 보기'; ?></button><?php endif; ?>
                        <div data-field="header-actions"></div>
                    </div></details>
                </div>
            </header>
            <div class="ocl-assessment-body ojp-workspace__body">
            <?php if ($item) : ?><div data-ocl-stage-slot></div><?php endif; ?>
            <?php if ('editor' === $item && ($query['stage'] ?? '') !== 'overview') {
                $panel = self::template_sharing_panel($request->actorUserId(), $id, $list);
                if ($panel !== '') { echo '<details><summary>템플릿 공유 설정</summary>' . $panel . '</details>'; }
            } ?>
            <div class="ocl-messages" data-field="messages" aria-live="polite"></div>
            <div data-field="app"><p class="ocl-empty"><?php esc_html_e('불러오는 중…', 'oj-code-lab'); ?></p></div>
            </div>
            <dialog class="ocl-sheet ocl-sheet--wide" data-sheet="admin" aria-labelledby="ocl-admin-sheet-title">
                <div class="ocl-sheet-header">
                    <h2 id="ocl-admin-sheet-title" data-field="sheet-title"></h2>
                    <button type="button" class="ojp-button ojp-button--plain ojp-button--small" data-sheet-close><?php esc_html_e('닫기', 'oj-code-lab'); ?></button>
                </div>
                <div class="ocl-sheet-body" data-sheet-body></div>
            </dialog>
        </div>
        <?php
        $body = (string) ob_get_clean();

        return $wide ? Page_Response::wide($heading, $body) : Page_Response::console($heading, $body);
    }

    /**
     * D-013: "공개 범위 · 편집 권한" for a registered template, shown to its
     * creator and co-editors on the editor page. Legacy templates, samples
     * and older platforms show nothing (the old 공유 checkbox stays there).
     */
    private static function template_sharing_panel(int $actor, string $uuid, string $list): string {
        if ($actor <= 0 || 1 !== preg_match('/^[A-Za-z0-9-]{1,64}$/D', $uuid) || ! Shared_Content::available()) {
            return '';
        }
        $project = Project_Repository::find($uuid);
        if (! is_array($project) || ! Project_Access::can_edit_template($project, $actor)) {
            return '';
        }
        $base = 'templates' === $list ? '/oj-console/addons/oj-code-lab/projects/templates' : '/oj-console/addons/oj-code-lab/projects';
        return Shared_Content::panel($actor, Shared_Content::TEMPLATE, (int) $project['internalId'], $base . '?view=editor&id=' . $uuid);
    }
}
