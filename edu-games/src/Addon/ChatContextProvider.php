<?php
declare(strict_types=1);
namespace EduGames\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1,AddonChatContextQueryV1,AddonChatContextV1};
use EduGames\Games\Game_Visibility;
use EduGames\Games\Help_Catalog;

final class ChatContextProvider implements AddonChatContextProviderV1
{
    public function context(AddonChatContextQueryV1 $query):?AddonChatContextV1
    {
        $id=$query->resourceId();
        if($query->resourceType()!=='game'||!in_array($id,Help_Catalog::ids(),true)||!Game_Visibility::is_open($id))return null;
        $team=$query->pageKey()===Help_Catalog::page_key($id,true)&&in_array($id,Help_Catalog::team_ids(),true);
        if(!$team&&$query->pageKey()!==Help_Catalog::page_key($id))return null;
        $game=function_exists('edu_games_registry')?\edu_games_registry()->all(false)[$id]??null:null;
        if(!is_array($game)||($game['status']??'')!=='playable')return null;
        $help=Help_Catalog::get($id,$team);if(!$help)return null;
        $sections=Help_Catalog::sections($help);
        $sections[]=['label'=>'안내 범위와 제한','kind'=>'text','content'=>'이 자료는 현재 화면의 '.($team?'팀전':'개인전·연습').' 조작법·진행·득점·종료 조건입니다. 개인전과 팀전의 점수·종료 규칙을 혼합하지 마세요. 현재 게임판·진행 중 경기·숨겨진 정답·문제은행·학생 기록은 연결되지 않았습니다. 정답을 보았다고 말하거나 경기 상태·점수를 추측하지 마세요. 학급 평가 배정과 실제 저장 여부도 확인할 수 없으므로 필요한 경우 담당 교사 또는 결과 화면 확인을 안내하세요.'];
        return new AddonChatContextV1('game',$id,$help['title'],$help['version'].'-'.$help['mode'],$sections);
    }
}
