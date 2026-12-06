<?php
declare(strict_types=1);

namespace CodingPanda\OjResearch\Presentation;

use CodingPanda\OjResearch\Domain\ClassroomDocuments as D;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionUrlProvider, ActionSecurity};

/** Research documents retain their own section/table schema inside the shared workspace. */
final class ClassroomDocumentPages
{
    public function __construct(private readonly ActionUrlProvider $urls, private readonly ActionSecurity $security) {}

    public function library(array $s): string
    {
        $html = '<div class="ojp-workspace__body ojr-document-library"><aside class="ojp-workspace__sidebar"><h2>문서 종류</h2><nav class="ojp-navigation-list" aria-label="연구 문서 종류">';
        $categories = ['본문', '자문', '첨부자료'];
        foreach ($categories as $index => $category) {
            $html .= '<a class="ojp-navigation-item" href="#research-document-category-'.$index.'">'.$this->e($category).'</a>';
        }
        $html .= '<a class="ojp-navigation-item" href="#research-document-data">분석 데이터</a></nav></aside><div class="ojp-workspace__main"><p>연구 결과와 해석 한계를 확인한 뒤 필요한 문서를 열거나 내보내세요.</p>';
        foreach ($categories as $index => $category) {
            $html .= '<section class="ojp-workspace__section" id="research-document-category-'.$index.'"><h2>'.$this->e($category).'</h2><div class="ojr-document-list">';
            foreach (D::CATALOG as $key => $item) {
                if ($item['category'] !== $category) { continue; }
                $url = '/oj-console/research/'.$s['id'].'/report?document='.$key;
                $html .= '<article class="ojr-document-row"><div><h3><a class="ojp-row-title" href="'.$this->e($url).'">'.$this->e($item['title']).'</a></h3><p>'.$this->e($item['description']).'</p></div><div class="ojp-workspace__actions"><a class="ojp-button ojp-button--plain" href="'.$this->e($url).'" data-oj-research-document="'.$this->e($item['title']).'">미리보기</a><a class="ojp-button ojp-button--plain" href="'.$this->e($url).'" target="_blank" rel="noopener">별도 열기 ↗</a></div></article>';
            }
            $html .= '</div></section>';
        }
        $html .= '<section class="ojp-workspace__section" id="research-document-data"><h2>분석 데이터 내려받기</h2><p>CSV는 익명 학생별 분석표, JSON은 설문·관찰을 포함한 전체 근거 자료입니다. 자유 의견에 개인 정보가 있는지 확인하세요.</p>'.$this->exports($s, 'all', ['csv' => '학생별 데이터 CSV', 'json' => '전체 근거 JSON']).'</section></div></div>';
        return $html.'<dialog class="ojp-dialog ojp-research-modal" id="oj-research-document-preview" aria-labelledby="oj-research-preview-title"><header class="ojp-dialog__header"><h2 id="oj-research-preview-title">문서 미리보기</h2><button type="button" class="ojp-button ojp-button--plain" data-oj-research-close>닫기</button></header><div class="ojp-dialog__body" data-oj-research-preview-body></div></dialog>';
    }

    public function document(array $s, array $r, string $document, bool $fragment = false): string
    {
        $title = D::title($document);
        $sections = D::sections($s, $r, $document);
        $html = $fragment ? '' : ResearchWorkbar::render($title, $s['title'], '/oj-console/research/'.$s['id'].'/report', '', '', [], '보고서·첨부자료 목록');
        $html .= '<div class="ojp-workspace__toolbar"><p>수집된 자료 기준입니다. 미수집 항목과 해석 한계를 함께 확인하세요.</p>'.$this->exports($s, $document, ['html' => '인쇄용 HTML · PDF 저장', 'markdown' => '문안·표 Markdown']).'</div><div class="ojr-document-reader">';
        if (!$fragment && count($sections) > 1) {
            $html .= '<nav class="ojr-document-contents" aria-label="문서 목차">';
            foreach ($sections as $index => $section) {
                $html .= '<a href="#research-document-section-'.$this->e($document).'-'.$index.'">'.$this->e($section['title']).'</a>';
            }
            $html .= '</nav>';
        }
        $html .= '<div class="ojr-document-pages">';
        foreach ($sections as $index => $section) {
            $html .= '<article class="ojp-research-paper" id="research-document-section-'.$this->e($document).'-'.$index.'"><h2>'.$this->e($section['title']).'</h2>';
            foreach ($section['paragraphs'] as $text) { $html .= '<p>'.nl2br($this->e($text)).'</p>'; }
            foreach ($section['tables'] as $table) {
                $html .= '<section class="ojr-document-table"><h3>'.$this->e($table['caption']).'</h3><div class="ojp-table-wrap" tabindex="0" role="region" aria-label="'.$this->e($table['caption']).'"><table class="ojp-table"><thead><tr>';
                foreach ($table['headers'] as $value) { $html .= '<th scope="col">'.$this->e((string) $value).'</th>'; }
                $html .= '</tr></thead><tbody>';
                foreach ($table['rows'] as $row) {
                    $html .= '<tr>';
                    foreach ($row as $value) { $html .= '<td>'.$this->e((string) $value).'</td>'; }
                    $html .= '</tr>';
                }
                if ($table['rows'] === []) { $html .= '<tr><td colspan="'.count($table['headers']).'">아직 기록이 없습니다.</td></tr>'; }
                $html .= '</tbody></table></div></section>';
            }
            $html .= '</article>';
        }
        return $html.'</div></div>';
    }

    private function exports(array $s, string $document, array $formats): string
    {
        $html = '<div class="ojp-research-actions">';
        foreach ($formats as $format => $label) {
            $html .= '<form method="post" action="'.$this->e($this->urls->actionUrl()).'">'.$this->security->hiddenFields('oj_research_command').'<input type="hidden" name="operation" value="pilot.export"><input type="hidden" name="study_id" value="'.$s['id'].'"><input type="hidden" name="revision" value="'.$s['revision'].'"><input type="hidden" name="document" value="'.$this->e($document).'"><input type="hidden" name="format" value="'.$this->e($format).'"><button class="ojp-button ojp-button--plain" type="submit">'.$this->e($label).'</button></form>';
        }
        return $html.'</div>';
    }

    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
