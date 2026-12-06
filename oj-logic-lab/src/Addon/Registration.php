<?php
declare(strict_types=1);
namespace OjLogicLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
final class Registration
{
    public const LEARN = 'oj_logic_lab_learn';
    public static function register(): void
    {
        PracticeTemplates::register();
        add_action('oj_platform_register_addons', [self::class, 'build']);
        add_filter('oj_platform_unprivileged_addon_capabilities', static function (array $keys): array {
            if (class_exists(AddonCapabilityKeyV1::class)) { $keys[] = AddonCapabilityKeyV1::wordpress(self::LEARN); }
            return array_values(array_unique($keys));
        });
    }
    public static function build(AddonRegistrationGatewayV1 $gateway): void
    {
        $gateway->register('oj-logic-lab', static function (AddonManifestBuilderV1 $addon): void {
            if($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationManifestBuilderV1)$addon->registerParticipationResources([ParticipationResources::class,'resolve']);
            $addon->onReady(static function(\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 $runtime):void{ParticipationResources::$runtime=$runtime;});
            $addon->manifest('oj_logic_lab', OJ_LOGIC_LAB_VERSION, OJ_LOGIC_LAB_FILE, '>=2.18.0 <3.0.0', '^1.17', '논리회로·컴퓨터구조 타이밍 실습', 'oj-logic-lab/README.md');
            $addon->capability(new AddonCapabilityDefinitionV1(self::LEARN, '논리회로 실습 참여', 'learner'));
            if (class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::class) && $addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1) {
                $addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1('addon.oj_logic_lab.chat', ['addon.oj_logic_lab.learn'],
                    \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::workspace('논리회로 실습', '브라우저에서 논리회로와 시간에 따른 신호를 실험합니다. 회로도나 파형 이미지를 직접 보는 것은 아니며 제공된 장치·배선·신호 값만 설명하세요.', [
                        'circuit'=>['label'=>'회로의 장치·배선','kind'=>'text'], 'signals'=>['label'=>'현재 입력·출력 신호와 시각','kind'=>'text'], 'warnings'=>['label'=>'실습 경고','kind'=>'text'],
                    ])));
            }
            $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_logic_lab.ui', 'oj-logic-lab-ui', ['resources/css/logic-lab.css'], ['resources/js/bootstrap.js'], [], OJ_LOGIC_LAB_VERSION));
            $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_logic_lab.learn', '/oj-addons/oj-logic-lab/learn', new PageHandler(), self::LEARN, ['addon.oj_logic_lab.ui']));
            if (method_exists($addon, 'registerLearningWorkspace') && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::class)) {
                $templates=PracticeTemplates::host();
                $addon->registerLearningWorkspace('논리회로 실습', $templates ? $templates->workspace(...) : \CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeWorkspaceV1::page('논리회로 실습', '/oj-addons/oj-logic-lab/learn'), false);
            }
            $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_logic_lab.menu', '논리회로 실습', 'practice', 'addon.oj_logic_lab.learn', self::LEARN, 77, 'learner'));
        });
    }
}
