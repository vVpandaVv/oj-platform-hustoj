<?php
declare(strict_types=1);

use OJ\EssayInterview\{AssessmentShare,Library};
use OJ\EssayInterview\Core\Plugin;

require __DIR__.'/library-sharing.php';
require dirname(__DIR__).'/src/AssessmentShare.php';

function get_current_user_id():int { return $GLOBALS['rubricActor']; }
function current_user_can($cap):bool { return get_current_user_id()===11; }
(new ReflectionProperty(Plugin::class,'databaseReady'))->setValue(null,true);
$rubricActor=11;
$levels=[['score'=>2,'description'=>'부분적 이해'],['score'=>5,'description'=>'충분한 이해']];
$payload=json_encode(['rubric'=>[['label'=>'적용','levels'=>$levels,'unobservedScore'=>2]]],JSON_THROW_ON_ERROR);
$wpdb->db->prepare('UPDATE wp_oj_essay_library SET payload=? WHERE kind=?')->execute([$payload,'rubric']);
for ($i=1;$i<=11;++$i) {
    $wpdb->insert('wp_oj_essay_library',['owner_id'=>11,'kind'=>'rubric','title'=>'추가 '.$i,'payload'=>$payload,'shared'=>0]);
}
$provider=AssessmentShare::providers([])['oj-essay-interview'];
$p=$provider['rubric_library_page'](11,0);
$q=$provider['rubric_library_page'](11,$p['next']);
$titles=array_column(array_merge($p['items'],$q['items']),'title');
check(count($p['items'])===10 && $q['next']===null && count($titles)===count(array_unique($titles)) && !in_array('다른 교사 루브릭',$titles,true),'Only personal saved rubrics, keyset pagination');
check($p['items'][0]['criteria']===[['name'=>'적용','levels'=>[['score'=>2,'label'=>'부분적 이해'],['score'=>5,'label'=>'충분한 이해']]]],'Integer points and exact descriptors cross into class editor without a solved-count range or learner evidence');
$rubricActor=20;
$denied=false;
try { Library::classRubricPage(11,0); } catch (DomainException) { $denied=true; }
check($denied,'Actor cannot request another user library');
