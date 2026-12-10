<?php
/**
 * Plugin Name: 이달의 발견 · OJ 웹진
 * Description: OJ와 연동하는 중학생용 월간 정보과학 웹진입니다.
 * Version: 1.0.0-rc.11
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Requires Plugins: oj-platform
 * Update URI: false
 * Text Domain: oj-science-webzine
 */
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

defined('ABSPATH')||exit;
require_once __DIR__.'/module.php';

Core\Plugin::boot(__FILE__);
