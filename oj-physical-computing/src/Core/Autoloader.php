<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Core;
final class Autoloader
{
    public static function register(): void { spl_autoload_register([self::class, 'autoload']); }
    public static function autoload(string $class): void
    {
        if (!str_starts_with($class, 'OjPhysicalComputing\\')) { return; }
        $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen('OjPhysicalComputing\\'))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
}
