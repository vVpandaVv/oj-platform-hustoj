<?php
declare(strict_types=1);
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\PublicSite\OptionalReadingBlocks;

define('CORPUS_HELPERS_ONLY',true);
require __DIR__ . '/corpus-links.php';

$repo = new ContentRepository();
$service = new ContentPackageService($repo);
$ids = $sources = [];
foreach ($books as $key=>$book) {
    if (!in_array($book['role'],['primary','optional'],true)) continue;
    if ($book['role'] === 'optional' && !str_contains($key,'-linked')) continue;
    $result = $service->importTopicPackage($packages[$key]);
    foreach ($result['idMap'] as $id) $repo->updateNode($id,['status'=>'published']);
    foreach ($book['lessons'] as $row) {
        $id = $result['idMap'][$row['id']];
        $ids[$row['slug']] = $id;
        $sources[] = [$key,$row['slug'],$id];
    }
}
$checks = [];
foreach ($sources as [$key,$slug,$id]) {
    $blocks = $repo->getLessonDocument($id)->plateValue;
    foreach (corpusLinks($blocks) as $url) {
        $target = corpusDestination($url);
        if ($target === null) continue;
        $filtered = OptionalReadingBlocks::forReader($blocks,$repo,true);
        if (!isset($ids[$target])) {
            readerCheck(!in_array($url,corpusLinks($filtered),true), 'Missing textbook destination hidden');
            $checks[] = ['book'=>$key,'slug'=>$slug,'url'=>$url,'case'=>'missing','hidden'=>true];
            continue;
        }
        $node = $repo->getNode($ids[$target]);
        readerCheck(in_array($url,corpusLinks($filtered),true), 'Public destination initially visible');
        foreach ([$node->id,$node->parentId] as $hiddenId) {
            $repo->updateNode($hiddenId,['status'=>'draft']);
            readerCheck(!in_array($url,corpusLinks(OptionalReadingBlocks::forReader($blocks,$repo,true)),true), 'Draft destination or ancestor hidden');
            readerCheck(corpusPage($url)->status() === 404, 'Direct private route denied');
            $repo->updateNode($hiddenId,['status'=>'published']);
        }
        readerCheck(in_array($url,corpusLinks(OptionalReadingBlocks::forReader($blocks,$repo,true)),true), 'Republished destination returns without manuscript mutation');
        $checks[] = ['book'=>$key,'slug'=>$slug,'url'=>$url,'case'=>'draft-leaf-and-parent','hidden'=>true,'restored'=>true];
    }
}
$report = ['passed'=>true,'scope'=>'Every source body lesson link in primary textbooks + two linked optional books; advanced optional books deliberately absent. Each available target and its direct parent set to draft, direct access denied, then republished.',
    'checks'=>$checks,'missingLinksHidden'=>count(array_filter($checks,static fn($c)=>$c['case']==='missing')),
    'publishedLinksTested'=>count(array_filter($checks,static fn($c)=>$c['case']==='draft-leaf-and-parent'))];
file_put_contents($out . '/visibility.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>true,'missingLinksHidden'=>$report['missingLinksHidden'],'publishedLinksTested'=>$report['publishedLinksTested']]),"\n";
