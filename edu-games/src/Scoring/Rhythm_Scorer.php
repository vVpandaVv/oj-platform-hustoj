<?php
declare(strict_types=1);
namespace EduGames\Scoring;

final class Rhythm_Scorer {
    public static function grade(array $data): array|\WP_Error {
        $meta=$data['meta'];
        if (!in_array($meta['song']??null,['one-more-stop','gym-funk-groove','tap-tap-motif','morning-question-answer','another-way','on-the-next-beat','keep-moving'],true)
            || ($meta['level']??null)!=='normal' || !in_array($meta['row']??null,['home','upper','lower','digits'],true)
            || !in_array($meta['alphabet']??null,['en','ko'],true)) return Score_Validator::invalid();
        $chart=json_decode((string)file_get_contents(EDU_GAMES_PATH.'assets/typing/tracks/'.$meta['song'].'.json'),true);
        $units=0;
        foreach ($chart['levels']['normal'] as $note) $units+=empty($note[2])?1:2;
        $tally=$meta['tally']??null;
        if (!is_array($tally) || array_keys($tally)!==[0,1,2,3,4]) return Score_Validator::invalid();
        foreach($tally as $n) if(!is_int($n)||$n<0||$n>$units) return Score_Validator::invalid();
        if (array_sum($tally)!==$units || $data['roundsPlayed']!==$units || $data['correctCount']!==$units-$tally[4]
            || abs($data['durationSeconds']-$chart['durationMs']/1000)>1) return Score_Validator::invalid();
        $points=0;
        foreach([100,90,70,40,0] as $i=>$weight) $points+=$weight*$tally[$i];
        $data['score']=(int)round(10000*$points/$units);
        $data['accuracy']=round($points/$units,2);
        $data['meta']=array_intersect_key($meta,array_flip(['song','level','row','alphabet','tally']));
        return $data;
    }
}
