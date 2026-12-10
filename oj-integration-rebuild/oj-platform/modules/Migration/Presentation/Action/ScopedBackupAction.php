<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionHandler,HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Migration\Contract\ScopedBackups;
use DomainException;
use Throwable;

final class ScopedBackupAction implements ActionHandler
{
    public function __construct(private ActionAccessGuard $guard,private ScopedBackups $backups,private ConsoleResponder $pages){}
    public function handle(HttpRequest $request):HttpResponse
    {
        if($request->method()!=='POST')return HttpResponse::html('',405);
        try{$actor=$this->guard->actor('oj_scoped_backup_download',$request,'oj_access_console')->userId();}
        catch(DomainException){return HttpResponse::forbidden('권한 또는 요청 확인 정보가 올바르지 않습니다.');}
        try{
            $mode=$request->bodyString('mode');$school=$request->bodyString('school');
            if($school!==''&&!preg_match('/^(0|[1-9][0-9]{0,8})$/D',$school))throw new DomainException('학교를 다시 선택하세요.');
            $plugins=$request->body()['plugins']??[];if(!is_array($plugins))throw new DomainException('자료 종류를 선택하세요.');
            $encryption=$request->bodyString('encryption');if(!in_array($encryption,['','encrypted','plain'],true))throw new DomainException('암호화 여부를 다시 선택하세요.');
            $export=$this->backups->download($actor,$mode,$school===''?null:(int)$school,$plugins,$encryption!=='plain');
            $chunks=static function()use($export):\Generator{
                $file=fopen($export['path'],'rb');
                try{if(!$file)throw new \RuntimeException('백업 파일 전송을 시작하지 못했습니다.');while(!feof($file)){$chunk=fread($file,1048576);if($chunk===false)throw new \RuntimeException('백업 파일 전송이 중단되었습니다.');if($chunk!=='')yield $chunk;}}
                finally{if(is_resource($file))fclose($file);($export['cleanup'])();}
            };
            return new HttpResponse(200,['Content-Type'=>'application/octet-stream','Content-Disposition'=>'attachment; filename="'.$export['filename'].'"',
                'Content-Length'=>(string)$export['bytes'],'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no'],'',$chunks);
        }catch(Throwable $e){
            $detail=$e instanceof DomainException?$e->getMessage():'백업을 완료하지 못했습니다. 데이터 연결·저장소 상태를 확인한 뒤 다시 시도하세요.';
            return $this->pages->respond('자료 백업 실패','<h1>자료 백업 실패</h1><p role="alert">'.htmlspecialchars($detail,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a class="ojp-button" href="/oj-console/backups">백업 범위 다시 선택</a>','classes.backups',$request,422);
        }
    }
}
