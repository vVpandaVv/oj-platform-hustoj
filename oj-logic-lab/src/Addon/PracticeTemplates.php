<?php
declare(strict_types=1);
namespace OjLogicLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPracticeTemplateV1,AddonCapabilityKeyV1};
use DomainException;

final class PracticeTemplates
{
    public static function host(): ?AddonPracticeTemplateV1
    {
        if (!class_exists(AddonPracticeTemplateV1::class)) return null;
        return new AddonPracticeTemplateV1('oj-logic-lab','/oj-addons/oj-logic-lab/learn',dirname(OJ_LOGIC_LAB_FILE).'/resources',
            static fn(int $actor): bool => user_can($actor,'oj_access_console') && user_can($actor,AddonCapabilityKeyV1::wordpress(Registration::LEARN)),self::sources(...),self::snapshot(...),self::validate(...));
    }

    public static function register(): void
    {
        add_action('wp_ajax_oj_logic_save_design',static function():void{
            check_ajax_referer('oj_logic_save_design','nonce');
            try {
                $host=self::host();
                if(!$host)throw new DomainException('실습 공유 지원 플랫폼이 필요합니다.');
                $result=$host->saveStart((int)get_current_user_id(),['project'=>wp_unslash($_POST['project']??'')]);
                wp_send_json_success($result);
            } catch(\Throwable $error){wp_send_json_error(['message'=>'회로 설계와 교사 권한을 확인하세요.'],422);}
        });
        add_filter('oj_assessment_share_providers_v2',static fn(array $p):array=>self::host()?->providers($p) ?? $p);
        add_action('init',static function():void{
            if (class_exists(AddonPracticeTemplateV1::class) && !post_type_exists('oj_lab_design')) {
                register_post_type('oj_lab_design',['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'supports'=>[],'capability_type'=>'oj_lab_template','map_meta_cap'=>true]);
            }
        });
    }

    public static function sources(int $actor):array {return ['workbench'=>'반가산기'];}
    public static function snapshot(int $owner,string $ref):array {return ['builtin'=>'workbench'];}
    public static function validate(array $state):array
    {
        if(($state['builtin']??null)==='workbench')return ['title'=>'반가산기','builtin'=>'workbench'];
        $raw=$state['project']??null;
        if(!is_string($raw)||strlen($raw)>2*1024*1024)throw new DomainException('회로 파일의 크기와 내용을 확인하세요.');
        $p=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(($p['schema']??null)!==1||!is_array($p['nodes']??null)||!is_array($p['wires']??null)||count($p['nodes'])>100
            ||count($p['wires'])>240||!is_string($p['title']??null)||strlen($p['title'])>480)throw new DomainException('회로 구성과 제목을 확인하세요.');
        return ['title'=>$p['title'],'project'=>$raw];
    }
}

