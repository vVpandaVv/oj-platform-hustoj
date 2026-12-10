<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity, ActionUrlProvider};
use CodingPanda\OjPlatform\Modules\Settings\Application\{AiManagerSettingsService, AiManagerTaskCatalog, AiProviderCatalog};

final class AiManagerSettingsView
{
    public static function render(AiManagerSettingsService $settings, AiProviderCatalog $catalog, ActionUrlProvider $urls, ActionSecurity $security): string
    {
        $state = $settings->publicStatus();
        $map = $state['task_map'];
        $rows = '';
        $entries = (new AiManagerTaskCatalog($catalog))->entries($map);
        foreach ($entries as $entry) {
            $id = OperationsHtml::escape($entry['id']);
            $rows .= '<tr><td>' . OperationsHtml::escape($entry['label']) . '<details><summary>업무 ID</summary><code>' . $id . '</code></details></td>'
                . '<td>' . OperationsHtml::escape(AiManagerTaskCatalog::CATEGORIES[$entry['category']]) . '</td><td class="ojp-cell-nowrap">'
                . '<input type="hidden" name="task_map[' . $id . ']" value="">'
                . '<label><input type="checkbox" name="task_map[' . $id . ']" value="auto"' . OperationsHtml::checked($entry['enabled'])
                . '> 연결</label></td></tr>';
        }
        $hidden = '<input type="hidden" name="manager_revision" value="' . $settings->snapshot()->revision() . '">';
        $form = '<form class="ojp-form-stack" method="post" action="' . OperationsHtml::escape($urls->actionUrl()) . '">'
            . $security->hiddenFields('oj_save_ai_provider_settings') . $hidden
            . '<input type="hidden" name="operation" value="manager_save">'
            . '<label><input type="checkbox" name="manager_enabled" value="1"' . OperationsHtml::checked($state['enabled']) . '> AI Manager 요청 서명 사용</label>'
            . '<div class="ojp-form-grid">';
        foreach (['origin' => ['AI Manager HTTPS 주소', 'url'], 'issuer' => ['서명자 이름', 'text'], 'client_key_id' => ['AI Manager 연결 키 ID', 'text']] as $key => [$label, $type]) {
            $form .= '<label class="ojp-field"><span class="ojp-label">' . $label . '</span><input class="ojp-input" type="' . $type
                . '" name="manager_' . $key . '" value="' . OperationsHtml::escape($state[$key]) . '" required autocomplete="off"></label>';
        }
        $form .= '</div><details><summary>자동 등록 업무 · ' . count($entries) . '개</summary>'
            . '<p class="ojp-field-help">현재 활성 애드온의 업무까지 자동 등록·분류합니다. 모델은 기존 작업별 AI 배정에서 선택하며, 실행 허용은 AI Manager의 역할별 요청 권한으로 관리합니다. 기존 수동 분류값은 보존하지만 새 연결에는 자동 분류를 사용합니다.</p>'
            . '<div class="ojp-table-scroll"><table class="ojp-table"><thead><tr><th>업무</th><th>자동 분류</th><th class="ojp-cell-nowrap">연결</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></details>'
            . '<div class="ojp-form-actions"><button class="ojp-button ojp-button--primary" type="submit">서명 설정 저장</button></div></form>';
        $public = $state['public_key'] === '' ? '' : '<label class="ojp-field"><span class="ojp-label">AI Manager에 등록할 공개키</span>'
            . '<textarea class="ojp-input" rows="2" readonly spellcheck="false">' . OperationsHtml::escape($state['public_key']) . '</textarea></label>';
        return '<section class="ojp-section" data-ojp-ai-manager><h2>AI Manager</h2><p><span class="ojp-badge">'
            . ($state['enabled'] ? '서명 사용' : '서명 꺼짐') . '</span></p><details' . ($state['public_key'] === '' ? ' open' : '')
            . '><summary>서명 설정</summary>' . $form . $public
            . '<p class="ojp-field-help">개인키는 OJ 비밀 저장소에만 보관합니다. AI Manager에 공개키를 등록한 뒤 후보 연결 검사에서 업무 자동 등록·서명·한도와 실제 생성을 확인하세요. 자동 등록은 서버 권한을 추가로 부여하지 않습니다.</p></details>'
            . '<details><summary>이전 파일 설정 가져오기</summary><form method="post" action="' . OperationsHtml::escape($urls->actionUrl()) . '">'
            . $security->hiddenFields('oj_save_ai_provider_settings') . $hidden . '<input type="hidden" name="operation" value="manager_import">'
            . '<p>서버의 기존 bridge.json을 한 번 가져옵니다. 이미 저장한 키와 프로필은 덮어쓰지 않습니다.</p>'
            . '<button class="ojp-button" type="submit">기존 서명 설정 가져오기</button></form></details></section>';
    }
}
