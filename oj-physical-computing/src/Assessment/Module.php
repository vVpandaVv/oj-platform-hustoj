<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Support\{PlatformAccess,HttpRunner,OperationError};

final class Module
{
    public static function store(): Store { global $wpdb;return new Store($wpdb); }
    public static function service(): Service {return new Service(self::store(),new PlatformAccess(),Plugin::repository(),new HttpRunner());}
    public static function reports(): DeploymentReport {return new DeploymentReport(self::service(), self::store());}
    public static function records(): PupilRecords {return new PupilRecords(self::service(),self::store());}
    public static function register(): void
    {
        add_action('rest_api_init',[Rest::class,'register']);
        add_filter('oj_ai_external_assessment_sources_v1',static function(array $sources):array{$sources[AiSource::KEY]=new AiSource(self::store());return $sources;});
        Privacy::register();
    }
    public static function ai(string $kind,int $id,array $input,bool $enqueue): array
    {
        if ($kind==='sheet') throw new OperationError('design_review_moved',409,'화면을 새로고침한 뒤 활동 설계 AI 검토를 사용하세요.');
        $service=self::service();$row=$service->owned($id,$kind);
        $sourceId=$kind.':'.$id.':'.($kind==='sheet'?$row['revision']:1);
        $gateway=apply_filters('oj_ai_external_assessment_gateway_v1',null);
        if(!is_object($gateway)||!method_exists($gateway,'version')||$gateway->version()!=='1.0')return ['available'=>false,'code'=>'ai_not_connected','result'=>null];
        if($enqueue&&($input['revision']??null)!==$row['revision'])throw new OperationError('conflict',409,'평가 자료가 변경되었습니다. 다시 불러오세요.');
        $actor=(new PlatformAccess())->actorId();
        return $enqueue?$gateway->enqueue(AiSource::KEY,$sourceId,$actor,['approved'=>($input['approved']??null)===true,'routingFingerprint'=>$input['routingFingerprint']??'','outputMode'=>'structured']):$gateway->status(AiSource::KEY,$sourceId,$actor);
    }
    public static function designReview(int $id,array $input): array
    {
        $load=static function() use($id): array {
            $row=self::service()->owned($id,'sheet');$sheet=$row['data'];$ex=$sheet['exercise'];
            if ($row['state']==='archived')throw new OperationError('archived',409,'보관한 작업본을 먼저 복원하세요.');
            $criteria=array_map(static fn($r)=>['id'=>$r['id'],'title'=>$r['label'],'description'=>$r['description'],'maxScore'=>$r['maxScore']],$sheet['rubric']);
            $examples=[];
            foreach ($ex['scenarios']??[] as $s) if (($s['visible']??false)===true) $examples[]=array_intersect_key($s,array_flip(['name','durationMs','inputs']));
            return ['revision'=>(int)$row['revision'],'title'=>$row['title'],'criteria'=>$criteria,
                'activity'=>['instructions'=>$ex['description'],'explanationPrompt'=>$sheet['explanationPrompt']??'','publicExamples'=>$examples]];
        };
        try {return DesignReview::run(Plugin::runtime()?->aiTasks(),get_current_user_id(),(string)$id,$input,$load);}
        catch (OperationError $e) {throw $e;}
        catch (\DomainException $e) {throw new OperationError('design_review_failed',409,$e->getMessage());}
    }
    public static function roster(int $id,\WP_REST_Request $request,bool $receiptsOnly=false): array
    {
        $row=self::service()->owned($id,'deployment',false);
        $page=self::rosterPage($row,40,$request);
        $latest=self::store()->latestForRoster($id,array_column($page['items'],'userId'),$receiptsOnly?$row:null);
        $page['items']=array_map(static function ($r) use ($latest,$receiptsOnly) {
            $item=$latest[$r['userId']]??null;
            return ['displayName'=>$r['displayName'],'latest'=>$receiptsOnly && $item ? ['id'=>(int)$item['id'],'created_at'=>$item['created_at']] : $item];
        },$page['items']);
        return $page;
    }
    public static function rosterPage(array $row,int $limit,\WP_REST_Request $request): array
    {
        $access=\OjPhysicalComputing\Support\ClassLessonAccess::current();$actor=get_current_user_id();
        $args=[(string)($request['cursor']??''),$limit,$request['contextRevision']??null,$request['rosterRevision']??null];
        return $row['group_id']>0 ? $access->groupRoster($actor,$row['group_id'],...$args) : $access->roster($actor,$row['class_id'],...$args);
    }
    /** One roster page at an explicit cursor (50 learners), for the deployment summary. */
    public static function rosterCursor(array $row,string $cursor,?string $context,?string $roster): array
    {
        $access=\OjPhysicalComputing\Support\ClassLessonAccess::current();$actor=get_current_user_id();
        return $row['group_id']>0 ? $access->groupRoster($actor,$row['group_id'],$cursor,50,$context,$roster) : $access->roster($actor,$row['class_id'],$cursor,50,$context,$roster);
    }
    public static function distributionPreview(int $id, array $input): array
    {
        $sheet=self::service()->owned($id,'sheet',false);
        if ($sheet['state']!=='validated' || $sheet['revision']!==($input['revision']??null)) {
            throw new OperationError('conflict',409,'검토한 평가 버전을 다시 확인하세요.');
        }
        $group=\OjPhysicalComputing\Domain\SchemaValue::integer($input['groupId']??null,1,PHP_INT_MAX,'groupId');
        $access=new PlatformAccess();
        $access->requireGroupManagement([$group]);
        $cursor=''; $context=$roster=null; $seen=[]; $count=0;
        do {
            $page=$access->groupRoster($group,$cursor,50,$context,$roster);
            $context=$page['contextRevision']; $roster=$page['rosterRevision'];
            $count+=count($page['items']); $cursor=$page['nextCursor'];
            if ($cursor!==null && isset($seen[$cursor])) { throw new \RuntimeException('Repeated roster cursor'); }
            $seen[$cursor]=true;
        } while ($cursor!==null);
        return ['groupId'=>$group,'title'=>$page['groupTitle'],'students'=>$count,'contextRevision'=>$context,'rosterRevision'=>$roster,'confirmationKey'=>bin2hex(random_bytes(16))];
    }
    public static function confirmDistribution(int $id,array $input): array
    {
        if (array_key_exists('rosterRevision',$input) || array_key_exists('contextRevision',$input)) {
            $access=new PlatformAccess(); $access->requireTeacher();
            $group=\OjPhysicalComputing\Domain\SchemaValue::integer($input['groupId']??null,1,PHP_INT_MAX,'groupId');
            $page=$access->groupRoster($group,'',1);
            if ($page['contextRevision']!==($input['contextRevision']??null) || $page['rosterRevision']!==($input['rosterRevision']??null)) {
                throw new OperationError('conflict',409,'그룹 명단이 변경되었습니다. 이전 단계에서 다시 확인하세요.');
            }
        }
        return self::service()->distribute($id,$input);
    }
}
