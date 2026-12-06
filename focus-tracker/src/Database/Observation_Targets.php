<?php
declare(strict_types=1);

namespace FocusTracker\Database;

use DomainException;
use FocusTracker\Tracking\Page_Context;

/** Match the observer's path grammar and transfer only the teacher-authored target. */
final class Observation_Targets
{
    public static function quiz(string $path):?int
    {
        return preg_match('~\A/quizzes/([1-9][0-9]*)(?:/(?:attempt|statistics))?\z~D',$path,$m) ? (int)$m[1] : null;
    }

    /** Stable slot per resource, even when several target pages refer to it. */
    public static function embedded(array $paths):array
    {
        $sources=[];
        foreach ($paths as $path) {
            if (!is_string($path) || Page_Context::classify($path)===null) { throw new DomainException('관찰 대상 경로를 확인해 주세요.'); }
            if (preg_match('~\A/oj-addons/learning-materials/([1-9][0-9]*)\z~D',$path,$m)) {
                $sources[$path]=['kind'=>'learning-materials','selector'=>$m[1]];
            } elseif (preg_match('~\A/oj-addons/readcontents-library/(?:topic/)?[A-Za-z0-9_-]{1,96}\z~D',$path)) {
                $sources[$path]=['kind'=>'readcontents-library','selector'=>$path];
            } elseif (Page_Context::classify($path)['problemId']===null && self::quiz($path)===null && preg_match('~/[0-9]+(?:/|$)~',$path)) {
                throw new DomainException('이 관찰 경로는 특정 학생 기록 또는 배포를 가리킵니다. '.$path);
            }
        }
        return $sources;
    }

    public static function export(int $actor,array $paths,array &$files):array
    {
        $items=[];
        $providers=apply_filters('oj_assessment_share_providers_v2',[]);
        $size=array_sum(array_map('strlen',$files));
        foreach (self::embedded($paths) as $spec) {
            $p=$providers[$spec['kind']] ?? null;
            if (!is_callable($p['export'] ?? null)) { throw new DomainException('관찰 자료를 공유하려면 해당 자료 플러그인이 필요합니다.'); }
            $ref=$spec['selector'];
            if ($spec['kind']==='readcontents-library') {
                if (!is_callable($p['from_observation_path'] ?? null)) { throw new DomainException('읽기자료의 관찰 경로 공유 기능이 필요합니다.'); }
                $ref=$p['from_observation_path']($actor,$ref);
            }
            $snapshot=$p['export']($actor,$ref);
            $slot=count($items);
            foreach ($snapshot['files'] as $key=>$bytes) {
                $size+=strlen($bytes);
                if ($size>33554432 || count($files)>=2046) { throw new DomainException('관찰 자료 원본이 공유 파일 한도를 초과합니다.'); }
                $files['targets/'.$slot.'/'.$key]=$bytes;
            }
            $items[]=['kind'=>$spec['kind'],'definition'=>$snapshot['definition']];
        }
        return $items;
    }

    public static function restore(int $actor,array $paths,array $items,array &$files):array
    {
        $expected=self::embedded($paths);
        if (!array_is_list($items) || count($items)!==count($expected)) { throw new DomainException('관찰 자료 원본 목록이 완전하지 않습니다.'); }
        $providers=apply_filters('oj_assessment_share_providers_v2',[]);
        $map=[];
        foreach (array_keys($expected) as $slot=>$path) {
            $kind=$expected[$path]['kind'];
            $p=$providers[$kind] ?? null;
            $item=$items[$slot];
            if (($item['kind'] ?? null)!==$kind || !is_array($item['definition'] ?? null) || !is_callable($p['can_import'] ?? null)
                || !$p['can_import']($actor) || !is_callable($p['import'] ?? null)) { throw new DomainException('필수 관찰 자료를 가져올 수 없습니다.'); }
            $prefix='targets/'.$slot.'/';
            $media=[];
            foreach ($files as $name=>$bytes) {
                if (str_starts_with($name,$prefix)) { $media[substr($name,strlen($prefix))]=$bytes; unset($files[$name]); }
            }
            $result=$p['import']($actor,$item['definition'],$media);
            if ($kind==='readcontents-library') {
                if (!is_callable($p['to_observation_path'] ?? null)) { throw new DomainException('읽기자료 복원 경로를 확인할 수 없습니다.'); }
                $newPath=$p['to_observation_path']($actor,$result);
            } else {
                if (!ctype_digit((string)$result['ref']) || (int)$result['ref'] < 1) { throw new DomainException('복원된 학습자료 번호가 없습니다.'); }
                $newPath='/oj-addons/learning-materials/'.$result['ref'];
            }
            if (Page_Context::classify($newPath)===null) { throw new DomainException('복원된 관찰 대상 경로가 올바르지 않습니다.'); }
            $map[$path]=$newPath;
        }
        return $map;
    }

    public static function requireQuizzes(array $paths,array $problems):void
    {
        $byId=array_column($problems,'definition','source');
        foreach ($paths as $path) {
            $id=self::quiz($path);
            if ($id!==null && !is_array($byId[$id]['problems'][0]['quiz'] ?? null)) {
                throw new DomainException('관찰할 퀴즈 문항과 채점 원본이 없습니다.');
            }
        }
    }
}
