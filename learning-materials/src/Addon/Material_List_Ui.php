<?php
declare(strict_types=1);

namespace LearningMaterials\Addon;

use LearningMaterials\Materials\Material;

final class Material_List_Ui {
    public static function types(): array {
        return array('pdf' => 'PDF', 'presentation' => __('발표 자료', 'learning-materials'), 'document' => __('문서', 'learning-materials'),
            'spreadsheet' => __('스프레드시트', 'learning-materials'), 'text' => __('텍스트', 'learning-materials'),
            'image' => __('이미지', 'learning-materials'), 'google' => __('Google 링크', 'learning-materials'));
    }

    public static function states(): array {
        return array('draft' => __('초안', 'learning-materials'), 'published' => __('공개', 'learning-materials'),
            'scheduled' => __('공개 예정', 'learning-materials'), 'expired' => __('공개 종료', 'learning-materials'), 'archived' => __('보관', 'learning-materials'));
    }

    /** Carry list state, never a caller-supplied return URL. */
    public static function list_args(array $source): array {
        $args = [];
        foreach (['q','type','category','tag','group','status','lmt_page'] as $key) {
            if (isset($source[$key]) && is_scalar($source[$key]) && (string)$source[$key] !== '') {
                $args[$key] = (string)$source[$key];
            }
        }
        if ((int) ($args['lmt_page'] ?? 0) <= 1) unset($args['lmt_page']);
        return $args;
    }

    /** Build a query on a trusted, queryless route. */
    public static function url(array $args, string $url): string {
        return $args ? $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986) : $url;
    }

    public static function filters(array $result, string $url, array $group_labels, bool $console = false, string $notice = ''): void {
        $filters = $result['filters'];
        $groups = array();
        foreach ($result['groups'] as $id) $groups[$id] = $group_labels[$id] ?? $id;
        $fields = array('type' => array(__('형식', 'learning-materials'), self::types()),
            'category' => array(__('분류', 'learning-materials'), array_combine($result['categories'], $result['categories']) ?: array()),
            'tag' => array(__('태그', 'learning-materials'), array_combine($result['tags'], $result['tags']) ?: array()),
            'group' => array(__('그룹', 'learning-materials'), $groups));
        if ($console) $fields['status'] = array(__('상태', 'learning-materials'), self::states());
        ?>
        <header class="ojp-workspace__header lmt-library-heading" data-ojp-workbar>
            <div class="ojp-workspace__identity"><h1>학습자료</h1><p class="lmt-library-caption"><?php echo esc_html($console ? '수업에 사용할 파일과 공유 링크를 관리합니다.' : '열람할 수 있는 수업 자료를 찾아보세요.'); ?></p></div>
            <?php if ($console) : ?><div class="ojp-workspace__actions">
                <?php if (function_exists('do_action')) do_action('oj_assessment_share_upload_button', 'learning-materials'); ?>
                <a class="ojp-button ojp-button--primary" href="<?php echo esc_url(self::url(self::list_args($filters + ['lmt_page'=>$result['page']]), $url . '/new')); ?>">자료 올리기</a>
            </div><?php endif; ?>
        </header>
        <section class="ojp-workspace__toolbar lmt-catalog-tools" aria-label="학습자료 검색과 필터">
            <form class="lmt-filters" method="get" action="<?php echo esc_url($url); ?>">
                <div class="lmt-search-field"><label for="lmt-search">자료 검색</label>
                <div class="lmt-search-controls"><input class="ojp-input" id="lmt-search" type="search" name="q" maxlength="200" value="<?php echo esc_attr($filters['q']); ?>" placeholder="<?php esc_attr_e('제목·설명·태그 검색', 'learning-materials'); ?>"><button class="ojp-button" type="submit">검색</button><button type="button" class="ojp-button" popovertarget="lmt-filter-panel">필터</button></div></div>
                <div popover id="lmt-filter-panel" class="lmt-filter-panel" aria-label="자료 필터">
                    <h2>자료 필터</h2>
                    <?php foreach ($fields as $name => [$label, $options]) : ?>
                    <div class="ojp-field"><label for="lmt-filter-<?php echo esc_attr($name); ?>"><?php echo esc_html($label); ?></label>
                    <select class="ojp-select" id="lmt-filter-<?php echo esc_attr($name); ?>" name="<?php echo esc_attr($name); ?>">
                        <option value=""><?php esc_html_e('전체', 'learning-materials'); ?></option>
                        <?php foreach ($options as $value => $text) : ?><option value="<?php echo esc_attr((string) $value); ?>" <?php selected($filters[$name], (string) $value); ?>><?php echo esc_html($text); ?></option><?php endforeach; ?>
                    </select></div>
                    <?php endforeach; ?>
                    <div class="lmt-filter-actions"><button class="ojp-button" type="button" popovertarget="lmt-filter-panel" popovertargetaction="hide">닫기</button><a class="ojp-button ojp-button--plain" href="<?php echo esc_url($url); ?>"><?php esc_html_e('초기화', 'learning-materials'); ?></a><button class="ojp-button ojp-button--primary" type="submit">적용</button></div>
                </div>
            </form>
            <div class="lmt-query-meta"><span role="status"><?php echo esc_html($notice !== '' ? $notice : '총 ' . $result['total'] . '개'); ?></span>
                <div class="lmt-query-chips" aria-label="적용 중인 필터"><?php foreach ($fields as $name => [$label, $options]) :
                    if ($filters[$name] === '') continue;
                    $remaining = self::list_args($filters); unset($remaining[$name]); ?>
                    <a class="ojp-button ojp-button--small ojp-button--plain" href="<?php echo esc_url(self::url($remaining, $url)); ?>" aria-label="<?php echo esc_attr($label . ' 필터 해제'); ?>"><?php echo esc_html($label . ': ' . ($options[$filters[$name]] ?? $filters[$name])); ?> ×</a>
                <?php endforeach; ?></div>
            </div>
        </section>
        <?php
    }

    public static function pagination(array $result, string $url): void {
        if ($result['pages'] <= 1) return;
        $args = array_filter($result['filters'], static fn ($v) => $v !== '');
        ?>
        <nav class="lmt-pagination" aria-label="<?php esc_attr_e('학습자료 페이지', 'learning-materials'); ?>">
            <?php if ($result['page'] > 1) : ?>
                <a class="ojp-button" rel="prev" href="<?php echo esc_url(self::url(array_merge($args, array('lmt_page' => $result['page'] - 1)), $url)); ?>"><?php esc_html_e('이전', 'learning-materials'); ?></a>
            <?php endif; ?>
            <span aria-current="page"><?php echo esc_html($result['page'] . ' / ' . $result['pages']); ?></span>
            <?php if ($result['page'] < $result['pages']) : ?>
                <a class="ojp-button" rel="next" href="<?php echo esc_url(self::url(array_merge($args, array('lmt_page' => $result['page'] + 1)), $url)); ?>"><?php esc_html_e('다음', 'learning-materials'); ?></a>
            <?php endif; ?>
        </nav>
        <?php
    }

    public static function badges(Material $material, bool $state = false): void {
        echo '<div class="lmt-badges">';
        $labels = array();
        if ($material->is_pinned) $labels[] = __('고정', 'learning-materials');
        if ($state) $labels[] = self::states()[$material->publication_state()] ?? $material->publication_status;
        if ($material->category !== '') $labels[] = $material->category;
        foreach ($material->tags as $tag) $labels[] = '#' . $tag;
        foreach ($labels as $label) echo '<span class="ojp-status-badge ojp-status-badge--neutral">' . esc_html($label) . '</span>';
        echo '</div>';
    }
}
