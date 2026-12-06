<?php
declare(strict_types=1);
require __DIR__.'/management.php';
require dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src/AddonApi/V1/AddonAssessmentProblemsV1.php';
function home_url(string $path): string {return $path;}

function apply_filters(string $tag,array $unused): array
{
    return ($GLOBALS['primm_share_providers']??[])+['oj-problem'=>['can_import'=>static fn(int $actor)=>$actor>0,
        'export'=>static fn(int $actor,string $ref)=>['definition'=>['problem'=>(int)$ref],'files'=>['hidden/case.in'=>"1 2\n"]],
        'import'=>static function(int $actor,array $def,array $files):array {
            if (($files['hidden/case.in'] ?? '')!=="1 2\n") { throw new DomainException('Missing tests'); }
            return ['ref'=>(string)($def['problem']+9000),'url'=>'/problem'];
        }]];
}

$platform->actor=10; $platform->allowed=true;
$source=$store->version(null,OjPrimmTests\activity($lesson)+['assessment_criteria'=>['예측 설명'],'criterion_ids'=>['criterion_a'],'stage_criteria'=>['predict'=>['예측 설명']]],'share-test');
$sharing=new OjPrimm\Application\AssessmentShare($records,$store,$platform);
$package=$sharing->export(10,(string)$source['id']);
$assert(!isset($package['definition']['activity']['creator_user_id'],$package['definition']['activity']['context_id']),'Share ownership excluded');
$db->query('START TRANSACTION');
$import=$sharing->import(10,$package['definition'],$package['files']);
$db->query('COMMIT');
$draft=$records->findActivity((int)$import['ref']);
$assert($draft['status']==='draft' && $draft['context_type']==='design' && $draft['target_problem_id']===9100,'Imported unassigned design has recreated problem');
$assert($draft['lesson']['stages']===$lesson['stages'] && $draft['lesson']['verification']['status']==='not_executed','All five stages restored, execution proof refreshed locally');
$copy=$sharing->assign(10,$draft['id'],'group:8');
$view=$manager->manage($copy['id']);
$assert($view['assessment_criteria']===['예측 설명'] && $view['lesson']['stages'][3]['tests']===$lesson['stages'][3]['tests'] && $view['state']==='draft','Real group edit and Modify test restored');
$assert(count($sharing->designs(10))===1,'New design shown once in teacher library');
$reject(fn()=>$sharing->assign(10,$draft['id'],'group:999'),'Out-of-scope group denied');
$manual=OjPrimmTests\activity($lesson);unset($manual['lesson']);$manual['demo_code']='condition';$manual['support_kind']='code_completion';$manual['support_problem_id']=101;
$source=$store->version(null,$manual,'share-manual');
$package=$sharing->export(10,(string)$source['id']);
$private=$sharing->import(10,$package['definition'],$package['files']);
$copy=$sharing->assign(10,(int)$private['ref'],'group:8');
$view=$manager->manage($copy['id']);
$assert($view['activity']['support_problem_id']===9101 && count($view['manual_stages'])===5,'Manual and support problem restored');
$core=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';
require $core.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
$GLOBALS['primm_share_providers']=$sharing->providers([]);
$deps=new \CodingPanda\OjPlatform\Shared\AssessmentDependencies();
$files=[];$item=$deps->exportActivity(10,'oj-primm','primm.activity:'.$source['id'],1,$files);
$path=tempnam(sys_get_temp_dir(),'primm-class-');
try {
    \CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::write($path,'oj-class',['source'=>$item],$files);
    $archive=\CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::read($path);
    $platform->teacher=$platform->actor=11;
    $restored=$deps->restoreActivity(11,$archive['definition']['source'],1,$archive['files']);
} finally {unlink($path);}
$id=(int)substr($restored['ref'],strlen('primm.design:'));
$function=method_exists($db->pdo,'createFunction')?'createFunction':'sqliteCreateFunction';
$db->pdo->$function('JSON_UNQUOTE',static fn($v)=>$v===null?null:(string)$v,1);
$lookup=static fn(bool $teacher,array $groups)=>\OjPrimm\Addon\LearningWorkspace::resolveDesign($platform->actor,$teacher,$restored['ref'],$id,$groups,$platform,$records,$db);
$assert($lookup(true,[])[0]['group_id']===0 && $records->findActivity($id)['creator_user_id']===11,'Restored private class link belongs to the receiving teacher.');
$copy=$sharing->assign(11,$id,'group:8');
$platform->actor=20;$assert(!$lookup(false,[8]),'Private draft is unavailable to learners.');
$platform->actor=11;$review=$manager->manage($copy['id']);
$manager->publish($copy['id'],['expected_revision'=>$review['revision']]);
$platform->actor=20;$link=$lookup(false,[8])[0];
$assert($link['url']==='/oj-addons/oj-primm/learn?activity='.$copy['id'] && !$lookup(false,[7]),'Learner resolves the assigned active group only.');
$lessonPage=$service->activity($copy['id']);
$assert(($lessonPage['activity']['id']??0)===$copy['id'],'The regular learner activity opens for the reassigned recipient group.');
echo "PRIMM class workspace: native problem assets, actual ZIP, private receiving teacher, publication and learner page passed.\n";
echo "PRIMM assessment sharing: generated and manual activities, reference problems, draft assignment passed.\n";

