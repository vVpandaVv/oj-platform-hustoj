<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1 {
    // Public design-title contract shipped by OJ Platform 2.12.2.
    final class AddonPracticeTemplateV1 {
        public static int $reads = 0;
        public function allowed(int $actor): bool { return $actor === 1 && \EduGames\Support\Capabilities::can_manage(); }
        public function designTitles(int $actor): array {
            if (!$this->allowed($actor)) throw new \LogicException('Unexpected design read');
            ++self::$reads;
            return ['design:17'=>'First', 'design:23'=>'Second'];
        }
    }
}

namespace {
    require __DIR__.'/typing-support.php';
    use CodingPanda\OjPlatform\AddonApi\V1 as Api;
    use EduGames\Addon\Learning_Workspace;
    use EduGames\Typing\Repository;

    $wpdb = new Typing_Test_DB();
    $function = method_exists($wpdb->db,'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $wpdb->db->$function('JSON_UNQUOTE', static fn($x)=>$x, 1);
    $wpdb->db->$function('JSON_TYPE', static fn($x)=>str_starts_with($x,'[')?'ARRAY':'OBJECT', 1);
    $wpdb->db->$function('JSON_CONTAINS', static fn($a,$b)=>in_array($b,json_decode($a,true),true)?1:0, 2);
    $wpdb->db->$function('CONCAT', static fn(...$v)=>implode('',$v), -1);
    typing_test_runtime(static fn($r)=>new Api\AddonContextAccessDecisionV1(true,'',
        new Api\AddonContextSnapshotV1('group','group:1','Group','active','r1','owner'),'legacy-page'));
    foreach ([1,2] as $id) {
        $wpdb->insert(Repository::table('evaluations'), ['id'=>$id,'owner_id'=>1,'status'=>'open','title'=>'Typing',
            'config_json'=>json_encode(['contexts'=>[['type'=>'group','id'=>'group:1','label'=>'Group','revision'=>'r1']]])]);
        $wpdb->insert(Repository::table('targets'), ['evaluation_id'=>$id,'user_id'=>7,'groups_json'=>'{"group:1":"Group"}']);
    }
    $GLOBALS['test_user_id']=1;
    $GLOBALS['caps']=['edu_games_manage'];
    $page=static fn($offset,$limit)=>array_column(Learning_Workspace::query(['actor_id'=>1,'teacher'=>true,
        'group_ids'=>[1],'scope'=>'choices','ref'=>'','offset'=>$offset,'limit'=>$limit]),'ref');
    foreach ([[0,2,['design:17','design:23']], [1,2,['design:23','typing:1:1']], [3,1,['typing:2:1']], [99,1,[]]] as [$offset,$limit,$want]) {
        $reads=Api\AddonPracticeTemplateV1::$reads;
        if ($page($offset,$limit)!==$want || Api\AddonPracticeTemplateV1::$reads!==$reads+1)
            throw new RuntimeException('Legacy design/typing page mismatch at '.$offset);
    }
    echo "Legacy design API: keys, mixed boundary, residual offset and one title read per page passed.\n";
}
