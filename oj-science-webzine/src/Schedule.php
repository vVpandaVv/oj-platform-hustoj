<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;
use DateTimeImmutable as Time;
use DateTimeZone;

final class Schedule
{
    public static function slots(int $after, int $until): array
    {
        if ($until <= $after) return [];
        $zone=new DateTimeZone('Asia/Seoul');
        $local=(new Time('@'.$until))->setTimezone($zone);
        $start=(new Time('@'.max($after,$until-14*86400)))->setTimezone($zone)->setTime(0,0);
        $out=[];
        for($day=$start;$day<=$local;$day=$day->modify('+1 day')){
            $prev=$day->modify('first day of previous month')->format('Y-m');
            $monthly=match((int)$day->format('j')){
                2=>[['close',18,0]],3=>[['assemble',18,0]],4=>[['review',8,0],['review_reminder',18,0]],5=>[['publish',8,0]],default=>[]};
            $regular=in_array((int)$day->format('N'),[1,3,5],true)?[['collect',7,30],['draft',8,0]]:[];
            foreach([[$regular,$day->format('Y-m')],[$monthly,$prev]] as [$series,$issue]){
                foreach($series as [$kind,$hour,$min]){
                    $stamp=$day->setTime($hour,$min)->getTimestamp();
                    if($stamp>$after&&$stamp<=$until)$out[]=['id'=>$kind.':'.$issue.':'.$stamp,'kind'=>$kind,'issue'=>$issue,'at'=>$stamp];
                }
            }
        }
        usort($out,static fn($a,$b)=>[$a['at'],$a['id']]<=>[$b['at'],$b['id']]);
        return $out;
    }
}
