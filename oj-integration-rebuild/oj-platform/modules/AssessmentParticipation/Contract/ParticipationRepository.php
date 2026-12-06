<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Contract;

interface ParticipationRepository
{
    public function policy(string $key,bool $pinned=false):?array;
    public function savePolicy(string $key,int $expected,array $state):array;
    public function pin(string $key,array $state):array;
    public function lease(string $id):?array;
    public function contextLease(string $key):?array;
    public function actorLease(int $actor):?array;
    public function reserve(array $lease):array;
    public function updateLease(string $id,int $expected,array $state):array;
    public function leases(string $scopeKey,array $students=[],int $limit=100,string $cursor=''):array;
    public function appendEvent(string $id,array $event):void;
    public function events(string $id):array;
    public function collectors(string $id):array;
    /** Bounded monitor page, loaded without a per-student query loop. */
    public function observationSets(array $ids):array;
    public function saveCollector(string $id,string $collector,array $value):void;
    public function handoff(string $token):?array;
    public function saveHandoff(string $token,array $value):void;
    public function audit(array $event):void;
    public function audits(string $id):array;
    public function replay(int $actor,string $key,string $hash):?array;
    public function remember(int $actor,string $key,string $hash,array $result):void;
}
