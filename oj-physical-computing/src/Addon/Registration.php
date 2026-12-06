<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonIntegrationManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPrivacyDataDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use OjPhysicalComputing\Core\Plugin;

final class Registration
{
    public static function register(): void
    {
        add_action('oj_platform_register_addons', [self::class, 'build']);
        add_action('rest_api_init', [RestController::class, 'registerRoutes']);
    }
    public static function build(AddonRegistrationGatewayV1 $gateway): void
    {
        $gateway->register('oj-physical-computing', static function (AddonManifestBuilderV1 $addon): void {
            if (method_exists($addon, 'registerLearningWorkspace')) {
                $addon->registerLearningWorkspace('피지컬 컴퓨팅 평가', [LearningWorkspace::class, 'query']);
            }
            if ($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowManifestBuilderV1) {
                $addon->registerAssessmentWorkflowSource([\OjPhysicalComputing\Assessment\WorkflowSource::class, 'load']);
            }
            if($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationManifestBuilderV1){$addon->registerParticipationSource([\OjPhysicalComputing\Assessment\Participation::class,'authorize']);$addon->registerParticipationResources([\OjPhysicalComputing\Assessment\Participation::class,'resources']);}
            $addon->manifest('oj_physical_computing', OJ_PHYSICAL_COMPUTING_VERSION, OJ_PHYSICAL_COMPUTING_FILE, '>=2.18.0 <3.0.0', '^1.17', '피지컬 컴퓨팅 문제·실습·객관 채점', 'oj-physical-computing/README.md');
            $addon->aiTask(\OjPhysicalComputing\Assessment\DesignReview::definition());
            $addon->capability(new AddonCapabilityDefinitionV1('oj_physical_computing_teach', '피지컬 컴퓨팅 문제·수업 관리', 'educator'));
            $addon->capability(new AddonCapabilityDefinitionV1('oj_physical_computing_learn', '피지컬 컴퓨팅 참여', 'learner'));
            $addon->capability(new AddonCapabilityDefinitionV1('oj_physical_computing_configure', '피지컬 컴퓨팅 관리', 'operator'));
            $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_physical_computing.setup', 'oj-physical-computing-setup', ['resources/css/physical-computing.css','resources/css/physical.css'], ['resources/js/physical-settings.js'], [], OJ_PHYSICAL_COMPUTING_VERSION));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.settings','/oj-console/addons/oj-physical-computing/settings',new SetupPage(),'oj_physical_computing_configure',['addon.oj_physical_computing.setup']));
            $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_physical_computing.ui', 'oj-physical-computing-ui',
                ['resources/css/physical-computing.css', 'resources/css/physical.css'], ['resources/vendor/microbit-usb.js', 'resources/js/physical-tools.bundle.js', 'resources/js/live-session.js', 'resources/js/i2c-registers.js', 'resources/js/signal-lab.js', 'resources/js/physical-computing.js', 'resources/js/physical-assessment.bundle.js'], [], OJ_PHYSICAL_COMPUTING_VERSION));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.teacher', '/oj-console/addons/oj-physical-computing', new PageHandler('teacher', 'problems'),
                'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.teacher_new', '/oj-console/addons/oj-physical-computing/problems/new', new PageHandler('teacher', 'problems', 'new'),
                'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.teacher_lessons', '/oj-console/addons/oj-physical-computing/lessons', new PageHandler('teacher', 'lessons'),
                'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.learn', '/oj-addons/oj-physical-computing', new PageHandler('student', 'problems'),
                'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.lessons', '/oj-addons/oj-physical-computing/lessons', new PageHandler('student', 'lessons'),
                'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.assessments', '/oj-console/addons/oj-physical-computing/assessments', new \OjPhysicalComputing\Assessment\Page(true), 'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.my_assessments', '/oj-addons/oj-physical-computing/assessments', new \OjPhysicalComputing\Assessment\Page(false), 'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.curriculum_teacher', '/oj-console/addons/oj-physical-computing/lab', new \OjPhysicalComputing\Assessment\Page(true,true), 'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.curriculum', '/oj-addons/oj-physical-computing/lab', new \OjPhysicalComputing\Assessment\Page(false,true), 'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.teacher_problems_alias', '/oj-console/addons/oj-physical-computing/problems', new PageHandler('teacher', 'problems'), 'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.practice_alias', '/oj-addons/oj-physical-computing/practice', new PageHandler('student', 'problems'), 'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_physical_computing.teacher_samples', '/oj-console/addons/oj-physical-computing/samples', new PageHandler('teacher', 'problems', 'samples'), 'oj_physical_computing_teach', ['addon.oj_physical_computing.ui']));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_physical_computing.samples', '/oj-addons/oj-physical-computing/samples', new PageHandler('student', 'problems', 'samples'), 'oj_physical_computing_learn', ['addon.oj_physical_computing.ui']));
            // D-011: one sidebar entry under 실습; the other console screens are local nav segments (settings last).
            $addon->consoleMenu(new AddonConsoleMenuDefinitionV1('addon.oj_physical_computing.menu','피지컬 컴퓨팅','practice','addon.oj_physical_computing.teacher','oj_physical_computing_teach',70));
            if ($addon instanceof AddonConsoleLocalNavBuilderV1) {
                foreach ([
                    ['nav-problems','문제','teacher',10], ['nav-lessons','수업','teacher_lessons',20],
                    ['nav-lab','실습실','curriculum_teacher',30], ['nav-samples','샘플 문제','teacher_samples',40],
                    ['nav-assessments','평가','assessments',50], ['nav-settings','설정','settings',90],
                ] as [$key,$label,$route,$order]) {
                    $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.oj_physical_computing.'.$key,$label,'addon.oj_physical_computing.menu','addon.oj_physical_computing.'.$route,$order));
                }
            }
            // D-015: learner entries sit in the standard 실습 group (as PRIMM and ML 실습 do); labels name the addon there.
            foreach ([
                ['hub_public','피지컬 컴퓨팅','learn',66], ['lessons_public','피지컬 수업','lessons',67],
                ['curriculum_public','피지컬 실습실','curriculum',68], ['samples_public','피지컬 샘플 문제','samples',69],
            ] as [$key,$label,$route,$order]) {
                $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_physical_computing.'.$key,$label,'practice','addon.oj_physical_computing.'.$route,'oj_physical_computing_learn',$order,'learner'));
            }
            if ($addon instanceof AddonIntegrationManifestBuilderV1) {
                $addon->privacyData(new AddonPrivacyDataDefinitionV1('addon.oj_physical_computing.records', '피지컬 컴퓨팅 학습 기록',
                    ['사용자·과제 식별자와 과제 버전', 'micro:bit·Arduino 코드와 설명', '핀 입력·출력과 채점 결과'],
                    '학생 기록은 기본 365일 보관하며 설정에서 변경합니다. 과제는 교사가 회수할 때까지 유지합니다.',
                    '코드는 자체 실행 서비스·MakeCode에서 처리합니다. 챗봇에는 전체 공개 문제·시작 코드·기대 동작을 보냅니다. 상태 포함을 선택한 질문에는 본인 편집 코드·입출력도 추가합니다. 비공개 조건·타인 코드는 제외합니다. 개인정보 도구로 기록 내보내기·삭제를 지원하며 일반 삭제는 기록을 보존합니다.'));
            }
            $addon->onReady(static fn (AddonRuntimeContextV1 $runtime) => Plugin::connect($runtime));
            if ($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1) {
                $chat = new ChatContextProvider();
                $provider = class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::class)
                    ? new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1($chat->context(...), [
                        'code'=>['label'=>'본인의 현재 편집 코드','kind'=>'code'],
                        'inputs'=>['label'=>'현재 시뮬레이터 입력 값','kind'=>'text'],
                        'outputs'=>['label'=>'현재 화면에 표시된 핀 출력 (브라우저 관찰)','kind'=>'text'],
                    ]) : $chat;
                $addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1(
                    'addon.oj_physical_computing.chat', ['addon.oj_physical_computing.learn','addon.oj_physical_computing.teacher'], $provider));
            }
        });
    }
}
