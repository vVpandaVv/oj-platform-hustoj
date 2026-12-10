<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;
use PDO;
use Throwable;

/** One WordPress connection, with a PDO adapter retained for isolated domain tests. */
final class Database
{
    private bool $transaction=false;
    private ?\mysqli $transactionHandle=null;
    private ?\mysqli $criticalHandle=null;
    private bool $schemaReady=false;
    private bool $migrationAccess=false;
    private static ?\WeakMap $adapters=null;
    public function __construct(private readonly object $handle,private readonly string $prefix='')
    {
        if(!$handle instanceof PDO&&(!method_exists($handle,'prepare')||!method_exists($handle,'query')||!preg_match('/^[A-Za-z0-9_]+$/D',$prefix)))throw new DomainException('database_unavailable');
    }
    public static function adapt(PDO|self $connection):self
    {
        if($connection instanceof self)return $connection;
        self::$adapters??=new \WeakMap();
        return self::$adapters[$connection]??=new self($connection);
    }
    public function isWordPress():bool{return !$this->handle instanceof PDO;}
    public function handle():object{return $this->handle;}
    public function prefix():string{return $this->prefix;}
    public function getAttribute(int $attribute):mixed{return $this->isWordPress()?'mysql':$this->handle->getAttribute($attribute);}
    public function setAttribute(int $attribute,mixed $value):bool{return $this->isWordPress()?true:$this->handle->setAttribute($attribute,$value);}
    public function installSchema():void
    {
        if(!$this->isWordPress()||$this->schemaReady)return;
        Schema::install($this);$this->schemaReady=true;
    }
    public function markSchemaReady():void{$this->schemaReady=true;}
    public function table(string $logical):string
    {
        if(!in_array($logical,Schema::TABLES,true))throw new DomainException('invalid_table');
        return $this->isWordPress()?$this->prefix.$logical:$logical;
    }
    public function sql(string $sql):string
    {
        if(!$this->isWordPress())return $sql;
        foreach(Schema::TABLES as $table)$sql=preg_replace('/(?<![A-Za-z0-9_])'.preg_quote($table,'/').'(?![A-Za-z0-9_])/','`'.$this->table($table).'`',$sql);
        return $sql;
    }
    public function assertReady():void
    {
        if($this->isWordPress()&&!$this->migrationAccess&&Installer::migrationPending())throw new DomainException('legacy_migration_required');
    }
    public function migration(callable $operation):mixed
    {
        $before=$this->migrationAccess;$this->migrationAccess=true;
        try{return $operation();}finally{$this->migrationAccess=$before;}
    }
    public function prepare(string $sql):DatabaseStatement{return new DatabaseStatement($this,$this->sql($sql));}
    public function exec(string $sql):int|false
    {
        $query=$this->prepare($sql);$query->execute();return $query->rowCount();
    }
    public function tableExists(string $logical):bool
    {
        if(!$this->isWordPress()){
            $q=$this->prepare('SELECT 1 FROM sqlite_master WHERE type=? AND name=?');$q->execute(['table',$logical]);return $q->fetchColumn()!==false;
        }
        $this->assertReady();$name=$this->table($logical);
        $found=$this->handle->get_var($this->handle->prepare('SHOW TABLES LIKE %s',$this->handle->esc_like($name)));
        $this->checkError();return $found===$name;
    }
    public function beginTransaction():bool
    {
        $this->assertReady();
        if($this->inTransaction())throw new DomainException('nested_transaction');
        if(!$this->isWordPress())return $this->handle->beginTransaction();
        $result=$this->query('START TRANSACTION');$this->checkError();
        if($result===false)throw new DomainException('database_failed');
        if(!$this->handle->dbh instanceof \mysqli)throw new DomainException('database_unavailable');
        $this->transactionHandle=$this->handle->dbh;
        $this->transaction=true;return true;
    }
    public function inTransaction():bool{return $this->isWordPress()?$this->transaction:$this->handle->inTransaction();}
    public function commit():bool{return $this->endTransaction('COMMIT');}
    public function rollBack():bool{return $this->endTransaction('ROLLBACK');}
    private function endTransaction(string $operation):bool
    {
        if(!$this->isWordPress())return $operation==='COMMIT'?$this->handle->commit():$this->handle->rollBack();
        if(!$this->transaction)throw new DomainException('transaction_required');
        try{
            $result=$this->query($operation);
            if($result===false)throw new DomainException('database_failed');
            return true;
        }finally{$this->transaction=false;$this->transactionHandle=null;}
    }
    public function pinned(callable $operation):mixed
    {
        if(!$this->isWordPress())return $operation();
        $before=$this->criticalHandle;
        if(!$this->handle->dbh instanceof \mysqli)throw new DomainException('database_unavailable');
        $this->criticalHandle=$this->handle->dbh;
        try{return $operation();}finally{$this->criticalHandle=$before;}
    }
    /** wpdb replay must not escape a transaction or silently lose an advisory lock. */
    public function query(string $sql):int|bool
    {
        $wpdb=$this->handle;
        if(!$this->transaction&&$this->criticalHandle===null)return $wpdb->query($sql);
        $connection=$this->transaction?$this->transactionHandle:$this->criticalHandle;
        if($connection===null||$connection!==$wpdb->dbh)throw new DomainException('database_connection_lost');
        $sql=$wpdb->remove_placeholder_escape($sql);
        $wpdb->last_error='';$wpdb->last_result=[];$wpdb->rows_affected=0;
        try{$result=\mysqli_query($connection,$sql);}
        catch(\mysqli_sql_exception $error){
            $wpdb->last_error=$error->getMessage();$this->checkError();throw new DomainException('database_failed');
        }
        if($result===false){$wpdb->last_error=\mysqli_error($connection);$this->checkError();throw new DomainException('database_failed');}
        if($result instanceof \mysqli_result){
            while($row=\mysqli_fetch_object($result))$wpdb->last_result[]=$row;
            \mysqli_free_result($result);return count($wpdb->last_result);
        }
        $wpdb->rows_affected=\mysqli_affected_rows($connection);
        return $wpdb->rows_affected;
    }
    public function checkError():void
    {
        if(!$this->isWordPress()||$this->handle->last_error==='')return;
        $conflict=str_contains(strtolower($this->handle->last_error),'duplicate entry')||str_contains(strtolower($this->handle->last_error),'deadlock');
        throw new DomainException($conflict?'database_conflict':'database_failed');
    }
    public static function isConflict(Throwable $error):bool
    {
        return ($error instanceof DomainException&&$error->getMessage()==='database_conflict')
            ||($error instanceof \PDOException&&in_array((string)$error->getCode(),['23000','40001'],true));
    }
}
