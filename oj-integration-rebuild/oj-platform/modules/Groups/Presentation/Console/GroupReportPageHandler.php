<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\GroupHtml;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionRejudgeControlRenderer;
use DomainException;

final class GroupReportPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly GroupService $groups,
        private readonly SubmissionRejudgeControlRenderer $rejudgeControls,
        private readonly GroupHtml $html,
        private readonly ?WorkspaceAssessmentView $assessments = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $actorId = $this->accounts->current()->identity()?->userId() ?? 0;
        $groupId = (int) ($route->parameters()['group_id'] ?? 0);
        try {
            $group = $this->groups->findManaged($groupId, $actorId);
            $ranking = $route->route()->key() === 'console.groups.ranking';
            $fromDate = trim($request->queryString('from'));
            $toDate = trim($request->queryString('to'));
            $gradebook = '';
            if ($route->route()->key() === 'console.groups.gradebook') {
                if (!$this->assessments) { throw new DomainException('성적표를 볼 수 없습니다.'); }
                $page = 0;
                $data = $this->assessments->feed->page($actorId, true, $groupId, $page, GroupAssessmentReader::ALL_MATRIX_ACTIVITIES,
                    (int)$request->queryString('matrix_students'), (int)filter_var($request->queryString('matrix_size'), FILTER_VALIDATE_INT));
                if ($request->queryString('assessment_excel') === '1') {
                    if (!$data['enabled']) { throw new DomainException('성적표를 볼 수 없습니다.'); }
                    if (!$data['warnings']) {
                        return HttpResponse::download('group-'.$groupId.'-assessments-'.$page.'.csv', 'text/csv', $this->assessments->excel($data));
                    }
                }
                $gradebook = $this->assessments->report($data, true, $page, '/oj-console/groups/'.$groupId.'/gradebook',
                    true);
                return $this->pages->respond($group->name().' 성적표',
                    \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($group->name(), '/oj-console/groups', '그룹 목록', '그룹 성적표',
                        $this->html->tabs($groupId, 'gradebook', true))
                    .($gradebook ?: '<p>이 그룹에서 확인할 평가 활동이 없습니다.</p>'), 'classes.groups', $request);
            }
            if ($route->route()->key() === 'console.groups.submissions' && $this->assessments) {
                $page = max(0, (int)$request->queryString('assessment_page'));
                $gradebook = $this->assessments->submissionStatus(
                    $this->assessments->feed->submissions($actorId, $groupId, $page, 25),
                    $page, '/oj-console/groups/'.$groupId.'/submissions');
            }
            $report = $this->groups->report(
                $actorId,
                $groupId,
                false,
                $fromDate,
                $toDate
            );
            $title = $ranking ? '순위' : '제출 현황';
            $content = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($group->name(), '/oj-console/groups', '그룹 목록', $title,
                $this->html->tabs($groupId, $ranking ? 'ranking' : 'submissions', true))
                . $gradebook . $this->html->periodFilter(
                    '/oj-console/groups/' . $groupId . '/'
                        . ($ranking ? 'ranking' : 'submissions'),
                    $fromDate,
                    $toDate
                )
                . ($ranking
                    ? $this->html->rankingTable($report)
                    : $this->rejudgeControls->render(
                        '/oj-console/groups/' . $groupId . '/submissions'
                    ) . $this->html->submissionTable(
                        $report,
                        true,
                        null,
                        true,
                        true
                    ));

            return $this->pages->respond(
                $title,
                $content,
                'classes.groups',
                $request
            );
        } catch (DomainException $error) {
            return $this->pages->respond(
                '그룹 보고서',
                '<div class="ojp-empty-state"><h1>보고서를 볼 수 없습니다.</h1>'
                    . '<p>' . $this->html->escape($error->getMessage())
                    . '</p></div>',
                'classes.groups',
                $request,
                403
            );
        }
    }
}
