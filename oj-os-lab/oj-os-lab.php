<?php
/**
 * Plugin Name: OJ OS Lab
 * Description: 운영체제의 틱별 실행과 알고리즘 비교 실습.
 * Version: 1.2.0-rc.2
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Requires Plugins: oj-platform
 * Author: CodingPanda
 * License: GPL-3.0-or-later
 * Text Domain: oj-os-lab
 */
declare(strict_types=1);
defined('ABSPATH') || exit;
define('OJ_OS_LAB_VERSION', '1.2.0-rc.2');
define('OJ_OS_LAB_FILE', __FILE__);
require_once __DIR__ . '/src/Core/Autoloader.php';
\OjOsLab\Core\Autoloader::register();
\OjOsLab\Core\Plugin::boot();
register_activation_hook(__FILE__, [\OjOsLab\Core\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\OjOsLab\Core\Plugin::class, 'deactivate']);
