<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;
use PDO;

final class Issues
{
    private readonly Database $db;

    public function __construct(Database|PDO $db)
    {
        $this->db=Database::adapt($db);
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    }
    public function migrate(): void
    {
        if($this->db->isWordPress()){$this->db->installSchema();return;}
        $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB':'';
        $this->db->exec('CREATE TABLE IF NOT EXISTS ojwz_issue_state (scope_id BIGINT NOT NULL, issue_key VARCHAR(7) NOT NULL, token BIGINT NOT NULL, state_json TEXT NOT NULL, PRIMARY KEY(scope_id,issue_key))'.$suffix);
        $this->db->exec('CREATE TABLE IF NOT EXISTS ojwz_issue_revision (scope_id BIGINT NOT NULL, issue_key VARCHAR(7) NOT NULL, rev INTEGER NOT NULL, digest CHAR(64) NOT NULL, revision_json TEXT NOT NULL, PRIMARY KEY(scope_id,issue_key,rev))'.$suffix);
    }
    private static function init(string $issue): array
    {
        return ['current'=>0,'approval'=>null,'review'=>null,'published'=>null,'due'=>Issue::due($issue),'status'=>'collecting'];
    }
    private function state(int $scope,string $key): array
    {
        Issue::month($key);
        if($scope<0)throw new DomainException('invalid_scope');
        $q=$this->db->prepare('SELECT token,state_json FROM ojwz_issue_state WHERE scope_id=? AND issue_key=?');
        $q->execute([$scope,$key]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row===false?[-1,self::init($key)]:[(int)$row['token'],json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR)];
    }
    private function change(int $scope,string $key,callable $fn): mixed
    {
        $ownTransaction=!$this->db->inTransaction();
        if($ownTransaction)$this->db->beginTransaction();
        try {
            [$token,$state]=$this->state($scope,$key);
            [$new,$result]=$fn($state);
            if($new!==$state){
                $data=json_encode($new,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if($token<0){
                    $q=$this->db->prepare('INSERT INTO ojwz_issue_state(scope_id,issue_key,token,state_json) VALUES (?,?,0,?)');
                    $q->execute([$scope,$key,$data]);
                }else{
                    $q=$this->db->prepare('UPDATE ojwz_issue_state SET token=token+1,state_json=? WHERE scope_id=? AND issue_key=? AND token=?');
                    $q->execute([$data,$scope,$key,$token]);
                    if($q->rowCount()!==1)throw new DomainException('stale_state');
                }
            }
            if($ownTransaction)$this->db->commit();
            return $result;
        }catch(\Throwable $e){
            if($ownTransaction&&$this->db->inTransaction())$this->db->rollBack();
            if (Database::isConflict($e))throw new DomainException('stale_state',0,$e);
            throw $e;
        }
    }
    private function get(int $scope,string $key,int $rev): ?array
    {
        $q=$this->db->prepare('SELECT revision_json FROM ojwz_issue_revision WHERE scope_id=? AND issue_key=? AND rev=?');
        $q->execute([$scope,$key,$rev]);$value=$q->fetchColumn();
        return $value===false?null:json_decode($value,true,64,JSON_THROW_ON_ERROR);
    }
    public function stage(int $scope,string $key,array $articles,array $sources,int $now): array
    {
        $revision=Issue::revision($key,$articles,$sources,$now);
        return $this->change($scope,$key,function(array $s)use($scope,$key,$revision):array{
            $previous=$this->get($scope,$key,$s['current']);
            if($previous!==null&&$previous['hash']===$revision['hash'])return[$s,$previous];
            if($previous!==null){
                $links=array_column($previous['articles'],'slug','id');
                foreach($revision['articles'] as $a)if(isset($links[$a['id']])&&$links[$a['id']]!==$a['slug'])throw new DomainException('slug_changed');
            }
            $rev=$s['current']+1;$new=['revision'=>$rev]+$revision;
            $q=$this->db->prepare('INSERT INTO ojwz_issue_revision(scope_id,issue_key,rev,digest,revision_json) VALUES(?,?,?,?,?)');
            $q->execute([$scope,$key,$rev,$revision['hash'],json_encode($new,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            $s['current']=$rev;$s['approval']=null;$s['review']=null;$s['status']='review_ready';
            return[$s,$new];
        });
    }
    public function completeReview(int $scope,string $key,int $rev,string $hash,int $reviewer,int $now):void
    {
        if($reviewer<=0||$now>Issue::due($key)+7*86400)throw new DomainException('review_window_closed');
        $this->change($scope,$key,function(array $s)use($scope,$key,$rev,$hash,$reviewer,$now):array{
            $row=$this->get($scope,$key,$rev);
            if($row===null||$s['current']!==$rev||!hash_equals($row['hash'],$hash))throw new DomainException('stale_revision');
            if(($s['published']['revision']??null)===$rev)throw new DomainException('already_published');
            if($s['status']==='rejected')throw new DomainException('rejected_revision_requires_change');
            if($s['approval']!==null||($s['review']['revision']??null)===$rev)return [$s,null];
            $s['review']=['revision'=>$rev,'hash'=>$hash,'reviewer'=>$reviewer,'at'=>$now];
            $s['status']='review_complete';
            return [$s,null];
        });
    }

    public function approve(int $scope,string $key,int $rev,string $hash,int $reviewer,array $checks,int $now,bool $requireCompletedReview=false): void
    {
        if($reviewer<=0||count($checks)!==count(Issue::CHECKS))throw new DomainException('review_required');
        foreach(Issue::CHECKS as $label)if(($checks[$label]??null)!==true)throw new DomainException('review_required');
        $this->change($scope,$key,function(array $s)use($scope,$key,$rev,$hash,$reviewer,$now,$requireCompletedReview):array{
            $row=$this->get($scope,$key,$rev);
            if($row===null||$s['current']!==$rev||!hash_equals($row['hash'],$hash))throw new DomainException('stale_revision');
            if(($s['published']['revision']??null)===$rev)throw new DomainException('already_published');
            if($s['status']==='rejected')throw new DomainException('rejected_revision_requires_change');
            if($requireCompletedReview&&(($s['review']['revision']??null)!==$rev
                ||!hash_equals((string)($s['review']['hash']??''),$hash)))throw new DomainException('review_not_complete');
            $due=Issue::due($key);
            if($now>$due+7*86400)throw new DomainException('review_window_closed');
            if($now>=$due) $due=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Asia/Seoul'))->modify('+1 day')->setTime(8,0)->getTimestamp();
            $s['due']=$due;$s['status']='approved';$s['approval']=['revision'=>$rev,'hash'=>$hash,'reviewer'=>$reviewer,'at'=>$now];
            return[$s,null];
        });
    }
    public function reject(int $scope,string $key,int $rev,string $hash,int $reviewer,int $now):void
    {
        if($reviewer<1||$now>Issue::due($key)+7*86400)throw new DomainException('review_window_closed');
        $this->change($scope,$key,function(array $s)use($scope,$key,$rev,$hash,$reviewer,$now):array{
            $row=$this->get($scope,$key,$rev);
            if($row===null||$s['current']!==$rev||!hash_equals($row['hash'],$hash))throw new DomainException('stale_revision');
            if(($s['published']['revision']??null)===$rev)throw new DomainException('already_published');
            $s['status']='rejected';$s['approval']=null;$s['review']=null;
            $s['last_rejection']=['revision'=>$rev,'reviewer'=>$reviewer,'at'=>$now];
            return [$s,null];
        });
    }

    // Only the system job calls this. Verified hashes must be returned by the trusted source verifier.
    public function publish(int $scope,string $key,int $now,int $checkedAt,array $verified): ?array
    {
        return $this->change($scope,$key,function(array $s)use($scope,$key,$now,$checkedAt,$verified):array{
            if($now<$s['due'] || ($s['published']['revision']??null)===$s['current'])return[$s,null];
            $approval=$s['approval'];$row=$this->get($scope,$key,$s['current']);
            if($approval===null||$row===null||$approval['revision']!==$s['current']||!hash_equals($approval['hash'],$row['hash'])
                ||$checkedAt>$now||$now-$checkedAt>86400){
                $s['status']='held';return[$s,null];
            }
            foreach($row['articles'] as $a)foreach($a['sources'] as $src){
                $digest=$verified[$src['id']]??null;
                if(!is_string($digest)||!hash_equals($src['digest'],$digest)){
                    $s['status']='held';$s['approval']=null;return[$s,null];
                }
            }
            $s['published']=['revision'=>$s['current'],'at'=>$now];$s['status']='published';
            return[$s,$s['published']];
        });
    }
    public function editorial(int $scope,string $key): array
    {
        [, $s]=$this->state($scope,$key);
        return $s+['revision'=>$this->get($scope,$key,$s['current'])];
    }
    public function latest(int $scope): ?array
    {
        $q=$this->db->prepare('SELECT issue_key FROM ojwz_issue_state WHERE scope_id=? ORDER BY issue_key DESC');
        $q->execute([$scope]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $key){
            $result=$this->published($scope,$key);
            if($result!==null)return $result;
        }
        return null;
    }
    public function published(int $scope,string $key): ?array
    {
        [, $s]=$this->state($scope,$key);
        return $s['published']===null?null:$this->get($scope,$key,$s['published']['revision']);
    }
}
