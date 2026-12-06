<?php
declare(strict_types=1);
require __DIR__.'/../Unit/research.php';
require_once dirname(__DIR__,3).'/oj-platform/src/AddonApi/V1/AddonAssessmentProblemsV1.php';
use CodingPanda\OjResearch\Application\ResearchAssessmentShare;
use CodingPanda\OjResearch\Domain\PilotProtocol;
use CodingPanda\OjResearch\Domain\ClassroomProtocol;
function wp_insert_post(array $data,bool $errors):int {$id=count($GLOBALS['templates'] ?? [])+1;$GLOBALS['templates'][$id]=(object)(['ID'=>$id]+$data);return $id;}
function get_post(int $id): ?object {return $GLOBALS['templates'][$id] ?? null;}
function is_wp_error(mixed $id):bool{return false;}
function home_url(string $path):string{return $path;}
function do_action(string $name,mixed ...$args):void{}

function apply_filters(string $tag,array $unused): array
{
    return ($GLOBALS['research_share_providers']??[]) + ['oj-problem'=>['can_import'=>static fn(int $actor)=>$actor>0,
        'export'=>static fn(int $actor,string $ref)=>['definition'=>['problem'=>(int)$ref],'files'=>['hidden/case.in'=>"1 2\n"]],
        'import'=>static function(int $actor,array $def,array $files):array {
            if (($files['hidden/case.in'] ?? '')!=="1 2\n") { throw new DomainException('Missing tests'); }
            return ['ref'=>(string)($def['problem']+9000),'url'=>'/problem'];
        }]];
}

$features->enabled=true;
$sharing=new ResearchAssessmentShare($service);
$test=function(int $source,array $groups,array $raters,string $consent)use($sharing,$service,$store):array{
    $package=$sharing->export(1,(string)$source);
    researchAssert(!isset($package['definition']['study']['protocol']['groups'],$package['definition']['study']['protocol']['raters']),'No group or rater ids');
    $new=$sharing->import(1,$package['definition'],$package['files']);
    $id=(int)substr($new['ref'],7);$design=$sharing->design(1,$id);
    researchDenied(fn()=>$sharing->design(2,$id),'Cannot open another teacher’s design');
    $assigned=$service->assignShared(1,$design,$groups,$raters,$consent);
    $s=$service->managed(1,$assigned);
    researchAssert(!$store->participants($assigned)&&$s['status']==='draft'&&$s['data']['protocol']['groups']===$groups,'Assigned blank native study');
    return $s['data']['protocol'];
};
$p=$test($id,[2],[2,3],'new-consent');
researchAssert($p['lessons'][0]['problems'][0]===$input['lessons'][0]['problems'][0]+9000 && $p['forms']['posttest']===$input['posttest'],'Independent rating, lesson and text tasks preserved');
foreach ([false,true] as $classroom) {
    $data=['title'=>'공유 수업','groups'=>[1],'practice'=>[11],'pretest'=>[12],'posttest'=>[13],
        'survey_items'=>"생각을 적어 주세요\n다음 활동을 평가하세요"];
    if($classroom){$data['workflow']=ClassroomProtocol::WORKFLOW;$data['before_items']='사전 질문';}
    $p=PilotProtocol::validate($data);
    $p['materials'][11]=['answer'=>'print(1)','explanation'=>'설명','version'=>'1','reviewed'=>true,'reviewer'=>1];
    $sid=$store->create(['title'=>$data['title'],'owner_id'=>1,'status'=>'draft','revision'=>1,'data'=>['protocol'=>$p,'lesson'=>0]]);
    $copy=$test($sid,[2],[],'');
    researchAssert($copy['practice']===[9011]&&$copy['pretest']===[9012]&&$copy['posttest']===[9013]&&$copy['survey_items']===$p['survey_items'],'Research problems and surveys relinked');
    researchAssert($copy['materials'][9011]['answer']==='print(1)' && !$copy['materials'][9011]['reviewed'] && !isset($copy['materials'][9011]['reviewer']),'Portable materials require fresh review');
    if($classroom){researchAssert($copy['before_items']===$p['before_items'],'Classroom starting survey preserved');}
}
$groups->otherManagers[2]=[2];
$GLOBALS['research_share_providers']=$sharing->providers([]);
$dependencies=new \CodingPanda\OjPlatform\Shared\AssessmentDependencies();
$files=[];$item=$dependencies->exportActivity(1,'oj-research','study:'.$id,1,$files);
$path=tempnam(sys_get_temp_dir(),'study-zip-');
try {
    \CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::write($path,'oj-class',['source'=>$item],$files);
    $archive=\CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::read($path);
    $restored=$dependencies->restoreActivity(2,$archive['definition']['source'],1,$archive['files']);
} finally {unlink($path);}
$designId=(int)substr($restored['ref'],7);
$q=static fn(int $actor,bool $teacher,array $groups):array=>['scope'=>'resolve','class_id'=>12,'actor_id'=>$actor,'teacher'=>$teacher,'group_ids'=>$groups,'ref'=>$restored['ref'],'offset'=>0,'limit'=>1];
researchAssert($sharing->workspace($q(2,true,[]))[0]['url']==='/oj-console/research?shared_design='.$designId && !$sharing->workspace($q(14,false,[2])),'Teacher private study link resolves before assigning; no student access.');
$assigned=$service->assignShared(2,$sharing->design(2,$designId),[2],[1,3],'새 동의 문서',$designId);
$service->enroll(2,$assigned,1,[14,15]);
researchAssert($sharing->workspace($q(14,false,[2]))[0]['url']==='/research' && $service->learner(14)['study_id']===$assigned
    && !$sharing->workspace($q(14,false,[1])) && !$sharing->workspace($q(12,false,[2])),'Only a consented, current group member opens the newly assigned study.');
echo "Research class workspace: actual ZIP, different teacher, private design, native roster/consent and learner page passed.\n";
echo "Research assessment sharing: all three study types, new problem mappings and re-assignment passed.\n";

