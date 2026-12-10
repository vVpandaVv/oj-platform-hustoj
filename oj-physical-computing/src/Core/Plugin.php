<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Core;

use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use OjPhysicalComputing\Addon\Registration;
use OjPhysicalComputing\Application\PracticeService;
use OjPhysicalComputing\Application\LessonService;
use OjPhysicalComputing\Storage\Installer;
use OjPhysicalComputing\Storage\WpdbRepository;
use OjPhysicalComputing\Storage\WpdbLessonRepository;
use OjPhysicalComputing\Support\HttpRunner;
use OjPhysicalComputing\Support\LearnerCapabilities;
use OjPhysicalComputing\Support\PlatformAccess;
use OjPhysicalComputing\Support\Privacy;
use OjPhysicalComputing\Support\Settings;

final class Plugin
{
    private static ?AddonRuntimeContextV1 $runtime = null;
    public static function boot(): void
    {
        Registration::register(); Settings::register(); LearnerCapabilities::register(); Privacy::register();
        \OjPhysicalComputing\Assessment\Module::register();
        add_filter('oj_assessment_share_providers_v2', [\OjPhysicalComputing\Assessment\AssessmentShare::class, 'register']);
        add_action('rest_api_init',[\OjPhysicalComputing\Addon\SetupRest::class,'register']);
        add_action('plugins_loaded', [Installer::class, 'maybeInstall'], 12);
        add_action('init', [self::class, 'schedule']);
        add_action('oj_physical_computing_cleanup', [self::class, 'cleanup']);
        add_action('oj_physical_computing_cleanup_continue', [self::class, 'cleanup']);
    }
    public static function connect(AddonRuntimeContextV1 $runtime): void { self::$runtime = $runtime; }
    public static function runtime(): ?AddonRuntimeContextV1 { return self::$runtime; }
    public static function participation(): ?object
    {
        return self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationRuntimeContextV1
            ? self::$runtime->participation() : null;
    }
    /** Addon API 1.14 school gateway (D-013), or null on older platforms: callers keep the previous rules. */
    public static function schools(): ?\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1
    {
        $runtime = self::$runtime;
        if (!interface_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1::class) || !$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1) { return null; }
        try { return $runtime->schools(); } catch (\Throwable) { return null; }
    }
    public static function repository(): WpdbRepository { global $wpdb; return new WpdbRepository($wpdb); }
    public static function service(): PracticeService { return new PracticeService(self::repository(), new PlatformAccess(), new HttpRunner(), \OjPhysicalComputing\Support\ExerciseSharing::current()); }
    public static function lessons(): LessonService
    { global $wpdb; $access = new PlatformAccess(); return new LessonService(new WpdbLessonRepository($wpdb), self::repository(), $access, $access, new HttpRunner(), \OjPhysicalComputing\Support\ExerciseSharing::current()); }
    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) { wp_die('피지컬 컴퓨팅은 사이트별로 활성화해 주세요.'); }
        if (PHP_VERSION_ID < 80300 || !defined('OJ_PLATFORM_VERSION') || version_compare((string) OJ_PLATFORM_VERSION, '2.18.4', '<')
            || !defined('OJ_PLATFORM_ADDON_API_VERSION') || version_compare((string) OJ_PLATFORM_ADDON_API_VERSION, '1.17.0', '<')
            || !interface_exists(AddonRuntimeContextV1::class)) { wp_die('PHP 8.3, OJ Platform 2.18.4 이상과 Addon API 1.17 이상이 필요합니다.'); }
        Settings::adoptExistingRunnerConnection();
        if (!Installer::install()) { wp_die('피지컬 컴퓨팅 기록 테이블을 만들지 못했습니다. 데이터베이스 권한을 확인해 주세요.'); }
        self::schedule();
    }
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('oj_physical_computing_cleanup');
        wp_clear_scheduled_hook('oj_physical_computing_cleanup_continue');
    }
    public static function schedule(): void
    {
        if (!wp_next_scheduled('oj_physical_computing_cleanup')) { wp_schedule_event(time() + 3600, 'daily', 'oj_physical_computing_cleanup'); }
    }
    public static function cleanup(): void
    {
        try {
            $days = (int) Settings::get()['retentionDays'];
            $repository = self::repository();
            // Each callback has fixed row budgets. Even with retention disabled,
            // stale quota keys and old summary conversions still make progress.
            $more = $repository->purge($days);
            $more = \OjPhysicalComputing\Assessment\Privacy::purge($days) || $more;
            $more = $repository->backfillAttemptSummaries() || $more;
            $more = Privacy::resumePendingErasure() || $more;
            if ($more) { self::continueCleanup(); }
            delete_option('oj_physical_computing_cleanup_error');
        } catch (\Throwable) {
            update_option('oj_physical_computing_cleanup_error', gmdate('c'), false);
            try { self::continueCleanup(); } catch (\Throwable) { /* The error remains visible in site health. */ }
        }
    }
    private static function continueCleanup(): void
    {
        if (!wp_next_scheduled('oj_physical_computing_cleanup_continue')
            && wp_schedule_single_event(time() + 60, 'oj_physical_computing_cleanup_continue') !== true) {
            throw new \RuntimeException('Microbit cleanup scheduling failed.');
        }
    }
}
