<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;
final class Render
{
    public const ROOT='/oj-addons/oj-science-webzine';
    private static function e(string $v):string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    public static function issue(array $published, ?callable $routePath=null): string
    {
        $issue=self::e($published['issue']);
        $cards=Issue::cards($published);
        $html='<section class="ojwz"><header class="ojwz-cover"><div><p class="ojwz-eyebrow">월간 정보과학 · '.$issue.'호</p><h1>이달의 발견</h1><p>새로운 기술을 만나고, 그 안의 원리를 읽어요.</p></div><span class="ojwz-badge">기사 '.count($cards).'개</span></header><div class="ojwz-grid">';
        foreach($cards as $card){
            $url=self::url($published['issue'],$card['slug'],$routePath);
            $html.='<article class="ojwz-card'.($card['kind']==='cover'?' ojwz-card-lead':'').'"><figure class="ojwz-thumb">'.self::art($card['thumbnail']['alt'],$card['thumbnail']['template']).'</figure><div class="ojwz-card-copy"><p class="ojwz-meta">'.self::e($card['category']).' <span aria-hidden="true">·</span> 읽는 시간 '.$card['read_minutes'].'분</p><h2><a href="'.self::e($url).'">'.self::e($card['title']).'</a></h2><p>'.self::e($card['summary']).'</p><a class="ojwz-text-link" href="'.self::e($url).'" aria-label="'.self::e($card['title']).' 읽기">기사 읽기 <span aria-hidden="true">→</span></a></div></article>';
        }
        return $html.'</div></section>';
    }
    private static function url(string $key,?string $slug,?callable $routePath): string
    {
        $route=$slug===null?'issue':'article';
        $params=['issue_key'=>$key];
        if($slug!==null)$params['article_slug']=$slug;
        return $routePath!==null?$routePath('addon.oj_science_webzine.'.$route,$params)
            :self::ROOT.'/issues/'.rawurlencode($key).($slug===null?'':'/articles/'.rawurlencode($slug));
    }
    public static function art(string $alt,string $template='process'): string
    {
        $shapes=match($template){
            'comparison'=>'<path d="M120 16v78M32 46h56M152 46h56M32 68h36M152 68h46"/><rect x="20" y="26" width="80" height="60" rx="4"/><rect x="140" y="26" width="80" height="60" rx="4"/>',
            'timeline'=>'<path d="M28 74h184M50 74V38M120 74V24M190 74V46"/><circle cx="50" cy="38" r="8"/><circle cx="120" cy="24" r="8"/><circle cx="190" cy="46" r="8"/>',
            default=>'<path d="M56 55h36m56 0h36m-102-6 10 6-10 6m92-12 10 6-10 6"/><rect x="14" y="34" width="42" height="42" rx="4"/><rect x="98" y="34" width="42" height="42" rx="4"/><rect x="182" y="34" width="42" height="42" rx="4"/>'
        };
        return '<svg viewBox="0 0 240 110" role="img" aria-label="'.self::e($alt).'" fill="none" stroke="currentColor" stroke-width="2">'.$shapes.'</svg>';
    }
    public static function article(array $published,string $slug,?callable $routePath=null): ?string
    {
        $a=Issue::detail($published,$slug);
        if($a===null)return null;
        $base=self::e(self::url($published['issue'],null,$routePath));
        $html='<article class="ojwz ojwz-read"><nav class="ojwz-toolbar" aria-label="기사 위치"><a class="ojwz-text-link" href="'.$base.'">← 이 호의 목차</a><span class="ojwz-meta">'.self::e($published['issue']).'호</span></nav><header class="ojwz-article-heading"><p class="ojwz-eyebrow">'.self::e($a['category']).'</p><h1>'.self::e($a['title']).'</h1><p class="ojwz-deck">'.self::e($a['summary']).'</p></header><div class="ojwz-prose">';
        foreach($a['sections'] as $s)$html.='<section><h2>'.self::e($s['heading']).'</h2><p>'.nl2br(self::e($s['body'])).'</p></section>';
        $html.='</div><figure class="ojwz-visual">'.self::art($a['visual']['alt'],$a['visual']['template']).'<ol>';
        foreach($a['visual']['labels'] as $s)$html.='<li>'.self::e($s).'</li>';
        $html.='</ol><figcaption>'.self::e($a['visual']['alt']).'</figcaption></figure><section class="ojwz-sources"><h2>이 기사의 출처</h2><ul>';
        foreach($a['sources'] as $s)$html.='<li><a rel="noreferrer" href="'.self::e($s['url']).'">'.self::e($s['title']).'</a></li>';
        $html.='</ul></section><nav class="ojwz-articles" aria-label="같은 호 기사">';
        foreach(['previous'=>'← 이전 기사','next'=>'다음 기사 →'] as $k=>$label){
            if($a[$k]!==null)$html.='<a href="'.self::e(self::url($published['issue'],$a[$k],$routePath)).'">'.$label.'</a>';
        }
        return $html.'</nav></article>';
    }
}
