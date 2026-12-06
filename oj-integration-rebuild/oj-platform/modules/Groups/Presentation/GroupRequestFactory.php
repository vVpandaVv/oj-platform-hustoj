<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupSaveCommand;

final class GroupRequestFactory
{
    public function saveCommand(HttpRequest $request): GroupSaveCommand
    {
        return new GroupSaveCommand(
            $request->bodyInt('group_id'),
            $request->bodyString('name'),
            $request->bodyString('slug'),
            $request->bodyString('description'),
            $request->bodyString('visibility', 'private'),
            $request->bodyString('approval_mode', 'manual'),
            $request->bodyBool('enabled'),
            $request->bodyString('blockly_profile_key'),
            $request->bodyString('evaluation_mode', 'normal'),
            $request->bodyString('join_code'),
            self::schoolKey($request->bodyString('school_key'))
        );
    }

    private static function schoolKey(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        // Anything that is not a school key is rejected by the service.
        return preg_match('/^\d{1,18}$/', $value) === 1 ? (int) $value : -1;
    }
}
