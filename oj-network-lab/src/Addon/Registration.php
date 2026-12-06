<?php
declare(strict_types=1);
namespace OjNetworkLab\Addon;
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
use OjNetworkLab\Core\Plugin;
final class Registration
{
    public const LEARN = 'oj_network_lab_learn';
    public const TEACH = 'oj_network_lab_teach';
    public const SETTINGS = 'oj_network_lab_settings';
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
        $gateway->register('oj-network-lab', static function (AddonManifestBuilderV1 $addon): void {
            if($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationManifestBuilderV1)$addon->registerParticipationResources([ParticipationResources::class,'resolve']);
            $addon->manifest('oj_network_lab', OJ_NETWORK_LAB_VERSION, OJ_NETWORK_LAB_FILE, '>=2.18.0 <3.0.0', '^1.17', '네트워크 구성과 장애 해결 실습', 'oj-network-lab/README.md');
            $addon->capability(new AddonCapabilityDefinitionV1(self::LEARN, '네트워크 실습 참여', 'learner'));
            $addon->capability(new AddonCapabilityDefinitionV1(self::TEACH, '네트워크 실습 교사', 'educator'));
            $addon->capability(new AddonCapabilityDefinitionV1(self::SETTINGS, '네트워크 실습 설정', 'operator'));
            if (class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::class) && $addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1) {
                $addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1('addon.oj_network_lab.chat', ['addon.oj_network_lab.learn','addon.oj_network_lab.teacher'],
                    \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::workspace('네트워크 실습', '브라우저 안의 가상 네트워크 실습입니다. 공개된 장치·링크·선택 장치의 비밀값을 제외한 설정과 명령 출력으로 설명하세요. 실제 외부 네트워크에 접속한 결과가 아닙니다.', [
                        'topology'=>['label'=>'가상 장치와 연결 요약','kind'=>'text'], 'configuration'=>['label'=>'선택 장치의 공개 설정','kind'=>'text'], 'terminal'=>['label'=>'선택한 가상 터미널의 최근 출력','kind'=>'text'],
                    ])));
            }
            $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_network_lab.ui', 'oj-network-lab-ui', ['resources/css/network-lab.css'], ['resources/js/app.js'], [], OJ_NETWORK_LAB_VERSION));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_network_lab.learn', '/oj-addons/oj-network-lab/learn', new PageHandler(), self::LEARN, ['addon.oj_network_lab.ui']));
            if (method_exists($addon, 'registerLearningWorkspace') && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::class)) {
                $templates=PracticeTemplates::host();
                $addon->registerLearningWorkspace('네트워크 실습', $templates ? $templates->workspace(...) : \CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::page('네트워크 실습', '/oj-addons/oj-network-lab/learn'), false);
            }
            $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_network_lab.learn_menu', '네트워크 실습', 'practice', 'addon.oj_network_lab.learn', self::LEARN, 76, 'learner'));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_network_lab.teacher', '/oj-console/addons/oj-network-lab', new PageHandler(true), self::TEACH, ['addon.oj_network_lab.ui']));
            $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_network_lab.settings', '/oj-console/addons/oj-network-lab/settings', new SettingsPageHandler(), self::SETTINGS));
            $addon->consoleMenu(new AddonConsoleMenuDefinitionV1('addon.oj_network_lab.teacher_menu', '네트워크 실습', 'practice', 'addon.oj_network_lab.teacher', self::TEACH, 76));
            if ($addon instanceof AddonConsoleLocalNavBuilderV1) {
                $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.oj_network_lab.nav-lab', '실습실', 'addon.oj_network_lab.teacher_menu', 'addon.oj_network_lab.teacher', 10));
                $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.oj_network_lab.nav-settings', '설정', 'addon.oj_network_lab.teacher_menu', 'addon.oj_network_lab.settings', 20));
            }
            if ($addon instanceof AddonIntegrationManifestBuilderV1) {
                $addon->privacyData(new AddonPrivacyDataDefinitionV1('addon.oj_network_lab.projects', '네트워크 실습 프로젝트', ['사용자 식별자', '프로젝트 제목·네트워크 설정·가상 VPN/관리 인증 값·백업 파일·실습 문제·장애 계획', '갱신 시각·충돌 방지 버전'], '보관 기간은 네트워크 실습 › 설정에서 정합니다. 기본은 무기한이며 계정별 최대 20개입니다.', '통신은 브라우저에서 계산합니다. 챗봇 상태 포함을 선택한 질문에 구성·선택 장치 설정·최근 터미널 출력을 보냅니다. 인증 값·전체 백업은 제외합니다. 이력은 서버 프로젝트에 저장하지 않습니다. 개인정보 도구로 서버 프로젝트 내보내기·삭제를 지원하며 일반 삭제는 기록을 보존합니다. 브라우저 초안은 별도로 지웁니다.'));
            }
            $addon->onReady(static function (AddonRuntimeContextV1 $runtime): void { Plugin::$runtime = $runtime; ParticipationResources::$runtime=$runtime; });
        });
    }
}
