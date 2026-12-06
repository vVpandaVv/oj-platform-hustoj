<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPracticeTemplateV1,AddonCapabilityKeyV1};
use DomainException;

final class PracticeTemplates
{
    public static function host(): ?AddonPracticeTemplateV1
    {
        if (!class_exists(AddonPracticeTemplateV1::class)) return null;
        return new AddonPracticeTemplateV1('oj-concept-lab','/oj-addons/oj-concept-lab/activities',dirname(OJ_CONCEPT_LAB_FILE).'/resources',
            static fn(int $actor): bool => Registration::can_manage(),self::sources(...),self::snapshot(...),self::validate(...));
    }

    public static function register(): void
    {
        add_action('wp_ajax_oj_concept_save_design',static function():void {
            check_ajax_referer('oj_concept_save_design','nonce');
            try {
                $actor=(int)get_current_user_id();$host=self::host();$id=wp_unslash($_POST['concept']??'');
                if(!$host || !$host->allowed($actor) || !is_string($id))throw new DomainException('교사 권한이 필요합니다.');
                $start=self::snapshot($actor,'concept:'.$id);
                $raw=wp_unslash($_POST['initial']??'');
                if(!is_string($raw)||strlen($raw)>65536)throw new DomainException('체험 시작 조건을 확인하세요.');
                $start['initial']=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                wp_send_json_success($host->saveStart($actor,$start));
            }catch(\Throwable){wp_send_json_error(['message'=>'교사 권한과 체험 시작 조건을 확인하세요.'],422);}
        });
        add_filter('oj_assessment_share_providers_v2',static fn(array $p):array=>self::host()?->providers($p) ?? $p);
        add_action('init',static function():void{
            if (class_exists(AddonPracticeTemplateV1::class) && !post_type_exists('oj_lab_design')) {
                register_post_type('oj_lab_design',['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'supports'=>[],'capability_type'=>'oj_lab_template','map_meta_cap'=>true]);
            }
        });
    }

    public static function sources(int $owner):array
    {
        $result=[];
        foreach(\OjConceptLab\Activities\Catalog::all(false,\OjConceptLab\Activities\Catalog::closed_ids($owner,true)) as $item){
            $result['concept:'.$item['id']]=$item['title'];
        }
        return $result;
    }
    public static function snapshot(int $owner,string $ref):array
    {
        $id=substr($ref,8);
        if(!isset(self::sources($owner)[$ref]))throw new DomainException('현재 열 수 있는 체험을 선택하세요.');
        return ['concept'=>$id,'examples'=>\OjConceptLab\Activities\Catalog::data($id)];
    }
    public static function validate(array $state):array
    {
        $id=$state['concept']??null;
        if(!is_string($id)||!isset(\OjConceptLab\Activities\Catalog::ITEMS[$id])||!is_array($state['examples']??null)
            ||$state['examples']!==\OjConceptLab\Activities\Catalog::data($id))throw new DomainException('개념과 예제 원자료가 일치하지 않습니다.');
        $initial=$state['initial']??[];
        if(!is_array($initial) || strlen(json_encode($initial,JSON_THROW_ON_ERROR))>65536)throw new DomainException('체험 시작 조건을 확인하세요.');
        $keys=['example','marked','exclude','method','period','constant','coordinates','structure','priorityOrder','items','output','operation','axis','threshold','comparison','filters','logic','columns','chartType','edits','searchExample','search','scopes','viewer','costs','source','target','path','receipts','raw','runCount','decodeInput','coreCount','jobs','time','reveal'];
        return ['title'=>\OjConceptLab\Activities\Catalog::ITEMS[$id][0],'concept'=>$id,'examples'=>$state['examples'],'initial'=>array_intersect_key($initial,array_flip($keys))];
    }
}

