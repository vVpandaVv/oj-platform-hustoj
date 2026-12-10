<?php
declare(strict_types=1);

namespace ReadContents\Library\Addon;

use ReadContents\Library\Editor\Content\ContentPostType;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class ReadingSharePanel
{
    public static function html(int $actor):string
    {
        if (!function_exists('has_action') || !has_action('oj_assessment_share_upload_button') || !ReadingAssessmentShare::allowed($actor)) { return ''; }
        $query = sanitize_text_field(wp_unslash((string)($_GET['reading_search'] ?? '')));
        $page = max(1,(int)($_GET['reading_page'] ?? 1));
        $repo = new ContentRepository();
        $posts = new \WP_Query(['post_type'=>[ContentPostType::POST_TYPE,ReadingAssessmentShare::POST],'post_status'=>['draft','publish','private','pending'],
            's'=>$query,'paged'=>$page,'posts_per_page'=>20,'orderby'=>'ID','order'=>'DESC']);
        ob_start();
        try {
            echo '<details class="ojp-section"><summary>읽기자료 공유 · 읽기 확인 평가</summary><div class="ojp-command-group">';
            echo '<span>읽기자료 ';
            do_action('oj_assessment_share_upload_button', ReadingAssessmentShare::MATERIAL);
            echo '</span><span>읽기 확인 ';
            do_action('oj_assessment_share_upload_button', ReadingAssessmentShare::CHECK);
            echo '</span>';
            echo '</div><form method="get" class="ojp-filter-bar rcis-share-search" role="search"><div class="ojp-field"><label for="rcis-share-search">교재 또는 평가 검색</label><input class="ojp-input" id="rcis-share-search" type="search" name="reading_search" value="'.esc_attr($query).'"></div><button class="ojp-button" type="submit">검색</button></form><ul class="rcis-share-results">';
            foreach ($posts->posts as $post) {
                if ($post->post_type === ReadingAssessmentShare::POST) {
                    if ((int)$post->post_author !== $actor || $post->post_status !== 'draft') { continue; }
                    echo '<li><div><strong>'.esc_html(get_the_title($post)).'</strong><span class="ojp-field-help"> · 읽기 확인 초안</span></div><div class="ojp-command-group">';
                    do_action('oj_assessment_share_download_button', ReadingAssessmentShare::CHECK, (string)$post->ID);
                } else {
                    try { $node = ReadingAssessmentShare::editable($actor,$repo,(string)$post->ID); }
                    catch (\DomainException) { continue; }
                    echo '<li><strong>'.esc_html($node->title).'</strong><div class="ojp-command-group">';
                    do_action('oj_assessment_share_download_button', ReadingAssessmentShare::MATERIAL, $node->id);
                    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="rc_create_reading_check"><input type="hidden" name="scope" value="'.esc_attr($node->id).'">';
                    wp_nonce_field('rc_create_reading_check');
                    echo '<button type="submit" class="ojp-button">이 범위로 읽기 확인 만들기</button></form>';
                }
                echo '</div></li>';
            }
            echo '</ul>';
            foreach ([$page-1=>'이전',$page+1=>'다음'] as $n=>$label) {
                if ($n>0 && $n <= $posts->max_num_pages) {
                    echo '<a class="ojp-button" href="'.esc_url(add_query_arg(['reading_page'=>$n,'reading_search'=>$query],home_url(AddonRoutes::CONSOLE_BASE_PATH))).'">'.$label.'</a> ';
                }
            }
            echo '</details>';
            return (string)ob_get_contents();
        } finally { ob_end_clean(); }
    }
}
