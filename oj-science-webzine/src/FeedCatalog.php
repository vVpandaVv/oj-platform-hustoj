<?php
declare(strict_types=1);

namespace CodingPanda\ScienceWebzine;

use DomainException;
use PDO;

final class FeedCatalog
{
    public const LIMIT=8;
    public const DEFAULTS=['etnews','mods','mit','ieee','nasa'];
    public const LABELS=['ok'=>'수집 확인','empty'=>'이번 달 대상 없음','error'=>'수집 실패'];

    public static function all():array
    {
        return [
            'msit'=>['과학기술정보통신부','국내','과학기술 정책·연구','https://www.msit.go.kr/user/rss/rss.do?bbsSeqNo=94',['www.msit.go.kr','msit.go.kr'],'https://msit.go.kr/contents/cont.do?mId=173&mPid=147&sCode=user'],
            'etnews'=>['전자신문','국내','국내 IT 산업·제품','https://rss.etnews.com/Section901.xml',['www.etnews.com'],'https://www.etnews.com/'],
            'bloter'=>['블로터','국내','국내 IT·서비스','https://cdn.bloter.net/rss/gns_allArticle.xml',['www.bloter.net'],'https://www.bloter.net/'],
            'zdnet'=>['ZDNet Korea','국내','IT·인공지능·로봇','https://feeds.feedburner.com/zdkorea',['zdnet.co.kr','www.zdnet.co.kr'],'https://zdnet.co.kr/'],
            'mods'=>['국가데이터처','국내','공공데이터·통계','https://mods.go.kr/board.es?mid=a10301010000&bid=a103010100&act=rss',['mods.go.kr'],'https://mods.go.kr/menu.es?mid=a10707000000'],
            'mois'=>['행정안전부','국내','디지털 정부·공공 서비스','https://www.mois.go.kr/gpms/view/jsp/rss/rss.jsp?ctxCd=1012',['www.mois.go.kr'],'https://mois.go.kr/frt/sub/a08/rss/screen.do'],
            'koreanet'=>['Korea.net','국내','한국 과학·정책 (영문)','https://www.korea.net/koreanet/rss/news/2',['www.korea.net'],'https://www.korea.net/Others/Subscribe-to-Koreanet/RSS-Service'],
            'mit'=>['MIT News','해외','대학 AI 연구','https://news.mit.edu/rss/topic/artificial-intelligence2',['news.mit.edu'],'https://news.mit.edu/topic/artificial-intelligence2'],
            'ieee'=>['IEEE Spectrum','해외','로봇·공학·컴퓨팅','https://spectrum.ieee.org/customfeeds/feed/all-topics/rss',['spectrum.ieee.org'],'https://spectrum.ieee.org/'],
            'nasa'=>['NASA 기술 소식','해외','위성·우주 통신·컴퓨팅','https://www.nasa.gov/technology/feed/',['www.nasa.gov','science.nasa.gov'],'https://www.nasa.gov/rss-feeds/'],
            'nist'=>['NIST','해외','기술 표준·디지털 보안','https://www.nist.gov/news-events/news/rss.xml',['www.nist.gov'],'https://www.nist.gov/coo/nist-rss-feeds'],
            'ars'=>['Ars Technica AI','해외','AI 산업·정책','https://arstechnica.com/ai/feed/',['arstechnica.com'],'https://arstechnica.com/rss-feeds/'],
            'mittr'=>['MIT Technology Review','해외','기술 해설·사회적 영향','https://www.technologyreview.com/feed/',['www.technologyreview.com'],'https://www.technologyreview.com/'],
            'bbc'=>['BBC Technology','해외','디지털 생활·기술 뉴스','https://feeds.bbci.co.uk/news/technology/rss.xml',['www.bbc.co.uk','www.bbc.com'],'https://www.bbc.co.uk/news/technology'],
            'sci'=>['ScienceDaily Technology','해외','과학기술 연구 동향','https://www.sciencedaily.com/rss/top/technology.xml',['www.sciencedaily.com'],'https://www.sciencedaily.com/newsfeeds.htm'],
            'deepmind'=>['Google DeepMind','해외','AI 연구·기업 발표','https://deepmind.google/blog/rss.xml',['deepmind.google'],'https://deepmind.google/blog/'],
            'openai'=>['OpenAI 소식','해외','AI 연구·기업 발표','https://openai.com/news/rss.xml',['openai.com'],'https://openai.com/news/'],
        ];
    }

    private readonly Database $db;
    public function __construct(Database|PDO $db) {$this->db=Database::adapt($db);}

    private function migrate():void
    {
        if($this->db->isWordPress()){$this->db->installSchema();return;}
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_feed_preferences (school INTEGER PRIMARY KEY, choices TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS webzine_feed_health (school INTEGER NOT NULL, source TEXT NOT NULL,
            checked INTEGER NOT NULL, status TEXT NOT NULL, items INTEGER NOT NULL, PRIMARY KEY(school,source))');
    }

    public function selection(int $school):array
    {
        $this->migrate();$q=$this->db->prepare('SELECT choices FROM webzine_feed_preferences WHERE school=?');
        $q->execute([$school]);$raw=$q->fetchColumn();
        if($raw===false)return self::DEFAULTS;
        $ids=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($ids))return [];
        return array_values(array_intersect(array_keys(self::all()),$ids));
    }

    public function save(int $school,mixed $ids):void
    {
        if($school<0||!is_array($ids)||!array_is_list($ids)||count($ids)>self::LIMIT)throw new DomainException('invalid_feed_selection');
        $catalog=self::all();$selected=[];
        foreach($ids as $id){
            if(!is_string($id)||!isset($catalog[$id])||isset($selected[$id]))throw new DomainException('invalid_feed_selection');
            $selected[$id]=true;
        }
        $this->migrate();
        $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?' ON DUPLICATE KEY UPDATE choices=VALUES(choices)'
            :' ON CONFLICT(school) DO UPDATE SET choices=excluded.choices';
        $q=$this->db->prepare('INSERT INTO webzine_feed_preferences (school,choices) VALUES (?,?)'.$suffix);
        $q->execute([$school,json_encode(array_keys($selected),JSON_THROW_ON_ERROR)]);
    }

    public function record(int $school,string $id,int $at,string $status,int $items):void
    {
        $this->migrate();
        $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?' ON DUPLICATE KEY UPDATE checked=VALUES(checked),status=VALUES(status),items=VALUES(items)'
            :' ON CONFLICT(school,source) DO UPDATE SET checked=excluded.checked,status=excluded.status,items=excluded.items';
        $q=$this->db->prepare('INSERT INTO webzine_feed_health (school,source,checked,status,items) VALUES (?,?,?,?,?)'.$suffix);
        $q->execute([$school,$id,$at,$status,$items]);
    }

    public function health(int $school):array
    {
        $this->migrate();$q=$this->db->prepare('SELECT source,checked,status,items FROM webzine_feed_health WHERE school=?');
        $q->execute([$school]);return $q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    }
}
