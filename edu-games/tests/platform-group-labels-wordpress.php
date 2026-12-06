<?php
declare(strict_types=1);

// Actual WordPress filter dispatch, platform GroupService/repository SQL and
// ContextGateway, then the unchanged EDU aggregate. All data is disposable.
$wordpress=getenv('OJ_VISIBLE_GROUP_LABELS_WORDPRESS');
if(!is_string($wordpress)||!is_file(rtrim($wordpress,'/\\').'/wp-includes/plugin.php'))throw new RuntimeException('Set OJ_VISIBLE_GROUP_LABELS_WORDPRESS to the local WordPress source checkout.');
require rtrim($wordpress,'/\\').'/wp-includes/plugin.php';
require __DIR__.'/v1.php';
require dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/tests/Fixtures/visible-group-labels.php';

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Groups\Group_Ranking_Service;

function wp_salt($scheme=''):string{return 'isolated-visible-group-labels-only';}

$startChecks=$checks;
$f=visibleGroupLabelsFixture();
$insert=$f['pdo']->prepare('INSERT INTO group_memberships (group_id,user_id,status) VALUES (?,?,?)');
foreach([10=>101,11=>102,12=>104,13=>105,14=>110,15=>111,17=>106,18=>113,19=>114,20=>115] as $user=>$group)$insert->execute([$group,$user,'active']);
$runtime=new class($f['gateway']) implements Api\AddonRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->gateway;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
};
Runtime_Bridge::reset($runtime);
$GLOBALS['test_user_id']=5;$GLOBALS['caps']=['edu_games_play'];$f['accounts']->select(5);
$before=Group_Ranking_Service::page('binary-conversion','arcade','',1,100);
check(!is_wp_error($before),'actual context gateway supplies a valid pre-filter ranking');
$membershipBefore=$f['pdo']->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$writesBefore=$f['database']->writes;
$f['handler']->connect();$f['handler']->connect();
check(count($GLOBALS['wp_filter']['oj_platform_visible_group_labels']->callbacks[10])===1,'official metadata callback is registered once in actual WP_Hook');
$fixtures=[];
foreach(['student'=>5,'admin'=>1,'schoolManager'=>4] as $role=>$actor){
    $GLOBALS['test_user_id']=$actor;$f['accounts']->select($actor);
    $page=Group_Ranking_Service::page('binary-conversion','arcade','',1,100);
    check(!is_wp_error($page),$role.' actual API/SQL ranking succeeds');
    $fixtures[$role]=$page;
}
$names=array_column($fixtures['student']['standings'],'groupName');
foreach(['A 공개 학급','A 코드 학급','A 가입 비공개','내 비공개 그룹',str_repeat('긴그룹명',50),'한빛 학급 이름'] as $name)check(in_array($name,$names,true),'student sees the exact authorized ledger name: '.$name);
foreach(['A 미가입 비공개','B 다른 학교 공개','B 비공개','관리자 소유 비공개','교사 운영 비공개'] as $name)check(!in_array($name,$names,true),'student cannot see unrelated/other-school group name: '.$name);
check($fixtures['student']['mine']['groupName']==='A 가입 비공개','own summary retains canonical active-membership name');
check(array_column($before['standings'],'averageScore')===array_column($fixtures['student']['standings'],'averageScore')&&array_column($before['standings'],'rank')===array_column($fixtures['student']['standings'],'rank')&&array_column($before['standings'],'memberCount')===array_column($fixtures['student']['standings'],'memberCount'),'actual display filter changes no average, tie rank or member count');
check(!array_filter($fixtures['admin']['standings'],static fn($row)=>$row['nameVisibility']!=='visible'),'site operator keeps all officially managed group names');
$schoolNames=array_column($fixtures['schoolManager']['standings'],'groupName');
foreach(['B 다른 학교 공개','B 비공개','관리자 소유 비공개'] as $name)check(in_array($name,$schoolNames,true),'school administrator keeps authorized B-school name');
check(!in_array('A 공개 학급',$schoolNames,true),'B-school administrator cannot discover unrelated A-school group names');
check($f['database']->writes===$writesBefore&&$membershipBefore===$f['pdo']->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'read-only metadata never changes membership or the native group repository');
foreach($fixtures as $page)foreach($page['standings'] as $row)check(!isset($row['groupId'],$row['userId']),'ranking does not expose internal group/member identifiers');
Runtime_Bridge::reset();
echo "PASS: ".($checks-$startChecks)." actual WP_Hook + platform GroupService/repository/ContextGateway + EDU aggregate label boundary checks.\n";
if(in_array('--emit-label-fixtures',$argv??[],true))echo 'OJ_GROUP_LABEL_FIXTURES:'.json_encode($fixtures,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
