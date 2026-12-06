<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizBankRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizBankSharedSearch;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizBankQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\SharedMaterial;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizChoice;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizDefinition;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;
use DomainException;

/**
 * Quiz question bank. D-013 phase 5: questions are shared materials; quiz
 * managers see the questions within their sharing scope and copy them into
 * quizzes, but only the creator and co-editors edit or delete a question.
 * Legacy questions without a share row count as 사이트 공개.
 */
final class QuizBankService
{
    public function __construct(
        private readonly QuizBankRepository $bank,
        private readonly Authorization $permissions,
        private readonly QuizService $quizzes,
        private readonly QuizKeyFactory $keys,
        private readonly ?PlatformContentShares $shares = null
    ) {
    }

    /**
     * @return list<QuizBankQuestion>
     */
    public function list(int $userId, string $keyword): array
    {
        $this->assertManage($userId);
        if ($this->shares === null) {
            return $this->bank->search($keyword);
        }
        if ($this->bank instanceof QuizBankSharedSearch) {
            return $this->bank->searchVisible($keyword, $userId, $this->shares->schoolFilter($userId));
        }

        return array_values(array_filter(
            $this->bank->search($keyword),
            fn (QuizBankQuestion $item): bool => $this->canView($userId, $item)
        ));
    }

    public function find(int $userId, int $id): QuizBankQuestion
    {
        $this->assertManage($userId);
        $item = $this->bank->find($id);
        if ($item === null || ! $this->canView($userId, $item)) {
            throw new DomainException('문항 은행 항목을 찾을 수 없습니다.');
        }

        return $item;
    }

    /** Sharing state of a question (derived for legacy questions); null when sharing is not wired. */
    public function shareOf(QuizBankQuestion $item): ?SharedMaterial
    {
        return $this->shares?->shareOf(
            PlatformContentShares::QUIZ_BANK_QUESTION,
            $item->id(),
            $item->createdByUserId(),
            SharedMaterial::SITE
        );
    }

    /** The share for the edit screen; the creator's first visit stores a legacy question's derived share. */
    public function sharingFor(int $userId, QuizBankQuestion $item): ?SharedMaterial
    {
        $share = $this->shareOf($item);
        if ($share !== null && $this->shares !== null && $this->shares->isCreator($userId, $share)) {
            return $this->shares->ensure(PlatformContentShares::QUIZ_BANK_QUESTION, $item->id(), $item->createdByUserId(), SharedMaterial::SITE);
        }

        return $share;
    }

    /** The "공개 범위 · 편집 권한" panel; empty when sharing is not wired. */
    public function sharingPanel(SharedMaterial $share, int $viewerUserId, string $returnPath): string
    {
        return $this->shares?->renderPanel($share, $viewerUserId, $returnPath) ?? '';
    }

    public function canEdit(int $userId, QuizBankQuestion $item): bool
    {
        $share = $this->shareOf($item);
        if ($share === null || $this->shares === null) {
            return $this->permissions->can($userId, 'oj_manage_quizzes');
        }

        return $this->shares->canEdit($userId, $share);
    }

    private function canView(int $userId, QuizBankQuestion $item): bool
    {
        $share = $this->shareOf($item);

        return $share === null || $this->shares?->canView($userId, $share) === true;
    }

    private function assertEditable(int $userId, int $id): void
    {
        $item = $this->find($userId, $id);
        if (! $this->canEdit($userId, $item)) {
            throw new DomainException('문항은 만든 사람과 공동 편집자만 고칠 수 있습니다. 퀴즈로 가져와 복제해 쓸 수 있습니다.');
        }
        if ($this->shares !== null) {
            $this->shares->ensure(PlatformContentShares::QUIZ_BANK_QUESTION, $item->id(), $item->createdByUserId(), SharedMaterial::SITE);
        }
    }

    public function usageCount(int $userId, int $id): int
    {
        $this->assertManage($userId);

        return $this->bank->usageCount($id);
    }

    public function save(int $userId, ?int $id, QuizQuestion $question): QuizBankQuestion
    {
        $this->assertManage($userId);
        if ($id !== null) {
            $this->assertEditable($userId, $id);
        }
        $saved = $this->bank->save($id, $question, $userId);
        if ($id === null) {
            $this->shares?->register($userId, PlatformContentShares::QUIZ_BANK_QUESTION, $saved->id());
        }

        return $saved;
    }

    /**
     * D-013 follow-up: "복제해서 내 자료로". A quiz manager who may view a
     * shared question gets a new question of their own with the same body and
     * choices (new keys). The copy is 학교 내부 in their home school.
     */
    public function copy(int $userId, int $id): QuizBankQuestion
    {
        $source = $this->find($userId, $id)->question();
        $copy = $this->cloneForImport($source, max(1, $source->sortOrder()));
        $copy = new QuizQuestion(
            0,
            $copy->key(),
            ProblemBookService::copyName($source->title(), 191),
            $copy->body(),
            $copy->type(),
            $copy->explanation(),
            $copy->points(),
            $copy->sortOrder(),
            $copy->isEnabled(),
            $copy->choices(),
            $copy->acceptedAnswers()
        );
        $saved = $this->bank->save(null, $copy, $userId);
        $this->shares?->register($userId, PlatformContentShares::QUIZ_BANK_QUESTION, $saved->id());

        return $saved;
    }

    public function delete(int $userId, int $id): void
    {
        $this->assertManage($userId);
        $this->assertEditable($userId, $id);
        $this->bank->delete($id);
        $this->shares?->forget(PlatformContentShares::QUIZ_BANK_QUESTION, $id);
    }

    public function importIntoDraft(
        int $userId,
        ProblemId $problemId,
        int $bankId
    ): QuizRevision {
        $this->assertManage($userId);
        $bankItem = $this->bank->find($bankId);
        if ($bankItem === null || ! $this->canView($userId, $bankItem)) {
            throw new DomainException('문항 은행 항목을 찾을 수 없습니다.');
        }
        $context = $this->quizzes->managed($userId, $problemId);
        $base = $context['draft'] ?? $context['published'];
        if ($base === null) {
            throw new DomainException(
                '먼저 이 문제에 퀴즈 초안을 만든 뒤 문항을 가져올 수 있습니다.'
            );
        }
        $questions = $base->definition()->questions();
        $questions[] = $this->cloneForImport(
            $bankItem->question(),
            count($questions) + 1
        );
        $definition = new QuizDefinition(
            $base->definition()->title(),
            $base->definition()->description(),
            $base->definition()->attemptLimit(),
            $base->definition()->resultPolicy(),
            $base->definition()->resultsAvailableAt(),
            $base->definition()->publicStatistics(),
            $base->definition()->protectPublished(),
            $base->definition()->isEnabled(),
            $questions
        );

        return $this->quizzes->saveDraft($userId, $problemId, $definition);
    }

    public function exportToBank(
        int $userId,
        ProblemId $problemId,
        string $questionKey
    ): QuizBankQuestion {
        $this->assertManage($userId);
        $context = $this->quizzes->managed($userId, $problemId);
        $draft = $context['draft'];
        if ($draft === null) {
            throw new DomainException('내보낼 퀴즈 초안이 없습니다.');
        }
        $source = null;
        foreach ($draft->definition()->questions() as $question) {
            if ($question->key() === $questionKey) {
                $source = $question;
                break;
            }
        }
        if ($source === null) {
            throw new DomainException('내보낼 문항을 찾을 수 없습니다.');
        }

        $saved = $this->bank->save(null, $source, $userId);
        $this->shares?->register($userId, PlatformContentShares::QUIZ_BANK_QUESTION, $saved->id());

        return $saved;
    }

    private function cloneForImport(QuizQuestion $source, int $sortOrder): QuizQuestion
    {
        return new QuizQuestion(
            0,
            $this->keys->uuid(),
            $source->title(),
            $source->body(),
            $source->type(),
            $source->explanation(),
            $source->points(),
            $sortOrder,
            $source->isEnabled(),
            array_map(
                fn (QuizChoice $choice): QuizChoice => new QuizChoice(
                    0,
                    $this->keys->uuid(),
                    $choice->label(),
                    $choice->body(),
                    $choice->isCorrect(),
                    $choice->sortOrder(),
                    $choice->isEnabled()
                ),
                $source->choices()
            ),
            $source->acceptedAnswers()
        );
    }

    private function assertManage(int $userId): void
    {
        if (! $this->permissions->can($userId, 'oj_manage_quizzes')) {
            throw new DomainException('문항 은행을 관리할 권한이 없습니다.');
        }
    }
}
