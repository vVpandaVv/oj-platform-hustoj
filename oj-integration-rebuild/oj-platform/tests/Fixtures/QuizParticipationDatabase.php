<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Tests\Fixtures;

/** WordPress database transport over the same real SQLite connection as the common module. */
final class QuizParticipationDatabase
{
    public int $insert_id=0;
    public string $last_error='';
    public function __construct(public readonly \PDO $pdo)
    {
        foreach(require dirname(__DIR__,2).'/config/problems-schema.php'as$table){
            if(!str_starts_with($table['name'],'quiz_')){continue;}
            $columns=[];$automatic=false;
            foreach($table['columns']as$c){
                if($c['auto_increment']??false){$columns[]='`'.$c['name'].'` INTEGER PRIMARY KEY AUTOINCREMENT';$automatic=true;continue;}
                $definition='`'.$c['name'].'` '.str_replace(' UNSIGNED','',$c['type']);
                if(!($c['nullable']??false)){$definition.=' NOT NULL';}
                if(array_key_exists('default',$c)){$definition.=' DEFAULT '.($c['default']===null?'NULL':$pdo->quote((string)$c['default']));}
                $columns[]=$definition;
            }
            foreach($table['indexes']as$i){if(($i['primary']??false)&&!$automatic){$columns[]='PRIMARY KEY ('.implode(',',$i['columns']).')';}elseif(($i['unique']??false)&&!($i['primary']??false)){$columns[]='UNIQUE ('.implode(',',$i['columns']).')';}}
            $pdo->exec('CREATE TABLE '.$table['name'].' ('.implode(',',$columns).')');
        }
    }
    public function prepare(string $sql,mixed ...$values):string
    {
        $offset=0;return preg_replace_callback('/%[dsf]/',function($match)use(&$offset,$values){$value=$values[$offset++];return $value===null?'NULL':($match[0]==='%d'?(string)(int)$value:($match[0]==='%f'?(string)(float)$value:$this->pdo->quote((string)$value)));},$sql);
    }
    private function sql(string $sql):string
    {
        $sql=str_replace(' FOR UPDATE','',$sql);
        // Equivalent dialect translation of the repository's exact child deletion.
        return preg_replace('~^DELETE c FROM `quiz_choices` c INNER JOIN `quiz_questions` q ON q\.`id` = c\.`question_id` WHERE q\.`revision_id` = ([0-9]+)$~D','DELETE FROM quiz_choices WHERE question_id IN (SELECT id FROM quiz_questions WHERE revision_id=$1)',$sql);
    }
    public function get_row(string $sql,mixed $mode=null):?array{return $this->pdo->query($this->sql($sql))->fetch(\PDO::FETCH_ASSOC)?:null;}
    public function get_results(string $sql,mixed $mode=null):array{return $this->pdo->query($this->sql($sql))->fetchAll(\PDO::FETCH_ASSOC);}
    public function query(string $sql):int
    {
        if($sql==='START TRANSACTION'){$this->pdo->beginTransaction();return 0;}
        if($sql==='COMMIT'){$this->pdo->commit();return 0;}
        if($sql==='ROLLBACK'){if($this->pdo->inTransaction()){$this->pdo->rollBack();}return 0;}
        return $this->pdo->exec($this->sql($sql));
    }
    public function insert(string $table,array $data,?array $formats=null):int
    {
        $q=$this->pdo->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')');$q->execute(array_values($data));$this->insert_id=(int)$this->pdo->lastInsertId();return $q->rowCount();
    }
    public function update(string $table,array $data,array $where,?array $formats=null,?array $whereFormats=null):int
    {
        $q=$this->pdo->prepare('UPDATE '.$table.' SET '.implode(',',array_map(static fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))));$q->execute(array_merge(array_values($data),array_values($where)));return $q->rowCount();
    }
    public function delete(string $table,array $where,?array $formats=null):int{$q=$this->pdo->prepare('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))));$q->execute(array_values($where));return $q->rowCount();}
}
