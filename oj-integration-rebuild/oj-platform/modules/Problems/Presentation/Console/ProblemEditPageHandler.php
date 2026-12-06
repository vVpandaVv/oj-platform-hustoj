<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAccessPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAssignmentService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAiDraftService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml;
use DomainException;

final class ProblemEditPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly ProblemCatalogService $catalog,
        private readonly ProblemAccessPolicy $access,
        private readonly ProblemAiDraftService $drafts,
        private readonly ProblemAssignmentService $assignments,
        private readonly ProblemEditForm $form,
        private readonly ProblemAssignmentPanel $assignmentPanel,
        private readonly ProblemHtml $html
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $problemId = new ProblemId((int) ($route->parameters()['problem_id'] ?? 0));
        $userId = $this->accounts->current()->identity()?->userId() ?? 0;
        $problem = $this->catalog->findManaged($userId, $problemId);
        if ($problem === null && $this->access->canTransferOwnership($userId, $problemId)) {
            return $this->transferOnly($userId, $problemId, $request);
        }
        if ($problem === null) {
            return $this->pages->respond(
                '문제 수정',
                '<div class="ojp-empty-state"><h1>문제를 수정할 수 없습니다.</h1>'
                    . '<a class="ojp-button" href="/oj-console/problems">문제 목록</a></div>',
                'problems.index',
                $request,
                404
            );
        }
        $metadataDraft = null;
        $authoringDraft = null;
        $draftErrors = [];
        $metadataReference = trim($request->queryString('metadata_draft'));
        if ($metadataReference !== '') {
            try {
                $metadataDraft = $this->drafts->metadata(
                    $metadataReference,
                    $userId,
                    $problemId
                );
            } catch (DomainException $error) {
                $draftErrors[] = $error->getMessage();
            }
        }
        $authoringReference = trim($request->queryString('authoring_draft'));
        if ($authoringReference !== '') {
            try {
                $authoringDraft = $this->drafts->authoring(
                    $authoringReference,
                    $userId,
                    $problemId
                );
            } catch (DomainException $error) {
                $draftErrors[] = $error->getMessage();
            }
        }
        $notice = $draftErrors === []
            ? ''
            : '<div class="ojp-notice ojp-notice--warning"><strong>'
                . 'AI 초안을 열지 못했습니다.</strong><p>'
                . $this->html->escape(implode(' ', array_unique($draftErrors)))
                . '</p></div>';
        $assignmentContext = $this->assignments->view($userId, $problemId);

        return $this->pages->respond(
            '문제 수정',
            '<header class="ojp-page-header"><div><p class="ojp-eyebrow">문제 '
                . $problemId->value() . '</p><h1>문제 수정</h1></div></header>'
                . $notice
                . $this->form->render(
                    $problem,
                    $this->catalog->metadata($problemId),
                    $problemId->value(),
                    $this->access->canRunAuthoringAi($userId, $problemId),
                    $metadataDraft,
                    $authoringDraft,
                    ...$this->scopeField($userId, $problem)
                )
                . $this->assignmentPanel->render(
                    $assignmentContext['assignment'],
                    $assignmentContext['users'],
                    $assignmentContext['can_manage'],
                    $assignmentContext['can_transfer'] ?? false
                ),
            'problems.index',
            $request
        );
    }

    /**
     * D-013: the owner picks the scope; others see it.
     *
     * @return array{0:?string, 1:?string}
     */
    private function scopeField(int $userId, \CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem $problem): array
    {
        if (! $this->access->isSharingEnabled()) {
            return [null, null];
        }
        $scope = $this->access->shareOf($problem->id())->scope($problem->visibility());
        if ($this->access->canChangeScope($userId, $problem->id())) {
            return [$scope, null];
        }

        return [null, \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare::label($scope) . ' (소유자만 바꿀 수 있습니다)'];
    }

    /** D-013: school admins do not edit the problem; they may hand it to another teacher of the school. */
    private function transferOnly(int $userId, ProblemId $problemId, HttpRequest $request): HttpResponse
    {
        $context = $this->assignments->view($userId, $problemId);

        return $this->pages->respond(
            '문제 소유권',
            '<header class="ojp-page-header"><div><p class="ojp-eyebrow">문제 '
                . $problemId->value() . '</p><h1>문제 소유권</h1>'
                . '<p>학교 관리자는 문제 내용을 고치지 않고, 같은 학교 교사에게 소유권을 넘길 수 있습니다.</p></div></header>'
                . $this->assignmentPanel->render(
                    $context['assignment'],
                    $context['users'],
                    false,
                    true
                ),
            'problems.index',
            $request
        );
    }
}
