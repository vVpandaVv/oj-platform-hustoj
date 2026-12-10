<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonCapabilityKeyV1,AddonSchoolRuntimeContextV1};
use CodingPanda\ScienceWebzine\Core\Plugin;
use DomainException;

/** Site policy belongs to the console; permissions are assigned by OJ roles. */
final class Settings
{
    public const CAP='oj_science_webzine_settings';
    public const PATH='/oj-console/addons/oj-science-webzine/settings';
    private static ?AddonSchoolRuntimeContextV1 $runtime=null;
    private static ?\Closure $route=null;
    private const LABELS=[
        'OJ_WEBZINE_SCHOOL'=>'웹진 학교 ID', 'OJ_WEBZINE_AI_PROFILE'=>'웹진 AI 프로필',
        'OJ_WEBZINE_AI_PROVIDER'=>'웹진 AI 공급자', 'OJ_WEBZINE_REWRITE'=>'웹진 AI 재작성',
        'OJ_WEBZINE_SCHEDULE'=>'웹진 예약 실행',
    ];

    public static function register():void
    {
        \add_action('admin_post_oj_webzine_save_setup',self::save(...));
    }
    public static function bind(AddonSchoolRuntimeContextV1 $runtime,?\Closure $route):void
    {
        self::$runtime=$runtime;self::$route=$route;
    }
    public static function recordFeeds(int $actor,int $school,array $before,array $after):void
    {
        if($before!==$after&&self::$runtime!==null)self::$runtime->schools()->recordSchoolChange($actor,$school,'webzine_feeds','웹진 RSS 수집 출처',$before,$after);
    }
    public static function allowed(int $actor):bool
    {
        if($actor<1||self::$runtime===null||!class_exists(AddonCapabilityKeyV1::class)
            ||!\current_user_can(AddonCapabilityKeyV1::wordpress(self::CAP)))return false;
        try{
            $schools=self::$runtime->schools();
            return $schools->isSiteOperator($actor)&&$schools->belongsTo($actor,$schools->homeSchoolKey($actor));
        }catch(\Throwable){return false;}
    }
    private static function esc(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function url():string
    {
        return self::$route!==null?(self::$route)('addon.oj_science_webzine.settings',[]):\home_url(self::PATH);
    }
    /** Validate before any installation, option write or scheduling side effect. */
    public static function values(array $body,int $actor):array
    {
        if(!self::allowed($actor))throw new DomainException('denied');
        $get=static function(string $key)use($body):string{
            $v=$body[$key]??'';
            if(!is_string($v)||strlen($v)>100)throw new DomainException('invalid_settings');
            return trim($v);
        };
        $values=['OJ_WEBZINE_SCHOOL'=>$get('OJ_WEBZINE_SCHOOL'),'OJ_WEBZINE_AI_PROFILE'=>$get('OJ_WEBZINE_AI_PROFILE'),'OJ_WEBZINE_AI_PROVIDER'=>$get('OJ_WEBZINE_AI_PROVIDER')];
        if(!preg_match('/^(?:0|[1-9][0-9]{0,8})$/D',$values['OJ_WEBZINE_SCHOOL'])
            ||!preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/D',$values['OJ_WEBZINE_AI_PROFILE'])
            ||!in_array($values['OJ_WEBZINE_AI_PROVIDER'],['ollama','mlx_lm','vllm','sglang','openai_compatible_gateway'],true))throw new DomainException('invalid_settings');
        $schools=self::$runtime->schools();
        if(!$schools->belongsTo($actor,(int)$values['OJ_WEBZINE_SCHOOL'])&&!$schools->isSiteOperator($actor))throw new DomainException('denied');
        foreach(['OJ_WEBZINE_REWRITE','OJ_WEBZINE_SCHEDULE'] as $key)$values[$key]=$get($key)==='1'?'1':'0';
        $values['OJ_WEBZINE_PULSE']=$values['OJ_WEBZINE_MONTHLY']=$values['OJ_WEBZINE_SCHEDULE'];
        return $values;
    }

    public static function save():void
    {
        $actor=(int)\get_current_user_id();
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!self::allowed($actor)){
            \wp_die('웹진 설정 권한이 필요해요.','이달의 발견',['response'=>403]);return;
        }
        \check_admin_referer('oj_webzine_save_setup');
        try{
            $values=self::values(\wp_unslash($_POST),$actor);
            Installer::install();
            $opts=\get_option(Installer::OPTION,[]);if(!is_array($opts))$opts=[];
            $before=[];foreach(self::LABELS as $key=>$label)$before[$key]=$opts[$key]??null;
            $updated=array_replace($opts,$values);
            if($updated!==$opts&&!\update_option(Installer::OPTION,$updated,false))throw new DomainException('settings_save_failed');
            try{
                foreach(self::LABELS as $key=>$label){
                    if($before[$key]!==$values[$key])self::$runtime->schools()->recordSiteChange($actor,strtolower($key),$label,$before[$key],$values[$key]);
                }
            }catch(\Throwable){throw new DomainException('change_log_failed');}
            if(!Plugin::syncSchedule())throw new DomainException('schedule_failed');
        }catch(\Throwable $e){
            $code=$e instanceof DomainException?$e->getMessage():'';
            $label=match($code){
                'denied'=>'이 학교의 설정은 변경할 수 없어요.',
                'invalid_settings'=>'학교 ID와 기존 OJ AI 프로필·공급자 키를 확인해 주세요.',
                'schedule_failed'=>'설정은 저장했지만 예약 실행을 등록하지 못했어요.',
                'change_log_failed'=>'설정은 저장했지만 변경 기록을 남기지 못했어요. 운영 변경 기록을 확인해 주세요.',
                default=>'설정을 저장하지 못했어요. WordPress DB·학교 연결·변경 기록을 확인해 주세요.',
            };
            \wp_die($label,'이달의 발견',['response'=>$code==='denied'?403:422]);return;
        }
        if(\wp_safe_redirect(self::url().'?saved=1',303))exit;
    }

    public static function form(int $actor,bool $saved=false):string
    {
        if(!self::allowed($actor))throw new DomainException('denied');
        $html='<section class="ojwz ojwz-work"><header class="ojwz-work-heading"><div><h1>웹진 설정</h1><p>학교와 기존 OJ AI 작업 연결을 설정해요.</p></div><button type="button" class="ojwz-button-secondary" data-ojwz-open="ojwz-server-preparation">서버 준비 안내</button></header>';
        if($saved)$html.='<p role="status" class="ojwz-notice">설정을 저장했어요.</p>';
        $html.='<p>WordPress DB: '.(\get_option(Installer::MIGRATION_OPTION,false)?'기존 데이터 이관 필요':'준비됨').'</p>';
        if(\get_option(Installer::MIGRATION_OPTION,false))$html.='<p role="status" class="ojwz-notice">기존 웹진 데이터를 이관한 뒤 열람·편집·정기 작업을 재개할 수 있어요. 설치 안내서의 데이터 이관 절차를 진행해 주세요.</p>';
        $html.='<form method="post" action="'.self::esc(\admin_url('admin-post.php')).'"><input type="hidden" name="action" value="oj_webzine_save_setup">'
            .'<input type="hidden" name="_wpnonce" value="'.self::esc(\wp_create_nonce('oj_webzine_save_setup')).'">';
        foreach(['OJ_WEBZINE_SCHOOL'=>'학교 ID','OJ_WEBZINE_AI_PROFILE'=>'기존 OJ AI 프로필 키'] as $key=>$label){
            $value=Installer::config($key);if($key==='OJ_WEBZINE_SCHOOL'&&$value===null)$value=self::$runtime->schools()->homeSchoolKey($actor);
            $html.='<label>'.self::esc($label).' <input name="'.$key.'" value="'.self::esc(is_scalar($value)?(string)$value:'').'" maxlength="100" required></label>';
        }
        $html.='<label>기존 AI 공급자 키 <select name="OJ_WEBZINE_AI_PROVIDER">';
        foreach(['ollama','mlx_lm','vllm','sglang','openai_compatible_gateway'] as $provider){
            $html.='<option value="'.$provider.'"'.(Installer::config('OJ_WEBZINE_AI_PROVIDER')===$provider?' selected':'').'>'.$provider.'</option>';
        }
        $html.='</select></label>';
        foreach(['OJ_WEBZINE_REWRITE'=>'교사 AI 재작성 사용','OJ_WEBZINE_SCHEDULE'=>'정기 작업 사용 (15분 간격 확인)'] as $key=>$label){
            $html.='<label class="ojwz-check"><input type="checkbox" name="'.$key.'" value="1"'.((string)Installer::config($key)==='1'?' checked':'').'> '.self::esc($label).'</label>';
        }
        return $html.'<p>wp-config.php 상수와 서버 환경 변수는 이 설정보다 우선해요. AI 비밀값은 OJ AI 연결에만 저장해요. 권한은 역할과 권한 › 애드온 권한에서 배정해요.</p><button type="submit">설정 저장</button></form>'.ServerPreparation::panel().'</section>';
    }
}
