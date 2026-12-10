<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Addon;

/**
 * Markup shared by the free notebook and the project notebook (1.5.0):
 * toolbar, dataset panel and cell list that resources/js/lab.js drives,
 * plus the "내 노트북 · 프로젝트" switch at the top of learner pages.
 */
final class Notebook_Shell {
    /** Lucide "play" and "plus", drawn by the platform .ojp-icon rule. */
    private const ICON_PLAY = '<svg class="ojp-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><polygon points="6 3 20 12 6 21 6 3"/></svg>';
    private const ICON_PLUS = '<svg class="ojp-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M5 12h14"/><path d="M12 5v14"/></svg>';

    /**
     * Learner page bar: 내 노트북 · 프로젝트 switch, plus 도움말 when
     * $help names a help topic ('lab' or 'project'). Explanations live in
     * the help dialog instead of permanent notices above the notebook.
     * Styles: resources/css/learner-nav.css (every learner bundle).
     */
    public static function learner_tabs(string $current, ?string $help = null): void {
        $tabs = array(
            'lab' => array(__('내 노트북', 'oj-code-lab'), home_url('/oj-addons/oj-code-lab/lab')),
            'projects' => array(__('프로젝트', 'oj-code-lab'), home_url('/oj-addons/oj-code-lab/projects')),
        );
        ?>
        <div class="ocl-learner-bar">
            <nav class="ocl-learner-tabs" aria-label="<?php esc_attr_e('코드 실습실 화면', 'oj-code-lab'); ?>">
                <?php foreach ($tabs as $key => $tab) : ?>
                    <a class="ocl-learner-tab" href="<?php echo esc_url($tab[1]); ?>"<?php echo $key === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html($tab[0]); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if (null !== $help) : ?>
                <button type="button" class="ojp-button ojp-button--plain ojp-button--small" data-help-open aria-haspopup="dialog"><?php esc_html_e('도움말', 'oj-code-lab'); ?></button>
            <?php endif; ?>
        </div>
        <?php
        if (null !== $help) {
            self::help_dialog($help);
        }
    }

    /** Help content for the free notebook ('lab') or a project notebook ('project'). */
    private static function help_dialog(string $topic): void {
        ?>
        <dialog class="ocl-help-dialog" data-help aria-labelledby="ocl-help-title">
            <div class="ocl-help-header">
                <h2 id="ocl-help-title"><?php esc_html_e('도움말', 'oj-code-lab'); ?></h2>
                <button type="button" class="ojp-button ojp-button--plain ojp-button--small" data-help-close><?php esc_html_e('닫기', 'oj-code-lab'); ?></button>
            </div>
            <div class="ocl-help-body">
                <?php if ('project' === $topic) : ?>
                    <h3><?php esc_html_e('프로젝트 진행', 'oj-code-lab'); ?></h3>
                    <ul>
                        <li><?php esc_html_e('노트북 옆(작은 화면에서는 위)의 미션 가이드를 보며 한 단계씩 진행합니다. 힌트는 필요할 때 하나씩 열고, 「가이드 숨기기」로 노트북을 넓게 볼 수 있습니다.', 'oj-code-lab'); ?></li>
                        <li><?php esc_html_e('「안내」 셀과 선생님이 고정한 셀은 수정하거나 삭제할 수 없습니다.', 'oj-code-lab'); ?></li>
                        <li><?php esc_html_e('「점검」 셀은 스스로 확인하는 참고용입니다. 점수는 선생님이 평가 기준으로 매깁니다.', 'oj-code-lab'); ?></li>
                        <li><?php esc_html_e('「제출」을 누르면 저장한 뒤 지금 노트북이 제출됩니다. 제출 후에도 계속 고칠 수 있고, 남은 횟수 안에서 다시 제출합니다.', 'oj-code-lab'); ?></li>
                    </ul>
                <?php endif; ?>
                <h3><?php esc_html_e('실행', 'oj-code-lab'); ?></h3>
                <ul>
                    <li><?php esc_html_e('코드는 내 브라우저에서만 실행됩니다. 처음 실행할 때 외부 CDN(cdn.jsdelivr.net)에서 Python 실행 환경을 받습니다.', 'oj-code-lab'); ?></li>
                    <li><?php esc_html_e('「실행 중단」과 「런타임 재시작」은 변수와 가져온 데이터를 지웁니다. 필요한 셀을 다시 실행하세요.', 'oj-code-lab'); ?></li>
                    <li><?php esc_html_e('실행 중에 다른 셀을 실행하면 앞의 실행은 멈추고 마지막에 누른 셀이 실행됩니다.', 'oj-code-lab'); ?></li>
                </ul>
                <h3><?php esc_html_e('저장', 'oj-code-lab'); ?></h3>
                <p><?php esc_html_e('코드·텍스트·입력·출력은 자동으로 저장되며 담당 선생님이 볼 수 있습니다. 비밀번호나 개인정보를 적지 마세요.', 'oj-code-lab'); ?></p>
                <h3><?php esc_html_e('단축키', 'oj-code-lab'); ?></h3>
                <ul>
                    <li><kbd>Ctrl</kbd>+<kbd>Enter</kbd> <?php esc_html_e('셀 실행', 'oj-code-lab'); ?></li>
                    <li><kbd>F9</kbd> <?php esc_html_e('중단점', 'oj-code-lab'); ?> · <kbd>F10</kbd> <?php esc_html_e('다음 줄', 'oj-code-lab'); ?> · <kbd>F11</kbd> <?php esc_html_e('함수 안으로', 'oj-code-lab'); ?> · <kbd>Shift</kbd>+<kbd>F11</kbd> <?php esc_html_e('함수 밖으로', 'oj-code-lab'); ?></li>
                </ul>
                <h3><?php esc_html_e('데이터 가져오기', 'oj-code-lab'); ?></h3>
                <p><?php esc_html_e('CSV·JSONL·NDJSON 또는 이 파일 하나가 든 ZIP을 가져올 수 있습니다. 가져오면 읽기 코드가 새 셀에 추가됩니다.', 'oj-code-lab'); ?></p>
            </div>
        </dialog>
        <?php
    }

    public static function toolbar(bool $project = false): void {
        ?>
            <header class="ocl-toolbar ocl-workbar ojp-workspace__header" data-ojp-workbar aria-label="<?php esc_attr_e('노트북 작업줄', 'oj-code-lab'); ?>">
                <div class="ojp-workspace__identity ocl-notebook-identity"><?php if ($project) : ?><h1 data-field="project-title">프로젝트</h1><?php else : ?><h1>내 노트북</h1><?php endif; ?></div>
                <div class="ojp-workspace__actions ocl-notebook-actions"><a class="ojp-button ocl-project-link" href="<?php echo esc_url(home_url('/oj-addons/oj-code-lab/projects')); ?>"><?php esc_html_e('‹ 프로젝트', 'oj-code-lab'); ?></a><button type="button" class="ojp-button" data-action="save">저장</button><?php if ($project) : ?><button type="button" class="ojp-button ojp-button--primary" data-sheet-open="submit">제출</button><?php endif; ?>
                <details class="ocl-workbar-menu"><summary class="ojp-button" aria-label="노트북 도구"><span class="ocl-tool-label--full">노트북 도구</span><span class="ocl-tool-label--compact" aria-hidden="true">도구</span></summary><div>
                    <button type="button" class="ojp-button ojp-button--plain" data-action="notebook-width" aria-pressed="false">넓게 보기</button><button type="button" class="ojp-button ojp-button--plain" data-action="toggle-datasets">데이터 가져오기</button><button type="button" class="ojp-button ojp-button--plain" data-action="download">노트북 다운로드</button><button type="button" class="ojp-button ojp-button--plain" data-action="reload">최신 노트북 불러오기</button><button type="button" class="ojp-button ojp-button--plain" data-action="restart">런타임 재시작</button>
                    <?php if ($project) : ?><button type="button" class="ojp-button ojp-button--plain" data-action="toggle-guide" aria-controls="ocl-project-guide" aria-expanded="true">가이드 숨기기</button><button type="button" class="ojp-button ojp-button--plain" data-sheet-open="history">제출 기록</button><a class="ojp-button ojp-button--plain" href="<?php echo esc_url(home_url('/oj-addons/oj-code-lab/lab')); ?>">내 노트북</a><?php endif; ?>
                    <button type="button" class="ojp-button ojp-button--plain" data-help-open aria-haspopup="dialog">도움말</button>
                </div></details></div>
                <div class="ocl-execution-line ojp-workspace__toolbar"><button type="button" class="ojp-button ojp-button--primary" data-action="run-all"><?php echo self::ICON_PLAY; ?>전체 실행</button><button type="button" class="ojp-button" data-action="stop">실행 중단</button><span class="ocl-status" data-field="status" role="status" aria-live="polite"></span></div>
            </header>
            <?php self::help_dialog($project ? 'project' : 'lab'); ?>
        <?php
    }

    public static function workspace(): void {
        ?>
            <section class="ocl-datasets ojp-workspace__section" data-field="datasets-panel" hidden>
                <p class="ocl-description"><?php esc_html_e('CSV·JSONL·NDJSON 또는 ZIP 파일을 고릅니다. ZIP 안에 지원 파일이 하나이면 자동으로 가져옵니다. 여러 개이면 원하는 파일을 따로 고르거나 선생님께 그 파일을 추천 데이터로 추가해 달라고 요청하세요.', 'oj-code-lab'); ?></p>
                <div class="ocl-datasets-section">
                    <h2><?php esc_html_e('추천 데이터', 'oj-code-lab'); ?></h2>
                    <div class="ocl-dataset-list" data-field="recommended-list">
                        <p class="ocl-empty"><?php esc_html_e('불러오는 중…', 'oj-code-lab'); ?></p>
                    </div>
                </div>
                <div class="ocl-datasets-section">
                    <h2><?php esc_html_e('Kaggle에서 검색', 'oj-code-lab'); ?></h2>
                    <form class="ocl-dataset-search" data-field="search-form" role="search">
                        <label class="ojp-visually-hidden" for="ocl-lab-search"><?php esc_html_e('Kaggle 검색어', 'oj-code-lab'); ?></label>
                        <input type="text" id="ocl-lab-search" class="ojp-input" data-field="search-input" placeholder="<?php esc_attr_e('예: titanic, traffic accident', 'oj-code-lab'); ?>">
                        <button type="submit" class="ojp-button ojp-button--small"><?php esc_html_e('검색', 'oj-code-lab'); ?></button>
                    </form>
                    <div class="ocl-dataset-list" data-field="search-results"></div>
                </div>
                <div class="ocl-datasets-section" data-field="files-section" hidden>
                    <h2 data-field="files-title"></h2>
                    <div class="ocl-dataset-list" data-field="files-list"></div>
                </div>
            </section>
            <main class="ocl-cells ojp-workspace__main" data-field="cells">
                <p class="ocl-empty" data-field="loading"><?php esc_html_e('불러오는 중…', 'oj-code-lab'); ?></p>
            </main>
            <footer class="ocl-toolbar-group ocl-cell-insert" aria-label="셀 추가">
                <button type="button" class="ojp-button ojp-button--small" data-action="add-cell" aria-label="여기에 코드 셀 추가"><?php echo self::ICON_PLUS; ?>코드 셀</button>
                <button type="button" class="ojp-button ojp-button--small" data-action="add-text-cell" aria-label="여기에 텍스트 셀 추가"><?php echo self::ICON_PLUS; ?>텍스트 셀</button>
            </footer>
        <?php
    }
}
