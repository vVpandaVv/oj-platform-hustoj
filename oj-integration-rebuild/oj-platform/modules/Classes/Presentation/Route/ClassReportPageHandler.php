<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation\Route;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassHtml;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\PerformanceModePolicy;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentView;
use DomainException;

final class ClassReportPageHandler implements RouteHandler
{
    public function __construct(
        private readonly PageResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly ClassService $classes,
        private readonly PerformanceModePolicy $performanceMode,
        private readonly ClassHtml $html,
        private readonly ?\CodingPanda\OjPlatform\Modules\PublicUi\Contract\NativeLearningCatalog $nativeLearning = null,
        private readonly ?ClassProblemAssessment $assessment = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $identity = $this->accounts->current()->identity();
        $userId = $identity?->userId() ?? 0;
        $userLogin = $identity?->userLogin() ?? '';
        $classId = (int) ($route->parameters()['class_id'] ?? 0);
        $submissions = $route->route()->key() === 'classes.submissions';
        $title = $submissions ? '내 제출' : '학습 현황';
        try {
            $class = $this->classes->findVisible($classId, $userId);
            $configured = $class->workspaceSections() !== [];
            $tabs = $this->html->tabs($classId, $submissions ? 'submissions' : 'progress', false, $configured,
                $configured && $this->classes->hasPublicProblem($class, $userId));
            if (!$this->classes->isActiveLearner($classId, $userId)) {
                if (!$this->classes->canManage($userId, $class)) { throw new DomainException('수업 참여 후 확인할 수 있습니다.'); }
                return $this->pages->authenticated($title, \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item(
                    $class->name(), '/classes', '수업 목록', $title, $tabs, '학생 화면 미리보기')
                    . '<p class="ojp-empty-state">미리보기에서는 학생의 제출이나 성적을 표시하지 않습니다.</p>', $request);
            }
            $ownOnly = $submissions || $class->progressVisibility() !== 'participants_live';
            $report = $this->classes->report(
                $userId,
                $userLogin,
                $classId,
                $ownOnly, learnerView: true
            );
        } catch (DomainException $error) {
            return $this->pages->authenticated(
                '수업 현황',
                '<div class="ojp-empty-state"><h1>현황을 볼 수 없습니다.</h1><p>'
                    . $this->html->escape($error->getMessage()) . '</p></div>',
                $request,
                403
            );
        }
        $performance = $this->performanceMode->restrictsOwnSubmissionDetails($userId);
        $restricted = $submissions && $performance;
        $sort = $request->queryString('sort', 'progress-desc');
        $notice = $restricted ? $this->performanceModeNotice() : '';
        $content = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($report->class()->name(), '/classes', '수업 목록', $title,
            $tabs)
            . $notice
            . (!$performance ? ($this->nativeLearning?->classAssignments($request, $classId, false) ?? '') : '')
            . ($submissions
                ? $this->html->submissionTable($report, ! $restricted)
                : $this->html->reportTable(
                    $report,
                    $sort,
                    '/classes/' . $classId . '/progress',
                    $userLogin
                ));

        if (!$submissions && $this->assessment) {
            $content.=$this->assessment->participationPanel($userId,$classId);
            $content .= ClassAssessmentView::student($this->assessment->student($userId, $classId));
        }
        return $this->pages->authenticated($title, $content, $request);
    }

    private function performanceModeNotice(): string
    {
        return '<div class="ojp-notice ojp-notice--warning">'
            . '<strong>수행 모드</strong>'
            . '<p>제출 상세와 코드는 표시되지 않으며 채점 결과만 확인할 수 있습니다.</p>'
            . '</div>';
    }
}
