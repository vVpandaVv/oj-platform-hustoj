<?php
declare(strict_types=1);
namespace OjOsLab\Storage;
final class ProjectValidator
{
    // Saved execution state has its own compatibility version, independent of UI releases.
    public const ENGINE_VERSION = '1.0.0-rc.1';
    public const HARDWARE_ENGINE_VERSION = 'hardware-1';
    private const INTRO_LIMITS = ['flow' => 13, 'cpu' => 13, 'memory' => 12, 'disk' => 8];

    public static function validate(mixed $value): array
    {
        if (!is_array($value) || ($value['schema'] ?? null) !== 1 || ($value['engine'] ?? '') !== self::ENGINE_VERSION) { throw new \InvalidArgumentException('프로젝트 형식·엔진 버전을 확인하세요.'); }
        if (!is_string($value['title'] ?? null) || trim($value['title']) === '' || preg_match_all('/./us', $value['title']) > 80) { throw new \InvalidArgumentException('제목은 1~80자입니다.'); }
        $definition = $value['definition'] ?? null;
        if (!is_array($definition) || !is_array($definition['processes'] ?? null) || count($definition['processes']) > 32) { throw new \InvalidArgumentException('실습의 프로세스 구성을 확인하세요.'); }
        foreach ($definition['processes'] as $process) { if (!is_array($process)) { throw new \InvalidArgumentException('프로세스 형식이 올바르지 않습니다.'); } self::code($process['code'] ?? null); }
        foreach (($definition['programs'] ?? []) as $code) { self::code($code); }
        foreach (($definition['files'] ?? []) as $file) { if (!is_array($file) || !is_string($file['path'] ?? null) || !is_string($file['content'] ?? null) || strlen($file['content']) > 65536) { throw new \InvalidArgumentException('가상 파일 형식을 확인하세요.'); } }
        if (isset($value['hardware'])) { self::hardware($value['hardware']); }
        if (isset($value['intro'])) {
            $intro = $value['intro'];
            if (!is_array($intro) || array_diff(array_keys($intro), ['example', 'cursor', 'values', 'operations', 'grouping', 'expression', 'variables']) !== [] || !is_string($intro['example'] ?? null) || !isset(self::INTRO_LIMITS[$intro['example']]) || !is_int($intro['cursor'] ?? null) || $intro['cursor'] < 0) { throw new \InvalidArgumentException('처음 배우기의 예제와 학습 단계를 확인하세요.'); }
            if (array_key_exists('expression', $intro)) {
                if ($intro['example'] !== 'flow' || array_diff(array_keys($intro), ['example', 'cursor', 'expression', 'variables']) !== []) { throw new \InvalidArgumentException('자유 수식은 전체 흐름에서만 사용하며 기존 입력·연산·괄호 설정과 함께 저장할 수 없습니다.'); }
                $plan = ExpressionValidator::analyze($intro['expression'], array_key_exists('variables', $intro) ? $intro['variables'] : []);
                if ($intro['cursor'] > $plan['end']) { throw new \InvalidArgumentException('수식의 실제 종료 단계 이후는 저장할 수 없습니다.'); }
            } else {
                if (array_key_exists('variables', $intro)) { throw new \InvalidArgumentException('변수는 자유 수식에서만 사용할 수 있습니다.'); }
                if ($intro['cursor'] > self::INTRO_LIMITS[$intro['example']]) { throw new \InvalidArgumentException('처음 배우기의 예제와 학습 단계를 확인하세요.'); }
                if (array_key_exists('values', $intro)) {
                    if ($intro['example'] !== 'flow') { throw new \InvalidArgumentException('전체 흐름에서만 입력값을 정할 수 있습니다.'); }
                    self::introValues($intro['values']);
                }
                if (array_key_exists('operations', $intro)) {
                    if ($intro['example'] !== 'flow') { throw new \InvalidArgumentException('전체 흐름에서만 연산을 정할 수 있습니다.'); }
                    self::introOperations($intro['operations']);
                }
                if (array_key_exists('grouping', $intro)) {
                    if ($intro['example'] !== 'flow' || !is_string($intro['grouping']) || !in_array($intro['grouping'], ['none', 'left', 'right'], true)) { throw new \InvalidArgumentException('전체 흐름의 괄호는 없음·왼쪽·오른쪽 중에서 선택하세요.'); }
                }
                if ($intro['example'] === 'flow') {
                    $numbers = $intro['values'] ?? [5, 3, 10]; $operations = $intro['operations'] ?? ['multiply', 'multiply'];
                    $end = self::introEnd($numbers, $operations, $intro['grouping'] ?? 'left');
                    if ($intro['cursor'] > $end) { throw new \InvalidArgumentException('0으로 나누는 오류 이후의 학습 단계는 저장할 수 없습니다.'); }
                }
            }
        }
        if (array_key_exists('introComparison', $value)) {
            $comparison = $value['introComparison']; $intro = $value['intro'] ?? null;
            if (!is_array($intro) || ($intro['example'] ?? '') !== 'flow' || !is_array($comparison) || !is_int($comparison['cursor'] ?? null) || $comparison['cursor'] < 0) { throw new \InvalidArgumentException('전체 흐름 비교의 설정과 학습 단계를 확인하세요.'); }
            if (array_key_exists('expressions', $comparison)) {
                if (array_diff(array_keys($comparison), ['expressions', 'cursor', 'selected', 'variables']) !== [] || !is_array($comparison['expressions']) || !array_is_list($comparison['expressions']) || count($comparison['expressions']) !== 2 || !in_array($comparison['selected'] ?? null, ['left', 'right'], true) || !array_key_exists('expression', $intro)) { throw new \InvalidArgumentException('비교할 두 수식과 선택한 식을 확인하세요.'); }
                $hasVariables = array_key_exists('variables', $comparison);
                if ($hasVariables !== array_key_exists('variables', $intro)) { throw new \InvalidArgumentException('선택한 수식과 비교의 변수 설정이 일치하지 않습니다.'); }
                $variables = $hasVariables ? ExpressionValidator::bindings($comparison['variables']) : [];
                $primaryVariables = $hasVariables ? ExpressionValidator::bindings($intro['variables']) : [];
                ksort($variables, SORT_STRING); ksort($primaryVariables, SORT_STRING);
                if ($variables !== $primaryVariables) { throw new \InvalidArgumentException('두 수식은 같은 변수 값 전체를 사용해야 합니다.'); }
                $first = ExpressionValidator::analyze($comparison['expressions'][0], $variables); $second = ExpressionValidator::analyze($comparison['expressions'][1], $variables);
                $index = $comparison['selected'] === 'left' ? 0 : 1; $selectedEnd = $index === 0 ? $first['end'] : $second['end'];
                if ($intro['expression'] !== $comparison['expressions'][$index] || $comparison['cursor'] > max($first['end'], $second['end']) || $intro['cursor'] !== min($comparison['cursor'], $selectedEnd)) { throw new \InvalidArgumentException('비교 수식·선택한 식·현재 단계가 일치하지 않습니다.'); }
            } else {
                if (array_diff(array_keys($comparison), ['values', 'operations', 'cursor', 'groupings']) !== [] || array_key_exists('expression', $intro)) { throw new \InvalidArgumentException('기존 괄호 비교와 자유 수식을 섞어 저장할 수 없습니다.'); }
                $numbers = self::introValues($comparison['values'] ?? null); $operations = self::introOperations($comparison['operations'] ?? null);
                if ($numbers !== ($intro['values'] ?? [5, 3, 10]) || $operations !== ($intro['operations'] ?? ['multiply', 'multiply'])) { throw new \InvalidArgumentException('비교하는 두 식은 같은 입력값과 연산을 사용해야 합니다.'); }
                $groupings = array_key_exists('groupings', $comparison) ? $comparison['groupings'] : ['left', 'right'];
                if (!is_array($groupings) || !array_is_list($groupings) || !in_array($groupings, [['left', 'right'], ['none', 'left'], ['none', 'right']], true) || !in_array($intro['grouping'] ?? 'left', $groupings, true)) { throw new \InvalidArgumentException('비교할 두 괄호와 선택한 식을 확인하세요.'); }
                $firstEnd = self::introEnd($numbers, $operations, $groupings[0]); $secondEnd = self::introEnd($numbers, $operations, $groupings[1]);
                $selectedEnd = self::introEnd($numbers, $operations, $intro['grouping'] ?? 'left');
                if ($comparison['cursor'] > max($firstEnd, $secondEnd) || $intro['cursor'] !== min($comparison['cursor'], $selectedEnd)) { throw new \InvalidArgumentException('비교 단계와 선택한 괄호의 현재 단계가 일치하지 않습니다.'); }
            }
        }
        if (isset($value['checkpoint'])) {
            $state = $value['checkpoint']['state'] ?? null;
            if (!is_array($state) || ($state['version'] ?? '') !== self::ENGINE_VERSION || !is_int($state['time'] ?? null) || $state['time'] < 0 || $state['time'] > 1000000 || !is_array($state['tasks'] ?? null) || count($state['tasks']) > 512) { throw new \InvalidArgumentException('체크포인트 형식이 올바르지 않습니다.'); }
            foreach ($state['tasks'] as $task) { self::code($task['code'] ?? null); }
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, 64);
        if (strlen($json) > \OjOsLab\Support\Settings::bytes()) { throw new \InvalidArgumentException('프로젝트 저장 용량을 초과했습니다.'); }
        return $value;
    }
    private static function introValues(mixed $numbers): array
    {
        if (!is_array($numbers) || !array_is_list($numbers) || count($numbers) !== 3) { throw new \InvalidArgumentException('전체 흐름의 입력값은 세 정수의 배열이어야 합니다.'); }
        foreach ($numbers as $number) { if (!is_int($number) || $number < -999 || $number > 999) { throw new \InvalidArgumentException('전체 흐름의 입력값은 -999~999의 정수입니다.'); } }
        return $numbers;
    }
    private static function introOperations(mixed $operations): array
    {
        if (!is_array($operations) || !array_is_list($operations) || count($operations) !== 2) { throw new \InvalidArgumentException('전체 흐름의 연산은 두 연산의 배열이어야 합니다.'); }
        foreach ($operations as $operation) { if (!is_string($operation) || !in_array($operation, ['add', 'subtract', 'multiply', 'divide'], true)) { throw new \InvalidArgumentException('전체 흐름의 연산은 더하기·빼기·곱하기·나누기 중에서 선택하세요.'); } }
        return $operations;
    }
    private static function introEnd(array $numbers, array $operations, string $grouping): int
    {
        if ($grouping === 'none') { $grouping = in_array($operations[0], ['add', 'subtract'], true) && in_array($operations[1], ['multiply', 'divide'], true) ? 'right' : 'left'; }
        if ($grouping === 'left') { return $operations[0] === 'divide' && $numbers[1] === 0 ? 6 : ($operations[1] === 'divide' && $numbers[2] === 0 ? 10 : 13); }
        if ($operations[1] === 'divide' && $numbers[2] === 0) { return 6; }
        $intermediateZero = match ($operations[1]) {
            'add' => $numbers[1] + $numbers[2] === 0,
            'subtract' => $numbers[1] - $numbers[2] === 0,
            'multiply' => $numbers[1] === 0 || $numbers[2] === 0,
            'divide' => $numbers[1] === 0,
        };
        return $operations[0] === 'divide' && $intermediateZero ? 10 : 13;
    }
    private static function hardware(mixed $hardware): void
    {
        if (!is_array($hardware) || ($hardware['schema'] ?? null) !== 1 || ($hardware['engine'] ?? '') !== self::HARDWARE_ENGINE_VERSION) { throw new \InvalidArgumentException('장치 실행 형식을 확인하세요.'); }
        $options = $hardware['options'] ?? null;
        if (!is_array($options) || !in_array($options['memoryMode'] ?? '', ['paging', 'segmentation'], true) || !is_string($options['source'] ?? null) || strlen($options['source']) > 32768) { throw new \InvalidArgumentException('장치 프로그램과 주소 체계를 확인하세요.'); }
        if (isset($hardware['state'])) {
            $state = $hardware['state'];
            if (!is_array($state) || !is_int($state['time'] ?? null) || $state['time'] < 0 || $state['time'] > 4096 || !is_array($state['regs'] ?? null) || !is_array($state['ram'] ?? null) || count($state['ram']) < 16 || count($state['ram']) > 256 || !is_array($state['disk']['words'] ?? null) || count($state['disk']['words']) !== 256) { throw new \InvalidArgumentException('장치 체크포인트를 확인하세요.'); }
            foreach (['PC', 'AC', 'IR', 'MAR', 'MDR', 'PAR', 'FLAGS', 'SC'] as $key) { if (!is_int($state['regs'][$key] ?? null) || $state['regs'][$key] < 0 || $state['regs'][$key] > 65535) { throw new \InvalidArgumentException('장치 레지스터를 확인하세요.'); } }
        }
    }
    public static function encode(array $project): string
    {
        // Preserve map types across WordPress's associative JSON decoder.
        // In particular empty maps and PID maps beginning at zero must not become lists.
        return json_encode(self::normalize($project, 'project', ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 64);
    }
    private static function normalize(mixed $value, string $key, string $parent): mixed
    {
        if (!is_array($value)) { return $value; }
        $path = $parent === '' ? $key : $parent . '.' . $key; $out = [];
        foreach ($value as $childKey => $child) { $out[$childKey] = self::normalize($child, (string) $childKey, $path); }
        $prefix = 'project(?:\.comparison)?';
        $rootMap = preg_match('/^' . $prefix . '(?:\.(?:overrides|definition(?:\.(?:config|programs|resources|shared|semaphores|pipes|mailboxes))?|checkpoint\.config))?$/D', $path) === 1;
        $stateMap = preg_match('/^' . $prefix . '\.checkpoint\.state\.(?:groups|locks|semaphores|shared|pipes|mailboxes|rw|contiguousValues|fs\.(?:nodes|paths|open)|resources\.(?:allocation|maximum|requests)|groups\.\d+\.(?:pages|fds)|groups\.\d+\.pages\.\d+\.initial|tasks\.\d+\.(?:locals|waitTimes)|frames\.\d+\.values|swap\.\d+\.values|locks\..+\.flag)$/D', $path) === 1;
        $hardwareMap = preg_match('/^project\.hardware(?:\.options(?:\.data)?|\.state\.(?:regs|buses|alu|last|metrics))?$/D', $path) === 1;
        $variablesMap = preg_match('/^project\.(?:intro|introComparison)\.variables$/D', $path) === 1;
        return $rootMap || $stateMap || $hardwareMap || $variablesMap ? (object) $out : $out;
    }
    private static function code(mixed $code): void
    {
        if (!is_array($code) || !array_is_list($code) || count($code) > 4096) { throw new \InvalidArgumentException('프로그램은 최대 4096개 명령입니다.'); }
        $allowed = explode(' ', 'cpu set add length slice jump branch sleep io mem reserve unmap alloc free open close dup2 read write seek fsync unlink mkdir chmod cd list print ps jobs pwd fork spawn exec wait join exit thread_exit request release lock unlock sem_wait post pipe send receive rwlock rwunlock load store push_shared pop_shared');
        foreach ($code as $operation) { if (!is_array($operation) || !in_array($operation['op'] ?? '', $allowed, true)) { throw new \InvalidArgumentException('지원하지 않는 프로그램 명령입니다.'); } }
    }
}
