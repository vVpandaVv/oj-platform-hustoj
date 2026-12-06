<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\WordPressSiteBackupProvider;

require dirname(__DIR__, 2) . '/modules/Migration/Infrastructure/WordPress/WordPressSiteBackupProvider.php';

define('ABSPATH', __DIR__ . '/');
$caps = [];
$multisite = false;
$plugins = [];
$active = [];
$free = 'wpvivid-backuprestore/wpvivid-backuprestore.php';
$pluginsRead = 0;
function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['caps'], true); }
function admin_url(string $path): string { return 'https://example.invalid/wp/wp-admin/' . $path; }
function is_multisite(): bool { return $GLOBALS['multisite']; }
function get_plugins(): array { ++$GLOBALS['pluginsRead']; return $GLOBALS['plugins']; }
function is_plugin_active(string $plugin): bool { return in_array($plugin, $GLOBALS['active'], true); }

function checkStatus(string $state, ?string $page = null, ?string $setup = null): void
{
    $s = WordPressSiteBackupProvider::status();
    if ($s['state'] !== $state || $s['message'] === '' || $s['backup_url'] !== $page
        || $s['restore_url'] !== $page || $s['setup_url'] !== $setup) {
        throw new RuntimeException('Unexpected ' . $state . ' handoff: ' . json_encode($s));
    }
}

checkStatus('forbidden');
$caps = ['manage_options', 'install_plugins'];
checkStatus('forbidden');
if ($pluginsRead !== 0) { throw new RuntimeException('Unauthorized plugin inventory read'); }
$caps = ['manage_options', 'administrator'];
$multisite = true;
checkStatus('unsupported');
$multisite = false;
checkStatus('missing');
$caps[] = 'install_plugins';
checkStatus('missing', setup: admin_url('plugin-install.php?s=wpvivid-backuprestore&tab=search&type=term'));
$plugins[$free] = [];
checkStatus('inactive');
$caps[] = 'activate_plugins';
checkStatus('inactive', setup: admin_url('plugins.php'));
$active = [$free];
checkStatus('unavailable', setup: admin_url('plugins.php'));
define('WPVIVID_PLUGIN_SLUG', 'WPvivid');
define('WPVIVID_PLUGIN_VERSION', ($argv[1] ?? '') === 'old' ? '0.9.139' : '0.9.140');
if (WPVIVID_PLUGIN_VERSION === '0.9.139') {
    checkStatus('unavailable', setup: admin_url('plugins.php'));
} else {
    checkStatus('ready', admin_url('admin.php?page=WPvivid'));
}
$active[] = 'wpvivid-backup-pro/wpvivid-backup-pro.php';
checkStatus('unsupported');
echo "Site backup provider handoffs passed.\n";
