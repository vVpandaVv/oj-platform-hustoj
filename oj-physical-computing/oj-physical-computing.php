<?php
/**
 * Plugin Name: 피지컬 컴퓨팅
 * Description: micro:bit·Arduino Uno 실습, 상태 유지 시뮬레이션과 핀·시간 조건 기반 자동 채점.
 * Version: 1.2.0-rc.1
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Requires Plugins: oj-platform
 * Author: CodingPanda
 * License: GPL-3.0-or-later
 * Text Domain: oj-physical-computing
 */
declare(strict_types=1);
defined('ABSPATH') || exit;
define('OJ_PHYSICAL_COMPUTING_VERSION', '1.2.0-rc.1');
define('OJ_PHYSICAL_COMPUTING_FILE', __FILE__);
define('OJ_PHYSICAL_COMPUTING_PATH', __DIR__ . DIRECTORY_SEPARATOR);
require_once __DIR__ . '/src/Core/Autoloader.php';
\OjPhysicalComputing\Core\Autoloader::register();
\OjPhysicalComputing\Core\Plugin::boot();
register_activation_hook(__FILE__, [\OjPhysicalComputing\Core\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\OjPhysicalComputing\Core\Plugin::class, 'deactivate']);
