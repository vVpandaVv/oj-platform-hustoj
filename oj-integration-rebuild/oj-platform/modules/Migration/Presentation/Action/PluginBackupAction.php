<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionHandler,HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Migration\Contract\PluginBackups;
use CodingPanda\OjPlatform\Modules\Migration\Presentation\Console\BackupPanel;
use DomainException;
use Throwable;

final class PluginBackupAction implements ActionHandler
{
    public function __construct(private string $action, private ActionAccessGuard $guard, private PluginBackups $backups,
        private ConsoleResponder $pages, private BackupPanel $panel) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        if ($request->method() !== 'POST') { return HttpResponse::html('',405); }
        try {
            $actor = $this->guard->actor($this->action,$request,'oj_manage_migration')->userId();
            if (!$this->backups->allowed()) { throw new DomainException(); }
        } catch (DomainException) { return HttpResponse::forbidden('권한 또는 요청 확인 정보가 올바르지 않습니다.'); }
        try {
            if ($this->action === 'oj_plugin_backup_approve_ownership') {
                if (!$this->backups instanceof \CodingPanda\OjPlatform\Modules\Migration\Contract\BackupOwnershipApproval || !$request->bodyBool('approve')) {
                    throw new DomainException('백업 소유권 확인 항목을 읽고 승인하세요.');
                }
                $revision=$request->bodyString('revision');
                if (!preg_match('/^(0|[1-9][0-9]{0,8})$/D',$revision)) { throw new DomainException('승인 화면을 다시 열어 주세요.'); }
                $this->backups->approveOwnership($actor,$request->bodyString('candidate'),(int)$revision);
                return HttpResponse::redirect('/oj-console/settings/migration');
            }
            if ($this->action === 'oj_plugin_backup_download') {
                $ids = $request->body()['plugins'] ?? [];
                if (!is_array($ids)) { throw new DomainException('플러그인을 선택하세요.'); }
                $data = $this->backups->download($ids);
                $scope = $ids[0].(count($ids)>1 ? '-plus-'.(count($ids)-1) : '');
                return new HttpResponse(200,['Content-Type'=>'application/octet-stream','Content-Disposition'=>'attachment; filename="oj-data-'.$scope.'-'.gmdate('Ymd-His').'Z.ojbak"',
                    'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'],$data);
            }
            $file = $request->file('backup_file');
            if (!$file?->isSuccessful() || $file->size() > PluginBackups::MAX_BYTES || !is_uploaded_file($file->temporaryPath())) {
                throw new DomainException('정상적으로 업로드된 OJ 백업 파일을 선택하세요. 서버 업로드 한도와 8 MiB 제한을 확인하세요.');
            }
            $bytes = file_get_contents($file->temporaryPath(),false,null,0,PluginBackups::MAX_BYTES+1);
            if (!is_string($bytes) || strlen($bytes) !== $file->size()) { throw new DomainException('업로드한 파일 크기를 확인하세요.'); }
            $apply = $this->action === 'oj_plugin_backup_restore';
            if ($apply && (!$request->bodyBool('approve') || $request->bodyString('confirmation') === '')) { throw new DomainException('복구 미리보기를 먼저 확인하세요.'); }
            $result = $this->backups->recover($bytes,$actor,$apply?$request->bodyString('confirmation'):null);
            return $this->pages->respond('데이터 복구',$this->panel->result($result,$apply),'operations.migration',$request);
        } catch (Throwable $e) {
            $detail = $e instanceof DomainException ? $e->getMessage() : 'DB 제약 조건, 테이블 상태 또는 파일 형식을 확인하세요.';
            return $this->pages->respond('백업·복구 실패','<h1>백업·복구 실패</h1><p>'.htmlspecialchars($detail,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                .'</p><a class="ojp-action-link" href="/oj-console/settings/migration">백업·복구로 돌아가기</a>','operations.migration',$request,422);
        }
    }

}
