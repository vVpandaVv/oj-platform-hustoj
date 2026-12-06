<?php
declare(strict_types=1);

require __DIR__ . '/reader-wordpress.php';
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\Component\ColorSchemeChoice;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;
use ReadContents\Library\Addon\AddonRoutes;
use ReadContents\Library\Addon\TopicOverviewPageHandler;
use ReadContents\Library\Addon\TopicPageHandler;
use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\PublicSite\OptionalReadingBlocks;
use ReadContents\Library\Editor\Storage\ContentRepository;

define('READCONTENTS_LIBRARY_VERSION', '3.3.17');
define('READCONTENTS_LIBRARY_URL', 'https://reader-layout.test/plugin/');
define('READCONTENTS_LIBRARY_FILE', dirname(__DIR__) . '/contents-editor.php');
$root = dirname(__DIR__, 2);
$editions = ['python'=>'python-programming-flow-2026-11-14-v1',
    'data'=>'python-data-analysis-flow-2026-11-14-v1', 'pythonNew'=>'python-programming-self-study-v2'];
$packages = $paths = [];
foreach ($editions as $key=>$edition) {
    $paths[$key] = $root . '/_releases/readcontents-library/content/' . $edition . '/' . $edition . '.zip';
    $zip = new ZipArchive();
    readerCheck($zip->open($paths[$key]) === true, 'Released package required: ' . $edition);
    $packages[$key] = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $zip->close();
}
function routingLessons(array $package): array {
    $result = [];
    foreach ($package['tree']['chapters'] as $chapter) foreach ($chapter['sections'] as $section)
        foreach ($section['lessons'] as $lesson) $result[] = $lesson;
    return $result;
}
function routingSeed(array $packages, array $order): array {
    $GLOBALS['readerPosts'] = $GLOBALS['readerMeta'] = $GLOBALS['readerSlugQueries'] = [];
    $GLOBALS['readerSequence'] = 0;
    $GLOBALS['readerCanEdit'] = false;
    $repo = new ContentRepository();
    $service = new ContentPackageService($repo);
    $results = [];
    foreach ($order as $key) $results[$key] = $service->importTopicPackage($packages[$key]);
    foreach ($results as $result) foreach ($result['idMap'] as $id) $repo->updateNode($id, ['status'=>'published']);
    return [$repo, $results];
}
function routingRequest(string $slug, array $query = []): AddonPageRequestV1 {
    return new AddonPageRequestV1('addon.readcontents_library.topic', 7, ['topic_id'=>$slug], $query, 'ko_KR', 'lesson-routing');
}
function routingPage(string $url): object {
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    return (new TopicPageHandler())->handle(routingRequest(basename($parts['path']), $query));
}
function routingArticleId(object $response): ?string {
    return readerDom((string) $response->body())->query('//article[@data-lesson-id]')->item(0)?->getAttribute('data-lesson-id');
}
function routingOverview(string $slug): object {
    return (new TopicOverviewPageHandler())->handle(new AddonPageRequestV1('addon.readcontents_library.topic_overview',7,['topic_slug'=>$slug],[],'ko_KR','lesson-routing'));
}

if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (in_array($path, ['/noop.js','/empty.svg','/favicon.ico'], true)) {
        header('Content-Type: ' . ($path === '/noop.js' ? 'text/javascript' : 'image/svg+xml'));
        if ($path !== '/noop.js') echo '<svg xmlns="http://www.w3.org/2000/svg"/>';
        exit;
    }
    foreach (['/platform/'=>$root . '/oj-integration-rebuild/oj-platform/', '/plugin/'=>dirname(__DIR__) . '/'] as $prefix=>$base) {
        if (!str_starts_with($path, $prefix)) continue;
        $file = realpath($base . substr($path, strlen($prefix)));
        if (!$file || !str_starts_with($file, realpath($base) . DIRECTORY_SEPARATOR) || !is_file($file)) { http_response_code(404); exit; }
        header('Content-Type: ' . (['css'=>'text/css','js'=>'text/javascript','svg'=>'image/svg+xml','woff2'=>'font/woff2','woff'=>'font/woff','ttf'=>'font/ttf'][pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        readfile($file); exit;
    }
    if (str_contains($path, '/assets/')) {
        $asset = substr($path, strpos($path, '/assets/') + 1);
        foreach ($paths as $zipPath) {
            $zip = new ZipArchive(); $zip->open($zipPath); $bytes = $zip->getFromName($asset); $zip->close();
            if ($bytes === false) continue;
            header('Content-Type: ' . (['png'=>'image/png','jpg'=>'image/jpeg','svg'=>'image/svg+xml','webp'=>'image/webp'][pathinfo($asset, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
            echo $bytes; exit;
        }
        http_response_code(404); exit;
    }
    [$repo, $results] = routingSeed($packages, ['data','python','pythonNew']);
    $prefix = '/school' . AddonRoutes::BASE_PATH . '/';
    $response = str_starts_with($path, $prefix . 'topic/') ? routingOverview(substr($path, strlen($prefix . 'topic/')))
        : (str_starts_with($path, $prefix) ? routingPage($_SERVER['REQUEST_URI']) : null);
    if (!$response) { http_response_code(404); exit; }
    $locator = new class implements UiAssetLocator {
        public function stylesheetUrl(): string { return '/platform/resources/ui/css/oj-ui-system.css'; }
        public function scriptUrl(): string { return '/platform/resources/ui/js/oj-ui.js'; }
        public function mathJaxLoaderUrl(): string { return '/noop.js'; }
        public function iconSpriteUrl(): string { return '/empty.svg'; }
        public function faviconUrl(): string { return '/empty.svg'; }
    };
    $styles = '';
    foreach (['readcontents-library.css','editor/public.css','reader-theme.css','reader-layout.css'] as $asset) $styles .= '<link rel="stylesheet" href="/plugin/assets/' . $asset . '">';
    $body = $styles . '<main class="ojp-shell" style="margin:auto;padding:16px"><header>' . ColorSchemeChoice::render() . '</header><span hidden data-ojp-layout="' . esc_attr($response->layout()) . '"></span>' . $response->body() . '</main>';
    $html = (new HtmlDocumentRenderer($locator, '읽기자료'))->render('교재별 레슨 연결 검사', $body, 'ojp-app');
    http_response_code($response->status()); header('Content-Type: text/html; charset=utf-8');
    echo str_replace('https://reader-layout.test', 'http://127.0.0.1:8877', $html);
    exit;
}

$cases = [];
foreach ([['data','python','pythonNew'],['python','data','pythonNew']] as $order) {
    [$repo, $results] = routingSeed($packages, $order);
    $before = serialize([$readerPosts,$readerMeta]);
    $totals = ['lessons'=>0,'overviewLinks'=>0,'outlineLinks'=>0,'siblingLinks'=>0,'legacyChoices'=>0];
    foreach ($packages as $key=>$package) {
        $expectedIds = array_map(fn ($source) => $results[$key]['idMap'][(string) $source['id']], routingLessons($package));
        $overview = readerDom((string) routingOverview($package['tree']['topic']['slug'])->body());
        $links = $overview->query('//ol[contains(@class,"rcis-section-outline__lessons")]//a');
        readerCheck($links->length === count($expectedIds), 'Every overview lesson remains visible');
        foreach ($links as $index=>$link) {
            $page = routingPage($link->getAttribute('href'));
            readerCheck($page->status() === 200 && routingArticleId($page) === $expectedIds[$index], 'Overview selects its own book by ID');
            ++$totals['overviewLinks'];
        }
        $firstPage = null;
        foreach (routingLessons($package) as $source) {
            $lesson = $repo->getNode($results[$key]['idMap'][(string) $source['id']]);
            $page = routingPage(home_url(AddonRoutes::lessonPath($lesson->id, $lesson->slug)));
            readerCheck($page->status() === 200 && routingArticleId($page) === $lesson->id, 'Canonical route selects exact ID');
            readerCheck($repo->getLessonDocument($lesson->id)->plateValue === $package['lessonDocuments'][(string) $source['id']]['plateValue'], 'Manuscript is unchanged');
            $firstPage ??= $page; ++$totals['lessons'];
        }
        $dom = readerDom((string) $firstPage->body());
        foreach ($dom->query('//*[@data-rcis-reader-outline]//a[contains(@class,"rcis-reader__lesson")]') as $link) {
            $page = routingPage($link->getAttribute('href'));
            readerCheck(in_array(routingArticleId($page), $expectedIds, true), 'Outline never crosses books');
            ++$totals['outlineLinks'];
        }
        foreach ($dom->query('//nav[@aria-label="함께 읽을 레슨"]//a') as $link) {
            $page = routingPage($link->getAttribute('href'));
            readerCheck(in_array(routingArticleId($page), $expectedIds, true), 'Siblings never cross books');
            ++$totals['siblingLinks'];
        }
    }
    foreach (array_slice(routingLessons($packages['data']),0,48) as $source) {
        $page = (new TopicPageHandler())->handle(routingRequest($source['slug']));
        $dom = readerDom((string) $page->body());
        readerCheck($page->status() === 200 && routingArticleId($page) === null, 'Ambiguous legacy route is a choice, not a wrong body');
        readerCheck($dom->query('//ul//a[contains(@href,"lesson_id=")]')->length === 2, 'Both published candidates are offered');
        ++$totals['legacyChoices'];
    }
    readerCheck($before === serialize([$readerPosts,$readerMeta]), 'Reading never mutates posts or documents');
    $cases[] = ['order'=>$order,'passed'=>true] + $totals;
}

[$repo,$results] = routingSeed($packages,['data','python','pythonNew']);
$slug = 'chapter-01-lesson-01';
$py = $repo->getNode($results['python']['idMap'][(string) routingLessons($packages['python'])[0]['id']]);
$data = $repo->getNode($results['data']['idMap'][(string) routingLessons($packages['data'])[0]['id']]);
readerCheck($repo->getNodeBySlug($slug) === null && count($repo->getNodesBySlug($slug)) === 2, 'Ambiguous unscoped lookup fails closed');
foreach (['','0','-1','01','1e2','1x','999999999999999999999999999999',[$py->id]] as $invalid) {
    $page = (new TopicPageHandler())->handle(routingRequest($slug,['lesson_id'=>$invalid]));
    readerCheck($page->status() === 404 && routingArticleId($page) === null, 'Invalid explicit ID never falls back to slug');
}
readerCheck((new TopicPageHandler())->handle(routingRequest('different-slug',['lesson_id'=>$py->id]))->status() === 404, 'ID and slug must match');
$inline = static fn (string $url): array => [['type'=>'p','children'=>[['text'=>'앞 '],['type'=>'a','url'=>$url,'children'=>[['text'=>'설명']]],['text'=>' 뒤']]]];
$withoutLink = [['type'=>'p','children'=>[['text'=>'앞 '],['text'=>'설명'],['text'=>' 뒤']]]];
readerCheck(OptionalReadingBlocks::forReader($inline(AddonRoutes::topicPath($slug)),$repo,true) === $withoutLink, 'Ambiguous inline link is unlinked');
$canonical = $inline(AddonRoutes::lessonPath($py->id,$slug));
readerCheck(OptionalReadingBlocks::forReader($canonical,$repo,true) === $canonical, 'Explicit destination remains linked');
readerCheck(OptionalReadingBlocks::forReader($inline(AddonRoutes::topicPath($slug).'?lesson_id[]=4'),$repo,true) === $withoutLink, 'Malformed destination does not bypass visibility');
foreach ([$py,$repo->getNode($py->parentId)] as $hidden) {
    $repo->updateNode($hidden->id,['status'=>'draft']);
    readerCheck(routingPage(home_url(AddonRoutes::lessonPath($py->id,$slug)))->status() === 404, 'Private lesson or ancestor denied by ID');
    readerCheck(OptionalReadingBlocks::forReader($canonical,$repo,true) === $withoutLink, 'Explicit private destination is unlinked');
    $page = (new TopicPageHandler())->handle(routingRequest($slug));
    readerCheck(routingArticleId($page) === $data->id && !str_contains((string)$page->body(),'읽을 레슨 선택'), 'Private alternative is not disclosed');
    $repo->updateNode($hidden->id,['status'=>'published']);
}
$repo->updateNode($py->id,['status'=>'draft']); $readerCanEdit = true;
readerCheck(routingPage(home_url(AddonRoutes::lessonPath($py->id,$slug)))->status() === 200, 'Existing teacher draft preview remains available');
$readerCanEdit = false; $repo->updateNode($py->id,['status'=>'published']);
$unique = $repo->getNode($results['pythonNew']['idMap'][(string)routingLessons($packages['pythonNew'])[0]['id']]);
readerCheck(routingArticleId((new TopicPageHandler())->handle(routingRequest($unique->slug))) === $unique->id, 'Unique legacy address still opens its original lesson');
$alias = $repo->createNode(['type'=>'lesson','title'=>'Not a topic','slug'=>'python-beginner','parentId'=>$py->parentId,'status'=>'published']);
readerCheck(routingOverview('python-beginner')->status() === 200, 'Topic lookup ignores a colliding lesson slug');
readerCheck((new TopicPageHandler())->handle(routingRequest('python-beginner',['lesson_id'=>$results['python']['topic']['id']]))->status() === 404, 'A topic ID cannot be used as a lesson');
$repo->updateNode($py->id,['title'=>'<img src=x onerror=alert(1)> & "Python"']);
$choiceHtml = (string)(new TopicPageHandler())->handle(routingRequest($slug))->body();
$choices = readerDom($choiceHtml);
readerCheck($choices->query('//img|//script|//*[@onerror]')->length === 0 && str_contains($choiceHtml,'&amp; &quot;Python&quot;'), 'Choice titles are sanitized and escaped, not executable markup');
$report = ['passed'=>true,'pluginVersion'=>READCONTENTS_LIBRARY_VERSION,'cases'=>$cases,'invalidAndPrivateDestinations'=>true,
    'scope'=>'Released manifests imported through production importer/repository; handlers and renderers executed with memory-only WordPress I/O. No production database or manuscript changes. Browser validation is separate.'];
if (in_array('--report',$argv,true)) {
    $out = $root . '/_notes/verification/readcontents-routing-fix-2026-11-19';
    if (!is_dir($out)) mkdir($out,0777,true);
    file_put_contents($out . '/routing-check.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
