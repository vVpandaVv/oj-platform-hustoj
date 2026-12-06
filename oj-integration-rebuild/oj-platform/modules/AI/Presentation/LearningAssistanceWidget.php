<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Presentation;

use CodingPanda\OjPlatform\Modules\AI\Application\LearningAssistanceSettingsService;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\LearningAssistanceWidgetProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;

final class LearningAssistanceWidget implements LearningAssistanceWidgetProvider
{
    public function __construct(private readonly LearningAssistanceSettingsService $settings,
        private readonly ActionUrlProvider $urls, private readonly ActionSecurity $security, private readonly HtmlDocumentRenderer $documents,
        private readonly ?\CodingPanda\OjPlatform\Modules\AI\Contract\ChatScreenTicket $screens = null) {}

    public function render(string $path): string
    {
        $config = $this->settings->current();
        if (! $config->chatEnabled && ! $config->repeatEnabled) { return ''; }
        $escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $console = str_starts_with($path, '/oj-console');
        $generalOnly = $console || preg_match('~/contests?(?:/|$)~', $path) === 1;
        $problemId = ! $generalOnly && preg_match('~^/(?:problems|submit)/([1-9][0-9]*)(?:/|$)~', $path, $m) ? (int) $m[1] : 0;
        $submissionId = ! $generalOnly && preg_match('~^/submissions/([1-9][0-9]*)(?:/|$)~', $path, $m) ? (int) $m[1] : 0;
        $generalOnly = $generalOnly || ($problemId === 0 && $submissionId === 0 && preg_match('~^/submit(?:/|$)~', $path) !== 1);
        if (! $config->chatEnabled && $submissionId === 0) { return ''; }
        $label = $config->chatEnabled ? 'AI 챗봇' : 'AI 학습 도움';
        return '<div class="ojp-learning-assistant" data-ojp-learning-assistant data-problem-id="' . $problemId
            . '" data-submission-id="' . $submissionId . '" data-chat-enabled="' . ($config->chatEnabled ? '1' : '0')
            . '" data-screen-ticket="' . $escape($this->screens?->issue() ?? '') . '" data-general-only="' . ($generalOnly ? '1' : '0') . '" data-chat-surface="' . ($console ? 'console' : 'public')
            . '" data-repeat-enabled="' . ($config->repeatEnabled ? '1' : '0') . '">'
            . '<button class="ojp-icon-button ojp-button--primary ojp-learning-assistant__launcher" type="button" aria-controls="ojp-learning-chat" aria-expanded="false" title="' . $label . '" aria-label="' . $label . ' 열기" data-chat-open>'
            . $this->documents->icon('message-square') . '<span class="ojp-sr-only">' . $label . ' 열기</span><span class="ojp-learning-assistant__dot" data-chat-dot hidden></span></button>'
            . '<dialog class="ojp-learning-chat" id="ojp-learning-chat" aria-labelledby="ojp-chat-title">'
            . '<template data-chat-bot-icon>' . $this->documents->icon('message-square') . '</template>'
            . '<header class="ojp-learning-chat__header"><div class="ojp-learning-chat__identity"><span class="ojp-learning-chat__avatar ojp-learning-chat__avatar--bot" aria-hidden="true">'
            . $this->documents->icon('message-square') . '</span><div><h2 id="ojp-chat-title" tabindex="-1">' . $label . '</h2><small class="ojp-learning-chat__context" data-chat-context>일반 학습 질문</small></div></div>'
            . '<div class="ojp-command-group"><button type="button" class="ojp-icon-button" title="현재 대화로 돌아가기" aria-label="현재 대화로 돌아가기" data-chat-current hidden>'
            . $this->documents->icon('arrow-left') . '</button><button type="button" class="ojp-icon-button" title="지난 대화" aria-label="지난 대화" data-chat-history>'
            . $this->documents->icon('history') . '</button><button type="button" class="ojp-icon-button" title="새 대화" aria-label="새 대화" data-chat-new>'
            . $this->documents->icon('plus') . '</button><button type="button" class="ojp-icon-button" title="대화 지우기" aria-label="대화 지우기" data-chat-clear>'
            . $this->documents->icon('trash') . '</button><button type="button" class="ojp-icon-button" title="닫기" aria-label="닫기" data-chat-close>'
            . $this->documents->icon('x') . '</button></div></header>'
            . '<p class="ojp-learning-chat__notice" data-chat-notice hidden></p>'
            . '<section class="ojp-learning-chat__archives" data-chat-archives hidden><h3 data-chat-archive-title>지난 대화</h3><div data-chat-archive-list></div></section>'
            . '<div class="ojp-learning-chat__messages" role="log" aria-live="polite" data-chat-messages></div>'
            . '<p class="ojp-learning-chat__status" role="status" data-chat-status></p>'
            . '<div class="ojp-command-group ojp-learning-chat__controls"><button class="ojp-button" type="button" data-chat-cancel hidden>요청 취소</button>'
            . '<button class="ojp-button" type="button" data-chat-retry hidden>다시 시도</button></div>'
            . '<form class="ojp-learning-chat__form" action="' . $escape($this->urls->ajaxUrl()) . '" method="post">'
            . $this->security->hiddenFields('oj_learning_assistance')
            . '<textarea class="ojp-textarea" id="ojp-chat-question" name="question" aria-label="질문" placeholder="메시지 입력" rows="2" maxlength="2000" enterkeyhint="send" required></textarea>'
            . '<div class="ojp-learning-chat__send"><label class="ojp-check"><input type="checkbox" name="include_draft"><span>작성 중 코드 포함</span></label>'
            . '<button class="ojp-button ojp-button--primary" type="submit">' . $this->documents->icon('send') . '<span>보내기</span></button></div></form></dialog></div>';
    }
}
