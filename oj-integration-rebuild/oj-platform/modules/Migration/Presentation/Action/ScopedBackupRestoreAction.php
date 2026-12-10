<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionHandler,HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Migration\Contract\ScopedBackupRestores;
use CodingPanda\OjPlatform\Modules\Migration\Presentation\Console\ScopedBackupPage;
use DomainException;
use Throwable;

/** upload (whole file or one piece) → preview (rolled-back dry run) → apply (token-bound) | discard. */
final class ScopedBackupRestoreAction implements ActionHandler
{
    public const NAME='oj_scoped_backup_restore';
    public function __construct(private ActionAccessGuard $guard,private ScopedBackupRestores $restores,private ConsoleResponder $pages,private ScopedBackupPage $page){}

    public function handle(HttpRequest $request):HttpResponse
    {
        if($request->method()!=='POST')return HttpResponse::html('',405);
        $step=$request->bodyString('step');$piece=$step==='upload'&&$request->bodyString('chunked')==='1';
        try{
            $actor=$this->guard->actor(self::NAME,$request,'oj_access_console')->userId();
            if(!$this->restores->restoreAllowed($actor))throw new DomainException();
        }catch(DomainException){return $piece?self::json(['error'=>'권한 또는 요청 확인 정보가 올바르지 않습니다. 화면을 새로 고쳐 주세요.'],403):HttpResponse::forbidden('권한 또는 요청 확인 정보가 올바르지 않습니다.');}
        try{
            $uploadId=$request->bodyString('upload_id');
            if($step==='upload'){
                $file=$request->file($piece?'piece':'backup_file');
                if(!$file?->isSuccessful()||!is_uploaded_file($file->temporaryPath()))throw new DomainException('백업 파일이 업로드되지 않았습니다. 서버 업로드 한도(upload_max_filesize, post_max_size)를 확인하세요.');
                if($piece){
                    $offset=$request->bodyString('offset');$total=$request->bodyString('total');
                    if(!preg_match('/^(0|[1-9][0-9]{0,11})$/D',$offset)||!preg_match('/^[1-9][0-9]{0,11}$/D',$total))throw new DomainException('업로드 위치 정보를 확인하세요.');
                    return self::json($this->restores->receiveRestoreUpload($actor,$uploadId,(int)$offset,(int)$total,$file->temporaryPath()));
                }
                if(!str_ends_with(strtolower($file->clientName()),'.ojbackup'))throw new DomainException('자료 백업에서 받은 암호화 .ojbackup 파일을 선택하세요.');
                $uploadId=$this->restores->receiveRestoreUpload($actor,'',0,$file->size(),$file->temporaryPath())['uploadId'];
                $step='preview';
            }
            if($step==='preview'){
                return $this->pages->respond('자료 백업 복구 미리보기',$this->page->restorePreview($this->restores->previewRestore($actor,$uploadId)),'classes.backups',$request);
            }
            if($step==='apply'){
                if(!$request->bodyBool('approve'))throw new DomainException('복구 내용을 확인하고 동의 항목을 선택하세요.');
                return $this->pages->respond('자료 백업 복구 완료',$this->page->restoreResult($this->restores->applyRestore($actor,$uploadId,$request->bodyString('token'))),'classes.backups',$request);
            }
            if($step==='discard'){$this->restores->discardRestore($actor,$uploadId);return HttpResponse::redirect('/oj-console/backups');}
            throw new DomainException('복구 단계를 다시 선택하세요.');
        }catch(Throwable $e){
            $detail=$e instanceof DomainException?$e->getMessage():'복구를 완료하지 못했습니다. 변경 내용은 모두 되돌렸습니다. DB 상태를 확인한 뒤 다시 시도하세요.';
            if($piece)return self::json(['error'=>$detail],422);
            return $this->pages->respond('자료 백업 복구 실패','<div><h1>자료 백업 복구 실패</h1><p role="alert">'.htmlspecialchars($detail,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                .'</p><a class="ojp-button" href="/oj-console/backups">자료 백업으로 돌아가기</a></div>','classes.backups',$request,422);
        }
    }
    private static function json(array $data,int $status=200):HttpResponse
    {
        return new HttpResponse($status,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'],
            json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
}
