<?php
declare(strict_types=1);

namespace LearningMaterials\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use LearningMaterials\Materials\Material_Access;
use LearningMaterials\Materials\Material_Repository;
use LearningMaterials\Materials\Material_Catalog;

final class Public_List_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        nocache_headers();
        $repository = new Material_Repository();
        $access = new Material_Access();
        $viewer_user_id = $request->actorUserId();

        $result = Material_Catalog::listing($repository, $request->query(),
            static fn (array $ids, ?\LearningMaterials\Materials\Material $material = null): bool => $access->can_view($viewer_user_id, $ids, $material));
        $groupMap = $result['group_map'];
        $visible = $result['items'];
        $ids = [];
        foreach ($visible as $material) {
            if (!empty($groupMap[$material->id])) { continue; }
            $ids[] = $material->id;
            if (strlen(implode('.', $ids)) > 79 || count($ids) >= 12) { break; }
        }
        $selection = ['provider_key'=>'addon.learning_materials.chat','page_key'=>'addon.learning_materials.index',
            'resource_type'=>'catalog','resource_id'=>implode('.', $ids) ?: 'empty'];
        $group_labels = array();
        foreach ($result['groups'] as $id) $group_labels[$id] = $access->scope_label($viewer_user_id, array($id)) ?: $id;
        $list_url = home_url('/oj-addons/learning-materials');

        ob_start();
        ?>
        <div class="lmt-public lmt-workspace ojp-workspace ojp-workspace--list" data-ojp-chat-context="<?php echo esc_attr(wp_json_encode($selection)); ?>">
            <?php Material_List_Ui::filters($result, $list_url, $group_labels); ?>

            <?php if (array() === $visible) : ?>
                <?php echo Page_Response::empty_state(
                    __('표시할 학습자료가 없습니다', 'learning-materials'),
                    __('검색 조건을 바꾸거나 나중에 다시 확인해 주세요.', 'learning-materials'),
                    $list_url,
                    __('필터 초기화', 'learning-materials')
                ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
            <?php else : ?>
                <div class="ojp-workspace__body lmt-resource-shelf" aria-label="열람 가능한 자료">
                    <?php foreach ($visible as $material) : ?>
                        <a class="lmt-card" href="<?php echo esc_url(Material_List_Ui::url(Material_List_Ui::list_args($result['filters'] + ['lmt_page'=>$result['page']]), $list_url . '/' . $material->id)); ?>">
                            <span class="lmt-card__format" aria-label="자료 형식"><?php echo esc_html(strtoupper($material->extension)); ?></span>
                            <div class="lmt-card__body">
                            <h3><?php echo esc_html($material->title); ?></h3>
                            <?php Material_List_Ui::badges($material); ?>
                            <?php if ($material->description !== '') : ?><p class="lmt-card__description"><?php echo esc_html($material->description); ?></p><?php endif; ?>
                            <p class="lmt-card__meta"><?php echo esc_html($material->formatted_size()); ?></p></div>
                            <span class="lmt-card__open" aria-hidden="true">열기 →</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <footer class="ojp-workspace__footer"><?php Material_List_Ui::pagination($result, $list_url); ?></footer>
        </div>
        <?php

        return Page_Response::make(__('학습자료', 'learning-materials'), (string) ob_get_clean());
    }
}
