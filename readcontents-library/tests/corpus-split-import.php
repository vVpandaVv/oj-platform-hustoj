<?php
declare(strict_types=1);

use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Addon\AddonRoutes;

define('CORPUS_HELPERS_ONLY',true);
require __DIR__ . '/corpus-links.php';
$book = $books['information-science'];
$master = $packages['information-science'];
$directory = dirname($book['path']).'/chapters';
$repo = new ContentRepository(); $service = new ContentPackageService($repo);
$imported = []; $sourceIds=[]; $files=[];
for ($chapter=1;$chapter<=16;++$chapter) {
    $path = $directory.'/information-science-self-study-ch'.sprintf('%02d',$chapter).'.zip';
    $zip = new ZipArchive();
    readerCheck($zip->open($path)===true,'Chapter ZIP opens');
    $package=json_decode($zip->getFromName('manifest.json'),true,512,JSON_THROW_ON_ERROR); $zip->close();
    $result=$service->importTopicPackage($package);
    foreach ($result['idMap'] as $id) $repo->updateNode($id,['status'=>'published']);
    foreach ($package['tree']['chapters'] as $c) foreach ($c['sections'] as $s) foreach ($s['lessons'] as $lesson) {
        $source=(string)$lesson['id']; $id=$result['idMap'][$source];
        readerCheck($package['lessonDocuments'][$source]['plateValue']===$master['lessonDocuments'][$source]['plateValue'],'Split manuscript equals master');
        $sourceIds[]=$source; $imported[]=$id;
        readerCheck(corpusArticle(corpusPage(home_url(AddonRoutes::lessonPath($id,$lesson['slug']))))===$id,'Split import exact route');
    }
    $files[]=['name'=>basename($path),'sha256'=>hash_file('sha256',$path),'lessons'=>count($package['lessonDocuments'])];
}
readerCheck($sourceIds===array_column($book['lessons'],'id'),'Chapter 01-16 ordering matches master');
$tree=$repo->buildTopicTree($result['topic']['id']);
$ids=[];
foreach ($tree['chapters'] as $c) foreach ($c['sections'] as $s) foreach ($s['lessons'] as $l) $ids[]=(string)$l['id'];
readerCheck($ids===$imported,'Sequential import has same TOC ordering');
$report=['passed'=>true,'scope'=>'Information-science 16 chapter ZIPs imported in documented 01-16 order; every body equals master and canonical route maps exact ID.',
    'files'=>$files,'lessons'=>count($sourceIds),'orderMatchesMaster'=>true,'manuscriptsMatchMaster'=>true];
file_put_contents($out.'/split-packages.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>true,'chapterPackages'=>count($files),'lessons'=>count($sourceIds)]),"\n";
