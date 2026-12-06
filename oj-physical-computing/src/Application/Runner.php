<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Application;
interface Runner
{
    public function run(array $project, array $exercise): array;
    public function status(): array;
}
