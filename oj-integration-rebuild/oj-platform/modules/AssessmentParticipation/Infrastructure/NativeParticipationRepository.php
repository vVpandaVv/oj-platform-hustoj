<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure;

use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Context;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\{ApplicationDatabase,DatabaseReadStatus};
use DomainException;

/** Native generations and deployment markers. The native transaction owns all commits. */
final class NativeParticipationRepository
{
    public function __construct(private readonly ApplicationDatabase $db){}
    private function row(string $sql,array $args):?array{$v=$this->db->row($sql,$args);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}return $v;}
    private static function state(?array $row):?array{return $row===null?null:json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);}
    private static function json(array $data):string{return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    public function deployment(array $scope):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_native_deployments WHERE scope_key=%s',[Context::key(Context::scope($scope))]));}
    public function saveDeployment(array $scope,array $data,int $expectedRevision=0):array
    {
        $scope=Context::scope($scope);$key=Context::key($scope);$old=$this->deployment($scope);$actual=$old['revision']??0;
        if($actual!==$expectedRevision){throw new DomainException('평가 참여 배포 판이 변경되었습니다.',409);}
        $state=['scope'=>$scope,'revision'=>$actual+1]+$data;
        if($old===null){try{$this->db->insert('assessment_participation_native_deployments',['scope_key'=>$key,'source_id'=>$scope['source'],'revision'=>1,'state_json'=>self::json($state)]);}catch(\Throwable $e){throw new DomainException('평가 참여 배포를 고정하지 못했습니다.',409,$e);}$changed=1;}
        else{$changed=$this->db->update('assessment_participation_native_deployments',['revision'=>$actual+1,'state_json'=>self::json($state)],['scope_key'=>$key,'revision'=>$actual]);}
        if($changed!==1){throw new DomainException('평가 참여 배포를 고정하지 못했습니다.',409);}return $state;
    }
    public function findRun(array $context):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_native_runs WHERE context_key=%s',[Context::key(Context::native($context))]));}
    public function currentRun(array $scope,int $student):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_native_runs WHERE scope_key=%s AND actor_id=%d ORDER BY id DESC LIMIT 1',[Context::key(Context::scope($scope)),$student]));}
    public function reservationRun(string $id):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_native_runs WHERE reservation_id=%s',[$id]));}
    public function bindRun(array $context,string $reservationId,array $metadata=[]):array
    {
        $context=Context::native($context);if(!preg_match('/^[a-f0-9-]{36}$/D',$reservationId)){throw new DomainException('원본 응시의 준비 연결을 확인하세요.',400);}
        $old=$this->findRun($context);if($old!==null){if($old['reservationId']!==$reservationId){throw new DomainException('다른 준비에서 만든 원본 응시입니다.',409);}return $old;}
        $bound=$this->reservationRun($reservationId);if($bound!==null){throw new DomainException('이 준비는 다른 원본 응시에 연결되어 있습니다.',409);}
        $state=['context'=>$context,'reservationId'=>$reservationId,'status'=>'active','revision'=>1,'startedAt'=>time(),'finishedAt'=>null,'metadata'=>$metadata];
        try{$this->db->insert('assessment_participation_native_runs',['context_key'=>Context::key($context),'scope_key'=>Context::key(Context::scope($context)),'actor_id'=>$context['student'],'reservation_id'=>$reservationId,'status'=>'active','revision'=>1,'state_json'=>self::json($state)]);}catch(\Throwable $e){throw new DomainException('원본 응시 참여를 연결하지 못했습니다.',409,$e);}return $state;
    }
    public function finishRun(array $context,string $reason='student_finished'):array
    {
        $old=$this->findRun($context);if($old===null){throw new DomainException('시작된 본인 응시가 없습니다.',409);}if($old['status']==='finished'){return $old;}
        $next=$old;$next['status']='finished';$next['finishedAt']=time();$next['finishReason']=$reason;++$next['revision'];
        if($this->db->update('assessment_participation_native_runs',['status'=>'finished','revision'=>$next['revision'],'state_json'=>self::json($next)],['context_key'=>Context::key(Context::native($context)),'revision'=>$old['revision']])!==1){throw new DomainException('응시가 변경되었습니다. 다시 확인하세요.',409);}return $next;
    }
    public function runs(array $scope,int $after=0,int $limit=100):array
    {
        $limit=max(1,min(100,$limit));$rows=$this->db->rows('SELECT id,state_json FROM assessment_participation_native_runs WHERE scope_key=%s AND id>%d ORDER BY id ASC LIMIT '.($limit+1),[Context::key(Context::scope($scope)),$after]);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}$more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);
        return ['items'=>array_map(static fn($r)=>self::state($r),$rows),'nextCursor'=>$more?(string)end($rows)['id']:''];
    }
}
