<?php
declare(strict_types=1);
namespace OJ\EssayInterview;

use OJ\EssayInterview\Core\Plugin;

/** Read the explicit central publication, never a teacher draft or an AI proposal. */
final class WorkflowPublication {
    public static function context(int $assignment,int $target,int $student): array {
        return ['source'=>'oj-essay-interview','evaluation'=>'essay.target:'.$target,'assignment'=>'essay.design:'.$assignment,'student'=>$student];
    }
    public static function one(array $row,int $actor): ?array {
        if(!class_exists(Plugin::class))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=Plugin::runtime();
        if(!$gateway || !method_exists($gateway,'assessmentWorkflow'))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=$gateway->assessmentWorkflow();if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1)throw new \DomainException('공개 결과 API 연결을 확인하세요.',503);
        $context=self::context((int)$row['assignment_id'],(int)$row['target_id'],$actor);$result=$gateway->publishedResult($actor,$context);if(!is_bool($result['publicationManaged']??null))throw new \DomainException('공개 관리 상태를 확인하세요.',503);return $result+['context'=>$context];
    }
    public static function many(int $actor,array $contexts): array {
        if(!$contexts)return [];
        if(!class_exists(Plugin::class))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $runtime=Plugin::runtime();if(!$runtime || !method_exists($runtime,'assessmentWorkflow'))throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503);
        $gateway=$runtime->assessmentWorkflow();
        if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1)throw new \DomainException('공개 결과 일괄 조회 API 연결을 확인하세요.',503);
        $rows=$gateway->publishedResults($actor,$contexts);if(count($rows)!==count($contexts))throw new \RuntimeException('공개 결과 범위가 다릅니다.');
        $out=[];foreach($rows as $i=>$row){if(($row['context']??null)!==$contexts[$i]||!is_bool($row['publicationManaged']??null))throw new \RuntimeException('공개 결과 학생·배포가 다릅니다.');$out[$contexts[$i]['evaluation']]=$row;}return $out;
    }
    public static function unavailable(array $context): array {
        return ['context'=>$context,'publicationStatus'=>'unavailable','publicationManaged'=>true,'publication'=>null,'published'=>false];
    }
    public static function policyDenied(\Throwable $error): bool {
        return $error instanceof \DomainException&&(isset(self::accessFailures()[$error->getMessage()])||$error->getMessage()==='평가 자료에 접근할 수 없습니다.');
    }
    /** Keep old cores compatible and expose only fixed, actionable policy labels. */
    private static function accessFailures(): array {
        return [
            '로그인한 뒤 평가를 이용해 주세요.'=>['account_login_required','로그인','/login'],
            '본인 계정으로 다시 로그인해 주세요.'=>['account_identity_mismatch','로그인','/login'],
            '계정 기본 정보를 완료한 뒤 평가를 이용해 주세요.'=>['account_profile_required','계정 정보 완성','/user-settings?mode=profile-completion'],
            '계정 이용 상태를 확인해 주세요. 담당 교사나 관리자에게 문의해 주세요.'=>['account_inactive',null,null],
            '비밀번호를 변경한 뒤 평가를 이용해 주세요.'=>['account_password_change_required','비밀번호 변경','/user-settings#account-password'],
            '평가 기능 연결을 준비 중입니다. 잠시 후 다시 시도해 주세요.'=>['catalog_not_ready',null,null],
            '공통 평가 결과 기능이 비활성화되어 있습니다. 관리자에게 문의해 주세요.'=>['workflow_disabled',null,null],
            '추가 기능 연결이 비활성화되어 있습니다. 관리자에게 문의해 주세요.'=>['addon_bridge_disabled',null,null],
            '사용할 수 없는 평가 자료입니다.'=>['source_unavailable',null,null],
            '평가 작업 권한이 없습니다.'=>['permission_denied','내 계정 확인','/user-settings'],
        ];
    }
    public static function accessError(\Throwable $error,string $fallback='essay_scope_denied'): \WP_Error {
        $failure=self::accessFailures()[$error->getMessage()]??null;
        if($failure===null)return new \WP_Error($fallback,'현재 평가에 접근할 수 없습니다. 계정과 참여 권한을 확인해 주세요.',['status'=>403]);
        [$reason,$label,$path]=$failure;$data=['status'=>$reason==='catalog_not_ready'?503:403,'reason'=>$reason];
        if($path!==null)$data['action']=['label'=>$label,'href'=>function_exists('home_url')?home_url($path):$path];
        return new \WP_Error('essay_'.$reason,$error->getMessage(),$data);
    }
    public static function accessDenied(\Throwable $error): bool {
        return self::policyDenied($error)||($error instanceof \DomainException&&$error->getCode()===403&&$error->getMessage()!=='공개 결과 저장 범위를 확인하세요.');
    }
    /** Isolate result failures without reviving a legacy publication or unbounded retries. */
    public static function listing(int $actor,array $contexts): array {
        $out=[];
        foreach(array_chunk($contexts,100) as $page){
            foreach($page as $context)$out[$context['evaluation']]=self::unavailable($context);
            $remaining=15;
            $read=function(array $batch)use(&$read,&$remaining,&$out,$actor):void{
                if($remaining<1)return;
                --$remaining;
                try{foreach(self::many($actor,$batch) as $key=>$row)$out[$key]=$row+['publicationStatus'=>'available'];}
                catch(\Throwable $error){
                    self::diagnose($error,'listing',$batch);
                    if(self::policyDenied($error))throw $error;
                    // A denied context never becomes a readable degraded item, even at the retry limit.
                    if(self::accessDenied($error))foreach($batch as $context)$out[$context['evaluation']]=self::unavailable($context)+['accessDenied'=>true];
                    // A missing/incompatible gateway affects every context, so do not retry it.
                    if(count($batch)<2||in_array($error->getMessage(),['공개 결과 연결을 지원하는 플랫폼이 필요합니다.','공개 결과 일괄 조회 API 연결을 확인하세요.','평가 공개 결과 저장소를 확인하세요.'],true))return;
                    $middle=(int)ceil(count($batch)/2);
                    $read(array_slice($batch,0,$middle));$read(array_slice($batch,$middle));
                }
            };
            $read($page);
        }
        return $out;
    }
    /** Server-side diagnostics contain scope and fixed failure labels, never student content. */
    public static function diagnose(\Throwable $error,string $operation,array $contexts): void {
        static $seen=[];
        $known=[
            '공개 결과 연결을 지원하는 플랫폼이 필요합니다.'=>'gateway_missing',
            '공개 결과 API 연결을 확인하세요.'=>'gateway_contract',
            '공개 결과 일괄 조회 API 연결을 확인하세요.'=>'gateway_contract',
            '평가 공개 결과 저장소를 확인하세요.'=>'service_missing',
            '공개 결과 일괄 저장소를 연결해야 합니다.'=>'batch_repository_missing',
            '공개 결과 범위가 다릅니다.'=>'response_count',
            '공개 결과 학생·배포가 다릅니다.'=>'response_context',
            '공개 관리 상태를 확인하세요.'=>'response_management',
            '현재 그룹·응시 대상이 아닌 결과가 포함되어 있습니다.'=>'source_scope',
            '현재 그룹 참여 권한 연결을 확인하세요.'=>'context_gateway',
            '공개 결과 원본을 확인하지 못했습니다.'=>'source_storage',
            '공개 결과 저장 범위를 확인하세요.'=>'stored_context',
            '평가 자료에 접근할 수 없습니다.'=>'platform_account_or_feature',
            '사용할 수 없는 평가 자료입니다.'=>'source_unavailable',
            '평가 작업 권한이 없습니다.'=>'platform_permission',
            '평가 자료 제공자가 유효한 권한 정보를 반환하지 않았습니다.'=>'source_contract',
        ];
        $entry=['operation'=>$operation,'reason'=>self::accessFailures()[$error->getMessage()][0]??$known[$error->getMessage()]??($error instanceof \JsonException?'stored_json':'lookup_failed'),'exception'=>get_class($error),'code'=>$error->getCode(),'count'=>count($contexts),'firstContext'=>$contexts[0]??null];
        $encoded=json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($encoded===false||isset($seen[$encoded]))return;
        $seen[$encoded]=true;error_log('[oj-essay-interview publication] '.$encoded);
    }
    public static function grade(?array $snapshot): ?array {
        if(!$snapshot)return null;
        $fields=$snapshot['fields']??[];$grade=['items'=>[],'feedbackShared'=>in_array('feedback',$fields,true),'feedbackApproved'=>in_array('feedback',$fields,true),'summary'=>null];
        if(in_array('score',$fields,true)&&isset($snapshot['score'])){$grade['total']=$snapshot['score']['total'];$grade['max']=$snapshot['score']['maximum'];}
        if(in_array('rubric',$fields,true)){foreach($snapshot['rubric']??[] as $i){$grade['items'][]=['label'=>$i['title']??$i['label']??$i['id']??'평가 항목','score'=>$i['score']??null,'max'=>$i['maximum']??$i['max']??null,'evidence'=>$i['evidence']??'','reason'=>$i['reason']??'']+array_intersect_key($i,array_flip(['assessmentState','evidenceStatus','baseScoreApplied','baseScoreReason']));}}
        if(in_array('feedback',$fields,true)&&isset($snapshot['feedback'])){$f=$snapshot['feedback'];$data=$f['data']??[];$grade['summary']=['feedback'=>$data['feedback']??$f['body']??'','strengths'=>$data['strengths']??'','nextSteps'=>$data['nextSteps']??$data['next']??'','overall'=>$data['overall']??''];}
        if(in_array('note',$fields,true)&&isset($snapshot['note']))$grade['note']=$snapshot['note']['body'];
        if(in_array('report',$fields,true)&&isset($snapshot['report']))$grade['report']=$snapshot['report']['body'];
        return $grade;
    }
}
