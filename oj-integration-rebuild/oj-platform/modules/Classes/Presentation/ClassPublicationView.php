<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

/** The student's only input is the explicitly selected immutable workflow publication. */
final class ClassPublicationView
{
    private static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function render(?array $snapshot):string
    {
        if(!$snapshot){return '<p>아직 공개된 평가 결과가 없습니다.</p>';}
        $html='<article class="ojp-report-sheet">';
        if(isset($snapshot['score'])){$html.='<section><h3>공개 점수</h3><p><strong>'.self::e($snapshot['score']['total']).' / '.self::e($snapshot['score']['maximum']).'점</strong></p></section>';}
        if(isset($snapshot['rubric'])){$html.='<section><h3>공개 루브릭</h3><dl>';foreach($snapshot['rubric'] as $item){$html.='<dt>'.self::e($item['title']??$item['id']).'</dt><dd>'.self::e($item['score']??'미채점').' / '.self::e($item['maximum']).'<p>'.nl2br(self::e($item['evidence']??'')).'</p></dd>';}$html.='</dl></section>';}
        foreach(['feedback'=>'피드백','note'=>'특기사항','report'=>'보고서'] as $kind=>$title){if(isset($snapshot[$kind]['body'])){$html.='<section><h3>'.$title.'</h3><p>'.nl2br(self::e($snapshot[$kind]['body'])).'</p></section>';}}
        return $html.'<footer>공개일 '.self::e($snapshot['at']??'').'</footer></article>';
    }
}
