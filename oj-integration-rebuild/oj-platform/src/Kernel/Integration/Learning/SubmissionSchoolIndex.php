<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

/**
 * D-014 decision 2: the school data a submission's school is read from —
 * contests (contest_settings), classes and the class-context of each
 * submission (submission_contexts), and problems (problem_ownerships). School key 0
 * is the default school; rows without a school belong to it.
 *
 * @internal
 */
interface SubmissionSchoolIndex
{
    /** @return list<int> every school key in use, always with 0 */
    public function schoolKeys(): array;

    /**
     * Contests or problems stored with a school key inside (or outside) the
     * given keys. Contests and problems without a row are not listed.
     *
     * @param 'contests'|'problems' $kind
     * @param list<int> $schoolKeys
     * @return list<int>
     */
    public function entityIds(string $kind, array $schoolKeys, bool $inside): array;

    /**
     * Submissions made in a class whose school key is inside (or outside)
     * the given keys.
     *
     * @param list<int> $schoolKeys
     * @return list<int>
     */
    public function classSubmissionIds(array $schoolKeys, bool $inside): array;

    /**
     * @param 'contests'|'classes'|'problems' $kind
     * @param list<int> $ids
     * @return array<int, int> id => school key; ids without a row are left out (default school)
     */
    public function schoolKeysOf(string $kind, array $ids): array;
}
