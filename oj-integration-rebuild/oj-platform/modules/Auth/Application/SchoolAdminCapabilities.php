<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityImplication;

/**
 * D-013: a school admin, appointed by a site operator, manages the users of
 * their school without a WordPress role. Which users they reach is limited by
 * SchoolScope::userManagementSchoolKeysOf (their admin schools only).
 *
 * Role management, school management and deleted-user records stay with the
 * site's own roles: they are not limited to one school.
 */
final class SchoolAdminCapabilities implements CapabilityImplication
{
    /** D-014: shown as "학교 관리자 지정" on the user permission view. */
    public const IMPLIED = [
        'oj_access_console',
        'oj_manage_users',
        'oj_create_users',
        'oj_edit_users',
        'oj_deactivate_users',
        'oj_approve_user_registrations',
    ];

    public function __construct(private readonly SchoolScope $schools)
    {
    }

    public function implies(int $userId, string $capability): bool
    {
        return $userId > 0
            && in_array($capability, self::IMPLIED, true)
            && $this->schools->adminSchoolKeysOf($userId) !== [];
    }
}
