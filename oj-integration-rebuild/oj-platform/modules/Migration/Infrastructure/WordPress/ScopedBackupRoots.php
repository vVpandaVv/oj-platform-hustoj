<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

/** Only current explicit teaching relationships may expand an own-data export. */
final class ScopedBackupRoots
{
    /** @param \Closure(int,string,int):bool $canManage */
    /** @param array<string,string> $addonNamespaces Add-on namespace => add-on id, from the platform namespace ledger and the registered backup catalog. */
    public function __construct(private ScopedBackupDatabase $db,private \Closure $canManage,private array $addonNamespaces=[]) {}

    /** content_shares.owner is 'platform' or 'addon:<namespace>'; only these platform item types have a core backup table. */
    private const CORE_SHARED=['quiz_bank_question'=>'quiz_question_bank','problem_book'=>'problem_book_categories'];

    public function resolve(array $scope,array $columns): array
    {
        $global=$scope['global'];$actor=$scope['actor'];$mode=$scope['mode'];
        $roots=$scope+['actorId'=>$actor,'classIds'=>[],'groupIds'=>[],'contestIds'=>[],'ownedProblemIds'=>[],
            'sharedItems'=>[],'coreSharedItems'=>[],'workflowContextKeys'=>[],'participationScopeKeys'=>[],'submissionIds'=>[],'quizAttemptIds'=>[]];
        if(isset($columns['schools'])){
            $defaults=$this->db->ids('SELECT id FROM schools WHERE is_default=1');
            if(count($defaults)>1)throw new \DomainException('기본 학교 소유권을 확인하세요.');
            if($defaults)$roots['defaultSchoolId']=$defaults[0];
        }
        foreach(['class'=>'classes','group'=>'learning_groups','contest'=>'contest_settings'] as $kind=>$table){
            if(!isset($columns[$table]))continue;
            $idColumn=$kind==='contest'?'contest_id':'id';
            if($global){$where='1=1';$args=[];}
            elseif($mode==='school'){$keys=$scope['schoolKeys'];if(in_array(0,$keys,true)&&isset($roots['defaultSchoolId']))$keys[]=$roots['defaultSchoolId'];$c=ScopedBackupDatabase::condition('school_id',$keys);$where=$c['sql'];$args=$c['params'];if(in_array(0,$scope['schoolKeys'],true))$where='('.$where.' OR school_id IS NULL)';}
            else{
                $where='owner_user_id=?';$args=[$actor];
                if($kind==='class'){$where.=' OR id IN (SELECT class_id FROM class_instructors WHERE user_id=? AND status=\'active\' AND revoked_at IS NULL)';$args[]=$actor;}
                if($kind==='group'){$where.=' OR id IN (SELECT group_id FROM group_managers WHERE user_id=? AND revoked_at IS NULL)';$args[]=$actor;}
                if($kind==='contest'){$where.=' OR contest_id IN (SELECT contest_id FROM contest_managers WHERE user_id=? AND status=\'active\' AND revoked_at IS NULL)';$args[]=$actor;}
                $where='('.$where.')'.(in_array('deleted_at',$columns[$table],true)?' AND deleted_at IS NULL':'');
            }
            $ids=$this->db->ids('SELECT '.ScopedBackupDatabase::identifier($idColumn).' FROM '.ScopedBackupDatabase::identifier($table).' WHERE '.$where,$args);
            if($mode==='own')$ids=array_values(array_filter($ids,fn($id)=>($this->canManage)($actor,$kind,(int)$id)));
            $roots[$kind.'Ids']=$ids;
        }
        if(isset($columns['problem_ownerships'])){
            if($global){$where='1=1';$args=[];}elseif($mode==='own'){$where='owner_user_id=?';$args=[$actor];}
            else{$keys=$scope['schoolKeys'];if(in_array(0,$keys,true)&&isset($roots['defaultSchoolId']))$keys[]=$roots['defaultSchoolId'];$c=ScopedBackupDatabase::condition('school_id',$keys);$where=$c['sql'];$args=$c['params'];if(in_array(0,$scope['schoolKeys'],true))$where='('.$where.' OR school_id IS NULL)';}
            $roots['ownedProblemIds']=$this->db->ids('SELECT problem_id FROM problem_ownerships WHERE '.$where,$args);
        }
        if(isset($columns['content_shares'])){
            if($global){$where='1=1';$args=[];}elseif($mode==='own'){$where='creator_user_id=?';$args=[$actor];}
            else{$c=ScopedBackupDatabase::condition('school_key',$scope['schoolKeys']);$where=$c['sql'];$args=$c['params'];}
            foreach($this->db->rows('SELECT owner,item_type,item_id FROM content_shares WHERE '.$where,$args) as $r){
                $owner=(string)$r['owner'];$type=(string)$r['item_type'];$id=(string)$r['item_id'];
                if($owner==='platform'){if(isset(self::CORE_SHARED[$type]))$roots['coreSharedItems'][self::CORE_SHARED[$type]][]=$id;continue;}
                // Unknown or unregistered owners are not exported: they cannot be tied to a backed-up add-on.
                $addon=str_starts_with($owner,'addon:')?($this->addonNamespaces[substr($owner,6)]??null):null;
                if($addon!==null&&preg_match('/^[a-z0-9_-]{1,60}$/D',$type))$roots['sharedItems'][$addon][$type][]=$id;
            }
        }
        if(!$global&&isset($columns['submission_contexts'])){
            $c=ScopedBackupDatabase::condition('class_id',$roots['classIds']);$g=ScopedBackupDatabase::condition('group_id',$roots['groupIds']);
            $roots['submissionIds']=$this->db->ids('SELECT submission_id FROM submission_contexts WHERE ('.$c['sql'].') OR ('.$g['sql'].')',array_merge($c['params'],$g['params']));
        }
        return $roots;
    }

    public function ai(array $roots,array $columns): array
    {
        $out=['mode'=>$roots['mode'],'global'=>$roots['global'],'ownedProjectIds'=>[],'ownedWorksheetIds'=>[],
            'managedAssignmentIds'=>[],'schoolSharedProjectIds'=>[],'schoolSharedWorksheetIds'=>[]];
        if($roots['global'])return $out;
        if($roots['mode']==='own'){
            $out['ownedProjectIds']=$this->db->ids('SELECT id FROM oj_ai_assessment_projects WHERE owner_user_id=?',[$roots['actor']]);
            $out['ownedWorksheetIds']=$this->db->ids('SELECT id FROM oj_ai_worksheets WHERE owner_user_id=?',[$roots['actor']]);
        }else{
            $out['schoolSharedProjectIds']=$roots['sharedItems']['oj-ai-dashboard']['assessment_project']??[];
            $out['schoolSharedWorksheetIds']=$roots['sharedItems']['oj-ai-dashboard']['worksheet']??[];
        }
        $parts=[];$args=[];
        foreach(['class','group'] as $type){foreach($roots[$type.'Ids'] as $id){$parts[]='(context_type=? AND context_id=?)';array_push($args,$type,$type.':'.$id);}}
        // The assignment context, not ownership of the reusable worksheet, controls learner data.
        if($parts)$out['managedAssignmentIds']=$this->db->ids('SELECT id FROM oj_ai_assignments WHERE '.implode(' OR ',$parts),$args);
        return $out;
    }
}
