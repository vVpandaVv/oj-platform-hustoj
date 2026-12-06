<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Application;
interface LiveCompiler
{
    public function compile(array $project): array;
}
