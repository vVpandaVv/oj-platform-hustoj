<?php
declare(strict_types=1);
namespace EduGames\Groups;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonContextAccessRequestV1,AddonLearningContextQueryV1,AddonTeachingContextQueryV1};
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Blocks\Ranking_Page_Renderer;
use EduGames\Rankings\Page;
use EduGames\Support\Capabilities;

final class Group_Ranking_Service {
    /** The platform, not the addon, owns membership and the archive state. */
    private static function groups(object $gateway,int $user,bool $teaching=false): array {
        $groups=[];$cursor='';$seen=[];
        do {
            $result=$teaching
                ? $gateway->listTeachingContexts(new AddonTeachingContextQueryV1($user,['group'],'',$cursor,100))
                : $gateway->listLearningContexts(new AddonLearningContextQueryV1($user,['group'],'',$cursor,100));
            if(!$result->isSuccessful()) throw new \RuntimeException();
            foreach($result->items() as $item) {
                if($item->type()==='group' && $item->lifecycleState()==='active' && ($item->attributes()['enabled']??true))
                    $groups[$item->id()]=$item->label();
            }
            $cursor=$result->nextCursor();
            if(isset($seen[$cursor])) throw new \RuntimeException();
            $seen[$cursor]=true;
        } while($cursor!=='');
        return $groups;
    }

    private static function source(string $game,string $variant,string $level): array|\WP_Error {
        global $wpdb;
        $entry=array_column(Ranking_Page_Renderer::games(),null,'id')[$game]??null;
        $rule=array_column($entry['variants']??[],null,'id')[$variant]??null;
        if(!$rule || ($rule['levels'] && !in_array($level,array_column($rule['levels'],'id'),true))) return new \WP_Error('edu_games_group_rule','순위 조건을 확인하세요.',['status'=>400]);
        $metric='score';
        if($variant==='arcade'){
            $table=\EduGames\Database\Installer::scores_table();
            $where=$wpdb->prepare('game_slug=%s',$game);
        } elseif($variant==='verified-arcade'){
            $table=\EduGames\Arcade\Repository::table();
            $where=$wpdb->prepare("game_slug=%s AND pack=%s AND status='finished'",$game,\EduGames\Arcade\Repository::pack($game,$level));
        } elseif(isset($rule['version'])){
            $table=\EduGames\Typing\Repository::table('runs');$metric='effective_cpm';
            $challenge=$level.($rule['lineEnding']==='space-enter'?':space-enter':'');
            $where=$wpdb->prepare("evaluation_id=0 AND status='finished' AND qualified=1 AND version=%s AND challenge=%s",$rule['version'],$challenge);
        } elseif($variant==='play'){
            $table=\EduGames\Learning\Installer::table();
            $where=$wpdb->prepare("game_slug=%s AND content_version=%s AND mode='play' AND level=%s AND completed_at IS NOT NULL",$game,\EduGames\Play\Catalog::version($game),$level);
        } else return Page::error();
        return compact('table','where','metric','rule');
    }

    public static function page(string $game,string $variant,string $level,$page=1,$size=20): array|\WP_Error {
        global $wpdb;
        $source=self::source($game,$variant,$level);
        if(is_wp_error($source))return $source;
        ['table'=>$table,'where'=>$where,'metric'=>$metric]=$source;
        $best=$wpdb->get_results("SELECT user_id,MAX({$metric}) AS score FROM {$table} WHERE {$where} GROUP BY user_id",ARRAY_A);
        if(!is_array($best)||$wpdb->last_error) return Page::error();
        $gateway=Runtime_Bridge::contexts();$viewer=get_current_user_id();
        if(!$gateway || !method_exists($gateway,'listLearningContexts')) return new \WP_Error('edu_games_group_gateway','그룹 명단을 조회할 수 없습니다.',['status'=>503]);
        try {
            $own=self::groups($gateway,$viewer);
            $visible=$own+self::groups($gateway,$viewer,true);
            $rows=[];
            foreach($best as $record){
                $user=(int)$record['user_id'];
                foreach(($user===$viewer?$own:self::groups($gateway,$user)) as $id=>$label){
                    $rows[$id]??=['isMine'=>isset($own[$id]),'totalScore'=>0,'memberCount'=>0];
                    $rows[$id]['totalScore']+=(float)$record['score'];
                    ++$rows[$id]['memberCount'];
                }
            }
            // Display permission is broader than membership: the platform's
            // same-school public/code group catalogue owns this read-only map.
            // Never enrich names from another learner's membership response.
            $candidates=array_values(array_filter(array_keys($rows),static fn($id)=>is_string($id)&&preg_match('/^group:[1-9][0-9]*$/D',$id)===1));
            foreach(array_chunk($candidates,200) as $batch){
                $labels=function_exists('apply_filters')?apply_filters('oj_platform_visible_group_labels',[],$viewer,$batch):[];
                if(!is_array($labels))throw new \RuntimeException('Invalid visible group label map.');
                foreach($labels as $id=>$label){
                    if(in_array($id,$batch,true)&&is_string($label)&&trim($label)!==''&&!isset($visible[$id]))$visible[$id]=$label;
                }
            }
        } catch(\Throwable) {return Page::error();}
        foreach($rows as $id=>&$row){
            $label=$visible[$id]??null;$named=is_string($label)&&trim($label)!=='';
            $row['groupName']=$named?$label:'이름 비공개 그룹';
            $row['nameVisibility']=$named?'visible':'private';
            $row['groupAlias']=$named?'':strtoupper(substr(hash_hmac('sha256',$id,wp_salt('auth')),0,6));
            $row['averageScore']=round($row['totalScore']/$row['memberCount'],1);
        }
        unset($row);
        ksort($rows,SORT_NATURAL);
        uasort($rows,static fn($a,$b)=>$b['averageScore']<=>$a['averageScore'] ?: $b['totalScore']<=>$a['totalScore']);
        $rows=array_values($rows);$mine=null;$rank=0;$previous=null;
        foreach($rows as $i=>&$row){
            $key=[$row['averageScore'],$row['totalScore']];
            if($key!==$previous) $rank=$i+1;
            $previous=$key;$row['rank']=$rank;
            if($row['isMine'] && $mine===null) $mine=$row;
        }
        unset($row);
        $meta=Page::meta(count($rows),$page,$size);
        return ['standings'=>array_slice($rows,$meta['offset'],$meta['perPage']),'pagination'=>$meta,'mine'=>$mine];
    }

    private static function unavailable(): \WP_Error {
        return new \WP_Error('edu_games_group_gateway','그룹 소속을 확인하지 못했습니다. 다시 시도하세요.',['status'=>503]);
    }

    private static function selected_access(object $gateway,int $viewer,string $id,bool $teaching,?string $revision=null): object {
        $access=$gateway->authorize(new AddonContextAccessRequestV1($viewer,'group',$id,$teaching?'view':'participate',null,$revision));
        if(!$access->isAllowed())return $access->code()==='addon_context_denied'
            ?new \WP_Error('edu_games_group_forbidden','이 그룹의 학생 순위를 볼 수 없습니다.',['status'=>403]):self::unavailable();
        $snapshot=$access->snapshot();
        if(!$snapshot||$snapshot->lifecycleState()!=='active'||!($snapshot->attributes()['enabled']??true))
            return new \WP_Error('edu_games_group_forbidden','사용 중인 참여·담당 그룹을 선택하세요.',['status'=>403]);
        return $snapshot;
    }

    /** Already-public personal records only; never the platform's teacher roster. */
    public static function members(string $game,string $variant,string $level,mixed $group='',mixed $page=1,mixed $size=20): array|\WP_Error {
        global $wpdb;
        $source=self::source($game,$variant,$level);
        if(is_wp_error($source))return $source;
        $viewer=get_current_user_id();
        if($viewer<1||(!Capabilities::can_play()&&!Capabilities::can_manage()))
            return new \WP_Error('edu_games_group_forbidden','게임 순위 접근 권한이 필요합니다.',['status'=>403]);
        if(!is_string($group)||($group!==''&&(preg_match('/^group:([1-9][0-9]*)$/D',$group,$match)!==1||filter_var($match[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)))
            return new \WP_Error('edu_games_group_invalid','그룹을 확인하세요.',['status'=>400]);
        $gateway=Runtime_Bridge::contexts();
        if(!$gateway||!method_exists($gateway,'listLearningContexts'))return self::unavailable();
        try{
            $own=self::groups($gateway,$viewer);
            $staff=Capabilities::can_manage();
            $teaching=$staff?self::groups($gateway,$viewer,true):[];
            $allowed=$staff?$teaching:$own;
            $allowed=array_filter($allowed,static fn($label,$id)=>is_string($id)&&preg_match('/^group:[1-9][0-9]*$/D',$id)===1&&is_string($label)&&trim($label)!=='',ARRAY_FILTER_USE_BOTH);
            ksort($allowed,SORT_NATURAL);
            $options=[];foreach($allowed as $id=>$name)$options[]=['id'=>$id,'name'=>$name];
            $selected=$group!==''?$group:(array_key_first($allowed)??'');
            if($selected==='')return ['standings'=>[],'pagination'=>Page::meta(0,$page,$size),'mine'=>null,'groups'=>[],'selectedGroup'=>null,'overview'=>['top'=>[],'topScore'=>null,'personal'=>null,'participants'=>0]];
            if(!isset($allowed[$selected]))return new \WP_Error('edu_games_group_forbidden','이 그룹의 학생 순위를 볼 수 없습니다.',['status'=>403]);
            $access=self::selected_access($gateway,$viewer,$selected,$staff);
            if(is_wp_error($access))return $access;
            ['table'=>$table,'where'=>$where,'metric'=>$metric]=$source;
            $candidates=$wpdb->get_results("SELECT user_id,MAX({$metric}) AS score FROM {$table} WHERE {$where} GROUP BY user_id",ARRAY_A);
            if(!is_array($candidates)||!empty($wpdb->last_error))return Page::error();
            $membership=[$viewer=>$own];$users=[];
            foreach($candidates as $record){
                $user=(int)$record['user_id'];if($user<1||!get_userdata($user))continue;
                $membership[$user]??=self::groups($gateway,$user);
                if(isset($membership[$user][$selected]))$users[]=$user;
            }
            $users=array_values(array_unique($users));
            $read=static function(mixed $currentPage)use($game,$variant,$level,$source,$users,$size):array|\WP_Error{
                try{
                if($variant==='arcade'){
                    $result=\EduGames\Rankings\Leaderboard_Service::page($game,$currentPage,$size,$users);
                    if(is_wp_error($result))return $result;
                    $overview=\EduGames\Rankings\Leaderboard_Service::overview($game,$users);
                    return is_wp_error($overview)?$overview:$result+['overview'=>$overview];
                }
                if($variant==='verified-arcade')return \EduGames\Arcade\Repository::ranking($game,$level,$currentPage,$size,$users);
                if(isset($source['rule']['version']))return \EduGames\Typing\Service::leaderboard($level,$currentPage,$size,$source['rule']['version'],$source['rule']['lineEnding'],$users);
                return \EduGames\Rankings\Run_Leaderboard::page($game,\EduGames\Play\Catalog::version($game),'play',$level,$currentPage,$size,true,$users);
                }catch(\Throwable){return Page::error();}
            };
            $result=$read($page);if(is_wp_error($result))return $result;
            if(!empty($wpdb->last_error))return Page::error();
            $top=$result['leaderboard'];
            if($result['pagination']['offset']>0){$first=$read(1);if(is_wp_error($first))return $first;if(!empty($wpdb->last_error))return Page::error();$top=$first['leaderboard'];}
            $fresh=self::selected_access($gateway,$viewer,$selected,$staff,$access->revision());
            if(is_wp_error($fresh))return $fresh;
            $mine=$result['overview']['personal']??null;
            return ['standings'=>$result['leaderboard'],'pagination'=>$result['pagination'],'mine'=>$mine,'groups'=>$options,
                'selectedGroup'=>['id'=>$selected,'name'=>$fresh->label()],
                'overview'=>['top'=>array_slice($top,0,3),'topScore'=>$result['pagination']['total']>0?($result['overview']['topScore']??null):null,'personal'=>$mine,'participants'=>$result['pagination']['total']]];
        }catch(\Throwable){return self::unavailable();}
    }
}
