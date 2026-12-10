<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;

/** Fixed projection of the configured judge store. Credentials, IPs and worker tokens are never read. */
final class ScopedJudgeBackupCatalog
{
    private const COLUMNS=[
        'problem'=>['problem_id','title','description','input','output','sample_input','sample_output','hint','source','time_limit','memory_limit','spj','defunct','accepted','submit','langmask','in_date','bann','front','body','rear','credits'],
        'solution'=>['solution_id','problem_id','user_id','time','memory','in_date','result','language','contest_id','valid','num','code_length','nick','judgetime','pass_rate'],
        'source_code'=>['solution_id','source'],'source_code_user'=>['solution_id','source'],
        'compileinfo'=>['solution_id','error'],'runtimeinfo'=>['solution_id','error'],
        'custominput'=>['solution_id','input_text'],
        'contest'=>['contest_id','title','start_time','end_time','defunct','description','private','langmask','user_id'],
        'contest_problem'=>['contest_id','problem_id','num'],
    ];

    /** @param array<string,string> $physicalNames Trusted connector mapping. */
    public static function plan(array $roots,string $actorLogin,array $physicalNames,array $columns):array
    {
        $global=($roots['mode']??'')==='global';$own=($roots['mode']??'')==='own';
        if(!in_array($roots['mode']??null,['own','school','global'],true)||$actorLogin==='')throw new DomainException('채점 자료 백업 범위를 확인하세요.');
        foreach(array_keys(self::COLUMNS) as $name){if(!isset($physicalNames[$name]))throw new DomainException('채점 저장소 이름 계약을 확인하세요.');ScopedBackupDatabase::identifier($physicalNames[$name]);}
        $solution=ScopedBackupDatabase::identifier($physicalNames['solution']);$contest=ScopedBackupDatabase::identifier($physicalNames['contest']);
        $conditions=[];
        if($global){$conditions['solution']=['sql'=>'1=1','params'=>[]];$conditions['contest']=['sql'=>'1=1','params'=>[]];}
        else{
            $s=ScopedBackupDatabase::condition('solution_id',self::ids($roots['submissionIds']??[]));
            $contests=ScopedBackupDatabase::condition('contest_id',self::ids($roots['contestIds']??[]));
            $s=['sql'=>'('.$s['sql'].' OR '.$contests['sql'].')','params'=>array_merge($s['params'],$contests['params'])];
            if($own)$s=['sql'=>'('.$s['sql'].' OR user_id=?)','params'=>array_merge($s['params'],[$actorLogin])];
            $conditions['solution']=$s;$conditions['contest']=ScopedBackupDatabase::condition('contest_id',self::ids($roots['contestIds']??[]));
        }
        $conditions['contest_problem']=['sql'=>'contest_id IN (SELECT contest_id FROM '.$contest.' WHERE '.$conditions['contest']['sql'].')','params'=>$conditions['contest']['params']];
        $p=ScopedBackupDatabase::condition('problem_id',self::ids($roots['ownedProblemIds']??[]));
        // Borrowed problems remain external anchors in an own/school snapshot; exporting their
        // private answer/test data would exceed ownership of the teacher's assignment.
        $conditions['problem']=$global?['sql'=>'1=1','params'=>[]]:$p;
        foreach(['source_code','source_code_user','compileinfo','runtimeinfo','custominput'] as $name)$conditions[$name]=[
            'sql'=>'solution_id IN (SELECT solution_id FROM '.$solution.' WHERE '.$conditions['solution']['sql'].')','params'=>$conditions['solution']['params']];
        $out=[];
        foreach(self::COLUMNS as $name=>$safe){
            $table=$physicalNames[$name];
            if(!isset($columns[$table])){
                if(in_array($name,['problem','solution','source_code','contest','contest_problem'],true))throw new DomainException('필수 채점 원문 저장소가 없습니다: '.$name);
                continue;
            }
            $projection=array_values(array_intersect($safe,$columns[$table]));
            $identity=$safe[0];if(!in_array($identity,$projection,true))throw new DomainException('채점 원문의 식별자 열을 확인하세요.');
            $out[$name]=['table'=>$table,'where'=>$conditions[$name]['sql'],'params'=>$conditions[$name]['params'],
                'projection'=>$projection,'columns'=>$projection,'sanitizer'=>'judge','logical_table'=>$name];
        }
        $anchor=['sql'=>'SELECT DISTINCT problem_id FROM '.$solution.' WHERE ('.$conditions['solution']['sql'].') AND problem_id NOT IN (SELECT problem_id FROM '.ScopedBackupDatabase::identifier($physicalNames['problem']).' WHERE '.$conditions['problem']['sql'].')',
            'params'=>array_merge($conditions['solution']['params'],$conditions['problem']['params']),'reason'=>'borrowed_problem_source_requires_same_installation'];
        return ['tables'=>$out,'guards'=>[],'anchors'=>$global?[]:[$anchor],'files'=>[],
            'metadata'=>['kind'=>'configured_judge_store','mode'=>$roots['mode'],'resume_jobs'=>false,'restore_accounts'=>false,
                'excluded'=>['database_credentials','user_passwords','student_ip_addresses','worker_tokens','live_queue_state'],
                'same_installation_external_problem_anchors'=>!$global]];
    }

    public static function logicalTables():array{return array_keys(self::COLUMNS);}
    private static function ids(array $ids):array
    {
        if(!array_is_list($ids)||count($ids)>100000)throw new DomainException('채점 백업 식별자 목록을 확인하세요.');
        foreach($ids as $id)if((!is_int($id)&&!is_string($id))||!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id))throw new DomainException('채점 백업 식별자를 확인하세요.');
        return array_values(array_unique($ids));
    }
}
