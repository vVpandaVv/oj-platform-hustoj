<?php
declare(strict_types=1);
namespace EduGames\Games;
/** Legacy IDs remain registered for historical reports, never for new scored play. */
final class Experience_Separation {
    public const MOVED=['outlier-detection','missing-values','data-visualization','data-extraction','data-structure-lab','ai-classifier-lab'];
    public static function moved(string $id): bool {return in_array($id,self::MOVED,true);}
    public static function catalog(array $all): array {return array_filter($all,static fn($d)=>!self::moved((string)$d['id'])&&$d['id']!=='character-code');}
    public static function notice(string $id): string {
        return '<section class="edu-games-experience-moved"><p>게임에서 제외된 활동입니다. 기존 기록은 보존됩니다.</p></section>';
    }
}
