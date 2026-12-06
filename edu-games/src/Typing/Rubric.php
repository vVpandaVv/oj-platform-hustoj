<?php
declare(strict_types=1);
namespace EduGames\Typing;

final class Rubric {
    /** An empty list disables grading. Every configured metric starts at a zero threshold. */
    public static function normalize(mixed $criteria): array {
        if(!is_array($criteria)||!array_is_list($criteria)||count($criteria)>2)throw new \InvalidArgumentException('타이핑 평가 기준은 최대 두 개까지 설정하세요.');
        $normalized=[];$seen=[];
        foreach($criteria as $c){
            if(!is_array($c)||array_diff(array_keys($c),['metric','label','levels'])
                ||!in_array($c['metric']??null,['effectiveCpm','inputAccuracy'],true)||isset($seen[$c['metric']])
                ||!is_string($c['label']??null)||!is_array($c['levels']??null)||!array_is_list($c['levels'])||!$c['levels']||count($c['levels'])>100)
                throw new \InvalidArgumentException('평가 항목과 중복되지 않는 지표, 점수 구간을 확인하세요.');
            $label=trim(sanitize_text_field($c['label']));
            if($label===''||count(Rules::chars($label))>191)throw new \InvalidArgumentException('평가 항목 이름을 확인하세요.');
            $seen[$c['metric']]=true;$levels=[];$lastMin=-1;$lastPoints=0;
            foreach($c['levels'] as $level){
                $min=$level['min']??null;$points=$level['points']??null;
                if(!is_array($level)||array_diff(array_keys($level),['min','points'])||!(is_int($min)||is_float($min))
                    ||!is_finite((float)$min)||(!$levels&&$min!=0)||$min<=$lastMin||($c['metric']==='inputAccuracy'&&$min>100)
                    ||!is_int($points)||$points<$lastPoints||$points>4503599627370495)
                    throw new \InvalidArgumentException('최솟값은 0부터 오름차순으로, 점수는 감소하지 않는 0 이상의 정수로 입력하세요.');
                $levels[]=['min'=>$min,'points'=>$points];$lastMin=$min;$lastPoints=$points;
            }
            $normalized[]=['metric'=>$c['metric'],'label'=>$label,'levels'=>$levels];
        }
        return $normalized;
    }

    private static function verified_metrics(array $run): ?array {
        if(($run['status']??null)!=='finished')return null;
        $m=json_decode((string)($run['metrics_json']??''),true);
        if(!is_array($m)||!array_key_exists('verificationIssue',$m)||$m['verificationIssue']!==null)return null;
        foreach(['attempted','validCharacters','mistakes'] as $field)if(!is_int($m[$field]??null)||$m[$field]<0)return null;
        if(!$m['attempted']||(!$m['validCharacters']&&!$m['mistakes']))return null;
        foreach(['effectiveCpm','inputAccuracy'] as $field){
            $v=$m[$field]??null;
            if(!(is_float($v)||is_int($v))||!is_finite((float)$v)||$v<0||($field==='inputAccuracy'&&$v>100))return null;
        }
        return $m;
    }

    /** Rank one whole trial, not the best individual metric from different attempts. */
    public static function best_finished(array $runs,array $criteria): ?array {
        $best=null;$rank=null;
        foreach($runs as $r){
            if($r['status']!=='finished')continue;
            $next=[self::result($criteria,$r)['total']??-1,(int)$r['qualified'],(float)$r['effective_cpm'],(float)$r['input_accuracy'],-(int)$r['id']];
            if($rank===null||$next>$rank){$best=$r;$rank=$next;}
        }
        return $best;
    }

    public static function result(array $criteria,?array $run): ?array {
        if(!$criteria||!$run||!($metrics=self::verified_metrics($run)))return null;
        $rows=[];$total=0;$maximum=0;
        foreach($criteria as $c){
            $points=0;$max=0;
            foreach($c['levels'] as $level){
                if($metrics[$c['metric']]>=$level['min'])$points=$level['points'];
                $max=$level['points'];
            }
            $rows[]=['label'=>$c['label'],'score'=>$points,'max_score'=>$max];
            $total+=$points;$maximum+=$max;
        }
        return ['total'=>$total,'maximum'=>$maximum,'criteria'=>$rows];
    }
}
