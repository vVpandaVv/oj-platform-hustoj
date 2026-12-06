<?php
declare(strict_types=1);
namespace OjConceptLab\Frontend;
use OjConceptLab\Activities\Catalog;
use OjConceptLab\Addon\Registration;
use OjConceptLab\Addon\Schools;
final class Renderer {
    public static function shortcode(array $atts=[]): string {
        if(!is_user_logged_in()) return '<p>로그인 후 개념 체험에 참여하세요.</p>';
        if(!Registration::can_learn()) return '<p>개념 체험 참여 권한이 필요합니다.</p>';
        $id=is_string($atts['activity']??null)?sanitize_key($atts['activity']):'';
        if($id!==''&&!isset(Catalog::all()[$id])&&!Registration::can_manage()) return '<p>현재 공개되지 않은 체험입니다.</p>';
        do_action('oj_platform_enqueue_ui');
        wp_enqueue_style('oj-concept-lab',plugins_url('resources/css/lab.css',OJ_CONCEPT_LAB_FILE),['oj-platform-ui-system'],OJ_CONCEPT_LAB_VERSION);
        wp_enqueue_script('oj-concept-lab-charts',plugins_url('resources/vendor/chartjs/chart.umd.min.js',OJ_CONCEPT_LAB_FILE),[],OJ_CONCEPT_LAB_VERSION,true);
        wp_enqueue_script('oj-concept-lab-models',plugins_url('resources/js/concepts.js',OJ_CONCEPT_LAB_FILE),[],OJ_CONCEPT_LAB_VERSION,true);
        wp_enqueue_script('oj-concept-lab',plugins_url('resources/js/lab.js',OJ_CONCEPT_LAB_FILE),['oj-platform-ui','oj-concept-lab-charts','oj-concept-lab-models'],OJ_CONCEPT_LAB_VERSION,true);
        return self::render($id);
    }
    public static function render(string $id='',bool $manage=false,mixed $requested_school=null,?array $shared=null,string $tools=''): string {
        if($id!==''&&!isset(Catalog::ITEMS[$id])) return '<p>체험을 찾을 수 없습니다.</p>';
        // D-013: the manage screen edits the school default (school admin) or the manager's own version.
        $user=(int)get_current_user_id();$school=$manage?Catalog::editor_school($user,$requested_school):null;
        $activities=$manage?Catalog::all(true,Catalog::editor_closed($user,$school)):Catalog::all(Registration::can_manage());
        $config=['shared'=>$shared,'activity'=>$id,'activities'=>$activities,'school'=>$school,'data'=>$id!==''?Catalog::data($id):[],
            'chatProvider'=>'addon.oj_concept_lab.chat_'.intdiv((int)array_search($id,array_keys(Catalog::ITEMS),true),8),
            'manage'=>$manage,'restUrl'=>rest_url('oj-concept-lab/v1'),'nonce'=>wp_create_nonce('wp_rest'),
            'homeUrl'=>home_url('/oj-addons/oj-concept-lab/activities'),'icons'=>plugins_url('resources/icons.svg',OJ_CONCEPT_LAB_FILE),
            'hubIcons'=>plugins_url('resources/hub/icons.svg',OJ_CONCEPT_LAB_FILE),
            'storageKey'=>hash('sha256',home_url('/').':'.get_current_user_id())];
        static $serial=0;
        $menu='cl-teacher-tools-'.++$serial;
        $tools=$tools===''?'':'<button type="button" class="ojp-button" popovertarget="'.$menu.'">수업 자료</button><div id="'.$menu.'" class="cl-more-menu" popover="auto">'.$tools.'</div>';
        $header=$manage?'<header class="ojp-workspace__header cl-workbar"><div class="ojp-workspace__identity"><h1>체험 공개 설정</h1><p>체험별 공개 범위와 학교 기본값을 관리합니다.</p></div><div class="ojp-workspace__actions"><output data-cl-settings-status role="status"></output><button type="button" class="ojp-button ojp-button--primary" data-cl-save-settings>'.esc_html($school===null?'저장':(Catalog::edits_school_default($user,$school)?'학교 기본값으로 저장':'내 버전으로 저장')).'</button>'.$tools.'</div></header>'.self::school_context($user,$school):'';
        if($id!=='' && !$manage && \OjConceptLab\Addon\PracticeTemplates::host()?->allowed($user)){
            $header.='<button type="button" class="ojp-button" data-concept-save data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('oj_concept_save_design')).'">현재 조건을 수업 자료로 저장</button>';
        }
        return '<section class="oj-concept-lab ojp-app" data-concept-lab data-config="'.esc_attr(wp_json_encode($config)).'">'.$header.'<div data-cl-app><p role="status">체험을 준비하고 있습니다.</p></div><noscript>이 체험에는 JavaScript가 필요합니다.</noscript></section>';
    }
    /** The platform fork banner for a manager who is not the school admin. */
    public static function fork_banner(int $user,int $school): string {
        $schools=Schools::gateway();
        if($schools===null) return '';
        try { return $schools->teacherDefaultBannerHtml($user,Catalog::SCHOOL_KEY,$school,Catalog::built_in(),self::return_path($user,$school)); }
        catch(\Throwable $e) { return ''; }
    }
    public static function return_path(int $user,int $school): string {
        $path='/oj-console/addons/oj-concept-lab/manage';$schools=Schools::gateway();
        try { if($schools!==null&&count($schools->schoolKeysOf($user))>1) $path.='?school='.$school; } catch(\Throwable $e) {}
        return $path;
    }
    /** School picker (several schools), then the school-admin status line or the fork banner. */
    private static function school_context(int $user,?int $school): string {
        $schools=Schools::gateway();
        if($schools===null||$school===null) return '';
        try {
            $html='';$keys=$schools->schoolKeysOf($user);
            if(count($keys)>1){
                $links=[];
                foreach($keys as $key){$name=$schools->schoolName((int)$key);$name=$name!==''?$name:'기본 학교';
                    $links[]=(int)$key===$school?'<strong aria-current="true">'.esc_html($name).'</strong>':'<a class="ojp-action-link" href="'.esc_url(home_url('/oj-console/addons/oj-concept-lab/manage?school='.(int)$key)).'">'.esc_html($name).'</a>';}
                $html.='<nav class="cl-schools" aria-label="학교 선택">'.implode(' · ',$links).'</nav>';
            }
            if(Catalog::edits_school_default($user,$school)){
                $revision=$schools->schoolDefault(Catalog::SCHOOL_KEY,$school,Catalog::built_in())->revision();
                $label=$revision>0?sprintf('학교 기본값 v%d를 고칩니다. 저장하면 이 학교의 새 기본값이 되고, 자기 버전을 쓰는 관리자에게 알림이 갑니다.',$revision):'학교 기본값을 고칩니다. 아직 저장한 적이 없어 사이트 기존 설정을 따릅니다.';
                return $html.'<div class="ojp-fork-banner" role="status"><span>'.esc_html($label).'</span></div>';
            }
            return $html.'<div data-cl-fork-banner>'.self::fork_banner($user,$school).'</div>';
        } catch(\Throwable $e) { return ''; }
    }
}
