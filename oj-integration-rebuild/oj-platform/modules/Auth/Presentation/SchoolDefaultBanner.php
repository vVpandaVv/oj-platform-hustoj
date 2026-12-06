<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\Auth\Domain\TeacherDefaultState;

/**
 * D-013 phase 6a: the `.ojp-fork-banner` status line (docs/addon-ui-kit.md §8)
 * at the top of a teacher's settings screen. Its buttons post to
 * `oj_school_default_switch`, which only toggles the viewer's own version.
 */
final class SchoolDefaultBanner
{
    public const ACTION = 'oj_school_default_switch';

    public function __construct(
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security
    ) {
    }

    public function render(TeacherDefaultState $state, string $owner, string $key, int $schoolKey, string $returnPath): string
    {
        $school = $state->schoolRevision() > 0 ? '학교 기본값 v' . $state->schoolRevision() : '학교 기본값';
        if ($state->usingOwn()) {
            $text = '<strong>내 버전 사용 중</strong>'
                . ($state->baseRevision() > 0 ? ' · 학교 기본값 v' . $state->baseRevision() . '에서 분기' : '')
                . ($state->schoolChangedSinceFork() ? ' · 학교 기본값이 v' . $state->schoolRevision() . '로 바뀌었습니다' : '');
            $actions = $this->difference($state->changedKeys())
                . $this->button($owner, $key, $schoolKey, $returnPath, 'return', '학교 기본값으로 돌아가기');

            return '<div class="ojp-fork-banner ojp-fork-banner--own" role="status"><span>' . $text . '</span>'
                . '<span class="ojp-fork-banner__actions">' . $actions . '</span></div>';
        }

        return '<div class="ojp-fork-banner" role="status"><span>' . $this->escape($school) . '를 따르는 중</span>'
            . ($state->hasOwn()
                ? '<span class="ojp-fork-banner__actions">' . $this->button($owner, $key, $schoolKey, $returnPath, 'restore', '이전 내 버전 다시 쓰기') . '</span>'
                : '')
            . '</div>';
    }

    /** @param list<string> $changedKeys */
    private function difference(array $changedKeys): string
    {
        if ($changedKeys === []) {
            return '';
        }
        $items = '';
        foreach ($changedKeys as $changed) {
            $items .= '<li>' . ($changed === '*' ? '설정 전체' : '<code>' . $this->escape($changed) . '</code>') . '</li>';
        }

        return '<details class="ojp-fork-banner__diff"><summary class="ojp-button ojp-button--small ojp-button--tinted">차이 보기</summary>'
            . '<p>학교 기본값과 다른 항목 ' . count($changedKeys) . '개</p><ul>' . $items . '</ul></details>';
    }

    private function button(string $owner, string $key, int $schoolKey, string $returnPath, string $operation, string $label): string
    {
        return '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields(self::ACTION)
            . '<input type="hidden" name="owner" value="' . $this->escape($owner) . '">'
            . '<input type="hidden" name="key" value="' . $this->escape($key) . '">'
            . '<input type="hidden" name="school_key" value="' . $schoolKey . '">'
            . '<input type="hidden" name="operation" value="' . $operation . '">'
            . '<input type="hidden" name="return" value="' . $this->escape($returnPath) . '">'
            . '<button class="ojp-button ojp-button--small ojp-button--plain" type="submit">' . $label . '</button></form>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
