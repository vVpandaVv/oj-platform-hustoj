<?php
declare(strict_types=1);
use OjCodeArena\Addon\Game_Workspace;
use OjCodeArena\Rest\Controllers\Session_Controller;
use OjCodeArena\Support\{Game_Designs,Game_Settings,Capabilities};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Modules\Groups\Application\{GroupService,GroupSaveCommand};

function arenaSession(int $gid,string $title,?string $design=null):array{
    $contexts=Session_Controller::contexts()->get_data()['contexts'];
    $group=array_column($contexts,null,'id')['group:'.$gid]??throw new RuntimeException('Missing platform group');
    $request=new WP_REST_Request('POST');
    $request->set_body_params(['title'=>$title,'context_type'=>$group['type'],'context_id'=>$group['id'],
        'settings'=>Game_Settings::defaults(),'design_ref'=>$design]);
    $response=Session_Controller::create($request);
    if(is_wp_error($response)||$response->get_status()!==201)throw new RuntimeException('Arena group creation failed');
    return $response->get_data()['session'];
}

function arenaProbe(string $phase,GroupService $groups):void{
    if($phase==='arena-before'){
        $roles=[];
        foreach(['teacher','member','outsider'] as $role){
            $id=wp_insert_user(['user_login'=>'arena_probe_'.$role,'role'=>'subscriber','user_pass'=>wp_generate_password(32)]);
            if(is_wp_error($id))throw new RuntimeException('Fixture actor');
            $roles[$role]=$id;$user=new WP_User($id);
            $user->add_cap(AddonCapabilityKeyV1::wordpress($role==='teacher'?Capabilities::TEACH:Capabilities::PLAY));
            if($role==='teacher')foreach(['oj_access_console','oj_manage_own_groups','oj_create_classes'] as $cap)$user->add_cap($cap);
            global $wpdb;
            $wpdb->replace('user_profiles',['user_id'=>$id,'birth_date'=>'2000-01-01','access_status'=>'active']);
        }
        $gid=$groups->save(1,new GroupSaveCommand(0,'Arena probe','arena-probe','','private','manual',true,null,'normal',null));
        $groups->manager(1,$gid,$roles['teacher'],true);
        $groups->membership(1,$gid,'add',$roles['member']);
        wp_set_current_user($roles['teacher']);
        $provider=Game_Designs::providers([])['oj-code-arena'];
        $design=$provider['import']($roles['teacher'],['title'=>'Probe design','settings'=>Game_Settings::defaults(),
            'bank'=>['normal'=>[['code'=>'print(1)','tags'=>[]]],'boss'=>[]]],[]);
        $session=arenaSession($gid,'Probe session',$design['ref']);
        $state=['roles'=>$roles,'group'=>$gid,'session'=>$session['id'],'stored'=>$session['context_id'],'design'=>$design['ref']];
        update_option('fp_arena_probe',$state,false);
    }else{$state=get_option('fp_arena_probe');}
    $ref='arena:session:'.$state['session'];$design='arena:design:'.$state['design'];
    $result=['core'=>OJ_PLATFORM_VERSION,'arena'=>OJ_CODE_ARENA_VERSION,'stored'=>$state['stored'],'session'=>$state['session']];
    foreach($state['roles'] as $role=>$actor){
        wp_set_current_user($actor);
        $q=['actor_id'=>$actor,'teacher'=>$role==='teacher','class_id'=>0,'group_ids'=>[$state['group']]];
        $result[$role]=['session'=>(bool)Game_Workspace::query(['scope'=>'resolve','ref'=>$ref]+$q),
            'design'=>(bool)Game_Workspace::query(['scope'=>'resolve','ref'=>$design]+$q)];
        if($q['teacher'])$result[$role]['listed']=in_array($ref,array_column(Game_Workspace::query(['scope'=>'choices']+$q),'ref'),true);
    }
    file_put_contents(getenv('F_EVIDENCE').'/'.$phase.'.json',wp_json_encode($result,JSON_PRETTY_PRINT)."\n");
    if($result['outsider']['session']||$result['outsider']['design'])throw new RuntimeException('Unexpected outsider resolution');
    if($phase==='arena-after' && (!$result['member']['session']||!$result['member']['design']||!$result['teacher']['listed']))throw new RuntimeException('Arena regression');
}
