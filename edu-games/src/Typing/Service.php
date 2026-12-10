<?php
declare(strict_types=1);
namespace EduGames\Typing;

use EduGames\Games\Modules\Code_Typing\Code_Typing_Module;
use EduGames\Rankings\Page;
use EduGames\Support\Capabilities;

final class Service {
    public static function error(string $message,int $status=400): \WP_Error {return new \WP_Error('edu_games_typing',$message,array('status'=>$status));}
    public static function samples(): array {return array_values(array_filter(Code_Typing_Module::rules()['samples'],static fn($s)=>$s['mode']==='assessment'));}
    public static function catalog(): array {return array('version'=>Rules::VERSION,'samples'=>array_map(static fn($s)=>array_intersect_key($s,array_flip(array('id','title','language','difficulty'))),self::samples()));}
    public static function chosen($ids,string $language): array {
        if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>30||count(array_unique($ids,SORT_REGULAR))!==count($ids))throw new \InvalidArgumentException('예제를 하나 이상 선택하세요.');
        $samples=array_column(self::samples(),null,'id');$result=array();
        foreach($ids as $id){if(!is_string($id)||!isset($samples[$id])||$samples[$id]['language']!==$language)throw new \InvalidArgumentException('선택한 언어와 예제를 확인하세요.');$result[]=array_intersect_key($samples[$id],array_flip(array('id','title','language','content','sourceKind','languageVersion','expectedOutput')));}
        return $result;
    }
    public static function evaluation_view(array $row): array {
        $config=json_decode($row['config_json'],true);$c=$config;unset($c['samples']);
        return array('id'=>(int)$row['id'],'title'=>$row['title'],'status'=>$row['status'],'contextLabels'=>array_column($c['contexts'],'label'),'settingsRevision'=>Evaluation_Config::revision($config))+$c;
    }
    public static function owned(int $id): array|\WP_Error {
        $row=Repository::evaluation($id);
        if(!$row)return self::error('평가를 찾을 수 없습니다.',404);
        if(!Capabilities::can_manage()||((int)$row['owner_id']!==get_current_user_id()&&!Capabilities::can_admin()))return self::error('이 평가를 조회할 권한이 없습니다.',403);
        return $row;
    }
    public static function create_evaluation(array $p): array|\WP_Error {
        if(!Capabilities::can_manage())return self::error('교사 권한이 필요합니다.',403);
        global $wpdb;
        $input=Evaluation_Config::build($p);if(is_wp_error($input))return $input;
        ['title'=>$title,'config'=>$config,'targets'=>$targets]=$input;
        if(Participation::gateway())$config['participationPolicyVersion']=1;
        if(false===$wpdb->query('START TRANSACTION'))return self::error('평가 저장을 시작하지 못했습니다.',500);
        $ok=$wpdb->insert(Repository::table('evaluations'),array('owner_id'=>get_current_user_id(),'title'=>$title,'status'=>'draft','config_json'=>wp_json_encode($config),'audit_json'=>wp_json_encode(array(array('actor'=>get_current_user_id(),'action'=>'created','at'=>gmdate('c')))),'created_at'=>gmdate('Y-m-d H:i:s')));
        $id=(int)$wpdb->insert_id;
        if(false!==$ok&&$id)foreach($targets as $user=>$groups)if(false===$wpdb->insert(Repository::table('targets'),array('evaluation_id'=>$id,'user_id'=>$user,'groups_json'=>wp_json_encode($groups)))){$ok=false;break;}
        if(false===$ok||!$id){$wpdb->query('ROLLBACK');return self::error('평가와 대상 명단을 저장하지 못했습니다.',500);}
        if(false===$wpdb->query('COMMIT')){$wpdb->query('ROLLBACK');return self::error('평가 저장을 확정하지 못했습니다.',500);}
        do_action('edu_games_typing_evaluation_changed',get_current_user_id(),$id,'created');
        return array('evaluation'=>self::teacher_overview(Repository::evaluation($id)));
    }
    public static function evaluations(string $shelf='all',$page=1,$size=20): array|\WP_Error {
        if(!Capabilities::can_manage())return self::error('교사 권한이 필요합니다.',403);
        $conditions=['all'=>'','active'=>" AND status<>'closed'",'deployed'=>" AND status='open'",'draft'=>" AND status='draft'",'archive'=>" AND status='closed'"];
        if(!isset($conditions[$shelf]))return self::error('평가 보관함을 확인하세요.');
        global $wpdb;$table=Repository::table('evaluations');
        $where=Capabilities::can_admin()?'1=1':$wpdb->prepare('owner_id=%d',get_current_user_id());
        $groups=$wpdb->get_results("SELECT status, COUNT(*) AS n FROM {$table} WHERE {$where} GROUP BY status",ARRAY_A);
        if(!is_array($groups)||$wpdb->last_error)return self::error('평가 목록을 읽지 못했습니다.',500);
        $n=array_column($groups,'n','status');$shelves=['draft'=>(int)($n['draft']??0),'deployed'=>(int)($n['open']??0),'archive'=>(int)($n['closed']??0)];
        $counts=['active'=>array_sum($n)-$shelves['archive'],'archive'=>$shelves['archive']];
        $total=$shelf==='all'?array_sum($n):($counts[$shelf]??$shelves[$shelf]);$pagination=Page::meta($total,$page,$size);
        $condition=$conditions[$shelf];
        $rows=$wpdb->get_results("SELECT * FROM {$table} WHERE {$where}{$condition} ORDER BY id DESC LIMIT {$pagination['perPage']} OFFSET {$pagination['offset']}",ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error)return self::error('평가 목록을 읽지 못했습니다.',500);
        $submitted=Receipts::counts(array_column($rows,'id'));if(is_wp_error($submitted))return $submitted;
        return ['evaluations'=>array_map(static fn($row)=>self::teacher_overview($row)+['submittedCount'=>(int)($submitted[$row['id']]??0)],$rows),'shelf'=>$shelf,'counts'=>$counts,'shelfCounts'=>$shelves,'pagination'=>$pagination];
    }
    public static function teacher_overview(array $row): array {
        $config=json_decode($row['config_json'],true);
        return self::evaluation_view($row)+['sampleTitles'=>array_column($config['samples'],'title'),
            'opensLocal'=>Entry_Window::local($config['opensAt']??null),'closesLocal'=>Entry_Window::local($config['closesAt']??null)];
    }
    public static function set_status(int $id,$status): array|\WP_Error {
        if(!in_array($status,array('open','closed'),true))return self::error('평가 상태를 확인하세요.');
        $row=self::owned($id);if(is_wp_error($row))return $row;
        if($status==='open'){try{Participation::freeze($row);}catch(\DomainException $error){return Participation::failure($error);}}
        $result=Repository::evaluation_transaction($id,static function()use($id,$status){
            $row=self::owned($id);if(is_wp_error($row))return $row;
            if ($status === 'open' && empty(json_decode($row['config_json'],true)['targetCount'])) {
                return self::error('평가 수정에서 대상 그룹을 먼저 배정해 주세요.');
            }
            $audit=json_decode($row['audit_json']??'[]',true);$audit[]=array('actor'=>get_current_user_id(),'action'=>$status,'at'=>gmdate('c'));
            global $wpdb;if(false===$wpdb->query($wpdb->prepare('UPDATE '.Repository::table('evaluations').' SET status=%s,audit_json=%s WHERE id=%d',$status,wp_json_encode(array_slice($audit,-100)),$id)))return self::error('평가 상태를 저장하지 못했습니다.',500);
            $row['status']=$status;return ['evaluation'=>self::evaluation_view($row)];
        });
        if(!is_wp_error($result))do_action('edu_games_typing_evaluation_changed',get_current_user_id(),$id,$status);
        return $result;
    }
    public static function assigned(string $shelf='all',$page=1,$size=20): array|\WP_Error {
        if(!in_array($shelf,array('all','active','archive'),true))return self::error('평가 보관함을 확인하세요.');
        global $wpdb;$e=Repository::table('evaluations');$t=Repository::table('targets');
        $where=$wpdb->prepare("t.user_id=%d AND e.status='open'",get_current_user_id());$counts=array();
        foreach(array('active'=>"e.status='open'",'archive'=>"e.status='closed'") as $key=>$condition){$count=$wpdb->get_var("SELECT COUNT(*) FROM {$e} e INNER JOIN {$t} t ON t.evaluation_id=e.id WHERE {$where} AND {$condition}");if(!is_numeric($count))return self::error('참가할 평가를 조회하지 못했습니다.',500);$counts[$key]=(int)$count;}
        $total=$shelf==='all'?array_sum($counts):$counts[$shelf];$pagination=Page::meta($total,$page,$size);
        $condition=$shelf==='archive'?" AND e.status='closed'":($shelf==='active'?" AND e.status='open'":'');
        $rows=$wpdb->get_results("SELECT e.* FROM {$e} e INNER JOIN {$t} t ON t.evaluation_id=e.id WHERE {$where}{$condition} ORDER BY e.id DESC LIMIT {$pagination['perPage']} OFFSET {$pagination['offset']}",ARRAY_A);
        if(!is_array($rows))return self::error('참가할 평가를 조회하지 못했습니다.',500);
        $publications=class_exists(\EduGames\Addon\Workflow_Publication::class)?\EduGames\Addon\Workflow_Publication::many($rows,get_current_user_id()):null;
        $result=array();foreach($rows as $index=>$row){$view=self::learner_view($row,$publications[$index]??null);if(is_wp_error($view))return $view;$result[]=$view;}
        return array('evaluations'=>$result,'shelf'=>$shelf,'counts'=>$counts,'pagination'=>$pagination);
    }
    private static function learner_view(array $row,?array $publication=null): array|\WP_Error {
        if ($row['status']!=='open') return self::error('현재 볼 수 없는 평가입니다.',404);
        $view=self::evaluation_view($row);$runs=self::user_runs((int)$row['id'],get_current_user_id());if(is_wp_error($runs))return $runs;
        $criteria=$view['rubric']??[];
        $best=Rubric::best_finished(array_filter($runs,static fn($r)=>$r['version']===$view['version']),$criteria);
        $view['rubricResult']=Rubric::result($criteria,$best);
        $view['attempts']=array_map(static fn($r)=>self::attempt_result($r,$criteria,$view['version'])+($r['status']==='running'?array('token'=>$r['token']):array()),$runs);
        $active=array_values(array_filter($runs,static fn($r)=>$r['status']==='running'));
        $view['result']=$best?self::result_row($best)+['rubricResult'=>$view['rubricResult']]:null;
        $view['teacherReview']=Review::learner((int)$row['id'],get_current_user_id());
        if(class_exists(\EduGames\Addon\Workflow_Publication::class)){$view['workflowResult']=\EduGames\Addon\Workflow_Publication::project($publication,(int)$row['id'],get_current_user_id());if($view['workflowResult'])$view['teacherReview']=null;}
        $window=Entry_Window::state($view);
        $view['participation']=array('status'=>$active?'running':($best?'finished':'absent'),'attemptsUsed'=>count($runs),'window'=>$window,
            'attemptsRemaining'=>max(0,$view['maxAttempts']-count($runs)),'canStart'=>$row['status']==='open'&&$window==='available'&&count($runs)<$view['maxAttempts'],
            'activeAttemptNo'=>$active?(int)$active[0]['attempt_no']:null);
        return $view;
    }
    public static function own_result(int $id): array|\WP_Error {
        global $wpdb;$row=Repository::evaluation($id);
        if(!$row||$row['status']!=='open')return self::error('평가를 찾을 수 없습니다.',404);
        $user=$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$id,get_current_user_id()));
        if((int)$user!==get_current_user_id())return self::error('이 평가의 참가자가 아닙니다.',403);
        $publication=class_exists(\EduGames\Addon\Workflow_Publication::class)?\EduGames\Addon\Workflow_Publication::one($id,get_current_user_id()):null;
        $view=self::learner_view($row,$publication);if(is_wp_error($view))return $view;
        $attempts=array_values(array_filter($view['attempts'],static fn($run)=>$run['status']==='finished'));
        $user=get_userdata(get_current_user_id());
        return array('evaluation'=>$view,'attempts'=>$attempts,'name'=>$user?(string)$user->display_name:'나','rubricResult'=>$view['rubricResult']);
    }
    public static function preview(int $id): array|\WP_Error {
        global $wpdb;$row=Repository::evaluation($id);
        if(!$row||$row['status']!=='open')return self::error('현재 선택할 수 없는 평가입니다.',403);
        $user=$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$id,get_current_user_id()));
        if((int)$user!==get_current_user_id())return self::error('이 평가의 참가자가 아닙니다.',403);
        $config=json_decode($row['config_json'],true);
        if(Entry_Window::state($config)!=='available')return self::error('현재 새 응시를 시작할 수 있는 기간이 아닙니다.',403);
        return array('evaluation'=>self::evaluation_view($row),'samples'=>$config['samples']);
    }
    private static function user_runs(int $id,int $user): array|\WP_Error {
        global $wpdb;$rows=$wpdb->get_results($wpdb->prepare('SELECT '.Repository::summary_columns().' FROM '.Repository::table('runs').' WHERE evaluation_id=%d AND user_id=%d AND version IN (%s,%s,%s,%s) ORDER BY attempt_no DESC LIMIT 1000',$id,$user,Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION,Rules::LEGACY_VERSION),ARRAY_A);
        return is_array($rows)?array_map(array(Repository::class,'settle_summary'),$rows):self::error('검정 기록을 읽지 못했습니다.',500);
    }
    private static function token_view(string $token,int $user): array|\WP_Error {$row=Repository::run($token,$user);return $row?self::run_view($row):self::error('검정 상태를 읽지 못했습니다. 이어 하기로 다시 조회하세요.',500);}
    public static function start(array $p): array|\WP_Error {
        if(!Capabilities::can_play())return self::error('참가 권한이 필요합니다.',403);
        $id=$p['evaluationId']??0;
        if(!is_int($id)||$id<0)return self::error('평가 번호를 확인하세요.');
        try{$prepared=Participation::beforeStart($id,$p);}catch(\DomainException $error){return Participation::failure($error);}
        $view=Repository::evaluation_transaction($id,static fn()=>self::start_run($p,$prepared));
        return Participation::result($view,$prepared);
    }
    private static function start_run(array $p,?array $prepared=null): array|\WP_Error {
        if(!Capabilities::can_play())return self::error('참가 권한이 필요합니다.',403);
        global $wpdb;$user=get_current_user_id();$id=$p['evaluationId']??0;$client=$p['clientVersion']??Rules::VERSION;
        if(!is_string($client)||!in_array($client,[Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION],true))return self::error('페이지를 새로 고쳐 최신 타이핑 기준을 불러오세요.',426);
        if(!is_int($id)||$id<0)return self::error('평가 번호를 확인하세요.');
        if($id){
            $evaluation=Repository::evaluation($id);
            if(!$evaluation||$evaluation['status']!=='open')return self::error('현재 참가할 수 없는 평가입니다.',403);
            $target=$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$id,$user));
            if((int)$target!==$user)return self::error('이 평가의 지정된 참가자가 아닙니다.',403);
            $config=json_decode($evaluation['config_json'],true);
            if((!empty($config['previewRequired'])||array_key_exists('settingsRevision',$p))&&(!is_string($p['settingsRevision']??null)||!hash_equals(Evaluation_Config::revision($config),$p['settingsRevision'])))return self::error('평가 조건이 변경되었습니다. 페이지를 새로 고쳐 새 코드를 확인한 뒤 입력하세요.',409);
            if(!Rules::supports($config['version']??''))return self::error('이 평가의 채점 버전은 더 이상 시작할 수 없습니다.',409);
            if(!Rules::client_supports($client,$config['version']))return self::error('새 채점 기준 평가입니다. 페이지를 새로 고친 뒤 응시하세요.',426);
            $challenge='evaluation-'.$id;
        }else{
            $language=$p['language']??'';$sampleId=$p['sampleId']??'';
            if(!is_string($language)||!is_string($sampleId))return self::error('언어와 예제를 확인하세요.');
            $difficulty=$p['difficulty']??'custom';if(!in_array($difficulty,['custom','beginner','intermediate','advanced'],true))return self::error('검정 난이도를 확인하세요.');
            $available=array_values(array_filter(self::samples(),static fn($s)=>$s['language']===$language&&($difficulty==='custom'||$s['difficulty']===$difficulty)));$ids=array_column($available,'id');$first=array_search($sampleId,$ids,true);
            if($first===false)return self::error('검정 예제를 확인하세요.');
            $ids=array_merge(array_slice($ids,$first),array_slice($ids,0,$first));
            $lineEnding=$p['lineEnding']??'enter';if(!in_array($lineEnding,array('enter','space-enter'),true))return self::error('줄 끝 입력 설정을 확인하세요.');
            $config=array('samples'=>self::chosen($ids,$language),'durationSeconds'=>300,'minAccuracy'=>95,'maxAttempts'=>1000000,'language'=>$language,'lineEnding'=>$lineEnding,'version'=>$client);
            $challenge=($difficulty==='custom'?$sampleId:'tier-'.$language.'-'.$difficulty).($lineEnding==='space-enter'?':space-enter':'');
        }
        $runs=self::user_runs($id,$user);if(is_wp_error($runs))return $runs;
        foreach($runs as $run)if($run['status']==='running'){
            if(!Rules::client_supports($client,$run['version']))return self::error('새 채점 기준으로 진행 중입니다. 페이지를 새로 고친 뒤 이어 하세요.',426);
            return $run['challenge']===$challenge?self::token_view($run['token'],$user):self::error('진행 중인 검정을 먼저 마치세요.',409);
        }
        if(!$id&&$client!==Rules::VERSION)return self::error('새 개인 검정은 페이지를 새로 고친 뒤 시작하세요.',426);
        if($id&&Entry_Window::state($config)!=='available')return self::error('현재 새 응시를 시작할 수 있는 기간이 아닙니다.',403);
        $attempt=$runs?max(array_column($runs,'attempt_no'))+1:1;
        if($attempt>$config['maxAttempts'])return self::error('허용된 평가 응시 횟수를 모두 사용했습니다.',403);
        $recent=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Repository::table('runs').' WHERE user_id=%d AND started_at>%s',$user,gmdate('Y-m-d H:i:s',time()-60)));
        if($recent>=10)return self::error('잠시 후 검정을 시작하세요.',429);
        if(!Repository::incremental_ready())return self::error('검정 저장소 업데이트를 확인하세요. 새 응시에는 트랜잭션을 지원하는 저장소가 필요합니다.',503);
        $state=Rules::create($config['samples'],(int)$config['durationSeconds'],(float)$config['minAccuracy'],microtime(true),$config['version']??Rules::VERSION,$config['lineEnding']??'enter');$token=bin2hex(random_bytes(24));
        $state['storageVersion']=2;$state['journalCount']=0;
        $ok=$wpdb->insert(Repository::table('runs'),array('token'=>$token,'user_id'=>$user,'evaluation_id'=>$id,'attempt_no'=>$attempt,'challenge'=>$challenge,'participation_reservation'=>$id>0&&($prepared['managed']??false)?$prepared['reservationId']:null,
            'version'=>$state['version'],'status'=>'running','revision'=>0,'last_request'=>'','state_json'=>wp_json_encode(Repository::checkpoint($state)),'metrics_json'=>wp_json_encode(Rules::metrics($state,microtime(true))),'deadline_at'=>gmdate('Y-m-d H:i:s',(int)ceil($state['deadline'])),'started_at'=>gmdate('Y-m-d H:i:s')));
        if(false===$ok){$runs=self::user_runs($id,$user);if(!is_wp_error($runs))foreach($runs as $run)if($run['status']==='running'&&$run['challenge']===$challenge)return self::token_view($run['token'],$user);return self::error('검정을 저장하지 못했습니다. 다시 시도하세요.',500);}
        if(false===$wpdb->insert(Repository::table('seeds'),array('run_id'=>(int)$wpdb->insert_id,'samples_json'=>wp_json_encode($state['samples']))))return self::error('검정의 고정 코드를 저장하지 못했습니다. 다시 시도하세요.',500);
        return self::token_view($token,$user);
    }
    public static function run_view(array $row,?array $state=null): array|\WP_Error {
        if (!self::visible_run($row)) return self::error('현재 볼 수 없는 평가입니다.',404);
        try{$state??=Repository::state($row);}catch(\RuntimeException|\JsonException $error){return self::error('검정의 고정 코드를 읽지 못했습니다. 저장을 다시 시도하세요.',500);}
        return Rules::view($state,microtime(true))+array('token'=>$row['token'],'revision'=>(int)$row['revision'],'lastRequest'=>$row['last_request'],'evaluationId'=>(int)$row['evaluation_id'],'challenge'=>$row['challenge'],'attemptNo'=>(int)$row['attempt_no'],'completedAt'=>$row['completed_at']??null);
    }
    public static function update(array $p,bool $resume=false): array|\WP_Error {
        $token=$p['token']??null;if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))return self::error('검정 식별자가 올바르지 않습니다.');
        $row=Repository::run($token,get_current_user_id());if(!$row)return self::error('검정에 접근할 수 없습니다.',404);
        if (!self::visible_run($row)) return self::error('현재 볼 수 없는 평가입니다.',404);
        if($resume){try{return self::run_view(Repository::settle($row));}catch(\RuntimeException|\JsonException $error){return self::error('검정의 고정 코드를 읽지 못했습니다. 저장을 다시 시도하세요.',500);}}
        $request=$p['requestId']??null;
        if(!is_string($request)||!preg_match('/^[A-Za-z0-9-]{8,64}$/D',$request))return self::error('요청 번호를 확인하세요.');
        if(hash_equals($row['last_request'],$request))return self::update_view($row,!empty($p['compact']));
        if(!is_int($p['revision']??null)||$p['revision']!==(int)$row['revision'])return self::error('다른 창에서 진행되었습니다. 이어 하기로 갱신하세요.',409);
        $now=microtime(true);
        try{$s=Rules::apply(Repository::state($row),$p['events']??array(),$now,!empty($p['finish']));}catch(\InvalidArgumentException $e){return self::error($e->getMessage());}catch(\RuntimeException|\JsonException $e){return self::error('검정의 고정 코드를 읽지 못했습니다. 저장을 다시 시도하세요.',500);}
        global $wpdb;if(!Repository::save($row,$s,$request,true,$now))return self::error('저장되지 않았거나 다른 요청이 먼저 처리되었습니다. 이어 하기로 갱신하세요.',!empty($wpdb->last_error)?500:409);
        $row['state_json']=wp_json_encode(Repository::checkpoint($s));$row['revision']++;$row['last_request']=$request;return self::update_view($row,!empty($p['compact']),$s);
    }
    private static function visible_run(array $row): bool {
        if ((int)$row['evaluation_id']===0) return true;
        $evaluation=Repository::evaluation((int)$row['evaluation_id']);
        return $evaluation!==null&&$evaluation['status']==='open';
    }
    private static function update_view(array $row,bool $compact,?array $state=null): array|\WP_Error {$view=self::run_view($row,$state);if($compact&&!is_wp_error($view))unset($view['samples']);return $view;}
    public static function result_row(array $row): array {
        $m=isset($row['state_json'])?Rules::metrics(Repository::state($row),microtime(true)):json_decode($row['metrics_json'],true,512,JSON_THROW_ON_ERROR);
        return array('id'=>(int)$row['id'],'version'=>$row['version'],'attemptNo'=>(int)$row['attempt_no'],'status'=>$row['status'],'completedAt'=>$row['completed_at']??null)+$m;
    }
    private static function attempt_result(array $run,array $criteria,string $version): array {
        return self::result_row($run)+['rubricResult'=>$run['version']===$version?Rubric::result($criteria,$run):null];
    }
    public static function results(int $id,$page=1,$size=20,bool $export=false,?int $student=null,array $filters=array()): array|\WP_Error {
        $evaluation=self::owned($id);if(is_wp_error($evaluation))return $evaluation;
        $filters=self::result_filters($export?array_intersect_key($filters,array('group'=>true)):$filters);if(is_wp_error($filters))return $filters;
        global $wpdb;$targets=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.Repository::table('targets').' WHERE evaluation_id=%d ORDER BY user_id ASC',$id),ARRAY_A);
        if(!is_array($targets))return self::error('대상 학생을 읽지 못했습니다.',500);
        $config=json_decode($evaluation['config_json'],true);$version=$config['version'];$criteria=$config['rubric']??[];
        if($student!==null){
            if(!in_array($student,array_map('intval',array_column($targets,'user_id')),true))return self::error('평가 대상 학생이 아닙니다.',404);
            $runs=self::user_runs($id,$student);if(is_wp_error($runs))return $runs;
            $best=Rubric::best_finished(array_filter($runs,static fn($r)=>$r['version']===$version),$criteria);
            $result=Rubric::result($criteria,$best);
            $active=(bool)array_filter($runs,static fn($r)=>$r['status']==='running'&&$r['version']===$version);
            $current=$best?self::result_row($best)+['resultStatus'=>'finished','rubricResult'=>$result]:['resultStatus'=>$active?'running':'absent'];
            $reviews=Review::rows($id);if(is_wp_error($reviews))return $reviews;
            $review=Review::view($reviews[$student]??null,$current);
            return ['rubricResult'=>$result,'attempts'=>array_map(static fn($r)=>self::attempt_result($r,$criteria,$version),$runs),'review'=>$review,'running'=>$active];
        }
        $runs=$wpdb->get_results($wpdb->prepare('SELECT '.Repository::summary_columns().' FROM '.Repository::table('runs').' WHERE evaluation_id=%d AND version=%s ORDER BY attempt_no DESC',$id,$version),ARRAY_A);
        if(!is_array($runs))return self::error('평가 결과를 읽지 못했습니다.',500);
        $byUser=array();foreach($runs as $run){$run=Repository::settle_summary($run);$byUser[(int)$run['user_id']][]=$run;}
        $rows=array();$summary=array('assigned'=>count($targets),'completed'=>0,'running'=>0,'absent'=>0);
        $reviews=Review::rows($id);if(is_wp_error($reviews))return $reviews;
        foreach($targets as $target){
            $user=(int)$target['user_id'];$attempts=$byUser[$user]??array();
            $active=array_values(array_filter($attempts,static fn($r)=>$r['status']==='running'));
            $best=Rubric::best_finished($attempts,$criteria);$record=$best??($attempts[0]??null);$status=$active?'running':($record?$record['status']:'absent');$summary[$status==='finished'?'completed':$status]++;
            $u=get_userdata($user);$rows[]=array('userId'=>$user,'name'=>$u?$u->display_name:'학생 #'.$user,'groups'=>array_values(array_unique(json_decode($target['groups_json'],true))),'status'=>$status,'attempts'=>count($attempts),
                'resultStatus'=>$record?$record['status']:'absent','activeAttemptNo'=>$active?(int)$active[0]['attempt_no']:null,'rubricResult'=>Rubric::result($criteria,$best))
                +($record?self::result_row($record):array('effectiveCpm'=>0,'inputAccuracy'=>0,'finalAccuracy'=>0,'validCharacters'=>0,'mistakes'=>0,'qualified'=>false,'completedAt'=>null));
            $last=count($rows)-1;$rows[$last]['review']=Review::view($reviews[$user]??null,$rows[$last]);
        }
        $groups=array();$final=array();$maximum=0;
        foreach($rows as &$row){
            foreach($row['groups'] as $group)$groups[]=(string)$group;
            $row['quality']=!empty($row['verificationIssue'])?'review':($row['resultStatus']==='finished'?($row['qualified']?'qualified':'below'):'pending');
            if($row['resultStatus']==='finished')$final[]=$row;
            $maximum=max($maximum,(float)$row['effectiveCpm']);
        }unset($row);
        $groups=array_values(array_unique($groups,SORT_STRING));sort($groups,SORT_STRING);
        if($filters['group']!==''&&!in_array($filters['group'],$groups,true))return self::error('평가 대상 그룹을 확인하세요.');
        $count=count($final);
        $comparison=array('finalCount'=>$count,'averageCpm'=>$count?round(array_sum(array_column($final,'effectiveCpm'))/$count,1):null,
            'averageInputAccuracy'=>$count?round(array_sum(array_column($final,'inputAccuracy'))/$count,1):null,
            'cpmMax'=>max(1,$final?max(array_column($final,'effectiveCpm')):$maximum));
        // Filter and sort the whole authorized roster, never just the visible page.
        $rows=array_values(array_filter($rows,static function($row)use($filters){
            if($filters['status']!=='all'&&$row['status']!==$filters['status'])return false;
            if($filters['group']!==''&&!in_array($filters['group'],$row['groups'],true))return false;
            if($filters['quality']!=='all'&&$row['quality']!==$filters['quality'])return false;
            return $filters['search']===''||preg_match('/'.preg_quote($filters['search'],'/').'/iu',implode(' ',array_merge(array($row['name'],(string)$row['userId']),$row['groups'])))===1;
        }));
        usort($rows,static function($a,$b)use($filters){
            $sort=$filters['sort'];$direction=$filters['direction']==='desc'?-1:1;
            if(in_array($sort,array('cpm','accuracy'),true)){
                if(($a['status']==='absent')!==($b['status']==='absent'))return $a['status']==='absent'?1:-1;
                $key=$sort==='cpm'?'effectiveCpm':'inputAccuracy';$order=$a[$key]<=>$b[$key];
            }elseif($sort==='status'){$order=array('running'=>0,'absent'=>1,'finished'=>2)[$a['status']]<=>array('running'=>0,'absent'=>1,'finished'=>2)[$b['status']];}
            else{$order=strnatcasecmp($a['name'],$b['name']);}
            return $order*$direction?:strnatcasecmp($a['name'],$b['name'])?:$a['userId']<=>$b['userId'];
        });
        $pagination=Page::meta(count($rows),$page,$size);
        return array('evaluation'=>self::evaluation_view($evaluation),'summary'=>$summary,'comparison'=>$comparison,'groups'=>$groups,'filters'=>$filters,
            'rows'=>$export?$rows:array_slice($rows,$pagination['offset'],$pagination['perPage']),'pagination'=>$pagination);
    }
    private static function result_filters(array $filters): array|\WP_Error {
        $values=array('status'=>'all','quality'=>'all','group'=>'','search'=>'','sort'=>'name','direction'=>'asc');
        foreach($values as $key=>$default){if(isset($filters[$key])&&!is_string($filters[$key]))return self::error('결과 조회 조건을 확인하세요.');$values[$key]=$filters[$key]??$default;}
        if(!in_array($values['status'],array('all','finished','running','absent'),true)||!in_array($values['quality'],array('all','qualified','below','review'),true)
            ||!in_array($values['sort'],array('name','cpm','accuracy','status'),true)||!in_array($values['direction'],array('asc','desc'),true)
            ||count(Rules::chars($values['search']))>100||count(Rules::chars($values['group']))>191)return self::error('결과 조회 조건을 확인하세요.');
        $values['search']=trim(sanitize_text_field($values['search']));return $values;
    }
    public static function leaderboard(string $sample,$page=1,$size=20,string $version=Rules::VERSION,string $lineEnding='enter',?array $users=null): array|\WP_Error {
        global $wpdb;$ids=array_column(self::samples(),'id');if(!in_array($sample,$ids,true)&&!preg_match('/^tier-(python|c)-(beginner|intermediate|advanced)$/D',$sample))return self::error('검정 예제를 선택하세요.');
        if(!Rules::supports($version))return self::error('검정 채점 버전을 확인하세요.');
        if(!in_array($lineEnding,array('enter','space-enter'),true))return self::error('줄 끝 입력 설정을 확인하세요.');
        if($lineEnding==='space-enter')$sample.=':space-enter';
        $table=Repository::table('runs');
        $scope='';
        if($users!==null){
            $users=array_values(array_unique(array_filter($users,static fn($id)=>is_int($id)&&$id>0)));
            $scope=$users===[]?' AND 1=0':$wpdb->prepare(' AND user_id IN ('.implode(',',array_fill(0,count($users),'%d')).')',...$users);
        }
        $due=$wpdb->get_results($wpdb->prepare('SELECT '.Repository::summary_columns()." FROM {$table} WHERE evaluation_id=0 AND version=%s AND challenge=%s AND status='running' AND deadline_at<%s{$scope} LIMIT 2000",$version,$sample,gmdate('Y-m-d H:i:s',time()-3)),ARRAY_A);
        if(!is_array($due))return self::error('종료된 검정 결과를 확정하지 못했습니다.',500);
        foreach($due as $run)Repository::settle_summary($run);
        $rows=$wpdb->get_results($wpdb->prepare('SELECT '.Repository::summary_columns()." FROM {$table} WHERE evaluation_id=0 AND version=%s AND challenge=%s AND status='finished' AND qualified=1{$scope} ORDER BY effective_cpm DESC,input_accuracy DESC,id ASC",$version,$sample),ARRAY_A);
        if(!is_array($rows))return self::error('새 검정 순위를 읽지 못했습니다.',500);
        $best=array();foreach($rows as $row)if(!isset($best[$row['user_id']]))$best[$row['user_id']]=$row;
        $rows=array_values($best);$leaders=array();$personal=null;$previous=null;$rank=0;
        foreach($rows as $i=>$row){$m=self::result_row($row);$key=$m['effectiveCpm'].':'.$m['inputAccuracy'];if($key!==$previous)$rank=$i+1;$previous=$key;
            $u=get_userdata((int)$row['user_id']);$name=(int)$row['user_id']===get_current_user_id()?'나':(Capabilities::can_manage()&&$u?$u->display_name:'도전자');
            $entry=array('rank'=>$rank,'name'=>$name,'playerName'=>$name,'score'=>$m['effectiveCpm'],'accuracy'=>$m['inputAccuracy'],'effectiveCpm'=>$m['effectiveCpm'],'durationSeconds'=>$m['durationSeconds'],'isMe'=>(int)$row['user_id']===get_current_user_id())+\EduGames\Rankings\Record_Moderation::fields('typing',(int)$row['id'],'code-typing');
            if((int)$row['user_id']===get_current_user_id())$personal=$entry;$leaders[]=$entry;
        }
        $pagination=Page::meta(count($leaders),$page,$size);
        return array('version'=>$version,'leaderboard'=>array_slice($leaders,$pagination['offset'],$pagination['perPage']),'pagination'=>$pagination,'myRank'=>$personal['rank']??null,
            'overview'=>array('participants'=>count($leaders),'topScore'=>$leaders[0]['score']??0,'personal'=>$personal));
    }
}
