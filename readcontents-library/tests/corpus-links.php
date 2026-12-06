<?php
declare(strict_types=1);

require __DIR__ . '/reader-wordpress.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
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
$out = $root . '/_notes/verification/readcontents-all-books-2026-11-19';
$inventory = json_decode(file_get_contents($out . '/inventory.json'), true, 512, JSON_THROW_ON_ERROR);
$books = $packages = [];
foreach ($inventory['books'] as $book) {
    $books[$book['id']] = $book;
    if (str_ends_with($book['path'], '.zip')) {
        $zip = new ZipArchive();
        readerCheck($zip->open($book['path']) === true, 'Package opens: ' . $book['id']);
        $packages[$book['id']] = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $zip->close();
    } else {
        $packages[$book['id']] = json_decode(file_get_contents($book['path']), true, 512, JSON_THROW_ON_ERROR);
    }
}

function corpusPage(string $url): object {
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    return (new TopicPageHandler())->handle(new AddonPageRequestV1('addon.readcontents_library.topic', 7,
        ['topic_id'=>rawurldecode(basename($parts['path']))], $query, 'ko_KR', 'corpus-link-audit'));
}
function corpusArticle(object $page): ?string {
    return readerDom((string)$page->body())->query('//article[@data-lesson-id]')->item(0)?->getAttribute('data-lesson-id');
}
function corpusLinks(array $nodes): array {
    $links = [];
    foreach ($nodes as $node) {
        if (!is_array($node)) continue;
        if (in_array($node['type'] ?? null, ['a','link'], true)) $links[] = $node['url'] ?? $node['href'] ?? '';
        array_push($links, ...corpusLinks($node['children'] ?? []));
    }
    return $links;
}
function corpusDestination(string $url): ?string {
    $parts = parse_url($url);
    if (!is_array($parts)) return null;
    $path = $parts['path'] ?? '';
    $needle = AddonRoutes::BASE_PATH . '/';
    $at = strpos($path, $needle);
    return $at === false ? null : substr($path, $at + strlen($needle));
}
function corpusScenario(string $name, array $keys, array $books, array $packages): array {
    $GLOBALS['readerPosts'] = $GLOBALS['readerMeta'] = $GLOBALS['readerSlugQueries'] = [];
    $GLOBALS['readerSequence'] = 0;
    $repo = new ContentRepository();
    $service = new ContentPackageService($repo);
    $imports = $expected = $bySlug = $all = [];
    foreach ($keys as $key) {
        $imports[$key] = $service->importTopicPackage($packages[$key]);
        foreach ($imports[$key]['idMap'] as $id) $repo->updateNode($id, ['status'=>'published']);
        foreach ($books[$key]['lessons'] as $lesson) {
            $id = $imports[$key]['idMap'][$lesson['id']];
            $expected[$key][] = $id;
            $all[$id] = ['book'=>$key, 'source'=>$lesson['id'], 'slug'=>$lesson['slug'], 'title'=>$lesson['title']];
            $bySlug[$lesson['slug']][] = $id;
        }
    }
    $before = hash('sha256', serialize([$GLOBALS['readerPosts'], $GLOBALS['readerMeta']]));
    $resolved = $counts = $details = $collisions = [];
    $errors = [];
    foreach ($keys as $key) {
        $counts[$key] = ['lessons'=>0,'overviewLinks'=>0,'outlineLinkOccurrences'=>0,'siblingLinkOccurrences'=>0,
            'bodyLessonLinks'=>0,'bodyResolved'=>0,'bodyHidden'=>0,'bodyWrong'=>0,'legacyChoices'=>0];
        $topic = $repo->getNode($imports[$key]['topic']['id']);
        $overview = (new TopicOverviewPageHandler())->handle(new AddonPageRequestV1('addon.readcontents_library.topic_overview',7,
            ['topic_slug'=>$topic->slug],[], 'ko_KR', 'corpus-link-audit'));
        $toc = readerDom((string)$overview->body())->query('//ol[contains(@class,"rcis-section-outline__lessons")]//a');
        readerCheck($overview->status() === 200 && $toc->length === count($expected[$key]), 'TOC count: ' . $key);
        $verify = static function (DOMNode $link, string $id, string $kind) use (&$resolved, $all, $key): void {
            $url = $link->getAttribute('href');
            if (!isset($resolved[$url])) {
                $page = corpusPage($url);
                $resolved[$url] = [$page->status(), corpusArticle($page)];
            }
            readerCheck($resolved[$url] === [200,$id], $kind . ' exact destination: ' . $key . ' ' . $url);
            readerCheck(trim($link->textContent) === $all[$id]['title'], $kind . ' label matches target title: ' . $key);
        };
        foreach ($toc as $index=>$link) {
            $verify($link, $expected[$key][$index], 'Overview');
            ++$counts[$key]['overviewLinks'];
        }
        foreach ($expected[$key] as $id) {
            $source = $all[$id];
            $node = $repo->getNode($id);
            $url = home_url(AddonRoutes::lessonPath($id,$node->slug));
            $page = corpusPage($url);
            readerCheck($page->status() === 200 && corpusArticle($page) === $id, 'Body ID: ' . $url);
            $resolved[$url] = [200,$id];
            ++$counts[$key]['lessons'];
            $blocks = $repo->getLessonDocument($id)->plateValue;
            readerCheck($blocks === $packages[$key]['lessonDocuments'][$source['source']]['plateValue'], 'Source manuscript unchanged: ' . $key);
            $dom = readerDom((string)$page->body());
            $outline = $dom->query('//*[@data-rcis-reader-outline]//a[contains(@class,"rcis-reader__lesson")]');
            readerCheck($outline->length === count($expected[$key]), 'Every outline is complete: ' . $key);
            foreach ($outline as $index=>$link) {
                $verify($link,$expected[$key][$index],'Outline');
                ++$counts[$key]['outlineLinkOccurrences'];
            }
            $siblings = array_values(array_filter($expected[$key], static fn($other) => $other !== $id && $repo->getNode($other)->parentId === $node->parentId));
            $siblingLinks = $dom->query('//nav[@aria-label="함께 읽을 레슨"]//a');
            readerCheck($siblingLinks->length === count($siblings), 'Siblings stay within same section: ' . $key);
            foreach ($siblingLinks as $index=>$link) {
                $verify($link,$siblings[$index],'Sibling');
                ++$counts[$key]['siblingLinkOccurrences'];
            }
            $filtered = OptionalReadingBlocks::forReader($blocks,$repo,true);
            $remaining = array_count_values(corpusLinks($filtered));
            foreach (corpusLinks($blocks) as $link) {
                $slug = corpusDestination($link);
                if ($slug === null) continue;
                ++$counts[$key]['bodyLessonLinks'];
                $targets = $bySlug[$slug] ?? [];
                $kept = ($remaining[$link] ?? 0) > 0;
                if ($kept) --$remaining[$link];
                $detail = ['book'=>$key,'sourceSlug'=>$source['slug'],'labelSource'=>$source['title'],'url'=>$link,
                    'targetIds'=>$targets,'visible'=>$kept];
                if ($kept) {
                    $targetPage = corpusPage($link);
                    $actual = corpusArticle($targetPage);
                    $ok = $targetPage->status() === 200 && $actual !== null && in_array($actual,$targets,true);
                    if ($ok) ++$counts[$key]['bodyResolved']; else {
                        ++$counts[$key]['bodyWrong']; $errors[] = $detail;
                    }
                    $detail['actualId'] = $actual;
                    $detail['status'] = $targetPage->status();
                } else ++$counts[$key]['bodyHidden'];
                $details[] = $detail;
            }
        }
        fwrite(STDERR, $name . ': ' . $key . ' ' . $counts[$key]['lessons'] . " lessons checked\n");
    }
    foreach ($bySlug as $slug=>$ids) {
        if (count($ids) < 2) continue;
        $page = corpusPage(AddonRoutes::topicPath($slug));
        $dom = readerDom((string)$page->body());
        readerCheck($page->status() === 200 && corpusArticle($page) === null, 'Ambiguous legacy URL never opens arbitrary body');
        $links = $dom->query('//ul[contains(@class,"rcis-lesson-choices")]//a');
        readerCheck($links->length === count($ids), 'Ambiguous route lists exact published candidates');
        foreach ($links as $link) {
            $actual = corpusArticle(corpusPage($link->getAttribute('href')));
            readerCheck(in_array($actual,$ids,true), 'Legacy choice opens selected candidate');
        }
        foreach ($ids as $id) ++$counts[$all[$id]['book']]['legacyChoices'];
        $collisions[] = ['slug'=>$slug,'targets'=>array_map(static fn($id) => $all[$id],$ids)];
    }
    readerCheck($before === hash('sha256',serialize([$GLOBALS['readerPosts'],$GLOBALS['readerMeta']])), 'Read audit never changes content or posts');
    return ['name'=>$name,'order'=>$keys,'passed'=>!$errors,'books'=>$counts,'collisions'=>$collisions,'bodyLinks'=>$details,'errors'=>$errors,
        'uniqueDestinationRequests'=>count($resolved),'manuscriptsUnchanged'=>true];
}

if (defined('CORPUS_HELPERS_ONLY')) return;

$primary = array_keys(array_filter($books,static fn($b) => $b['role'] === 'primary'));
$allKeys = array_keys($books);
$report = ['pluginVersion'=>READCONTENTS_LIBRARY_VERSION,
    'scope'=>'All catalog primary textbooks + draft + six optional network reading editions + historical Python. Production importer, repository, handlers, renderers; memory-only WordPress I/O, all public fixture. No production-site DB access.',
    'navigation'=>'No dedicated previous/next UI exists. Every same-section sibling link and every TOC/outline occurrence is checked in source order.',
    'cases'=>[]];
$report['cases'][] = corpusScenario('primary', $primary,$books,$packages);
$report['cases'][] = corpusScenario('all-installed', $allKeys,$books,$packages);
if (in_array('--reverse',$argv,true)) $report['cases'][] = corpusScenario('all-reverse',array_reverse($allKeys),$books,$packages);
$report['passed'] = !in_array(false,array_column($report['cases'],'passed'),true);
file_put_contents($out . '/links.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$report['passed'],'cases'=>array_map(static fn($c) => ['name'=>$c['name'],'books'=>count($c['books']),
    'lessons'=>array_sum(array_column($c['books'],'lessons')),'collidingSlugs'=>count($c['collisions']),
    'bodyLinks'=>count($c['bodyLinks']),'hiddenBodyLinks'=>array_sum(array_column($c['books'],'bodyHidden')),
    'errors'=>$c['errors']],$report['cases'])],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
exit($report['passed'] ? 0 : 1);
