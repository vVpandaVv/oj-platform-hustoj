<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Service,Rules};
$checks=0;
function level_check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$wpdb=new Typing_Test_DB();$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];typing_test_runtime();
$samples=Service::samples();$catalog=Service::catalog();
foreach(['python','c'] as $language){
 foreach(['beginner','intermediate','advanced'] as $level){
  $pool=array_values(array_filter($samples,static fn($s)=>$s['language']===$language&&$s['difficulty']===$level));level_check(count($pool)>=2,$language.' '.$level.' contains a real selection');
  $GLOBALS['test_user_id']++;
  $run=Service::start(['language'=>$language,'sampleId'=>$pool[0]['id'],'difficulty'=>$level]);level_check(!is_wp_error($run),'server accepts selected difficulty');
  level_check($run['challenge']==='tier-'.$language.'-'.$level,'automatic difficulty has its own ranking challenge');
  $ids=array_column($pool,'id');level_check(count(array_filter($run['samples'],static fn($s)=>!in_array($s['id'],$ids,true)))===0,'all subsequent codes stay at the selected difficulty');
  level_check(!is_wp_error(Service::leaderboard($run['challenge'])),'difficulty leaderboard can be queried');
 }
}
$GLOBALS['test_user_id']++;
level_check(is_wp_error(Service::start(['language'=>'python','sampleId'=>'py-assessment-report','difficulty'=>'beginner'])),'client cannot smuggle an advanced sample into beginner assessment');
level_check(is_wp_error(Service::start(['language'=>'python','sampleId'=>'py-beginner-shopping','difficulty'=>'invalid'])),'invalid difficulty rejected');
$legacy=Service::start(['language'=>'python','sampleId'=>'py-assessment-report']);level_check(!is_wp_error($legacy)&&$legacy['challenge']==='py-assessment-report','direct legacy sample selection preserves its record key');
foreach(array_filter($samples,static fn($s)=>$s['difficulty']==='beginner') as $s){level_check(strlen($s['content'])>=350,'beginner code is a substantive assessment, not a single statement');level_check(!preg_match('/\b(?:def|class|lambda|struct|malloc|fopen)\b/',$s['content']),'beginner code avoids advanced constructs');}
level_check(count(array_filter($catalog['samples'],static fn($s)=>isset($s['difficulty'])))===count($samples),'teacher catalog exposes each difficulty');
echo $checks." typing difficulty, beginner content, server selection and ranking compatibility checks passed\n";
