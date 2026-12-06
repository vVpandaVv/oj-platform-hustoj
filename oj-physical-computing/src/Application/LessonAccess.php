<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Application;
interface LessonAccess
{
    /** Complete active lesson metadata, capped at 100; null is unavailable. */
    public function learningLessons(): ?array;
    public function lessonTitle(int $classId, bool $teacher): string;
    /** Current members of one group the teacher manages; lesson results are shown per group, not per class roster. */
    public function groupRoster(int $groupId, string $cursor, int $limit, ?string $contextRevision = null, ?string $rosterRevision = null): array;
}
