<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use OjPhysicalComputing\Addon\RestController;
use WP_REST_Request;

final class Rest
{
    public static function register(): void
    {
        $routes=[
            ['lab/compile','POST',function($r){$input=RestController::input($r);$project=\OjPhysicalComputing\Domain\ProjectSchema::normalize($input['project']??[]);return \OjPhysicalComputing\Core\Plugin::repository()->withRunLease((new \OjPhysicalComputing\Support\PlatformAccess())->actorId(),fn()=>(new \OjPhysicalComputing\Support\HttpRunner())->compile($project));},false],
            ['teacher/assessments','GET',fn($r)=>Module::service()->sheets(...[...RestController::page($r),($r['view']??'')==='archive']),true],
            ['teacher/assessments/(?P<id>\d+)/archive','POST',fn($r)=>Module::service()->archive((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments','POST',fn($r)=>Module::service()->save(RestController::input($r)),true],
            ['teacher/assessments/(?P<id>\d+)','GET',fn($r)=>Module::service()->owned((int)$r['id'],'sheet'),true],
            ['teacher/assessments/(?P<id>\d+)/validate','POST',fn($r)=>Module::service()->validate((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/(?P<id>\d+)/design-review','POST',fn($r)=>Module::designReview((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/(?P<id>\d+)/distribution-preview','POST',fn($r)=>Module::distributionPreview((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/(?P<id>\d+)/distribute','POST',fn($r)=>Module::confirmDistribution((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/deployments','GET',static function($r){
                [$before,$limit]=RestController::page($r);$sheet=$r['sheet_id']??null;
                if ($sheet!==null && ($sheet=filter_var($sheet,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))===false)
                    throw new \InvalidArgumentException('평가지 번호를 확인하세요.');
                return Module::service()->deployments(true,$before,$limit,$sheet);
            },true],
            ['assessments/deployments','GET',fn($r)=>Module::service()->deployments(false,...RestController::page($r)),false],
            ['teacher/assessments/deployments/(?P<id>\d+)','GET',fn($r)=>Module::service()->deployment((int)$r['id'],true),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/roster','GET',fn($r)=>Module::roster((int)$r['id'],$r),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/students/(?P<student>\d+)/workflow','GET',fn($r)=>self::workflow($r),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/students/(?P<student>\d+)/workflow','POST',fn($r)=>self::workflow($r),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/receipts/roster','GET',fn($r)=>Module::roster((int)$r['id'],$r,true),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/receipts/context','GET',fn($r)=>Module::service()->receiptContext((int)$r['id']),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/receipts','GET',fn($r)=>Module::store()->receipts(Module::service()->owned((int)$r['id'],'deployment',false),...RestController::page($r)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/receipts/(?P<submission>\d+)','GET',fn($r)=>Module::store()->receipt(Module::service()->owned((int)$r['id'],'deployment',false),(int)$r['submission']),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/report','GET',fn($r)=>Module::reports()->read((int)$r['id']),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/report','POST',fn($r)=>Module::reports()->save((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/report/evidence','GET',fn($r)=>Module::reports()->evidence((int)$r['id'],fn($row,$limit)=>Module::rosterPage($row,$limit,$r)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/records/included','GET',fn($r)=>Module::records()->included((int)$r['id'],fn($row,$limit)=>Module::rosterPage($row,$limit,$r)),true],
            ['assessments/deployments/(?P<id>\d+)','GET',fn($r)=>Module::service()->deployment((int)$r['id']),false],
            ['assessments/deployments/(?P<id>\d+)/workflow','GET',fn($r)=>self::publicWorkflow($r),false],
            ['assessments/deployments/(?P<id>\d+)/workflow','POST',fn($r)=>self::publicWorkflow($r),false],
            ['teacher/assessments/deployments/(?P<id>\d+)/close','POST',fn($r)=>Module::service()->close((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/archive','POST',fn($r)=>Module::service()->archiveDeployment((int)$r['id'],RestController::input($r)),true],
            ['assessments/deployments/(?P<id>\d+)/start','POST',fn($r)=>Module::service()->startParticipation((int)$r['id'],is_array($r->get_param('participation'))?$r->get_param('participation'):[]),false],
            ['assessments/deployments/(?P<id>\d+)/compile','POST',fn($r)=>Module::service()->compile((int)$r['id'],RestController::input($r)),false],
            ['assessments/deployments/(?P<id>\d+)/submit','POST',fn($r)=>Module::service()->submit((int)$r['id'],RestController::input($r)),false],
            ['teacher/assessments/submissions/(?P<id>\d+)','GET',fn($r)=>Module::service()->submission((int)$r['id'],true),true],
            ['assessments/submissions/(?P<id>\d+)','GET',fn($r)=>Module::service()->submission((int)$r['id'],false),false],
            ['teacher/assessments/submissions/(?P<id>\d+)/review','POST',fn($r)=>Module::service()->review((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/submissions/(?P<id>\d+)/release','POST',fn($r)=>Module::service()->release((int)$r['id'],RestController::input($r),fn($sub)=>Module::records()->publishable($sub)),true],
            ['teacher/assessments/submissions/(?P<id>\d+)/feedback','POST',fn($r)=>Module::service()->feedback((int)$r['id'],RestController::input($r)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/results','GET',fn($r)=>Module::service()->results((int)$r['id'],fn($row,$limit)=>Module::rosterPage($row,$limit,$r),fn($dep,$latest)=>Module::records()->rosterNotes($dep,$latest)),true],
            ['teacher/assessments/deployments/(?P<id>\d+)/summary','GET',fn($r)=>Module::service()->summary((int)$r['id'],fn($row,$cursor,$context,$roster)=>Module::rosterCursor($row,$cursor,$context,$roster)),true],
        ];
        foreach(['GET','POST'] as $method){
            $routes[]=['teacher/assessments/deployments/(?P<id>\d+)/records/settings',$method,fn($r)=>Module::records()->settings((int)$r['id'],$method==='POST'?RestController::input($r):null),true];
            $routes[]=['teacher/assessments/deployments/(?P<id>\d+)/records/(?P<submission>\d+)',$method,fn($r)=>Module::records()->pupil((int)$r['id'],(int)$r['submission'],$method==='POST'?RestController::input($r):null),true];
        }
        foreach([true,false] as $teacher)$routes[]=[($teacher?'teacher/':'').'assessments/deployments/(?P<id>\d+)/submissions','GET',fn($r)=>Module::service()->submissions((int)$r['id'],$teacher,...RestController::page($r)),$teacher];
        foreach(['sheet'=>'assessments','submission'=>'assessments/submissions'] as $kind=>$path)foreach(['GET','POST'] as $method)$routes[]=['teacher/'.$path.'/(?P<id>\d+)/ai',$method,fn($r)=>Module::ai($kind,(int)$r['id'],$method==='POST'?RestController::input($r):[],$method==='POST'),true];
        foreach($routes as [$path,$method,$callback,$teacher])register_rest_route('oj-physical-computing/v1','/'.$path,['methods'=>$method,'permission_callback'=>fn(WP_REST_Request $r)=>RestController::authorize($r,$teacher),'callback'=>fn(WP_REST_Request $r)=>RestController::call(fn()=>$callback($r))]);
    }

    /** Student routes expose only the current actor's published snapshot and reauthorized PDF. */
    public static function publicWorkflow(WP_REST_Request $request): array
    {
        $actor=(new \OjPhysicalComputing\Support\PlatformAccess())->actorId();$deployment=Module::service()->deployment((int)$request['id'],false);
        $runtime=\OjPhysicalComputing\Core\Plugin::runtime();$gateway=$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1?$runtime->assessmentWorkflow():null;
        if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1)throw new \OjPhysicalComputing\Support\OperationError('workflow_unavailable',503,'공개 보고서 연결을 확인하세요.');
        $context=['source'=>'oj-physical-computing','evaluation'=>(string)$deployment['id'],'assignment'=>(string)$deployment['id'],'student'=>$actor];
        try{
            $input=$request->get_method()==='GET'?[]:RestController::input($request);$command=$input['command']??null;
            if($command===null)return $gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()];
            if(!is_array($command)||!in_array($command['action']??null,['read','report.read'],true))throw new \DomainException('학생은 본인 공개 결과만 읽을 수 있습니다.',403);
            foreach($context as $key=>$value)if(($command['context'][$key]??null)!==$value)throw new \DomainException('본인 공개 결과의 문맥을 확인하세요.',403);
            if($command['action']==='read')return $gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()];
            if(($command['version']??null)!=='published')throw new \DomainException('공개된 본인 보고서만 내려받을 수 있습니다.',403);
            return $gateway->reportSnapshot($actor,$context+array_intersect_key($command['context'],['reportRevision'=>true]),'published');
        }catch(\DomainException $error){throw new \OjPhysicalComputing\Support\OperationError('publication_rejected',in_array($error->getCode(),[403,404,409],true)?$error->getCode():400,$error->getMessage());}
    }

    /** A narrow public-gateway adapter; native official grading stays in Service::review. */
    public static function workflow(WP_REST_Request $request): array
    {
        $deployment=Module::service()->owned((int)$request['id'],'deployment',false);
        $actor=(new \OjPhysicalComputing\Support\PlatformAccess())->actorId();$student=(int)$request['student'];
        $runtime=\OjPhysicalComputing\Core\Plugin::runtime();
        $gateway=$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1?$runtime->assessmentWorkflow():null;
        if (!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1) {
            throw new \OjPhysicalComputing\Support\OperationError('workflow_unavailable',503,'공통 평가 연결을 지원하는 플랫폼으로 업데이트하세요. 원본 확정 점수는 유지됩니다.');
        }
        $context=['source'=>'oj-physical-computing','evaluation'=>(string)$deployment['id'],'assignment'=>(string)$deployment['id'],'student'=>$student];
        try {
            $input=$request->get_method()==='GET'?[]:RestController::input($request);$command=$input['command']??null;
            if ($command===null) { return $gateway->read($actor,$context)+['clientAssets'=>$gateway->assets(),'actor'=>$actor]; }
            if (!is_array($command) || array_is_list($command) || !is_string($command['action']??null)) { throw new \DomainException('평가 요청 형식을 확인하세요.'); }
            $action=$command['action'];
            foreach ($action==='bulk'?($command['payload']['items']??[]):[$command] as $item) {
                $scope=$item['context']??[];
                foreach (['source','evaluation','assignment'] as $key) if (($scope[$key]??null)!==$context[$key]) { throw new \DomainException('현재 배포본의 평가 문맥을 확인하세요.',403); }
                if ($action!=='bulk' && ($scope['student']??null)!==$student) { throw new \DomainException('선택한 학생의 평가 문맥을 확인하세요.',403); }
            }
            if ($action==='read') { return $gateway->read($actor,$context+array_intersect_key($command,array_flip(['rosterCursor','rosterRevision'])))+['clientAssets'=>$gateway->assets(),'actor'=>$actor]; }
            if($action==='ai.routing')return $gateway->aiRouting($actor,$context,(string)($command['task']??''));
            return in_array($action,['report.read','report.snapshot'],true)?$gateway->reportSnapshot($actor,$context+array_intersect_key($command['context']??[],['reportRevision'=>true]),(string)($command['version']??'approved')):$gateway->execute($actor,$command);
        } catch (\DomainException $error) {
            throw new \OjPhysicalComputing\Support\OperationError('workflow_rejected',in_array($error->getCode(),[403,409],true)?$error->getCode():400,$error->getMessage());
        }
    }
}
