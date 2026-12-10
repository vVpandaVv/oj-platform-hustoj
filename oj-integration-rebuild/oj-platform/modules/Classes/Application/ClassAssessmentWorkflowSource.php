<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;
use DomainException;

/** Native score authority; shared workflow owns the three independent output approvals/publication. */
final class ClassAssessmentWorkflowSource
{
    public function __construct(private readonly ApplicationDatabase $db,private readonly ClassService $classes,
        private readonly ClassProblemAssessment $assessment,private readonly CurrentAccountProvider $accounts,
        private readonly ?\Closure $submissionSource = null) {}

    public function __invoke(int $actor,array $context,string $operation):array
    {
        $account=$this->accounts->current();
        if($account->identity()?->userId()!==$actor||$account->profile()?->userId()!==$actor||!$account->isActive()||$account->mustChangePassword()){
            throw new DomainException('활성 계정으로 로그인하세요.',403);}
        foreach(['evaluation','assignment'] as $key){if(!preg_match('/^[1-9]\d{0,9}$/D',(string)($context[$key]??''))){throw new DomainException('수업과 배포 판을 확인하세요.');}}
        $id=(int)$context['evaluation'];$version=(int)$context['assignment'];$student=(int)($context['student']??0);
        $class=$this->classes->findById($id);
        if(!$class){throw new DomainException('사용할 수 없는 수업입니다.',403);}
        $teacher=$this->classes->canManage($actor,$class);
        if((!$class->isEnabled()||$class->isDeleted())&&(!$teacher||$operation!=='read')){throw new DomainException('사용할 수 없는 수업입니다.',403);}
        if(!$teacher&&($operation!=='read'||$student!==$actor||!$this->classes->isActiveLearner($id,$actor))){throw new DomainException('이 학생의 평가를 확인할 권한이 없습니다.',403);}
        $event=$this->db->row('SELECT payload FROM class_assessment_history WHERE class_id = %d AND assessment_revision = %d AND event = %s ORDER BY id DESC LIMIT 1',[$id,$version,'version']);
        if($event){$frozen=ClassTeacherAssessment::data($event['payload']);}
        else{$current=$this->db->row('SELECT assessment_revision, assessment_config FROM classes WHERE id = %d',[$id]);
            $frozen=(int)($current['assessment_revision']??0)===$version?ClassTeacherAssessment::data($current['assessment_config']??null):[];}
        if(empty($frozen['active'])||!is_array($frozen['definition']??null)){throw new DomainException('해당 배포 판의 평가 기준을 확인할 수 없습니다.');}
        $rubric=ClassTeacherAssessment::rubric($frozen['definition'],$version);$rubricRevision=R::hash($rubric);
        $groups=array_map(static fn($row)=>(int)$row['group_id'],$this->db->rows('SELECT group_id FROM class_group_links WHERE class_id = %d',[$id]));
        $metadata=['canonicalRef'=>'class-assessment:'.$id,'groupIds'=>$groups,'title'=>$class->name().' 문제 풀이 평가',
            'sourceUrl'=>'/classes/'.$id,'gradingUrl'=>'/oj-console/classes/'.$id.'/progress?assessment=grading&deployment='.$version.'&student='.$student,
            'assessmentVersion'=>(string)$version,'assignmentVersion'=>(string)$version];
        $base=['teacher'=>$teacher,'sourceRevision'=>R::hash([$id,$version,$frozen]),'rubricRevision'=>$rubricRevision,
            'rubric'=>$rubric,'evidence'=>[],'metadata'=>$metadata,'gradingMode'=>'native'];
        if(!$teacher){return $base;}
        $state=$this->assessment->teacher($actor,$id);$rows=array_filter($state['rows'],static fn($row)=>$row['version']===$version);
        $students=[];foreach($rows as $sid=>$row){if($this->classes->isAssignedLearner($id,(int)$sid)){$students[]=['id'=>(int)$sid,'name'=>$row['name']];}}
        usort($students,static fn($a,$b)=>$a['id']<=>$b['id']);$rosterRevision=R::hash($students);
        if(isset($context['rosterRevision'])&&$context['rosterRevision']!==null&&!hash_equals($rosterRevision,$context['rosterRevision'])){throw new DomainException('배포 학생 명단이 바뀌었습니다. 다시 조회하세요.',409);}
        $cursor=$context['rosterCursor']??'';
        if($cursor!==''&&(!is_string($cursor)||!preg_match('/^\d{1,12}$/D',$cursor))){throw new DomainException('명단 커서를 확인하세요.');}
        $after=$cursor===''?0:(int)$cursor;$page=array_slice(array_values(array_filter($students,static fn($s)=>$s['id']>$after)),0,101);
        $hasMore=count($page)>100;$page=array_slice($page,0,100);
        $base['metadata']+=['students'=>$page,'nextRosterCursor'=>$hasMore?(string)$page[array_key_last($page)]['id']:'','rosterRevision'=>$rosterRevision];
        if($student===0){$base['evidence']=['definition'=>$frozen['definition'],'start'=>$frozen['start'],'end'=>$frozen['end']];$base['aiEvidence']=$base['evidence'];return $base;}
        $row=$rows[$student]??null;
        if(!$row||!$this->classes->isAssignedLearner($id,$student)){
            if($operation==='read'){return $base;}
            throw new DomainException('이 학생에게 현재 배정된 평가 판을 선택하세요.');}
        $confirmed=ClassProblemAssessment::scoreApproved($row);
        $native=$row['teacherGrade']['confirmed']??null;
        $gradeRevision=$native!==null?R::hash($native):R::hash(['version'=>$version,'confirmed'=>$row['confirmed']]);
        $base['sourceRevision']=R::hash(['source'=>$row['sourceHash'],'confirmed'=>$confirmed?$gradeRevision:null]);
        $base['metadata']+=['studentName'=>$row['name'],'submissionVersion'=>$row['submissionVersion']];
        $base['evidence']=['officialResult'=>$row['engineResult'],'status'=>$row['status'],'submissionVersion'=>$row['submissionVersion'],
            'confirmedGrade'=>$confirmed?$row['result']:null,'definition'=>$frozen['definition']];
        $base['aiEvidence']=['officialResult'=>$row['engineResult'],'status'=>$row['status'],'definition'=>$frozen['definition']];
        $base['submissionAvailable']=$this->submissionSource!==null&&$row['status']==='채점 가능';
        if(($context['includeSubmission']??false)===true&&$base['submissionAvailable']){
            $snapshots=[$student=>$row['workSnapshot']];
            $work=$this->assessment->reportStudentWork($actor,$id,[$student],fn(int $sid,array $receipt):?string=>($this->submissionSource)($actor,$account->identity()->userLogin(),$id,$sid,$receipt),$snapshots)[$student]??null;
            if(!$work||!$work['sections']){throw new DomainException('보고서에 포함할 제출 원문을 확인할 수 없습니다.');}
            $base['submission']=['activity'=>$work['activity'],'sections'=>$work['sections']];
        }
        if($confirmed){$items=[];foreach($row['result']['criteria']??[] as $i=>$criterion){$items[]=['id'=>'c'.$i,'title'=>$criterion['name'],
                'score'=>$criterion['level']['score'],'maximum'=>$criterion['maximum'],'evidence'=>$criterion['teacherEvidence']??json_encode($criterion['evidence'],JSON_UNESCAPED_UNICODE),
                'source'=>$criterion['source']??'engine'];}
            $base['confirmedGrade']=['grade'=>['total'=>$row['result']['total'],'maximum'=>$row['result']['maximum'],'items'=>$items],'revision'=>$gradeRevision];
            if(method_exists(ClassProblemAssessment::class,'feedbackApproved')&&ClassProblemAssessment::feedbackApproved($row)){
                $body=[];foreach(ClassProblemAssessment::FEEDBACK_FIELDS as $key=>$label){if(trim($row['feedback'][$key]??'')!==''){$body[]=$label.': '.$row['feedback'][$key];}}
                $base['approvedOutputs']['feedback']=['body'=>implode("\n",$body),'revision'=>R::hash($row['feedback'])];}
            if(method_exists(ClassProblemAssessment::class,'noteApproved')&&ClassProblemAssessment::noteApproved($row)){
                $base['approvedOutputs']['note']=['body'=>$row['note']['text'],'revision'=>R::hash($row['note'])];}
        }
        return $base;
    }
}
