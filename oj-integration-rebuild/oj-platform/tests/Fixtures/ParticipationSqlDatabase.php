<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Tests\Fixtures;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

/** Real SQL contract fixture; only the database dialect/driver is substituted. */
final class ParticipationSqlDatabase implements ApplicationDatabase
{
    public readonly \PDO $pdo;
    public int $transactions=0;
    /** @var array<string,true> */
    private array $autoIncrement=[];
    public function __construct()
    {
        $this->pdo=new \PDO('sqlite::memory:',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC]);
        foreach(require dirname(__DIR__,2).'/config/assessment-participation-schema.php'as$t){
            if(array_filter($t['columns'],static fn($c)=>$c['auto_increment']??false)){$this->autoIncrement[$t['name']]=true;}
            $columns=[];foreach($t['columns']as$c){$columns[]=$c['name'].' '.(($c['auto_increment']??false)?'INTEGER PRIMARY KEY AUTOINCREMENT':str_replace(['BIGINT UNSIGNED','BIGINT','LONGTEXT'],['INTEGER','INTEGER','TEXT'],$c['type']));}
            foreach($t['indexes']as$i){if(($i['primary']??false)&&!array_filter($t['columns'],static fn($c)=>$c['auto_increment']??false)){$columns[]='PRIMARY KEY ('.implode(',',$i['columns']).')';}elseif(($i['unique']??false)&&!($i['primary']??false)){$columns[]='UNIQUE ('.implode(',',$i['columns']).')';}}
            $this->pdo->exec('CREATE TABLE '.$t['name'].' ('.implode(',',$columns).')');
        }
    }
    private function run(string $sql,array $args):\PDOStatement{$s=$this->pdo->prepare(str_replace(['%s','%d',' FOR UPDATE'],['?','?',''],$sql));foreach(array_values($args)as$i=>$v){$s->bindValue($i+1,$v,is_int($v)?\PDO::PARAM_INT:($v===null?\PDO::PARAM_NULL:\PDO::PARAM_STR));}$s->execute();return $s;}
    public function row(string $sql,array $values=[]):?array{return $this->run($sql,$values)->fetch()?:null;}
    public function rows(string $sql,array $values=[]):array{return $this->run($sql,$values)->fetchAll();}
    public function value(string $sql,array $values=[]):mixed{return $this->run($sql,$values)->fetchColumn();}
    /** Same as WordPressApplicationDatabase: the auto-increment id, or 0 for keyed tables. Never the row count. */
    public function insert(string $table,array $data,array $formats=[]):int{$this->run('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));return isset($this->autoIncrement[$table])?(int)$this->pdo->lastInsertId():0;}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{return $this->run('UPDATE '.$table.' SET '.implode(',',array_map(static fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),array_merge(array_values($data),array_values($where)))->rowCount();}
    public function delete(string $table,array $where,array $formats=[]):int{return $this->run('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),array_values($where))->rowCount();}
    public function beginTransaction():void{++$this->transactions;$this->pdo->beginTransaction();}
    public function commit():void{$this->pdo->commit();}
    public function rollBack():void{if($this->pdo->inTransaction()){$this->pdo->rollBack();}}
}
