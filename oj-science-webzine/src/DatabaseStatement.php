<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;
use PDO;

/** Prepared value binding uses wpdb; table identifiers come only from Schema's allowlist. */
final class DatabaseStatement
{
    private array $rows=[];
    private int $cursor=0;
    private int $affected=0;
    private ?\PDOStatement $statement=null;
    public function __construct(private readonly Database $database,private readonly string $sql){}
    public function execute(?array $values=null):bool
    {
        $this->database->assertReady();$values??=[];$this->cursor=0;
        if(!$this->database->isWordPress()){
            $this->statement=$this->database->handle()->prepare($this->sql);
            return $this->statement->execute($values);
        }
        $wpdb=$this->database->handle();$index=0;$bound=[];
        // SQL templates are owned by the plugin; all outside values are bound here.
        $template=preg_replace_callback('/\?/',static function()use(&$index,&$bound,$values):string{
            if(!array_key_exists($index,$values))throw new DomainException('invalid_database_parameters');
            $value=$values[$index++];
            if($value===null)return 'NULL';
            if(!is_scalar($value))throw new DomainException('invalid_database_parameters');
            $bound[]=is_bool($value)?(int)$value:$value;
            return is_int($value)||is_bool($value)?'%d':'%s';
        },str_replace('%','%%',$this->sql));
        if($index!==count($values))throw new DomainException('invalid_database_parameters');
        $query=$bound===[]?$template:$wpdb->prepare($template,...$bound);
        if($bound===[])$query=str_replace('%%','%',$query);
        if(!is_string($query)||$query==='')throw new DomainException('invalid_database_parameters');
        $result=$this->database->query($query);$this->database->checkError();
        if($result===false)throw new DomainException('database_failed');
        $this->affected=(int)$wpdb->rows_affected;
        $this->rows=array_map(static fn(object $row):array=>(array)$row,$wpdb->last_result??[]);
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_ASSOC):mixed
    {
        if($this->statement!==null)return $this->statement->fetch($mode);
        if(!isset($this->rows[$this->cursor]))return false;
        $row=$this->rows[$this->cursor++];return $mode===PDO::FETCH_NUM?array_values($row):$row;
    }
    public function fetchAll(int $mode=PDO::FETCH_ASSOC):array
    {
        if($this->statement!==null)return $this->statement->fetchAll($mode);
        $rows=array_slice($this->rows,$this->cursor);$this->cursor=count($this->rows);
        if($mode===PDO::FETCH_COLUMN)return array_map(static fn(array $row):mixed=>reset($row),$rows);
        if($mode===(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC)){
            $result=[];foreach($rows as $row){$key=array_shift($row);$result[$key]=$row;}return $result;
        }
        return $rows;
    }
    public function fetchColumn(int $column=0):mixed
    {
        if($this->statement!==null)return $this->statement->fetchColumn($column);
        $row=$this->fetch(PDO::FETCH_NUM);return $row===false?false:($row[$column]??false);
    }
    public function rowCount():int{return $this->statement!==null?$this->statement->rowCount():$this->affected;}
    public function closeCursor():bool{if($this->statement!==null)return $this->statement->closeCursor();$this->cursor=count($this->rows);return true;}
}
