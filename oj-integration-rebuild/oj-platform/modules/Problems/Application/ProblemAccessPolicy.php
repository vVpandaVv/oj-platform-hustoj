<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAssignmentRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAiAvailability;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemShareRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\CollaboratorRole;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAccessContext;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;

final class ProblemAccessPolicy
{
    /** @var array<int, ProblemShare> shares loaded for the list being checked */
    private array $preloaded = [];

    public function __construct(
        private readonly Authorization $permissions,
        private readonly ProblemAssignmentRepository $assignments,
        private readonly ProblemAiAvailability $ai,
        private readonly ProblemContextAccessRegistry $contexts,
        private readonly ?SchoolScope $schools = null,
        private readonly ?ProblemShareRepository $shares = null
    ) {
    }

    /**
     * D-013 phase 5: a person may open a problem when they own or co-manage it,
     * when it is published to the site, when it is published 학교 내부 and they
     * belong to its school, or when they manage problems in its school (school
     * admins, holders of the hidden-problem or problem capabilities there).
     */
    public function canView(
        int $userId,
        ProblemId $problemId,
        ProblemVisibility $visibility,
        ?ProblemAccessContext $context = null
    ): bool {
        if ($userId < 1) {
            return false;
        }
        $context ??= ProblemAccessContext::general();
        if (! $context->isGeneral()) {
            return $this->contexts->canView(
                $userId,
                $problemId->value(),
                $context
            );
        }
        if ($this->schools === null) {
            if ($visibility === ProblemVisibility::Published) {
                return true;
            }
            if ($this->permissions->can($userId, 'oj_view_hidden_problems')) {
                return true;
            }
            $assignment = $this->assignments->find($problemId);

            return $assignment->isOwner($userId)
                || $assignment->collaboratorRole($userId) !== null;
        }
        $share = $this->share($problemId);
        $scope = $share->scope($visibility);
        $published = $visibility === ProblemVisibility::Published;
        if ($published && $scope === ProblemShare::SITE) {
            return true;
        }
        $schoolKey = $this->schools->keyOf($share->storedSchoolId());
        if ($published && $scope === ProblemShare::SCHOOL && $this->schools->belongsTo($userId, $schoolKey)) {
            return true;
        }
        $assignment = $this->assignments->find($problemId);
        if ($assignment->isOwner($userId) || $assignment->collaboratorRole($userId) !== null) {
            return true;
        }

        return $this->schools->administers($userId, $schoolKey)
            || $this->capabilityInSchool($userId, 'oj_view_hidden_problems', $schoolKey)
            || $this->capabilityInSchool($userId, 'oj_edit_problems', $schoolKey)
            || $this->capabilityInSchool($userId, 'oj_manage_problems', $schoolKey);
    }

    /**
     * D-013 follow-up: a teacher adds a problem to a class or contest of the
     * given school only when they may view it, and a problem that is not
     * published to the whole site (학교 내부 · 나만 · hidden) must belong to
     * that school, so a class never exposes another school's material. On a
     * default-school-only site every problem is in the class's school.
     */
    public function canLinkInSchool(
        int $userId,
        ProblemId $problemId,
        ProblemVisibility $visibility,
        int $schoolKey
    ): bool {
        if (! $this->canView($userId, $problemId, $visibility)) {
            return false;
        }
        if ($this->schools === null) {
            return true;
        }
        $share = $this->share($problemId);
        if ($visibility === ProblemVisibility::Published && $share->scope($visibility) === ProblemShare::SITE) {
            return true;
        }

        return $this->schools->keyOf($share->storedSchoolId()) === $schoolKey;
    }

    public function canEdit(int $userId, ProblemId $problemId): bool
    {
        if ($this->capabilityForProblem($userId, 'oj_edit_problems', $problemId)) {
            return true;
        }
        $assignment = $this->assignments->find($problemId);

        return $assignment->isOwner($userId)
            || $assignment->collaboratorRole($userId) === CollaboratorRole::Editor;
    }

    public function canManageTestData(int $userId, ProblemId $problemId): bool
    {
        if ($this->capabilityForProblem($userId, 'oj_manage_testcases', $problemId)) {
            return true;
        }
        $assignment = $this->assignments->find($problemId);

        return $assignment->isOwner($userId)
            || $assignment->collaboratorRole($userId) === CollaboratorRole::TestcaseManager;
    }

    public function canArchive(int $userId, ProblemId $problemId): bool
    {
        return $this->capabilityForProblem($userId, 'oj_delete_problems', $problemId)
            || $this->assignments->find($problemId)->isOwner($userId);
    }

    public function canManageAssignments(int $userId, ProblemId $problemId): bool
    {
        return $this->capabilityForProblem($userId, 'oj_manage_problems', $problemId)
            || $this->assignments->find($problemId)->isOwner($userId);
    }

    /**
     * D-013: the owner chooses the sharing scope. Owner-less legacy problems
     * fall to the problem managers of their school.
     */
    public function canChangeScope(int $userId, ProblemId $problemId): bool
    {
        if ($userId < 1 || ! $this->isSharingEnabled()) {
            return false;
        }
        $assignment = $this->assignments->find($problemId);
        if ($assignment->ownerUserId() !== null) {
            return $assignment->isOwner($userId);
        }

        return $this->canManageAssignments($userId, $problemId);
    }

    /** D-013: school admins hand a problem to another teacher of its school; they do not edit it. */
    public function canTransferOwnership(int $userId, ProblemId $problemId): bool
    {
        return $userId > 0
            && $this->schools !== null
            && $this->schools->administers($userId, $this->schoolKeyOf($problemId));
    }

    public function schoolKeyOf(ProblemId $problemId): int
    {
        if ($this->schools === null) {
            return SchoolScope::DEFAULT_SCHOOL;
        }

        return $this->schools->keyOf($this->share($problemId)->storedSchoolId());
    }

    /** Collaborators and new owners must belong to the problem's school. */
    public function belongsToSchoolOf(int $userId, ProblemId $problemId): bool
    {
        return $this->schools === null
            || $this->schools->belongsTo($userId, $this->schoolKeyOf($problemId));
    }

    /** The stored school id for problems this person creates (NULL = default school). */
    public function homeStoredSchoolId(int $userId): ?int
    {
        return $this->schools?->storedIdOf($this->schools->homeSchoolKey($userId));
    }

    public function shareOf(ProblemId $problemId): ProblemShare
    {
        return $this->share($problemId);
    }

    public function isSharingEnabled(): bool
    {
        return $this->schools !== null && $this->shares !== null;
    }

    /**
     * Loads the shares of a page of problems at once so canView() does not
     * query per row.
     *
     * @param list<ProblemId> $problemIds
     */
    public function preload(array $problemIds): void
    {
        $this->preloaded = $this->shares === null || $problemIds === [] ? [] : $this->shares->findMany(array_map(
            static fn (ProblemId $problemId): int => $problemId->value(),
            $problemIds
        ));
    }

    /**
     * Published problems the judge DB hides (학교 내부 · 나만) that this person
     * may see in problem lists; site-public ones are visible to everyone anyway.
     *
     * @return list<int>
     */
    public function visibleHiddenPublishedIds(int $userId): array
    {
        if ($userId < 1 || $this->schools === null || $this->shares === null) {
            return [];
        }
        if ($this->isSiteWide($userId)) {
            return $this->shares->publishedHiddenIds();
        }
        $member = $this->schools->schoolKeysOf($userId);
        $managed = $this->schools->adminSchoolKeysOf($userId);
        foreach (['oj_view_hidden_problems', 'oj_edit_problems', 'oj_manage_problems'] as $capability) {
            if ($this->permissions->can($userId, $capability)) {
                $managed = array_merge($managed, $member);
                break;
            }
        }

        return $this->shares->visiblePublishedHiddenIds($userId, $member, array_values(array_unique($managed)));
    }

    /**
     * Which problems the console list shows: null ids for every problem, a
     * list for only those; excluded ids are other schools' problems.
     *
     * @return array{0:list<int>|null, 1:list<int>}
     */
    public function managedScope(int $userId): array
    {
        $managesAll = $this->permissions->can($userId, 'oj_manage_problems');
        if ($this->schools === null || $this->shares === null) {
            return [$managesAll ? null : $this->assignments->problemIdsForUser($userId), []];
        }
        if ($this->isSiteWide($userId)) {
            return [null, []];
        }
        $own = $this->assignments->problemIdsForUser($userId);
        $keys = $this->schools->adminSchoolKeysOf($userId);
        if ($managesAll) {
            $keys = array_merge($keys, $this->schools->schoolKeysOf($userId));
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return [$own, []];
        }
        if (in_array(SchoolScope::DEFAULT_SCHOOL, $keys, true)) {
            return [null, array_values(array_diff($this->shares->idsOutsideSchools($keys), $own))];
        }

        return [array_values(array_unique(array_merge($this->shares->idsInSchools($keys), $own))), []];
    }

    public function canCreate(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_create_problems');
    }

    public function canRunAi(int $userId, ProblemId $problemId): bool
    {
        $canEditWithAi = (
            $this->ai->isAvailable('problem_metadata_generate')
            || $this->ai->isAvailable('problem_authoring_generate')
        ) && $this->canEdit($userId, $problemId);
        $canManageTestDataWithAi = $this->ai->isAvailable(
            'problem_testcase_generate'
        ) && $this->canManageTestData($userId, $problemId);

        return $this->permissions->can($userId, 'oj_manage_problem_ai_assist')
            && ($canEditWithAi || $canManageTestDataWithAi);
    }

    public function canGenerateMetadataAi(
        int $userId,
        ProblemId $problemId
    ): bool {
        return $this->ai->isAvailable('problem_metadata_generate')
            && $this->permissions->can($userId, 'oj_manage_problem_ai_assist')
            && $this->canEdit($userId, $problemId);
    }

    public function canRunAuthoringAi(int $userId, ProblemId $problemId): bool
    {
        return $this->ai->isAvailable('problem_authoring_generate')
            && $this->permissions->can($userId, 'oj_manage_problem_ai_assist')
            && $this->canEdit($userId, $problemId);
    }

    public function canRunNewAuthoringAi(int $userId): bool
    {
        return $this->ai->isAvailable('problem_authoring_generate')
            && $this->permissions->can($userId, 'oj_manage_problem_ai_assist')
            && $this->canCreate($userId);
    }

    public function canRunTestcaseAi(int $userId, ProblemId $problemId): bool
    {
        return $this->ai->isAvailable('problem_testcase_generate')
            && $this->permissions->can($userId, 'oj_manage_problem_ai_assist')
            && $this->canManageTestData($userId, $problemId);
    }

    public function canChangeIds(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_change_problem_ids');
    }

    public function canManageXml(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_manage_problem_xml');
    }

    public function canManageTopics(int $userId): bool
    {
        return $this->permissions->isSuperAdmin($userId);
    }

    public function canManageCategories(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_manage_problems');
    }

    private function share(ProblemId $problemId): ProblemShare
    {
        if ($this->shares === null) {
            return ProblemShare::legacy($problemId);
        }

        return $this->preloaded[$problemId->value()] ?? $this->shares->find($problemId);
    }

    private function isSiteWide(int $userId): bool
    {
        return $this->permissions->isSuperAdmin($userId)
            || ($this->schools?->isSiteOperator($userId) ?? false);
    }

    /** D-013: a global problem capability now reaches only the holder's schools (site operators: all). */
    private function capabilityInSchool(int $userId, string $capability, int $schoolKey): bool
    {
        if (! $this->permissions->can($userId, $capability)) {
            return false;
        }

        return $this->schools === null
            || $this->isSiteWide($userId)
            || $this->schools->belongsTo($userId, $schoolKey);
    }

    private function capabilityForProblem(int $userId, string $capability, ProblemId $problemId): bool
    {
        if (! $this->permissions->can($userId, $capability)) {
            return false;
        }
        if ($this->schools === null || $this->isSiteWide($userId)) {
            return true;
        }

        return $this->schools->belongsTo($userId, $this->schoolKeyOf($problemId));
    }
}
