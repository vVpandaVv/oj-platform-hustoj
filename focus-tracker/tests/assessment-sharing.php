<?php
declare(strict_types=1);

use FocusTracker\Database\Observation_Design;
use FocusTracker\Database\Observation_Share;
use FocusTracker\Rest\Controllers\Activities_Controller;

require __DIR__.'/test-bootstrap.php';

function add_query_arg(string $name,string $value,string $url):string { return $url.'?'.http_build_query([$name=>$value]); }
function ensureObservation(bool $ok,string $why):void { if (!$ok) { throw new RuntimeException($why); } }
function rejectsObservation(callable $f):bool { try { $f(); } catch (DomainException) { return true; } return false; }

$oldQuiz=['questions'=>[['type'=>'choice','answer'=>'b','points'=>4]]];
$privateBytes="private test data\n";
$originalFile="학습자료\r\n";
$oldTarget='/oj-addons/readcontents-library/original-lesson';
$newTarget='/oj-addons/readcontents-library/shared-lesson';
$sourceCaps=static fn(int $actor):bool=>$actor===get_current_user_id() && in_array($actor,[11,20],true);
$problem=['can_import'=>$sourceCaps,
    'export'=>static function(int $actor,string $ref) use ($oldQuiz,$privateBytes):array {
        ensureObservation($actor===11 && $ref==='21','Exports the selected OJ problem exactly once');
        return ['definition'=>['problems'=>[['quiz'=>$oldQuiz]]],'files'=>['input/01'=>$privateBytes]];
    },
    'import'=>static function(int $actor,array $data,array $files) use ($oldQuiz,$privateBytes):array {
        ensureObservation($actor===20 && $data['problems'][0]['quiz']===$oldQuiz && $files===['input/01'=>$privateBytes],'Quiz definition and private bytes preserved');
        return ['ref'=>'901'];
    }];
$material=['can_import'=>$sourceCaps,
    'export'=>static function(int $actor,string $ref) use ($originalFile):array {
        ensureObservation($actor===11 && $ref==='7','Correct material selected');
        return ['definition'=>['title'=>'읽기 준비'],'files'=>['original'=>$originalFile]];
    },
    'import'=>static function(int $actor,array $data,array $files) use ($originalFile):array {
        ensureObservation($actor===20 && $data['title']==='읽기 준비' && $files===['original'=>$originalFile],'Embedded file for the material restored intact');
        return ['ref'=>'907'];
    }];
$reading=['can_import'=>$sourceCaps,
    'from_observation_path'=>static function (int $actor,string $path) use ($oldTarget):string {
        ensureObservation($actor===11 && $path===$oldTarget,'Lesson path maps to actual source');
        return '8';
    },
    'export'=>static function (int $actor,string $ref):array {
        ensureObservation($ref==='8','Reading source selected');
        return ['definition'=>['title'=>'레슨','quiz'=>['answer'=>2]],'files'=>['media/diagram'=>'diagram bytes']];
    },
    'import'=>static function(int $actor,array $data,array $files):array {
        ensureObservation($actor===20 && $data['quiz']===['answer'=>2] && $files===['media/diagram'=>'diagram bytes'],'Quiz and illustration bound to selected reading');
        return ['ref'=>'908'];
    },
    'to_observation_path'=>static function (int $actor,array $result) use ($newTarget):string {
        ensureObservation($actor===20 && $result['ref']==='908','Using imported reading');
        return $newTarget;
    }];
add_filter('oj_assessment_share_providers_v2',static fn(array $r):array=>$r+['oj-problem'=>$problem,'learning-materials'=>$material,'readcontents-library'=>$reading]);
$GLOBALS['focus_test_user_id']=11;
$scope=Activities_Controller::design_scope(['name'=>'문제와 읽기','problem_ids'=>[21],
    'target_pages'=>['/problems/21','/quizzes/21/attempt','/oj-addons/learning-materials/7',$oldTarget],
    'weight_focus'=>43,'weight_selfreg'=>32,'weight_activity'=>25]);
ensureObservation(is_array($scope),'Valid source scope');
$scope['policy']=['activity_window_seconds'=>25,'checks_enabled'=>true,'check_cooldown_seconds'=>180,'check_daily_limit'=>8];
Observation_Design::save(11,'',$scope);
$original=Observation_Design::read(11,'primary');
$share=Observation_Share::download(11,'primary');
ensureObservation(count($share['files'])===3 && count($share['definition']['problems'])===1,'One copy per resource and exact file count');
$GLOBALS['focus_test_user_id']=20;
ensureObservation(rejectsObservation(static fn()=>Observation_Share::download(11,'primary')),'Cannot impersonate teacher');
ensureObservation(rejectsObservation(static fn()=>Observation_Share::download(20,'primary')),'Other teacher cannot read original');
$copy=Observation_Share::restore(20,$share['definition'],$share['files']);
$secondCopy=Observation_Share::restore(20,$share['definition'],$share['files']);
ensureObservation($copy['ref']!==$secondCopy['ref'] && str_contains($copy['url'],$copy['ref']),'Independent editable work copies');
$restored=Observation_Design::read(20,$copy['ref'])['scope'];
$expected=['/problems/901','/quizzes/901/attempt','/oj-addons/learning-materials/907',$newTarget];
sort($expected);
sort($restored['target_pages']);
ensureObservation($expected===$restored['target_pages'] && $restored['problem_ids']===[901],'All four routes point to imported works');
ensureObservation($scope['policy']===$restored['policy'] && [43,32,25]===array_map('intval',[$restored['weight_focus'],$restored['weight_selfreg'],$restored['weight_activity']]),'Automatic checks and weights unchanged');
ensureObservation(Observation_Design::read(11,'primary')===$original && Observation_Design::read(11,$copy['ref'])===null,'Existing original and ownership preserved');
$bad=$share['definition'];
unset($bad['problems'][0]['definition']['problems'][0]['quiz']);
ensureObservation(rejectsObservation(static fn()=>Observation_Share::restore(20,$bad,$share['files'])),'Missing quiz denied');
$bad=$share['definition'];
$bad['scope']['target_pages'][]='/quizzes/21/attempts/14';
ensureObservation(rejectsObservation(static fn()=>Observation_Share::restore(20,$bad,$share['files'])),'Individual learner attempt cannot be transferred');
$bad=$share['definition'];
array_pop($bad['targets']);
ensureObservation(rejectsObservation(static fn()=>Observation_Share::restore(20,$bad,$share['files'])),'Missing teaching material denied');
$GLOBALS['focus_test_allowed']=false;
ensureObservation(rejectsObservation(static fn()=>Observation_Share::restore(20,$share['definition'],$share['files'])),'Viewer cannot import');
echo "Observation archive: private teacher copies, four remapped routes, policy, quiz and embedded teaching originals passed.\n";
