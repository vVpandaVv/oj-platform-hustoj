<?php
declare(strict_types=1);
namespace EduGames\Multiplayer;

/** Keep one immutable problem catalog; store only each racer's mutable differences. */
final class Vault_State {
    public static function compact(array $s): array {
        if(($s['config']['vaultFormat']??'shared')!=='race'||empty($s['vaultTemplate'])||!empty($s['vaultPacked']))return $s;
        foreach($s['boards'] as &$b)foreach($b['vaults'] as $i=>&$v){$base=$s['vaultTemplate'][$i];$delta=[];foreach($v as $key=>$value)if(!array_key_exists($key,$base)||$value!==$base[$key])$delta[$key]=$value;$v=$delta;}unset($v,$b);
        $s['vaultPacked']=true;return $s;
    }
    public static function expand(array $s): array {
        if(empty($s['vaultPacked']))return $s;
        foreach($s['boards'] as &$b)foreach($b['vaults'] as $i=>&$v)$v=array_replace($s['vaultTemplate'][$i],$v);unset($v,$b,$s['vaultPacked']);return $s;
    }
    public static function decorate(array $v): array {
        if(($v['config']['vaultFormat']??'shared')!=='race'||$v['status']==='lobby')return $v;
        foreach($v['teams'] as &$t){foreach($v['players'] as $p)if($p['team']===$t['team']){$t['name']=$p['name'];break;}$t['opened']=($t['pairs']??0)-($t['occupied']??0);}unset($t);
        return $v;
    }
    public static function result(array $summary,array $boards): array {
        if(($summary['config']['vaultFormat']??'shared')!=='race')return $summary;
        foreach($summary['teams'] as &$t){$b=$boards[$t['team']];$t['opened']=$b['stageCorrect'];$t['completed']=$b['stageCorrect']===$b['pairs'];$t['elapsedMs']=max(0,($b['clearedAt']??$summary['finishedAt'])-$summary['startedAt']);foreach($summary['players'] as $p)if($p['team']===$t['team']){$t['name']=$p['name'];break;}}unset($t);
        usort($summary['teams'],static fn($a,$b)=>($b['completed']<=>$a['completed'])?:($b['opened']<=>$a['opened'])?:($a['elapsedMs']<=>$b['elapsedMs'])?:($a['wrong']<=>$b['wrong'])?:($b['score']<=>$a['score']));
        $rank=0;$last=null;foreach($summary['teams'] as $i=>&$t){$key=[$t['completed'],$t['opened'],$t['elapsedMs'],$t['wrong'],$t['score']];if($key!==$last)$rank=$i+1;$t['rank']=$rank;$last=$key;}unset($t);return $summary;
    }
}
