<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use Throwable;

/**
 * Same-site restore of the add-on rows inside an opened, authenticated scoped backup.
 * Rows are matched by the live primary key: missing rows are inserted, changed rows are set back to the
 * backed-up values. Secret/token columns that the backup blanked keep their live values, and a value whose
 * sanitized live form equals the backup is left untouched. Rows created after the backup are never deleted.
 * Core platform, AI dashboard and judge source tables are not written by this restorer.
 */
final class ScopedBackupRestorer
{
    private const BATCH=200;

    /** @param list<string> $addonIds add-on ids this restorer may write. */
    public function __construct(private ScopedRestoreStore $store,private string $prefix,private array $addonIds) {}

    /**
     * @param array{metadata:array,files:list<array{name:string,path:string}>} $opened ScopedBackupArchive::open() result.
     * @return array{tables:list<array>,skipped:list<array>,totals:array,digest:string}
     */
    /** $confirm runs before commit and may throw to roll everything back. */
    public function run(array $opened,bool $commit,?\Closure $confirm=null): array
    {
        $metadata=$opened['metadata'];
        if(($metadata['format']??'')!=='oj-platform-scoped-data-v2'||!is_array($metadata['tables']??null))throw new DomainException('복구할 수 없는 자료 백업 형식입니다.');
        $files=[];foreach($opened['files'] as $file)$files[$file['name']]=$file['path'];
        $live=$this->store->columns();$plans=[];$skipped=[];
        foreach($metadata['tables'] as $entry){
            if(!is_array($entry)||!is_string($entry['table']??null)||!is_string($entry['part']??null)||!is_string($entry['file']??null)||!is_array($entry['columns']??null))throw new DomainException('백업 자료 목록이 올바르지 않습니다.');
            $table=$entry['table'];$part=$entry['part'];
            $addon=str_contains($part,':')?strstr($part,':',true):'';
            if(!in_array($addon,$this->addonIds,true)){
                $skipped[]=['part'=>$part,'table'=>$table,'reason'=>str_starts_with($table,'oj_ai_')?'AI 활동지 자료는 이 복구에서 다루지 않습니다.':'OJ Platform 핵심 자료·채점 원문은 이 복구에서 다루지 않습니다.','rows'=>(int)($entry['rows']??0)];
                continue;
            }
            ScopedBackupDatabase::identifier($table);$columns=$entry['columns'];
            foreach($columns as $column){if(!is_string($column))throw new DomainException('백업 자료의 열 이름을 확인하세요.');ScopedBackupDatabase::identifier($column);}
            $reason=null;$key=[];
            if(!isset($live[$table]))$reason='현재 설치에 이 자료 표가 없습니다. 플러그인을 설치·활성화한 뒤 다시 시도하세요.';
            elseif(array_diff($columns,$live[$table]))$reason='백업 이후 자료 표의 열 구성이 바뀌어 안전하게 맞출 수 없습니다.';
            elseif(!$this->store->transactional($table))$reason='InnoDB 표만 한 번에 되돌릴 수 있습니다.';
            elseif(!($key=$this->store->primaryKey($table))||array_diff($key,$columns))$reason='기본 키가 없어 같은 행을 찾을 수 없습니다.';
            if(!isset($files[$entry['file']]))throw new DomainException('백업 자료 파일이 빠졌습니다: '.$table);
            if($reason!==null){$skipped[]=['part'=>$part,'table'=>$table,'reason'=>$reason,'rows'=>(int)($entry['rows']??0)];continue;}
            $suffix=$this->prefix!==''&&str_starts_with($table,$this->prefix)?substr($table,strlen($this->prefix)):$table;
            $plans[]=['addon'=>$addon,'part'=>$part,'table'=>$table,'columns'=>$columns,'key'=>$key,'file'=>$files[$entry['file']],'rows'=>(int)($entry['rows']??0),
                'scope'=>ScopedAddonBackupCatalog::tableScope($table,$suffix,$columns)];
        }
        return $this->store->transaction(function()use($plans,$skipped,$confirm):array{
            $digest=hash_init('sha256');$tables=[];$totals=['insert'=>0,'update'=>0,'unchanged'=>0];
            foreach($plans as $plan){
                $counts=$this->restoreTable($plan,$digest);
                $tables[]=['addon'=>$plan['addon'],'part'=>$plan['part'],'table'=>$plan['table']]+$counts;
                foreach($totals as $k=>$v)$totals[$k]=$v+$counts[$k];
            }
            $result=['tables'=>$tables,'skipped'=>$skipped,'totals'=>$totals,'digest'=>hash_final($digest)];
            if($confirm!==null)$confirm($result);
            return $result;
        },$commit);
    }

    private function restoreTable(array $plan,\HashContext $digest): array
    {
        $handle=fopen($plan['file'],'rb');if(!$handle)throw new DomainException('백업 자료 파일을 열지 못했습니다.');
        $counts=['rows'=>0,'insert'=>0,'update'=>0,'unchanged'=>0];$batch=[];
        try{
            while(($line=fgets($handle))!==false){
                if(trim($line)==='')continue;
                $batch[]=$this->decodeRow($line,$plan);
                if(count($batch)>=self::BATCH){$this->applyBatch($plan,$batch,$counts,$digest);$batch=[];}
            }
            if(!feof($handle))throw new DomainException('백업 자료 파일을 끝까지 읽지 못했습니다.');
            if($batch)$this->applyBatch($plan,$batch,$counts,$digest);
        }finally{fclose($handle);}
        if($counts['rows']!==$plan['rows'])throw new DomainException('백업 목록의 행 수와 자료 파일이 다릅니다: '.$plan['table']);
        return $counts;
    }

    private function decodeRow(string $line,array $plan): array
    {
        try{$row=json_decode($line,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new DomainException('백업 자료 행을 읽지 못했습니다: '.$plan['table'],0,$e);}
        if(!is_array($row)||array_keys($row)!==$plan['columns'])throw new DomainException('백업 자료 행의 열이 목록과 다릅니다: '.$plan['table']);
        foreach($row as &$value){
            if(is_array($value)){
                if(array_keys($value)!==['binaryBase64']||!is_string($value['binaryBase64'])||($bytes=base64_decode($value['binaryBase64'],true))===false)throw new DomainException('백업 자료의 이진 값을 확인하세요.');
                $value=$bytes;
            }elseif(!is_string($value)&&!is_int($value)&&!is_float($value)&&!is_bool($value)&&$value!==null)throw new DomainException('백업 자료 값의 형식을 확인하세요.');
        }unset($value);
        foreach($plan['key'] as $column){if($row[$column]===null||$row[$column]==='')throw new DomainException('백업 자료 행에 기본 키 값이 없습니다: '.$plan['table']);}
        return $row;
    }

    private function applyBatch(array $plan,array $rows,array &$counts,\HashContext $digest): void
    {
        $table=ScopedBackupDatabase::identifier($plan['table']);$select='SELECT '.implode(',',array_map(ScopedBackupDatabase::identifier(...),$plan['columns'])).' FROM '.$table.' WHERE ';
        $live=[];
        foreach($this->store->select($select.$this->keyCondition($plan['key'],count($rows)),$this->keyParams($plan['key'],$rows)) as $row)$live[$this->identity($plan['key'],$row)]=$row;
        foreach($rows as $row){
            ++$counts['rows'];$id=$this->identity($plan['key'],$row);$current=$live[$id]??null;
            if($current===null){
                $this->store->execute('INSERT INTO '.$table.' ('.implode(',',array_map(ScopedBackupDatabase::identifier(...),$plan['columns'])).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')',array_values($row));
                $changes=$row;$action='insert';$was='';
            }else{
                $changes=$this->changes($plan,$row,$current);
                if(!$changes){++$counts['unchanged'];hash_update($digest,$plan['part']."\0".$id."\0unchanged\n");continue;}
                $this->store->execute('UPDATE '.$table.' SET '.implode(',',array_map(static fn($c)=>ScopedBackupDatabase::identifier($c).'=?',array_keys($changes))).' WHERE '.$this->keyCondition($plan['key'],1),
                    array_merge(array_values($changes),$this->keyParams($plan['key'],[$row])));
                $action='update';
                // The live values being replaced are part of the digest, so any edit after the preview stops the apply.
                $was=hash('sha256',json_encode(array_map(static fn($v)=>$v===null?null:base64_encode((string)$v),array_intersect_key($current,$changes)),JSON_THROW_ON_ERROR));
            }
            $written=$this->store->select($select.$this->keyCondition($plan['key'],1),$this->keyParams($plan['key'],[$row]));
            if(count($written)!==1)throw new DomainException('복구한 행을 다시 확인하지 못했습니다: '.$plan['table']);
            foreach($changes as $column=>$value){if(!self::same($value,$written[0][$column]))throw new DomainException('복구한 값이 백업과 다릅니다: '.$plan['table'].'.'.$column);}
            $live[$id]=$written[0];++$counts[$action];
            hash_update($digest,$plan['part']."\0".$id."\0".$action."\0".implode(',',array_keys($changes))."\0".$was."\n");
        }
    }

    /** Columns to write back: never blanked secrets, never values that only differ by the backup's own redaction. */
    private function changes(array $plan,array $backup,array $current): array
    {
        $scope=$plan['scope'];
        try{$sanitized=ScopedAddonBackupCatalog::sanitizeRow($scope,array_intersect_key($current,array_flip($scope['projection'])));}
        catch(Throwable){$sanitized=$current;}
        $out=[];
        foreach($plan['columns'] as $column){
            if(in_array($column,$plan['key'],true)||array_key_exists($column,$scope['replacements']))continue;
            if(self::same($backup[$column],$current[$column])||self::same($backup[$column],$sanitized[$column]??null))continue;
            $out[$column]=$backup[$column];
        }
        return $out;
    }

    private function keyCondition(array $key,int $rows): string
    {
        $one='('.implode(' AND ',array_map(static fn($c)=>ScopedBackupDatabase::identifier($c).'=?',$key)).')';
        return implode(' OR ',array_fill(0,$rows,$one));
    }
    private function keyParams(array $key,array $rows): array
    {
        $out=[];foreach($rows as $row)foreach($key as $column)$out[]=$row[$column];return $out;
    }
    private function identity(array $key,array $row): string
    {
        return json_encode(array_map(static fn($c)=>(string)$row[$c],$key),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }
    private static function same(mixed $a,mixed $b): bool
    {
        if($a===null||$b===null)return $a===$b;
        if(is_bool($a))$a=(int)$a;if(is_bool($b))$b=(int)$b;
        $a=(string)$a;$b=(string)$b;
        if($a===$b)return true;
        return is_numeric($a)&&is_numeric($b)&&(float)$a===(float)$b&&!preg_match('/^0[0-9]/',$a)&&!preg_match('/^0[0-9]/',$b);
    }
}
