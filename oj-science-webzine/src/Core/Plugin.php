<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine\Core;

use CodingPanda\ScienceWebzine\{Cli, Installer, ServerPreparation, Settings};

final class Plugin
{
    public const CRON='oj_science_webzine_editorial_tick';
    public static function boot(string $file):void
    {
        \register_activation_hook($file,self::activate(...));
        \register_deactivation_hook($file,static function():void{\wp_clear_scheduled_hook(self::CRON);});
        \add_filter('oj_platform_webzine_upload_source',static function(mixed $current):mixed{
            return $current!==null||!Installer::supported()?$current:Installer::source();
        });
        \add_filter('cron_schedules',static function(array $schedules):array{
            $schedules['oj_webzine_quarter_hour']=['interval'=>900,'display'=>'웹진 15분 간격'];
            return $schedules;
        });
        Settings::register();
        Cli::register();
    }

    public static function activate(bool $networkWide=false):void
    {
        if($networkWide||\is_multisite()){
            \wp_die('이 버전은 단일 사이트 WordPress만 지원해요.','이달의 발견',['response'=>400]);return;
        }
        try{Installer::install();}
        catch(\Throwable $e){
            $notice=\esc_html(self::installMessage($e));
            if($e instanceof \DomainException&&$e->getMessage()==='missing_php_extensions')$notice='<div class="ojwz-activation-help" style="white-space:pre-wrap;overflow-wrap:anywhere">'.$notice.'</div>';
            \wp_die($notice,'이달의 발견',['response'=>400]);return;
        }
        if(!self::syncSchedule())\wp_die('저장소는 준비했지만 예약 실행을 등록하지 못했어요. 웹진 설정에서 다시 저장해 주세요.','이달의 발견',['response'=>503]);
    }

    public static function syncSchedule():bool
    {
        if((string)Installer::config('OJ_WEBZINE_SCHEDULE')!=='1'){
            \wp_clear_scheduled_hook(self::CRON);return true;
        }
        return (bool)(\wp_next_scheduled(self::CRON)||\wp_schedule_event(time()+900,'oj_webzine_quarter_hour',self::CRON));
    }

    public static function installMessage(\Throwable $e):string
    {
        return match($e instanceof \DomainException?$e->getMessage():''){
            'bridge_required'=>'WordPress DB 연동이 있는 OJ Platform 2.22.1 이상 3.0.0 미만이 필요해요.',
            'missing_php_extensions'=>'PHP '.implode(', ',Installer::missingExtensions()).' 확장을 켜 주세요.'.ServerPreparation::activationHint(),
            'legacy_migration_required'=>'기존 웹진 데이터의 WordPress DB 이관을 먼저 완료해 주세요.',
            'database_requires_innodb'=>'웹진 테이블에는 트랜잭션을 지원하는 InnoDB가 필요해요.',
            default=>'웹진 설정을 저장하지 못했어요. OJ 버전과 WordPress DB 연결을 확인해 주세요.',
        };
    }
}
