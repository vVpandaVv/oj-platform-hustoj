<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class Feed
{
    // Feed transports use pre-registered HTTPS URLs; item links are never fetched here.
    public static function parse(string $xml,array $hosts,bool $includeExcerpt=false): array
    {
        if(!mb_check_encoding($xml,'UTF-8')||str_contains($xml,chr(0))||strlen($xml)>2_000_000||preg_match('/<!\s*(DOCTYPE|ENTITY)/i',$xml))throw new DomainException('rejected_feed');
        $root=@simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);
        if($root===false||!in_array(strtolower($root->getName()),['rss','rdf','feed'],true))throw new DomainException('invalid_feed');
        $nodes=$root->xpath('//*[local-name()="item" or local-name()="entry"]')?:[];
        $out=[];
        foreach(array_slice($nodes,0,20) as $node){
            $title=self::plain((string)($node->xpath('./*[local-name()="title"]')[0]??''),180);
            $link=$node->xpath('./*[local-name()="link" and (not(@rel) or @rel="alternate")]')[0]??null;
            $url=$link===null?'':trim((string)($link['href']??$link));
            $p=parse_url($url);
            if($title===''||!$p||($p['scheme']??null)!=='https'||!isset($p['host'])||!in_array(strtolower($p['host']),$hosts,true)
                ||isset($p['user'])||isset($p['pass'])||isset($p['port'])||!filter_var($url,FILTER_VALIDATE_URL))continue;
            $d=trim((string)($node->xpath('./*[local-name()="pubDate" or local-name()="published"]')[0]??''));
            if($d===''&&!$includeExcerpt)$d=trim((string)($node->xpath('./*[local-name()="updated"]')[0]??''));
            if($d==='')continue;
            $d=preg_replace('/\s+(KST|GMT|UTC|EST|EDT)$/i', ' $1', $d)??$d;
            $d=str_ireplace([' KST',' GMT',' UTC',' EST',' EDT'],[' +0900',' +0000',' +0000',' -0500',' -0400'],$d);
            $date=false;
            foreach([DATE_RSS,DATE_ATOM,'D, j M Y H:i:s O','!YmdHi','!YmdHis','!Y-m-d H:i:s.v'] as $format){
                $parsed=DateTimeImmutable::createFromFormat($format,$d,new DateTimeZone('Asia/Seoul'));
                if($parsed!==false&&DateTimeImmutable::getLastErrors()===false){$date=$parsed;break;}
            }
            if(!$date)continue;
            $url=explode('#',$url,2)[0];
            $entry=['title'=>$title,'url'=>$url,'published'=>$date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)];
            if($includeExcerpt){
                $summary=(string)($node->xpath('./*[local-name()="description" or local-name()="summary"]')[0]??'');
                $entry['excerpt']=self::plain($summary,240);
            }
            $out[hash('sha256',$url)]=$entry;
        }
        return array_values($out);
    }

    private static function plain(string $content,int $limit):string
    {
        $decoded=html_entity_decode($content,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $stripped=strip_tags($decoded);
        $flat=preg_replace('/[<>\p{Z}\p{C}]+/u',' ',$stripped);
        return mb_substr(trim($flat??''),0,$limit,'UTF-8');
    }
}