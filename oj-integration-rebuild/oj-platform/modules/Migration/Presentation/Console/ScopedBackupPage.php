<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{RouteHandler,HttpRequest,HttpResponse,RouteMatch,ActionUrlProvider,ActionSecurity};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Migration\Contract\{ScopedBackups,ScopedBackupRestores};
use DomainException;

final class ScopedBackupPage implements RouteHandler
{
    public function __construct(private ScopedBackups $backups,private CurrentAccountProvider $accounts,
        private ActionUrlProvider $urls,private ActionSecurity $security,private ConsoleResponder $pages,
        private ?ScopedBackupRestores $restores=null,private string|\Closure $restoreScript=''){}

    public function handle(RouteMatch $route,HttpRequest $request):HttpResponse
    {
        $actor=$this->accounts->current()->identity()?->userId()??0;
        try{$choices=$this->backups->choices($actor);}
        catch(DomainException){return HttpResponse::forbidden('현재 계정의 백업 권한이 없습니다.');}
        $html='<div><header class="ojp-page-header"><div><h1>자료 백업</h1><p>권한이 있는 범위의 자료와 평가·제출·성적·첨부파일을 내려받습니다.</p></div></header>'
            .'<p class="ojp-notice">기본은 이 설치에서만 열 수 있는 암호화 .ojbackup 파일입니다. 다른 서버로 옮기거나 외부에 보관하려면 <strong>암호화 안 함</strong>을 골라 일반 ZIP(manifest.json, 표별 data/*.jsonl, 첨부파일)으로 받습니다. 두 형식 모두 실행 중인 작업·접속 비밀값은 넣지 않습니다. 암호화 파일은 사이트 운영자가 이 화면 아래 <strong>백업 파일로 복구</strong>에서 애드온 자료를 되돌릴 수 있습니다.</p>'
            .(isset($choices['plugins']['oj-ai-dashboard'])?'<p class="ojp-notice">AI 활동지 자료를 포함하려면 사이트 운영자가 <a href="/oj-console/settings/migration">데이터 백업·복구</a>에서 AI 대시보드 백업 소유권을 한 번 승인해야 합니다. 서버 설정 파일(PIN)은 필요하지 않습니다.</p>':'');
        foreach($choices['scopes'] as $scope){
            $html.='<section class="ojp-section"><h2>'.self::e($scope['label']).'</h2><form class="ojp-form-stack" method="post" action="'.self::e($this->urls->actionUrl()).'">'
                .$this->security->hiddenFields('oj_scoped_backup_download').'<input type="hidden" name="mode" value="'.self::e($scope['mode']).'">'
                .(isset($scope['school'])?'<input type="hidden" name="school" value="'.(int)$scope['school'].'">':'')
                .'<details><summary>포함할 플러그인 선택</summary><fieldset class="ojp-fieldset"><legend>자료 종류</legend>';
            foreach($choices['plugins'] as $id=>$plugin){$allowed=$scope['mode']!=='own'||($plugin['ownAllowed']??false);$html.='<div><label class="ojp-check"><input type="checkbox" name="plugins[]" value="'.self::e($id).'"'.($allowed?' checked':' disabled').'> '.self::e($plugin['label']).($allowed?'':' · 내 자료 권한 없음').'</label></div>';}
            $html.='</fieldset></details>'
                .'<fieldset class="ojp-fieldset"><legend>파일 형식</legend>'
                .'<div><label class="ojp-choice"><input type="radio" name="encryption" value="encrypted" checked> 암호화(권장) · 이 사이트에서만 열 수 있습니다</label></div>'
                .'<div><label class="ojp-choice"><input type="radio" name="encryption" value="plain"> 암호화 안 함 · 다른 서버 이전·외부 보관용 일반 ZIP</label></div>'
                .'<p class="ojp-field-help">암호화하지 않은 파일에는 학생 기록이 그대로 들어 있습니다. 접근이 제한된 곳에만 보관하고 이전이 끝나면 지우세요.</p></fieldset>'
                .'<div class="ojp-inline-actions"><button class="ojp-button ojp-button--primary">이 범위 백업 다운로드</button></div></form></section>';
        }
        return $this->pages->respond('자료 백업',$html.$this->restoreSection($actor).'</div>','classes.backups',$request);
    }
    private function restoreSection(int $actor):string
    {
        if($this->restores===null||!$this->restores->restoreAllowed($actor))return '';
        $script=$this->restoreScript instanceof \Closure?($this->restoreScript)():$this->restoreScript;
        return '<section class="ojp-section" id="restore"><h2>백업 파일로 복구</h2>'
            .'<p>이 사이트에서 받은 암호화 <strong>.ojbackup</strong> 파일로 애드온 자료(읽기자료, 코드랩, 교실 도구 등)를 백업 시점 값으로 되돌립니다. 먼저 바뀔 내용을 미리 보고, 확인한 뒤에 적용합니다.</p>'
            .'<ul class="ojp-field-help"><li>백업에 있는 행은 다시 만들거나 백업 시점 값으로 되돌립니다. 백업 이후 새로 만든 자료는 지우지 않습니다.</li>'
            .'<li>접속 토큰·입장 코드 같은 비밀값은 현재 값을 그대로 둡니다.</li>'
            .'<li>OJ Platform 핵심 자료(학급·문제·제출)와 채점 원문, AI 활동지, 첨부파일 원본은 이 복구에서 다루지 않습니다.</li>'
            .'<li>2 GiB까지 복구할 수 있으며 큰 파일은 나누어 올립니다. 복구는 한 번에 적용되고, 중간에 실패하면 모두 되돌립니다.</li></ul>'
            .'<form class="ojp-form-stack" method="post" action="'.self::e($this->urls->actionUrl()).'" enctype="multipart/form-data" data-ojp-restore-upload data-chunk-bytes="'.(int)$this->restores->restoreChunkBytes().'">'
            .$this->security->hiddenFields('oj_scoped_backup_restore').'<input type="hidden" name="step" value="upload">'
            .'<label class="ojp-field">백업 파일 <input type="file" name="backup_file" accept=".ojbackup" required></label>'
            .'<progress data-ojp-restore-progress max="100" value="0" hidden></progress><p class="ojp-field-help" data-ojp-restore-status aria-live="polite"></p>'
            .'<div class="ojp-inline-actions"><button class="ojp-button">올리고 미리보기</button></div></form>'
            .($script!==''?'<script src="'.self::e($script).'" defer></script>':'').'</section>';
    }

    /** @param array{uploadId:string,token:string,expires:int,summary:array} $preview */
    public function restorePreview(array $preview):string
    {
        $summary=$preview['summary'];$t=$summary['totals'];
        $html='<div><header class="ojp-page-header"><div><h1>복구 미리보기</h1><p>아직 아무것도 바꾸지 않았습니다. '.$this->backupLine($summary['backup']).'</p></div></header>'
            .'<p class="ojp-notice"><strong>다시 만들 행 '.number_format($t['insert']).'개 · 되돌릴 행 '.number_format($t['update']).'개 · 그대로인 행 '.number_format($t['unchanged']).'개</strong></p>'
            .$this->summaryTable($summary);
        if($t['insert']+$t['update']===0){
            return $html.'<p>현재 자료가 이미 백업과 같아 바꿀 내용이 없습니다.</p>'.$this->discardForm($preview['uploadId'],'파일 지우고 돌아가기').'</div>';
        }
        return $html.'<section class="ojp-section"><h2>복구 적용</h2><form class="ojp-form-stack" method="post" action="'.self::e($this->urls->actionUrl()).'">'
            .$this->security->hiddenFields('oj_scoped_backup_restore').'<input type="hidden" name="step" value="apply">'
            .'<input type="hidden" name="upload_id" value="'.self::e($preview['uploadId']).'"><input type="hidden" name="token" value="'.self::e($preview['token']).'">'
            .'<p>미리보기는 '.self::e(gmdate('H:i',$preview['expires']+32400)).'(한국 시간)까지 유효합니다. 그사이 자료가 바뀌면 아무것도 바꾸지 않고 다시 미리보기를 요청합니다.</p>'
            .'<label class="ojp-check"><input type="checkbox" name="approve" value="1" required> 위 자료를 백업 시점 값으로 되돌리는 데 동의합니다</label>'
            .'<div class="ojp-inline-actions"><button class="ojp-button ojp-button--primary">복구 적용</button></div></form>'
            .$this->discardForm($preview['uploadId'],'취소하고 파일 지우기').'</section></div>';
    }

    /** @param array{summary:array} $result */
    public function restoreResult(array $result):string
    {
        $t=$result['summary']['totals'];
        return '<div><header class="ojp-page-header"><div><h1>복구 완료</h1><p>'.$this->backupLine($result['summary']['backup']).'</p></div></header>'
            .'<p class="ojp-notice" role="status"><strong>다시 만든 행 '.number_format($t['insert']).'개 · 되돌린 행 '.number_format($t['update']).'개 · 그대로인 행 '.number_format($t['unchanged']).'개</strong></p>'
            .$this->summaryTable($result['summary']).'<p>올린 백업 파일은 서버에서 지웠습니다. 각 애드온 화면에서 자료를 확인하세요.</p>'
            .'<div class="ojp-inline-actions"><a class="ojp-button" href="/oj-console/backups">자료 백업으로 돌아가기</a></div></div>';
    }

    private function summaryTable(array $summary):string
    {
        $labels=[];
        try{foreach($this->backups->choices($this->accounts->current()->identity()?->userId()??0)['plugins'] as $id=>$plugin)$labels[$id]=$plugin['label'];}catch(DomainException){}
        $html='';
        if($summary['tables']){
            $html.='<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>플러그인</th><th>자료 표</th><th>다시 만듦</th><th>되돌림</th><th>그대로</th></tr></thead><tbody>';
            foreach($summary['tables'] as $row){
                $html.='<tr><td>'.self::e($labels[$row['addon']]??$row['addon']).'</td><td><code>'.self::e($row['table']).'</code></td><td>'.number_format($row['insert']).'</td><td>'.number_format($row['update']).'</td><td>'.number_format($row['unchanged']).'</td></tr>';
            }
            $html.='</tbody></table></div>';
        }else{
            $html.='<p>이 파일에는 복구할 수 있는 애드온 자료가 없습니다.</p>';
        }
        if($summary['skipped']){
            $html.='<details><summary>복구하지 않는 자료 '.count($summary['skipped']).'개</summary><ul>';
            foreach($summary['skipped'] as $row)$html.='<li><code>'.self::e($row['table']).'</code> ('.number_format($row['rows']).'행): '.self::e($row['reason']).'</li>';
            $html.='</ul></details>';
        }
        return $html;
    }
    private function backupLine(array $backup):string
    {
        $modes=['own'=>'내 자료','school'=>'학교 자료','global'=>'사이트 전체'];$time=strtotime($backup['createdAt']);
        return '백업 시각 '.self::e($time?gmdate('Y-m-d H:i',$time+32400).' (한국 시간)':'알 수 없음').' · 범위 '.self::e($modes[$backup['mode']]??$backup['mode']);
    }
    private function discardForm(string $uploadId,string $label):string
    {
        return '<form class="ojp-form-stack" method="post" action="'.self::e($this->urls->actionUrl()).'">'.$this->security->hiddenFields('oj_scoped_backup_restore')
            .'<input type="hidden" name="step" value="discard"><input type="hidden" name="upload_id" value="'.self::e($uploadId).'">'
            .'<div class="ojp-inline-actions"><button class="ojp-button">'.self::e($label).'</button></div></form>';
    }
    private static function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
