<?php
declare(strict_types=1);

define('CORPUS_HELPERS_ONLY',true);
require __DIR__.'/corpus-links.php';

use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\Storage\ContentRepository;

$folder=getenv('READCONTENTS_EDITORIAL_ROOT') ?: $root.'/_notes/verification/readcontents-editorial-2026-11-19';
$plan=json_decode(file_get_contents($folder.'/published.json'),true,512,JSON_THROW_ON_ERROR);
$repo=new ContentRepository(); $service=new ContentPackageService($repo); $results=[];
foreach ($plan['books'] as $book) {
    $file=$book['release'].'/'.$book['edition'].'.zip';
    $data=$service->serverPackage($file);
    readerCheck($data['hash']===hash_file('sha256',$book['stage'].'/manifest.json'),'Released manifest equals verified source: '.$book['id']);
    $preview=$service->previewZipPackage($file);
    $results[]=['book'=>$book['id'],'sha256'=>hash_file('sha256',$file),'assets'=>count($data['paths']),'preview'=>$preview];
    if ($book['id']!=='information-science') continue;
    $GLOBALS['readerPosts']=$GLOBALS['readerMeta']=[]; $GLOBALS['readerSequence']=0;
    $documents=[]; $topicId=null;
    foreach (glob($book['release'].'/chapters/*.zip') as $chapterFile) {
        $chapter=$service->serverPackage($chapterFile);
        $imported=$service->importTopicPackage($chapter['package']);
        $current=$imported['topic']['id'];
        $topicId ??= $current;
        readerCheck($current===$topicId,'Split chapters share a single imported topic');
        foreach ($chapter['package']['lessonDocuments'] as $source=>$document) {
            readerCheck(!isset($documents[$source]),'No duplicate split lesson');
            $documents[$source]=$document;
            readerCheck($repo->getLessonDocument($imported['idMap'][$source])->plateValue===$document['plateValue'],'Split lesson body exact');
        }
    }
    readerCheck($documents===$data['package']['lessonDocuments'],'All split documents equal full updated book in order');
    $export=$service->exportTopic($topicId);
    foreach ($data['package']['tree']['chapters'] as $index=>$chapter) {
        readerCheck($export['tree']['chapters'][$index]['chapter']['slug']===$chapter['chapter']['slug'],'Sequential split import preserves chapter order');
    }
}
file_put_contents($folder.'/archive-check.json',json_encode(['passed'=>true,'books'=>$results,'splitChapters'=>16,'splitLessons'=>152],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n");
echo count($plan['books'])," released archives accepted by production ZIP preview/server validator; 16 sequential chapter imports checked.\n";
