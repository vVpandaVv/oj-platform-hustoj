<?php
declare(strict_types=1);

// Real public SDK, production group repository SQL and real game ranking SQL.
// WordPress functions/credentials are isolated doubles, never a live school.
require __DIR__.'/v1.php';
require dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/tests/Fixtures/visible-group-labels.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Groups\Group_Ranking_Service as Groups;
use EduGames\Rankings\{Leaderboard_Service,Run_Leaderboard};
use EduGames\Rest\Controllers\Leaderboard_Controller as Controller;

function rest_url($path):string{return '/'.$path;}
$start=$checks;
$f=visibleGroupLabelsFixture();
$insert=$f['pdo']->prepare('INSERT INTO group_memberships (group_id,user_id,status) VALUES (?,?,?)');
foreach(range(1,76) as $id){
    $f['users']->items[$id]=new UserIdentity($id,'member'.$id,'fixture'.$id.'@example.test','SDK PUBLIC '.$id);
    if($id!==5)$insert->execute([103,$id,'active']);
    $GLOBALS['test_user_names'][$id]='공개 학생 '.$id;
}
$insert->execute([105,83,'active']);$insert->execute([103,84,'left']);$insert->execute([107,85,'active']);$insert->execute([103,9999,'active']);
$f['users']->items[83]=new UserIdentity(83,'other','other@example.test','다른 학교');
$GLOBALS['test_missing_user_ids']=[9999];
$gateway=new class($f['gateway']) implements Api\AddonLearningContextGatewayV1 {
    public array $reads=[];public ?int $failUser=null;public bool $cycle=false;public int $authorizations=0;public ?Closure $afterRead=null;public ?Closure $beforeAuthorize=null;
    public function __construct(private Api\AddonLearningContextGatewayV1 $inner){}
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q):Api\AddonContextPageV1{
        $this->reads[$q->actorUserId()]=($this->reads[$q->actorUserId()]??0)+1;
        if($q->actorUserId()===$this->failUser)return new Api\AddonContextPageV1(false,[],'',new Api\AddonApiProblemV1('addon_context_unavailable','SDK unavailable','fixture',true));
        if($this->cycle)return new Api\AddonContextPageV1(true,[],'repeat',null);
        $result=$this->inner->listLearningContexts($q);if($this->afterRead)($this->afterRead)($q);return $result;
    }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{return $this->inner->listTeachingContexts($q);}
    public function authorize(Api\AddonContextAccessRequestV1 $q):Api\AddonContextAccessDecisionV1{++$this->authorizations;if($this->beforeAuthorize)($this->beforeAuthorize)($q,$this->authorizations);return $this->inner->authorize($q);}
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{return $this->inner->snapshot($q);}
};
$runtime=new class($gateway) implements Api\AddonRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->gateway;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
};
Runtime_Bridge::reset($runtime);$GLOBALS['test_user_id']=5;$GLOBALS['caps']=['edu_games_play'];
$wpdb->db->exec('DELETE FROM wp_edu_games_scores');
foreach(range(1,75) as $id)$wpdb->insert('wp_edu_games_scores',['user_id'=>$id,'game_slug'=>'binary-conversion','player_name'=>'원래 공개 이름 '.$id,'score'=>$id===5?0:1000-$id]);
foreach([1,2] as $id)$wpdb->insert('wp_edu_games_scores',['user_id'=>$id,'game_slug'=>'binary-conversion','player_name'=>'동점 대표 '.$id,'score'=>1000,'accuracy'=>$id===1?90:95,'duration_seconds'=>20]);
foreach([83,84,85,9999,0] as $id)$wpdb->insert('wp_edu_games_scores',['user_id'=>$id,'game_slug'=>'binary-conversion','player_name'=>'허용하면 안 되는 기록 '.$id,'score'=>9999]);
$ledgerBefore=$f['pdo']->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$writesBefore=$f['database']->writes;
$p=Groups::members('binary-conversion','arcade','');
check(!is_wp_error($p),'actual SDK authorizes the active student membership');
check($p['groups']===[['id'=>'group:103','name'=>'A 가입 비공개']]&&$p['selectedGroup']['id']==='group:103','blank selection picks the first learning context, not publicly visible or merely owned groups');
check($p['pagination']['total']===75&&count($p['standings'])===20,'only existing-account active members with public records are counted, beyond fifty');
check($p['standings'][0]['userId']===2&&$p['standings'][1]['userId']===1,'arcade score then accuracy preserves exact canonical tie ordering');
check($p['mine']===['score'=>0.0,'rank'=>75],'own zero score and exact rank outside the page are preserved');
check($p['overview']['top'][0]['userId']===2&&count($p['overview']['top'])===3&&$p['overview']['participants']===75,'top and participant count share the selected group');
check(max($gateway->reads)===1&&!isset($gateway->reads[9999]),'each distinct public candidate membership is read once; missing accounts are skipped before SDK');
check(count($gateway->reads)===78,'candidate query count is one per unique existing account plus the cached viewer, no roster enumeration');
check(!in_array(76,array_column($p['standings'],'userId'),true),'unplayed group member is not invented as a zero-score row');
check(!str_contains(json_encode($p,JSON_UNESCAPED_UNICODE),'SDK PUBLIC'),'public ranking projection is reused, never assignment-roster names');
$last=Groups::members('binary-conversion','arcade','','group:103',4,20);
check(count($last['standings'])===15&&$last['standings'][14]['userId']===5&&$last['standings'][14]['rank']===75,'last page keeps group ranks and real zero');
check($last['overview']['top']===$p['overview']['top']&&$last['mine']===$p['mine'],'page changes preserve scoped top and personal rank');
$expected=Leaderboard_Service::page('binary-conversion',4,20,range(1,75));
check($last['standings']===$expected['leaderboard'],'group arcade rows exactly reuse the original scoped personal projection');
foreach(['group:101','group:104','group:105','group:107','group:108'] as $group){$error=Groups::members('binary-conversion','arcade','',$group);check(is_wp_error($error)&&$error->data['status']===403,'public labels, other school, unjoined, disabled and deleted group cannot authorize member results');}
foreach(['group:0','group:01','group:-1','group:103 OR 1=1','class:103',[]] as $group){$error=Groups::members('binary-conversion','arcade','',$group);check(is_wp_error($error)&&$error->data['status']===400,'malformed group scope is rejected');}
$gateway->failUser=20;$error=Groups::members('binary-conversion','arcade','','group:103');check(is_wp_error($error)&&$error->data['status']===503,'a peer SDK failure is a visible whole-request failure, never partial ranks');$gateway->failUser=null;
$gateway->cycle=true;$error=Groups::members('binary-conversion','arcade','');check(is_wp_error($error)&&$error->data['status']===503,'repeated membership cursor fails closed');$gateway->cycle=false;
$gateway->afterRead=function($q)use($f){if($q->actorUserId()===20)$f['pdo']->exec("UPDATE group_memberships SET status='left' WHERE group_id=103 AND user_id=5");};
$error=Groups::members('binary-conversion','arcade','');check(is_wp_error($error)&&$error->data['status']===403,'viewer departure during ranking is rejected by final fresh authorization');$gateway->afterRead=null;$f['pdo']->exec("UPDATE group_memberships SET status='active' WHERE group_id=103 AND user_id=5");
$gateway->authorizations=0;$gateway->beforeAuthorize=function($q,$n)use($f){if($n===2)$f['pdo']->exec('UPDATE learning_groups SET enabled=0 WHERE id=103');};
$error=Groups::members('binary-conversion','arcade','');check(is_wp_error($error)&&$error->data['status']===403,'group archive during ranking fails closed');$gateway->beforeAuthorize=null;$f['pdo']->exec('UPDATE learning_groups SET enabled=1 WHERE id=103');
$gateway->authorizations=0;$gateway->beforeAuthorize=function($q,$n)use($f){if($n===2)$f['pdo']->exec('UPDATE learning_groups SET owner_user_id=9 WHERE id=103');};
$error=Groups::members('binary-conversion','arcade','');check(is_wp_error($error)&&$error->data['status']===503,'a changed context revision cannot return ranks from the previous authority snapshot');$gateway->beforeAuthorize=null;$f['pdo']->exec('UPDATE learning_groups SET owner_user_id=3 WHERE id=103');
$GLOBALS['caps']=['edu_games_manage'];$GLOBALS['test_user_id']=3;
$teacher=Groups::members('binary-conversion','arcade','','group:103');check(!is_wp_error($teacher)&&in_array('group:103',array_column($teacher['groups'],'id'),true),'teacher selects only real teaching contexts and revalidates view');
$error=Groups::members('binary-conversion','arcade','','group:105');check(is_wp_error($error)&&$error->data['status']===403,'teacher cannot select another teacher school group');
$empty=Groups::members('binary-conversion','arcade','','group:104');check(!is_wp_error($empty)&&$empty['standings']===[]&&$empty['mine']===null&&$empty['overview']['topScore']===null&&$empty['pagination']['total']===0,'authorized empty group differs from forbidden scope without invented zeros');
$GLOBALS['test_user_id']=83;$GLOBALS['caps']=['edu_games_play'];$noRecords=Groups::members('binary-conversion','arcade','');check($noRecords['selectedGroup']['id']==='group:105','student from another school can choose only own active group');
$GLOBALS['test_user_id']=999;$none=Groups::members('binary-conversion','arcade','');check($none['groups']===[]&&$none['selectedGroup']===null&&$none['standings']===[],'no memberships is an explicit empty state');
$GLOBALS['test_user_id']=5;

// Same shared score rank and public name policy for play runs.
$game='ai-model-lab';$level=array_key_first(EduGames\Play\Catalog::game($game)::levels());$version=EduGames\Play\Catalog::version($game);
foreach([1=>90,2=>100,3=>100,5=>0,83=>500] as $id=>$score)$wpdb->insert('wp_edu_games_learning_runs',['user_id'=>$id,'game_slug'=>$game,'content_version'=>$version,'mode'=>'play','level'=>$level,'score'=>$score]);
$wpdb->insert('wp_edu_games_learning_runs',['user_id'=>5,'game_slug'=>$game,'content_version'=>'old','mode'=>'play','level'=>$level,'score'=>900]);
$play=Groups::members($game,'play',$level,'group:103');
check(!is_wp_error($play)&&array_column($play['standings'],'rank')===[1,1,3,4]&&$play['mine']===['score'=>0.0,'rank'=>4],'play uses original competition ties and exact own zero: '.json_encode([$play,$level,array_column(EduGames\Blocks\Ranking_Page_Renderer::games(),null,'id')[$game]??null],JSON_UNESCAPED_UNICODE));
check($play['standings']===Run_Leaderboard::page($game,$version,'play',$level,1,20,true,[1,2,3,5])['leaderboard'],'play projection is the original shared helper byte-for-byte');
check(!isset($play['standings'][0]['userId'])&&$play['standings'][0]['name']==='도전자','student play rows preserve anonymization');
check(Run_Leaderboard::page($game,$version,'play',$level,1,20,true,[])['pagination']['total']===0,'empty optional play scope never falls back globally');

// Actual verified-arcade source preserves its elapsed/wrong tie keys.
$wpdb->db->exec('CREATE TABLE wp_edu_games_arcade_runs(id INTEGER PRIMARY KEY,user_id INTEGER,game_slug TEXT,pack TEXT,status TEXT,score INTEGER,elapsed_ms INTEGER,wrong_count INTEGER,created_at TEXT)');
$pack=EduGames\Arcade\Repository::pack('cipher-vault','standard');
foreach([[1,100,1000,0],[2,100,1000,0],[3,90,500,0],[5,0,900,2],[83,999,1,0]] as [$id,$score,$elapsed,$wrong])$wpdb->insert('wp_edu_games_arcade_runs',['user_id'=>$id,'game_slug'=>'cipher-vault','pack'=>$pack,'status'=>'finished','score'=>$score,'elapsed_ms'=>$elapsed,'wrong_count'=>$wrong]);
$wpdb->insert('wp_edu_games_arcade_runs',['user_id'=>1,'game_slug'=>'cipher-vault','pack'=>'old','status'=>'finished','score'=>9999,'elapsed_ms'=>0,'wrong_count'=>0]);
$verified=Groups::members('cipher-vault','verified-arcade','standard','group:103');
check(!is_wp_error($verified)&&array_column($verified['standings'],'rank')===[1,1,3,4]&&$verified['mine']['score']===0,'verified arcade keeps native shared tie ranking and true zero');
check($verified['standings']===EduGames\Arcade\Repository::ranking('cipher-vault','standard',1,20,[1,2,3,5])['leaderboard'],'verified arcade uses original pack, canonical row and public projection');
check(EduGames\Arcade\Repository::ranking('cipher-vault','standard',1,20,[])['pagination']['total']===0,'empty optional arcade scope never becomes global');

// Only solo, qualified, finished typing runs; rubric evaluations remain private.
$wpdb->db->exec('DROP TABLE wp_edu_games_typing_runs');
$wpdb->db->exec('CREATE TABLE wp_edu_games_typing_runs(id INTEGER PRIMARY KEY,token TEXT,user_id INTEGER,evaluation_id INTEGER,attempt_no INTEGER,challenge TEXT,version TEXT,status TEXT,revision INTEGER DEFAULT 0,last_request TEXT,metrics_json TEXT,deadline_at TEXT,effective_cpm REAL,input_accuracy REAL,qualified INTEGER,started_at TEXT,completed_at TEXT)');
$sample=EduGames\Typing\Service::samples()[0]['id'];$typingVersion=EduGames\Typing\Rules::VERSION;
$row=['evaluation_id'=>0,'attempt_no'=>1,'challenge'=>$sample,'version'=>$typingVersion,'status'=>'finished','qualified'=>1,'deadline_at'=>'2026-01-01 00:00:00','completed_at'=>'2026-01-01 00:00:00'];
foreach([[1,100,90],[2,100,95],[3,100,95],[5,0,100],[83,999,100]] as [$id,$cpm,$accuracy])$wpdb->insert('wp_edu_games_typing_runs',$row+['user_id'=>$id,'effective_cpm'=>$cpm,'input_accuracy'=>$accuracy,'metrics_json'=>json_encode(['effectiveCpm'=>$cpm,'inputAccuracy'=>$accuracy,'durationSeconds'=>60])]);
foreach([['user_id'=>6,'evaluation_id'=>4],['user_id'=>7,'qualified'=>0],['user_id'=>8,'version'=>'old'],['user_id'=>9,'challenge'=>$sample.':space-enter']] as $delta)$wpdb->insert('wp_edu_games_typing_runs',array_replace($row,['effective_cpm'=>1000,'input_accuracy'=>100,'metrics_json'=>json_encode(['effectiveCpm'=>1000,'inputAccuracy'=>100,'durationSeconds'=>60])],$delta));
$typing=Groups::members('code-typing','typing-v5',$sample,'group:103');
check(!is_wp_error($typing)&&$typing['pagination']['total']===4&&array_column($typing['standings'],'rank')===[1,1,3,4],'typing respects solo/qualified/version/challenge and native CPM+accuracy ties');
check($typing['standings']===EduGames\Typing\Service::leaderboard($sample,1,20,$typingVersion,'enter',[1,2,3,5])['leaderboard'],'typing reuses native best selection and privacy projection');
check($typing['mine']['rank']===4&&$typing['mine']['score']===0&&!isset($typing['standings'][0]['userId'])&&$typing['standings'][0]['name']==='도전자','typing own zero and anonymization remain unchanged');
check(EduGames\Typing\Service::leaderboard($sample,1,20,$typingVersion,'enter',[])['pagination']['total']===0,'empty optional typing scope never becomes global');
check(Run_Leaderboard::page($game,$version,'play',$level,1,20,true)===Run_Leaderboard::page($game,$version,'play',$level,1,20,true,null),'null play scope preserves legacy output exactly');
check(EduGames\Arcade\Repository::ranking('cipher-vault','standard',1,20)===EduGames\Arcade\Repository::ranking('cipher-vault','standard',1,20,null),'null arcade scope preserves legacy output exactly');
check(EduGames\Typing\Service::leaderboard($sample,1,20,$typingVersion,'enter')===EduGames\Typing\Service::leaderboard($sample,1,20,$typingVersion,'enter',null),'null typing scope preserves legacy output exactly');
check(Run_Leaderboard::page($game,$version,'play',$level,1,20,true,['1',0,-1])['pagination']['total']===0,'invalid play IDs are not cast to a wider scope');
check(EduGames\Arcade\Repository::ranking('cipher-vault','standard',1,20,[1,1,'2',-1])['pagination']['total']===1,'arcade user scope accepts positive integers only and deduplicates');
check(EduGames\Typing\Service::leaderboard($sample,1,20,$typingVersion,'enter',['1',0,-1])['pagination']['total']===0,'invalid typing IDs never become global');
foreach(range(201,320) as $id){$f['pdo']->prepare('INSERT INTO learning_groups(id,name,slug,visibility,owner_user_id,school_id) VALUES (?,?,?,?,?,?)')->execute([$id,'참여 그룹 '.$id,'boundary-'.$id,'private',3,10]);$insert->execute([$id,5,'active']);}
$manyGroups=Groups::members('binary-conversion','arcade','','group:320');
check(!is_wp_error($manyGroups)&&count($manyGroups['groups'])===121&&$manyGroups['selectedGroup']['id']==='group:320'&&$manyGroups['mine']===['score'=>0.0,'rank'=>1],'active membership options beyond the first SDK hundred remain selectable without zero invention');
$f['pdo']->exec('DELETE FROM group_memberships WHERE group_id BETWEEN 201 AND 320');$f['pdo']->exec('DELETE FROM learning_groups WHERE id BETWEEN 201 AND 320');
check(Controller::get_group_members(new Request('', ['game'=>'binary-conversion','variant'=>'arcade','group_id'=>'group:103','page'=>4,'perPage'=>20]))['standings']===$last['standings'],'REST delegates the same authorized public projection');
$GLOBALS['caps']=[];$error=Groups::members('binary-conversion','arcade','');check(is_wp_error($error)&&$error->data['status']===403,'service also rejects missing addon access outside the REST dispatcher');$GLOBALS['caps']=['edu_games_play'];
$wpdb->fail=true;check(is_wp_error(Groups::members('binary-conversion','arcade','')),'score read failure is not successful emptiness');$wpdb->fail=false;
check($f['database']->writes===$writesBefore&&$f['pdo']->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$ledgerBefore,'ranking never writes platform memberships');
$fixtures=['arcade'=>$p,'play'=>$play,'verifiedArcade'=>$verified,'typing'=>$typing,'teacher'=>$teacher,'empty'=>$empty,'noGroups'=>$none,
    'config'=>['student'=>5,'teacher'=>3,'group'=>'group:103','emptyTeacherGroup'=>'group:104','forbiddenStudentGroup'=>'group:105','play'=>['game'=>$game,'variant'=>'play','level'=>$level],'typing'=>['game'=>'code-typing','variant'=>'typing-v5','level'=>$sample]]];
Runtime_Bridge::reset();
echo 'PASS: '.($checks-$start)." group-member actual-SDK/SQL boundary, native projection and tie checks.\n";
if(in_array('--emit-fixtures',$argv??[],true))echo 'OJ_GROUP_MEMBER_FIXTURES:'.json_encode($fixtures,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
if(($argv[1]??'')==='--request'){
    $input=json_decode($argv[2]??'{}',true,16,JSON_THROW_ON_ERROR);$actor=$input['actor']??5;
    if(!in_array($actor,[3,5],true)||!is_array($input['query']??[]))throw new InvalidArgumentException('Only the isolated student/teacher fixtures are available.');
    $GLOBALS['test_user_id']=$actor;$GLOBALS['caps']=$actor===3?['edu_games_manage']:['edu_games_play'];Runtime_Bridge::reset($runtime);
    $response=Controller::get_group_members(new Request('', $input['query']??[]));
    $result=is_wp_error($response)?['status'=>$response->data['status'],'body'=>['code'=>$response->code,'message'=>$response->message,'data'=>$response->data]]:['status'=>200,'body'=>$response];
    Runtime_Bridge::reset();echo 'OJ_GROUP_MEMBER_RESPONSE:'.json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
