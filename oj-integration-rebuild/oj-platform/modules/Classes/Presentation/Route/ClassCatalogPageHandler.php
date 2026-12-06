<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation\Route;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassWorkspaceView;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassBlocks;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassHtml;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNavigationContext;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;
use DomainException;

final class ClassCatalogPageHandler implements RouteHandler
{
    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly PageResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly ClassService $classes,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly ClassHtml $html,
        private readonly PaginationView $pagination,
        private readonly ?\CodingPanda\OjPlatform\Modules\PublicUi\Contract\NativeLearningCatalog $nativeLearning = null,
        private readonly ?\CodingPanda\OjPlatform\Modules\Submissions\Contract\PerformanceModePolicy $performanceMode = null,
        private readonly ?ClassWorkspace $workspace = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $identity = $this->accounts->current()->identity();
        $userId = $identity?->userId() ?? 0;
        if ($route->route()->key() === 'classes.index') {
            $invitations = $this->classes->pendingInvitationsFor($userId);
            $invitationIds = array_fill_keys(array_map(
                static fn (LearningClass $class): int => $class->id(),
                $invitations
            ), true);
            $allClasses = $this->classes->visibleFor($userId);
            $allClasses = array_values(array_filter(
                $allClasses,
                static fn (LearningClass $class): bool =>
                    ! isset($invitationIds[$class->id()])
            ));
            $page = max(1, (int) $request->queryString('page', '1'));
            $pageCount = max(1, (int) ceil(count($allClasses) / self::PAGE_SIZE));
            $page = min($page, $pageCount);
            $content = '<header class="ojp-page-header"><div>'
                . '<p class="ojp-eyebrow">학습</p><h1>수업</h1>'
                . '<p>참여 중이거나 공개된 수업에서 문제를 풀 수 있습니다.</p>'
                . '</div></header>'
                . $this->invitationList($invitations)
                . $this->html->classTable(
                    array_slice($allClasses, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
                    false
                )
                . $this->pagination->links($page, $pageCount, '/classes');

            return $this->pages->authenticated('수업', $content, $request);
        }

        $classId = $this->parameter($route, 'class_id');
        try {
            $invitation = $this->classes->pendingInvitation(
                $classId,
                $userId
            );
            if ($invitation !== null) {
                return $this->invitationPage($invitation, $request);
            }
            $class = $this->classes->findVisible($classId, $userId);
            if (!$class->isEnabled()) {
                throw new DomainException('비활성 수업은 사용자 화면에서 열 수 없습니다.');
            }
        } catch (DomainException $error) {
            return $this->pages->authenticated(
                '수업',
                '<div class="ojp-empty-state"><h1>수업을 열 수 없습니다.</h1><p>'
                    . $this->html->escape($error->getMessage()) . '</p></div>',
                $request,
                403
            );
        }
        $status = $this->classes->participationStatus($classId, $userId);
        $canManage = $this->classes->canManage($userId, $class);
        $learner = in_array($status, ['active', 'group'], true);
        $preview = $canManage && !$learner;
        $sections = ($learner || $preview) ? $class->workspaceSections() : [];
        $configured = $this->workspace !== null && $sections !== [];
        $problemTab = !$configured || $request->queryString('type') === 'problems';
        $restricted = $this->performanceMode?->restrictsOwnSubmissionDetails($userId) ?? false;
        $showNative = $learner && !$restricted;
        $blocks = $configured && !$problemTab ? ClassBlocks::fromSections($sections) : [];
        $needsRows = $problemTab || array_intersect(['problems', 'results'], array_column($blocks, 'type'));
        $problems = ($learner || $preview) && $needsRows ? $this->classes->classProblemsForUser($classId, $userId) : [];
        $visible = $available = [];
        foreach ($problems as $problem) {
            if (!$problem->isVisible()) { continue; }
            $id = $problem->problemId();
            $visible[$id] = $problem;
            if ($this->classes->problemAvailability($problem) === 'available') { $available[] = $id; }
        }
        $titles = $configured ? $this->classes->workspaceProblemTitles($classId, $userId, $available) : [];
        $solveStatus = $learner && $identity !== null
            ? $this->classes->solveStatusForUser($userId, $identity->userLogin(), $classId, $available) : [];
        $rows = [];
        $navigation = ProblemNavigationContext::class($classId);
        foreach ($visible as $id => $problem) {
            $state = $this->classes->problemAvailability($problem);
            $statusLabel = match ($state) {
                'available' => '공개 중', 'scheduled' => '공개 예정', default => '공개 종료',
            };
            if ($problem->availableFrom() !== null) { $statusLabel .= ' · 시작 ' . $problem->availableFrom(); }
            if ($problem->availableUntil() !== null) { $statusLabel .= ' · 종료 ' . $problem->availableUntil(); }
            $title = '다음 문제';
            $action = $state === 'closed' ? '종료' : '대기';
            $badge = '-';
            if ($state === 'available') {
                $title = '문제 ' . $id . (isset($titles[$id]) ? ' · ' . $this->html->escape($titles[$id]) : '');
                if ($learner) {
                    $title = '<a class="ojp-row-link" href="' . $this->html->escape($navigation->detailUrl($id)) . '">' . $title . '</a>';
                    $action = '<a class="ojp-button ojp-button--small" href="' . $this->html->escape($navigation->submitUrl($id)) . '">풀기</a>';
                    $badge = $this->solveBadge($solveStatus[$id] ?? 'unsolved');
                } else {
                    $action = '미리보기';
                }
            } elseif ($state === 'closed') {
                $title = '종료된 문제';
            }
            $rows[$id] = '<tr><td>' . ($problem->sortOrder() + 1) . '</td><td>' . $title . '</td><td>'
                . $this->html->escape($statusLabel) . '</td><td>' . $badge . '</td><td>' . $action . '</td></tr>';
        }
        $table = static fn (string $body): string => '<div class="ojp-table-wrap"><table class="ojp-table ojp-ws-problems">'
            . '<thead><tr><th>순서</th><th>문제</th><th>공개 상태</th><th>해결 여부</th><th>작업</th></tr></thead>'
            . '<tbody>' . $body . '</tbody></table></div>';
        if (!$problemTab) {
            // Performance mode restricts submission history, not explicitly assigned learning activities.
            $allowActivities = $learner || ($preview && !$restricted);
            $catalog = $allowActivities && in_array('activity', array_column($blocks, 'type'), true)
                ? $this->workspace->publicMaterials($class, $userId) : null;
            $detail = (new ClassWorkspaceView($this->html))->blocks($blocks, $catalog, $preview,
                $rows, $table, $solveStatus, $showNative, $allowActivities);
            if ($detail === '') { $detail = '<p class="ojp-empty-state">현재 볼 수 있는 수업 활동이 없습니다.</p>'; }
        } else {
            $empty = ($learner || $preview) ? '공개된 문제가 없습니다.' :
                ($class->requiresApproval() ? '수업 참여가 승인되면 문제를 볼 수 있습니다.' : '수업에 참여하면 문제를 볼 수 있습니다.');
            $detail = $table($rows ? implode('', $rows) : '<tr><td colspan="5">' . $empty . '</td></tr>');
            if ($showNative && (!$configured || $rows !== [])) {
                $detail .= $this->nativeLearning?->classAssignments($request, $classId, false) ?? '';
            }
        }
        $hasProblems = $needsRows ? $visible !== [] : $this->classes->hasPublicProblem($class, $userId);
        $content = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($class->name(), '/classes', '수업 목록',
            $configured && !$problemTab ? '수업 활동' : '수업 문제',
            $this->html->tabs($classId, $configured && $problemTab ? 'problems' : 'show', false, $configured, $hasProblems),
            $preview ? '학생 화면 미리보기' : '')
            . ($status === 'active' ? $detail : '')
            . $this->participationControls($classId, $class->visibility(), $status, $canManage, $class->requiresApproval())
            . ($status === 'active' ? '' : $detail)
            . ($class->description() === '' ? '' : '<details class="ojp-workbar-info"><summary>수업 소개</summary><p>'
                . $this->html->escape($class->description()) . '</p></details>');
        return $this->pages->authenticated($class->name(), '<div class="ojp-class-workspace">' . $content . '</div>', $request);
    }

    /** @param list<LearningClass> $invitations */
    private function invitationList(array $invitations): string
    {
        if ($invitations === []) {
            return '';
        }
        $rows = '';
        foreach ($invitations as $class) {
            $rows .= '<tr><td><a class="ojp-row-link" href="/classes/'
                . $class->id() . '">' . $this->html->escape($class->name())
                . '</a></td><td><span class="ojp-status-badge">초대 수락 대기</span>'
                . '</td></tr>';
        }

        return '<section class="ojp-section"><h2>수락 대기 중인 초대</h2>'
            . '<div class="ojp-table-wrap"><table class="ojp-table">'
            . '<thead><tr><th>수업</th><th>상태</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></section>';
    }

    private function invitationPage(
        LearningClass $class,
        HttpRequest $request
    ): HttpResponse {
        $content = '<header class="ojp-page-header"><div>'
            . '<p class="ojp-eyebrow">수업 초대</p><h1>'
            . $this->html->escape($class->name()) . '</h1></div></header>'
            . $this->participationControls(
                $class->id(),
                $class->visibility(),
                'invited',
                false
            );

        return $this->pages->authenticated(
            $class->name(),
            $content,
            $request
        );
    }

    private function participationControls(
        int $classId,
        string $visibility,
        ?string $status,
        bool $canManage,
        bool $approvalRequired = false
    ): string {
        if ($canManage) {
            return '';
        }
        if ($status === 'group') {
            return '<div class="ojp-notice ojp-notice--info"><strong>그룹으로 참여 중</strong>'
                . '<p>연결된 그룹의 활성 구성원이므로 이 수업에 참여하고 있습니다. '
                . '참여 해제는 그룹 구성원 설정에서 처리합니다.</p></div>';
        }
        if ($status === 'active') {
            return '<div class="ojp-inline-actions">'
                . '<span class="ojp-status-badge">참여 중</span>'
                . $this->participationForm($classId, 'leave', '수업 나가기', 'danger')
                . '</div>';
        }
        if (in_array($status, ['removed', 'rejected'], true)) {
            return '<div class="ojp-notice ojp-notice--info"><p>참여가 제한된 수업입니다. 수업 담당자에게 문의해 주세요.</p></div>';
        }
        if ($status === 'pending' && $approvalRequired) {
            return '<div class="ojp-notice ojp-notice--info"><strong>승인 대기 중</strong>'
                . '<p>운영자가 참여 요청을 확인하고 있습니다.</p>'
                . $this->participationForm($classId, 'cancel', '요청 취소')
                . '</div>';
        }
        if ($status === 'invited') {
            return '<div class="ojp-notice ojp-notice--info"><strong>수업 초대</strong>'
                . '<p>수업 운영자가 참여를 요청했습니다.</p><div class="ojp-inline-actions">'
                . $this->participationForm($classId, 'accept', '초대 수락', 'primary')
                . $this->participationForm($classId, 'decline', '초대 거절', 'danger')
                . '</div></div>';
        }
        if (! in_array($visibility, ['public', 'password'], true)) {
            return '';
        }

        return $this->participationForm(
            $classId,
            'request',
            $approvalRequired ? '수업 참여 요청' : '수업 참여',
            'primary',
            $visibility === 'password'
        );
    }

    private function participationForm(
        int $classId,
        string $operation,
        string $label,
        string $tone = '',
        bool $password = false
    ): string {
        $className = $password ? 'ojp-form' : 'ojp-inline-form';
        $buttonClass = 'ojp-button'
            . ($tone === '' ? '' : ' ojp-button--' . $tone);
        $passwordField = $password
            ? '<label class="ojp-field"><span class="ojp-label">참여 비밀번호</span>'
                . '<input class="ojp-input" type="password" name="password" '
                . 'autocomplete="current-password" required></label>'
            : '';

        return '<form class="' . $className . '" method="post" action="'
            . $this->html->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_class_membership_command')
            . '<input type="hidden" name="class_id" value="' . $classId . '">'
            . '<input type="hidden" name="operation" value="'
            . $this->html->escape($operation) . '">' . $passwordField
            . '<button class="' . $buttonClass . '" type="submit">'
            . $this->html->escape($label) . '</button></form>';
    }

    private function solveBadge(string $status): string
    {
        return match ($status) {
            'solved' => '<span class="ojp-status-badge ojp-status-badge--success">해결</span>',
            'attempted' => '<span class="ojp-status-badge ojp-status-badge--warning">오답</span>',
            default => '<span class="ojp-status-badge ojp-status-badge--neutral">미시도</span>',
        };
    }

    private function parameter(RouteMatch $route, string $key): int
    {
        return max(0, (int) ($route->parameters()[$key] ?? 0));
    }
}
