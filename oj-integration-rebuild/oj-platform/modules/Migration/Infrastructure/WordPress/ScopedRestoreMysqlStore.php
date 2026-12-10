<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use mysqli;

final class ScopedRestoreMysqlStore implements ScopedRestoreStore
{
    private bool $open=false;
    public function __construct(private mysqli $db) {}

    public function columns(): array
    {
        $out=[];foreach($this->select('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION',[]) as $r){$out[$r['TABLE_NAME']][]=$r['COLUMN_NAME'];}return $out;
    }
    public function primaryKey(string $table): array
    {
        return array_column($this->select("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",[$table]),'COLUMN_NAME');
    }
    public function transactional(string $table): bool
    {
        return ($this->select('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])[0]['ENGINE']??'')==='InnoDB';
    }
    public function select(string $sql,array $params): array
    {
        if(!preg_match('/^\s*SELECT\b/i',$sql)||str_contains($sql,';'))throw new DomainException('등록된 복구 조회만 실행할 수 있습니다.');
        $statement=$this->prepare($sql,$params);
        try{
            if(!$statement->execute())throw new DomainException('복구 대상 자료를 조회하지 못했습니다.');
            $result=$statement->get_result();if($result===false)throw new DomainException('복구 대상 자료를 조회하지 못했습니다.');
            $rows=$result->fetch_all(MYSQLI_ASSOC);$result->free();return $rows;
        }finally{$statement->close();}
    }
    public function execute(string $sql,array $params): int
    {
        if(!preg_match('/^(INSERT INTO|UPDATE) `/',$sql)||str_contains($sql,';'))throw new DomainException('등록된 복구 쓰기만 실행할 수 있습니다.');
        if(!$this->open)throw new DomainException('복구 쓰기는 트랜잭션 안에서만 실행합니다.');
        $statement=$this->prepare($sql,$params);
        try{
            if(!$statement->execute())throw new DomainException('복구 자료를 쓰지 못했습니다. 중복 값이나 DB 제약 조건을 확인하세요: '.$statement->error);
            return max(0,(int)$statement->affected_rows);
        }finally{$statement->close();}
    }
    public function transaction(\Closure $operation,bool $commit): mixed
    {
        if($this->open)throw new DomainException('복구가 이미 실행 중입니다.');
        if(!$this->db->begin_transaction())throw new DomainException('복구 트랜잭션을 시작하지 못했습니다.');
        $this->open=true;$done=false;
        try{
            $result=$operation($this);
            if($commit){if(!$this->db->commit())throw new DomainException('복구를 확정하지 못했습니다. 변경 내용은 되돌렸습니다.');$done=true;}
            return $result;
        }finally{$this->open=false;if(!$done)$this->db->rollback();}
    }
    private function prepare(string $sql,array $params): \mysqli_stmt
    {
        $statement=$this->db->prepare($sql);
        if($statement===false)throw new DomainException('복구 SQL을 준비하지 못했습니다: '.$this->db->error);
        if($params){
            $values=array_map(static fn($v)=>$v===null?null:(is_bool($v)?(int)$v:(string)$v),array_values($params));
            $statement->bind_param(str_repeat('s',count($values)),...$values);
        }
        return $statement;
    }
}
