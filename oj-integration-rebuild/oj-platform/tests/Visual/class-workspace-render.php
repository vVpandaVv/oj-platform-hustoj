<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RegistrationPolicyProvider;
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Contract\{ProblemAccessContext, SubmissionCodePolicy, SubmissionProblem, SubmissionProblemProvider};
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider;
use CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SiteBrandingProvider, SiteFooterProvider};
use CodingPanda\OjPlatform\Ui\Infrastructure\WordPress\WordPressUiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;

if (PHP_SAPI !== 'cli') { exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/src/Kernel/Autoloader.php';
Autoloader::register($root);
function plugins_url(string $path, string $plugin): string { return '/' . $path; }
$workspaceTestProblems = new class implements SubmissionProblemProvider {
    public function findVisibleMany(int $userId, array $problemIds, ?ProblemAccessContext $context = null): array {
        $found = [];
        foreach ($problemIds as $id) {
            if ($context?->classId() === 205 && $id === 301) {
                $found[$id] = new SubmissionProblem($id, '입출력과 조건 분기');
            }
        }
        return $found;
    }
    public function findVisible(int $userId, int $problemId, ?ProblemAccessContext $context = null): ?SubmissionProblem {
        return $this->findVisibleMany($userId, [$problemId], $context)[$problemId] ?? null;
    }
    public function listVisible(string $keyword = '', int $limit = 100): array { return []; }
    public function codePolicy(int $userId, int $problemId, ?ProblemAccessContext $context = null): SubmissionCodePolicy { throw new LogicException(); }
};
ob_start();
require dirname(__DIR__) . '/Fixtures/class-workspace-ui.php';
ob_end_clean();
$ui->groupNames = [101 => '한빛중 2학년 가반', 103 => '한빛중 2학년 나반'];
$catalog->labels = ['studio'=>'활동 실습실','other'=>'함께 읽기','third'=>'공동 프로젝트 · '.str_repeat('IntegratedLab',4)];
$catalog->overrides = [
    'r1'=>['title'=>'온도 센서 데이터 해석 · '.str_repeat('SensorReadings', 8), 'context'=>'환경 관측 / 3장', 'due_at'=>'2026-12-04 17:00:00'],
    'r2'=>['title'=>'나반 전용 실험 기록', 'context'=>'환경 관측 / 4장'],
    'generic'=>['title'=>'공통 관찰 일지', 'kind'=>'읽기 자료', 'context'=>'자료 해석 / 2장'],
    'wrong-ref'=>['group_id'=>102],
];
if (getenv('OJ_CLASS_BLOCK_DOM')) {
    foreach (['r1'=>'레슨','r2'=>'장','generic'=>'주제'] as $ref=>$kind) {
        $catalog->byProvider['other'][$ref]=['kind'=>$kind,'context'=>$kind==='레슨'?'교재 / 관측 / 자료':($kind==='장'?'교재':''),
            'title'=>['r1'=>'표 읽기','r2'=>'관측','generic'=>'교재'][$ref],'group_id'=>0];
        $catalog->byProvider['third'][$ref]=['kind'=>'활동지','group_id'=>$ref==='r2'?103:101];
    }
}
$pdo->prepare('UPDATE classes SET name=? WHERE id=205')->execute(['피지컬 컴퓨팅 · '.str_repeat('프로젝트실습', 12)]);
$pdo->exec("UPDATE class_problem_links SET available_from='2026-11-01 09:00:00',available_until='2026-12-15 18:00:00' WHERE problem_id=301");
$docs = new HtmlDocumentRenderer(new WordPressUiAssetLocator(PluginEnvironment::fromPluginFile($root.'/oj-platform.php','test','6.6','8.1')));
$site = new class implements AccountLinkProvider, SiteBrandingProvider, SiteFooterProvider, RegistrationPolicyProvider {
    public function logoutUrl(string $redirectPath = '/login'): string { return '/logout'; }
    public function logoutFields(): string { return ''; }
    public function serviceName(): string { return 'OJ Platform'; }
    public function shortDescription(): string { return ''; }
    public function supportLine(): string { return ''; }
    public function copyrightNotice(): string { return ''; }
    public function administratorEmail(): string { return ''; }
    public function footerLinks(): array { return []; }
    public function current(): RegistrationPolicy { return RegistrationPolicy::defaults(); }
};
$console = new ConsoleShell($docs,$site,$site);
$public = new PublicShell($docs,$site,$site,$site,$site);
while (($line = fgets(STDIN)) !== false) {
    $request = json_decode($line,true,8,JSON_THROW_ON_ERROR);
    $path = parse_url($request['url'],PHP_URL_PATH);
    parse_str(parse_url($request['url'],PHP_URL_QUERY) ?? '', $query);
    if ($path === '/oj-console/classes/205/edit') {
        $ui->user=3;
        $content=$edit->handle($route('console.classes.edit','console',205),new HttpRequest('GET',$path,$query))->body();
        $result=['body'=>isset($query['class_picker']) ? $content :
            $console->render('수업 설정',$content,'classes.index',$ui->current()->identity(),[])];
    } elseif ($path === '/classes/205') {
        $content=$view(5,205,$query);
        $result=['body'=>$public->authenticated('수업',$content,$ui->current()->identity(),[],false,$path)];
    } elseif ($path === '/action' && isset($request['body'])) {
        $ui->user=3;
        parse_str($request['body'],$form);
        $message=$post->handle(new HttpRequest('POST',$path,[],$form))->body();
        if (!in_array($message,['classes.workspace_saved','classes.saved'],true)) { throw new RuntimeException('Form save failed: '.$message); }
        $result=['location'=>$ui->redirectPath];
    } else { throw new RuntimeException('Unexpected fixture path: '.$path); }
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
}
