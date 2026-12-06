<?php
declare(strict_types=1);
namespace OjOsLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPracticeTemplateV1,AddonCapabilityKeyV1};
use DomainException;

final class PracticeTemplates
{
    public static function host(): ?AddonPracticeTemplateV1
    {
        if (!class_exists(AddonPracticeTemplateV1::class)) return null;
        return new AddonPracticeTemplateV1('oj-os-lab','/oj-addons/oj-os-lab/learn',dirname(OJ_OS_LAB_FILE).'/resources',
            static fn(int $actor): bool => user_can($actor,AddonCapabilityKeyV1::wordpress(Registration::TEACH)),self::sources(...),self::snapshot(...),self::validate(...));
    }

    public static function register(): void
    {
        add_filter('oj_assessment_share_providers_v2',static fn(array $p):array=>self::host()?->providers($p) ?? $p);
        add_action('init',static function():void{
            if (class_exists(AddonPracticeTemplateV1::class) && !post_type_exists('oj_lab_design')) {
                register_post_type('oj_lab_design',['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'supports'=>[],'capability_type'=>'oj_lab_template','map_meta_cap'=>true]);
            }
        });
    }

    public static function sources(int $owner): array
    {
        global $wpdb;
        $items=['workbench'=>'운영체제 실습'];
        foreach((new \OjOsLab\Storage\Projects($wpdb))->list($owner) as $r){
            $items['project:'.$owner.':'.$r['id'].':'.$r['revision']]=(string)$r['title'];
        }
        return $items;
    }

    public static function snapshot(int $owner,string $ref):array
    {
        if($ref==='workbench')return ['title'=>'운영체제 실습','builtin'=>'workbench'];
        if(!preg_match('/^project:([1-9]\d*):([1-9]\d*):([1-9]\d*)$/D',$ref,$m)||(int)$m[1]!==$owner)throw new DomainException('실습 프로젝트를 확인하세요.');
        global $wpdb;
        $r=(new \OjOsLab\Storage\Projects($wpdb))->read($owner,(int)$m[2]);
        if((int)$r['revision']!==(int)$m[3])throw new DomainException('변경된 실습 프로젝트를 다시 선택하세요.');
        return ['project'=>$r['project_json']];
    }

    public static function validate(array $state):array
    {
        if(($state['builtin']??null)==='workbench')return ['title'=>'운영체제 실습','builtin'=>'workbench'];
        if(!is_string($state['project']??null))throw new DomainException('저장된 실습 프로젝트가 필요합니다.');
        $p=\OjOsLab\Storage\ProjectValidator::validate(json_decode($state['project'],true,64,JSON_THROW_ON_ERROR));
        unset($p['checkpoint'],$p['hardware']['state']);
        $p['cursor']=0;
        $p['inputs']=[];
        if(isset($p['comparison']))$p['comparison']['inputs']=[];
        foreach(['intro','introComparison','comparison'] as $part) {
            if(isset($p[$part])) { $p[$part]['cursor']=0; unset($p[$part]['checkpoint']); }
        }
        return ['title'=>$p['title'],'project'=>\OjOsLab\Storage\ProjectValidator::encode($p)];
    }
}

