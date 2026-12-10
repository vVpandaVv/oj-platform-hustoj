<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;
use DomainException;
use PDO;

final class Suggestions
{
    private readonly Database $db;
    public function __construct(Database|PDO $db) {$this->db=Database::adapt($db);}
    public function migrate(): void
    {
        if($this->db->isWordPress()){$this->db->installSchema();return;}
        // Scope/actor/date lock is supplied by the OJ write adapter; this repository has no HTTP access.
        $this->db->exec('CREATE TABLE IF NOT EXISTS ojwz_suggestion (receipt CHAR(32) PRIMARY KEY, scope_id BIGINT NOT NULL, actor_id BIGINT NOT NULL, issue_key CHAR(7) NOT NULL, topic_key CHAR(64) NOT NULL, topic VARCHAR(140) NOT NULL, category VARCHAR(80) NOT NULL, day_key CHAR(10) NOT NULL, created_at BIGINT NOT NULL, withdrawn INTEGER NOT NULL DEFAULT 0, UNIQUE(scope_id,actor_id,issue_key,topic_key))');
    }
    public static function classify(string $input): array
    {
        if (!mb_check_encoding($input,'UTF-8'))throw new DomainException('invalid_topic');
        $topic=trim(preg_replace('/\s+/u',' ',$input)??'');
        if(class_exists(\Normalizer::class))$topic=\Normalizer::normalize($topic,\Normalizer::FORM_KC)?:$topic;
        $topic=mb_strtolower($topic,'UTF-8');
        if(mb_strlen($topic)<2||mb_strlen($topic)>70||!preg_match('/^[\p{L}\p{N} ()·-]+$/uD',$topic)
            ||preg_match('/[0-9]{4,}|(?:학번|전화번호|연락처|실명)/u',$topic))throw new DomainException('invalid_topic');
        $canonical=match($topic){'인간형 로봇','인간형로봇','humanoid'=>'휴머노이드',default=>$topic};
        return [hash('sha256',$canonical),$canonical];
    }
    public function submit(int $scope,int $actor,string $issue,string $topic,string $category,bool $privacy,int $now): array
    {
        Issue::month($issue);
        if($scope<0||$actor<1||!$privacy||!in_array($category,['AI·데이터','컴퓨터·프로그래밍','정보보호·디지털 시민성','로봇·컴퓨팅 과학','기타'],true))throw new DomainException('invalid_suggestion');
        [$key,$canonical]=self::classify($topic);
        $day=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Asia/Seoul'))->format('Y-m-d');
        $find=$this->db->prepare('SELECT receipt,withdrawn FROM ojwz_suggestion WHERE scope_id=? AND actor_id=? AND issue_key=? AND topic_key=?');
        $find->execute([$scope,$actor,$issue,$key]);
        if($prior=$find->fetch(PDO::FETCH_ASSOC))return ['id'=>$prior['receipt'],'duplicate'=>true,'status'=>$prior['withdrawn']?'withdrawn':'received'];
        foreach([['day_key',$day,3],['issue_key',$issue,6]] as [$col,$value,$limit]){
            $q=$this->db->prepare("SELECT COUNT(*) FROM ojwz_suggestion WHERE scope_id=? AND actor_id=? AND $col=?");
            $q->execute([$scope,$actor,$value]);
            if((int)$q->fetchColumn()>=$limit)throw new DomainException('suggestion_limit');
        }
        $id=bin2hex(random_bytes(16));
        $q=$this->db->prepare('INSERT INTO ojwz_suggestion(receipt,scope_id,actor_id,issue_key,topic_key,topic,category,day_key,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
        $q->execute([$id,$scope,$actor,$issue,$key,$canonical,$category,$day,$now]);
        return ['id'=>$id,'duplicate'=>false,'status'=>'received'];
    }
    public function withdraw(int $scope,int $actor,string $receipt): bool
    {
        $q=$this->db->prepare('UPDATE ojwz_suggestion SET withdrawn=1 WHERE scope_id=? AND actor_id=? AND receipt=? AND withdrawn=0');
        $q->execute([$scope,$actor,$receipt]);return $q->rowCount()===1;
    }
    public function topics(int $scope,string $issue): array
    {
        $q=$this->db->prepare('SELECT topic_key, MIN(topic) AS topic FROM ojwz_suggestion WHERE scope_id=? AND issue_key=? AND withdrawn=0 GROUP BY topic_key ORDER BY topic_key');
        $q->execute([$scope,$issue]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
