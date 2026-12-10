<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use mysqli;
use Throwable;

/** Prepared, unbuffered reads; no user-supplied SQL or write operation is accepted. */
final class ScopedBackupDatabase
{
    private bool $snapshot=false;
    /** Trusted driver adapters are composition/test dependencies, never request values. */
    public function __construct(private mysqli $db,private ?\Closure $readRows=null,private ?\Closure $readSnapshot=null) {}

    public function snapshot(\Closure $operation): mixed
    {
        if ($this->snapshot) { throw new DomainException('백업 스냅샷이 이미 실행 중입니다.'); }
        if($this->readSnapshot!==null){$this->snapshot=true;try{return ($this->readSnapshot)($operation,$this);}finally{$this->snapshot=false;}}
        $this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $this->snapshot=true;
        try { return $operation($this); }
        finally { $this->db->rollback(); $this->snapshot=false; }
    }

    public function iterate(string $sql, array $params=[]): \Generator
    {
        if (!preg_match('/^\s*(SELECT|SHOW)\b/i',$sql) || str_contains($sql,';')) { throw new DomainException('등록된 백업 조회만 실행할 수 있습니다.'); }
        if($this->readRows!==null){yield from ($this->readRows)($sql,$params);return;}
        $statement=$this->db->prepare($sql);
        if ($params) { $values=array_map(static fn($v)=>(string)$v,$params); $statement->bind_param(str_repeat('s',count($values)),...$values); }
        try {
            $statement->execute();
            $meta=$statement->result_metadata();
            if (!$meta) { throw new DomainException('백업 조회 결과를 확인하지 못했습니다.'); }
            $row=[];$refs=[];
            foreach ($meta->fetch_fields() as $field) { $row[$field->name]=null; $refs[]=&$row[$field->name]; }
            $statement->bind_result(...$refs);
            while ($statement->fetch()) { $copy=[];foreach($row as $key=>$value)$copy[$key]=$value;yield $copy; }
            if ($statement->errno) { throw new DomainException('백업 데이터 조회가 중단되었습니다.'); }
        } finally { $statement->close(); }
    }

    public function rows(string $sql,array $params=[],int $limit=10000): array
    {
        $out=[];foreach($this->iterate($sql,$params) as $row){if(count($out)>=$limit)throw new DomainException('백업 범위가 한 번에 처리할 수 있는 항목 수를 초과했습니다. 범위를 나누어 주세요.');$out[]=$row;}return $out;
    }
    public function ids(string $sql,array $params=[]): array { return array_values(array_map(static fn($r)=>(string)reset($r),$this->rows($sql,$params))); }

    public function columns(): array
    {
        $out=[];foreach($this->iterate('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION') as $r){$out[$r['TABLE_NAME']][]=$r['COLUMN_NAME'];}return $out;
    }
    public static function identifier(string $value): string
    {
        if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$value))throw new DomainException('백업 테이블·열 이름을 확인하세요.');return '`'.$value.'`';
    }
    public static function condition(string $column,array $values): array
    {
        return $values?['sql'=>self::identifier($column).' IN ('.implode(',',array_fill(0,count($values),'?')).')','params'=>$values]:['sql'=>'0=1','params'=>[]];
    }
}
