<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);
/** One SQLite connection shared with native repositories; SQL syntax/locking is the explicit boundary. */
final class CodeLabParticipationSql implements \CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase {
    public bool $failPin=false;
    public function __construct(private PDO $pdo){
        foreach([
            'policies'=>'record_key TEXT PRIMARY KEY,scope_key TEXT,source_id TEXT,pinned INTEGER,revision INTEGER,state_json TEXT',
            'leases'=>'participation_id TEXT PRIMARY KEY,actor_id INTEGER,scope_key TEXT,context_key TEXT UNIQUE,status TEXT,expires_epoch INTEGER,revision INTEGER,state_json TEXT',
            'locks'=>'actor_id INTEGER PRIMARY KEY,participation_id TEXT',
            'events'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,participation_id TEXT,collector_id TEXT,event_key TEXT,observed_micros INTEGER,received_micros INTEGER,state_json TEXT,UNIQUE(participation_id,collector_id,event_key)',
            'collectors'=>'collector_key TEXT PRIMARY KEY,participation_id TEXT,seen_epoch INTEGER,state_json TEXT',
            'handoffs'=>'token_hash TEXT PRIMARY KEY,participation_id TEXT,expires_epoch INTEGER,revision INTEGER,state_json TEXT',
            'audit'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,audit_key TEXT UNIQUE,participation_id TEXT,actor_id INTEGER,operation TEXT,created_epoch INTEGER,state_json TEXT',
            'commands'=>'command_key TEXT PRIMARY KEY,actor_id INTEGER,request_hash TEXT,state_json TEXT',
        ]as$table=>$columns)$this->pdo->exec('CREATE TABLE assessment_participation_'.$table.'('.$columns.')');
    }
    private function run(string $sql,array $values=[]):PDOStatement{$q=$this->pdo->prepare(preg_replace('/%[dsf]/','?',str_replace(' FOR UPDATE','',$sql)));$q->execute($values);return $q;}
    public function row(string $sql,array $values=[]):?array{return $this->run($sql,$values)->fetch(PDO::FETCH_ASSOC)?:null;}
    public function rows(string $sql,array $values=[]):array{return $this->run($sql,$values)->fetchAll(PDO::FETCH_ASSOC);}
    public function value(string $sql,array $values=[]):mixed{return $this->run($sql,$values)->fetchColumn();}
    public function insert(string $table,array $data,array $formats=[]):int{if($this->failPin&&$table==='assessment_participation_policies'&&($data['pinned']??0)===1)throw new RuntimeException('Injected pin storage failure');return $this->run('INSERT INTO '.$table.'('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')',array_values($data))->rowCount();}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{return $this->run('UPDATE '.$table.' SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'=?',array_keys($where))),[...array_values($data),...array_values($where)])->rowCount();}
    public function delete(string $table,array $where,array $whereFormats=[]):int{return $this->run('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'=?',array_keys($where))),array_values($where))->rowCount();}
    public function beginTransaction():void{$this->pdo->beginTransaction();}
    public function commit():void{$this->pdo->commit();}
    public function rollBack():void{if($this->pdo->inTransaction())$this->pdo->rollBack();}
}
