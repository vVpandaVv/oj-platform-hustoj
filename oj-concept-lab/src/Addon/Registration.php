<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssetBundleDefinitionV1,AddonCapabilityDefinitionV1,AddonCapabilityKeyV1,AddonConsoleMenuDefinitionV1,AddonConsolePageDefinitionV1,AddonManifestBuilderV1,AddonPublicMenuDefinitionV1,AddonPublicPageDefinitionV1,AddonRegistrationGatewayV1};
use OjConceptLab\Activities\Catalog;
final class Registration {
    public const LEARN='oj_concept_lab_learn', MANAGE='oj_concept_lab_manage';
    public static function register(): void {
        PracticeTemplates::register();
        add_action('oj_platform_register_addons', [self::class,'build']);
        add_filter('oj_platform_unprivileged_addon_capabilities', static function(array $keys): array {
            if(class_exists(AddonCapabilityKeyV1::class)) $keys[]=AddonCapabilityKeyV1::wordpress(self::LEARN);
            return array_values(array_unique($keys));
        });
    }
    public static function build(AddonRegistrationGatewayV1 $gateway): void { $gateway->register('oj-concept-lab',[self::class,'manifest']); }
    public static function manifest(AddonManifestBuilderV1 $addon): void {
        if(method_exists($addon,'registerParticipationResources'))$addon->registerParticipationResources([ParticipationResources::class,'query']);
        if (method_exists($addon, 'registerLearningWorkspace')) {
            $addon->registerLearningWorkspace('정보 개념 체험', [WorkspaceProvider::class, 'query'], false);
        }
        $addon->manifest('oj_concept_lab',OJ_CONCEPT_LAB_VERSION,OJ_CONCEPT_LAB_FILE,'>=2.18.0 <3.0.0','^1.17','정보 개념 체험','oj-concept-lab/README.md');
        $addon->capability(new AddonCapabilityDefinitionV1(self::LEARN,'정보 개념 체험 참여','learner'));
        $addon->capability(new AddonCapabilityDefinitionV1(self::MANAGE,'정보 개념 체험 공개 관리','operator'));
        $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.oj_concept_lab.ui','oj-concept-lab-ui',['resources/css/lab.css'],['resources/vendor/chartjs/chart.umd.min.js','resources/js/concepts.js','resources/js/lab.js'],[],OJ_CONCEPT_LAB_VERSION));
        $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_concept_lab.index',Catalog::PATH,new PageHandler(),self::LEARN,['addon.oj_concept_lab.ui']));
        $addon->publicMenu(new AddonPublicMenuDefinitionV1('addon.oj_concept_lab.menu','개념 체험','learning_support','addon.oj_concept_lab.index',self::LEARN,42,'learner'));
        foreach(Catalog::ITEMS as $id=>$item) $addon->publicPage(new AddonPublicPageDefinitionV1('addon.oj_concept_lab.activity.'.str_replace('-','_',$id),Catalog::PATH.'/'.$id,new PageHandler($id),self::LEARN,['addon.oj_concept_lab.ui']));
        if(class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1::class) && $addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1){
            $provider=new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1(static function(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1 $query):?\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextV1{
                $item=Catalog::all()[$query->resourceId()]??null;
                if($query->resourceType()!=='activity'||$item===null||$query->pageKey()!=='addon.oj_concept_lab.activity.'.str_replace('-','_',$query->resourceId()))return null;
                return new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextV1('activity',$query->resourceId(),$item['title'],'1',[
                    ['label'=>'공개 체험 주제','kind'=>'text','content'=>$item['description'].' 현재 실험 값·결과와 그래프 이미지는 포함되지 않았습니다. 사용자가 포함한 값만 참고하세요.']
                ]);
            },['state'=>['label'=>'본인 체험의 선택 조건·현재 상태','kind'=>'text'],'data'=>['label'=>'현재 선택한 공개 예제 데이터','kind'=>'text']]);
            foreach(array_chunk(array_keys(Catalog::ITEMS),8) as $index=>$ids){
                $addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1('addon.oj_concept_lab.chat_'.$index,
                    array_map(static fn(string $id):string=>'addon.oj_concept_lab.activity.'.str_replace('-','_',$id),$ids),$provider));
            }
        }
        $addon->consolePage(new AddonConsolePageDefinitionV1('addon.oj_concept_lab.manage','/oj-console/addons/oj-concept-lab/manage',new PageHandler('',true),self::MANAGE,['addon.oj_concept_lab.ui']));
        $addon->consoleMenu(new AddonConsoleMenuDefinitionV1('addon.oj_concept_lab.manage_menu','개념 체험','learning_support','addon.oj_concept_lab.manage',self::MANAGE,92));
        // D-013: school defaults and teacher versions for activity visibility (Addon API 1.14; ignored before).
        $addon->onReady(static function(\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 $runtime): void { Schools::connect($runtime); ParticipationResources::connect($runtime); });
    }
    public static function can_manage(): bool {
        return class_exists(AddonCapabilityKeyV1::class)&&current_user_can(AddonCapabilityKeyV1::wordpress(self::MANAGE));
    }
    /** Optional cross-plugin link. Public routes require LEARN even for a manager. */
    public static function public_url(string $id=''): ?string {
        if (!Schools::ready() || !is_user_logged_in() || !current_user_can(AddonCapabilityKeyV1::wordpress(self::LEARN))) return null;
        if ($id!=='' && !isset(Catalog::ITEMS[$id])) return null;
        if (!self::can_manage()) {
            try { $closed=Catalog::closed_ids(null,true); }
            catch (\Throwable) { return null; }
            if ($id==='' ? !array_diff(array_keys(Catalog::ITEMS),$closed) : in_array($id,$closed,true)) return null;
        }
        return home_url(Catalog::PATH.($id===''?'':'/'.$id));
    }
    public static function can_learn(): bool {
        return is_user_logged_in()&&((class_exists(AddonCapabilityKeyV1::class)&&current_user_can(AddonCapabilityKeyV1::wordpress(self::LEARN)))||self::can_manage());
    }
}
