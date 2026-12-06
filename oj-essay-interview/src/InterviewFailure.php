<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use RuntimeException;

final class InterviewFailure extends RuntimeException
{
    private const STAGES = [
        'plan.action', 'plan.question', 'plan.aim', 'plan.criterion', 'plan.score', 'plan.materialQuote',
        'plan.scenario', 'plan.refocusTask', 'plan.excerpt', 'plan.material_unmatched', 'plan.no_candidate',
        'scope.unsupported', 'scope.verdict', 'core.verdict', 'grade.items', 'grade.criterion', 'grade.score', 'grade.evidence',
        'grade.review', 'gateway.runtime', 'gateway.route', 'gateway.failed', 'gateway.pending', 'gateway.uncertain',
        'session.result',
    ];

    public readonly string $stage;

    public function __construct(string $stage, int $status = 503)
    {
        $this->stage = in_array($stage, self::STAGES, true) ? $stage : 'unknown';
        parent::__construct('AI 응답을 확인할 수 없습니다.', $status);
    }
}
