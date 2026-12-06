<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

final class QuizXmlItem
{
    public function __construct(
        private readonly int $index,
        private readonly ProblemId $problemId,
        private readonly QuizDefinition $definition
    ) {
        if ($index < 0) { throw new \InvalidArgumentException('퀴즈 XML 항목 번호가 올바르지 않습니다.'); }
    }

    public function index(): int { return $this->index; }
    public function problemId(): ProblemId { return $this->problemId; }
    public function definition(): QuizDefinition { return $this->definition; }
}
