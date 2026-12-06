<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

/** Authorized original numeric evidence, before display strings or aggregation. */
interface AssessmentSourceReader
{
    /**
     * @return array{complete:bool,issues:array,records:list<array{provider:string,ref:string,studentId:int,title:string,state:string,version:string|array,sourceHash:string,total:int|float|null,maximum:int|float|null,rubric:array,occurredAt:string|null,sourceUrl:string}>}
     * Records may also contain approved feedback/note and raw measurement metadata.
     * An incomplete read must never be treated as an empty or zero-score result.
     */
    public function group(int $actor, int $group, array $selection): array;
}
