<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1;

require_once dirname(__DIR__,2).'/src/AddonApi/V1/AddonAssessmentProblemsV1.php';
function apply_filters(string $hook,array $value):array {
    return ['oj-problem'=>['can_import'=>static fn($actor)=>$actor===7, 'export'=>static function($actor,$id) {
        $GLOBALS['problemExports'][] = (int)$id;
        return ['definition'=>['title'=>'P'.$id], 'files'=>['case'=>$GLOBALS['caseBytes']]];
    }]];
}
function expectLimit(callable $f):void {
    try { $f(); } catch (DomainException) { return; }
    throw new RuntimeException('Expected the aggregate archive limit');
}
$caseBytes=str_repeat('p',8*1024*1024);
$files=[];
$problemExports=[];
expectLimit(static function() use (&$files) { AddonAssessmentProblemsV1::export(7,[1,2,3,4,5,6],$files); });
if (count($files)!==4 || $problemExports!==[1,2,3,4,5]) { throw new RuntimeException('Future problems must not be materialized on overflow'); }
$caseBytes='x';
$files=array_fill_keys(range(1,2045),'');
expectLimit(static function() use (&$files) { AddonAssessmentProblemsV1::export(7,[1,2],$files); });
if (count($files)!==2046) { throw new RuntimeException('Sibling files must count against the aggregate limit'); }
echo "Nested OJ assets stop at 32 MiB or 2,046 files, including other authored materials.\n";
