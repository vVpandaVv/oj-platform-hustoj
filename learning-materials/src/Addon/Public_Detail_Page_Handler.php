<?php
declare(strict_types=1);

namespace LearningMaterials\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use LearningMaterials\Materials\Material_Access;
use LearningMaterials\Materials\Material_Repository;
use LearningMaterials\Materials\Material_Sharing;
use LearningMaterials\Support\Capabilities;

final class Public_Detail_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        nocache_headers();
        $material_id = (int) ($request->parameters()['material_id'] ?? 0);
        $repository = new Material_Repository();
        $access = new Material_Access();
        $viewer_user_id = $request->actorUserId();

        $material = $repository->find($material_id);
        $group_ids = null !== $material ? $repository->group_ids_for($material_id) : array();

        if (null === $material || ! $access->can_view($viewer_user_id, $group_ids, $material)
            || (! $material->is_available() && ! (new Material_Sharing())->can_edit($viewer_user_id, $material))) {
            return Page_Response::make(
                __('학습자료를 찾을 수 없습니다', 'learning-materials'),
                Page_Response::empty_state(
                    __('학습자료를 찾을 수 없습니다', 'learning-materials'),
                    __('자료가 없거나 현재 계정으로 열람할 수 없습니다. 이 경우 챗봇에도 자료가 전달되지 않습니다.', 'learning-materials'),
                    home_url('/oj-addons/learning-materials'),
                    __('학습자료 목록', 'learning-materials')
                ),
                404
            );
        }

        $scope_label = array() === $group_ids
            ? __('전체 공개', 'learning-materials')
            : ($access->scope_label($viewer_user_id, $group_ids) ?: __('제한된 그룹 공개', 'learning-materials'));

        $view_url = add_query_arg(
            array('action' => 'learning_materials_view', 'material_id' => $material->id),
            admin_url('admin-post.php')
        );
        $download_url = add_query_arg(
            array('action' => 'learning_materials_download', 'material_id' => $material->id),
            admin_url('admin-post.php')
        );
        if ($material->is_google_link()) {
            $download_url = $material->source_url;
        }

        ob_start();
        ?>
        <div class="lmt-public lmt-workspace ojp-workspace ojp-workspace--document"<?php if ($material->is_available()) : ?> data-ojp-chat-context="<?php echo esc_attr(wp_json_encode(['provider_key'=>'addon.learning_materials.chat','page_key'=>'addon.learning_materials.show','resource_type'=>'material','resource_id'=>(string)$material->id])); ?>"<?php endif; ?>>
            <header class="ojp-workspace__header lmt-document-heading" data-ojp-workbar>
                <div class="ojp-workspace__identity">
                    <a class="ojp-back-link ojp-workbar-back" data-ojp-return href="<?php echo esc_url(Material_List_Ui::url(Material_List_Ui::list_args($request->query()), home_url(($request->query()['lmt_from'] ?? '') === 'console' && Capabilities::can_manage() ? '/oj-console/addons/learning-materials' : '/oj-addons/learning-materials'))); ?>">‹ 학습자료</a>
                    <h1><?php echo esc_html($material->title); ?></h1>
                    <span><?php echo esc_html($scope_label); ?></span>
                </div>
                <div class="ojp-workspace__actions">
                    <?php if ($material->is_viewable_inline()) : ?>
                        <a class="ojp-button" href="<?php echo esc_url($view_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('새 창에서 보기', 'learning-materials'); ?></a>
                    <?php endif; ?>
                    <a class="ojp-button ojp-button--primary" href="<?php echo esc_url($download_url); ?>" <?php if ($material->is_google_link()) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>>
                        <?php echo $material->is_google_link() ? esc_html__('Google에서 열기', 'learning-materials') : esc_html(sprintf(
                            /* translators: %s: formatted file size */
                            __('다운로드 (%s)', 'learning-materials'),
                            $material->formatted_size()
                        )); ?>
                    </a>
                </div>
            </header>

            <div class="ojp-workspace__body lmt-document-layout"><section class="ojp-workspace__main lmt-content-section" aria-label="자료 본문">
                <?php if ($material->is_image()) : ?>
                    <img class="lmt-image-preview" src="<?php echo esc_url($view_url); ?>" alt="<?php echo esc_attr($material->title); ?>">
                <?php elseif ($material->is_viewable_inline()) : ?>
                    <iframe class="lmt-viewer" src="<?php echo esc_url($view_url); ?>" title="<?php echo esc_attr($material->title); ?>"></iframe>
                <?php elseif ($material->uses_google_viewer()) : ?>
                    <div class="lmt-google-preview"
                        data-endpoint="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                        data-material-id="<?php echo esc_attr((string) $material->id); ?>"
                        <?php if ($material->is_google_link()) : ?>
                        data-failure-message="<?php esc_attr_e('미리보기를 불러오지 못했습니다. Google에서 열어 주세요.', 'learning-materials'); ?>"
                        data-timeout-message="<?php esc_attr_e('자료가 보이지 않으면 Google에서 열어 주세요.', 'learning-materials'); ?>"
                        <?php endif; ?>
                        data-nonce="<?php echo esc_attr(wp_create_nonce('learning_materials_preview')); ?>">
                        <p class="lmt-preview-status" role="status" aria-live="polite"></p>
                        <div class="lmt-preview-frame"></div>
                        <div class="lmt-preview-actions">
                            <button type="button" class="ojp-button lmt-preview-open"><?php esc_html_e('다시 시도', 'learning-materials'); ?></button>
                            <a class="ojp-button lmt-preview-new-window" href="#" target="_blank" rel="noopener noreferrer" hidden><?php esc_html_e('새 창에서 보기', 'learning-materials'); ?></a>
                            <a class="ojp-button" href="<?php echo esc_url($download_url); ?>" <?php if ($material->is_google_link()) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html($material->is_google_link() ? __('Google에서 열기', 'learning-materials') : __('원본 다운로드', 'learning-materials')); ?></a>
                        </div>
                        <noscript><p><?php esc_html_e('미리보기에는 JavaScript가 필요합니다. 상단 버튼으로 원본을 열어 주세요.', 'learning-materials'); ?></p></noscript>
                    </div>
                <?php else : ?>
                    <div class="ojp-notice ojp-notice--info"><p><?php esc_html_e('이 형식은 미리보기를 지원하지 않습니다. 원본을 다운로드해서 열어 주세요.', 'learning-materials'); ?></p></div>
                <?php endif; ?>
            </section>
            <aside class="ojp-workspace__inspector lmt-document-info" aria-label="자료 정보"><h2>자료 정보</h2>
                <dl><div><dt>형식</dt><dd><?php echo esc_html(strtoupper($material->extension)); ?></dd></div><div><dt>공개 범위</dt><dd><?php echo esc_html($scope_label); ?></dd></div><div><dt>크기</dt><dd><?php echo esc_html($material->formatted_size()); ?></dd></div></dl>
            <?php Material_List_Ui::badges($material, Capabilities::can_manage()); ?>
            <?php if ($material->description !== '') : ?><p><?php echo nl2br(esc_html($material->description)); ?></p><?php endif; ?>
            <?php if (Capabilities::can_manage()) : ?>
                <details class="lmt-diagnostics" data-endpoint="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-material-id="<?php echo esc_attr((string) $material->id); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('learning_materials_diagnostics')); ?>">
                    <summary><?php esc_html_e('관리자 미리보기 진단', 'learning-materials'); ?></summary>
                    <p><?php esc_html_e('원본·임시 링크·외부 뷰어 응답을 확인합니다.', 'learning-materials'); ?></p>
                    <button type="button" class="ojp-button lmt-diagnostic-run"><?php esc_html_e('진단 실행', 'learning-materials'); ?></button>
                    <div class="lmt-diagnostic-results" role="status" aria-live="polite"></div>
                </details>
            <?php endif; ?>
            </aside></div>
        </div>
        <?php

        $body = (string) ob_get_clean();
        try { $body .= Participation_Resources::collector($viewer_user_id); }
        catch (\DomainException $error) {
            return Page_Response::make('평가 자료 연결 확인', '<p role="status">'.esc_html($error->getMessage()).'</p>', 503);
        }
        return Page_Response::make($material->title, $body);
    }
}
