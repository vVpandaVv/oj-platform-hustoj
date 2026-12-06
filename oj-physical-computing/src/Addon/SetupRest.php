<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Addon;
use OjPhysicalComputing\Support\{ConsoleSettings,OperationError,RequestContext};
use WP_Error;
use WP_REST_Request;
final class SetupRest
{
    public static function register(): void
    {
        foreach([['admin/settings','GET','snapshot'],['admin/settings','POST','save'],['admin/runner-status','GET','status'],['admin/diagnostic','POST','diagnostic']] as [$path,$method,$action])
            register_rest_route('oj-physical-computing/v1','/'.$path,['methods'=>$method,'permission_callback'=>[self::class,'permission'],'callback'=>static fn(WP_REST_Request $r)=>self::call($action,$r)]);
    }
    public static function permission(): bool {return \OjPhysicalComputing\Support\PlatformAccess::canConfigure();}
    public static function call(string $action,WP_REST_Request $request): mixed
    {
        try{ConsoleSettings::guard();return match($action){'snapshot'=>ConsoleSettings::snapshot(),'status'=>ConsoleSettings::status(),'save'=>ConsoleSettings::save(RestController::input($request)),'diagnostic'=>(new \OjPhysicalComputing\Support\Diagnostics())->run(RestController::input($request)['board']??null),default=>throw new \InvalidArgumentException('요청을 확인하세요.')};}
        catch(OperationError $e){return new WP_Error($e->errorCode,$e->getMessage(),['status'=>$e->httpStatus,'requestId'=>RequestContext::id()]);}
        catch(\InvalidArgumentException $e){return new WP_Error('invalid_input',$e->getMessage(),['status'=>400]);}
        catch(\Throwable){return new WP_Error('settings_unavailable','설정 요청을 완료하지 못했습니다.',['status'=>503]);}
    }
}
