<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionHandler,HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{ActionAccessGuard,ActionResponse};
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCategoryService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategory;
use CodingPanda\OjPlatform\Ui\Message\{MessageTone,UiMessage};
use DomainException;
use Throwable;

final class SaveProblemCategoryActionHandler implements ActionHandler
{
    public function __construct(
        private readonly ProblemCategoryService $categories,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $actor = 0;
        try {
            $actor = $this->guard->authenticatedActor('oj_problem_category_save', $request)->userId();
            $revision = $request->bodyString('category_revision');
            $operation = $request->bodyString('operation');
            if ($operation === 'delete') {
                $start = $this->number($request->bodyString('category_start'));
                $this->categories->delete($actor, $start, $revision);
            } elseif (in_array($operation, ['create', 'save'], true)) {
                $parent = trim($request->bodyString('category_parent'));
                $hasStarts = array_key_exists('category_starts', $request->body());
                $starts = $hasStarts ? ProblemCategory::parseStarts($request->bodyString('category_starts')) : [];
                $start = $operation === 'create' && $hasStarts ? $starts[0]
                    : $this->number($request->bodyString('category_start'));
                if (! $hasStarts && $operation === 'save') {
                    $starts = $this->categories->tree()->find($start)?->starts() ?? [];
                }
                $this->categories->save($actor, new ProblemCategory($start, trim($request->bodyString('category_label')),
                    $parent === '' ? null : $this->number($parent), $starts), $revision, $operation === 'create');
            } else {
                throw new DomainException('카테고리 작업이 올바르지 않습니다.');
            }
            return $this->responses->redirect('/oj-console/problems/categories', new UiMessage(
                'problems.category_saved', MessageTone::Success, '카테고리 저장 완료', '카테고리 설정을 반영했습니다.'), $actor);
        } catch (DomainException $error) {
            $message = $error->getMessage();
        } catch (Throwable $error) {
            $this->errors->report($error);
            $message = '카테고리를 저장하지 못했습니다. 시스템 상태를 확인해 주세요.';
        }
        return $this->responses->redirect('/oj-console/problems/categories', new UiMessage(
            'problems.category_failed', MessageTone::Danger, '카테고리 저장 실패', $message), $actor);
    }

    private function number(string $value): int
    {
        if (preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1 || (int) $value > 2147483647) {
            throw new DomainException('카테고리 번호는 1부터 2147483647까지 입력해 주세요.');
        }
        return (int) $value;
    }
}
