<?php
declare(strict_types=1);

// Standalone fixtures use the real public API instead of duplicating its mapping.
if(!class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)){
    $webzineFixtureCore=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';
    require_once $webzineFixtureCore.'/src/Kernel/Autoloader.php';
    \CodingPanda\OjPlatform\Kernel\Autoloader::register($webzineFixtureCore);
}
