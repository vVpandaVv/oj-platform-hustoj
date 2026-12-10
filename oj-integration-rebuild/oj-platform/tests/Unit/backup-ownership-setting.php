<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Settings\Application\SettingsService;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingDefinition;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingStore;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

// The AI dashboard backup approval is a public install fingerprint, not a secret. It must
// round-trip through the real settings service as a plain array (2.19.0 stored it as
// "sensitive", so every console approval failed and reads never yielded the array).
$registry = new DefinitionRegistry('settings', SettingDefinition::class);
$definitions = require $pluginRoot . '/config/settings.php';
foreach ($definitions as $definition) {
    $registry->register(SettingDefinition::fromArray($definition));
}
$backup = array_values(array_filter($definitions, static fn (array $d): bool => $d['key'] === 'backup_ownership'));
$check(count($backup) === 1 && $backup[0]['sensitive'] === false, 'backup_ownership must be a non-sensitive setting.');

$store = new class implements SettingStore {
    public array $options = [];
    public function read(string $optionName, mixed $default = null): mixed { return $this->options[$optionName] ?? $default; }
    public function write(string $optionName, mixed $value): bool { $this->options[$optionName] = $value; return true; }
};
$settings = new SettingsService($registry, $store);

$empty = $settings->read('backup_ownership', []);
$check($empty->revision() === 0 && $empty->value() === [], 'An unapproved site reads an empty approval at revision 0.');

$approval = ['binding' => 'v1:' . str_repeat('a', 64), 'installation' => str_repeat('b', 32), 'sitePrefix' => 'wp_',
    'actor' => 1, 'approvedAt' => '2026-12-08T00:00:00Z'];
$saved = $settings->save('backup_ownership', $approval, $empty->revision());
$check($saved->revision() === 1, 'Saving the approval advances the revision.');
$read = $settings->read('backup_ownership', []);
$check(is_array($read->value()) && $read->value() === $approval, 'The approval reads back as the same array.');
$check(($store->options['oj_platform_backup_ownership']['value'] ?? null) === $approval, 'The option stores the plain approval.');

$stale = false;
try { $settings->save('backup_ownership', $approval, 0); } catch (RuntimeException) { $stale = true; }
$check($stale, 'A stale approval form is rejected.');

echo "Backup ownership setting OK: {$checks} checks.\n";
