<?php
declare(strict_types=1);
namespace OjOsLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonIntegrationManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPrivacyDataDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use OjOsLab\Core\Plugin;
final class Registration
{
    public const LEARN = 'oj_os_lab_learn';
    public const TEACH = 'oj_os_lab_teach';
    public const SETTINGS = 'oj_os_lab_settings';
    // A PHP-only update must not invalidate the engine fingerprint in existing classroom designs.
    public const ASSET_VERSION = '1.1.0-rc.2';
    public static function register(): void
    {
        PracticeTemplates::register();
        add_action('oj_platform_register_addons', [self::class, 'build']);
        add_action('rest_api_init', [RestController::class, 'registerRoutes']);
        add_filter('oj_platform_unprivileged_addon_capabilities', [self::class, 'unprivileged']);
    }
    public static function unprivileged(array $keys): array
    {
        if (class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)) { $keys[] = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(self::LEARN); }
        return array_values(array_unique($keys));
    }
    public static function build(AddonRegistrationGatewayV1 $gateway): void
    {
        $gateway->register('oj-os-lab', static function (AddonManifestBuilderV1 $addon): void {
            if($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationManifestBuilderV1)$addon->registerParticipationResources([ParticipationResources::class,'resolve']);
            $addon->manifest('oj_os_lab', OJ_OS_LAB_VERSION, OJ_OS_LAB_FILE, '>=2.18.0 <3.0.0', '^1.17', '운영체제 틱 재생과 알고리즘 비교', 'oj-os-lab/README.md');
            $addon->capability(new AddonCapabilityDefinitionV1(self::LEARN, '운영체제 실습 참여', 'learner'));
            $addon->capability(new AddonCapabilityDefinitionV1(self::TEACH, '운영체제 실습 교사', 'educator'));
            $addon->capability(new AddonCapabilityDefinitionV1(self::SETTINGS, '운영체제 실습 설정', 'operator'));
            if (class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::class) && $addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1) {
                $addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1('addon.oj_os_lab.chat', ['addon.oj_os_lab.learn','addon.oj_os_lab.teacher'],
                    \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::workspace('운영체제·장치 구조 실습', '가상 CPU와 운영체제 알고리즘 실습입니다. 제공된 선택 모드·알고리즘·입력·현재 단계와 지표를 설명하고 가상 파일 원문이나 전체 메모리를 보았다고 추측하지 마세요.', [
                        'lesson'=>['label'=>'현재 학습 모드·과제','kind'=>'text'], 'configuration'=>['label'=>'선택한 정책과 입력 조건','kind'=>'text'], 'execution'=>['label'=>'현재 단계·프로세스·지표 요약','kind'=>'text'], 'code'=>['label'=>'실습 프로그램','kind'=>'code'],
                    ])));
            }
            $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_os_lab.ui', 'oj-os-lab-ui', ['resources/css/os-lab.css', 'resources/css/visuals.css', 'resources/css/hardware.css', 'resources/css/intro.css'], ['resources/js/bootstrap.js'], [], self::ASSET_VERSION));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_os_lab.learn', '/oj-addons/oj-os-lab/learn', new PageHandler(), self::LEARN, ['addon.oj_os_lab.ui']));
            if (method_exists($addon, 'registerLearningWorkspace') && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::class)) {
                $templates=PracticeTemplates::host();
                $addon->registerLearningWorkspace('운영체제 실습', $templates ? $templates->workspace(...) : \CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::page('운영체제 실습', '/oj-addons/oj-os-lab/learn'), false);
            }
            $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_os_lab.learn_menu', '운영체제 실습', 'practice', 'addon.oj_os_lab.learn', self::LEARN, 78, 'learner'));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_os_lab.teacher', '/oj-console/addons/oj-os-lab', new PageHandler(true), self::TEACH, ['addon.oj_os_lab.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_os_lab.settings', '/oj-console/addons/oj-os-lab/settings', new SettingsPageHandler(), self::SETTINGS));
            $addon->consoleMenu(new AddonConsoleMenuDefinitionV1('addon.oj_os_lab.teacher_menu', '운영체제 실습', 'practice', 'addon.oj_os_lab.teacher', self::TEACH, 78));
            if ($addon instanceof AddonConsoleLocalNavBuilderV1) {
                $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.oj_os_lab.nav-lab', '실습실', 'addon.oj_os_lab.teacher_menu', 'addon.oj_os_lab.teacher', 10));
                $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.oj_os_lab.nav-settings', '설정', 'addon.oj_os_lab.teacher_menu', 'addon.oj_os_lab.settings', 20));
            }
            if ($addon instanceof AddonIntegrationManifestBuilderV1) {
                $addon->privacyData(new AddonPrivacyDataDefinitionV1('addon.oj_os_lab.projects', '운영체제 실습 프로젝트', ['사용자 식별자', '프로젝트 제목·운영체제 설정·프로그램·가상 파일·체크포인트·실습 조건', '갱신 시각·충돌 방지 버전'], '보관 기간은 운영체제 실습 › 설정에서 정합니다. 기본은 무기한·계정별 20개이며 관리자가 한도를 조정할 수 있습니다.', '운영체제는 브라우저에서 계산합니다. 챗봇 상태 포함을 선택한 질문에 현재 모드·설정·실행 요약·선택 프로그램을 보냅니다. 전체 메모리·가상 파일·체크포인트는 제외합니다. 개인정보 도구로 서버 프로젝트 내보내기·삭제를 지원하며 일반 삭제는 기록을 보존합니다. 브라우저 초안은 별도로 지웁니다.'));
            }
            $addon->onReady(static function (AddonRuntimeContextV1 $runtime): void { Plugin::$runtime = $runtime; ParticipationResources::$runtime=$runtime; });
        });
    }
}
