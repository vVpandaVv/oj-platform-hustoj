<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive;
use CodingPanda\OjPlatform\Shared\Assessment\AssessmentRequirements;

$root = dirname(__DIR__, 2);
$edition = $argv[1] ?? 'oj-integration-rebuild/oj-platform';
if (!in_array($edition,['oj-integration-rebuild/oj-platform','oj-platform-judge0'],true)) throw new RuntimeException('platform');
require $root.'/'.$edition.'/src/Shared/Assessment/AssessmentArchive.php';
require $root.'/'.$edition.'/src/Shared/Assessment/AssessmentRequirements.php';
$path = tempnam(sys_get_temp_dir(),'oj-archive-');
$files = ['student/blank.txt'=>'','teacher/checks.bin'=>"\0\xff\0\n",'photos/figure.png'=>random_bytes(83)];
$definition = ['title'=>'공개 범위와 동의', 'rubric'=>[['points'=>[2,3,5]]], 'problems'=>[['key'=>'k1']]];
try {
    AssessmentArchive::write($path,'oj-quiz',$definition,$files);
    $read = AssessmentArchive::read($path);
    if ($read !== ['kind'=>'oj-quiz','definition'=>$definition,'files'=>$files,'version'=>2,'requires'=>['oj-quiz'=>1]]) throw new RuntimeException('round trip');
    $zip = new ZipArchive();
    $zip->open($path);
    $zip->addFromString('assets/teacher/checks.bin', 'oops');
    $zip->close();
    try { AssessmentArchive::read($path); throw new RuntimeException('accepted damaged file'); } catch (DomainException $expected) {}
    AssessmentArchive::write($path,'oj-quiz',$definition,$files);
    $zip->open($path); $zip->deleteName('assets/student/blank.txt'); $zip->close();
    try { AssessmentArchive::read($path); throw new RuntimeException('accepted missing file'); } catch (DomainException $expected) {}
    try { AssessmentArchive::write($path,'oj-quiz',$definition,['../outside'=>'x']); throw new RuntimeException('accepted invalid member'); } catch (DomainException $expected) {}
    $sample = AssessmentArchive::read($root.'/_notes/designs/assessment-share/digital-culture.ojeval.zip');
    if ($sample['version'] !== 1 || $sample['kind'] !== 'oj-essay-interview') throw new RuntimeException('legacy envelope');
    $problem = ['source'=>19,'definition'=>['problems'=>[['quiz'=>['title'=>'퀴즈']]]]];
    $mixed = ['problems'=>[], 'items'=>[
        ['kind'=>'oj-code-arena','static_ref'=>'workbench'],
        ['kind'=>'teaching-tools-lesson','definition'=>['activities'=>['timeattack:local'=>['problems'=>[$problem]]]]],
        ['kind'=>'focus-tracker','definition'=>['targets'=>[['kind'=>'readcontents-library','definition'=>['title'=>'읽기']]],'problems'=>[]]],
    ]];
    $schemas = ['focus-tracker'=>1,'oj-class'=>1,'oj-code-arena'=>2,'oj-problem'=>1,'oj-quiz'=>1,'readcontents-library'=>1,'teaching-tools-lesson'=>1,'teaching-tools-timeattack'=>1];
    AssessmentArchive::write($path,'oj-class',$mixed,[],['oj-code-arena'=>2]);
    if (AssessmentArchive::read($path)['requires'] !== $schemas) throw new RuntimeException('nested requirements');
    $links = AssessmentRequirements::links('oj-class', $mixed);
    $workspace = ['workspace_provider'=>'arena','to_workspace'=>static fn()=>null,'static_workspace_refs'=>['workbench'],
        'share_schema'=>3,'readable_share_schemas'=>[2,3]];
    AssessmentRequirements::checkAdapter('oj-code-arena',2,$workspace,$links['oj-code-arena']);
    foreach ([
        fn()=>AssessmentRequirements::checkAdapter('oj-code-arena',1,$workspace,$links['oj-code-arena']),
        fn()=>AssessmentRequirements::checkAdapter('oj-code-arena',2,['static_workspace_refs'=>[]]+$workspace,$links['oj-code-arena']),
        fn()=>AssessmentRequirements::checkAdapter('readcontents-library',1,[],$links['readcontents-library']),
    ] as $run) {
        try { $run(); throw new RuntimeException('accepted incompatible dependency'); } catch (DomainException $expected) {}
    }
    $zip->open($path); $manifest=json_decode($zip->getFromName('manifest.json'),true); $zip->close();
    $update = static function(array $m) use ($path,$zip):void {
        $zip->open($path); $zip->addFromString('manifest.json',json_encode($m,JSON_THROW_ON_ERROR)); $zip->close();
    };
    foreach ([null,[],array_slice($manifest['requires'],1),array_merge($manifest['requires'],[$manifest['requires'][0]]),
        [['provider'=>'oj-class','schema'=>'1']]] as $bad) {
        $update(['requires'=>$bad]+$manifest);
        try { AssessmentArchive::read($path); throw new RuntimeException('accepted invalid dependency list'); } catch (DomainException $expected) {}
    }
    unset($manifest['requires']); $update($manifest);
    $legacy = AssessmentArchive::read($path)['requires']; ksort($legacy);
    if ($legacy !== array_fill_keys(array_keys($schemas),1)) throw new RuntimeException('legacy v2 requirements');
    echo $edition." archive passed byte-for-byte, integer rubric, missing member, corruption, invalid path, legacy envelope.\n";
} finally { unlink($path); }
