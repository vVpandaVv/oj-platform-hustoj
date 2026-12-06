<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobHandler;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobHandlerResult;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWorkItem;
use Throwable;

final class LearningChatJobHandler implements JobHandler
{
    public function __construct(private readonly LearningChatService $chat) {}
    public function jobType(): string { return 'learning_chat_generate'; }
    public function handle(JobWorkItem $item): JobHandlerResult
    {
        try {
            $this->chat->run($item->claim()->createdByUserId(), (array) $item->payload());
            return JobHandlerResult::succeeded('learning_chat.completed', '학습 대화 처리를 완료했습니다.');
        } catch (Throwable) {
            // Private errors live in the owner-only conversation, not the shared job log.
            return JobHandlerResult::failed('learning_chat.failed', '학습 답변을 만들지 못했습니다. 대화 창을 확인하세요.');
        }
    }
}
