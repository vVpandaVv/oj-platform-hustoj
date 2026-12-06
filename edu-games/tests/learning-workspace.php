<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Addon\Learning_Workspace;
use EduGames\Typing\{Repository,Rules};

$wpdb=new Typing_Test_DB();
// SQLite JSON_EXTRACT already unquotes scalar strings. Supply the remaining MySQL JSON predicates.
$function=method_exists($wpdb->db,'createFunction')?'createFunction':'sqliteCreateFunction';
$wpdb->db->$function('JSON_UNQUOTE',static fn($x)=>$x,1);
$wpdb->db->$function('JSON_CONTAINS',static fn($doc,$s)=>in_array($s,json_decode($doc,true)??[],true)?1:0,2);
$wpdb->db->$function('JSON_TYPE',static fn($s)=>str_starts_with($s,'[')?'ARRAY':'OBJECT',1);
$wpdb->db->$function('CONCAT',static fn(...$v)=>implode('',$v),-1);
typing_test_runtime(static function($r){
    $teacher=$r->actorUserId()===1 && $r->operation()==='report';
    $student=$r->actorUserId()===7 && $r->learnerUserId()===7 && $r->operation()==='participate';
    $ok=$r->contextType()==='group' && in_array($r->contextId(),$teacher?['group:1','group:2']:['group:1'],true) && ($teacher||$student);
    return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group',$r->contextId(),'반','active','r1',$teacher?'owner':'member'):null,'workspace-test');
});
function ck($ok,$text){global $wpdb;if(!$ok)throw new RuntimeException($text.' '.$wpdb->last_error);}
$context=static fn($type,$id,$label)=>['type'=>$type,'id'=>$type.':'.$id,'label'=>$label,'revision'=>'r1'];
$one=$context('group',1,'동명');$two=$context('group',2,'동명');$class=$context('class',1,'동명');
foreach([[1,1,'open',[$one,$two]],[2,1,'closed',[$one]],[3,1,'draft',[$one]],[4,22,'open',[$one]],[5,1,'open',[$class]]] as [$id,$owner,$status,$contexts]){
    $wpdb->insert(Repository::table('evaluations'),['id'=>$id,'owner_id'=>$owner,'status'=>$status,'title'=>'평가 '.$id,'config_json'=>json_encode(['contexts'=>$contexts,'version'=>Rules::VERSION])]);
}
foreach([[1,7,['group:1'=>'동명']],[1,8,['group:2'=>'동명']],[1,9,['동명']],[2,7,['동명']],[3,7,['동명']],[4,8,['동명']],[5,7,['동명']]] as [$id,$user,$refs]){
    $wpdb->insert(Repository::table('targets'),['evaluation_id'=>$id,'user_id'=>$user,'groups_json'=>json_encode($refs)]);
}
foreach([[1,7,1,0,900,75],[1,7,2,1,220,96],[0,7,1,1,999,100],[2,8,1,1,800,99]] as [$id,$user,$n,$qualified,$cpm,$accuracy]){
    $wpdb->insert(Repository::table('runs'),['evaluation_id'=>$id,'user_id'=>$user,'attempt_no'=>$n,'status'=>'finished','version'=>Rules::VERSION,'qualified'=>$qualified,'effective_cpm'=>$cpm,'input_accuracy'=>$accuracy]);
}
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$q=['scope'=>'assessments','actor_id'=>1,'teacher'=>true,'class_id'=>1,'group_ids'=>[1,2,3],'ref'=>'','limit'=>100,'offset'=>0];
$ask=static fn($change=[])=>Learning_Workspace::query(array_replace($q,$change));
$rows=$ask();ck(array_column($rows,'student_id')===[7,8,7],'exact assigned groups, no ambiguous legacy, draft, class or other owner');
ck(array_column($rows,'state')===['submitted','not_started','not_submitted'],'finished measurement is submitted until teacher confirmation; missing is not zero');
ck(array_column($rows[0]['metrics'],'value')===[220.0,96.0]&&!isset($rows[0]['score'])&&!isset($rows[1]['metrics']),'native best metrics');
ck($ask(['offset'=>1,'limit'=>1])===[$rows[1]],'SQL paging');
$choices=$ask(['scope'=>'choices']);ck(count($choices)===3&&!isset($choices[0]['student_id']),'distinct choices');
ck($ask(['scope'=>'resolve','ref'=>'typing:1:2'])===[$choices[1]],'exact scoped resolve');
$GLOBALS['caps'][]='edu_games_play';
$generic=$ask(['scope'=>'choices','group_ids'=>[]]);
$ids=array_column($generic,'ref');
$catalog=edu_games_registry()->catalog(false);
ck(in_array('game:cipher-vault',$ids,true) && in_array('game:code-typing',$ids,true) && !in_array('game:data-structure-lab',$ids,true) && !in_array('game:character-code',$ids,true),'hub catalog includes native games but not removed or legacy entries');
$resolve=['scope'=>'resolve','ref'=>'game:cipher-vault'];
$vault=['ref'=>'game:cipher-vault','title'=>$catalog['cipher-vault']['title'],'kind'=>'교육 게임','url'=>'/oj-addons/edu-games/games/cipher-vault','group_id'=>0];
ck($ask($resolve)===[$vault] && in_array($vault,$generic,true),'lesson material is an exact generic catalog link');
ck($ask(['scope'=>'choices'])===array_merge($generic,$choices),'games and typing share one ordered provider');
ck($ask(['scope'=>'choices','offset'=>count($generic)-1,'limit'=>2])===[end($generic),$choices[0]],'page crossing game and evaluation boundary');
ck($ask(['scope'=>'choices','offset'=>count($generic)+1,'limit'=>1])===[$choices[1]],'later pages retain SQL offset');
ck(!$ask(['scope'=>'choices','offset'=>1000]) && !$ask(['scope'=>'choices','limit'=>0]),'empty page past end or zero limit');

// Keep the surrounding roster tests unchanged; these evaluations and WP designs exist only for mixed paging.
$wpdb->db->beginTransaction();
try {
    $post=$wpdb->db->prepare("INSERT INTO wp_posts VALUES (?, 'oj_lab_design', ?, ?, ?, ?, 'Game design')");
    foreach ([[1,'private',1,'edu-games','2026-01-01'],[2,'private',1,'edu-games','2026-02-01'],[3,'private',1,'edu-games','2026-01-01'],
        [4,'private',2,'edu-games','2026-03-01'],[5,'draft',1,'edu-games','2026-03-01'],[6,'private',1,'EDU-GAMES','2026-03-01']] as $args) $post->execute($args);
    $evaluation=$wpdb->db->prepare("INSERT INTO wp_edu_games_typing_evaluations(id,owner_id,status,title,config_json) VALUES (?,1,'open','Typing',?)");
    $target=$wpdb->db->prepare('INSERT INTO wp_edu_games_typing_targets VALUES (?,7,?)');
    for ($i=1000;$i<1520;++$i) {
        $evaluation->execute([$i,json_encode(['contexts'=>[$one],'version'=>Rules::VERSION])]);
        $target->execute([$i,json_encode(['group:1'=>'동명'])]);
    }
    $page=static function (int $offset,int $limit,int $maxDesignReads,?int $typingOffset,array $groups=[1,2]) use ($wpdb,$ask): array {
        $wpdb->queries=[];
        $rows=$ask(['scope'=>'choices','offset'=>$offset,'limit'=>$limit,'group_ids'=>$groups]);
        $designReads=$typingReads=0;
        foreach ($wpdb->queries as $sql) {
            if (str_contains($sql,'wp_posts')) {
                ++$designReads;
                ck(preg_match('/SELECT ID, post_title FROM .*? LIMIT (\d+) OFFSET \d+$/s',$sql,$m)
                    && (int)$m[1] <= ($designReads === 1 ? $limit : 1), 'only bounded title reads or single-row probes');
            }
            if (str_contains($sql,'wp_edu_games_typing_evaluations')) {
                ++$typingReads;
                ck($typingOffset !== null && str_ends_with($sql,' OFFSET '.$typingOffset),'exact residual SQL offset: '.$typingOffset);
            }
        }
        ck($designReads <= $maxDesignReads && $typingReads === (int)($typingOffset !== null),'bounded composite query count');
        return array_column($rows,'ref');
    };
    $g=count($generic);
    ck($page(0,1,0,null)===[$ids[0]],'game-only page does not query designs or typing');
    ck($page($g-1,7,1,0)===[$ids[$g-1],'design:2','design:3','design:1','typing:1:1','typing:1:2','typing:2:1'],
        'one page spans all three sources, with private owned designs sorted by date then ID');
    ck($page($g+1,1,1,null)===['design:3'],'design-only page does not query typing');
    ck($page($g+2,2,1,0)===['design:1','typing:1:1'],'page crosses from the last design to the first typing assignment');
    ck($page($g+3,2,4,0)===['typing:1:1','typing:1:2'],'exact design boundary starts typing at zero');
    ck($page($g+3+503,2,5,503)===['typing:1500:1','typing:1501:1'],'deep typing page skips exactly the games and three eligible designs');
    ck($page(1000000,2,5,1000000-$g-3)===[] && $page(1000000,2,1,null,[])===[],
        'very deep offset does not grow probe count; no count probes at all without typing groups');
    for ($i=100;$i<297;++$i) $post->execute([$i,'private',1,'edu-games','2026-04-01']);
    ck($page($g+155,2,1,null)===['design:141','design:140'], 'deep design page is one bounded read');
    ck($page($g+200+503,2,18,503)===['typing:1500:1','typing:1501:1'],
        'a larger non-power-of-two design prefix does not shift typing rows or require a linear scan');
    $GLOBALS['caps']=['edu_games_play'];
    ck($page($g,5,0,null)===[],'play-only teacher cannot read another capability tier of designs or typing evaluations');
} finally {
    $wpdb->db->rollBack();
    $GLOBALS['caps']=['edu_games_manage','edu_games_play'];
}
$wpdb->db->exec("INSERT INTO wp_edu_games_scores VALUES (1,'cipher-vault',90,7)");
ck($ask()===$rows && !$ask(['ref'=>'game:cipher-vault']) && !$ask(['group_ids'=>[]]),'visits, leaderboard scores and generic game refs are not assessments');
$GLOBALS['options']['edu_games_closed_games']=['cipher-vault'];
ck(!$ask($resolve) && !in_array('game:cipher-vault',array_column($ask(['scope'=>'choices']),'ref'),true),'closed games are not materials even for teacher with preview');
unset($GLOBALS['options']['edu_games_closed_games']);
foreach (['game:ranking','game:character-code','game:data-extraction','game:cipher-vault/','game:CIPHER-VAULT','unknown'] as $ref) ck(!$ask(['scope'=>'resolve','ref'=>$ref]),'exact live game only: '.$ref);
$GLOBALS['caps']=['edu_games_manage'];
ck(!$ask($resolve),'teacher without play capability cannot open game');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];
$self=['teacher'=>false,'actor_id'=>7];
ck($ask($self+$resolve)===[$vault] && !$ask($resolve) && !$ask($self+['scope'=>'choices']), 'learner may resolve for self, not list teacher choices or impersonate');
$GLOBALS['caps']=[];
ck(!$ask($self+$resolve),'revoked student play capability');
$GLOBALS['caps']=['edu_games_play'];
ck(count($ask($self))===2&&$ask($self)[0]['url']==='/oj-addons/edu-games/games/code-typing?evaluation=1','own targeted assessments');
ck(!$ask($self+['scope'=>'resolve','ref'=>'typing:1:2'])&&!$ask(['actor_id'=>7])&&!$ask(),'actor, role and group denial');
$wpdb->db->exec("UPDATE wp_edu_games_typing_evaluations SET status='draft' WHERE id=1");
ck(!$ask($self+['scope'=>'resolve','ref'=>'typing:1:1']),'unpublished resolve');
$GLOBALS['options']['edu_games_closed_games']=['code-typing'];
ck(!$ask($self),'closed game');
unset($GLOBALS['options']['edu_games_closed_games']);
function safeFailure(callable $query): void {
    try {$query();} catch (RuntimeException $e) {
        ck($e->getMessage()==='교육 게임 작업공간을 조회하지 못했습니다.' && $e->getPrevious()===null,'only a sanitized error may reach core');
        return;
    }
    throw new RuntimeException('Expected unavailable, not an empty page.');
}
$wpdb->fail=true;safeFailure(fn()=>$ask($self));ck($ask($self+['group_ids'=>[3]])===[],'denial must not query unavailable storage');$wpdb->fail=false;
typing_test_runtime(static fn()=>throw new LogicException('private gateway detail'));safeFailure(fn()=>$ask($self));
ck($ask($self+$resolve)===[$vault],'game resolution does not need typing roster or storage');
typing_test_runtime(static fn()=>new Api\AddonContextAccessDecisionV1(false,'addon_context_unavailable',null,'workspace-test'));safeFailure(fn()=>$ask($self));

require __DIR__.'/fixtures/fake-school-gateway.php';
$school=new class extends Edu_Games_Fake_School_Gateway {
    public string $failure='';
    public function schoolKeysOf(int $userId): array {
        if ($this->failure!=='') throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1($this->failure,'private detail','workspace-test',false));
        return parent::schoolKeysOf($userId);
    }
};
EduGames\Addon\AiModelLab\Runtime_Bridge::reset(new class($school) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function schools(): Api\AddonSchoolGatewayV1 {return $this->gateway;}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 {throw new LogicException('unused');}
    public function contexts(): Api\AddonContextGatewayV1 {throw new LogicException('unexpected roster request');}
    public function aiTasks(): Api\AddonAiTaskGatewayV1 {throw new LogicException('unused');}
});
$school->saveSchoolDefault(7,'game_visibility','게임 공개',5,['cipher-vault'=>false]);
ck(!$ask($self+$resolve),'school setting restricts a game open in site defaults');
EduGames\Games\Game_Visibility::flush();
$school->failure='addon_runtime_unavailable';
ck(EduGames\Games\Game_Visibility::is_open('cipher-vault'),'legacy hub fallback does not populate workspace cache');
safeFailure(fn()=>$ask($self+$resolve));
$school->failure='addon_access_denied';
ck(!$ask($self+$resolve) && !$ask($self),'school read denial is empty for games and typing, not a site-default grant');
echo "Education games workspace: live catalog, exact resolve, mixed paging, typing-only assessments and safe failures passed.\n";
