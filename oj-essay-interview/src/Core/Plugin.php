<?php
declare(strict_types=1);

namespace OJ\EssayInterview\Core;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssetBundleDefinitionV1, AddonCapabilityDefinitionV1, AddonCapabilityKeyV1,
    AddonConsoleMenuDefinitionV1, AddonConsolePageDefinitionV1, AddonIntegrationManifestBuilderV1, AddonManifestBuilderV1,
    AddonPrivacyDataDefinitionV1, AddonPublicMenuDefinitionV1, AddonPublicPageDefinitionV1, AddonRegistrationGatewayV1,
    AddonRuntimeContextV1};
use OJ\EssayInterview\{InterviewAI, Page, Rest, Store, StudentNotes};

final class Plugin
{
    public const TEACH = 'oj_essay_interview_teach';
    public const LEARN = 'oj_essay_interview_learn';
    private const TIMED_END_HOOK = 'oj_essay_interview_timed_end';
    private static ?AddonRuntimeContextV1 $runtime = null;
    private static bool $databaseReady = false;

    public static function boot(): void
    {
        add_filter('oj_assessment_share_providers_v2', [\OJ\EssayInterview\AssessmentShare::class, 'providers']);
        add_action('plugins_loaded', [self::class, 'upgradeDatabase']);
        add_action('oj_platform_register_addons', [self::class, 'register']);
        add_action('rest_api_init', [Rest::class, 'register']);
        add_action(StudentNotes::HOOK, [StudentNotes::class, 'worker'], 10, 6);
        add_action(StudentNotes::BACKFILL, [StudentNotes::class, 'scheduleExisting'], 10, 2);
        add_action(self::TIMED_END_HOOK, [self::class, 'finishTimedAttempt'], 10, 3);
        add_filter('oj_platform_unprivileged_addon_capabilities', static function (array $keys): array {
            if (class_exists(AddonCapabilityKeyV1::class)) {
                $keys[] = AddonCapabilityKeyV1::wordpress(self::LEARN);
            }
            return $keys;
        });
    }

    public static function upgradeDatabase(): void
    {
        $result = Store::maybeUpgrade();
        self::$databaseReady = $result === true;
        if (is_wp_error($result)) {
            add_action('admin_notices', static function () use ($result): void {
                if (class_exists(AddonCapabilityKeyV1::class) && current_user_can(AddonCapabilityKeyV1::wordpress(self::TEACH))) {
                    echo '<div class="notice notice-error"><p>OJ 논술 문답 평가 · ' . esc_html($result->get_error_message()) . '</p></div>';
                }
            });
        }
    }

    public static function databaseReady(): bool
    {
        return self::$databaseReady;
    }

    public static function scheduleTimedEnd(int $sessionId, int $runAt, int $retry = 0): void
    {
        // Include the scheduled time so bringing a class deadline forward creates a distinct event.
        wp_schedule_single_event($runAt, self::TIMED_END_HOOK, [$sessionId, $runAt, $retry]);
    }

    /** Finish a timed attempt even when the student closes the browser. Store owns all deadline and lease checks. */
    public static function finishTimedAttempt(int $sessionId, int $runAt, int $retry = 0): void
    {
        global $wpdb;
        if ($runAt > time()) {
            return;
        }
        if (!self::databaseReady()) {
            self::retryTimedEnd($sessionId, $retry);
            return;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT assignment_id, student_id FROM {$wpdb->prefix}oj_essay_sessions WHERE id = %d AND status IN ('active','pending','processing')", $sessionId
        ), ARRAY_A);
        if (!$row) {
            if ($wpdb->last_error) {
                self::retryTimedEnd($sessionId, $retry);
            }
            return;
        }
        $student = (int) $row['student_id'];
        if (!class_exists(AddonCapabilityKeyV1::class) || !user_can($student, AddonCapabilityKeyV1::wordpress(self::LEARN))) {
            return;
        }
        // Charge the same AI task/account policy as the student's ordinary end-of-interview request.
        $previousUser = get_current_user_id();
        wp_set_current_user($student);
        try {
            $result = Store::finalize((int) $row['assignment_id'], $student, $sessionId);
        } catch (\Throwable) {
            self::retryTimedEnd($sessionId, $retry);
            return;
        } finally {
            wp_set_current_user($previousUser);
        }
        if ($result === 'busy' || is_wp_error($result)) {
            self::retryTimedEnd($sessionId, $retry);
        }
    }

    private static function retryTimedEnd(int $sessionId, int $retry): void
    {
        if ($retry < 5) {
            self::scheduleTimedEnd($sessionId, time() + 60 * (2 ** $retry), $retry + 1);
        }
    }

    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) {
            wp_die('논술 문답 평가는 사용할 사이트에서 개별 활성화해 주세요.');
        }
        if (!defined('OJ_PLATFORM_VERSION') || version_compare(OJ_PLATFORM_VERSION, '2.18.0', '<')
            || version_compare(OJ_PLATFORM_VERSION, '3.0.0', '>=')
            || !defined('OJ_PLATFORM_ADDON_API_VERSION') || version_compare(OJ_PLATFORM_ADDON_API_VERSION, '1.17.0', '<')) {
            wp_die('OJ Platform 2.18.0 이상 3.0 미만과 Addon API 1.17 이상을 먼저 활성화해 주세요.');
        }
        $result = Store::install();
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }
    }

    public static function register(AddonRegistrationGatewayV1 $gateway): void
    {
        $gateway->register('oj-essay-interview', static function (AddonManifestBuilderV1 $addon): void {
            if (method_exists($addon, 'registerParticipationSource')) {
                $addon->registerParticipationSource([\OJ\EssayInterview\Participation::class, 'source']);
            }
        if(method_exists($addon,'registerAssessmentWorkflowSource')){$addon->registerAssessmentWorkflowSource([\OJ\EssayInterview\WorkflowSource::class,'load']);}
            if (method_exists($addon, 'registerLearningWorkspace')) {
                $addon->registerLearningWorkspace('논술 문답 평가', [\OJ\EssayInterview\LearningWorkspace::class, 'query']);
            }
            $addon->manifest('oj_essay_interview', OJ_ESSAY_INTERVIEW_VERSION, OJ_ESSAY_INTERVIEW_FILE,
                '>=2.18.0 <3.0.0', '^1.17', '논술 문답 평가', 'oj-essay-interview/addon-api-v1');
            $addon->capability(new AddonCapabilityDefinitionV1(self::TEACH, '논술 평가 출제·감독', 'educator'));
            $addon->capability(new AddonCapabilityDefinitionV1(self::LEARN, '논술 평가 응시', 'learner'));
            $addon->aiTask(InterviewAI::task());
            if ($addon instanceof AddonIntegrationManifestBuilderV1) {
                $addon->privacyData(new AddonPrivacyDataDefinitionV1('addon.oj_essay_interview.records', '논술 평가 기록',
                    ['교사 및 응시자 식별자', '배포 대상 학급·그룹 이름과 응시 기간', '학습자료·학습 내용·목표·채점 단계와 공개 도움말', '질문별 출제 기준과 참고한 자료 구절', '질문·답변·도움 요청과 응답 원문 및 시각', 'AI 제안 점수·피드백 초안, 교사 확정 점수·피드백과 공개 시각', '응시 회차', '확인 목표별 진행과 학습 내용별 판정 기록', '마무리 성찰 답변', '교사가 보관함에 저장한 학습 내용과 루브릭', '시험 화면 이탈·복귀와 붙여넣기 시각·글자 수'],
                    '배포 보고서와 학생별 특기사항·관찰 메모·승인 및 보고서 포함 상태는 교사 전용입니다. 평가 기록은 사이트 데이터베이스에 보관하며 플러그인을 삭제해도 보존합니다.',
                    '학교가 지정한 AI 공급자에게 문답 생성·도움 분류·채점에 필요한 자료를 보냅니다. 학생 이름은 보내지 않습니다. 담당 교사는 학생별 문답, 도움 요청과 응답, 채점, 이탈·붙여넣기 기록을 확인할 수 있습니다. 학생은 교사가 공개한 점수와 피드백만 봅니다.'));
            }
            $bundle = 'addon.oj_essay_interview.ui';
            $addon->assetBundle(new AddonAssetBundleDefinitionV1($bundle, 'oj-essay-interview-ui',
                ['assets/app.css'], ['assets/workflow.js','assets/teacher.js', 'assets/app.js'], [], OJ_ESSAY_INTERVIEW_VERSION));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_essay_interview.teacher', '/oj-console/addons/oj-essay-interview',
                new Page(true), self::TEACH, [$bundle]));
            $addon->consoleMenu(new AddonConsoleMenuDefinitionV1('addon.oj_essay_interview.teacher_menu', '논술 문답 평가',
                'classes', 'addon.oj_essay_interview.teacher', self::TEACH, 75));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_essay_interview.student', '/oj-addons/oj-essay-interview/learn',
                new Page(false), self::LEARN, [$bundle]));
            $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_essay_interview.student_menu', '논술 문답 평가',
                'classes', 'addon.oj_essay_interview.student', self::LEARN, 75, 'learner'));
            $addon->onReady(static function (AddonRuntimeContextV1 $runtime): void {
                self::$runtime = $runtime->snapshot()->status() === 'accepted' ? $runtime : null;
            });
        });
    }

    public static function runtime(): ?AddonRuntimeContextV1
    {
        return self::$runtime;
    }

    /** Addon API 1.14 school gateway (D-013), or null on older platforms: callers keep the previous rules. */
    public static function schools(): ?\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1
    {
        $runtime = self::$runtime;
        if (!interface_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1::class)
            || !$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1) {
            return null;
        }
        try {
            return $runtime->schools();
        } catch (\Throwable) {
            return null;
        }
    }
}
