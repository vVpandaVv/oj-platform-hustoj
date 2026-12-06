<?php
declare(strict_types=1);
namespace EduGames\Games\Modules\Typing_Rhythm;
final class Typing_Rhythm_Module implements \EduGames\Games\Contracts\Game_Module {
    public function id(): string {return 'typing-rhythm';}
    public function definition(): array {
        return ['id'=>$this->id(),'title'=>'키비트(keybeat)','category'=>'coding-skills','description'=>'음악에 맞춰 영문·한글 자판을 연주하세요.','status'=>'playable','statusLabel'=>'플레이 가능','shortcode'=>'typing_rhythm','block'=>'edu-games/typing-rhythm','rules'=>[]];
    }
}
