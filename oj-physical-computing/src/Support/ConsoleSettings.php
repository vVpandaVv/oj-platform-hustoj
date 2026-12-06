<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Support;
use InvalidArgumentException;
use OjPhysicalComputing\Storage\Installer;

final class ConsoleSettings
{
    public static function guard(): void {if(!PlatformAccess::canConfigure())throw new OperationError('access_denied',403,'피지컬 컴퓨팅 관리 권한이 있어야 설정할 수 있습니다.');}
    public static function snapshot(): array
    {
        self::guard();$value=Settings::get();$connection=Settings::connection();
        try{$commands=Settings::commands();}catch(\Throwable){$commands=['install'=>'','check'=>''];}
        return ['runnerUrl'=>$connection['url'],'tokenConfigured'=>strlen($connection['token'])>=32,'retentionDays'=>(int)$value['retentionDays'],'deleteOnUninstall'=>(bool)$value['deleteOnUninstall'],
            'locked'=>['url'=>defined('OJ_PHYSICAL_COMPUTING_RUNNER_URL'),'token'=>defined('OJ_PHYSICAL_COMPUTING_RUNNER_TOKEN')],'commands'=>$commands,'databaseReady'=>get_option('oj_physical_computing_schema_version')===Installer::SCHEMA_VERSION];
    }
    public static function save(array $input): array
    {
        self::guard();$old=Settings::get();
        foreach(array_keys($input) as $key)if(!in_array($key,['runnerUrl','runnerToken','retentionDays','deleteOnUninstall'],true))throw new InvalidArgumentException('설정 항목을 확인하세요.');
        $url=$input['runnerUrl']??$old['runnerUrl'];$token=$input['runnerToken']??'';
        if(!is_string($url)||!is_string($token))throw new InvalidArgumentException('연결 주소와 인증키를 확인하세요.');
        Settings::validateUrl($url);
        if($token!==''&&(strlen($token)<32||strlen($token)>256||preg_match('/[^\x21-\x7e]/',$token)))throw new InvalidArgumentException('인증키는 공백 없는 ASCII 32~256자입니다.');
        $days=$input['retentionDays']??$old['retentionDays'];if(filter_var($days,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]])===false)throw new InvalidArgumentException('보관 기간은 0~3650일입니다.');
        $delete=$input['deleteOnUninstall']??$old['deleteOnUninstall'];if(!in_array($delete,[true,false,0,1,'0','1'],true))throw new InvalidArgumentException('삭제 설정을 확인하세요.');
        if(defined('OJ_PHYSICAL_COMPUTING_RUNNER_URL')&&array_key_exists('runnerUrl',$input)&&$url!==Settings::connection()['url'])throw new InvalidArgumentException('연결 주소는 wp-config.php에서 관리합니다.');
        if(defined('OJ_PHYSICAL_COMPUTING_RUNNER_TOKEN')&&$token!=='')throw new InvalidArgumentException('인증키는 wp-config.php에서 관리합니다.');
        $value=Settings::sanitize(['runnerUrl'=>$url,'runnerToken'=>$token,'retentionDays'=>(int)$days,'deleteOnUninstall'=>$delete]);
        if($value!==$old&&!update_option(Settings::OPTION,$value,false))throw new OperationError('settings_write_failed',503,'설정을 저장하지 못했습니다.');
        if($value!==$old)Settings::recordChanges(get_current_user_id(),$old,$value);
        return self::snapshot();
    }
    public static function status(): array {self::guard();return (new HttpRunner())->status()+['databaseReady'=>get_option('oj_physical_computing_schema_version')===Installer::SCHEMA_VERSION];}
}
