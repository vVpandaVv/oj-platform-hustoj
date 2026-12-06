<?php
declare(strict_types=1);

// Production renderers and production assets, with isolated synthetic data from the existing regressions.
$base = dirname(__DIR__, 2);
require_once $base.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
$load = static function(string $file):array { ob_start(); try { require $file; return get_defined_vars(); } finally { ob_end_clean(); } };
$consoleFixture = $load($base.'/tests/Unit/console-shell.php');
$home = $load($base.'/tests/Unit/home-dashboard-view.php');
$problem = $load($base.'/tests/Unit/problem-detail-view.php');
$quiz = $load($base.'/tests/Support/render-quiz-editor.php');
$classes = $load($base.'/tests/Unit/class-management.php');
$assets = new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator {
    public function stylesheetUrl():string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl():string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl():string { return 'data:text/javascript,'; }
    public function iconSpriteUrl():string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl():string { return '/resources/ui/icons/favicon.svg'; }
};
$documents = new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets,'OJ 학습 공간');
$console = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell($documents,$consoleFixture['links'],$consoleFixture['branding']);
$registration = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\RegistrationPolicyProvider {
    public function current():\CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy { return \CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy::defaults(); }
};
$footer = new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\SiteFooterProvider {
    public function copyrightNotice():string { return 'OJ 학습 공간'; }
    public function administratorEmail():string { return ''; }
    public function footerLinks():array { return []; }
};
$public = new \CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell($documents,$consoleFixture['links'],$registration,$consoleFixture['branding'],$footer);
$menus = [];
foreach (['home'=>['홈','/'],'problems'=>['문제','/problems'],'classes'=>['내 수업','/classes'],'dashboard'=>['내 학습','/dashboard']] as $key=>[$label,$url]) {
    $menus[] = new \CodingPanda\OjPlatform\Modules\PublicUi\Navigation\PublicMenuItem($key,$label,$url);
}
$editor = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\ProblemEditForm(
    $problem['topics'],$problem['actionUrls'],$problem['security'],new \CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml($problem['topics']),new \CodingPanda\OjPlatform\Shared\Judge\JudgeLanguageCatalog());
$pages = [
    'console-home'=>$console->render('대시보드',$home['dashboardHtml'],'dashboard',$home['identity'],$consoleFixture['menu']),
    'learner-home'=>$public->authenticated('홈',$home['homeHtml'],$home['identity'],$menus,true,'/'),
    'problem'=>$public->authenticated('문제',$problem['html'],$home['identity'],$menus,true,'/problems/1024'),
    'problem-editor'=>$console->render('문제 수정','<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>문제 수정</h1></div></header>'.$editor->render($problem['problem'],$problem['metadata'],1024),'problems.index',$home['identity'],$consoleFixture['menu']),
    'quiz-editor'=>$console->render('퀴즈 제작','<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>퀴즈 제작</h1></div></header>'.$quiz['quizEditorFixtures']['edit'],'problems.index',$home['identity'],$consoleFixture['menu']),
];
foreach ($classes['classScreens'] as $key=>$content) {
    $pages['class-'.$key] = $console->render('수업 관리',$content,'classes.index',$home['identity'],$consoleFixture['menu']);
}
$pages['class-progress'] = $console->render('수업 학습 현황','<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>수업 학습 현황</h1></div></header>'.$classes['progressHtml'],'classes.index',$home['identity'],$consoleFixture['menu']);
$responder = new class($public) implements \CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder {
    public function __construct(private readonly \CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell $shell) {}
    public function guest(string $title,string $content,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request,int $status=200):\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse {
        return \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($this->shell->guest($title,$content),$status);
    }
    public function authenticated(string $title,string $content,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request,int $status=200):\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse { return $this->guest($title,$content,$request,$status); }
};
$login = new \CodingPanda\OjPlatform\Modules\Auth\Presentation\Route\LoginPageHandler($responder,$problem['actionUrls'],$problem['security'],$registration);
$loginRoute = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch(\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition::fromArray([
    'name'=>'auth.login','path'=>'/login','owner_module'=>'auth','feature_key'=>'auth','area'=>'public','methods'=>['GET'],'authentication'=>'anonymous','response_type'=>'html']),[]);
foreach (['login'=>'','password-recovery'=>'forgot','password-reset'=>'reset','account-transition'=>'transition'] as $name=>$mode) {
    $pages[$name] = $login->handle($loginRoute,new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET','/login',['mode'=>$mode,'login'=>'learner','key'=>'fixture-only','transition'=>'fixture-only']))->body();
}
$process = proc_open([PHP_BINARY,$base.'/tests/Support/render-class-grading.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$base);
if (!is_resource($process)) { throw new RuntimeException('Cannot render native grading fixture.'); }
fclose($pipes[0]);$rendered=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
if (proc_close($process)!==0) { throw new RuntimeException($error); }
$marker=strpos($rendered,'OJ_CLASS_FIXTURE:');
if ($marker===false) { throw new RuntimeException('Missing native grading fixture.'); }
foreach (json_decode(substr($rendered,$marker+17),true,512,JSON_THROW_ON_ERROR) as $key=>$content) {
    $pages['class-'.$key] = $console->render('수업 평가','<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>수업 평가</h1></div></header>'.$content,'classes.index',$home['identity'],$consoleFixture['menu']);
}
foreach ($pages as &$html) { $html = str_replace('href="/lucide.svg#','href="/resources/ui/icons/lucide.svg#',$html); } unset($html);
echo 'OJ_UI_FIXTURE:'.json_encode($pages,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
