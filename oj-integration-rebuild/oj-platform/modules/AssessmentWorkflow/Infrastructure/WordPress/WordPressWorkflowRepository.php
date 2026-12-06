<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\WorkflowRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\CommandLeaseRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\BatchWorkflowRepository;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use DomainException;

/** Uses the configured application connection and declared table keys, never a global wpdb. */
final class WordPressWorkflowRepository implements WorkflowRepository,CommandLeaseRepository,BatchWorkflowRepository
{
    public function __construct(private readonly ApplicationDatabase $database) {}

    public function load(string $key): ?array
    {
        $row = $this->database->row('SELECT state_json FROM assessment_workflow_records WHERE context_key=%s', [$key]);
        return $row === null ? null : json_decode($row['state_json'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function loadMany(array $keys): array
    {
        if (!$keys || count($keys)>100 || !array_is_list($keys)) { throw new DomainException('공개 결과는 1~100개씩 조회하세요.'); }
        foreach($keys as $key){if(!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1){throw new DomainException('공개 결과 식별자를 확인하세요.');}}
        $keys=array_values(array_unique($keys));$out=[];
        foreach($this->database->rows('SELECT context_key,state_json FROM assessment_workflow_records WHERE context_key IN ('.implode(',',array_fill(0,count($keys),'%s')).')',$keys) as $row){
            $out[$row['context_key']]=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    public function replay(string $key, int $actor, string $commandId, string $requestHash): ?array
    {
        $row = $this->database->row('SELECT request_hash,result_json,status FROM assessment_workflow_commands WHERE context_key=%s AND actor_id=%d AND command_id=%s', [$key,$actor,$commandId]);
        if ($row === null) { return null; }
        if (!hash_equals($row['request_hash'], $requestHash)) { throw new DomainException('같은 요청 식별자를 다른 내용으로 다시 사용할 수 없습니다.', 409); }
        if (($row['status']??'complete')!=='complete') { return null; }
        return json_decode($row['result_json'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function acquire(string $key,int $actor,string $commandId,string $requestHash): ?array
    {
        $where=['context_key'=>$key,'actor_id'=>$actor,'command_id'=>$commandId];
        $this->database->beginTransaction();
        try {
            $row=$this->database->row('SELECT * FROM assessment_workflow_commands WHERE context_key=%s AND actor_id=%d AND command_id=%s FOR UPDATE',[$key,$actor,$commandId]);
            if ($row!==null) {
                if (!hash_equals($row['request_hash'],$requestHash)) { throw new DomainException('같은 요청 ID를 다른 내용으로 사용할 수 없습니다.',409); }
                if ($row['status']==='complete') { $this->database->commit(); return json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR); }
                if ($row['status']==='uncertain' || ($row['status']==='reserved' && $row['lease_until']<gmdate('Y-m-d H:i:s'))) {
                    $this->database->update('assessment_workflow_commands',['status'=>'uncertain'],$where+['status'=>$row['status']]);
                    $this->database->commit();
                    throw new DomainException('이 AI 요청은 응답 확인이 필요합니다. 자동 재실행하지 않았습니다. 저장 결과와 작업 이력을 확인한 뒤 새 요청으로 실행하세요.',409);
                }
                if ($row['status']==='reserved') { throw new DomainException('같은 AI 요청을 처리 중입니다. 결과를 조회하거나 잠시 후 확인하세요.',409); }
                $changed=$this->database->update('assessment_workflow_commands',['status'=>'reserved','lease_until'=>gmdate('Y-m-d H:i:s',time()+300)],$where+['status'=>'failed']);
                if ($changed!==1) { throw new DomainException('AI 요청 상태가 바뀌었습니다. 다시 조회하세요.',409); }
            } else {
                $this->database->insert('assessment_workflow_commands',$where+['request_hash'=>$requestHash,'status'=>'reserved',
                    'result_json'=>null,'lease_until'=>gmdate('Y-m-d H:i:s',time()+300),'created_at'=>gmdate('Y-m-d H:i:s')]);
            }
            $this->database->commit(); return null;
        } catch (\Throwable $error) {
            $this->database->rollBack();
            if (!$error instanceof DomainException) {
                $row=$this->database->row('SELECT request_hash,status FROM assessment_workflow_commands WHERE context_key=%s AND actor_id=%d AND command_id=%s',[$key,$actor,$commandId]);
                if ($row!==null) { throw new DomainException('같은 AI 요청이 이미 접수되었습니다. 작업 상태를 다시 확인하세요.',409); }
            }
            throw $error;
        }
    }

    public function fail(string $key,int $actor,string $commandId,string $requestHash,bool $uncertain): void
    {
        $this->database->update('assessment_workflow_commands',['status'=>$uncertain?'uncertain':'failed'],
            ['context_key'=>$key,'actor_id'=>$actor,'command_id'=>$commandId,'request_hash'=>$requestHash,'status'=>'reserved']);
    }

    public function commit(string $key, int $expectedRevision, array $next, array $event, int $actor, string $commandId, string $requestHash): array
    {
        $this->database->beginTransaction();
        try {
            $cached = $this->replay($key,$actor,$commandId,$requestHash);
            if ($cached !== null) { $this->database->commit(); return $cached; }
            $current = $this->load($key);
            if (($current['revision'] ?? 0) !== $expectedRevision) { throw new DomainException('다른 교사의 변경이 있습니다. 최신 판을 확인하세요.',409); }
            $json = json_encode($next, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $now = gmdate('Y-m-d H:i:s');
            if ($current === null) {
                $this->database->insert('assessment_workflow_records', ['context_key'=>$key,'source_id'=>$next['context']['source'],
                    'evaluation_id'=>$next['context']['evaluation'],'assignment_id'=>$next['context']['assignment'],
                    'student_id'=>$next['context']['student'],'revision'=>$next['revision'],'state_json'=>$json,'updated_at'=>$now]);
            } else {
                $changed = $this->database->update('assessment_workflow_records', ['revision'=>$next['revision'],'state_json'=>$json,'updated_at'=>$now], ['context_key'=>$key,'revision'=>$expectedRevision]);
                if ($changed !== 1) { throw new DomainException('저장 판 충돌이 있습니다. 작성 내용을 보존하고 다시 확인하세요.',409); }
            }
            $this->database->insert('assessment_workflow_history', ['context_key'=>$key,'revision'=>$next['revision'],'actor_id'=>$actor,
                'event_json'=>json_encode($event,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'state_json'=>$json,'created_at'=>$now]);
            $command=$this->database->row('SELECT status,request_hash FROM assessment_workflow_commands WHERE context_key=%s AND actor_id=%d AND command_id=%s',[$key,$actor,$commandId]);
            if ($command!==null) {
                if ($command['status']!=='reserved' || !hash_equals($command['request_hash'],$requestHash)) { throw new DomainException('작업 예약 판이 바뀌었습니다.',409); }
                $changed=$this->database->update('assessment_workflow_commands',['status'=>'complete','result_json'=>$json,'lease_until'=>null],
                    ['context_key'=>$key,'actor_id'=>$actor,'command_id'=>$commandId,'status'=>'reserved','request_hash'=>$requestHash]);
                if ($changed!==1) { throw new DomainException('작업 예약 판 충돌입니다.',409); }
            } else {
                $this->database->insert('assessment_workflow_commands', ['context_key'=>$key,'actor_id'=>$actor,'command_id'=>$commandId,
                    'request_hash'=>$requestHash,'status'=>'complete','result_json'=>$json,'lease_until'=>null,'created_at'=>$now]);
            }
            $this->database->commit();
            return $next;
        } catch (\Throwable $error) {
            $this->database->rollBack();
            // An overlapping identical request may have committed while this insert waited.
            $cached = $this->replay($key,$actor,$commandId,$requestHash);
            if ($cached !== null) { return $cached; }
            throw $error;
        }
    }
}
