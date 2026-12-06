<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder;
use TeachingTools\Addon\Oj_Platform_Registration;

define('TEACHING_TOOLS_PATH', dirname(__DIR__) . '/');
define('TEACHING_TOOLS_FILE', TEACHING_TOOLS_PATH . 'teaching-tools.php');
define('TEACHING_TOOLS_VERSION', (require TEACHING_TOOLS_PATH . 'plugin-package.php')['version']);
function __(string $text, string $domain = ''): string { return $text; }

require TEACHING_TOOLS_PATH . 'src/Core/Autoloader.php';
TeachingTools\Core\Autoloader::register();
spl_autoload_register(static function (string $class): void {
    $prefix = 'CodingPanda\\OjPlatform\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});

$builder = new AddonManifestBuilder();
Oj_Platform_Registration::manifest($builder);
$manifest = $builder->close();
$audiences = [];
foreach ($manifest->capabilities() as $capability) { $audiences[$capability->key()] = $capability->audience(); }
if ($audiences !== ['teaching_tools_host' => 'educator', 'teaching_tools_join' => 'learner', 'teaching_tools_settings' => 'operator']) {
    throw new RuntimeException('Unexpected capability audiences (D-012: settings is the operator level).');
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TEACHING_TOOLS_PATH . 'src', FilesystemIterator::SKIP_DOTS)) as $file) {
    $code = (string) file_get_contents($file->getPathname());
    if (preg_match('/is_super_admin\(|user_can\(\s*\$\w+\s*,\s*Capabilities::/', $code)) {
        throw new RuntimeException('Administrator bypass or unmapped capability check in ' . $file->getFilename());
    }
}
$bundles = [];
foreach ($manifest->assetBundles() as $bundle) { $bundles[$bundle->key()] = $bundle->scripts(); }
foreach ($manifest->publicPages() as $page) {
    if ($page->path() !== '/oj-addons/teaching-tools/join') { continue; }
    $scripts = [];
    foreach ($page->assetBundles() as $key) { array_push($scripts, ...$bundles[$key]); }
    $discovery = array_search('resources/js/discovery-client.js', $scripts, true);
    $join = array_search('resources/js/join.js', $scripts, true);
    if ($discovery === false || $join === false || $discovery >= $join || count($scripts) !== count(array_unique($scripts))) {
        throw new RuntimeException('Invalid discovery/join script order or duplicate script.');
    }
    echo "Full Teaching Tools manifest accepted; join scripts and load order verified.\n";
    return;
}
throw new RuntimeException('Missing public join page.');
