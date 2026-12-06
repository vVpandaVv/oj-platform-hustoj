<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolDefaultsService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\SchoolDefaultBanner;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/**
 * D-013 phase 6a: "학교 기본값으로 돌아가기" / "이전 내 버전 다시 쓰기" from
 * the fork banner. It only switches the signed-in person's own version of one
 * owner/key/school; SchoolDefaultsService checks school membership.
 */
final class SchoolDefaultSwitchActionHandler implements ActionHandler
{
    private const OWNER = '/^(?:platform|addon:[a-z][a-z0-9_]{2,63})$/D';
    private const KEY = '/^[a-z][a-z0-9_.-]{0,119}$/D';

    public function __construct(
        private readonly SchoolDefaultsService $defaults,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $back = $this->safeReturn($request->bodyString('return'));
        try {
            $actorUserId = $this->guard->authenticatedActor(SchoolDefaultBanner::ACTION, $request)->userId();
            $owner = $request->bodyString('owner');
            $key = $request->bodyString('key');
            $schoolKey = $request->bodyInt('school_key');
            if (preg_match(self::OWNER, $owner) !== 1 || preg_match(self::KEY, $key) !== 1 || $schoolKey < 0) {
                throw new DomainException('요청을 다시 확인하세요.');
            }
            $message = match ($request->bodyString('operation')) {
                'return' => (function () use ($actorUserId, $owner, $key, $schoolKey): string {
                    $this->defaults->returnToSchool($actorUserId, $owner, $key, $schoolKey);

                    return '학교 기본값을 따릅니다. 내 버전은 남아 있어 다시 쓸 수 있습니다.';
                })(),
                'restore' => (function () use ($actorUserId, $owner, $key, $schoolKey): string {
                    $this->defaults->restoreOwn($actorUserId, $owner, $key, $schoolKey);

                    return '이전 내 버전을 다시 씁니다.';
                })(),
                default => throw new DomainException('요청을 다시 확인하세요.'),
            };

            return $this->responses->redirect($back, new UiMessage('auth.school_default_switched', MessageTone::Success, '설정 바꿈', $message), $actorUserId);
        } catch (DomainException $error) {
            return $this->responses->redirect($back, new UiMessage('auth.school_default_switch_failed', MessageTone::Danger, '설정을 바꾸지 못함', $error->getMessage()), $actorUserId);
        } catch (Throwable) {
            return $this->responses->redirect($back, new UiMessage('auth.school_default_switch_failed', MessageTone::Danger, '설정을 바꾸지 못함', '설정을 바꾸지 못했습니다.'), $actorUserId);
        }
    }

    /** Only same-site paths; anything else returns to the console home. */
    private function safeReturn(string $path): string
    {
        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x20\x7f]/', $path) !== 1 && strlen($path) <= 512
            ? $path : '/oj-console';
    }
}
