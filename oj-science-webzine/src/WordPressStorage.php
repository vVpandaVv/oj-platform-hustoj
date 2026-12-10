<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;

/** Versioned bridge persistence reuses the site's wpdb connection and credentials. */
final class WordPressStorage
{
    public static function callbacks():array
    {
        return ['database'=>Installer::database(...),'locked'=>self::locked(...),'job'=>self::job(...),
            'receipt'=>self::receipt(...),'start_receipt'=>self::startReceipt(...),'finish_receipt'=>self::finishReceipt(...)];
    }
    public static function locked(callable $operation):mixed
    {
        $db=Installer::database();$db->assertReady();
        $name='ojwz_'.substr(hash('sha256',$db->prefix().'|'.(defined('DB_NAME')?DB_NAME:'')),0,56);
        $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);
        if((string)$q->fetchColumn()!=='1')throw new DomainException('editorial_job_busy');
        try{return $db->pinned($operation);}finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}
    }
    public static function job(string $issue):array
    {
        Issue::month($issue);$q=Installer::database()->prepare('SELECT payload FROM webzine_job_inputs WHERE issue=?');$q->execute([$issue]);
        $raw=$q->fetchColumn();
        if(!is_string($raw)||strlen($raw)>32768)throw new DomainException('editorial_job_input_unavailable');
        $job=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($job))throw new DomainException('editorial_job_input_invalid');
        return ['payload'=>$job,'digest'=>hash('sha256',$raw)];
    }
    public static function importJob(string $issue,string $file):array
    {
        Issue::month($issue);$raw=self::readFile($file,32768);$job=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($job))throw new DomainException('editorial_job_input_invalid');
        return self::locked(static function()use($issue,$raw):array{
            $q=Installer::database()->prepare('INSERT INTO webzine_job_inputs(issue,payload,created) VALUES (?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),created=VALUES(created)');
            $q->execute([$issue,$raw,time()]);return ['issue'=>$issue,'digest'=>hash('sha256',$raw)];
        });
    }
    public static function receipt(string $key):?array
    {
        self::key($key);$q=Installer::database()->prepare('SELECT state,payload FROM webzine_job_receipts WHERE receipt=?');$q->execute([$key]);$row=$q->fetch();
        if($row===false)return null;
        if($row['state']!=='ready')return ['status'=>'started'];
        $data=json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR);
        if(!is_array($data)||!is_int($data['revision']??null)||!is_string($data['hash']??null))throw new DomainException('editorial_outcome_uncertain');
        return $data;
    }
    public static function startReceipt(string $key):void
    {
        self::key($key);$q=Installer::database()->prepare('INSERT INTO webzine_job_receipts(receipt,state,payload,created) VALUES (?,?,?,?)');
        try{$q->execute([$key,'started','{"status":"started"}',time()]);}
        catch(\Throwable $e){if(Database::isConflict($e))throw new DomainException('editorial_outcome_uncertain');throw $e;}
    }
    public static function finishReceipt(string $key,array $result):void
    {
        self::key($key);
        if(!is_int($result['revision']??null)||!is_string($result['hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$result['hash']))throw new DomainException('editorial_outcome_uncertain');
        $q=Installer::database()->prepare('UPDATE webzine_job_receipts SET state=?,payload=? WHERE receipt=? AND state=?');
        $q->execute(['ready',json_encode($result,JSON_THROW_ON_ERROR),$key,'started']);
        if($q->rowCount()!==1)throw new DomainException('editorial_outcome_uncertain');
    }
    private static function key(string $key):void{if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new DomainException('invalid_receipt');}
    public static function readFile(string $file,int $limit):string
    {
        if(!is_file($file)||is_link($file))throw new DomainException('import_file_unavailable');
        $raw=file_get_contents($file,false,null,0,$limit+1);
        if(!is_string($raw)||strlen($raw)>$limit||!mb_check_encoding($raw,'UTF-8'))throw new DomainException('import_file_invalid');
        return $raw;
    }
}
