<?php
/**
 * Plugin Name: OJ 논술 문답 평가
 * Description: 학습 내용을 바탕으로 AI가 소크라테스식으로 묻는 구술평가입니다. 담당 그룹에 배포하고 채점·공개·반 분석까지 진행합니다.
 * Version: 2.16.12
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Requires Plugins: oj-platform
 * License: GPL-3.0-or-later
 * Text Domain: oj-essay-interview
 */
declare(strict_types=1);

defined('ABSPATH') || exit;

define('OJ_ESSAY_INTERVIEW_FILE', __FILE__);
define('OJ_ESSAY_INTERVIEW_VERSION', '2.16.12');
require_once __DIR__ . '/src/Core/Autoloader.php';
\OJ\EssayInterview\Core\Autoloader::register();
\OJ\EssayInterview\Core\Plugin::boot();
register_activation_hook(__FILE__, [\OJ\EssayInterview\Core\Plugin::class, 'activate']);
