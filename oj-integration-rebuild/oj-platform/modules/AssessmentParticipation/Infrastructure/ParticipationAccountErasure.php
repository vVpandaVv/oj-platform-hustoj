<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure;

use CodingPanda\OjPlatform\Modules\Auth\Contract\AccountErasureParticipant;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

/** Runs only through the existing authorized account-erasure job, after account/session locking. */
final class ParticipationAccountErasure implements AccountErasureParticipant
{
    public function __construct(private readonly ApplicationDatabase $db){}
    public function moduleKey():string{return 'assessment_participation';}
    public function blockers(int $userId):array{return [];}
    public function anonymize(int $userId,string $currentUserLogin,string $anonymousUserLogin):void
    {
        do{$rows=$this->db->rows('SELECT participation_id FROM assessment_participation_leases WHERE actor_id=%d ORDER BY participation_id LIMIT 100',[$userId]);
            foreach($rows as$row){$id=$row['participation_id'];foreach(['events','collectors','handoffs','audit']as$table){$this->db->delete('assessment_participation_'.$table,['participation_id'=>$id]);}$this->db->delete('assessment_participation_leases',['participation_id'=>$id,'actor_id'=>$userId]);}
        }while(count($rows)===100);
        foreach(['locks','commands','native_runs','quiz_access_grants']as$table){$this->db->delete('assessment_participation_'.$table,['actor_id'=>$userId]);}
        // Teacher actions on another student's record retain the operation, not the erased actor or free text.
        do{$rows=$this->db->rows('SELECT id,state_json FROM assessment_participation_audit WHERE actor_id=%d ORDER BY id LIMIT 100',[$userId]);foreach($rows as$row){$state=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);$state['actor']=0;unset($state['reason']);$this->db->update('assessment_participation_audit',['actor_id'=>0,'state_json'=>json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)],['id'=>$row['id'],'actor_id'=>$userId]);}}while(count($rows)===100);
    }
    public function verify(int $userId,string $anonymousUserLogin):bool
    {
        foreach(['leases','locks','commands','native_runs','quiz_access_grants','audit']as$table){if((int)$this->db->value('SELECT COUNT(*) FROM assessment_participation_'.$table.' WHERE actor_id=%d',[$userId])!==0){return false;}}return true;
    }
}
