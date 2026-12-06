<?php
declare(strict_types=1);

// Executes the actual group aggregate over SQLite and the installed public SDK.
// Membership and identity are explicit fixtures, never an operating school.
require __DIR__.'/v1.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Groups\Group_Ranking_Service as Groups;
use EduGames\Rest\Controllers\Leaderboard_Controller as Leaderboard;
use EduGames\Addon\AiModelLab\Runtime_Bridge;

function wp_salt($scheme = ''): string { return 'isolated-group-ranking-fixture'; }
function apply_filters($hook,$seed,...$args) {
    if($hook!=='oj_platform_visible_group_labels')return $seed;
    [$actor,$candidates]=$args;
    check($seed===[]&&$actor===get_current_user_id(),'visible-name filter receives the current actor and an empty seed');
    check(count($candidates)<=200&&count($candidates)===count(array_unique($candidates))&&!array_filter($candidates,static fn($id)=>preg_match('/^group:[1-9][0-9]*$/D',$id)!==1),'only at most two hundred exact aggregated group identifiers are sent to display metadata');
    $GLOBALS['group_label_calls'][]=$candidates;
    if(!empty($GLOBALS['group_label_failure']))throw new RuntimeException('Display catalogue unavailable');
    return $GLOBALS['group_label_map']??[];
}
$startChecks = $checks;
$gateway = new class implements Api\AddonContextGatewayV1, Api\AddonLearningContextGatewayV1 {
    public bool $fail = false;
    public bool $repeatCursor = false;
    public int $reads = 0;
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $query): Api\AddonContextPageV1 {
        ++$this->reads;
        check($query->limit() === 100 && $query->types() === ['group'], 'bounded group-only SDK query');
        if ($this->fail) return new Api\AddonContextPageV1(false, [], '', new Api\AddonApiProblemV1('addon_context_denied', 'denied', 'fixture', false));
        if ($query->cursor() === '') return new Api\AddonContextPageV1(true, [
            new Api\AddonContextSummaryV1('group', 'archived', '비공개 보관 그룹', 'inactive', 'r1'),
            new Api\AddonContextSummaryV1('group', 'disabled', '비활성 그룹', 'active', 'r1', ['enabled'=>false]),
        ], 'next', null);
        $id = 'group:'.(int)ceil($query->actorUserId()/3);
        return new Api\AddonContextPageV1(true, [new Api\AddonContextSummaryV1('group', $id, '정보 '.substr($id,6).'반', 'active', 'r1')], $this->repeatCursor ? 'next' : '', null);
    }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $query): Api\AddonContextPageV1 {
        if (in_array($query->actorUserId(),[900,901],true)) {
            $ids=$query->actorUserId()===900?range(1,61):range(1,4);
            return new Api\AddonContextPageV1(true,array_map(static fn($id)=>new Api\AddonContextSummaryV1('group','group:'.$id,'정보 '.$id.'반','active','r1'),$ids),'',null);
        }
        return new Api\AddonContextPageV1(true, [new Api\AddonContextSummaryV1('group', 'group:2', '담당 그룹', 'active', 'r1')], '', null);
    }
    public function authorize(Api\AddonContextAccessRequestV1 $request): Api\AddonContextAccessDecisionV1 { throw new LogicException('unused'); }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $request): Api\AddonContextSnapshotResultV1 { throw new LogicException('unused'); }
};
$runtime = new class($gateway) implements Api\AddonRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $gateway) {}
    public function contexts(): Api\AddonContextGatewayV1 { return $this->gateway; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
};
Runtime_Bridge::reset($runtime);
$wpdb->insert('wp_edu_games_scores', ['user_id'=>181,'game_slug'=>'binary-conversion','player_name'=>'zero participant','score'=>0]);
$page = Groups::page('binary-conversion', 'arcade', '', 1, 100);
check(!is_wp_error($page) && $page['pagination']['total']===61 && count($page['standings'])===61, 'all sixty-one active groups reachable beyond the old fifty-row boundary');
$first = $page['standings'][0]; $last = $page['standings'][60];
check($first['memberCount']===3 && $first['totalScore']===534.0 && $first['averageScore']===178.0, 'one personal best per member; lower repeated attempts never increase the average');
check($last['memberCount']===1 && $last['averageScore']===0.0 && $last['rank']===61, 'zero-score group remains ranked');
check($page['mine']['groupName']==='정보 3반' && $page['mine']['isMine']===true, 'own active membership uses the official human label, never the context identifier');
$text = json_encode($page, JSON_UNESCAPED_UNICODE);
check(!str_contains($text, '비공개 보관') && !str_contains($text, '비활성 그룹'), 'archived and disabled groups excluded');
check(!isset($first['userId']) && !isset($first['groupId']) && $first['groupName']==='이름 비공개 그룹' && $first['nameVisibility']==='private' && preg_match('/^[A-F0-9]{6}$/D',$first['groupAlias'])===1, 'unrelated identities stay private; the comparison alias is never presented as a real group name');
check(count(array_filter($page['standings'], fn($row)=>$row['groupName']==='담당 그룹'))===1, 'authorized teacher group name retained');
$GLOBALS['group_label_map']=['group:1'=>'알고리즘 탐험대','group:4'=>'CS-2026-A','group:2'=>'기존 담당 이름 덮어쓰기 시도','group:999999'=>'후보 밖 비공개 이름','class:1'=>'잘못된 타입 이름','group:5'=>'공개 모둠 '.str_repeat('데이터 탐구 ',15).'끝','group:6'=>['invalid']];
$publicPage=Groups::page('binary-conversion','arcade','',1,100);
check(count(array_filter($publicPage['standings'],static fn($row)=>$row['groupName']==='알고리즘 탐험대'))===1,'platform-visible same-school public group uses the official human name');
check(count(array_filter($publicPage['standings'],static fn($row)=>$row['groupName']==='CS-2026-A'))===1,'a legitimate code-shaped group name remains exact, not classified by its spelling');
check(count(array_filter($publicPage['standings'],static fn($row)=>$row['groupName']===$GLOBALS['group_label_map']['group:5']))===1,'a permitted human name longer than eighty characters is not truncated or replaced by an identifier');
check(count(array_filter($publicPage['standings'],static fn($row)=>$row['groupName']==='담당 그룹'))===1,'existing authorized teaching labels take precedence over enrichment');
check(!str_contains(json_encode($publicPage,JSON_UNESCAPED_UNICODE),'후보 밖')&&!str_contains(json_encode($publicPage,JSON_UNESCAPED_UNICODE),'잘못된 타입'),'extra metadata cannot inject unknown candidate or non-group names');
check(array_column($publicPage['standings'],'averageScore')===array_column($page['standings'],'averageScore')&&array_column($publicPage['standings'],'rank')===array_column($page['standings'],'rank')&&array_column($publicPage['standings'],'memberCount')===array_column($page['standings'],'memberCount'),'visible-name enrichment never changes average, ties, rank or membership totals');
check(count(array_filter($publicPage['standings'],static fn($row)=>$row['nameVisibility']==='private'))===56,'unapproved group labels remain private');
$labelFixtures=['student'=>$publicPage,'beforeStudent'=>$page];
$GLOBALS['test_user_id']=900;
$adminPage=Groups::page('binary-conversion','arcade','',1,100);
check(!is_wp_error($adminPage)&&count($adminPage['standings'])===61,'site-manager authorized group catalog is complete');
check(count(array_filter($adminPage['standings'],static fn($row)=>preg_match('/^정보 [0-9]+반$/u',$row['groupName'])===1))===61,'every officially authorized manager group retains its human name');
check(array_column($adminPage['standings'],'averageScore')===array_column($page['standings'],'averageScore'),'display authorization never changes ranking values/order');
$labelFixtures['admin']=$adminPage;
$GLOBALS['test_user_id']=901;
$schoolPage=Groups::page('binary-conversion','arcade','',1,100);
check(count(array_filter($schoolPage['standings'],static fn($row)=>preg_match('/^정보 [1-4]반$/u',$row['groupName'])===1))===4,'school-manager authorized catalog labels stay visible');
check(count(array_filter($schoolPage['standings'],static fn($row)=>$row['nameVisibility']==='private'))===56,'groups outside school-manager catalog retain existing pseudonym protection');
$labelFixtures['schoolManager']=$schoolPage;
$GLOBALS['test_user_id']=7;
$GLOBALS['group_label_failure']=true;check(is_wp_error(Groups::page('binary-conversion','arcade','')),'display catalog failure is visible rather than falsely anonymized as a successful empty lookup');$GLOBALS['group_label_failure']=false;
$tail = Groups::page('binary-conversion', 'arcade', '', 4, 20);
check($tail['pagination']['total']===61 && count($tail['standings'])===1 && $tail['standings'][0]['rank']===61, 'last page retains global rank and zero-score member');
$api = Leaderboard::get_group_standings(new Request('', ['game'=>'binary-conversion','variant'=>'arcade','level'=>'','page'=>4,'perPage'=>20]));
check($api['standings']===$tail['standings'], 'REST uses the same aggregate and paging contract');
check(is_wp_error(Groups::page('binary-conversion', 'unknown', '')), 'unknown grouping mode rejected');
check(is_wp_error(Leaderboard::get_group_standings(new Request('', ['game'=>'character-code']))), 'retired game cannot reopen via group endpoint');
$gateway->fail=true; check(is_wp_error(Groups::page('binary-conversion','arcade','')), 'membership failure is not an empty success'); $gateway->fail=false;
$gateway->repeatCursor=true; check(is_wp_error(Groups::page('binary-conversion','arcade','')), 'repeated membership cursor fails closed'); $gateway->repeatCursor=false;
$wpdb->fail=true; check(is_wp_error(Groups::page('binary-conversion','arcade','')), 'score query failure remains visible'); $wpdb->fail=false;
Runtime_Bridge::reset(); check(is_wp_error(Groups::page('binary-conversion','arcade','')), 'missing platform group gateway fails closed');
$GLOBALS['caps']=[]; check(!Leaderboard::can_read_leaderboard(), 'unprivileged viewer denied');
$GLOBALS['caps']=['edu_games_manage']; check(Leaderboard::can_read_leaderboard(), 'explicit teacher oversight capability allowed'); unset($GLOBALS['caps']);
Runtime_Bridge::reset($runtime);
for($user=184;$user<=642;$user++)$wpdb->insert('wp_edu_games_scores',['user_id'=>$user,'game_slug'=>'binary-conversion','player_name'=>'boundary participant','score'=>0]);
$GLOBALS['group_label_map']['group:214']='마지막 공개 그룹';$GLOBALS['group_label_calls']=[];
$largePage=Groups::page('binary-conversion','arcade','',3,100);
check(!is_wp_error($largePage)&&$largePage['pagination']['total']===214,'over two hundred aggregate groups are still reachable');
check(array_map('count',$GLOBALS['group_label_calls'])===[200,14],'visible metadata is queried in bounded candidate chunks without truncating later groups');
check(count(array_filter($largePage['standings'],static fn($row)=>$row['groupName']==='마지막 공개 그룹'))===1,'authorized human name beyond the first metadata chunk is not replaced by a code');
Runtime_Bridge::reset();

echo 'PASS: '.($checks-$startChecks)." platform-group boundary/SQL checks; SDK membership is a fixture, not a live school.\n";
if(in_array('--emit-label-fixtures',$argv??[],true))echo 'OJ_GROUP_LABEL_FIXTURES:'.json_encode($labelFixtures,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
