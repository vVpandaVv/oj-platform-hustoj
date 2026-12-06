<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

final class QuizXmlState
{
    public function __construct(private readonly string $fingerprint)
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) {
            throw new \InvalidArgumentException('퀴즈 XML 기준 상태가 올바르지 않습니다.');
        }
    }

    public static function capture(?QuizRevision $draft, ?QuizRevision $published): self
    {
        $revisions = [];
        foreach ([$draft, $published] as $revision) {
            $questions = [];
            foreach ($revision?->definition()->questions() ?? [] as $question) {
                // Include answer text and row identities, which legacy content hashes omit.
                $questions[] = [$question->id(), $question->key(), $question->acceptedAnswers(),
                    array_map(static fn (QuizChoice $c): int => $c->id(), $question->choices())];
            }
            $revisions[] = $revision === null ? null
                : [$revision->id(), $revision->status(), $revision->contentHash(), $questions];
        }
        return new self(hash('sha256', json_encode($revisions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    public function fingerprint(): string { return $this->fingerprint; }
    public function equals(self $other): bool { return hash_equals($this->fingerprint, $other->fingerprint); }
}
