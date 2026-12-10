<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1,AddonPublicPageDefinitionV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AcceptedAddonCatalog,AddonCatalogEntry,AddonManifestBuilder,LearningWorkspaceCatalog};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;

$root = dirname(__DIR__,2);
require_once $root.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks = 0;
function verify(bool $ok, string $message): void { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($message); } }
$actor = new class implements CurrentAccountProvider {
    public function current(): CurrentAccount { return new CurrentAccount(new UserIdentity(7,'learner','learner@example.test','Learner'),null); }
};
$permission = new class implements Authorization {
    public array $denied = [];
    public function can(int $userId,string $capability,?PermissionContext $context=null):bool {return !in_array($capability,$this->denied,true);}
    public function canAny(int $userId,array $capabilities):bool {foreach ($capabilities as $c) {if ($this->can($userId,$c))return true;}return false;}
    public function isSuperAdmin(int $userId):bool {return false;}
};
$flags = new class implements FeatureFlags {public bool $on=true;public function isEnabled(string $featureKey): bool {return $this->on;}};
$handler = new class implements AddonPageHandlerV1 {public function handle(AddonPageRequestV1 $request):AddonPageResponseV1 {throw new LogicException();}};
$fixtures=[]; $calls=[]; $slim=false;
$make = static function(string $id) use ($handler,&$fixtures,&$calls,&$slim): AddonCatalogEntry {
    $b=new AddonManifestBuilder();
    $b->manifest($id,'1.0.0',__FILE__,'^2.0','^1.0','Test','https://example.test');
    $key=str_replace('-','_',$id);
    $b->publicPage(new AddonPublicPageDefinitionV1('addon.'.$key.'.lesson','/oj-addons/'.$id.'/lesson/{id}',$handler,$key.'_read'));
    $b->registerLearningWorkspace($id,static function(array $q) use($id,&$fixtures,&$calls,&$slim):array {
        $calls[] = $q;
        if ($fixtures[$id] instanceof Throwable) {throw $fixtures[$id];}
        if ($slim && ($q['view'] ?? '') === 'today') {
            return array_map(static fn($r)=>array_intersect_key($r, array_flip(
                ['ref','title','url','group_id','student_id','state','due_at'])), $fixtures[$id]);
        }
        return $fixtures[$id];
    }, $id !== 'other');
    try {$b->registerLearningWorkspace('duplicate',static fn()=>[]);verify(false,'duplicate allowed');}catch(LogicException){verify(true,'duplicate');}
    return new AddonCatalogEntry($id,$b->close(),'accepted','');
};
$catalog = static function(array $entries) use($actor,$permission,$flags): LearningWorkspaceCatalog {
    $c=new AcceptedAddonCatalog();$c->commitAndFreeze($entries);return new LearningWorkspaceCatalog($c,$actor,$permission,$flags);
};
$bindings=[['other','lesson:8'],['reader','lesson:4'],['other','lesson:8']];
$first=$make('reader');$second=$make('other');
$row=static fn(string $id,string $ref,int $n)=>['ref'=>$ref,'title'=>'Lesson','url'=>"/oj-addons/$id/lesson/$n?view=all",'kind'=>'lesson','group_id'=>0];
$fixtures=['reader'=>[$row('reader','lesson:4',4)],'other'=>[$row('other','lesson:8',8)]];
$resolve=static function($catalog) use($bindings) { $result=[]; foreach($bindings as [$p,$ref]) { $result[]=$catalog->query($p,['scope'=>'resolve','ref'=>$ref])[0]['ref']??null; }return $result; };
$both=$catalog([$first,$second]);
$library='readcontents-library';
$tree=$catalog([$make($library)]);
$folder=$row($library,'rc:topic:7',7)+['browse_ref'=>'rc:topic:7'];
$fixtures[$library]=[null,$folder,array_replace($folder,['ref'=>'rc:topic:8'])];
$browse=['scope'=>'choices','teacher'=>true,'browse_parent'=>''];
$visible=$tree->query($library,$browse,$consumed);
verify($consumed===3 && count($visible)===2 && $visible[0]['browse_ref']==='rc:topic:7' && !isset($visible[1]['browse_ref']), 'null source slots counted; only the same checked folder can open');
verify(end($calls)['browse_parent']==='', 'explicit empty parent is preserved');
$tree->query($library,array_replace($browse,['browse_parent'=>'rc:chapter:8']));
verify(end($calls)['browse_parent']==='rc:chapter:8','chapter parent forwarded exactly');
$before=count($calls);
verify($tree->query($library,array_replace($browse,['browse_parent'=>'rc:lesson:7']))===[] && count($calls)===$before,'invalid parent never reaches source');
$fixtures[$library]=[$folder];
$old=$tree->query($library,['scope'=>'choices','teacher'=>true]);
verify(!isset($old[0]['browse_ref']) && !array_key_exists('browse_parent',end($calls)), 'legacy flat shape unchanged');
verify(array_keys($both->providers(false, true)) === ['reader'], 'material-only plugins excluded from gradebook discovery');
verify($both->query('other',['scope'=>'assessments','group_ids'=>[4]]) === [], 'material-only callback not used for grades');
verify($resolve($both)===['lesson:8','lesson:4','lesson:8'],'two providers');
$linkCheck=['scope'=>'resolve','ref'=>'lesson:4','view'=>'link_candidate'];
$both->query('reader',$linkCheck+['teacher'=>true]);
verify((end($calls)['view']??null)==='link_candidate','Teacher saving a new link can recheck its eligibility');
$both->query('reader',$linkCheck);
verify(!isset(end($calls)['view']),'Student reads are never treated as new teacher selections');
verify($resolve($catalog([$second]))===['lesson:8',null,'lesson:8'],'reader alone disabled');
verify($resolve($catalog([$first]))===[null,'lesson:4',null],'another addon independently disabled');
verify($resolve($catalog([]))===[null,null,null],'core only');
verify($resolve($catalog([$first,$second]))===['lesson:8','lesson:4','lesson:8'],'restored original reference order');
$saved = $fixtures['reader'][0];
foreach (['group:4', '', null, false, -1] as $invalidGroup) {
    $fixtures['reader'] = [array_replace($saved, ['group_id'=>$invalidGroup])];
    verify($both->query('reader',['scope'=>'resolve','ref'=>'lesson:4','group_ids'=>[4]]) === [], 'Invalid target must not become a public activity');
}
$fixtures['reader'] = [array_replace($saved, ['group_id'=>'4'])];
verify($both->query('reader',['scope'=>'resolve','ref'=>'lesson:4','group_ids'=>[4]])[0]['group_id'] === 4
    && $both->query('reader',['scope'=>'resolve','ref'=>'lesson:4','group_ids'=>[5]]) === [], 'Numeric legacy group remains scoped');
$q=['scope'=>'assessments','group_ids'=>[4],'actor_id'=>7];
$r=array_replace($row('reader','lesson:4',4),['group_id'=>4,'student_id'=>7,'state'=>'confirmed','score'=>0,'max_score'=>20,
    'context'=>'Internal assessment note','progress_steps'=>['completed'=>2,'total'=>5,'note'=>'private'],
    'rubric'=>[['label'=>'Criterion','score'=>0,'max_score'=>20]],'metrics'=>[['label'=>'CPM','value'=>185,'unit'=>'CPM']]]);
$fixtures['reader']=[$r,array_replace($r,['student_id'=>8]),array_replace($r,['group_id'=>5])];
$a=$both->query('reader',$q,$consumed);verify(count($a)===1&&$a[0]['state']==='submitted'&&!isset($a[0]['score'],$a[0]['rubric'])&&!isset($a[0]['metrics']),'student boundary');
verify($consumed===3, 'internal source cursor counts discarded rows without returning them');
verify($a[0]['context'] === '', 'unpublished assessment description not delivered to learner');
verify($a[0]['progress_steps'] === ['completed'=>2,'total'=>5], 'own activity step counts independent of grade publication');
$fixtures['reader']=[array_replace($r,['state'=>'published'])];
$a=$both->query('reader',$q)[0];verify($a['score']===0&&$a['rubric'][0]['score']===0&&$a['metrics'][0]['unit']==='CPM','public zero distinct from missing');
$today=$q+['view'=>'today'];
$fixtures['reader'][]=array_replace($r,['student_id'=>8]);
$preview=$both->query('reader',$today);
verify(end($calls)['view']==='today' && count($preview)===1 && $preview[0]===array_intersect_key($a,
    array_flip(['ref','title','url','group_id','student_id','state'])), 'old provider full row projected after authorization');
$slim=true;
verify($both->query('reader',$today)===$preview,'slim and old providers return identical authorized preview rows');
$fixtures['reader']=[$r];
$status=$both->query('reader',$q+['teacher'=>true,'view'=>'submissions']);
verify(end($calls)['view']==='submissions' && count($status)===1 && $status[0]===array_intersect_key($r,
    array_flip(['ref','title','url','group_id','student_id','state','due_at'])), 'submission status projection excludes private fields at the catalog boundary');
$teacherPreview=$both->query('reader',$q+['teacher'=>true,'view'=>'teacher_today']);
verify(end($calls)['view']==='teacher_today' && $teacherPreview===$status, 'teacher task preview receives the authorized assessment state without scores or grading evidence');
foreach ([$q, $q+['view'=>'unknown'], $q+['view'=>'teacher_today'], $today+['teacher'=>true], ['scope'=>'resolve','ref'=>'lesson:4','view'=>'today']] as $normal) {
    $both->query('reader',$normal);
    verify(!array_key_exists('view',end($calls)), 'hints require the matching assessment scope and audience');
}
verify($both->query('reader',array_replace($q,['actor_id'=>9]))===[],'actor mismatch');
foreach(['/oj-addons/other/lesson/4','//foreign.example/lesson','/oj-addons/reader/lesson/%2e%2e','/wp-admin/options.php'] as $url){
    $fixtures['reader']=[array_replace($r,['url'=>$url])];verify($both->query('reader',$q)===[],'route not owned');
}
$fixtures['reader']=new RuntimeException('offline');
try{$both->query('reader',$q);verify(false,'source error hidden');}catch(RuntimeException $e){verify($e->getMessage()==='offline','source error');}
verify($both->query('other',['scope'=>'resolve','ref'=>'lesson:8'])!==[],'one failure does not disable another plugin');
$fixtures['reader']=[$r,array_replace($r,['student_id'=>8])];
$candidateQuery=$q+['teacher'=>true,'view'=>'gradebook_candidates'];
$candidateRows=$both->query('reader',$candidateQuery,$consumed);
verify(end($calls)['view']==='gradebook_candidates' && $consumed===2 && count($candidateRows)===2, 'Teacher candidate hint reaches only its assessment source and preserves source cursor slots.');
verify(!array_intersect(['student_id','state','score','max_score','rubric','metrics','context','approved_feedback'],array_keys($candidateRows[0])), 'Candidate projection never exposes student result, private evidence or grade fields.');
verify($candidateRows[0]['_cursor_key']!==$candidateRows[1]['_cursor_key'], 'Legacy per-student source pages have distinct opaque cursor identities.');
$fixtures['reader']=[array_replace($r,['student_id'=>0,'gradebook_default'=>false])];
$newCandidate=$both->query('reader',$candidateQuery)[0];
verify($newCandidate['gradebook_default']===false && !isset($newCandidate['student_id']), 'Deployment metadata can be explicitly selectable without a learner or automatic inclusion.');
$fixtures['reader']=[array_replace($r,['group_id'=>0]),array_replace($r,['group_id'=>5])];
verify($both->query('reader',$candidateQuery)===[], 'Candidate hint never admits personal bank items or another group.');
$fixtures['reader']=[array_replace($r,['gradebook_default'=>'false'])];
try {$both->query('reader',$candidateQuery);verify(false,'invalid default accepted');} catch(UnexpectedValueException) {verify(true,'Candidate inclusion flag is an actual boolean.');}
$fixtures['reader']=[$r];
$selectedQuery=$q+['teacher'=>true,'view'=>'gradebook_selected'];
$selectedRows=$both->query('reader',$selectedQuery);
verify(end($calls)['view']==='gradebook_selected' && $selectedRows[0]['score']===0 && $selectedRows[0]['rubric'][0]['score']===0, 'Explicit teacher selection reads the original rubric and actual zero score.');
$fixtures['reader']=[null,$r];
$selectedSlots=$both->query('reader',$selectedQuery,$consumed);
verify($consumed===2 && count($selectedSlots)===1 && $selectedSlots[0]['score']===0, 'Ineligible teacher result slots still advance the raw source cursor.');
$candidateSlots=$both->query('reader',$candidateQuery,$consumed);
verify($consumed===2 && count($candidateSlots)===1 && !isset($candidateSlots[0]['score']), 'Candidate cursor slots carry no learner or score even when removed.');
try {$both->query('reader',$q+['view'=>'gradebook_selected']);verify(false,'public null slot accepted');}
catch(UnexpectedValueException) {verify(!isset(end($calls)['view']),'Teacher cursor slots never relax the learner source schema.');}
$fixtures['reader']=[$r];
foreach (['gradebook_candidates','gradebook_selected'] as $hint) {
    $public=$both->query('reader',$q+['view'=>$hint]);
    verify(!isset(end($calls)['view']) && !isset($public[0]['score']) && $public[0]['state']==='submitted', 'Learner cannot promote either teacher-only hint into a private result query.');
}
$permission->denied=['oj_addon_reader_read'];verify(!isset($both->providers(false)['reader']),'role capability');
verify($both->query('reader',$candidateQuery)===[] && $both->query('reader',$selectedQuery)===[], 'Both new teacher views recheck the registered source route capability.');
verify($both->query('reader',$today)===[], 'today cannot bypass provider permission');
$flags->on=false;verify($both->providers(true)===[],'feature off');
echo "Learning workspace catalog: $checks checks passed.\n";
