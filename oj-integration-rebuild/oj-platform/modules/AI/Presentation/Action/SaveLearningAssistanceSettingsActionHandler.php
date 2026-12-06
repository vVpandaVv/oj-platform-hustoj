<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\AI\Application\LearningAssistanceSettingsService;
use CodingPanda\OjPlatform\Modules\AI\Domain\LearningAssistanceSettings;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use Throwable;

final class SaveLearningAssistanceSettingsActionHandler implements ActionHandler
{
    public const ACTION = 'oj_save_learning_assistance_settings';
    public function __construct(private readonly LearningAssistanceSettingsService $settings, private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses, private readonly ErrorReporter $errors) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $userId = 0;
        try {
            $userId = $this->guard->actor(self::ACTION, $request, 'oj_manage_ai_feedback')->userId();
            $restricted = $request->bodyString('chat_policy_version') === '1'
                ? $request->bodyString('restrict_problem_solutions') === '1'
                : $this->settings->current()->restrictProblemSolutions;
            $this->settings->save(new LearningAssistanceSettings(
                $request->bodyString('chat_enabled') === '1', $request->bodyString('repeat_enabled') === '1',
                $request->bodyString('auto_generate') === '1', $request->bodyInt('threshold'),
                $request->bodyInt('repeat_every'), $request->bodyInt('cooldown_seconds'), $request->bodyInt('history_minutes'),
                $restricted, $request->bodyString('screen_policy_version') === '1'
                    ? new \CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy(
                        array_values(array_unique(preg_split('/\s+/', trim($request->bodyString('blocked_pages')), -1, PREG_SPLIT_NO_EMPTY))),
                        array_keys(array_filter(\CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy::FIELDS,
                            static fn (string $key): bool => $request->bodyBool('exclude_' . $key), ARRAY_FILTER_USE_KEY)),
                        array_values(array_unique(preg_split('/\s+/', trim($request->bodyString('guide_only_pages')), -1, PREG_SPLIT_NO_EMPTY))))
                    : $this->settings->current()->screenPolicy
            ), $request->bodyInt('expected_revision'));
            $message = new UiMessage('learning_assistance.saved', MessageTone::Success, '학습 도움 설정 저장 완료', '새 요청부터 적용합니다.');
        } catch (Throwable $error) {
            $this->errors->report($error);
            $message = new UiMessage('learning_assistance.failed', MessageTone::Danger, '학습 도움 설정 저장 실패',
                $error instanceof \DomainException || $error instanceof \InvalidArgumentException ? $error->getMessage() : '설정을 다시 확인해 주세요.');
        }
        return $this->responses->redirect('/oj-console/submissions/ai-feedback', $message, $userId);
    }
}
