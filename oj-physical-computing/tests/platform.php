<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
if (!function_exists('home_url')) { function home_url(string $path=''): string { return 'https://school.test'.$path; } }

use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder;
use OjPhysicalComputing\Addon\PageHandler;
use OjPhysicalComputing\Addon\Registration;
use OjPhysicalComputing\Addon\RestController;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Support\LearnerCapabilities;
use OjPhysicalComputing\Support\PlatformAccess;
use OjPhysicalComputing\Support\Settings;

final class RuntimeFixture implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1
{
    use \PcCompatiblePublicationRuntime;
    public function __construct(private readonly string $status = 'accepted') {}
    public function snapshot(): AddonRuntimeSnapshotV1 { return new AddonRuntimeSnapshotV1('oj-physical-computing', OJ_PHYSICAL_COMPUTING_VERSION, '>=2.17 <3.0.0', '2.17.1', '^1.16', '1.16.0', $this->status, $this->status === 'accepted' ? '' : 'addon_runtime_unavailable', 'fixture-revision', [], 'fixture-correlation'); }
    public function contexts(): AddonContextGatewayV1 { throw new LogicException('Not used by this addon.'); }
    public function aiTasks(): AddonAiTaskGatewayV1 { throw new LogicException('Not used by this addon.'); }
}
$gateway = new class implements AddonRegistrationGatewayV1 {
    public ?AddonManifestBuilder $builder = null; public string $id = '';
    public function apiVersion(): string { return '1.16.0'; }
    public function register(string $addonId, callable $build): void { $this->id = $addonId; $this->builder = new AddonManifestBuilder(); $build($this->builder); }
};
Registration::build($gateway);
$manifest = $gateway->builder->close();
verify($gateway->id === 'oj-physical-computing' && $manifest->namespace() === 'oj_physical_computing', 'Registration constructs real platform manifest');
verify(count($manifest->capabilities()) === 3 && count($manifest->privacyData()) === 1, 'Capabilities and privacy declarations accepted by real value objects');
verify(count($manifest->consolePages()) === 8 && count($manifest->publicPages()) === 6, 'Independent teacher problem, creation and lesson routes plus both learner routes are registered');
verify($manifest->nativeLearningProviders() === [], 'No microbit provider is registered into core programming problem or class lists');
verify(count($manifest->consoleMenus()) === 1 && count($manifest->publicMenus()) === 4, 'D-011: one teacher sidebar menu; learner problem and lesson menus keep independent destinations');
$consoleMenu = $manifest->consoleMenus()[0];
verify($consoleMenu->key() === 'addon.oj_physical_computing.menu' && $consoleMenu->label() === '피지컬 컴퓨팅' && $consoleMenu->anchor() === 'practice' && $consoleMenu->route() === 'addon.oj_physical_computing.teacher' && $consoleMenu->fallbackForNativeMenu() === null, 'D-011: the teacher menu sits in 실습 and opens the problem hub');
verify(array_map(static fn ($page) => $page->navigationMenuKey(), $manifest->consolePages()) === array_fill(0,8,null) && array_map(static fn ($page) => $page->navigationMenuKey(), $manifest->publicPages()) === array_fill(0,6,null), 'All microbit pages keep their own menu instead of aliasing core problem or class menus');
verify(array_map(static fn ($item) => [$item->label(), $item->route(), $item->menu()], $manifest->consoleLocalNav()) === [
    ['문제', 'addon.oj_physical_computing.teacher', 'addon.oj_physical_computing.menu'], ['수업', 'addon.oj_physical_computing.teacher_lessons', 'addon.oj_physical_computing.menu'],
    ['실습실', 'addon.oj_physical_computing.curriculum_teacher', 'addon.oj_physical_computing.menu'], ['샘플 문제', 'addon.oj_physical_computing.teacher_samples', 'addon.oj_physical_computing.menu'],
    ['평가', 'addon.oj_physical_computing.assessments', 'addon.oj_physical_computing.menu'], ['설정', 'addon.oj_physical_computing.settings', 'addon.oj_physical_computing.menu'],
], 'D-011: platform local nav segments replace the in-body hub tabs; settings is the last segment');
$consolePages=[];foreach($manifest->consolePages() as $definition)$consolePages[$definition->key()]=$definition;
$publicPages=[];foreach($manifest->publicPages() as $definition)$publicPages[$definition->key()]=$definition;
verify($consolePages['addon.oj_physical_computing.teacher']->path()==='/oj-console/addons/oj-physical-computing'&&$consolePages['addon.oj_physical_computing.teacher']->handler() instanceof PageHandler,'Teacher primary destination is the objective problem handler');
verify($publicPages['addon.oj_physical_computing.learn']->path()==='/oj-addons/oj-physical-computing'&&$publicPages['addon.oj_physical_computing.learn']->handler() instanceof PageHandler,'Learner primary destination is the objective problem handler');
verify($consolePages['addon.oj_physical_computing.assessments']->path()==='/oj-console/addons/oj-physical-computing/assessments'&&$publicPages['addon.oj_physical_computing.my_assessments']->path()==='/oj-addons/oj-physical-computing/assessments','Optional rubric assessment keeps independent routes instead of replacing problems');
verify($consolePages['addon.oj_physical_computing.teacher_problems_alias']->path()==='/oj-console/addons/oj-physical-computing/problems'&&$publicPages['addon.oj_physical_computing.practice_alias']->path()==='/oj-addons/oj-physical-computing/practice','Previously shared problem links remain usable aliases');


$accepted = new \CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog();
$accepted->commitAndFreeze([new \CodingPanda\OjPlatform\Kernel\Addon\AddonCatalogEntry('oj-physical-computing', $manifest, 'accepted', '')]);
$nativeAccounts = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider {
    public function current(): \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount { return new \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount(new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(20,'teacher','teacher@example.test','교사'), null); }
};
$nativePermissions = new class implements \CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization {
    public function can(int $userId, string $capability, ?\CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext $context = null): bool { return true; }
    public function canAny(int $userId, array $capabilities): bool { return true; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$nativeUrls = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteUrlProvider {
    public int $calls = 0;
    public function path(string $routeName, array $parameters = []): string { $this->calls++; throw new LogicException('Core lists must not render microbit links.'); }
};
$nativeCatalog = new \CodingPanda\OjPlatform\Kernel\Addon\NativeLearningCatalog($accepted, $nativeAccounts, $nativePermissions, $nativeUrls);
$nativeRequest = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET','/problems',['type'=>'addon.oj_physical_computing.native_learning']);
verify(!$nativeCatalog->hasProviders() && !$nativeCatalog->hasProviders(true) && $nativeCatalog->problemFilters($nativeRequest) === '' && $nativeCatalog->problemFilters($nativeRequest,true) === '', 'Actual accepted microbit catalog adds no filters or providers to standard problem lists');
verify($nativeCatalog->showsProgramming($nativeRequest) && $nativeCatalog->showsProgramming($nativeRequest,true), 'An old microbit type query cannot hide ordinary programming problems after menu separation');
verify($nativeCatalog->problems($nativeRequest) === '' && $nativeCatalog->problems($nativeRequest,true) === '' && $nativeCatalog->classAssignments($nativeRequest,7,false) === '' && $nativeCatalog->classAssignments($nativeRequest,7,true) === '' && $nativeUrls->calls === 0, 'All four core surfaces render no microbit output or links with no registered provider calls');
foreach ($manifest->assetBundles() as $bundle) {
    foreach (array_merge($bundle->styles(), $bundle->scripts()) as $path) { verify(is_file(dirname(__DIR__) . '/' . $path), 'Declared asset exists: ' . $path); }
}
verify($manifest->consolePages()[0]->capability() === 'oj_physical_computing_configure' && $manifest->publicPages()[0]->capability() === 'oj_physical_computing_learn', 'Teacher and learner routes use distinct capabilities');
$testUserId = 20; $testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn') => true];
$request = new WP_REST_Request([], ['X-WP-Nonce' => 'valid-rest']);
verify(RestController::authorize($request, false) instanceof WP_Error, 'REST denied until runtime accepted');
($gateway->builder->onReadyCallback())(new RuntimeFixture());
verify(RestController::authorize($request, false) === true, 'Accepted runtime plus learner capability permits REST');
verify(RestController::authorize($request, true) instanceof WP_Error, 'Learner capability does not permit teacher REST');
$testCapabilities[AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach')] = true;
verify(RestController::authorize($request, true) === true, 'Explicit teacher capability permits management');
$testCapabilities = ['manage_options' => true];
verify(RestController::authorize($request, true) instanceof WP_Error, 'D-012: a WordPress administrator flag alone opens no addon feature');
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_configure') => true];
verify(RestController::authorize($request, true) === true, 'Operator capability permitted with accepted runtime');
Plugin::connect(new RuntimeFixture('disabled'));
verify(RestController::authorize($request, true) instanceof WP_Error, 'Even administrator needs accepted addon runtime');
Plugin::connect(new RuntimeFixture());
verify(RestController::authorize(new WP_REST_Request([], ['X-WP-Nonce' => 'invalid']), true)->get_error_data()['status'] === 403, 'Bad REST nonce denied');
$testUserId = 0;
verify(RestController::authorize($request, false)->get_error_data()['status'] === 401, 'Anonymous REST denied');
$testUserId = 20; $testCapabilities = [];
throws(fn () => (new PlatformAccess())->requireLearner(), DomainException::class, 'Signed-in user without capability denied');
RestController::registerRoutes();
verify(count($testRoutes) === 42, 'All expected REST routes including bounded-history detail, publication review, guarded sample catalog, the D-013 sharing panel, the read-only shared exercise view and same-ID lesson restore registered');
foreach ($testRoutes as [$namespace, $route, $definition]) { verify($namespace === 'oj-physical-computing/v1' && is_callable($definition['permission_callback']), 'Every REST route has an authorization callback'); }
$restoreRoutes = array_values(array_filter($testRoutes, static fn (array $entry): bool => $entry[1] === '/teacher/assignments/(?P<id>\d+)/restore'));
verify(count($restoreRoutes) === 1 && $restoreRoutes[0][2]['methods'] === 'POST' && $restoreRoutes[0][2]['callback'] === [RestController::class, 'restoreAssignment'], 'Same-ID lesson restore has one explicit teacher POST route and its actual restore callback');
$restorePermission = $restoreRoutes[0][2]['permission_callback'];
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn') => true];
verify($restorePermission($request) instanceof WP_Error, 'Learner permission cannot restore a teacher-owned lesson assignment');
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach') => true];
verify($restorePermission($request) === true, 'Accepted teacher runtime and valid REST nonce permit the restore route');
verify($restorePermission(new WP_REST_Request([], ['X-WP-Nonce' => 'invalid']))->get_error_data()['status'] === 403, 'Lesson restore rejects an invalid REST nonce even for a teacher');
$testCapabilities = [];
$pageParameters = new ReflectionMethod(RestController::class, 'page');
verify($pageParameters->invoke(null, new WP_REST_Request()) === [0, 20], 'REST listing defaults to twenty rows and newest cursor');
verify($pageParameters->invoke(null, new WP_REST_Request(['beforeId' => '42', 'limit' => '50'])) === [42, 50], 'REST query strings accept bounded integer cursors and limits');
foreach ([['limit' => '51'], ['limit' => '0'], ['beforeId' => '-1'], ['beforeId' => '9223372036854775808'], ['limit' => ['20']], ['beforeId' => '1 OR 1=1']] as $badPage) {
    throws(fn () => $pageParameters->invoke(null, new WP_REST_Request($badPage)), InvalidArgumentException::class, 'Malformed or unbounded REST page rejected before querying');
}

$testOptions[Settings::OPTION] = ['runnerUrl' => 'http://127.0.0.1:3038', 'runnerToken' => str_repeat('s', 40)];
$pageRequest = new AddonPageRequestV1('addon.oj_physical_computing.learn', 20, [], [], 'ko-KR', 'fixture-correlation');
function plugins_url(string $path,string $file): string { return '/wp-content/plugins/'.basename(dirname($file)).'/'.$path; }
$page = (new PageHandler('student'))->handle($pageRequest);
foreach ([[true,false],[false,false],[true,true],[false,true]] as [$teacher,$curriculum]) {
    $html=(new \OjPhysicalComputing\Assessment\Page($teacher,$curriculum))->handle($pageRequest)->body();
    verify(substr_count($html,'data-ojp-teacher-workspace="compact"') === (int)($teacher&&!$curriculum),'Compact only the teacher assessment; student and native labs retain their layout');
}
verify($page->status() === 200 && $page->layout() === 'wide', 'Page response constructed using real Addon API');
verify(str_contains($page->body(), 'data-oj-physical-computing') && !str_contains($page->body(), str_repeat('s', 40)) && !str_contains($page->body(), '127.0.0.1'), 'Browser bootstrap contains no runner token or private runner URL');
verify(str_contains($page->body(), 'data-microbit-status'), 'Shared loading status is addressable by frontend');
verify(str_contains($page->body(), 'data-microbit-content'), 'Shared content mount is addressable by frontend');
$teacherNavigation = ['addon.oj_physical_computing.teacher'=>'/school/oj-console/addons/oj-physical-computing','addon.oj_physical_computing.teacher_new'=>'/school/oj-console/addons/oj-physical-computing/new','addon.oj_physical_computing.teacher_lessons'=>'/school/oj-console/addons/oj-physical-computing/lessons'];
$create = (new PageHandler('teacher','problems','new'))->handle(new AddonPageRequestV1('addon.oj_physical_computing.teacher_new',20,[],[],'ko-KR','creation-fixture',$teacherNavigation));
preg_match('/data-config="([^"]+)"/', $create->body(), $createMatch); $createConfig = json_decode(html_entity_decode($createMatch[1],ENT_QUOTES,'UTF-8'),true,64,JSON_THROW_ON_ERROR);
verify($create->title() === '피지컬 컴퓨팅 문제 생성' && $createConfig['initialView'] === 'new' && $createConfig['initialSection'] === 'problems', 'The registered creation page explicitly boots a new teacher problem without query parameters');
verify($createConfig['nativeNavigation'] === true && $createConfig['createPageUrl'] === $teacherNavigation['addon.oj_physical_computing.teacher_new'] && $createConfig['problemMenuUrl'] === $teacherNavigation['addon.oj_physical_computing.teacher'] && $createConfig['lessonMenuUrl'] === $teacherNavigation['addon.oj_physical_computing.teacher_lessons'], 'Teacher navigation uses independent registry paths without requiring core problem or class URLs');
verify($manifest->consolePages()[2]->key() === 'addon.oj_physical_computing.teacher_new' && $manifest->consolePages()[2]->capability() === 'oj_physical_computing_teach', 'The creation route keeps the teacher capability instead of using a learner or core write grant');
$learnerNavigation = ['addon.oj_physical_computing.learn'=>'/school/oj-addons/oj-physical-computing/learn','addon.oj_physical_computing.lessons'=>'/school/oj-addons/oj-physical-computing/lessons'];
$learnerLesson = (new PageHandler('student','lessons'))->handle(new AddonPageRequestV1('addon.oj_physical_computing.lessons',20,[],[],'ko-KR','lesson-fixture',$learnerNavigation));
preg_match('/data-config="([^"]+)"/', $learnerLesson->body(), $learnerMatch); $learnerConfig = json_decode(html_entity_decode($learnerMatch[1],ENT_QUOTES,'UTF-8'),true,64,JSON_THROW_ON_ERROR);
verify($learnerConfig['nativeNavigation'] === true && $learnerConfig['lessonMenuUrl'] === $learnerNavigation['addon.oj_physical_computing.lessons'] && $learnerConfig['createPageUrl'] === '' && $learnerConfig['initialView'] === '', 'Learner lesson navigation stays in its own menu and exposes no teacher creation destination');
throws(fn () => new PageHandler('student','problems','new'), InvalidArgumentException::class, 'A learner cannot be bootstrapped into teacher problem creation');
throws(fn () => new PageHandler('teacher','lessons','new'), InvalidArgumentException::class, 'Creation cannot be bootstrapped as a lesson context');
foreach(['teacher','student'] as $mode){
 $sample=(new PageHandler($mode,'problems','samples'))->handle($pageRequest);preg_match('/data-config="([^"]+)"/',$sample->body(),$match);$config=json_decode(html_entity_decode($match[1],ENT_QUOTES,'UTF-8'),true,64,JSON_THROW_ON_ERROR);
 verify($sample->title()==='샘플 문제'&&$config['initialView']==='samples'&&$config['objectiveGrading']===true&&$config['scoreMax']===100,'Sample bootstrap uses the objective problem flow for '.$mode);
 verify(str_ends_with($config['sampleCatalogUrl'],'oj-physical-computing/v1/samples')&&str_ends_with($config['assessmentHubUrl'],'/assessments'),'Sample registry and optional rubric destinations are separated for '.$mode);
}
throws(fn()=>new PageHandler('student','lessons','samples'),InvalidArgumentException::class,'Samples cannot be bootstrapped as a lesson context');


final class RoleFixture
{
    public array $calls = [];
    public function __construct(public array $capabilities = []) {}
    public function add_cap(string $key, bool $grant): void { $this->calls[] = 'add:' . $key; $this->capabilities[$key] = $grant; }
    public function remove_cap(string $key): void { $this->calls[] = 'remove:' . $key; unset($this->capabilities[$key]); }
}
function get_role(string $role): ?RoleFixture { return $GLOBALS['testRole'] ?? null; }
function wp_clear_scheduled_hook(string $hook): void {}
$key = AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn');
verify(!method_exists(LearnerCapabilities::class, 'apply') && !method_exists(LearnerCapabilities::class, 'removeOwnedGrant'), 'D-012: the addon has no automatic learner grant or owned-grant bookkeeping');
$testRole = new RoleFixture([$key => true]);
Plugin::deactivate();
verify($testRole->calls === [] && $testRole->capabilities[$key] === true && !isset($testOptions['oj_physical_computing_owned_learner_cap']), 'D-012: deactivation leaves grants made on the addon permission screen untouched');
$testCapabilities = [];
verify(!PlatformAccess::canConfigure(), 'Without the operator capability settings stay closed');
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_configure') => true];
verify(PlatformAccess::canConfigure() && (new PlatformAccess())->isAdmin(), 'The operator capability is the only administrator check');
echo '[platform] ' . $testChecks . " checks passed (real Addon API classes; WordPress boundary fixtures)\n";
