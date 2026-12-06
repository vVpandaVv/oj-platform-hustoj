<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\PlatformDb\Contract;

/** Optional checked-read boundary for fail-closed policy repositories. */
interface DatabaseReadStatus { public function assertReadSucceeded():void; }
