<?php
declare(strict_types=1);

use EduGames\Typing\{Assessment_Share, Repository, Service};
use CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive;

require __DIR__.'/typing-support.php';
$wpdb = new Typing_Test_DB();
function apply_filters(string $key,array $providers):array{return Assessment_Share::providers($providers);}
$GLOBALS['typing_test_rosters']=[1=>['group:1'=>[7]],2=>['group:2'=>[8]]];
typing_test_runtime(static function($request) {
    $actor=$request->actorUserId();
    $ok=($actor===2 && $request->operation()==='report' || $actor===8 && $request->operation()==='participate') && $request->contextId()==='group:2';
    return new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',
        $ok?new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotV1('group','group:2','2반','active','r1',$actor===2?'owner':'member'):null,'typing-archive');
});
$function=method_exists($wpdb->db,'createFunction')?'createFunction':'sqliteCreateFunction';
$wpdb->db->$function('JSON_UNQUOTE',static fn($x)=>$x,1);
$wpdb->db->$function('JSON_CONTAINS',static fn($doc,$s)=>in_array($s,json_decode($doc,true)??[],true)?1:0,2);
$wpdb->db->$function('JSON_TYPE',static fn($s)=>str_starts_with($s,'[')?'ARRAY':'OBJECT',1);
$wpdb->db->$function('CONCAT',static fn(...$v)=>implode('',$v),-1);
$GLOBALS['test_user_id'] = 1;
$GLOBALS['caps'] = ['edu_games_manage'];
$samples = array_values(array_filter(Service::catalog()['samples'], static fn($s) => $s['language'] === 'python'));
$original = Service::create_evaluation([
    'title'=>'코드 입력', 'language'=>'python', 'durationSeconds'=>180, 'minAccuracy'=>90,
    'maxAttempts'=>2,'lineEnding'=>'space-enter', 'sampleIds'=>[$samples[1]['id'],$samples[0]['id']],
    'rubric'=>[['metric'=>'inputAccuracy','label'=>'정확도','levels'=>[['min'=>0,'points'=>0],['min'=>95.5,'points'=>10]]]],
    'contexts'=>[['type'=>'group','id'=>'group:1','revision'=>'r1','label'=>'1반']],
]);
if (is_wp_error($original)) throw new RuntimeException('source');
$id = (string)$original['evaluation']['id'];
$source = Assessment_Share::export(1, $id);
$temp = tempnam(sys_get_temp_dir(), 'oj-type-');
try {
    AssessmentArchive::write($temp, 'edu-games-typing', $source['definition'], []);
    $package = AssessmentArchive::read($temp);
    $GLOBALS['test_user_id'] = 2;
    $new = Assessment_Share::restore(2, $package['definition'], $package['files']);
    $copy = Repository::evaluation((int)$new['ref']);
    $config = json_decode($copy['config_json'],true);
    if ($copy['status'] !== 'draft' || (int)$copy['owner_id'] !== 2 || $config['contexts'] !== [] ||
        Assessment_Share::export(2, $new['ref'])['definition'] !== $source['definition'] ||
        !is_wp_error(Service::set_status((int)$new['ref'], 'open'))) throw new RuntimeException('private restore');
    $GLOBALS['test_user_id']=1;
    $deps=new \CodingPanda\OjPlatform\Shared\AssessmentDependencies();
    $files=[];$item=$deps->exportActivity(1,'edu-games','typing:'.$id.':1',1,$files);
    AssessmentArchive::write($temp,'oj-class',['source'=>$item],$files);
    $archive=AssessmentArchive::read($temp);$GLOBALS['test_user_id']=2;
    $restored=$deps->restoreActivity(2,$archive['definition']['source'],1,$archive['files']);
    $q=['scope'=>'resolve','class_id'=>2,'group_ids'=>[2],'ref'=>$restored['ref'],'offset'=>0,'limit'=>1];
    $rows=\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>2,'teacher'=>true]);
    if(!$rows||$rows[0]['group_id']!==0)throw new RuntimeException('Private teacher link');
    $eid=(int)explode(':',$restored['ref'])[1];
    $edit=\EduGames\Typing\Evaluation_Editor::form($eid);
    $fields=['revision'=>$edit['revision'],'title'=>'가져온 검정','language'=>'python','maxAttempts'=>2,'durationSeconds'=>180,
        'lineEnding'=>'space-enter','minAccuracy'=>90,'sampleIds'=>$config['sampleIds'],'contexts'=>[['type'=>'group','id'=>'group:2','revision'=>'r1','label'=>'2반']]];
    $changed=\EduGames\Typing\Evaluation_Editor::save($eid,$fields);
    if(is_wp_error($changed)||is_wp_error(Service::set_status($eid,'open')))throw new RuntimeException('Normal group deployment failed');
    $GLOBALS['test_user_id']=8;$GLOBALS['caps']=['edu_games_play'];
    $rows=\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>8,'teacher'=>false]);
    $preview=Service::preview($eid);
    if(!$rows || $rows[0]['url']!=='/oj-addons/edu-games/games/code-typing?evaluation='.$eid || is_wp_error($preview)
        || $preview['samples']!==$config['samples'] || $preview['evaluation']['rubric']!==$source['definition']['config']['rubric'])
        throw new RuntimeException('Native learner material must match archived passages and rubric');
    $GLOBALS['test_user_id']=7;
    if(\EduGames\Addon\Learning_Workspace::query($q+['actor_id'=>7,'teacher'=>false])||!is_wp_error(Service::preview($eid)))throw new RuntimeException('Old roster leaked');
    echo "Typing class: actual ZIP, independent teacher assignment, private draft and targeted student passage preview passed.\n";
    echo "Typing: private recipient copy, exact passage sequence, rubric version, no targets and deployment guard passed.\n";
} finally { unlink($temp); }
