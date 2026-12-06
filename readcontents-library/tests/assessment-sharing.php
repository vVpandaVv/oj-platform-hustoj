<?php
declare(strict_types=1);

use ReadContents\Library\Addon\ReadingAssessmentShare;
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\PublicSite\PlateHtmlRenderer;

require __DIR__.'/school-sharing.php';

function do_action(string $hook,mixed ...$args):void {
    if ($hook==='oj_assessment_share_plan_file') {
        check(!file_exists($args[0]) && !is_link($args[0]) && is_dir(dirname($args[0])), 'Plan media before allocation');
        $GLOBALS['mediaPlanned'][]=$args;
    }
}
function add_filter($key,$fn,...$unused):void { $GLOBALS['mediaFilters'][$key][]=$fn; }
function remove_filter($key,$fn,...$unused):void { unset($GLOBALS['mediaFilters'][$key][array_search($fn,$GLOBALS['mediaFilters'][$key],true)]); }
function wp_upload_dir(...$args):array { return ['basedir'=>$GLOBALS['shareFolder'],'baseurl'=>'https://media.test']; }
function attachment_url_to_postid($url):int { return (int)array_search($url,$GLOBALS['shareUrls'],true); }
function get_attached_file($id):string { return $GLOBALS['shareFiles'][$id] ?? ''; }
function wp_upload_bits($name,$old,$bytes):array {
    foreach ($GLOBALS['mediaFilters']['wp_unique_filename'] ?? [] as $fn) $name=$fn($name,'.'.pathinfo($name,PATHINFO_EXTENSION),$GLOBALS['shareFolder']);
    $path=$GLOBALS['shareFolder'].'/'.$name;
    file_put_contents($path,$bytes);
    return ['file'=>$path,'url'=>'https://media.test/'.$name,'error'=>false];
}
function wp_insert_attachment($data,$path,...$rest):int {
    $id=wp_insert_post($data + ['post_type'=>'attachment','post_parent'=>0,'menu_order'=>0]);
    $GLOBALS['shareFiles'][$id]=$path;
    $GLOBALS['shareUrls'][$id]='https://media.test/'.basename($path);
    return $id;
}
function esc_html($s):string { return htmlspecialchars((string)$s, ENT_QUOTES); }
function esc_html__($s,$domain=''):string { return esc_html($s); }
function esc_attr($s):string { return esc_html($s); }
function esc_url($s):string { return esc_attr($s); }

$shareFolder = sys_get_temp_dir().'/reading-share-'.bin2hex(random_bytes(8));
mkdir($shareFolder);
try {
    $as(11);
    $repo = new ContentRepository();
    $runtime = new class($gateway) implements Api\AddonSchoolRuntimeContextV1 {
        public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
        public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
        public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
        public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
        public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException(); }
    };
    TopicSharing::connect($runtime);
    $parent = null;
    foreach (['topic','chapter','section','lesson'] as $type) {
        $node=$repo->createNode(['title'=>'공유 '.$type,'slug'=>'source-'.$type,'type'=>$type,'parentId'=>$parent,'status'=>'published']);
        if ($type==='topic') { $topic=$node; TopicSharing::forWorkspace($repo->getNode(...))->register(11,$node); }
        $parent=$node->id;
    }
    $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4y8AAAAASUVORK5CYII=',true);
    $original = wp_upload_bits('original.png',null,$bytes);
    $attachment = wp_insert_attachment(['post_title'=>'도형','post_status'=>'inherit'],$original['file']);
    $plate=[['type'=>'img','url'=>$original['url'],'children'=>[['text'=>'']]],
        ['type'=>'quiz','data'=>['question'=>'다음 중 정답은?', 'choices'=>[['id'=>'a','text'=>'하나'],['id'=>'b','text'=>'둘']],
            'correctChoiceId'=>'b','feedbackIncorrect'=>'정답을 다시 확인해요','feedbackCorrect'=>'맞았어요','explanation'=>'둘이 맞습니다.'],'children'=>[['text'=>'']]]];
    $repo->saveLessonDocument($node->id,['plateValue'=>$plate,'assets'=>[['url'=>$original['url'],'title'=>'도형']],'visuals'=>[]]);
    $design = ReadingAssessmentShare::newDesign(11,'도형 읽기',$node);
    $providers = ReadingAssessmentShare::providers([]);
    $material=$providers[ReadingAssessmentShare::MATERIAL];
    check($material['from_observation_path'](11,'/oj-addons/readcontents-library/source-lesson')===$node->id,'Observer resolves the selected lesson by slug and teacher access');
    $check = $providers[ReadingAssessmentShare::CHECK];
    $out = $check['export'](11,(string)$design);
    $rejects = static function(callable $run):bool { try { $run(); } catch (DomainException) { return true; } return false; };
    $as(12);
    check($rejects(fn()=>$material['export'](12,$node->id)), 'Another teacher cannot export a book simply by having edit capability');
    $gateway->shares['topic|'.$topic->id]['editors'][]=12;
    check($material['export'](12,$node->id)['files']===$out['files'], 'A co-editor can export the selected lesson and its original');
    TopicSharing::reset();
    check(current_user_can('manage_options') && $rejects(fn()=>$material['export'](12,$node->id)), 'An administrator without confirmed item access cannot export another teacher’s original');
    $as(11);
    check($material['export'](11,$node->id)['files']===$out['files'], 'The topic owner retains export access without a school gateway');
    TopicSharing::connect($runtime);
    $canEdit=false;
    check($rejects(fn()=>$material['export'](11,$node->id)) && $rejects(fn()=>$check['import'](11,$out['definition'],$out['files'])), 'Read-only accounts cannot download or create an assessment');
    $canEdit=true;
    check(count($out['files'])===1 && reset($out['files'])===$bytes,'Image deduplicated and exact bytes packed');
    $as(20);
    $copy=$check['import'](20,$out['definition'],$out['files']);
    check(count($mediaPlanned)===2 && $mediaPlanned[0][2]===true && count($mediaPlanned[1])===2 && !is_file($mediaPlanned[0][0])
        && hash_file('sha256',$mediaPlanned[1][0])===$mediaPlanned[1][1], 'Staging and final media have distinct recoverable paths');
    $lessonCopy=(string)get_post_meta((int)$copy['ref'],'_rc_assessment_scope',true);
    check($lessonCopy!==$node->id && $repo->getNode($lessonCopy)->status->value==='draft','New teacher-owned draft');
    check($repo->getLessonDocument($node->id)->plateValue===$plate,'Existing book and answers unchanged');
    $doc=$repo->getLessonDocument($lessonCopy);
    check($doc->plateValue[1]===$plate[1] && $doc->plateValue[0]['url']!==$original['url'],'New image link and exact quiz/feedback');
    $rendered=(new PlateHtmlRenderer())->render($doc->plateValue);
    check(str_contains($rendered,'data-correct-choice="b"') && str_contains($rendered,'정답을 다시 확인해요')
        && str_contains($rendered,'둘이 맞습니다.'),'Native reader displays answer feedback and explanation');
    check(file_get_contents(get_attached_file(attachment_url_to_postid($doc->plateValue[0]['url'])))===$bytes,'Target image opens');
    $observed=$material['to_observation_path'](20,['ref'=>$lessonCopy]);
    check($observed==='/oj-addons/readcontents-library/'.$repo->getNode($lessonCopy)->slug && $material['from_observation_path'](20,$observed)===$lessonCopy,'Copied observer target resolves uniquely to the target teacher lesson');
    $target=$material['from_workspace'](20,'rc:lesson:'.$lessonCopy);
    check($target===$lessonCopy,'Workspace scope maps to the new lesson');
    $again=$check['export'](20,$copy['ref']);
    check($again===$out,'Second teacher export matches source');
    echo "Reading material and check round-trip passed, including image, quiz answers and incorrect feedback.\n";
} finally {
    foreach (new DirectoryIterator($shareFolder) as $file) { if (!$file->isDot()) { unlink($file->getPathname()); } }
    rmdir($shareFolder);
}
