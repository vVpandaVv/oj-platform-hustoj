<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Domain;

use InvalidArgumentException;

final class ArduinoProject
{
    public static function normalize(array $project): array
    {
        if (($project['board'] ?? null) !== BoardProfile::UNO) { throw new InvalidArgumentException('project.board: 지원하는 아두이노 보드를 선택하세요.'); }
        $name = SchemaValue::string($project['name'] ?? null, 120, 'project.name');
        $files = SchemaValue::object($project['files'] ?? null, 'project.files');
        if (array_keys($files) !== ['sketch.ino']) { throw new InvalidArgumentException('project.files: 아두이노는 sketch.ino 파일 하나를 사용합니다.'); }
        $source = SchemaValue::string($files['sketch.ino'], 131072, 'project.files.sketch.ino', true, false);
        return ['name' => $name, 'board' => BoardProfile::UNO, 'files' => ['sketch.ino' => $source]];
    }
    public static function blank(string $name): array
    {
        return self::normalize(['name' => $name, 'board' => BoardProfile::UNO, 'files' => ['sketch.ino' => "void setup() {\n}\n\nvoid loop() {\n}\n"]]);
    }
}
