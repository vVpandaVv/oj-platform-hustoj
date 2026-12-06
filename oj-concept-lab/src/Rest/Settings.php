<?php
declare(strict_types=1);
namespace OjConceptLab\Rest;
use OjConceptLab\Activities\Catalog;
use OjConceptLab\Addon\Registration;
final class Settings {
    public static function register(): void {
        register_rest_route('oj-concept-lab/v1','/settings',['methods'=>'GET,POST','permission_callback'=>[Registration::class,'can_manage'],'callback'=>[self::class,'run']]);
    }
    public static function run(\WP_REST_Request $request): mixed {
        $user=(int)get_current_user_id();$input=$request->get_method()==='POST'?$request->get_json_params():null;
        $school=Catalog::editor_school($user,is_array($input)&&array_key_exists('school',$input)?$input['school']:$request->get_param('school'));
        $target=$school===null?'site':'';
        if($request->get_method()==='POST') {
            $closed=is_array($input)?($input['closed']??null):null;
            if(!is_array($closed)||!array_is_list($closed)||count($closed)>count(Catalog::ITEMS)) return new \WP_Error('concept_lab_settings','공개 설정을 확인하세요.',['status'=>422]);
            foreach($closed as $id) if(!is_string($id)||!isset(Catalog::ITEMS[$id])) return new \WP_Error('concept_lab_settings','체험 이름을 확인하세요.',['status'=>422]);
            if($school===null){
                $before=get_option('oj_concept_lab_closed',[]);update_option('oj_concept_lab_closed',array_values(array_unique($closed)),false);
                do_action('oj_concept_lab_visibility_changed',get_current_user_id(),$before,$closed);
            } else {
                // D-013: school admins save the school default, other managers their own version.
                try { $target=Catalog::save_school_closed($user,$school,array_values(array_unique($closed))); }
                catch(\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1 $e){
                    $denied=$e->problem()->code()==='addon_access_denied';
                    return new \WP_Error('concept_lab_settings',$denied?$e->getMessage():'공개 설정을 저장하지 못했습니다. 잠시 뒤 다시 시도해 주세요.',['status'=>$denied?403:503]);
                }
            }
        }
        $response=['activities'=>Catalog::all(true,Catalog::editor_closed($user,$school)),'target'=>$target];
        if($target==='teacher'&&$school!==null)$response['bannerHtml']=\OjConceptLab\Frontend\Renderer::fork_banner($user,$school);
        return rest_ensure_response($response);
    }
}
