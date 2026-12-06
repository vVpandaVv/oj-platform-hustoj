<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleMenuAccessRule;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\MenuDefinition;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\ConsoleRouteAccessRule;

/**
 * D-013 phase 4: school admins open 변경 기록 to see their school's changes
 * and the notices they receive (site admins already have it by capability).
 */
final class SchoolAdminChangeLogAccessRule implements ConsoleMenuAccessRule, ConsoleRouteAccessRule
{
    private const MENU = 'operations.changes';
    private const ROUTE = 'console.users.changes';

    public function __construct(private readonly SchoolScope $schools)
    {
    }

    public function supports(MenuDefinition|RouteMatch $target): bool
    {
        return $target instanceof MenuDefinition
            ? $target->key() === self::MENU
            : $target->route()->key() === self::ROUTE;
    }

    public function allows(int $userId, MenuDefinition|RouteMatch $target): bool
    {
        unset($target);

        return $userId > 0 && $this->schools->adminSchoolKeysOf($userId) !== [];
    }
}
