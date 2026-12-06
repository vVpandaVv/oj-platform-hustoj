<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AccessRouter\Application;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\AuthenticationRequirement;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\LoginReturnLocation;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandlerCollection;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\SafeRedirect;

final class SafeRedirectResolver implements SafeRedirect
{
    public function __construct(
        private readonly RouteMatcher $matcher,
        private readonly RouteHandlerCollection $handlers
    ) {
    }

    public function afterLogin(string $candidate): string
    {
        if (
            $candidate === ''
            || ! str_starts_with($candidate, '/')
            || str_starts_with($candidate, '//')
            || strlen($candidate) > 4096
            || preg_match('/[[:cntrl:]]/', $candidate)
        ) {
            return '/';
        }

        $path = parse_url($candidate, PHP_URL_PATH);
        if (! is_string($path) || str_contains(rawurldecode($path), '\\')
            || preg_match('~(?:^|/)[.]{1,2}(?:/|$)|[[:cntrl:]]|//~', rawurldecode($path))) {
            return '/';
        }

        $match = $this->matcher->match('GET', $path);
        if (
            $match === null
            || $match->route()->authentication() !== AuthenticationRequirement::Authenticated
            || $match->route()->responseType() !== 'html'
            || $this->handlers->find($match->route()->key()) === null
        ) {
            return '/';
        }

        parse_str((string) parse_url($candidate, PHP_URL_QUERY), $query);
        return LoginReturnLocation::build($match, $path, $query);
    }
}
