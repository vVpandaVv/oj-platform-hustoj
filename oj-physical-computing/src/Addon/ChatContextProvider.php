<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextProviderV1, AddonChatContextQueryV1, AddonChatContextV1};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use OjPhysicalComputing\Application\Repository;
use OjPhysicalComputing\Domain\ExerciseSchema;
use OjPhysicalComputing\Core\Plugin;

final class ChatContextProvider implements AddonChatContextProviderV1
{
    public function __construct(private readonly ?Repository $records = null) {}

    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1
    {
        if (!function_exists('user_can') || (!\OjPhysicalComputing\Support\PlatformAccess::canConfigure($query->actorUserId())
            && !user_can($query->actorUserId(),AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn'))
            && !user_can($query->actorUserId(),AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach')))
            || !in_array($query->pageKey(),['addon.oj_physical_computing.learn','addon.oj_physical_computing.teacher'],true)) { return null; }
        if ($query->resourceType() === 'catalog' && $query->pageKey() === 'addon.oj_physical_computing.learn') {
            $before = filter_var($query->resourceId(), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
            if ($before === false) { return null; }
            $titles = [];
            foreach (Plugin::lessons()->publicExercises($before, 20)['items'] as $row) { $titles[] = '#'.$row['id'].' '.$row['title']; }
            $text = implode("\n", $titles) ?: '이 페이지에는 공개 문제가 없습니다.';
            return new AddonChatContextV1('catalog',$query->resourceId(),'피지컬컴퓨팅 공개 문제 목록',hash('sha256',$text),
                [['label'=>'현재 페이지의 공개 문제','kind'=>'text','content'=>$text]]);
        }
        if ($query->resourceType()!=='exercise' || preg_match('/^[1-9][0-9]*$/D',$query->resourceId())!==1) { return null; }
        $id=filter_var($query->resourceId(),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) { return null; }
        // Queue workers may have no logged-in WordPress session. Check the query actor explicitly.
        $raw=($this->records??Plugin::repository())->exercise($id);
        if ($raw===null || $raw['status']!=='published' || ($raw['audience']['mode']??'')!=='site') { return null; }
        $exercise=ExerciseSchema::normalize($raw)+['revision'=>$raw['revision']];
        $sections=[['label'=>'보드','kind'=>'text','content'=>$exercise['board']??'microbit']];
        if ($exercise['description']!=='') { $sections[]=['label'=>'문제 설명','kind'=>'text','content'=>$exercise['description']]; }
        $connections=['connections'=>$exercise['connections'],'i2cDevices'=>$exercise['i2cDevices']??[]];
        $sections[]=['label'=>'공개 연결 정보','kind'=>'text','content'=>json_encode($connections,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
        foreach (['main.ts','sketch.ino','main.py'] as $file) {
            $source=$exercise['starterProject']['files'][$file]??'';
            if (is_string($source) && $source!=='') { $sections[]=['label'=>'공개 시작 코드 '.$file,'kind'=>'code','content'=>$source]; }
        }
        $visible=array_values(array_filter($exercise['scenarios'],static fn(array $scenario):bool=>($scenario['visible']??false)===true));
        if ($visible!==[]) { $sections[]=['label'=>'공개 예시의 기대 동작 (실제 실행 결과 아님)','kind'=>'text','content'=>json_encode($visible,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]; }
        return new AddonChatContextV1('exercise',$query->resourceId(),$exercise['title'],(string)$exercise['revision'],$sections);
    }
}
