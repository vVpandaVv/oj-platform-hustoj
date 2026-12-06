<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__, 2));

function status_header(int $status): void { http_response_code($status); }

$routes = new \CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry('routes',
    \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition::class);
$transport = new \CodingPanda\OjPlatform\Modules\AccessRouter\Infrastructure\WordPress\WordPressRouteTransport(
    new \CodingPanda\OjPlatform\Modules\AccessRouter\Application\RouteMatcher($routes));
$response = \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::eventStream(static function (): Generator {
    yield "{\"event\":\"first\"}\n";
    usleep(500000);
    yield "{\"event\":\"second\"}\n";
});
ob_start();
ob_start();
if (($argv[1] ?? '') !== 'head') { echo 'buffered debug output must not reach the stream'; }
(new \CodingPanda\OjPlatform\Modules\AccessRouter\Infrastructure\WordPress\WordPressResponseEmitter($transport))
    ->emit($response, ($argv[1] ?? '') === 'head');
