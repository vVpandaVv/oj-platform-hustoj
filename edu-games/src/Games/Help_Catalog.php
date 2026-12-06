<?php
declare(strict_types=1);
namespace EduGames\Games;

/** Public instructions only: shared by the help dialog, REST and chat evidence. */
final class Help_Catalog {
    private static function catalog(): array {
        static $data;
        return $data ??= json_decode((string)file_get_contents(EDU_GAMES_PATH.'resources/data/game-help.json'),true,512,JSON_THROW_ON_ERROR);
    }
    public static function ids(): array {return array_keys(self::catalog()['games']);}
    public static function team_ids(): array {return array_keys(self::catalog()['teams']);}
    public static function get(string $game,bool $team=false): ?array {
        $data=self::catalog();$base=$data['games'][$game]??null;
        if(!$base||($team&&!isset($data['teams'][$game])))return null;
        return ['gameId'=>$game,'version'=>$data['version'],'mode'=>$team?'team':'solo','chatContext'=>self::selection($game,$team),'notice'=>'진행 중인 도전·경기는 도움말을 열어도 시간이 계속 흐릅니다.']+($team?array_replace($base,$data['teams'][$game]):$base);
    }
    public static function page_key(string $game,bool $team=false): string {
        if(!$team)return 'addon.edu_games.games.'.$game;
        return ['binary-conversion'=>'addon.edu_games.binary_team','device-matching'=>'addon.edu_games.device_team','cipher-vault'=>'addon.edu_games.cipher_team'][$game]??'';
    }
    public static function selection(string $game,bool $team=false): array {
        return ['provider_key'=>'addon.edu_games.chat_'.(abs(crc32($game))%4),'page_key'=>self::page_key($game,$team),'resource_type'=>'game','resource_id'=>$game];
    }
    public static function sections(array $help): array {
        $sections=[['label'=>'목표와 학습 개념','kind'=>'text','content'=>$help['goal']."\n".$help['concept']]];
        $sections[]=['label'=>'조작법','kind'=>'text','content'=>implode("\n",array_map(static fn($c)=>$c['keys'].': '.$c['action'],$help['controls']))];
        foreach(['steps'=>'진행 순서','scoring'=>'득점과 기록','ending'=>'종료 조건'] as $key=>$label)$sections[]=['label'=>$label,'kind'=>'text','content'=>implode("\n",$help[$key]).($key==='ending'?"\n".$help['notice']:'')];
        $sections[]=['label'=>'자주 막히는 상황','kind'=>'text','content'=>implode("\n",array_map(static fn($tip)=>$tip['question']."\n".$tip['answer'],$help['tips']))];
        return $sections;
    }
}
