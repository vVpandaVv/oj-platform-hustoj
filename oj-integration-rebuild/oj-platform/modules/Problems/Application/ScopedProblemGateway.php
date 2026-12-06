<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemListGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemRangeGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemShareRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemSearch;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemStatistics;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;
use DomainException;

/**
 * D-013 phase 5: the one place that writes a problem's judge `defunct` flag.
 *
 * The judge DB has no school column. A problem that is not published to the
 * whole site is stored there as hidden (defunct = 'Y') so old HUSTOJ pages and
 * the site ranking skip it; it is still judged. For scoped problems the real
 * publish state lives in the platform DB and is laid over every judge read.
 * Legacy problems (no stored scope) keep the judge flag as their publish state.
 */
final class ScopedProblemGateway implements ProblemGateway, ProblemListGateway, ProblemRangeGateway
{
    public function __construct(
        private readonly ProblemGateway $judge,
        private readonly ProblemShareRepository $shares
    ) {
    }

    public function search(ProblemSearch $search): array
    {
        return $this->overlayMany($this->judge->search($this->withHiddenPublished($search)));
    }

    public function searchList(ProblemSearch $search): array
    {
        $search = $this->withHiddenPublished($search);

        return $this->overlayMany($this->judge instanceof ProblemListGateway
            ? $this->judge->searchList($search)
            : $this->judge->search($search));
    }

    public function count(ProblemSearch $search): int
    {
        return $this->judge->count($this->withHiddenPublished($search));
    }

    public function find(ProblemId $problemId): ?JudgeProblem
    {
        $problem = $this->judge->find($problemId);

        return $problem === null ? null : $this->overlay($problem, $this->shares->find($problemId));
    }

    public function findMany(array $problemIds): array
    {
        return $this->overlayMany($this->judge->findMany($problemIds));
    }

    public function nextId(): ProblemId
    {
        return $this->judge->nextId();
    }

    public function createNext(ProblemDraft $draft): ProblemId
    {
        return $this->judge->createNext($draft);
    }

    public function create(ProblemId $problemId, ProblemDraft $draft): void
    {
        $this->judge->create($problemId, $this->judgeDraft($problemId, $draft));
    }

    public function update(ProblemId $problemId, ProblemDraft $draft): void
    {
        $this->judge->update($problemId, $this->judgeDraft($problemId, $draft));
    }

    public function archive(ProblemId $problemId, bool $archived): void
    {
        $share = $this->shares->find($problemId);
        if (! $share->isScoped()) {
            $this->judge->archive($problemId, $archived);

            return;
        }
        $this->shares->setPublished($problemId, ! $archived);
        $this->judge->archive(
            $problemId,
            ProblemShare::judgeVisibility(! $archived, $share->scope(ProblemVisibility::Archived)) === ProblemVisibility::Archived
        );
    }

    /**
     * Stores a problem's school and scope, keeping its current publish state,
     * and writes the matching judge flag.
     */
    public function applyScope(ProblemId $problemId, ?int $storedSchoolId, string $scope, int $actorUserId, ?bool $published = null): void
    {
        if (! ProblemShare::isValidScope($scope)) {
            throw new DomainException('공개 범위는 나만, 학교 내부, 사이트 공개 중에서 고르세요.');
        }
        if ($published === null) {
            $current = $this->find($problemId);
            if ($current === null) {
                throw new DomainException('문제를 찾을 수 없습니다.');
            }
            $published = $current->visibility() === ProblemVisibility::Published;
        }
        $this->shares->save($problemId, $storedSchoolId, $scope, $published, $actorUserId);
        $this->judge->archive(
            $problemId,
            ProblemShare::judgeVisibility($published, $scope) === ProblemVisibility::Archived
        );
    }

    public function statistics(ProblemId $problemId): ProblemStatistics
    {
        return $this->judge->statistics($problemId);
    }

    public function ranking(ProblemId $problemId, int $limit = 100): array
    {
        return $this->judge->ranking($problemId, $limit);
    }

    public function availableColumns(): array
    {
        return $this->judge->availableColumns();
    }

    public function nextIdInRanges(array $ranges): ProblemId
    {
        return $this->ranges()->nextIdInRanges($ranges);
    }

    public function createNextInRanges(ProblemDraft $draft, array $ranges): ProblemId
    {
        return $this->ranges()->createNextInRanges($draft, $ranges);
    }

    private function ranges(): ProblemRangeGateway
    {
        if (! $this->judge instanceof ProblemRangeGateway) {
            throw new DomainException('카테고리 번호 배정을 사용할 수 없습니다.');
        }

        return $this->judge;
    }

    /** For scoped problems the draft's visibility is the publish state; the judge gets the derived flag. */
    private function judgeDraft(ProblemId $problemId, ProblemDraft $draft): ProblemDraft
    {
        $share = $this->shares->find($problemId);
        if (! $share->isScoped()) {
            return $draft;
        }
        $published = $draft->visibility() === ProblemVisibility::Published;
        $this->shares->setPublished($problemId, $published);

        return $draft->withVisibility(ProblemShare::judgeVisibility($published, $share->scope(ProblemVisibility::Archived)));
    }

    private function withHiddenPublished(ProblemSearch $search): ProblemSearch
    {
        if ($search->visibility() === null || $search->publishedHiddenIds() !== null) {
            return $search;
        }

        return $search->withPublishedHiddenIds($this->shares->publishedHiddenIds());
    }

    private function overlay(JudgeProblem $problem, ProblemShare $share): JudgeProblem
    {
        return $problem->withVisibility($share->visibility($problem->visibility()));
    }

    /**
     * @param list<JudgeProblem> $problems
     * @return list<JudgeProblem>
     */
    private function overlayMany(array $problems): array
    {
        if ($problems === []) {
            return [];
        }
        $shares = $this->shares->findMany(array_map(static fn (JudgeProblem $problem): int => $problem->id()->value(), $problems));

        return array_map(
            fn (JudgeProblem $problem): JudgeProblem => $this->overlay(
                $problem,
                $shares[$problem->id()->value()] ?? ProblemShare::legacy($problem->id())
            ),
            $problems
        );
    }
}
