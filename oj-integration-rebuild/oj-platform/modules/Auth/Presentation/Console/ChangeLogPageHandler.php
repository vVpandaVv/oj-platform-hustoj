<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;

/** D-013 phase 3: 운영 › 변경 기록 — my notices and the recorded changes. */
final class ChangeLogPageHandler implements RouteHandler
{
    private const MAX_KEYS = 6;
    private const MAX_TEXT = 80;

    /** @param \Closure(int): string $schoolName */
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly ChangeLogService $changes,
        private readonly CurrentAccountProvider $accounts,
        private readonly WordPressUserGateway $users,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly \Closure $schoolName
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        $action = $this->escape($this->actionUrls->actionUrl());
        $unread = $this->changes->unreadCount($actor);

        $header = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">운영</p><h1>변경 기록</h1>'
            . '<p>관리자끼리는 서로 막지 않습니다. 사이트·학교 설정을 바꾸면 여기에 남고, 같은 범위의 다른 관리자에게 알림이 갑니다.</p></div>'
            . ($unread > 0 ? '<div class="ojp-heading-actions"><form method="post" action="' . $action . '">'
                . $this->security->hiddenFields('oj_admin_notifications_read')
                . '<button class="ojp-button ojp-button--tinted" type="submit">알림 ' . $unread . '개 모두 읽음</button></form></div>' : '')
            . '</header>';

        $inbox = '';
        foreach ($this->changes->inbox($actor, 20) as $item) {
            $inbox .= '<li' . ($item['read'] ? '' : ' class="is-unread"') . '>' . $this->summaryLine($item['record'])
                . ($item['read'] ? '' : ' <span class="ojp-status-badge ojp-status-badge--info">새 알림</span>') . '</li>';
        }
        $inboxSection = '<section class="ojp-section" aria-labelledby="change-inbox"><div class="ojp-section-heading"><div><h2 id="change-inbox">나에게 온 알림</h2></div></div>'
            . ($inbox === '' ? '<p class="ojp-empty-state">받은 알림이 없습니다.</p>' : '<ul class="ojp-change-inbox">' . $inbox . '</ul>') . '</section>';

        $rows = '';
        foreach ($this->changes->recentFor($actor) as $record) {
            $revert = $this->changes->canRevert($actor, $record) && $record->before() !== null
                ? '<form method="post" action="' . $action . '">' . $this->security->hiddenFields('oj_change_revert')
                    . '<input type="hidden" name="change_id" value="' . $record->id() . '">'
                    . '<button class="ojp-button ojp-button--plain ojp-button--small" type="submit" data-ojp-confirm="'
                    . $this->escape($record->label()) . '을(를) 이 변경 전 값으로 되돌릴까요?">되돌리기</button></form>'
                : '';
            $rows .= '<tr><td>' . $this->escape($record->createdAt()) . '</td><td>' . $this->escape($this->actorName($record->actorUserId())) . '</td>'
                . '<td>' . $this->escape($this->scopeLabel($record)) . '</td><td>' . $this->escape($record->label())
                . ($record->revertedChangeId() !== null ? ' <span class="ojp-status-badge ojp-status-badge--neutral">되돌림</span>' : '')
                . '</td><td>' . $this->diff($record) . '</td><td>' . $revert . '</td></tr>';
        }
        $logSection = '<section class="ojp-section" aria-labelledby="change-log"><div class="ojp-section-heading"><div><h2 id="change-log">기록</h2></div></div>'
            . ($rows === '' ? '<p class="ojp-empty-state">아직 기록된 변경이 없습니다.</p>'
                : '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th scope="col">언제</th><th scope="col">누가</th>'
                    . '<th scope="col">범위</th><th scope="col">항목</th><th scope="col">바뀐 내용</th><th scope="col"><span class="screen-reader-text">작업</span></th></tr></thead>'
                    . '<tbody>' . $rows . '</tbody></table></div>')
            . '</section>';

        return $this->pages->respond('변경 기록', $header . $inboxSection . $logSection, 'operations.changes', $request);
    }

    private function summaryLine(ChangeRecord $record): string
    {
        return '<strong>' . $this->escape($this->actorName($record->actorUserId())) . '</strong> · '
            . $this->escape($this->scopeLabel($record)) . ' › ' . $this->escape($record->label())
            . ' <span class="ojp-muted">' . $this->escape($record->createdAt()) . '</span>';
    }

    private function scopeLabel(ChangeRecord $record): string
    {
        if ($record->scope() === 'site') {
            return '사이트' . ($record->source() === 'platform' ? '' : ' · ' . $record->source());
        }

        return ($this->schoolName)($record->schoolId() ?? 0);
    }

    private function diff(ChangeRecord $record): string
    {
        if ($record->isSensitive()) {
            return '비밀값이 바뀌었습니다 (내용은 기록하지 않습니다).';
        }
        $before = $record->before() === null ? null : json_decode($record->before(), true);
        $after = $record->after() === null ? null : json_decode($record->after(), true);
        if (! is_array($before) || ! is_array($after)) {
            return $this->escape($this->short($before)) . ' → ' . $this->escape($this->short($after));
        }
        $lines = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old === $new) {
                continue;
            }
            if (count($lines) === self::MAX_KEYS) {
                $lines[] = '…';
                break;
            }
            $lines[] = '<code>' . $this->escape((string) $key) . '</code>: ' . $this->escape($this->short($old)) . ' → ' . $this->escape($this->short($new));
        }

        return $lines === [] ? '바뀐 값이 없습니다.' : implode('<br>', $lines);
    }

    private function short(mixed $value): string
    {
        $text = match (true) {
            $value === null => '(없음)',
            is_bool($value) => $value ? '켬' : '끔',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };

        return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT) . '…' : $text;
    }

    private function actorName(int $userId): string
    {
        if ($userId < 1) {
            return '플랫폼 (자동)';
        }

        return $this->users->findById($userId)?->displayName() ?? ('#' . $userId);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
