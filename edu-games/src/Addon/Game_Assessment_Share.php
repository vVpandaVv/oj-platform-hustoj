<?php
declare(strict_types=1);
namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeTemplateV1;
use EduGames\Games\Game_Visibility;
use EduGames\Games\Help_Catalog;
use EduGames\Learning\Catalog;
use EduGames\Support\Capabilities;
use DomainException;

final class Game_Assessment_Share
{
    public static function host():?AddonPracticeTemplateV1
    {
        if(!class_exists(AddonPracticeTemplateV1::class))return null;
        return new AddonPracticeTemplateV1('edu-games','/oj-addons/edu-games/games',EDU_GAMES_PATH.'assets',
            static fn(int $actor):bool=>Capabilities::can_manage(),self::sources(...),self::snapshot(...),self::validate(...));
    }

    public static function sources(int $actor):array
    {
        $closed=Game_Visibility::workspace_closed_ids($actor);
        if($closed===null)throw new DomainException('게임 공개 범위를 확인할 수 없습니다.');
        $result=[];
        foreach(Oj_Platform_Registration::game_material_catalog() as $id=>$game){
            if($game['status']==='playable' && !in_array($id,$closed,true))$result['game:'.$id]=$game['title'];
        }
        return $result;
    }

    private static function content(string $id):array
    {
        $game=Oj_Platform_Registration::game_material_catalog()[$id]??null;
        if(!$game||$game['status']!=='playable')throw new DomainException('등록된 교육 게임을 확인하세요.');
        $data=['title'=>$game['title'],'game'=>$id,'rules'=>$game['rules']??[],'questions'=>Catalog::questions($id),'help'=>Help_Catalog::get($id)];
        // Asset links in the built-in rules are relative to this plugin on the receiving site.
        return json_decode(str_replace(rtrim(EDU_GAMES_URL,'/').'/', '@edu-games/',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),true,512,JSON_THROW_ON_ERROR);
    }

    public static function snapshot(int $actor,string $ref):array
    {
        if(!str_starts_with($ref,'game:'))throw new DomainException('게임 자료를 확인하세요.');
        return self::content(substr($ref,5));
    }

    public static function validate(array $state):array
    {
        if(!is_string($state['game']??null))throw new DomainException('교육 게임 이름을 확인하세요.');
        $actual=self::content($state['game']);
        if($actual!=$state)throw new DomainException('해당 게임의 문제·실행 규칙이 동일한 플러그인에서 열어 주세요.');
        return $actual;
    }

    public static function register():void
    {
        add_filter('oj_assessment_share_providers_v2',static fn(array $p):array=>self::host()?->providers($p)??$p);
        add_action('init',static function():void{
            if(class_exists(AddonPracticeTemplateV1::class)&&!post_type_exists('oj_lab_design'))
                register_post_type('oj_lab_design',['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'supports'=>[],'capability_type'=>'oj_lab_template','map_meta_cap'=>true]);
        });
    }
}

