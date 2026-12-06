<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/** D-013 phase 5: saves a material's scope or co-editors from ContentSharingPanel. */
final class ContentSharingActionHandler implements ActionHandler
{
    public function __construct(
        private readonly ContentSharingService $sharing,
        private readonly WordPressUserGateway $users,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $back = $this->safeReturn($request->bodyString('return'));
        try {
            $actorUserId = $this->guard->authenticatedActor(ContentSharingPanel::ACTION, $request)->userId();
            $share = $this->sharing->find($request->bodyString('owner'), $request->bodyString('item_type'), $request->bodyInt('item_id'));
            if ($share === null) {
                throw new DomainException('자료를 찾지 못했습니다.');
            }
            $message = match ($request->bodyString('operation')) {
                'scope' => (function () use ($actorUserId, $share, $request): string {
                    $next = $this->sharing->setScope($actorUserId, $share, $request->bodyString('scope'));

                    return '공개 범위를 "' . \CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare::scopeLabel($next->scope()) . '"(으)로 바꿨습니다.';
                })(),
                'add' => (function () use ($actorUserId, $share, $request): string {
                    $target = $this->users->findByLogin(trim($request->bodyString('login')));
                    if ($target === null) {
                        throw new DomainException('그 아이디의 사용자를 찾지 못했습니다.');
                    }
                    $this->sharing->addEditor($actorUserId, $share, $target->userId());

                    return $target->displayName() . '님을 공동 편집자로 지정했습니다.';
                })(),
                'remove' => (function () use ($actorUserId, $share, $request): string {
                    $this->sharing->removeEditor($actorUserId, $share, $request->bodyInt('user_id'));

                    return '공동 편집자에서 뺐습니다.';
                })(),
                default => throw new DomainException('요청을 다시 확인하세요.'),
            };

            return $this->responses->redirect($back, new UiMessage('auth.content_sharing_saved', MessageTone::Success, '공유 설정 저장', $message), $actorUserId);
        } catch (DomainException $error) {
            return $this->responses->redirect($back, new UiMessage('auth.content_sharing_failed', MessageTone::Danger, '공유 설정 실패', $error->getMessage()), $actorUserId);
        } catch (Throwable) {
            return $this->responses->redirect($back, new UiMessage('auth.content_sharing_failed', MessageTone::Danger, '공유 설정 실패', '공유 설정을 저장하지 못했습니다.'), $actorUserId);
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
