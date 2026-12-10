<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;

/** School-scoped editorial workflow. Only the scheduled command may call release(). */
final class Workflow
{
    public const CATEGORIES=['AI·데이터','컴퓨터·프로그래밍','정보보호·디지털 시민성','로봇·컴퓨팅 과학','기타'];
    private const ROBOT='public-humanoid';
    private const ROBOT_LINK='https://www.nasa.gov/technology/r5/';

    private readonly Database $db;
    public function __construct(Database|PDO $db,private readonly Issues $issues,private readonly Suggestions $suggestions){$this->db=Database::adapt($db);}

    public function feedCatalog():FeedCatalog
    {
        return new FeedCatalog($this->db);
    }

    public function migrate():void
    {
        if($this->db->isWordPress()){$this->db->installSchema();return;}
        $this->suggestions->migrate();
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_month_jobs (
            school INTEGER NOT NULL, issue TEXT NOT NULL, kind TEXT NOT NULL,
            ran_at INTEGER NOT NULL, PRIMARY KEY(school,issue,kind))');
    }

    public static function local(int $now):DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Seoul'));
    }

    public static function cutoff(string $issue):int
    {
        return Issue::month($issue)->modify('first day of next month')->modify('+1 day')->setTime(18,0)->getTimestamp();
    }

    public static function intake(int $now):string
    {
        $month=self::local($now);$prior=$month->modify('first day of previous month')->format('Y-m');
        return $now<self::cutoff($prior)?$prior:$month->format('Y-m');
    }

    public function suggest(int $school,int $actor,string $topic,string $category,bool $privacy,int $now):void
    {
        $this->suggestions->submit($school,$actor,self::intake($now),$topic,$category,$privacy,$now);
    }

    public function own(int $school,int $actor,int $now):array
    {
        $q=$this->db->prepare('SELECT receipt,topic,issue_key FROM ojwz_suggestion WHERE scope_id=? AND actor_id=? AND withdrawn=0 AND issue_key>=? ORDER BY created_at DESC LIMIT 12');
        $q->execute([$school,$actor,self::local($now)->modify('first day of previous month')->format('Y-m')]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function withdraw(int $school,int $actor,string $receipt,int $now):void
    {
        $this->db->beginTransaction();
        try{
            $this->applyWithdrawal($school,$actor,$receipt,$now);
            $this->db->commit();
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
    }

    private function applyWithdrawal(int $school,int $actor,string $receipt,int $now):void
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$receipt))throw new DomainException('unknown_suggestion');
        $q=$this->db->prepare('SELECT issue_key,topic_key FROM ojwz_suggestion WHERE scope_id=? AND actor_id=? AND receipt=? AND withdrawn=0');
        $q->execute([$school,$actor,$receipt]);$match=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$match)throw new DomainException('unknown_suggestion');
        $key=$match['issue_key'];
        $this->suggestions->withdraw($school,$actor,$receipt);
        $active=$this->suggestions->topics($school,$key);
        if(in_array($match['topic_key'],array_column($active,'topic_key'),true)||$this->issues->published($school,$key)!==null)return;
        $revision=$this->issues->editorial($school,$key)['revision'];
        if($revision===null)return;
        $filtered=array_values(array_filter($revision['articles'],static fn(array $a):bool=>$a['id']!=='student-'.substr($match['topic_key'],0,24)));
        if($filtered!==$revision['articles'])$this->stage($school,$key,$filtered,$now);
    }

    public function editorial(int $school,string $issue):array{return $this->issues->editorial($school,$issue);}
    public function approve(int $school,string $issue,int $rev,string $hash,int $actor,array $checks,int $now):void
    {
        $this->issues->approve($school,$issue,$rev,$hash,$actor,$checks,$now,true);
    }

    public function completeReview(int $school,string $issue,int $rev,string $hash,int $actor,int $now):void
    {
        $this->issues->completeReview($school,$issue,$rev,$hash,$actor,$now);
    }
    public function reject(int $school,string $issue,int $rev,string $hash,int $actor,int $now):void
    {
        $this->issues->reject($school,$issue,$rev,$hash,$actor,$now);
    }

    private function editable(int $school,string $key,int $rev,string $hash,string $id,int $now):array
    {
        $state=$this->issues->editorial($school,$key);$row=$state['revision'];
        if($row===null||$row['revision']!==$rev||!hash_equals($row['hash'],$hash))throw new DomainException('stale_revision');
        if(($state['published']['revision']??null)===$rev)throw new DomainException('already_published');
        if($now>Issue::due($key)+7*86400)throw new DomainException('review_window_closed');
        foreach($row['articles'] as $index=>$article)if($article['id']===$id)return [$row['articles'],$index];
        throw new DomainException('unknown_article');
    }

    public function edit(int $school,string $key,int $rev,string $hash,string $id,int $now,callable $input):void
    {
        [$items,$index]=$this->editable($school,$key,$rev,$hash,$id,$now);
        $current=$items[$index];
        $current['title']=$input('title',256);
        $current['summary']=$input('summary',512);
        foreach($current['sections'] as $i=>&$section){
            $section['heading']=$input('heading_'.$i,400);
            $section['body']=$input('body_'.$i,3000);
        }
        unset($section);
        $items[$index]=$current;
        $this->stage($school,$key,$items,$now);
    }

    public function rewrite(int $school,string $key,int $rev,string $hash,string $id,int $now,string $feedback,callable $write):void
    {
        [$items,$index]=$this->editable($school,$key,$rev,$hash,$id,$now);
        $feedback=trim($feedback);
        if(!mb_check_encoding($feedback,'UTF-8')||mb_strlen($feedback)>220||mb_strlen($feedback)<2
            ||preg_match('/[<>&@]|https?:|[0-9]{4,}|학번|실명|전화번호|연락처|주소|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/iu',$feedback))
            throw new DomainException('invalid_feedback');
        $article=$items[$index];
        $known=$this->feeds($school,$key)+[self::ROBOT=>self::publicRobot()];$sources=[];
        $digests=$this->digests($school,$key);
        foreach($article['sources'] as $source){
            $src=$source['id'];
            if(!isset($known[$src],$digests[$src])||!hash_equals($source['digest'],$digests[$src]))throw new DomainException('rewrite_evidence_missing');
            $sources[$src]=array_intersect_key($known[$src],array_flip(['url','title','excerpt']));
        }
        $prefix='rewrite:'.$rev.':'.substr(hash('sha256',$id),0,20).':';
        $request=$prefix.hash('sha256',$feedback);
        if($this->done($school,$key,$request))throw new DomainException('rewrite_already_attempted');
        $q=$this->db->prepare('SELECT COUNT(*) FROM webzine_month_jobs WHERE school=? AND issue=? AND kind LIKE ?');
        $q->execute([$school,$key,$prefix.'%']);$count=(int)$q->fetchColumn();$q->closeCursor();
        if($count>=2)throw new DomainException('rewrite_limit');
        $job=['sources'=>$sources,'article'=>['id'=>$id,'kind'=>$article['kind'],'category'=>$article['category'],
            'event_date'=>$article['date'],'source_ids'=>array_keys($sources)]];
        $this->mark($school,$key,$request,$now);
        $updated=$write($school,$key,$job,$feedback);
        if(!is_array($updated))throw new DomainException('invalid_rewrite');
        foreach($updated['sections']??[] as $section){
            foreach($section['source_ids']??[] as $ref)
                if(!is_string($ref)||!isset($sources[$ref]))throw new DomainException('invalid_rewrite');
        }
        // Do not accept a model-controlled slug, identity, category, or evidence list.
        foreach(['title','summary','sections','visual'] as $field)$article[$field]=$updated[$field]??null;
        $items[$index]=$article;
        $this->stage($school,$key,$items,$now);
    }

    public function monthTick(int $school,int $now,callable $studentDraft):array
    {
        $local=self::local($now);$key=$local->modify('first day of previous month')->format('Y-m');
        $result=[];
        $day=(int)$local->format('j');
        if($day>=3&&$day<=4&&$now>=self::cutoff($key)+86400&&!$this->done($school,$key,'assemble')){
            $state=$this->issues->editorial($school,$key);
            if($state['revision']!==null){
                $this->mark($school,$key,'assemble',$now);$result['assemble']='existing_review_preserved';
            }else{
                $base=$this->archive($school,$key);
                if($base===null){$result['assemble']='held_no_evidence';}
                else{
                    $articles=$base['articles'];
                    foreach($this->suggestions->topics($school,$key) as $topic){
                        $job=$this->topicJob($school,$key,$topic);
                        if($job===null)continue;
                        // Persist before inference; a failed or uncertain optional article does not block the issue.
                        $once=$job['article']['id'];
                        if($this->done($school,$key,$once))continue;
                        $this->mark($school,$key,$once,$now);
                        try{$articles[]=$studentDraft($key,$job,$now);}
                        catch(\Throwable){$result['student']='held_needs_evidence_or_ai';}
                        if(count($articles)>=count($base['articles'])+2)break;
                    }
                    $this->stage($school,$key,$articles,$now);
                    $this->mark($school,$key,'assemble',$now);$result['assemble']='review_ready';
                }
            }
        }
        if($day>=4&&$day<=5&&(int)$local->format('G')>=8&&!$this->done($school,$key,'review')){
            $state=$this->issues->editorial($school,$key);
            if($state['revision']!==null){$this->mark($school,$key,'review',$now);$result['review']='review_available';}
        }
        if($day>=5&&$day<=13){
            $status=$this->release($school,$key,$now);
            if($status!==null)$result['publish']=$status;
        }
        return $result?:['month'=>'no_due_slot'];
    }

    private function release(int $school,string $key,int $now):?string
    {
        $state=$this->issues->editorial($school,$key);$row=$state['revision'];
        if($row===null||$now<$state['due']||($state['published']['revision']??null)===$row['revision'])return null;
        if($state['approval']===null)return 'held_no_approval';
        $digests=$this->digests($school,$key);
        // A withdrawal made between review and release may never publish the removed topic.
        $active=array_map(static fn(string $topic):string=>'student-'.substr($topic,0,24),array_column($this->suggestions->topics($school,$key),'topic_key'));
        foreach($row['articles'] as $a){
            if($a['kind']==='student'&&!in_array($a['id'],$active,true))return 'held_withdrawn_topic';
        }
        return $this->issues->publish($school,$key,$now,$now,$digests)===null?'held_evidence_changed':'published';
    }

    private function done(int $school,string $key,string $kind):bool
    {
        $q=$this->db->prepare('SELECT 1 FROM webzine_month_jobs WHERE school=? AND issue=? AND kind=?');$q->execute([$school,$key,$kind]);return $q->fetchColumn()!==false;
    }
    private function mark(int $school,string $key,string $kind,int $now):void
    {
        $insert=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
        $q=$this->db->prepare($insert.' INTO webzine_month_jobs (school,issue,kind,ran_at) VALUES (?,?,?,?)');$q->execute([$school,$key,$kind,$now]);
    }
    private function exists(string $table):bool
    {
        return $this->db->tableExists($table);
    }
    private function archive(int $school,string $key):?array
    {
        if(!$this->exists('webzine_working_drafts'))return null;
        $q=$this->db->prepare("SELECT payload FROM webzine_working_drafts WHERE school=? AND issue=? AND state='ready' ORDER BY created DESC,digest LIMIT 1");
        $q->execute([$school,$key]);$raw=$q->fetchColumn();
        return $raw===false?null:json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    }
    private function feeds(int $school,string $key):array
    {
        if(!$this->exists('webzine_feed_items'))return [];
        $order=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'id':'rowid';
        $q=$this->db->prepare('SELECT event,payload FROM webzine_feed_items WHERE school=? AND issue=? ORDER BY '.$order.' DESC');
        $q->execute([$school,$key]);$all=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $item=json_decode($r['payload'],true,16,JSON_THROW_ON_ERROR);
            $id=EditorialPulse::sourceId($r['event'],$item);if(isset($all[$id]))continue;
            $all[$id]=$item;
        }
        return $all;
    }
    private static function publicRobot():array
    {
        return ['url'=>self::ROBOT_LINK,'title'=>'NASA Valkyrie','excerpt'=>'Valkyrie is a humanoid research robot developed at NASA Johnson Space Center. Its design has a head, torso, arms and legs. NASA describes it as a research platform, not proof that a machine thinks like a person.'];
    }
    private function topicJob(int $school,string $key,array $topic):?array
    {
        $evidence=[];
        if($topic['topic']==='휴머노이드')$evidence[self::ROBOT]=self::publicRobot();
        foreach($this->feeds($school,$key) as $id=>$item){
            if(mb_stripos($item['title'],$topic['topic'],0,'UTF-8')!==false)$evidence[$id]=array_intersect_key($item,array_flip(['title','url','excerpt']));
            if(count($evidence)>=2)break;
        }
        if($evidence===[])return null;
        return ['sources'=>$evidence,'article'=>['id'=>'student-'.substr($topic['topic_key'],0,24),'kind'=>'student','category'=>'학생 추천 주제',
            'event_date'=>null,'source_ids'=>array_keys($evidence)]];
    }
    private function digests(int $school,string $key):array
    {
        $sources=$this->feeds($school,$key)+[self::ROBOT=>self::publicRobot()];
        return array_map(static fn(array $r):string=>hash('sha256',json_encode([$r['url'],$r['title'],$r['excerpt']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),$sources);
    }
    private function stage(int $school,string $key,array $normalized,int $now):array
    {
        $sources=[];$raw=[];
        foreach($normalized as $a){
            foreach($a['sources'] as $source)$sources[$source['id']]=$source;
            $raw[]=array_intersect_key($a,array_flip(['id','slug','kind','category','title','summary','sections','visual']))
                +['event_key'=>$a['id'],'event_date'=>$a['date']];
        }
        return $this->issues->stage($school,$key,$raw,$sources,$now);
    }
}

