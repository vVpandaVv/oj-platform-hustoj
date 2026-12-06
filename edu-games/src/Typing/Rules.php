<?php
declare(strict_types=1);
namespace EduGames\Typing;

final class Rules {
    public const VERSION = 'typing-verified-v5';
    public const SPACE_VERSION = 'typing-verified-v4';
    public const PREVIOUS_VERSION = 'typing-verified-v3';
    public const LEGACY_VERSION = 'typing-verified-v2';
    public static function supports(string $version): bool {return in_array($version,array(self::VERSION,self::SPACE_VERSION,self::PREVIOUS_VERSION,self::LEGACY_VERSION),true);}
    public static function client_supports(string $client,string $policy): bool {
        return $client===self::VERSION||$client===$policy||($policy===self::LEGACY_VERSION)||($client===self::SPACE_VERSION&&$policy===self::PREVIOUS_VERSION);
    }
    public static function chars(string $text): array {return preg_split('//u',str_replace(array("\r\n","\r"),"\n",$text),-1,PREG_SPLIT_NO_EMPTY) ?: array();}
    public static function code_count(string $text): int {return count(self::chars((string)preg_replace('/\s/u','',$text)));}
    public static function valid_count(string $text,string $version): int {return self::corrected($version)?count(self::chars($text)):self::code_count($text);}
    public static function corrected(string $version): bool {return $version===self::VERSION||$version===self::SPACE_VERSION;}
    /** Only matched code on this reference line unlocks its matched whitespace. */
    public static function weighted(array $target,array $input): int {
        $total=0;$code=0;$spaces=0;$hits=0;$blanks=0;$length=count($input);
        foreach($target as $i=>$c){
            $same=($input[$i]??null)===$c;
            if($c==="\n"){
                if($code)$total+=$hits+min($blanks,intdiv($hits*$spaces,$code))+($same&&$hits>0?1:0);
                if($i>=$length)return $total;
                $code=$spaces=$hits=$blanks=0;
            }elseif(preg_match('/[\p{Z}\x{0009}-\x{000D}\x{0085}\x{FEFF}]/u',$c)){
                $spaces++;if($same)$blanks++;
            }else{$code++;if($same)$hits++;}
        }
        return $total+($code?$hits+min($blanks,intdiv($hits*$spaces,$code)):0);
    }
    public static function create(array $samples,int $seconds,float $threshold,float $now,string $version=self::VERSION,string $lineEnding='enter'): array {
        if(!$samples||!in_array($seconds,array(60,180,300,600),true)||$threshold<70||$threshold>100||!self::supports($version)||!in_array($lineEnding,array('enter','space-enter'),true))throw new \InvalidArgumentException('검정 설정을 확인하세요.');
        foreach($samples as &$sample)$sample['content']=implode('',self::chars($sample['content']));unset($sample);
        return array('version'=>$version,'lineEnding'=>$lineEnding,'status'=>'running','samples'=>$samples,'sampleIndex'=>0,'input'=>'',
            'durationSeconds'=>$seconds,'minAccuracy'=>$threshold,'startedAt'=>$now,'deadline'=>$now+$seconds,
            'attempted'=>0,'correctAttempts'=>0,'mistakes'=>0,'insertions'=>0,'credited'=>array(),
            'completed'=>0,'completedCode'=>0,'completedCharacters'=>0,'lastAt'=>-1,'journal'=>array(),'transportGraceSeconds'=>30);
    }
    public static function transport_grace(array $s): int {return isset($s['transportGraceSeconds'])?min(30,max(2,(int)$s['transportGraceSeconds'])):2;}
    public static function incremental(array $s): bool {return ($s['storageVersion']??1)===2;}
    public static function journal_count(array $s): int {return self::incremental($s)?$s['journalCount']:count($s['journal']);}
    private static function record(array &$s,array $event): void {
        $s['journal'][]=array_intersect_key($event,array_flip(array('start','delete','text','kind','at')));
        if(self::incremental($s))$s['journalCount']++;
    }
    private static function complete(array &$s): void {
        $target=self::chars($s['samples'][$s['sampleIndex']%count($s['samples'])]['content']);$input=self::chars($s['input']);$matching=0;$valid=0;$prefix=true;
        foreach($input as $i=>$char){$same=($target[$i]??null)===$char;if($same)$matching++;else $prefix=false;if($same&&($s['version']??self::LEGACY_VERSION)!==self::VERSION&&(($s['version']??self::LEGACY_VERSION)!==self::LEGACY_VERSION||$prefix))$valid+=self::valid_count($char,$s['version']??self::LEGACY_VERSION);}
        $s['completedMatchingCharacters']=($s['completedMatchingCharacters']??$s['completedCharacters'])+$matching;
        $s['completed']++;$s['completedCode']+=(($s['version']??self::LEGACY_VERSION)===self::VERSION?self::weighted($target,$input):$valid);$s['completedCharacters']+=count($input);$s['sampleIndex']++;$s['input']='';$s['credited']=array();
    }
    public static function apply(array $s,array $events,float $now,bool $finish=false,?callable $completedInput=null): array {
        if($s['status']!=='running')throw new \InvalidArgumentException('이미 종료된 검정입니다.');
        if(!array_is_list($events)||count($events)>400)throw new \InvalidArgumentException('입력 묶음의 크기를 확인하세요.');
        // The counter spans the run; the transient journal holds only this batch.
        if(self::incremental($s))$s['journal']=array();
        // A short transport grace accepts the final in-flight batch, never events after the exam clock.
        if($now>$s['deadline']+self::transport_grace($s)){$s['lateBatch']=!empty($events);if($events)$s['verificationIssue']='late_batch';$s['status']='finished';return $s;}
        if($finish&&$now<$s['deadline'])throw new \InvalidArgumentException('제한시간이 끝나면 검정 결과가 확정됩니다.');
        foreach($events as $e){
            if(!is_array($e)||!is_int($e['start']??null)||!is_int($e['delete']??null)||!is_int($e['at']??null)
                ||!is_string($e['text']??null)||!in_array($e['kind']??null,array('type','tab','delete','linebreak','advance'),true))throw new \InvalidArgumentException('입력 이력 형식이 올바르지 않습니다.');
            if($e['at']<$s['lastAt']||$e['at']<0||$e['at']>$s['durationSeconds']*1000||$e['at']>($now-$s['startedAt']+1)*1000)throw new \InvalidArgumentException('입력 시간 순서를 확인하세요.');
            if(($now-$s['startedAt'])*1000-$e['at']>8000)$s['verificationIssue']='stale_batch';
            $input=self::chars($s['input']);$text=self::chars($e['text']);$n=count($text);
            $target=self::chars($s['samples'][$s['sampleIndex']%count($s['samples'])]['content']);
            if($e['kind']==='advance'){
                if($e['start']!==count($input)||$e['start']<count($target)||$e['delete']!==0||$e['text']!==''||self::journal_count($s)>=30000)throw new \InvalidArgumentException('코드 끝까지 입력한 뒤 다음 코드로 이동하세요.');
                if($completedInput)$completedInput($s['input']);
                self::complete($s);$s['lastAt']=$e['at'];self::record($s,$e);continue;
            }
            if($e['start']<0||$e['delete']<0||$e['start']+$e['delete']>count($input)||$n>32||(!$n&&!$e['delete'])
                ||($e['kind']==='tab'&&$e['text']!=='    ')||($e['kind']==='delete'&&$n)
                ||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$e['text']))throw new \InvalidArgumentException('허용되지 않은 편집입니다.');
            if($e['kind']==='linebreak'&&(($s['lineEnding']??'enter')!=='space-enter'||$e['text']!=="\n"||$e['delete']!==0||($target[$e['start']]??null)!=="\n"))throw new \InvalidArgumentException('줄 끝 입력 설정을 확인하세요.');
            foreach($text as $i=>$char){
                $pos=$e['start']+$i;
                if(($target[$pos]??null)===$char){
                    // Repeating already-correct positions must not wash prior mistakes out of accuracy.
                    if(empty($s['credited'][$pos])){$s['credited'][$pos]=true;$s['correctAttempts']++;$s['attempted']++;}
                }else{$s['mistakes']++;$s['attempted']++;}
            }
            array_splice($input,$e['start'],$e['delete'],$text);$s['input']=implode('',$input);
            if(count($input)>count($target)+4096)throw new \InvalidArgumentException('현재 예제의 입력 길이를 초과했습니다.');
            $s['insertions']+=$n;$s['lastAt']=$e['at'];
            if($s['insertions']>max(80,($now-$s['startedAt']+1)*80)||self::journal_count($s)>=30000)throw new \InvalidArgumentException('입력 이력의 양을 확인하세요.');
            self::record($s,$e);
            if($input===$target){
                if($completedInput)$completedInput($s['input']);
                self::complete($s);
            }
        }
        if($finish)$s['status']='finished';
        return $s;
    }
    public static function metrics(array $s,float $now): array {
        $target=self::chars($s['samples'][$s['sampleIndex']%count($s['samples'])]['content']);$input=self::chars($s['input']);
        $prefix='';$matching=0;$matchedCode=0;$continuous=true;
        foreach($input as $i=>$char){$same=($target[$i]??null)===$char;if($same){$matching++;if(($s['version']??self::LEGACY_VERSION)!==self::VERSION)$matchedCode+=self::valid_count($char,$s['version']??self::LEGACY_VERSION);}if(!$same)$continuous=false;if($continuous)$prefix.=$char;}
        $valid=$s['completedCode']+(($s['version']??self::LEGACY_VERSION)===self::VERSION?self::weighted($target,$input):(($s['version']??self::LEGACY_VERSION)===self::LEGACY_VERSION?self::code_count($prefix):$matchedCode));
        $accuracy=$s['attempted']?100*$s['correctAttempts']/$s['attempted']:0;
        $length=$s['completedCharacters']+count($input);
        $final=$length?100*(($s['completedMatchingCharacters']??$s['completedCharacters'])+$matching)/$length:0;
        $current=self::corrected($s['version']??self::LEGACY_VERSION);
        if($current)$accuracy=$length?$final:100;
        $mistakes=$current?$length-(($s['completedMatchingCharacters']??$s['completedCharacters'])+$matching):$s['mistakes'];
        $seconds=$s['status']==='finished'?$s['durationSeconds']:max(1,min($s['durationSeconds'],$now-$s['startedAt']));
        $cpm=round($valid*60/$seconds,1);$qualified=$valid>0&&$accuracy>=$s['minAccuracy']&&empty($s['verificationIssue']);
        return array('effectiveCpm'=>$cpm,'inputAccuracy'=>round($accuracy,2),'finalAccuracy'=>round($final,2),
            'validCharacters'=>$valid,'mistakes'=>$mistakes,'historicalMistakes'=>$s['mistakes'],'attempted'=>$s['attempted'],'correctAttempts'=>$s['correctAttempts'],
            'samplesCompleted'=>$s['completed'],'qualified'=>$qualified,'verificationIssue'=>$s['verificationIssue']??null,'score'=>$qualified?(int)round($cpm*10):0,
            'durationSeconds'=>$s['durationSeconds'],'remaining'=>round(max(0,$s['deadline']-$now),2));
    }
    public static function view(array $s,float $now): array {
        return array('version'=>$s['version'],'lineEnding'=>$s['lineEnding']??'enter','status'=>$s['status'],'samples'=>$s['samples'],'sampleIndex'=>$s['sampleIndex'],
            'input'=>$s['input'],'credited'=>$s['credited'],'completedCode'=>$s['completedCode'],'completedCharacters'=>$s['completedCharacters'],
            'completedMatchingCharacters'=>$s['completedMatchingCharacters']??$s['completedCharacters'],
            'lastAt'=>$s['lastAt'],'minAccuracy'=>$s['minAccuracy'],'metrics'=>self::metrics($s,$now),'lateBatch'=>$s['lateBatch']??false);
    }
}
