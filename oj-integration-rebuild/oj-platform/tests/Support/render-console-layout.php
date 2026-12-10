<?php
declare(strict_types=1);

// Real console page HTML from the existing isolated regressions, wrapped in the production console shell.
// Used by tests/Browser/console-layout.cjs to check the shared desktop layout rules.
// Usage: php render-console-layout.php <unit-test-name|backup-pages>
$base = dirname(__DIR__, 2);
require_once $base.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
$load = static function(string $file):array { ob_start(); try { require $file; return get_defined_vars(); } finally { ob_end_clean(); } };
$bodies = static function(array $vars):array {
    $out = [];
    $walk = static function(mixed $value) use (&$walk,&$out):void {
        if ($value instanceof \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse) { $value = $value->body(); }
        if (is_string($value) && str_contains($value,'<h1') && !str_contains($value,'<html') && !str_contains($value,'$this->') && !str_contains($value,'<?php') && strlen($value) < 400000) { $out[md5($value)] = $value; return; }
        if (is_array($value)) { foreach ($value as $item) { $walk($item); } }
    };
    foreach ($vars as $value) { $walk($value); }
    return array_values($out);
};
$consoleFixture = $load($base.'/tests/Unit/console-shell.php');
$home = $load($base.'/tests/Unit/home-dashboard-view.php');
$assets = new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator {
    public function stylesheetUrl():string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl():string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl():string { return 'data:text/javascript,'; }
    public function iconSpriteUrl():string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl():string { return '/resources/ui/icons/favicon.svg'; }
};
$console = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets,'OJ 학습 공간'),$consoleFixture['links'],$consoleFixture['branding']);
$source = $argv[1] ?? 'login-security';
$contents = [];
if ($source === 'backup-pages') {
    $urls = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider { public function actionUrl():string { return '/wp-admin/admin-post.php'; } public function ajaxUrl():string { return '/wp-admin/admin-ajax.php'; } };
    $security = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity { public function hiddenFields(string $k):string { return '<input type="hidden" name="action" value="'.$k.'">'; } public function verify(string $k,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $r):bool { return true; } };
    $plugin = new class implements \CodingPanda\OjPlatform\Modules\Migration\Contract\PluginBackups {
        public function available():bool { return true; } public function allowed():bool { return true; }
        public function choices():array { return ['oj-platform'=>['label'=>'OJ Platform','limits'=>'수업·문제·제출 기록. 원본 업로드 파일 제외.'],'readcontents-library'=>['label'=>'읽기자료','limits'=>'교재·장·주제 글과 메타데이터.','post_types'=>['x']],'oj-code-lab'=>['label'=>'코드랩','limits'=>'프로젝트·데이터셋 목록.','tables'=>['x']]]; }
        public function download(array $plugins):string { return ''; } public function recover(string $file,int $actor,?string $confirmation):array { return []; }
    };
    $contents[] = (new \CodingPanda\OjPlatform\Modules\Migration\Presentation\Console\BackupPanel($plugin,$urls,$security,static fn():array=>['message'=>'백업 도구가 설치되어 있지 않습니다.','backup_url'=>null,'setup_url'=>'/wp-admin/plugin-install.php']))->home();
    $scoped = new class implements \CodingPanda\OjPlatform\Modules\Migration\Contract\ScopedBackups,\CodingPanda\OjPlatform\Modules\Migration\Contract\ScopedBackupRestores {
        public function choices(int $a):array { return ['scopes'=>[['mode'=>'own','label'=>'내 자료'],['mode'=>'school','school'=>1,'label'=>'OO고 자료'],['mode'=>'global','label'=>'사이트 전체']],'plugins'=>['oj-platform'=>['label'=>'OJ Platform','ownAllowed'=>true],'readcontents-library'=>['label'=>'읽기자료','ownAllowed'=>true],'oj-ai-dashboard'=>['label'=>'AI 활동지','ownAllowed'=>false]]]; }
        public function download(int $a,string $m,?int $s,array $p,bool $e=true):array { return []; }
        public function restoreAllowed(int $a):bool { return true; } public function restoreChunkBytes():int { return 8388608; }
        public function receiveRestoreUpload(int $a,string $u,int $o,int $t,string $p):array { return []; }
        public function previewRestore(int $a,string $u):array { return []; } public function applyRestore(int $a,string $u,string $t):array { return []; } public function discardRestore(int $a,string $u):void {}
    };
    $accounts = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider { public function current():\CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount { return new \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount(new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(1,'admin','admin@example.test','관리자'),null); } };
    $capture = new class implements \CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder { public string $html=''; public function respond(string $title,string $content,string $currentMenu,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request,int $status=200):\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse { $this->html=$content; return \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($content,$status); } };
    $page = new \CodingPanda\OjPlatform\Modules\Migration\Presentation\Console\ScopedBackupPage($scoped,$accounts,$urls,$security,$capture,$scoped,'/resources/features/scoped-backup/restore-upload.js');
    $page->handle(new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch(new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition('console.backups',new \CodingPanda\OjPlatform\Kernel\Module\ModuleId('migration'),'migration','/oj-console/backups',\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteArea::Console,['GET'],\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\AuthenticationRequirement::Authenticated,'html'),[]),new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET','/oj-console/backups'));
    $contents[] = $capture->html;
    $summary = ['tables'=>[['addon'=>'readcontents-library','part'=>'readcontents-library:posts','table'=>'wp_posts','insert'=>2,'update'=>5,'unchanged'=>120]],'skipped'=>[['part'=>'classes','table'=>'classes','rows'=>3,'reason'=>'OJ Platform 핵심 자료·채점 원문은 이 복구에서 다루지 않습니다.']],'totals'=>['insert'=>2,'update'=>5,'unchanged'=>120],'digest'=>'x','backup'=>['createdAt'=>'2026-12-08T01:00:00+00:00','mode'=>'global','plugins'=>[]]];
    $contents[] = $page->restorePreview(['uploadId'=>str_repeat('a',32),'token'=>'1.'.str_repeat('b',64),'expires'=>time()+1800,'summary'=>$summary]);
} else {
    $file = $base.'/tests/Unit/'.$source.'.php';
    if (is_file($file)) { $contents = $bodies($load($file)); }
}
$pages = []; $titles = [];
foreach ($contents as $i => $html) {
    preg_match('/<h1[^>]*>(.*?)<\/h1>/su',$html,$m); $title = trim(strip_tags($m[1] ?? ''));
    if ($title === '' || isset($titles[$title])) { continue; }
    $titles[$title] = true;
    $pages[$source.'-'.$i] = str_replace('href="/lucide.svg#','href="/resources/ui/icons/lucide.svg#',$console->render($title,$html,'dashboard',$home['identity'],$consoleFixture['menu']));
}
echo 'OJ_CONSOLE_LAYOUT:'.json_encode($pages,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
