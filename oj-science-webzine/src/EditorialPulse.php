<?php
declare(strict_types=1);

namespace CodingPanda\ScienceWebzine;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;

/** Private, append-only evidence snapshots and month-in-progress drafts. Never publishes. */
final class EditorialPulse
{

    private readonly Database $db;
    public function __construct(Database|PDO $db) {$this->db=Database::adapt($db);}

    private function schema():void
    {
        if($this->db->isWordPress()){$this->db->installSchema();return;}
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_feed_items (
            school INTEGER NOT NULL, issue TEXT NOT NULL, event TEXT NOT NULL,
            digest TEXT NOT NULL, observed INTEGER NOT NULL, payload TEXT NOT NULL,
            PRIMARY KEY(school,issue,event,digest))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_pulse_slots (
            school INTEGER NOT NULL, slot TEXT NOT NULL, state TEXT NOT NULL, reason TEXT NOT NULL,
            attempts INTEGER NOT NULL, touched INTEGER NOT NULL, PRIMARY KEY(school,slot))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_working_drafts (
            school INTEGER NOT NULL, issue TEXT NOT NULL, digest TEXT NOT NULL, state TEXT NOT NULL,
            created INTEGER NOT NULL, payload TEXT NOT NULL, PRIMARY KEY(school,issue,digest))');
    }

    public function tick(int $school,int $now,callable $download,callable $compose):array
    {
        if($school<0)throw new DomainException('invalid_school_scope');
        $this->schema();
        $slots=array_filter(Schedule::slots($now-6*3600,$now),
            static fn(array $row):bool=>in_array($row['kind'],['collect','draft'],true));
        $report=[];
        $collected=true;
        foreach($slots as $row){
            $previous=$this->run('SELECT state,attempts,touched FROM webzine_pulse_slots WHERE school=? AND slot=?',[$school,$row['id']])->fetch(PDO::FETCH_ASSOC);
            if(($previous['state']??null)==='done')continue;
            if($previous&&((int)$previous['attempts']>=3||$now-(int)$previous['touched']<900)){
                if($row['kind']==='collect')$collected=false;
                continue;
            }
            if($row['kind']==='draft'&&!$collected){$report['draft']='waiting_for_feed';continue;}
            if($row['kind']==='draft'&&(new FeedCatalog($this->db))->selection($school)===[])continue;
            $attempts=(int)($previous['attempts']??0)+1;
            $status='done';
            try{
                $reason=$row['kind']==='collect'
                    ? $this->collect($school,$row['issue'],$now,$download)
                    : $this->draft($school,$row['issue'],$now,$compose);
            }catch(DomainException $e){
                if($row['kind']==='collect')$collected=false;
                $status='blocked';$reason=match($e->getMessage()){
                    'feed_http_failed','invalid_feed','rejected_feed','draft_outcome_uncertain','draft_ai_failed',
                    'no_month_evidence','insufficient_issue_evidence'=>$e->getMessage(),default=>'editorial_step_failed'};
            }
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ?' ON DUPLICATE KEY UPDATE state=VALUES(state),reason=VALUES(reason),attempts=VALUES(attempts),touched=VALUES(touched)'
                :' ON CONFLICT(school,slot) DO UPDATE SET state=excluded.state,reason=excluded.reason,attempts=excluded.attempts,touched=excluded.touched';
            $this->run('INSERT INTO webzine_pulse_slots (school,slot,state,reason,attempts,touched) VALUES (?,?,?,?,?,?)'.$suffix,
                [$school,$row['id'],$status,$reason,$attempts,$now]);
            $report[$row['kind']]=$reason;
        }
        return $report;
    }

    private function collect(int $school,string $issue,int $now,callable $download):string
    {
        $nowLocal=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Seoul'));
        if($nowLocal->format('Y-m')!==$issue)throw new DomainException('no_month_evidence');
        $prefs=new FeedCatalog($this->db);$selection=$prefs->selection($school);$catalog=FeedCatalog::all();
        if($selection===[])return 'saved_0_paused';
        $n=0;$success=0;
        foreach($selection as $id){
            [, , ,$url,$hosts]=$catalog[$id];
            try{
                $xml=$download($url);
                if(!is_string($xml))throw new DomainException('feed_http_failed');
                $parsed=Feed::parse($xml,$hosts,true);
            }catch(DomainException){
                $prefs->record($school,$id,$now,'error',0);continue;
            }
            $this->db->beginTransaction();$accepted=0;
            try{
                foreach($parsed as $item){
                    $published=new DateTimeImmutable($item['published']);
                    $local=$published->setTimezone($nowLocal->getTimezone());
                    if($published>$nowLocal||$local->format('Y-m')!==$issue||$item['excerpt']==='')continue;
                    if(!preg_match('/인공지능|소프트웨어|디지털|데이터|컴퓨팅|정보과학|정보\s*보호|코딩|보안|로봇|반도체|알고리즘|양자|위성|(?<![a-z])(?:AI|GPS|robot(?:ics|s)?|software|cyber\w*|programming|comput\w+|semiconductor\w*|algorithm\w*|quantum|data|satellite\w*|artificial intelligence|machine learning)(?![a-z])/iu',$item['title'].' '.$item['excerpt']))continue;
                    $item['source']=$id;
                    $event=hash('sha256',$item['url']);
                    $payload=json_encode($item,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                    $insert=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
                    $n+=$this->run($insert.' INTO webzine_feed_items (school,issue,event,digest,observed,payload) VALUES (?,?,?,?,?,?)',
                        [$school,$issue,$event,hash('sha256',$payload),$now,$payload])->rowCount();
                    ++$accepted;
                }
                $this->db->commit();
            }catch(Throwable $e){$this->db->rollBack();throw $e;}
            $prefs->record($school,$id,$now,$accepted>0?'ok':'empty',$accepted);
            ++$success;
        }
        if($success===0)throw new DomainException('feed_http_failed');
        return 'saved_'.$n.($success<count($selection)?'_partial':'');
    }

    private function draft(int $school,string $issue,int $now,callable $compose):string
    {
        $order=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'id':'rowid';
        $rows=$this->run('SELECT f.event,f.payload FROM webzine_feed_items f WHERE f.school=? AND f.issue=?
            AND f.'.$order.'=(SELECT MAX(v.'.$order.') FROM webzine_feed_items v WHERE v.school=f.school AND v.issue=f.issue AND v.event=f.event)',
            [$school,$issue])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row)$row['decoded']=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
        unset($row);
        // Stored feed timestamps are normalized UTC ISO strings. Sorting here
        // keeps the same published/event order without a database JSON dialect.
        usort($rows,static fn(array $a,array $b):int=>strcmp((string)($b['decoded']['published']??''),(string)($a['decoded']['published']??''))
            ?:strcmp($a['event'],$b['event']));
        $rows=array_slice($rows,0,60);
        $job=['sources'=>[],'articles'=>[]];$seen=[];$buckets=[];
        foreach($rows as $row){
            $item=$row['decoded'];
            $titleKey=mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u','',$item['title']),'UTF-8');
            if($titleKey===''||isset($seen[$titleKey]))continue;
            $seen[$titleKey]=true;
            $source=$item['source']??'msit';
            $buckets[$source][]=[$row['event'],$item];
        }
        $choices=[];
        while($buckets!==[]&&count($choices)<3){
            foreach($buckets as $name=>&$bucket){
                $choices[]=array_shift($bucket);
                if($bucket===[])unset($buckets[$name]);
                if(count($choices)===3)break;
            }
            unset($bucket);
        }
        foreach($choices as [$event,$item]){
            $id=self::sourceId($event,$item);
            $job['sources'][$id]=array_intersect_key($item,array_flip(['title','url','excerpt']));
            $job['articles'][]=['id'=>$id,'kind'=>count($job['articles'])===0?'cover':'brief','category'=>'정보과학',
                'event_date'=>$issue,'source_ids'=>[$id]];
            if(count($job['articles'])===3)break;
        }
        if(count($job['articles'])<2)throw new DomainException('insufficient_issue_evidence');
        $digest=hash('sha256',json_encode($job,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $existing=$this->run('SELECT state FROM webzine_working_drafts WHERE school=? AND issue=? AND digest=?',[$school,$issue,$digest])->fetchColumn();
        if($existing==='ready')return 'already_saved';
        if($existing!==false)throw new DomainException('draft_outcome_uncertain');
        // Mark before inference; no automatic respend if the process stops after the provider accepts.
        $this->run('INSERT INTO webzine_working_drafts (school,issue,digest,state,created,payload) VALUES (?,?,?,?,?,?)',[$school,$issue,$digest,'started',$now,'']);
        try{
            $result=$compose($issue,$job,$now);
            if(!is_array($result)||($result['issue']??null)!==$issue||!is_array($result['articles']??null))throw new DomainException('invalid_draft');
            $json=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $this->run('UPDATE webzine_working_drafts SET state=?,payload=? WHERE school=? AND issue=? AND digest=?',
                ['ready',$json,$school,$issue,$digest]);
        }catch(Throwable){throw new DomainException('draft_ai_failed');}
        return 'draft_saved';
    }

    public static function sourceId(string $event,array $item):string
    {
        return (($item['source']??'msit')==='msit'?'msit-':'rss-').substr($event,0,24);
    }

    private function run(string $sql,array $params):DatabaseStatement
    {
        $query=$this->db->prepare($sql);$query->execute($params);return $query;
    }
}
