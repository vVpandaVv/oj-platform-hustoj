<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Domain;

use InvalidArgumentException;

/** Board identifiers are owned by the addon, never caller-provided compiler options. */
final class BoardProfile
{
    public const MICROBIT = 'microbit';
    public const UNO = 'arduino-uno';
    public const UNO_RUNTIME='arduino-avr/1.8.6;avr8js/0.21.1';

    public static function id(mixed $value): string
    {
        return SchemaValue::oneOf($value ?? self::MICROBIT, [self::MICROBIT, self::UNO], 'exercise.board');
    }
    public static function pins(string $board): array { return $board === self::UNO ? range(0, 19) : ExerciseSchema::PINS; }
    public static function analogPins(string $board): array { return $board === self::UNO ? range(14, 19) : ExerciseSchema::ANALOG_INPUT_PINS; }
    public static function busPins(string $board): array { return $board === self::UNO ? [18, 19] : [19, 20]; }
    public static function label(string $board, int $pin): string { return $board === self::UNO ? ($pin >= 14 ? 'A' . ($pin - 14) : 'D' . $pin) : 'P' . $pin; }
    public static function assertProject(array $project, string $board): void
    {
        if (($project['board'] ?? self::MICROBIT) !== $board) { throw new InvalidArgumentException('project.board: 과제에서 선택한 보드와 코드의 보드가 다릅니다.'); }
    }
    public static function outputs(array $exercise): void
    {
        if (($exercise['board'] ?? self::MICROBIT) !== self::UNO) { return; }
        foreach ($exercise['connections'] as $connection) {
            if ($connection['signal'] === 'pwm' && !in_array($connection['pin'], [3, 5, 6, 9, 10, 11], true)) { throw new InvalidArgumentException('exercise.connections: Uno의 PWM 출력은 D3·D5·D6·D9·D10·D11을 선택하세요.'); }
        }
        foreach ($exercise['scenarios'] as $scenario) {
            foreach (array_merge($scenario['assertions'], $scenario['outputSequences']) as $output) {
                if ($output['signal'] !== 'pwm') { continue; }
                foreach ($output['steps'] ?? [$output] as $step) {
                    if ($step['expected'] > 255 || $step['tolerance'] > 255 || $step['expected'] - $step['tolerance'] <= 0 && $step['expected'] + $step['tolerance'] >= 255) {
                        throw new InvalidArgumentException('exercise.scenarios: Uno PWM은 0~255이며 허용 오차가 전체 범위를 포함할 수 없습니다.');
                    }
                }
            }
        }
    }
}
