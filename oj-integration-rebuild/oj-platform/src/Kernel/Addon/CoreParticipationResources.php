<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;
use CodingPanda\OjPlatform\Modules\Problems\Contract\{LearningProblemProvider,ContextLearningProblemProvider,ProblemAccessContext};
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionQueryService;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionId;
use DomainException;

final class CoreParticipationResources
{
    public function __construct(private readonly LearningProblemProvider $problems,private readonly SubmissionQueryService $submissions,private readonly WordPressUserGateway $users,private readonly ?\CodingPanda\OjPlatform\Modules\Problems\Application\QuizService $quizzes=null){}
    private static function id(mixed $value):int
    {if(is_int($value)&&$value>0){return $value;}if(is_string($value)&&preg_match('/^[1-9][0-9]{0,17}$/D',$value)&&filter_var($value,FILTER_VALIDATE_INT)!==false){return (int)$value;}throw new DomainException('문제 번호를 확인하세요.',400);}
    private function problem(int $actor,int $id,array $payload):?\CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblem
    {
        $parent=$payload['parent']['context']??[];$context=null;
        if(($parent['source']??null)==='core-classes'){$context=ProblemAccessContext::class(self::id($parent['assignment']??null));}
        elseif(($parent['source']??null)==='core-contests'){$context=ProblemAccessContext::contest(self::id($parent['assignment']??null));}
        elseif(($payload['authorizedSubmissionContext']['classId']??0)>0){$context=ProblemAccessContext::class($payload['authorizedSubmissionContext']['classId']);}
        elseif(($payload['authorizedSubmissionContext']['contestId']??0)>0){$context=ProblemAccessContext::contest($payload['authorizedSubmissionContext']['contestId']);}
        return $this->problems instanceof ContextLearningProblemProvider?$this->problems->findForUserInContext($actor,$id,$context):$this->problems->findForUser($actor,$id);
    }
    private static function ref(\CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblem $p):array
    {return ['source'=>'oj-platform','kind'=>'problem','id'=>$p->problemId(),'revision'=>$p->contentHash(),'operations'=>['view','submit','result']];}
    public function __invoke(int $actor,array $resource,string $operation,array $payload=[]):array
    {
        if($operation==='choices'){
            $query=$payload['query']??[];$items=[];
            if(isset($query['id'])){$p=$this->problem($actor,self::id($query['id']),$payload);if($p!==null){$items[]=self::ref($p)+['title'=>$p->title(),'url'=>'/problems/'.$p->problemId()];}}
            else{foreach($this->problems->catalogForUser($actor,100)as$p){$items[]=self::ref($p)+['title'=>$p->title(),'url'=>'/problems/'.$p->problemId()];}}
            return ['authorized'=>true,'items'=>$items,'nextCursor'=>''];
        }
        if(($resource['source']??null)!=='oj-platform'||($resource['kind']??null)!=='problem'){throw new DomainException('등록된 문제 자료가 아닙니다.',403);}
        $id=self::id($resource['id']??null);$problem=$this->problem($actor,$id,$payload);if($problem===null||$problem->contentHash()!==($resource['revision']??null)||array_diff($resource['operations']??[],['view','submit','result'])){throw new DomainException('문제의 원래 권한이나 고정 판이 변경되었습니다.',403);}
        $parent=$payload['parent']['context']??[];$binding=$payload['authorizedSubmissionContext']??[];
        $class=($parent['source']??null)==='core-classes'?self::id($parent['assignment']):($binding['classId']??0);$contest=($parent['source']??null)==='core-contests'?self::id($parent['assignment']):($binding['contestId']??0);$group=$binding['groupId']??0;
        $url='/problems/'.$id;$contextQuery=array_filter(['class_id'=>$class,'contest_id'=>$contest,'group_id'=>$group],static fn($v)=>$v>0);if($contextQuery){$url.='?'.http_build_query($contextQuery);}
        $result=['authorized'=>true,'resource'=>$resource,'title'=>$problem->title(),'url'=>$url];if($operation!=='request'){return $result;}
        $r=$payload['request']??[];$key=$r['key']??'';$kind=$r['kind']??'';$method=$r['method']??'GET';$params=$r['parameters']??[];$query=$r['query']??[];$body=$r['body']??[];$op=null;
        foreach([$query,$body]as$input){foreach(['class_id'=>$class,'contest_id'=>$contest,'group_id'=>$group]as$field=>$expected){if(isset($input[$field])&&(string)$input[$field]!==''&&(string)$input[$field]!== (string)$expected){return $result+['requestAllowed'=>false];}}}
        $problemId=$params['problem_id']??$query['problem_id']??$body['problem_id']??null;
        if($kind==='route'&&in_array($method,['GET','HEAD'],true)&&$key==='problems.show'&&(string)$problemId===(string)$id){$op='view';}
        elseif($kind==='route'&&in_array($method,['GET','HEAD'],true)&&in_array($key,['submissions.form','submissions.form.problem'],true)&&(string)$problemId===(string)$id){$op='submit';}
        elseif($kind==='action'&&$method==='POST'&&$key==='oj_submit_submission'&&(string)$problemId===(string)$id){$op='submit';}
        elseif(($kind==='route'&&$key==='submissions.detail'&&in_array($method,['GET','HEAD'],true))||($kind==='action'&&$method==='POST'&&$key==='oj_submission_poll')){
            $sid=self::id($params['submission_id']??$body['submission_id']??null);$login=$this->users->findById($actor)?->userLogin();$view=$login===null?null:$this->submissions->view($actor,$login,new SubmissionId($sid));$s=$view?->summary();
            if($s!==null&&$s->userLogin()===$login&&$s->problemId()===$id&&($s->classId()??0)===$class&&$s->contestId()===$contest&&($s->groupId()??0)===$group){$op='result';}
        }
        if($op===null&&$this->quizzes!==null&&$group===0&&(string)$problemId===(string)$id){
            $context=$class>0?ProblemAccessContext::class($class):($contest>0?ProblemAccessContext::contest($contest):ProblemAccessContext::general());
            try{
                $pid=new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId($id);
                if($kind==='route'&&in_array($method,['GET','HEAD'],true)&&$key==='quizzes.show'){$this->quizzes->visible($actor,$pid,$context);$op='view';}
                elseif($kind==='route'&&in_array($method,['GET','HEAD'],true)&&in_array($key,['quizzes.attempt','quizzes.result'],true)){$quiz=$this->quizzes->attempt($actor,$pid,$key==='quizzes.result'?self::id($params['attempt_id']??null):null,$context);if($quiz['attempt']->userId()===$actor){$op=$key==='quizzes.result'?'result':'submit';}}
                elseif($kind==='action'&&$method==='POST'&&$key==='oj_quiz_start_attempt'){$this->quizzes->visible($actor,$pid,$context);$op='submit';}
                elseif($kind==='action'&&$method==='POST'&&$key==='oj_quiz_submit_attempt'){$quiz=$this->quizzes->attempt($actor,$pid,self::id($body['attempt_id']??null),$context);if($quiz['attempt']->userId()===$actor){$op='submit';}}
            }catch(DomainException){$op=null;}
        }
        if($op==='submit'){foreach(['class_id'=>$class,'contest_id'=>$contest,'group_id'=>$group]as$field=>$expected){if($expected>0&&(string)($body[$field]??$query[$field]??0)!==(string)$expected){$op=null;break;}}}
        return $result+['requestAllowed'=>$op!==null&&in_array($op,$resource['operations'],true),'operation'=>$op??''];
    }
}
