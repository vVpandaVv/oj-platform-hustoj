<?php
/**
 * Public library index renderer — one card per topic, linking to that
 * topic's own overview page instead of dumping every chapter/section/lesson
 * onto a single page (which stopped scaling once the library grew past a
 * handful of topics).
 *
 * @package ReadContentsLibrary\Editor\PublicSite
 */

declare(strict_types=1);

namespace ReadContents\Library\Editor\PublicSite;

use ReadContents\Library\Addon\AddonRoutes;
use ReadContents\Library\Addon\PageResponse;

final class ContentTreeRenderer
{
    /** @param array<int, array<string, mixed>> $cards */
    public function render(array $cards): string
    {
        if (! $cards) {
            return '<div class="rcis-library ojp-workspace ojp-workspace--list">'
                . PageResponse::header('읽기자료', '')
                . PageResponse::emptyState(
                    '공개된 읽기자료가 없습니다',
                    '선생님이 읽기자료를 공개하면 여기에 나타납니다.'
                )
                . '</div>';
        }

        $lesson_count = array_sum(array_column($cards, 'lessons'));

        $html = '<div class="rcis-library ojp-workspace ojp-workspace--list">';
        $html .= PageResponse::header(
            '읽기자료',
            '주제 ' . count($cards) . '개 · 레슨 ' . $lesson_count . '개'
        );

        $html .= '<div class="rcis-topic-index-grid ojp-workspace__body" role="list" aria-label="공개된 교재">';

        foreach ($cards as $card) {
            $html .= $this->renderTopicCard($card);
        }

        return $html . '</div></div>';
    }

    /** @param array<string, mixed> $card */
    private function renderTopicCard(array $card): string
    {
        ['title' => $title, 'slug' => $slug, 'chapters' => $chapter_count, 'lessons' => $lesson_count] = $card;

        $html = '<a class="rcis-topic-index-card" role="listitem" href="' . esc_url(home_url(AddonRoutes::topicOverviewPath($slug))) . '">';
        $html .= '<span class="rcis-topic-index-card__label" aria-hidden="true">교재</span><div class="rcis-topic-index-card__content">';
        $html .= '<h2 class="rcis-topic-index-card__title">' . esc_html($title) . '</h2>';
        $html .= '<p class="rcis-topic-index-card__meta">'
            . esc_html('장 ' . $chapter_count . '개 · 레슨 ' . $lesson_count . '개')
            . '</p></div>';
        $html .= '<span class="rcis-topic-index-card__cta">둘러보기'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m9 18 6-6-6-6"/></svg>'
            . '</span>';

        return $html . '</a>';
    }

}
