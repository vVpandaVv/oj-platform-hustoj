<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;

/**
 * D-013 phase 5: the "공개 범위 · 편집 권한" panel shown on a material's edit
 * screen. The creator changes scope and co-editors; everyone else sees who
 * owns the material and that they may open or copy it.
 */
final class ContentSharingPanel
{
    public const ACTION = 'oj_content_sharing_save';

    public function __construct(
        private readonly ContentSharingService $sharing,
        private readonly WordPressUserGateway $users,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security
    ) {
    }

    public function render(ContentShare $share, int $viewerUserId, string $returnPath): string
    {
        $creator = $this->users->findById($share->creatorUserId());
        $editors = $this->users->findMany($this->sharing->editors($share));
        $hidden = $this->security->hiddenFields(self::ACTION)
            . '<input type="hidden" name="owner" value="' . $this->escape($share->owner()) . '">'
            . '<input type="hidden" name="item_type" value="' . $this->escape($share->itemType()) . '">'
            . '<input type="hidden" name="item_id" value="' . $share->itemId() . '">'
            . '<input type="hidden" name="return" value="' . $this->escape($returnPath) . '">';
        $action = $this->escape($this->actionUrls->actionUrl());
        $head = '<section class="ojp-section ojp-sharing-panel" aria-labelledby="sharing-' . $share->itemId() . '">'
            . '<div class="ojp-section-heading"><div><h2 id="sharing-' . $share->itemId() . '">공개 범위 · 편집 권한</h2>'
            . '<p>만든 사람: ' . $this->escape($creator?->displayName() ?? ('#' . $share->creatorUserId())) . '</p></div></div>';

        if (! $this->sharing->isCreator($viewerUserId, $share)) {
            return $head . '<p>공개 범위: <strong>' . ContentShare::scopeLabel($share->scope()) . '</strong>. '
                . ($this->sharing->canEdit($viewerUserId, $share)
                    ? '공동 편집자로 지정되어 내용을 고칠 수 있습니다.'
                    : '내용은 만든 사람과 공동 편집자만 고칩니다. 복제해서 내 자료로 쓸 수 있습니다.')
                . '</p></section>';
        }

        $scopes = '';
        foreach (ContentShare::SCOPES as $scope) {
            $scopes .= '<label><input type="radio" name="scope" value="' . $scope . '"' . ($scope === $share->scope() ? ' checked' : '') . '>'
                . '<span>' . ContentShare::scopeLabel($scope) . '</span></label>';
        }
        $editorRows = '';
        foreach ($editors as $editor) {
            $editorRows .= '<li><span>' . $this->escape($editor->displayName()) . ' <code>' . $this->escape($editor->userLogin()) . '</code></span>'
                . '<form method="post" action="' . $action . '">' . $hidden . '<input type="hidden" name="operation" value="remove">'
                . '<input type="hidden" name="user_id" value="' . $editor->userId() . '">'
                . '<button class="ojp-button ojp-button--plain ojp-button--small" type="submit">빼기</button></form></li>';
        }

        return $head
            . '<form method="post" action="' . $action . '">' . $hidden . '<input type="hidden" name="operation" value="scope">'
            . '<fieldset class="ojp-segmented-field"><legend>공개 범위</legend><div class="ojp-segmented-field__options">' . $scopes . '</div></fieldset>'
            . '<p class="ojp-muted">나만: 나와 공동 편집자 · 학교 내부: 우리 학교 교사·학생 · 사이트 공개: 모든 학교가 쓰고 복제 (고치기는 나와 공동 편집자만)</p>'
            . '<button class="ojp-button ojp-button--tinted ojp-button--small" type="submit">공개 범위 저장</button></form>'
            . '<h3>공동 편집자</h3>'
            . ($editorRows === '' ? '<p class="ojp-muted">아직 없습니다. 같은 학교 교사만 지정할 수 있습니다.</p>' : '<ul class="ojp-sharing-panel__editors">' . $editorRows . '</ul>')
            . '<form class="ojp-sharing-panel__add" method="post" action="' . $action . '">' . $hidden . '<input type="hidden" name="operation" value="add">'
            . '<label class="ojp-field"><span>교사 아이디</span><input class="ojp-input" name="login" required></label>'
            . '<button class="ojp-button ojp-button--tinted ojp-button--small" type="submit">추가</button></form>'
            . '</section>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
