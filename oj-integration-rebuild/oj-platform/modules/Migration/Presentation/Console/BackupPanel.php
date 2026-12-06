<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider};
use CodingPanda\OjPlatform\Modules\Migration\Contract\PluginBackups;
use CodingPanda\OjPlatform\Ui\Component\SiteDateFormatter;

final class BackupPanel
{
    public function __construct(private PluginBackups $backups, private ActionUrlProvider $urls,
        private ActionSecurity $security, private \Closure $siteProvider) {}

    public function available(): bool { return $this->backups->available(); }

    public function home(): string
    {
        $html = '<header class="ojp-page-header"><h1>데이터 백업·복구</h1></header>';
        if (!$this->backups->allowed()) { return $html.'<p>개별 데이터 백업·복구는 단일 사이트 관리자만 실행할 수 있습니다.</p>'; }
        $html .= '<section class="ojp-section"><h2>플러그인 데이터 다운로드</h2>'.$this->form('oj_plugin_backup_download')
            .'<fieldset class="ojp-fieldset"><legend>백업할 플러그인</legend>';
        foreach ($this->backups->choices() as $id=>$choice) {
            $selectable = $id === 'oj-platform' || !empty($choice['tables']) || !empty($choice['absolute_tables']) || !empty($choice['options']) || !empty($choice['post_types']) || !empty($choice['design_kind']);
            $html .= '<p><label><input type="checkbox" name="plugins[]" value="'.self::e($id).'"'.($selectable?'':' disabled').'> '
                .self::e($choice['label']).'</label><br><small>'.self::e($choice['limits']).'</small></p>';
        }
        $html .= '</fieldset><p>선택한 범위의 데이터를 암호화한 .ojbak 파일입니다. 같은 사이트·설치 키에서만 복구할 수 있습니다. 최대 8 MiB, 2만 행입니다.</p>'
            .'<button class="ojp-button ojp-button--primary">선택한 데이터 다운로드</button></form></section>'
            .'<section class="ojp-section"><h2>파일에서 데이터 복구</h2>'.$this->form('oj_plugin_backup_preview',true)
            .$this->upload().'<button class="ojp-button">복구 미리보기</button></form></section>';
        $site = ($this->siteProvider)();
        $url = $site['backup_url'] ?? $site['setup_url'];
        return $html.'<section class="ojp-section"><h2>WordPress 사이트 파일·DB 백업</h2><p>'.self::e($site['message']).'</p>'
            .'<p>전체 복구 지점에는 WordPress 설치 폴더와 접두사 없는 OJ 테이블까지 포함한 DB가 필요합니다. 서버 관리자는 설치 안내서의 오프라인 전체 백업 절차를 사용하세요. 별도 HUSTOJ 서버는 따로 백업합니다.</p>'
            .($url ? '<a class="ojp-button" href="'.self::e($url).'">'.($site['backup_url']?'사이트 백업·복원 열기':'백업 도구 관리').'</a>' : '').'</section>';
    }

    public function result(array $plan, bool $applied): string
    {
        $choices = $this->backups->choices(); $totals = [];
        foreach ($plan['counts'] as $scope=>$row) {
            [$id] = explode(':',$scope,2);
            $label = ($choices[$id]['label'] ?? $id).' '.($plan['versions'][$id] ?? '');
            foreach ($row as $key=>$count) { $totals[$label][$key] = ($totals[$label][$key] ?? 0) + $count; }
        }
        $html = '<h1>'.($applied?'데이터 복구 완료':'데이터 복구 미리보기').'</h1><p>백업 시각: <time datetime="'.self::e($plan['created']).'">'
            .self::e((new SiteDateFormatter())->format($plan['created'],'Y-m-d H:i T')).'</time></p>'
            .$this->table('플러그인별 복구 범위',$totals).'<details><summary>테이블별 건수</summary>'.$this->table('테이블별 상세',$plan['counts']).'</details>';
        if (!$applied) {
            $html .= $this->form('oj_plugin_backup_restore',true).'<p>아직 변경하지 않았습니다. 같은 파일을 다시 선택하세요. 변경되는 행은 백업 시점의 값으로 돌아가며, 백업 이후 추가된 행은 삭제하지 않습니다.</p>'
                .'<p>수업 참여 상태나 성적 공개 상태도 해당 데이터에 포함된 경우 백업 시점으로 돌아갑니다.</p>'
                .$this->upload().'<input type="hidden" name="confirmation" value="'.self::e($plan['token']).'">'
                .'<label><input type="checkbox" name="approve" value="1" required> 위 변경을 확인했습니다.</label>'
                .'<button class="ojp-button ojp-button--danger">확인한 데이터 복구</button></form>';
        }
        foreach ($plan['warnings'] ?? [] as $warning) {
            $html .= '<p role="status">데이터 복구는 완료되었습니다. '.self::e($warning).'</p>';
        }
        return $html.'<p><a class="ojp-action-link" href="/oj-console/settings/migration">백업·복구로 돌아가기</a></p>';
    }

    private function table(string $caption,array $rows): string
    {
        $html = '<div class="ojp-table-wrap"><table class="ojp-table"><caption>'.$caption.'</caption><thead><tr><th>대상</th><th>추가</th><th>변경</th><th>동일</th><th>백업에 없어 유지</th></tr></thead><tbody>';
        foreach ($rows as $label=>$row) {
            $html .= '<tr><th scope="row">'.self::e($label).'</th>';
            foreach (['insert','update','unchanged','keep'] as $key) { $html .= '<td>'.(int)$row[$key].'</td>'; }
            $html .= '</tr>';
        }
        return $html.'</tbody></table></div>';
    }

    private function upload(): string
    {
        return '<label class="ojp-field">백업 파일 <input type="file" name="backup_file" accept=".ojbak" required></label>';
    }

    private function form(string $action,bool $upload=false): string
    {
        return '<form class="ojp-form-stack" method="post" action="'.self::e($this->urls->actionUrl()).'"'
            .($upload?' enctype="multipart/form-data"':'').'>'.$this->security->hiddenFields($action);
    }
    private static function e(string $text): string { return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
