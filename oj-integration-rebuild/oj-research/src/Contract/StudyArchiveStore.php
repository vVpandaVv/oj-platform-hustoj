<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Contract;

/** Reversible visibility is independent of research phase, identity erasure and grading data. */
interface StudyArchiveStore
{
    public function read(int $study): array;
    public function change(int $actor,int $study,int $revision,bool $archived,string $command): array;
}
