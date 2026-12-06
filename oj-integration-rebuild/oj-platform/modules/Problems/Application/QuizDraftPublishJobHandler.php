<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobHandler;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobHandlerResult;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWorkItem;
use DomainException;

final class QuizDraftPublishJobHandler implements JobHandler
{
    public function __construct(private readonly QuizBulkPublicationService $service) {}

    public function jobType(): string { return 'quiz_draft_publish'; }

    public function handle(JobWorkItem $item): JobHandlerResult
    {
        try { $result = $this->service->execute($item->claim()->createdByUserId(), $item->payload()); }
        catch (DomainException $error) { return JobHandlerResult::needsAttention('quiz.publish_state_changed', $error->getMessage()); }
        return JobHandlerResult::succeeded('quiz.published', $result['message'], $result);
    }
}
