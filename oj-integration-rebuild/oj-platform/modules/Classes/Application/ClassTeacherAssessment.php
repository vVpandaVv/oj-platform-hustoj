<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use DateTimeZone;
use DomainException;
use Throwable;

/** Teacher-owned rubric drafts coexist with immutable official Judge evidence. */
final class ClassTeacherAssessment
{
    public function __construct(private readonly ApplicationDatabase $db,private readonly ClassService $classes,
        private readonly ClassProblemAssessment $engine,private readonly CurrentAccountProvider $accounts,private readonly Clock $clock) {}

    public static function rubric(array $definition,int $version):array
    {
        $criteria=[];
        foreach($definition['criteria'] as $i=>$criterion){
            $levels=[];$maximum=0;
            foreach($criterion['levels'] as $j=>$level){$maximum=max($maximum,$level['score']);$levels[]=['id'=>'l'.$j,
                'label'=>$level['label']!==''?$level['label']:$level['min'].'~'.$level['max'].'개','score'=>$level['score'],
                'description'=>'공식 해결 수 '.$level['min'].'~'.$level['max'].'개에 대응하는 등급'];}
            $criteria[]=['id'=>'c'.$i,'title'=>$criterion['name'],'maximum'=>$maximum,'rule'=>'fixed','levels'=>$levels,
                'required'=>true,'evidenceRequired'=>true];
        }
        return R::definition(['version'=>'class:'.$version.':'.R::hash($definition),'criteria'=>$criteria]);
    }

    public static function data(?string $json):array
    {
        if($json===null||$json===''){return [];}$value=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($value)){throw new DomainException('교사 채점 보관 자료를 확인하세요.');}return $value;
    }

    public static function basis(array $row):string
    {
        return R::hash(['version'=>$row['version'],'rubric'=>$row['assessmentRubric'],'submission'=>$row['submissionVersion'],
            'official'=>$row['engineResult'],'status'=>$row['status']]);
    }

    /** Projection does not overwrite the source engine result or the student's last publication. */
    public static function project(array $row,?string $stored,array $definition,string $submission):array
    {
        $row['engineResult']=$row['result'];$row['classDefinition']=$definition;$row['assessmentRubric']=self::rubric($definition,(int)$row['version']);
        $row['submissionVersion']=$submission;$row['teacherGrade']=self::data($stored);
        $row['sourceHash']=self::basis($row);
        $confirmed=$row['teacherGrade']['confirmed']??null;
        $row['teacherGradeStale']=$confirmed!==null&&!hash_equals($confirmed['sourceHash'],$row['sourceHash']);
        if($confirmed!==null){$row['result']=$confirmed['result'];}
        return $row;
    }

    private function authorize(int $actor,int $id):void
    {
        $account=$this->accounts->current();
        if($account->identity()?->userId()!==$actor||$account->profile()?->userId()!==$actor||!$account->isActive()||$account->mustChangePassword()){
            throw new DomainException('활성 교사 계정으로 로그인하세요.');}
        $class=$this->classes->findManaged($id,$actor);
        if(!$class->isEnabled()||$class->isDeleted()){throw new DomainException('활성 수업의 평가만 변경할 수 있습니다.');}
    }

    public function save(int $actor,int $classId,int $student,int $version,int $revision,string $sourceHash,array $items,
        string $reason,string $command,bool $confirm=false,bool $useEngine=false,string $draftHash=''):array
    {
        $this->authorize($actor,$classId);
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,159}$/D',$command)){throw new DomainException('요청 식별자를 확인하세요.');}
        $reason=R::text($reason,2000,'정정 사유');
        $request=compact('classId','student','version','revision','sourceHash','items','reason','confirm','useEngine','draftHash');$requestHash=R::hash($request);
        $this->db->beginTransaction();
        try{
            $locked=$this->db->row('SELECT assessment_revision, enabled, deleted_at FROM classes WHERE id = %d FOR UPDATE',[$classId]);
            if(!$locked||!(int)$locked['enabled']||$locked['deleted_at']!==null){throw new DomainException('수업 상태가 바뀌었습니다.');}
            $this->authorize($actor,$classId);
            $prior=$this->db->row('SELECT payload FROM class_assessment_history WHERE class_id = %d AND actor_id = %d AND event = %s AND reason = %s ORDER BY id DESC LIMIT 1',[$classId,$actor,'teacher_grade',$command]);
            if($prior){$event=self::data($prior['payload']);if(!hash_equals($event['requestHash'],$requestHash)){throw new DomainException('같은 요청 식별자에 다른 내용이 포함되었습니다.');}$this->db->commit();return $event['response'];}
            if(!$this->classes->isActiveLearner($classId,$student)){throw new DomainException('현재 수업에 참여하는 학생을 선택하세요.');}
            $state=$this->engine->teacher($actor,$classId);$row=$state['rows'][$student]??null;
            if(!$row||$row['version']!==$version||$row['revision']!==$revision||!hash_equals($row['sourceHash'],$sourceHash)){
                throw new DomainException('학생의 평가·제출·기준 판이 바뀌었습니다. 초안을 보존하고 최신 자료를 비교하세요.');}
            if(in_array($row['status'],['참여 자격 확인 필요','문제 제공 여부 확인','계정 확인 필요','이전 배포판 확인 필요'],true)){
                throw new DomainException('제출 원본과 참여 자격을 확인한 뒤 채점하세요.');}
            $payload=$row['teacherGrade'];$old=$payload['confirmed']??null;$now=$this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            if($confirm){
                $draft=$payload['draft']??null;
                if(!$draft||!hash_equals(R::hash($draft),$draftHash)||!hash_equals($draft['sourceHash'],$sourceHash)){throw new DomainException('먼저 현재 제출판의 채점 초안을 저장하고 그 판을 확인하세요.');}
                $grade=R::grade($row['assessmentRubric'],$draft['input'],true);$reason=$draft['reason'];
            }else{
                if($useEngine){$items=[];foreach($row['engineResult']['criteria']??[] as $i=>$criterion){
                    $level=null;
                    // Match the exact solved-count interval, including duplicate score levels.
                    foreach($row['classDefinition']['criteria'][$i]['levels']??[] as $j=>$candidate){if($candidate===$criterion['level']){$level='l'.$j;break;}}
                    if($level===null){throw new DomainException('공식 판정에 대응하는 수행 등급을 확인할 수 없습니다.');}
                    $items['c'.$i]=['level'=>$level,'evidence'=>'공식 해결 '.$criterion['solved'].' / '.$criterion['count'].'개 · 제출 '.json_encode($criterion['evidence'],JSON_UNESCAPED_UNICODE),'source'=>'engine'];}
                    if(!$items){throw new DomainException('항목별 공식 판정이 없습니다. 교사가 직접 등급과 근거를 입력하세요.');}
                }else{foreach($items as &$item){if(is_array($item)){$item['source']='teacher';}}unset($item);}
                $grade=R::grade($row['assessmentRubric'],$items,false);
                $draft=['version'=>$revision+1,'sourceHash'=>$sourceHash,'rubric'=>$row['assessmentRubric'],'input'=>$items,'grade'=>$grade,
                    'reason'=>$reason,'savedBy'=>$actor,'savedAt'=>$now];$payload['draft']=$draft;
            }
            $result=self::result($row,$grade);
            if($old!==null&&R::hash($old['result'])!==R::hash($result)&&$reason===''){throw new DomainException('기존 확정 점수를 바꾸는 정정 사유를 입력하세요.');}
            $data=['teacher_grade'=>null,'revision'=>$revision+1];
            if($confirm){$payload['confirmed']=$draft+['result'=>$result,'confirmedBy'=>$actor,'confirmedAt'=>$now];
                $data['confirmed']=json_encode(['version'=>$version,'result'=>$result],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
            $data['teacher_grade']=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
            if($this->db->update('class_assessment_results',$data,['class_id'=>$classId,'user_id'=>$student,'assessment_revision'=>$version,'revision'=>$revision])!==1){throw new DomainException('다른 교사의 저장과 충돌했습니다.');}
            $response=['classId'=>$classId,'student'=>$student,'revision'=>$revision+1,'draft'=>$payload['draft'],'confirmed'=>$payload['confirmed']??null];
            $event=['requestHash'=>$requestHash,'request'=>$request,'response'=>$response,'previousConfirmed'=>$old];
            if($this->db->insert('class_assessment_history',['class_id'=>$classId,'assessment_revision'=>$version,'user_id'=>$student,'actor_id'=>$actor,
                'event'=>'teacher_grade','reason'=>$command,'payload'=>json_encode($event,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'created_at'=>$now])<1){throw new DomainException('교사 채점 이력을 저장하지 못했습니다.');}
            $this->db->commit();return $response;
        }catch(Throwable $error){$this->db->rollBack();throw $error;}
    }

    private static function result(array $row,array $grade):array
    {
        $criteria=[];
        foreach($grade['items'] as $i=>$item){$official=$row['engineResult']['criteria'][$i]??[];
            $level=$item['level']===null?null:$row['assessmentRubric']['criteria'][$i]['levels'][(int)substr($item['level'],1)];
            $criteria[]=['name'=>$item['title'],'solved'=>$official['solved']??0,'count'=>$official['count']??0,
                'level'=>['score'=>$item['score'],'label'=>$level['label']??'미채점','min'=>$official['level']['min']??0,'max'=>$official['level']['max']??0],
                'maximum'=>$item['maximum'],'evidence'=>$official['evidence']??[],'teacherEvidence'=>$item['evidence'],'source'=>$item['source']];}
        return ['total'=>$grade['total'],'maximum'=>$grade['maximum'],'criteria'=>$criteria,'source'=>'teacher',
            'sourceHash'=>$row['sourceHash'],'officialResult'=>$row['engineResult']];
    }
}
