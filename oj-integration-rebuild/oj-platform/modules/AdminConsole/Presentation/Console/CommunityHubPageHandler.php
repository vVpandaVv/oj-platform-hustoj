<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AdminConsole\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuResolver;

final class CommunityHubPageHandler implements RouteHandler
{
    public function __construct(
        private readonly CurrentAccountProvider $accounts,
        private readonly ConsoleMenuResolver $menus
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route, $request);
        $userId = $this->accounts->current()->identity()?->userId() ?? 0;
        $landing = $this->menus->communityLanding($userId);
        return $landing === null
            ? HttpResponse::forbidden('이용할 수 있는 커뮤니티 관리 화면이 없습니다.')
            : HttpResponse::redirect($landing->url());
    }
}
