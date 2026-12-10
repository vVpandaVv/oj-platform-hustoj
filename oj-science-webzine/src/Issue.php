<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DateTimeImmutable as Time;
use DateTimeZone;
use DomainException;

final class Issue
{
    public const CHECKS = ['sources','facts','privacy','readability'];
    public const TEMPLATES = ['process','comparison','timeline'];
    public static function month(string $key): Time
    {
        if (!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $key)) throw new DomainException('invalid_issue');
        return new Time($key . '-01 00:00', new DateTimeZone('Asia/Seoul'));
    }

    public static function due(string $key): int
    {
        return self::month($key)->modify('first day of next month')->modify('+4 days')->setTime(8, 0)->getTimestamp();
    }

    private static function plain(mixed $text, int $max, int $min = 1): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) throw new DomainException('invalid_text');
        $s = trim($text);
        $n = mb_strlen($s, 'UTF-8');
        if ($n < $min || $n > $max || preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $s)) throw new DomainException('invalid_text');
        return $s;
    }

    public static function revision(string $key, array $articles, array $sources, int $created, bool $singleArticle=false): array
    {
        self::month($key);
        $counts = ['cover'=>0,'brief'=>0,'student'=>0];
        $seen = []; $slugs = []; $ids = []; $normalized = [];
        foreach ($articles as $item) {
            $kind = $item['kind'] ?? '';
            if (!is_string($kind) || !isset($counts[$kind])) throw new DomainException('invalid_kind');
            $counts[$kind]++;
            $articleId = $item['id'] ?? '';
            $slug = $item['slug'] ?? '';
            $event = $item['event_key'] ?? '';
            if (!is_string($articleId) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $articleId) || isset($ids[$articleId])
                || !is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $slug) || isset($slugs[$slug])
                || !is_string($event) || trim($event) === '' || strlen($event)>160 || isset($seen[$event])) throw new DomainException('duplicate_or_invalid_article');
            $seen[$event] = $ids[$articleId] = $slugs[$slug] = true;
            $date = $item['event_date'] ?? null;
            if ($kind === 'student' ? $date !== null : !self::inMonth($date,$key)) throw new DomainException('invalid_event_month');
            $sections = $item['sections'] ?? [];
            if (!is_array($sections) || !array_is_list($sections) || count($sections) < 2 || count($sections) > 6 || ($kind === 'student' && count($sections) !== 3)) throw new DomainException('invalid_sections');
            $sourceIds = []; $cleanSections = []; $chars=0;
            foreach ($sections as $section) {
                $refs = $section['source_ids'] ?? [];
                if (!is_array($refs) || !array_is_list($refs) || $refs === [] || count($refs)>5) throw new DomainException('missing_evidence');
                foreach ($refs as $id) {
                    if (!is_string($id) || !isset($sources[$id])) throw new DomainException('unknown_evidence');
                    $sourceIds[$id] = true;
                }
                $body = self::plain($section['body'] ?? null, 650);
                $chars+=mb_strlen($body);
                $cleanSections[]=['heading'=>self::plain($section['heading'] ?? null,60),'body'=>$body,'source_ids'=>array_values(array_unique($refs))];
            }
            [$min,$max] = match($kind) {'cover'=>[450,650],'brief'=>[180,300],default=>[350,550]};
            if ($chars<$min || $chars>$max) throw new DomainException('invalid_body_length');
            $visual = $item['visual'] ?? [];
            $labels=$visual['labels'] ?? [];
            if (!in_array($visual['template'] ?? null, self::TEMPLATES, true) || !is_array($labels) || !array_is_list($labels) || count($labels) < 2 || count($labels)>4) throw new DomainException('invalid_visual');
            $links=[];
            foreach (array_keys($sourceIds) as $id) {
                $src=$sources[$id];
                $url=$src['url'] ?? '';
                $parts=is_string($url)?parse_url($url):false;
                if (!$parts || ($parts['scheme']??null)!=='https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || !filter_var($url,FILTER_VALIDATE_URL)) throw new DomainException('invalid_evidence_url');
                $digest=$src['digest'] ?? '';
                if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest)) throw new DomainException('invalid_evidence_hash');
                $links[]=['id'=>$id,'url'=>$url,'title'=>self::plain($src['title']??null,180),'digest'=>$digest];
            }
            $normalized[]=['id'=>$articleId,'slug'=>$slug,'kind'=>$kind,'date'=>$date,'title'=>self::plain($item['title']??null,42),'summary'=>self::plain($item['summary']??null,90),
                'category'=>self::plain($item['category']??null,40),'sections'=>$cleanSections,'sources'=>$links,
                'visual'=>['template'=>$visual['template'],'labels'=>array_map(fn($s)=>self::plain($s,32),$labels),'alt'=>self::plain($visual['alt']??null,150)]];
        }
        if ($singleArticle ? array_sum($counts)!==1
            : ($counts['cover']!==1 || $counts['brief']<1 || $counts['brief']>2 || $counts['student']>2)) throw new DomainException('invalid_issue_mix');
        $order=['cover'=>0,'brief'=>1,'student'=>2];
        usort($normalized,fn($a,$b)=>$order[$a['kind']]<=>$order[$b['kind']]);
        $hash = hash('sha256',json_encode([$key,$normalized],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return ['issue'=>$key,'hash'=>$hash,'created'=>$created,'articles'=>$normalized];
    }

    private static function inMonth(mixed $date, string $key): bool
    {
        if ($date === $key) return true;
        if (!is_string($date) || !preg_match('/^'.preg_quote($key,'/').'-([0-9]{2})$/D',$date,$m)) return false;
        return checkdate((int)substr($key,5),(int)$m[1],(int)substr($key,0,4));
    }

    public static function cards(array $published): array
    {
        return array_map(static function(array $article): array {
            $card=array_intersect_key($article,array_flip(['slug','kind','date','title','summary','category']));
            $card['thumbnail']=['template'=>$article['visual']['template'],'alt'=>$article['visual']['alt']];
            $card['read_minutes']=max(1,(int)ceil(array_sum(array_map(fn($p)=>mb_strlen($p['body']),$article['sections']))/250));
            return $card;
        },$published['articles']);
    }

    public static function detail(array $published, string $slug): ?array
    {
        foreach($published['articles'] as $i=>$article){
            if($article['slug']!==$slug)continue;
            $article['previous']=$published['articles'][$i-1]['slug']??null;
            $article['next']=$published['articles'][$i+1]['slug']??null;
            return $article;
        }
        return null;
    }
}
