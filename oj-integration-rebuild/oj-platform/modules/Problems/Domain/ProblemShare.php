<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

/**
 * D-013 phase 5: which school a problem belongs to and how widely it is shared.
 *
 * Kept in the platform DB (problem_ownerships). A row without a scope is a
 * legacy problem: published problems count as 사이트 공개, hidden ones as 나만,
 * and the judge's defunct flag stays the publish state. A scoped problem keeps
 * its publish state here, because the judge DB stores every problem that is not
 * published to the whole site as hidden (defunct = 'Y').
 */
final class ProblemShare
{
    public const PRIVATE = 'private';
    public const SCHOOL = 'school';
    public const SITE = 'site';
    public const SCOPES = [self::PRIVATE, self::SCHOOL, self::SITE];

    public function __construct(
        private readonly ProblemId $problemId,
        private readonly ?int $storedSchoolId = null,
        private readonly ?string $storedScope = null,
        private readonly ?bool $storedPublished = null
    ) {
    }

    public static function legacy(ProblemId $problemId): self
    {
        return new self($problemId);
    }

    public static function label(string $scope): string
    {
        return match ($scope) {
            self::PRIVATE => '나만',
            self::SITE => '사이트 공개',
            default => '학교 내부',
        };
    }

    public static function isValidScope(string $scope): bool
    {
        return in_array($scope, self::SCOPES, true);
    }

    public function problemId(): ProblemId
    {
        return $this->problemId;
    }

    public function storedSchoolId(): ?int
    {
        return $this->storedSchoolId;
    }

    /** True once a scope has been stored; legacy rows derive it from the judge state. */
    public function isScoped(): bool
    {
        return $this->storedScope !== null && self::isValidScope($this->storedScope) && $this->storedPublished !== null;
    }

    /** The scope, deriving legacy rows from the (judge) publish state. */
    public function scope(ProblemVisibility $judgeVisibility): string
    {
        if ($this->isScoped()) {
            return (string) $this->storedScope;
        }

        return $judgeVisibility === ProblemVisibility::Published ? self::SITE : self::PRIVATE;
    }

    /** The effective publish state, given what the judge DB says. */
    public function visibility(ProblemVisibility $judgeVisibility): ProblemVisibility
    {
        if (! $this->isScoped()) {
            return $judgeVisibility;
        }

        return $this->storedPublished ? ProblemVisibility::Published : ProblemVisibility::Archived;
    }

    /** What the judge DB must store: only published site-wide problems are visible to old HUSTOJ pages and site rankings. */
    public static function judgeVisibility(bool $published, string $scope): ProblemVisibility
    {
        return $published && $scope === self::SITE ? ProblemVisibility::Published : ProblemVisibility::Archived;
    }
}
