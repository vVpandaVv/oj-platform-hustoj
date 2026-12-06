<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use OjPhysicalComputing\Support\Settings;
final class Page implements AddonPageHandlerV1
{
    public function __construct(private readonly bool $teacher,private readonly bool $curriculum=false){}
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $config=['mode'=>$this->teacher?'teacher':'student','restUrl'=>rest_url('oj-physical-computing/v1/'),'nonce'=>wp_create_nonce('wp_rest'),'userId'=>get_current_user_id(),'compactEditor'=>true,'shellNavigation'=>true,'runnerReady'=>Settings::configured(),'editorUrl'=>'https://makecode.microbit.org/','simulatorHostUrl'=>plugins_url('resources/simulator/host.html',OJ_PHYSICAL_COMPUTING_FILE).'?ver='.rawurlencode(OJ_PHYSICAL_COMPUTING_VERSION)];
        $config['curriculumUrl']=plugins_url('resources/curriculum/catalog.json',OJ_PHYSICAL_COMPUTING_FILE);
        $config['curriculumPractice']=$this->curriculum;
        $config['isAdmin']=\OjPhysicalComputing\Support\PlatformAccess::canConfigure();
        $routes=method_exists($request,'navigationUrls')?$request->navigationUrls():[];$config['createPageUrl']=$routes['addon.oj_physical_computing.teacher_new']??'';
        $config['problemPageUrl']=$routes[$this->teacher?'addon.oj_physical_computing.teacher':'addon.oj_physical_computing.learn']??'';
        $config['lessonPageUrl']=$routes[$this->teacher?'addon.oj_physical_computing.teacher_lessons':'addon.oj_physical_computing.lessons']??'';
        $config['samplePageUrl']=$routes[$this->teacher?'addon.oj_physical_computing.teacher_samples':'addon.oj_physical_computing.samples']??'';
        $title=$this->curriculum?'실습실':($this->teacher?'평가':'내 루브릭 평가');
        // D-011: page header first; inside one assessment the JS adds a back link and the stage bar (data-ojp-item-nav) after it.
        $layout=$this->teacher&&!$this->curriculum?'standard':'wide';
        $scope=$this->teacher&&!$this->curriculum?' data-ojp-teacher-workspace="compact"':'';
        return AddonPageResponseV1::page($this->curriculum?'실습실':($this->teacher?'교사용 루브릭 평가':'내 루브릭 평가'),'<div class="ojphysical ojpc-assessment ojp-workspace ojp-workspace--review" data-ui-rebuild="20261204" '.($this->curriculum?'data-ojpc-curriculum':'data-oj-physical-assessment').$scope.' data-config="'.htmlspecialchars(wp_json_encode($config),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"><header class="ojp-workspace__header ojp-page-header ojphysical-workbar"><div class="ojp-workspace__identity"><h1>'.$title.'</h1></div></header><p data-pc-status role="status" aria-live="polite"></p><main data-pc-content></main><noscript>실습과 제출에 JavaScript가 필요합니다.</noscript></div>',$layout,true);
    }
}
