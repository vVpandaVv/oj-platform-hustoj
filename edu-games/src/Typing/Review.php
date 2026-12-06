<?php
declare(strict_types=1);
namespace EduGames\Typing;

/**
 * D-016/D-017 teacher review per learner. Scores stay automatic (Rubric); this only records
 * the teacher's approval of a score snapshot, the written feedback and its approval,
 * the 특기사항 (observation basis + sentence) and its approval, and what was published.
 * Publishing stores a snapshot: later edits or approvals reach the learner only after publishing again.
 */
final class Review {
    public const TEXTS=['feedback'=>'feedback','strengths'=>'strengths','nextSteps'=>'next_steps','overall'=>'overall'];
    public const MAX_TEXT=2000;
    public const MAX_NOTE=500;
    public const MAX_BULK=100;

    public static function rows(int $evaluation): array|\WP_Error {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.Repository::table('reviews').' WHERE evaluation_id=%d',$evaluation),ARRAY_A);
        if(!is_array($rows))return Service::error('교사 검토 기록을 읽지 못했습니다.',500);
        $map=[];foreach($rows as $row)$map[(int)$row['user_id']]=$row;
        return $map;
    }
    private static function row(int $evaluation,int $user): ?array {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table('reviews').' WHERE evaluation_id=%d AND user_id=%d',$evaluation,$user),ARRAY_A)?:null;
    }

    /** Snapshot of the automatic result the teacher confirms. Null when there is nothing final to approve. */
    public static function snapshot(array $result): ?array {
        if(($result['resultStatus']??null)!=='finished'||!empty($result['verificationIssue'])||empty($result['id']))return null;
        return ['runId'=>(int)$result['id'],'attemptNo'=>(int)($result['attemptNo']??0),'effectiveCpm'=>(float)($result['effectiveCpm']??0),
            'inputAccuracy'=>(float)($result['inputAccuracy']??0),'qualified'=>!empty($result['qualified']),'completedAt'=>$result['completedAt']??null,
            'rubricResult'=>$result['rubricResult']??null];
    }
    private static function same_score(?array $a,?array $b): bool {
        return $a!==null&&$b!==null&&$a['runId']===$b['runId']&&($a['rubricResult']['total']??null)===($b['rubricResult']['total']??null);
    }

    private static function feedback_texts(?array $row): array {$texts=[];foreach(self::TEXTS as $key=>$column)$texts[$key]=(string)($row[$column]??'');return $texts;}
    private static function has_text(array $texts): bool {foreach(array_keys(self::TEXTS) as $key)if(trim((string)($texts[$key]??''))!=='')return true;return false;}
    /** Stored publish snapshot. Null for rows published before D-017 (they published feedback only, never 특기사항). */
    private static function published(?array $row): ?array {
        $json=$row['published_json']??null;if(!is_string($json)||$json==='')return null;
        $data=json_decode($json,true);return is_array($data)?$data:null;
    }
    /** What a publish now would show: approved feedback and, when asked, the approved 특기사항. */
    private static function publication(?array $row,bool $feedback,bool $notes): array {
        $texts=self::feedback_texts($row);$note=trim((string)($row['note']??''));
        return ['includeFeedback'=>$feedback,'includeNotes'=>$notes,
            'feedback'=>$feedback&&!empty($row['feedback_approved'])&&self::has_text($texts)?$texts:null,
            'note'=>$notes&&!empty($row['note_approved'])&&$note!==''?$note:null];
    }

    /** Teacher view. A stored approval whose representative attempt changed afterwards needs approval again. */
    public static function view(?array $row,?array $result=null): array {
        $score=$row&&is_string($row['score_json']??null)?json_decode($row['score_json'],true):null;
        $stored=!empty($row['score_approved'])&&is_array($score);
        $current=$result!==null?self::snapshot($result):null;
        $stale=$stored&&$result!==null&&!self::same_score($score,$current);
        $view=['scoreApproved'=>$stored&&!$stale,'scoreStale'=>$stale,'score'=>$stored?$score:null,'scoreApprovedAt'=>$row['score_approved_at']??null,
            'feedbackApproved'=>!empty($row['feedback_approved']),'feedbackApprovedAt'=>$row['feedback_approved_at']??null,
            'published'=>!empty($row['published']),'publishedAt'=>$row['published_at']??null,'revision'=>(int)($row['revision']??0),'updatedAt'=>$row['updated_at']??null];
        $view+=self::feedback_texts($row);
        $view['hasFeedback']=self::has_text($view);
        $view['feedbackState']=$view['feedbackApproved']&&$view['hasFeedback']?'approved':($view['hasFeedback']?'draft':'none');
        $view['noteBasis']=(string)($row['note_basis']??'');$view['note']=(string)($row['note']??'');
        $view['hasNote']=trim($view['note'])!=='';
        $view['noteApproved']=!empty($row['note_approved'])&&$view['hasNote'];$view['noteApprovedAt']=$row['note_approved_at']??null;
        $view['noteRecheck']=!empty($row['note_recheck'])&&$view['hasNote'];
        $view['noteState']=!$view['hasNote']?'none':($view['noteRecheck']?'recheck':($view['noteApproved']?'approved':'draft'));
        $snapshot=self::published($row);
        $view['publishedFeedback']=$view['published']&&($snapshot===null?$view['feedbackApproved']:$snapshot['feedback']!==null);
        $view['publishedNotes']=$view['published']&&$snapshot!==null&&$snapshot['note']!==null;
        $changed=false;
        if($view['published']&&$snapshot!==null){
            $now=self::publication($row,!empty($snapshot['includeFeedback']),!empty($snapshot['includeNotes']));
            $changed=$now['feedback']!==$snapshot['feedback']||$now['note']!==$snapshot['note'];
        }
        $view['publishState']=!$view['published']?'unpublished':($changed?'changed':'published');
        return $view;
    }

    /**
     * Learner sees the published snapshot only. 특기사항 appear only when the publish included them.
     * Rows published before D-017 keep their old meaning: approved feedback, no 특기사항.
     */
    public static function learner(int $evaluation,int $user): ?array {
        return self::public_row(self::row($evaluation,$user));
    }
    public static function public_row(?array $row): ?array {
        if(!$row||empty($row['published'])||empty($row['score_approved']))return null;
        $snapshot=self::published($row);
        if($snapshot===null){
            if(empty($row['feedback_approved']))return null;
            return ['publishedAt'=>$row['published_at']??null]+self::feedback_texts($row);
        }
        if($snapshot['feedback']===null&&$snapshot['note']===null)return null;
        $view=['publishedAt'=>$row['published_at']??null];
        if(is_array($snapshot['feedback']))foreach(array_keys(self::TEXTS) as $key)$view[$key]=(string)($snapshot['feedback'][$key]??'');
        if(is_string($snapshot['note']))$view['note']=$snapshot['note'];
        return $view;
    }

    private static function clean($value,int $max,string $label): string|\WP_Error {
        if(!is_string($value))return Service::error($label.' 입력값을 확인하세요.');
        $value=trim(function_exists('sanitize_textarea_field')?sanitize_textarea_field($value):strip_tags($value));
        if(count(Rules::chars($value))>$max)return Service::error($label.'은 '.$max.'자까지 입력할 수 있습니다.');
        return $value;
    }
    private static function texts(array $p): array|\WP_Error {
        $texts=[];
        foreach(self::TEXTS as $key=>$column){
            $value=$p[$key]??'';
            if(!is_string($value))return Service::error('피드백 입력값을 확인하세요.');
            $value=trim(function_exists('sanitize_textarea_field')?sanitize_textarea_field($value):strip_tags($value));
            if(count(Rules::chars($value))>self::MAX_TEXT)return Service::error('각 항목은 '.self::MAX_TEXT.'자까지 입력할 수 있습니다.');
            $texts[$column]=$value;
        }
        return $texts;
    }
    private static function target(int $evaluation,int $user): bool {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$evaluation,$user))===$user;
    }
    private static function write(int $evaluation,int $user,?array $existing,array $fields): bool {
        global $wpdb;$now=gmdate('Y-m-d H:i:s');
        $fields['updated_at']=$now;$fields['revision']=(int)($existing['revision']??0)+1;
        if(!$existing)return false!==$wpdb->insert(Repository::table('reviews'),['evaluation_id'=>$evaluation,'user_id'=>$user]+$fields);
        $sets=[];$args=[];
        foreach($fields as $column=>$value){
            if($value===null){$sets[]=$column.'=NULL';continue;}
            $sets[]=$column.'='.(is_int($value)?'%d':'%s');$args[]=$value;
        }
        array_push($args,$evaluation,$user,(int)$existing['revision']);
        return 1===$wpdb->query($wpdb->prepare('UPDATE '.Repository::table('reviews').' SET '.implode(',',$sets).' WHERE evaluation_id=%d AND user_id=%d AND revision=%d',...$args));
    }
    /** Shared optimistic save: $change returns the columns to write, or null when nothing changed. */
    private static function store(int $id,int $student,array $p,string $what,callable $change): array|\WP_Error {
        $evaluation=Service::owned($id);if(is_wp_error($evaluation))return $evaluation;
        if($evaluation['status']==='draft')return Service::error('배포한 평가에서만 '.$what.'을 작성할 수 있습니다.',409);
        if(!is_int($p['revision']??null)||$p['revision']<0)return Service::error('검토 기록 버전을 확인하세요.');
        $result=Repository::evaluation_transaction($id,static function()use($id,$student,$p,$what,$change){
            $row=Service::owned($id);if(is_wp_error($row))return $row;
            if(!self::target($id,$student))return Service::error('평가 대상 학생이 아닙니다.',404);
            $existing=self::row($id,$student);
            if((int)($existing['revision']??0)!==$p['revision'])return Service::error('다른 화면에서 먼저 저장했습니다. 다시 불러온 뒤 수정하세요.',409);
            $fields=$change($existing);
            if($fields===null)return ['changed'=>false];
            if(!self::write($id,$student,$existing,$fields))return Service::error($what.'을 저장하지 못했습니다.',500);
            return ['changed'=>true];
        });
        if(is_wp_error($result))return $result;
        $current=Service::results($id,1,20,false,$student);if(is_wp_error($current))return $current;
        return ['review'=>$current['review'],'changed'=>$result['changed']];
    }

    /** Save the four feedback fields. Any change clears the feedback approval only. */
    public static function save(int $id,int $student,array $p): array|\WP_Error {
        $evaluation=Service::owned($id);if(is_wp_error($evaluation))return $evaluation;
        $texts=self::texts($p);if(is_wp_error($texts))return $texts;
        return self::store($id,$student,$p,'피드백',static function(?array $existing)use($texts){
            $changed=false;foreach($texts as $column=>$value)if((string)($existing[$column]??'')!==$value)$changed=true;
            return $changed?$texts+['feedback_approved'=>0,'feedback_approved_at'=>null,'feedback_approved_by'=>0]:null;
        });
    }

    /**
     * D-017 특기사항: teacher observation basis + one sentence (500 characters).
     * A new sentence clears the approval; a changed basis under an unchanged sentence marks it 재확인 필요.
     */
    public static function save_note(int $id,int $student,array $p): array|\WP_Error {
        $evaluation=Service::owned($id);if(is_wp_error($evaluation))return $evaluation;
        $basis=self::clean($p['noteBasis']??'',self::MAX_TEXT,'교사 관찰·평가 근거');if(is_wp_error($basis))return $basis;
        $note=self::clean($p['note']??'',self::MAX_NOTE,'특기사항');if(is_wp_error($note))return $note;
        return self::store($id,$student,$p,'특기사항',static function(?array $existing)use($basis,$note){
            $noteChanged=(string)($existing['note']??'')!==$note;$basisChanged=(string)($existing['note_basis']??'')!==$basis;
            if(!$noteChanged&&!$basisChanged)return null;
            $fields=['note_basis'=>$basis,'note'=>$note];
            if($noteChanged)return $fields+['note_approved'=>0,'note_approved_at'=>null,'note_approved_by'=>0,'note_recheck'=>0];
            return $fields+['note_approved'=>0,'note_approved_at'=>null,'note_approved_by'=>0,'note_recheck'=>$note!==''?1:0];
        });
    }

    /**
     * One bulk action (score | feedback | note | publish) for at most 100 learners.
     * Each learner is checked separately; the other states are never changed.
     * publish takes includeFeedback (default on) and includeNotes (default off) and stores what was published.
     */
    public static function bulk(int $id,array $p): array|\WP_Error {
        $action=$p['action']??null;
        if(!in_array($action,['score','feedback','note','publish'],true))return Service::error('일괄 처리 종류를 확인하세요.');
        $ids=$p['userIds']??null;
        if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>self::MAX_BULK)return Service::error('한 번에 1명부터 '.self::MAX_BULK.'명까지 처리할 수 있습니다.');
        foreach($ids as $user)if(!is_int($user)||$user<1)return Service::error('학생 번호를 확인하세요.');
        if(count(array_unique($ids))!==count($ids))return Service::error('같은 학생이 중복되었습니다.');
        foreach(['includeFeedback','includeNotes'] as $key)if(array_key_exists($key,$p)&&!is_bool($p[$key]))return Service::error('공개 범위를 확인하세요.');
        $withFeedback=$p['includeFeedback']??true;$withNotes=$p['includeNotes']??false;
        $dry=!empty($p['dryRun']);
        $evaluation=Service::owned($id);if(is_wp_error($evaluation))return $evaluation;
        if($evaluation['status']==='draft')return Service::error('배포한 평가에서만 승인할 수 있습니다.',409);
        $work=static function()use($id,$ids,$action,$dry,$withFeedback,$withNotes){
            $evaluation=Service::owned($id);if(is_wp_error($evaluation))return $evaluation;
            $all=Service::results($id,1,20,true);if(is_wp_error($all))return $all;
            $rows=array_column($all['rows'],null,'userId');
            $reviews=self::rows($id);if(is_wp_error($reviews))return $reviews;
            $out=[];$counts=['success'=>0,'skipped'=>0,'failed'=>0];$scoreOnly=0;$withNote=0;$actor=get_current_user_id();$now=gmdate('Y-m-d H:i:s');
            foreach($ids as $user){
                $row=$rows[$user]??null;
                if(!$row){$out[]=['userId'=>$user,'name'=>'학생 #'.$user,'outcome'=>'failed','reason'=>'평가 대상 학생이 아님'];$counts['failed']++;continue;}
                $existing=$reviews[$user]??null;$view=self::view($existing,$row);$reason='';$fields=null;$publication=null;
                $unscored=$view['scoreStale']?'점수 재승인 필요':'점수 미승인';
                if($action==='score'){
                    $snapshot=self::snapshot($row);
                    if($row['status']==='running')$reason='응시 중';
                    elseif($row['status']==='absent'||$row['resultStatus']!=='finished')$reason='완료 기록 없음';
                    elseif(!$snapshot)$reason='전송 확인 필요';
                    elseif($view['scoreApproved'])$reason='이미 승인됨';
                    else $fields=['score_json'=>wp_json_encode($snapshot),'score_approved'=>1,'score_approved_at'=>$now,'score_approved_by'=>$actor];
                }elseif($action==='feedback'){
                    if(!$view['scoreApproved'])$reason=$unscored;
                    elseif(!$view['hasFeedback'])$reason='작성한 피드백 없음';
                    elseif($view['feedbackApproved'])$reason='이미 승인됨';
                    else $fields=['feedback_approved'=>1,'feedback_approved_at'=>$now,'feedback_approved_by'=>$actor];
                }elseif($action==='note'){
                    if(!$view['scoreApproved'])$reason=$unscored;
                    elseif(!$view['hasNote'])$reason='작성한 특기사항 없음';
                    elseif($view['noteApproved']&&!$view['noteRecheck'])$reason='이미 승인됨';
                    else $fields=['note_approved'=>1,'note_approved_at'=>$now,'note_approved_by'=>$actor,'note_recheck'=>0];
                }else{
                    $publication=self::publication($existing,$withFeedback,$withNotes);
                    if(!$view['scoreApproved'])$reason=$unscored;
                    elseif($view['published']&&(self::published($existing)??self::publication($existing,true,false))==$publication)$reason='이미 공개됨';
                    else $fields=['published'=>1,'published_at'=>$now,'published_by'=>$actor,'published_json'=>wp_json_encode($publication)];
                }
                $entry=['userId'=>$user,'name'=>$row['name']];
                if($fields===null){$out[]=$entry+['outcome'=>'skipped','reason'=>$reason];$counts['skipped']++;continue;}
                $note='';
                if($action==='publish'){
                    if($publication['feedback']===null)$scoreOnly++;
                    if($publication['note']!==null)$withNote++;
                    $note=$publication['feedback']===null&&$publication['note']===null?'점수만 공개':implode(' · ',array_filter([$publication['feedback']===null?'피드백 제외':'',$publication['note']!==null?'특기사항 포함':($withNotes?'특기사항 미승인':'')]));
                }
                if(!$dry&&!self::write($id,$user,$existing,$fields)){$out[]=$entry+['outcome'=>'failed','reason'=>'저장 실패'];$counts['failed']++;continue;}
                $out[]=$entry+['outcome'=>'success','reason'=>$note];$counts['success']++;
            }
            return ['action'=>$action,'dryRun'=>$dry,'results'=>$out,'counts'=>$counts,'scoreOnly'=>$scoreOnly,'withNotes'=>$withNote];
        };
        $result=$dry?$work():Repository::evaluation_transaction($id,$work);
        if(!is_wp_error($result)&&!$dry&&$result['counts']['success'])do_action('edu_games_typing_evaluation_changed',get_current_user_id(),$id,'review-'.$action);
        return $result;
    }
}
