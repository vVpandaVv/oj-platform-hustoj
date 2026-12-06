<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBankService;
use DomainException;

final class QuizBankEditPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly QuizBankService $bank,
        private readonly QuizEditForm $form,
        private readonly ?ActionUrlProvider $actionUrls = null,
        private readonly ?ActionSecurity $security = null
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $bankId = (int) ($route->parameters()['bank_id'] ?? 0);
        $userId = $this->accounts->current()->identity()?->userId() ?? 0;
        try {
            $item = $this->bank->find($userId, $bankId);
        } catch (DomainException) {
            return $this->pages->respond(
                '문항 은행 편집',
                '<div class="ojp-empty-state"><h1>문항을 편집할 수 없습니다.</h1>'
                    . '<a class="ojp-button" href="/oj-console/quiz-bank">문항 은행</a></div>',
                'problems.quiz_bank',
                $request,
                404
            );
        }
        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">'
            . '문제</p><h1>문항 은행 편집</h1><p>이 문항이 사용 중인 퀴즈 '
            . $this->bank->usageCount($userId, $bankId) . '건에는 영향을 주지 않습니다.'
            . '</p></div></header>'
            . ($this->bank->canEdit($userId, $item)
                ? $this->form->renderBankItem(
                    $item->question(),
                    'oj_quiz_bank_save',
                    $item->id()
                )
                : '<section class="ojp-section"><h2>' . htmlspecialchars($item->question()->title(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h2>'
                    . '<p class="ojp-muted">문항은 만든 사람과 공동 편집자만 고칩니다. 복제하면 같은 문항과 선택지로 내 문항을 만들어 고칠 수 있습니다.</p>'
                    . $this->copyForm($item->id()) . '</section>');
        $share = $this->bank->sharingFor($userId, $item);
        if ($share !== null) {
            $content .= $this->bank->sharingPanel($share, $userId, '/oj-console/quiz-bank/' . $item->id() . '/edit');
        }


        return $this->pages->respond(
            '문항 은행 편집',
            $content,
            'problems.quiz_bank',
            $request
        );
    }

    /** D-013 follow-up: only quiz managers (oj_manage_quizzes) reach this page, so the viewer may create the copy. */
    private function copyForm(int $bankId): string
    {
        if ($this->actionUrls === null || $this->security === null) {
            return '';
        }

        return '<form method="post" action="'
            . htmlspecialchars($this->actionUrls->actionUrl(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
            . $this->security->hiddenFields('oj_quiz_bank_copy')
            . '<input type="hidden" name="bank_id" value="' . $bankId . '">'
            . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">'
            . '복제해서 내 문항으로</button></div></form>';
    }
}
