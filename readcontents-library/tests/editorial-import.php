<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use ReadContents\Library\Addon\AddonRoutes;
use ReadContents\Library\Addon\TopicOverviewPageHandler;
use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\Storage\ContentRepository;

define('CORPUS_HELPERS_ONLY',true);
require __DIR__.'/corpus-links.php';
$revisionRoot=getenv('READCONTENTS_EDITORIAL_ROOT') ?: $root.'/_notes/verification/readcontents-editorial-2026-11-19';
$plan=json_decode(file_get_contents($revisionRoot.'/publication-plan.json'),true,512,JSON_THROW_ON_ERROR);
$staged=[];
foreach ($plan['books'] as $entry) $staged[$entry['id']]=json_decode(file_get_contents($entry['stage'].'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
$cases=[];
foreach (['fresh','upgrade-with-explicit-archive'] as $scenario) {
    $GLOBALS['readerPosts']=$GLOBALS['readerMeta']=$GLOBALS['readerSlugQueries']=[];
    $GLOBALS['readerSequence']=0;
    $repo=new ContentRepository();$service=new ContentPackageService($repo);$oldResults=[];
    if ($scenario!=='fresh') {
        foreach ($packages as $key=>$package) $oldResults[$key]=$service->importTopicPackage($package);
        foreach ($oldResults as $result) foreach ($result['idMap'] as $id) $repo->updateNode($id,['status'=>'published']);
        $retired=array_merge(['ai-future-assessment','network-tcpip-foundations'],$plan['retired']??[]);
        foreach ($retired as $key) if (isset($oldResults[$key])) $repo->updateNode($oldResults[$key]['topic']['id'],['status'=>'archived']);
        $basic=iterator_to_array((function() use ($packages) {
            foreach ($packages['python-basic-book']['tree']['chapters'] as $c) foreach($c['sections'] as $s) foreach($s['lessons'] as $l) yield $l;
        })());
        foreach ($basic as $node) if (($node['metadata']['role']??'')==='teacher-guide') $repo->updateNode($oldResults['python-basic-book']['idMap'][(string)$node['id']],['status'=>'archived']);
    }
    $results=[];
    foreach ($staged as $key=>$package) {
        $results[$key]=$service->importTopicPackage($package,['lessonConflictPolicy'=>'replace','updateContainerTitles'=>true]);
        foreach ($results[$key]['idMap'] as $id) $repo->updateNode($id,['status'=>'published']);
    }
    $before=hash('sha256',serialize([$GLOBALS['readerPosts'],$GLOBALS['readerMeta']]));
    $perBook=[];
    foreach ($staged as $key=>$package) {
        $expected=[];$titles=[];
        foreach ($package['tree']['chapters'] as $chapter) foreach($chapter['sections'] as $section) foreach($section['lessons'] as $node) {
            $id=$results[$key]['idMap'][(string)$node['id']];$expected[]=$id;$titles[$id]=$node['title'];
        }
        $overview=(new TopicOverviewPageHandler())->handle(new AddonPageRequestV1('addon.readcontents_library.topic_overview',7,
            ['topic_slug'=>$package['tree']['topic']['slug']],[],'ko_KR','editorial-import'));
        $toc=readerDom((string)$overview->body())->query('//ol[contains(@class,"rcis-section-outline__lessons")]//a');
        readerCheck($overview->status()===200 && $toc->length===count($expected),'Exact public TOC: '.$key);
        $totals=['lessons'=>0,'tocLinks'=>0,'outlineOccurrences'=>0,'siblingOccurrences'=>0,'bodyReadingLinks'=>0];
        foreach ($toc as $index=>$link) {
            parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY)??'',$q);
            readerCheck(($q['lesson_id']??null)===$expected[$index] && trim($link->textContent)===$titles[$expected[$index]],'TOC ID/title/order: '.$key);
            ++$totals['tocLinks'];
        }
        foreach ($package['lessonDocuments'] as $sourceId=>$document) {
            $id=$results[$key]['idMap'][(string)$sourceId];$node=$repo->getNode($id);
            readerCheck($repo->getLessonDocument($id)->plateValue===$document['plateValue'],'Exact compiled manuscript: '.$key.'/'.$sourceId);
            $page=corpusPage(home_url(AddonRoutes::lessonPath($id,$node->slug)));
            readerCheck($page->status()===200 && corpusArticle($page)===$id,'Exact canonical lesson: '.$key.'/'.$sourceId);
            $dom=readerDom((string)$page->body());
            $outline=$dom->query('//*[@data-rcis-reader-outline]//a[contains(@class,"rcis-reader__lesson")]');
            readerCheck($outline->length===count($expected),'Complete outline: '.$key);
            foreach ($outline as $index=>$link) {
                parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY)??'',$q);
                readerCheck(($q['lesson_id']??null)===$expected[$index] && trim($link->textContent)===$titles[$expected[$index]],'Outline ID/title/order: '.$key);
                ++$totals['outlineOccurrences'];
            }
            foreach ($dom->query('//nav[@aria-label="함께 읽을 레슨"]//a') as $link) {
                parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY)??'',$q);
                $target=$repo->getNode($q['lesson_id']??'');
                readerCheck($target && $target->parentId===$node->parentId && $target->title===trim($link->textContent),'Same-section target/title: '.$key);
                ++$totals['siblingOccurrences'];
            }
            foreach (corpusLinks($document['plateValue']) as $url) {
                if (corpusDestination($url)===null) continue;
                $targetPage=corpusPage($url);
                readerCheck($targetPage->status()===200 && corpusArticle($targetPage)!==null,'Body destination: '.$key.' '.$url);
                ++$totals['bodyReadingLinks'];
            }
            ++$totals['lessons'];
        }
        $perBook[$key]=$totals;
        fwrite(STDERR,$scenario.': '.$key.' '.$totals['lessons']." passed\n");
    }
    readerCheck($before===hash('sha256',serialize([$GLOBALS['readerPosts'],$GLOBALS['readerMeta']])),'GET audit never changes content');
    $cases[]=['name'=>$scenario,'passed'=>true,'books'=>$perBook,
        'scope'=>$scenario==='fresh'?'New student editions imported into empty memory fixture.':'Existing packages upgraded with replace + title update; removed/retired topics and teacher guides explicitly archived in fixture as documented manual steps. Not an automatic server migration.'];
}
foreach ($plan['books'] as $entry) {
    $value=['passed'=>true,'manifestSha256'=>hash_file('sha256',$entry['stage'].'/manifest.json'),
        'bookId'=>$entry['id'],'cases'=>array_map(static fn($case)=>['name'=>$case['name'],'passed'=>true,'totals'=>$case['books'][$entry['id']]],$cases),
        'scope'=>'Production importer/repository/handlers/renderers with memory-only WordPress I/O; no production DB, media-upload or simulator execution.'];
    file_put_contents($entry['stage'].'/import-check.json',json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
}
file_put_contents($revisionRoot.'/import-check.json',json_encode(['passed'=>true,'cases'=>$cases],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo "PASS: fresh and documented archive/upgrade scenarios for ",count($plan['books'])," editorial packages.\n";
