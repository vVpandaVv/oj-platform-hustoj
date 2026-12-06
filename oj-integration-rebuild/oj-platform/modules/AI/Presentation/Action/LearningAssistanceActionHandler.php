<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\AI\Application\LearningChatService;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use DomainException;
use Throwable;

final class LearningAssistanceActionHandler implements ActionHandler
{
    public const ACTION = 'oj_learning_assistance';
    public function __construct(private readonly LearningChatService $chat, private readonly ActionAccessGuard $guard, private readonly ErrorReporter $errors,
        private readonly \CodingPanda\OjPlatform\Ui\Component\SiteDateFormatter $dates = new \CodingPanda\OjPlatform\Ui\Component\SiteDateFormatter(),
        private readonly ?\CodingPanda\OjPlatform\Modules\AI\Contract\ChatScreenTicket $screens = null) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $status = 200;
        try {
            $actor = $this->guard->authenticatedActor(self::ACTION, $request);
            $selection = [];
            foreach (['problem_id', 'submission_id', 'class_id', 'contest_id'] as $key) { $selection[$key] = $request->bodyInt($key); }
            $selection['draft_source'] = $request->bodyString('draft_source');
            $addonContext=$request->bodyString('addon_context');
            if ($addonContext!=='') {
                try { $decoded=strlen($addonContext)<=2048 ? json_decode($addonContext,true,8,JSON_THROW_ON_ERROR) : null; }
                catch (\JsonException) { $decoded=null; }
                if (!is_array($decoded)) { throw new DomainException('화면 자료 연결 형식이 올바르지 않습니다.'); }
                $selection['addon_context']=$decoded;
            }
            $operation = $request->bodyString('operation', 'bootstrap');
            if ($this->screens !== null && in_array($operation, ['bootstrap','send','new_session'], true)) {
                $screen = $this->screens->verify($request->bodyString('screen_ticket'));
                if ($screen['path'] !== $request->bodyString('screen_path') && $screen['path'] !== '/private') {
                    throw new DomainException('화면 주소가 변경되었습니다. 페이지를 새로고침한 뒤 질문해 주세요.');
                }
                $selection['screen_path'] = $screen['path'];
                $selection['screen_problem_ids'] = array_slice($request->bodyIntList('screen_problem_ids'), 0, 20);
                $selection['class_id'] = $screen['class_id'];
                $selection['contest_id'] = $screen['contest_id'];
            }
            $snapshot=$request->bodyString('addon_snapshot');
            if ($snapshot!=='') {
                try { $fields=$operation==='send' && strlen($snapshot)<=24000 ? json_decode($snapshot,true,8,JSON_THROW_ON_ERROR) : null; }
                catch (\JsonException) { $fields=null; }
                if (!is_array($fields) || $fields===[] || array_is_list($fields)) { throw new DomainException('현재 실습 상태 형식 또는 크기를 확인하세요.'); }
                $selection['addon_snapshot']=$fields;
            }
            if ($operation === 'bootstrap' && ($selection['addon_context'] ?? []) !== []) {
                $this->guard->throttle('learning_chat_context', (string) $actor->userId(), 60, 60);
            }
            if ($operation === 'stream') {
                $this->guard->throttle('learning_chat_stream', (string) $actor->userId(), 30, 60);
                $sessionId = $request->bodyString('session_id');
                $requestId = $request->bodyString('request_id');
                if (preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $requestId) !== 1) {
                    throw new DomainException('대화 연결 정보가 올바르지 않습니다. 대화창을 다시 열어 주세요.');
                }
                $userId = $actor->userId();
                $stream = new LearningChatStream(fn (bool $full): array => $full
                    ? $this->chat->status($userId) : $this->chat->progress($userId));
                return HttpResponse::eventStream(function () use ($stream, $sessionId, $requestId): \Generator {
                    try { yield from $stream->frames($sessionId, $requestId); }
                    catch (Throwable $error) {
                        $this->errors->report($error);
                        yield LearningChatStream::frame('error', ['message' => '실시간 연결이 끊겼습니다. 답변 상태를 다시 확인합니다.']);
                    }
                });
            }
            if (in_array($operation, ['archives', 'archived', 'new_session'], true)) {
                $this->guard->throttle('learning_chat_history', (string) $actor->userId(), 30, 60);
            }
            if ($operation === 'send') {
                $this->guard->throttle('learning_chat', (string) $actor->userId(), 10, 60);
                $value = $this->chat->send($actor->userId(), $actor->userLogin(), $selection,
                    $request->bodyString('question'), $request->bodyString('request_id'));
                $status = 202;
            } else {
                $value = match ($operation) {
                    'bootstrap' => $this->chat->bootstrap($actor->userId(), $actor->userLogin(), $selection),
                    'status' => $this->chat->status($actor->userId(), $request->bodyString('scope') ?: null),
                    'cancel' => $this->chat->cancel($actor->userId()),
                    'clear' => $this->chat->cancel($actor->userId(), true),
                    'archives' => $this->chat->archives($actor->userId()),
                    'archived' => $this->chat->archived($actor->userId(), $request->bodyString('archive_id')),
                    'new_session' => $this->newSession($actor->userId(), $actor->userLogin(), $selection),
                    default => throw new DomainException('학습 도움 작업이 올바르지 않습니다.'),
                };
            }
            foreach ($value['archives'] ?? [] as $index => $item) { $value['archives'][$index]['ended_label'] = $this->dates->formatTimestamp($item['ended_at']); }
            if (isset($value['archive'])) { $value['archive']['ended_label'] = $this->dates->formatTimestamp($value['archive']['ended_at']); }
            $value = ['ok' => true] + $value;
        } catch (DomainException $error) {
            $status = 403;
            $value = ['ok' => false, 'message' => $error->getMessage()];
        } catch (Throwable $error) {
            $this->errors->report($error);
            $status = 500;
            $value = ['ok' => false, 'message' => '학습 도움 요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'];
        }
        return new HttpResponse($status, ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'private, no-store'],
            json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function newSession(int $userId, string $login, array $selection): array
    {
        $this->chat->endSession($userId);
        return $this->chat->bootstrap($userId, $login, $selection);
    }
}
