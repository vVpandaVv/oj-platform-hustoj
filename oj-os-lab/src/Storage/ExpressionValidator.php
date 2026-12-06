<?php
declare(strict_types=1);
namespace OjOsLab\Storage;

/** Rebuilds the teaching plan from source; no supplied AST or result is trusted. */
final class ExpressionValidator
{
    private const CAP = 9007199254740991;
    private int $position = 0;
    private int $literalCount = 0;
    private int $operationCount = 0;
    private array $nodes = [];
    private array $variableNodes = [];

    private function __construct(private readonly string $source, private readonly array $variables, private readonly int $sourceOffset = 0) {}

    public static function analyze(mixed $source, mixed $variables = []): array
    {
        if (!is_string($source)) { throw new \InvalidArgumentException('계산할 수식을 문자열로 입력하세요.'); }
        $normalized = strtr($source, ['×' => '*', '÷' => '/', '−' => '-']);
        if (AdvancedProgramValidator::accepts($normalized)) { return self::advancedAnalyze($normalized, self::bindingData($variables)); }
        if ($normalized === '' || strlen($normalized) > 256) { throw new \InvalidArgumentException('수식은 1~256자입니다.'); }
        if (strspn($normalized, "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789.+-*/()=;[]{},<>! \t\r\n\f\v") !== strlen($normalized)) { throw new \InvalidArgumentException('지원하는 수식·대입·조건·리스트 문법과 일반 공백만 사용할 수 있습니다.'); }
        $bindings = self::bindingData($variables);
        if (strpbrk($normalized, '[]{}<>!,') !== false || str_contains($normalized, '==') || preg_match('/[A-Za-z_][A-Za-z0-9_]*[ \t\r\n\f\v]*\./', $normalized) === 1) { return self::programAnalyze($normalized, $bindings); }
        $statements = []; $usedVariables = []; $literalInputs = 0; $operations = 0; $cost = 0;
        $parts = self::statements($normalized);
        foreach ($parts as [$start, $text]) {
            $parser = new self($text, $bindings['fractions'], $start); $assignment = strpos($text, '='); $target = null;
            if ($assignment !== false) {
                $target = trim(substr($text, 0, $assignment), " \t\r\n\f\v");
                if (substr_count($text, '=') !== 1 || !self::variableName($target)) { throw new \InvalidArgumentException('각 대입문은 맨 바깥의 변수 이름 = 수식 형태여야 합니다.'); }
                if (!array_key_exists($target, $bindings['fractions'])) { throw new \InvalidArgumentException('대입할 변수 ' . $target . '의 초기값을 먼저 정해 주세요.'); }
                $parser->space(); $parser->variable();
                $parser->position = $assignment + 1;
            } elseif (count($parts) > 1) { throw new \InvalidArgumentException('여러 문장은 모두 변수에 값을 저장하는 대입문이어야 합니다.'); }
            $root = $parser->expression(0); $parser->space();
            if ($parser->position !== strlen($text)) { $parser->syntax('값·변수·괄호 사이에 연산자를 넣고 괄호 짝을 확인하세요.'); }
            $literalInputs += $parser->literalCount - count($parser->variableNodes);
            foreach ($parser->variableNodes as $name => $_) { $usedVariables[$name] = true; }
            $operations += $parser->operationCount;
            if ($operations > 32) { throw new \InvalidArgumentException('전체 문장의 계산 연산은 단항 부호를 포함해 32개까지입니다.'); }
            $statementCost = $assignment !== false && $parser->operationCount === 0 ? 3 : 4 * $parser->operationCount;
            $statements[] = [$parser, $root, $target, $statementCost]; $cost += $statementCost;
        }
        $inputs = count($usedVariables) + $literalInputs; $end = $inputs + $cost + 2;
        $runtime = $bindings['fractions']; $elapsed = 0; $fault = null; $result = null;
        foreach ($statements as [$parser, $root, $target, $statementCost]) {
            $values = []; $operation = 0;
            foreach ($parser->nodes as $index => $node) {
                if (isset($node['literal'])) { $values[$index] = isset($node['variable']) ? $runtime[$node['variable']] : $node['literal']; continue; }
                try { $values[$index] = self::calculate($node['operation'], $values[$node['left']], isset($node['right']) ? $values[$node['right']] : null); }
                catch (\DivisionByZeroError) { $fault = 'division-by-zero'; }
                catch (\OverflowException) { $fault = 'range'; }
                if ($fault !== null) { $end = $inputs + $elapsed + 4 * $operation + 3; break 2; }
                $operation++;
            }
            $result = $values[$root];
            if ($target !== null) { $runtime[$target] = $result; }
            $elapsed += $statementCost;
        }
        return ['literalCount' => $inputs, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => $fault === null ? $result : null];
    }

    private static function advancedAnalyze(string $source, array $bindings, bool $details = false, ?int $cursor = null): array
    {
        $program = new AdvancedProgramValidator($source, $bindings, static fn (string $operator, array $left, ?array $right): array => self::calculate($operator, $left, $right), static fn (array $left, array $right): int => self::programCompare($left, $right));
        return $program->analyze($details, $cursor);
    }

    /** Keep continuation newlines inside expressions; only a following assignment starts a line statement. */
    private static function statements(string $source): array
    {
        $parts = []; $start = 0; $depth = 0; $length = strlen($source); $whitespace = " \t\r\n\f\v";
        for ($index = 0; $index < $length; $index++) {
            $character = $source[$index];
            if ($character === '(') { $depth++; }
            elseif ($character === ')') { $depth--; }
            elseif ($character === ';') {
                if ($depth !== 0) { throw new \InvalidArgumentException('문장 구분자 ;는 괄호 밖에서만 사용할 수 있습니다.'); }
                $text = substr($source, $start, $index - $start);
                if (trim($text, $whitespace) === '') { throw new \InvalidArgumentException('비어 있는 대입문은 사용할 수 없습니다.'); }
                $parts[] = [$start, $text]; $start = $index + 1;
            } elseif (($character === "\n" || $character === "\r") && $depth === 0) {
                $next = $index + 1;
                while ($next < $length && str_contains($whitespace, $source[$next])) { $next++; }
                if (trim(substr($source, $start, $index - $start), $whitespace) !== '' && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*[ \t\r\n\f\v]*=/', substr($source, $next)) === 1) {
                    $parts[] = [$start, substr($source, $start, $index - $start)]; $start = $next; $index = $next - 1;
                }
            }
        }
        $tail = substr($source, $start);
        if (trim($tail, $whitespace) !== '') { $parts[] = [$start, $tail]; }
        if ($parts === []) { throw new \InvalidArgumentException('계산할 수식 또는 대입문을 입력하세요.'); }
        if (count($parts) > 16) { throw new \InvalidArgumentException('대입문은 최대 16개까지 사용할 수 있습니다.'); }
        return $parts;
    }


    private int $programStatements = 0;
    private array $programBindings = [];
    private bool $programHasLoop = false;

    /** Parse every branch, then evaluate only the selected path using exact mutable RAM. */
    private static function programAnalyze(string $source, array $bindings, bool $details = false): array
    {
        $parser = new self($source, $bindings['fractions']);
        $body = $parser->programBody(0, false);
        if ($body === []) { $parser->syntax('실행할 수식이나 문장을 입력하세요.'); }
        if (count($body) > 1 || $body[0]['type'] !== 'expression') {
            foreach ($body as $statement) { if ($statement['type'] === 'expression') { $parser->syntax('여러 문장에서는 대입·조건·리스트 메서드만 사용할 수 있습니다.'); } }
        }
        $inputs = $parser->literalCount;
        foreach ($parser->programBindings as $name => $_) { $value = $bindings['fractions'][$name]; $inputs += array_is_list($value) ? count($value) + 1 : 1; }
        if (!$parser->programHasLoop && $inputs + self::programWorstBody($body) + (self::programCanOutput($body) ? 2 : 0) > 2048) { throw new \InvalidArgumentException('확장 프로그램의 최대 학습 단계는 2048입니다.'); }
        $runtime = $bindings['fractions']; $time = $inputs; $last = null; $fault = null;
        foreach ($runtime as &$value) { if (array_is_list($value)) { $value = ['length' => count($value), 'slots' => array_pad($value, 16, null)]; } } unset($value);
        $entries = 0;
        try { self::programRunBody($body, $runtime, $time, $last, $entries); if ($last !== null) { self::programTick($time, 2); } }
        catch (\DomainException $error) { $fault = $error->getMessage(); }
        $result = $fault !== null || $last === null ? null : ($last['type'] === 'list' ? array_slice($runtime[$last['name']]['slots'], 0, $runtime[$last['name']]['length']) : $last['value']);
        $analysis = ['literalCount' => $inputs, 'operationCount' => $parser->operationCount, 'end' => $time, 'fault' => $fault, 'result' => $result];
        return $details ? ['analysis' => $analysis, 'memory' => array_intersect_key($runtime, $parser->programBindings), 'bodyEntries' => $entries] : $analysis;
    }

    private function programBody(int $blockDepth, bool $closing): array
    {
        $body = []; $this->space();
        while ($this->position < strlen($this->source) && ($this->source[$this->position] ?? '') !== '}') {
            if (($this->source[$this->position] ?? '') === ';') { $this->syntax('비어 있는 문장은 사용할 수 없습니다.'); }
            if (++$this->programStatements > 16) { $this->syntax('조건·반복·대입·리스트 메서드를 합해 문장은 최대 16개입니다.'); }
            $statement = $this->programStatement($blockDepth); $body[] = $statement; $this->space();
            if (($this->source[$this->position] ?? '') === ';') { $this->position++; $this->space(); }
            elseif ($this->position < strlen($this->source) && ($this->source[$this->position] ?? '') !== '}') {
                $gap = substr($this->source, $statement['end'], $this->position - $statement['end']);
                if (!str_contains($gap, "\n") && !str_contains($gap, "\r")) { $this->syntax('문장은 세미콜론이나 다음 문장 앞의 줄바꿈으로 나누세요.'); }
            }
        }
        if ($closing) {
            if (($this->source[$this->position] ?? '') !== '}') { $this->syntax('조건 블록의 닫는 중괄호가 필요합니다.'); }
            $this->position++;
        } elseif ($this->position < strlen($this->source)) { $this->syntax('짝이 맞지 않는 중괄호입니다.'); }
        return $body;
    }

    private function programKeyword(string $word): bool
    {
        return substr($this->source, $this->position, strlen($word)) === $word && !str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789', $this->source[$this->position + strlen($word)] ?? "\0");
    }

    private function programStatement(int $blockDepth): array
    {
        $start = $this->position;
        $inputCheckpoint = $this->literalCount; $operationCheckpoint = $this->operationCount; $nodeCheckpoint = count($this->nodes);
        $control = null;
        foreach (['if', 'while'] as $keyword) { if ($this->programKeyword($keyword) && preg_match('/\A' . $keyword . '[ \t\r\n\f\v]*\(/', substr($this->source, $this->position)) === 1) { $control = $keyword; break; } }
        if ($control !== null) {
            if ($blockDepth >= 4) { $this->syntax('조건·반복 블록은 합해 4겹까지 중첩할 수 있습니다.'); }
            if ($control === 'while') { $this->programHasLoop = true; }
            $this->position += strlen($control); $this->programExpect('('); $left = $this->programAdd(0); $this->space(); $operator = null;
            foreach (['<=', '>=', '==', '!=', '<', '>'] as $candidate) { if (substr($this->source, $this->position, strlen($candidate)) === $candidate) { $operator = $candidate; $this->position += strlen($candidate); break; } }
            if ($operator === null) { $this->syntax('조건에는 <·<=·>·>=·==·!= 중 하나의 비교를 넣으세요.'); }
            $right = $this->programAdd(0); $this->programExpect(')'); $this->programExpect('{');
            $then = $this->programBody($blockDepth + 1, true); $end = $this->position; $this->space(); $otherwise = [];
            if ($control === 'if' && $this->programKeyword('else')) { $this->position += 4; $this->programExpect('{'); $otherwise = $this->programBody($blockDepth + 1, true); $end = $this->position; }
            foreach (array_merge($then, $otherwise) as $statement) { if ($statement['type'] === 'expression') { $this->syntax('조건 블록에는 대입·조건·리스트 메서드만 넣으세요.'); } }
            return ['type' => $control, 'operator' => $operator, 'left' => $left, 'right' => $right, 'then' => $then, 'else' => $otherwise, 'end' => $end];
        }
        $character = $this->source[$this->position] ?? '';
        if (str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', $character) && $character !== '') {
            $name = $this->programName(); $this->space();
            if (($this->source[$this->position] ?? '') === '.') {
                if (!array_is_list($this->variables[$name])) { $this->syntax('리스트 메서드는 리스트 변수에만 사용할 수 있습니다.'); }
                $this->position++; $this->space(); $methodStart = $this->position;
                while (isset($this->source[$this->position]) && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', $this->source[$this->position])) { $this->position++; }
                $method = substr($this->source, $methodStart, $this->position - $methodStart);
                if ($method === 'length') {
                    $this->position = $start; $this->literalCount = $inputCheckpoint; $this->operationCount = $operationCheckpoint; $this->nodes = array_slice($this->nodes, 0, $nodeCheckpoint);
                    $value = $this->programAdd(0); return ['type' => 'expression', 'value' => $value, 'end' => $value['end']];
                }
                if (!in_array($method, ['append', 'insert', 'pop'], true)) { $this->syntax('리스트 메서드는 append·insert·pop만 지원합니다.'); }
                $this->programExpect('('); $args = []; $this->space();
                if (($this->source[$this->position] ?? '') !== ')') {
                    $args[] = $this->programAdd(0); $this->space();
                    while (($this->source[$this->position] ?? '') === ',') { $this->position++; $args[] = $this->programAdd(0); $this->space(); }
                }
                $this->programExpect(')');
                if (($method === 'append' && count($args) !== 1) || ($method === 'insert' && count($args) !== 2) || ($method === 'pop' && count($args) > 1)) { $this->syntax('append(value)·insert(index,value)·pop() 또는 pop(index)로 작성하세요.'); }
                return ['type' => 'mutation', 'name' => $name, 'method' => $method, 'args' => $args, 'end' => $this->position];
            }
            $target = ['type' => 'variable', 'name' => $name, 'end' => $this->position];
            if (($this->source[$this->position] ?? '') === '[') {
                if (!array_is_list($this->variables[$name])) { $this->syntax('숫자 변수에는 리스트 인덱스를 사용할 수 없습니다.'); }
                $this->position++; $index = $this->programAdd(1); $this->programExpect(']'); $target = ['type' => 'index', 'name' => $name, 'index' => $index, 'end' => $this->position];
            }
            $this->space();
            if (($this->source[$this->position] ?? '') === '=' && ($this->source[$this->position + 1] ?? '') !== '=') {
                if ($target['type'] === 'variable' && array_is_list($this->variables[$name])) { $this->syntax('리스트 전체를 숫자로 바꾸지 말고 원소나 리스트 메서드를 선택하세요.'); }
                $this->position++; $value = $this->programAdd(0);
                return ['type' => 'assignment', 'target' => $target, 'value' => $value, 'end' => $value['end']];
            }
            $this->position = $start;
            $this->literalCount = $inputCheckpoint; $this->operationCount = $operationCheckpoint; $this->nodes = array_slice($this->nodes, 0, $nodeCheckpoint);
        }
        $value = $this->programAdd(0);
        return ['type' => 'expression', 'value' => $value, 'end' => $value['end']];
    }

    private function programName(): string
    {
        $start = $this->position;
        while (isset($this->source[$this->position]) && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789', $this->source[$this->position])) { $this->position++; }
        $name = substr($this->source, $start, $this->position - $start);
        if (!self::variableName($name)) { $this->syntax('변수 이름의 길이와 예약어를 확인하세요.'); }
        if (!array_key_exists($name, $this->variables)) { $this->syntax('변수 ' . $name . '의 초기값을 먼저 정해 주세요.'); }
        $this->programBindings[$name] = true;
        return $name;
    }

    private function programExpect(string $token): void
    {
        $this->space();
        if (($this->source[$this->position] ?? '') !== $token) { $this->syntax($token . ' 기호가 필요합니다.'); }
        $this->position++;
    }

    private function programAdd(int $depth): array
    {
        $left = $this->programTerm($depth);
        while (true) {
            $this->space(); $operator = $this->source[$this->position] ?? '';
            if ($operator !== '+' && $operator !== '-') { return $left; }
            $this->position++; $right = $this->programTerm($depth); $left = $this->programOperation($operator, $left, $right);
        }
    }

    private function programTerm(int $depth): array
    {
        $left = $this->programUnary($depth);
        while (true) {
            $this->space(); $operator = $this->source[$this->position] ?? '';
            if ($operator !== '*' && $operator !== '/') { return $left; }
            $this->position++; $right = $this->programUnary($depth); $left = $this->programOperation($operator, $left, $right);
        }
    }

    private function programUnary(int $depth): array
    {
        if ($depth > 16) { $this->syntax('괄호·단항 부호·인덱스는 합해 16겹까지입니다.'); }
        $this->space(); $character = $this->source[$this->position] ?? '';
        if ($character === '+' || $character === '-') { $this->position++; return $this->programOperation($character === '+' ? 'positive' : 'negative', $this->programUnary($depth + 1)); }
        if ($character === '(') { $this->position++; $value = $this->programAdd($depth + 1); $this->programExpect(')'); $value['end'] = $this->position; return $value; }
        if ($character !== '' && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', $character)) {
            $name = $this->programName(); $this->space();
            if (($this->source[$this->position] ?? '') === '.') {
                $this->position++; $this->space(); $fieldStart = $this->position;
                while (isset($this->source[$this->position]) && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789', $this->source[$this->position])) { $this->position++; }
                if (substr($this->source, $fieldStart, $this->position - $fieldStart) !== 'length' || !array_is_list($this->variables[$name])) { $this->syntax('리스트의 length만 읽을 수 있습니다.'); }
                return ['type' => 'length', 'name' => $name, 'end' => $this->position];
            }
            if (($this->source[$this->position] ?? '') === '[') {
                if (!array_is_list($this->variables[$name])) { $this->syntax('숫자 변수에는 인덱스를 사용할 수 없습니다.'); }
                $this->position++; $index = $this->programAdd($depth + 1); $this->programExpect(']');
                return ['type' => 'index', 'name' => $name, 'index' => $index, 'end' => $this->position];
            }
            if (array_is_list($this->variables[$name])) { $this->syntax('리스트는 원소를 선택하거나 append·insert·pop으로 사용하세요.'); }
            return ['type' => 'variable', 'name' => $name, 'end' => $this->position];
        }
        $node = $this->literal();
        return ['type' => 'literal', 'value' => $this->nodes[$node]['literal'], 'end' => $this->position];
    }

    private function programOperation(string $operator, array $left, ?array $right = null): array
    {
        if (++$this->operationCount > 32) { $this->syntax('모든 분기를 합해 산술 연산은 32개까지입니다.'); }
        return ['type' => 'arithmetic', 'operator' => $operator, 'left' => $left, 'right' => $right, 'end' => ($right ?? $left)['end']];
    }

    private static function programArithmeticCount(array $node): int
    {
        return match ($node['type']) {
            'arithmetic' => 1 + self::programArithmeticCount($node['left']) + ($node['right'] === null ? 0 : self::programArithmeticCount($node['right'])),
            'index' => 0,
            default => 0,
        };
    }

    private static function programWorstExpression(array $node): int
    {
        return match ($node['type']) {
            'arithmetic' => 4 + self::programWorstExpression($node['left']) + ($node['right'] === null ? 0 : self::programWorstExpression($node['right'])),
            'index' => 2 + self::programWorstExpression($node['index']),
            default => 0,
        };
    }

    private static function programWorstBody(array $body): int
    {
        $cost = 0;
        foreach ($body as $statement) {
            $cost += match ($statement['type']) {
                'if' => 4 + self::programWorstExpression($statement['left']) + self::programWorstExpression($statement['right']) + max(self::programWorstBody($statement['then']), self::programWorstBody($statement['else'])),
                'mutation' => ($statement['method'] === 'pop' ? 36 : 37) + array_sum(array_map(self::programWorstExpression(...), $statement['args'])),
                'assignment' => ($statement['target']['type'] === 'index' ? self::programWorstExpression($statement['target']) : 0) + self::programWorstExpression($statement['value']) + (self::programArithmeticCount($statement['value']) === 0 ? 3 : 0),
                default => self::programWorstExpression($statement['value']),
            };
        }
        return $cost;
    }

    private static function programCanOutput(array $body): bool
    {
        foreach ($body as $statement) {
            if (!in_array($statement['type'], ['if', 'while'], true) || self::programCanOutput($statement['then']) || self::programCanOutput($statement['else'])) { return true; }
        }
        return false;
    }

    /** Reserve frame 2048 for an explicit fault before applying the attempted operation. */
    private static function programTick(int &$time, int $count = 1): void
    {
        for ($index = 0; $index < $count; $index++) {
            if ($time >= 2047) { $time = 2048; throw new \DomainException('step-limit'); }
            $time++;
        }
    }

    private static function programRunBody(array $body, array &$runtime, int &$time, ?array &$last, int &$entries): void
    {
        foreach ($body as $statement) {
            if ($statement['type'] === 'if') {
                $condition = self::programCondition($statement, $runtime, $time);
                self::programRunBody($condition ? $statement['then'] : $statement['else'], $runtime, $time, $last, $entries);
            } elseif ($statement['type'] === 'while') {
                while (self::programCondition($statement, $runtime, $time)) {
                    if ($entries >= 128) { self::programTick($time); throw new \DomainException('loop-limit'); }
                    $entries++; self::programRunBody($statement['then'], $runtime, $time, $last, $entries);
                    self::programTick($time); // A visible return to the condition after each completed body.
                }
            } elseif ($statement['type'] === 'assignment') {
                $target = $statement['target']; $index = $target['type'] === 'index' ? self::programIndex($target['index'], $target['name'], $runtime, $time) : null;
                $value = self::programValue($statement['value'], $runtime, $time);
                if (self::programArithmeticCount($statement['value']) === 0) { self::programTick($time, 3); }
                if ($index === null) { $runtime[$target['name']] = $value; } else { $runtime[$target['name']]['slots'][$index] = $value; }
                $last = ['type' => 'scalar', 'value' => $value];
            } elseif ($statement['type'] === 'mutation') {
                self::programMutate($statement, $runtime, $time); $last = ['type' => 'list', 'name' => $statement['name']];
            } else {
                $last = ['type' => 'scalar', 'value' => self::programValue($statement['value'], $runtime, $time)];
            }
        }
    }

    private static function programCondition(array $statement, array &$runtime, int &$time): bool
    {
        self::programTick($time); $left = self::programValue($statement['left'], $runtime, $time); $right = self::programValue($statement['right'], $runtime, $time);
        self::programTick($time); $comparison = self::programCompare($left, $right); self::programTick($time);
        $condition = match ($statement['operator']) { '<' => $comparison < 0, '<=' => $comparison <= 0, '>' => $comparison > 0, '>=' => $comparison >= 0, '==' => $comparison === 0, '!=' => $comparison !== 0 };
        self::programTick($time); return $condition;
    }

    private static function programValue(array $node, array &$runtime, int &$time): array
    {
        if ($node['type'] === 'literal') { return $node['value']; }
        if ($node['type'] === 'variable') { return $runtime[$node['name']]; }
        if ($node['type'] === 'length') { return ['n' => $runtime[$node['name']]['length'], 'd' => 1]; }
        if ($node['type'] === 'index') { $index = self::programIndex($node['index'], $node['name'], $runtime, $time); return $runtime[$node['name']]['slots'][$index]; }
        $left = self::programValue($node['left'], $runtime, $time); $right = $node['right'] === null ? null : self::programValue($node['right'], $runtime, $time);
        self::programTick($time, 3);
        try { $value = self::calculate($node['operator'], $left, $right); }
        catch (\DivisionByZeroError) { throw new \DomainException('division-by-zero'); }
        catch (\OverflowException) { throw new \DomainException('range'); }
        self::programTick($time); return $value;
    }

    private static function programIndex(array $node, string $name, array &$runtime, int &$time): int
    {
        $index = self::programValue($node, $runtime, $time); self::programTick($time, 2);
        return self::programCheckIndex($index, $runtime[$name]['length'] - 1);
    }

    private static function programCheckIndex(array $index, int $maximum): int
    {
        if ($index['d'] !== 1) { throw new \DomainException('index-not-integer'); }
        if ($index['n'] < 0 || $index['n'] > $maximum) { throw new \DomainException('index-range'); }
        return $index['n'];
    }

    private static function programMutate(array $statement, array &$runtime, int &$time): void
    {
        self::programTick($time); $args = [];
        foreach ($statement['args'] as $argument) { $args[] = self::programValue($argument, $runtime, $time); }
        $name = $statement['name']; $method = $statement['method']; $length = $runtime[$name]['length'];
        $raw = $method === 'append' ? ['n' => $length, 'd' => 1] : ($args[0] ?? ['n' => $length - 1, 'd' => 1]); self::programTick($time, 2);
        $index = self::programCheckIndex($raw, $method === 'pop' ? $length - 1 : $length);
        if ($method !== 'pop' && $length >= 16) { throw new \DomainException('list-capacity'); }
        if ($method === 'pop') {
            self::programTick($time); // Read the removed element.
            for ($at = $index; $at < $length - 1; $at++) {
                self::programTick($time); $buffer = $runtime[$name]['slots'][$at + 1];
                self::programTick($time); $runtime[$name]['slots'][$at] = $buffer;
            }
            self::programTick($time); $runtime[$name]['slots'][$length - 1] = null;
            self::programTick($time); $runtime[$name]['length'] = $length - 1;
        } else {
            for ($at = $length; $at > $index; $at--) {
                self::programTick($time); $buffer = $runtime[$name]['slots'][$at - 1];
                self::programTick($time); $runtime[$name]['slots'][$at] = $buffer;
            }
            self::programTick($time); $runtime[$name]['slots'][$index] = $args[$method === 'append' ? 0 : 1];
            self::programTick($time); $runtime[$name]['length'] = $length + 1;
        }
    }

    /** Exact rational comparison without overflowing cross products or imposing arithmetic CAP faults. */
    private static function programCompare(array $left, array $right): int
    {
        $leftSign = $left['n'] <=> 0; $rightSign = $right['n'] <=> 0;
        if ($leftSign !== $rightSign) { return $leftSign <=> $rightSign; }
        if ($leftSign === 0) { return 0; }
        $a = abs($left['n']); $b = $left['d']; $c = abs($right['n']); $d = $right['d']; $direction = $leftSign;
        while (true) {
            $first = intdiv($a, $b); $second = intdiv($c, $d);
            if ($first !== $second) { return ($first <=> $second) * $direction; }
            $first = $a % $b; $second = $c % $d;
            if ($first === 0 || $second === 0) { return ($first <=> $second) * $direction; }
            [$a, $b, $c, $d] = [$b, $first, $d, $second]; $direction = -$direction;
        }
    }


    /** Associative JSON decoding loses {} versus []; REST verifies the native object shape. */
    public static function bindings(mixed $variables): array { return self::bindingData($variables)['values']; }

    private static function bindingData(mixed $variables): array
    {
        if (is_object($variables) && $variables::class !== \stdClass::class) { throw new \InvalidArgumentException('변수는 이름과 숫자로 이루어진 일반 객체여야 합니다.'); }
        if ($variables instanceof \stdClass) { $variables = get_object_vars($variables); }
        if (!is_array($variables) || count($variables) > 16) { throw new \InvalidArgumentException('변수는 이름과 숫자로 이루어진 객체이며 최대 16개입니다.'); }
        $values = []; $fractions = []; $cells = 0;
        foreach ($variables as $name => $number) {
            if (!is_string($name) || !self::variableName($name)) { throw new \InvalidArgumentException('변수 이름은 영문·밑줄로 시작하는 영문·숫자·밑줄 1~16자이며 예약된 이름은 사용할 수 없습니다.'); }
            if (is_array($number)) {
                if (!array_is_list($number) || count($number) > 16) { throw new \InvalidArgumentException('리스트는 숫자가 차례로 들어 있는 길이 0~16의 배열이어야 합니다.'); }
                $values[$name] = []; $fractions[$name] = []; $cells += 17;
                foreach ($number as $item) { [$value, $exact] = self::bindingNumber($item); $values[$name][] = $value; $fractions[$name][] = $exact; }
            } else {
                [$values[$name], $fractions[$name]] = self::bindingNumber($number); $cells++;
            }
            if ($cells > 64) { throw new \InvalidArgumentException('변수는 숫자 1칸·리스트 17칸으로 총 64개의 RAM 예약 칸까지 사용할 수 있습니다.'); }
        }
        return ['values' => $values, 'fractions' => $fractions];
    }

    private static function bindingNumber(mixed $number): array
    {
        if ((!is_int($number) && !is_float($number)) || !is_finite($number) || abs($number) > 999999) { throw new \InvalidArgumentException('변수와 리스트 원소는 -999999~999999의 유한한 숫자여야 합니다.'); }
        $decimal = self::numberString($number);
        if (!preg_match('/\\A-?[0-9]+(?:\\.[0-9]{1,6})?\\z/D', $decimal)) { throw new \InvalidArgumentException('변수와 리스트 원소는 소수점 아래 최대 6자리의 숫자입니다.'); }
        $negative = str_starts_with($decimal, '-'); $unsigned = $negative ? substr($decimal, 1) : $decimal;
        [$whole, $fraction] = array_pad(explode('.', $unsigned), 2, '');
        $denominator = 10 ** strlen($fraction); $numerator = (int) $whole * $denominator + (int) $fraction;
        $exact = self::reduce($negative ? -$numerator : $numerator, $denominator);
        return [$exact['d'] === 1 ? $exact['n'] : $number, $exact];
    }

    private static function variableName(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,15}\z/D', $name) === 1 && !in_array($name, ['__proto__', 'prototype', 'constructor'], true);
    }

    private static function numberString(int|float $number): string
    {
        if ($number == 0) { return '0'; }
        if (is_int($number) || floor($number) === $number) { return (string) (int) $number; }
        // Use the shortest round-trippable decimal, independent of site php.ini precision.
        $precision = ini_get('serialize_precision');
        try { if ($precision !== '-1' && ini_set('serialize_precision', '-1') === false) { throw new \InvalidArgumentException('변수 값의 정확한 소수 표현을 확인하지 못했습니다.'); } $text = json_encode($number, JSON_THROW_ON_ERROR); }
        finally { if ($precision !== '-1' && $precision !== false) { ini_set('serialize_precision', $precision); } }
        $negative = str_starts_with($text, '-'); if ($negative) { $text = substr($text, 1); }
        if (str_contains(strtolower($text), 'e')) {
            [$mantissa, $exponent] = preg_split('/e/i', $text); [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
            $digits = $whole . $fraction; $point = strlen($whole) + (int) $exponent;
            $text = $point <= 0 ? '0.' . str_repeat('0', -$point) . $digits : ($point >= strlen($digits) ? $digits . str_repeat('0', $point - strlen($digits)) : substr($digits, 0, $point) . '.' . substr($digits, $point));
        }
        if (str_contains($text, '.')) { $text = rtrim(rtrim($text, '0'), '.'); }
        return ($negative ? '-' : '') . $text;
    }

    private function expression(int $depth): int
    {
        $left = $this->term($depth);
        while (true) {
            $this->space(); $operator = $this->source[$this->position] ?? '';
            if ($operator !== '+' && $operator !== '-') { return $left; }
            $this->position++; $right = $this->term($depth); $left = $this->operation($operator, $left, $right);
        }
    }

    private function term(int $depth): int
    {
        $left = $this->unary($depth);
        while (true) {
            $this->space(); $operator = $this->source[$this->position] ?? '';
            if ($operator !== '*' && $operator !== '/') { return $left; }
            $this->position++; $right = $this->unary($depth); $left = $this->operation($operator, $left, $right);
        }
    }

    private function unary(int $depth): int
    {
        if ($depth > 16) { $this->syntax('괄호와 단항 부호는 16겹까지 사용할 수 있습니다.'); }
        $this->space(); $character = $this->source[$this->position] ?? '';
        if ($character === '+' || $character === '-') {
            $this->position++; return $this->operation($character === '+' ? 'positive' : 'negative', $this->unary($depth + 1));
        }
        if ($character === '(') {
            $this->position++; $value = $this->expression($depth + 1); $this->space();
            if (($this->source[$this->position] ?? '') !== ')') { $this->syntax('닫는 괄호가 필요합니다.'); }
            $this->position++; return $value;
        }
        if (($character >= 'A' && $character <= 'Z') || ($character >= 'a' && $character <= 'z') || $character === '_') { return $this->variable(); }
        return $this->literal();
    }

    private function variable(): int
    {
        $start = $this->position;
        while (isset($this->source[$this->position]) && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789', $this->source[$this->position])) { $this->position++; }
        $name = substr($this->source, $start, $this->position - $start);
        if (!self::variableName($name)) { $this->syntax('변수 이름의 길이와 예약어를 확인하세요.'); }
        if (!array_key_exists($name, $this->variables)) { $this->syntax('변수 ' . $name . '의 값을 먼저 정해 주세요.'); }
        if (array_is_list($this->variables[$name])) { $this->syntax('리스트는 대괄호로 원소를 선택해서 읽거나 리스트 메서드로 변경하세요.'); }
        if (array_key_exists($name, $this->variableNodes)) { return $this->variableNodes[$name]; }
        $this->literalCount++; $this->nodes[] = ['literal' => $this->variables[$name], 'variable' => $name];
        return $this->variableNodes[$name] = count($this->nodes) - 1;
    }

    private function literal(): int
    {
        $start = $this->position;
        while ($this->digit($this->source[$this->position] ?? '')) { $this->position++; }
        $whole = substr($this->source, $start, $this->position - $start); $fraction = '';
        if (($this->source[$this->position] ?? '') === '.') {
            $this->position++; $fractionStart = $this->position;
            while ($this->digit($this->source[$this->position] ?? '')) { $this->position++; }
            $fraction = substr($this->source, $fractionStart, $this->position - $fractionStart);
            if ($fraction === '' || strlen($fraction) > 6) { $this->syntax('소수점 뒤에는 1~6자리 숫자를 입력하세요.'); }
        }
        if ($whole === '' && $fraction === '') { $this->syntax('숫자 또는 여는 괄호가 필요합니다.'); }
        $whole = ltrim($whole, '0');
        if (strlen($whole) > 6) { $this->syntax('입력 숫자는 0~999999 범위입니다.'); }
        $denominator = 10 ** strlen($fraction); $numerator = (int) $whole * $denominator + (int) $fraction;
        if ($numerator > 999999 * $denominator) { $this->syntax('입력 숫자는 0~999999 범위입니다.'); }
        $this->literalCount++; $this->nodes[] = ['literal' => self::reduce($numerator, $denominator)];
        return count($this->nodes) - 1;
    }

    private function operation(string $operator, int $left, ?int $right = null): int
    {
        if (++$this->operationCount > 32) { $this->syntax('단항 부호를 포함해 계산 연산은 32개까지 사용할 수 있습니다.'); }
        $this->nodes[] = ['operation' => $operator, 'left' => $left, 'right' => $right];
        return count($this->nodes) - 1;
    }

    private function digit(string $character): bool { return $character !== '' && $character >= '0' && $character <= '9'; }
    private function space(): void { while (isset($this->source[$this->position]) && str_contains(" \t\r\n\f\v", $this->source[$this->position])) { $this->position++; } }
    private function syntax(string $message): never { throw new \InvalidArgumentException('수식 ' . ($this->sourceOffset + $this->position + 1) . '번째: ' . $message); }

    private static function calculate(string $operator, array $left, ?array $right): array
    {
        if ($operator === 'positive') { return $left; }
        if ($operator === 'negative') { return self::reduce(-$left['n'], $left['d']); }
        if ($operator === '/' && $right['n'] === 0) { throw new \DivisionByZeroError(); }
        if ($operator === '+' || $operator === '-') {
            $a = self::multiply($left['n'], $right['d']); $b = self::multiply($right['n'], $left['d']);
            $numerator = self::add($a, $operator === '+' ? $b : -$b);
            $denominator = self::multiply($left['d'], $right['d']);
        } elseif ($operator === '*') {
            $numerator = self::multiply($left['n'], $right['n']); $denominator = self::multiply($left['d'], $right['d']);
        } else {
            $numerator = self::multiply($left['n'], $right['d']); $denominator = self::multiply($left['d'], $right['n']);
        }
        return self::reduce($numerator, $denominator);
    }

    private static function multiply(int $a, int $b): int
    {
        if ($a !== 0 && abs($b) > intdiv(self::CAP, abs($a))) { throw new \OverflowException(); }
        return $a * $b;
    }

    private static function add(int $a, int $b): int
    {
        if (($b > 0 && $a > self::CAP - $b) || ($b < 0 && $a < -self::CAP - $b)) { throw new \OverflowException(); }
        return $a + $b;
    }

    private static function reduce(int $numerator, int $denominator): array
    {
        if ($denominator < 0) { $numerator = -$numerator; $denominator = -$denominator; }
        $a = abs($numerator); $b = $denominator;
        while ($b !== 0) { $remainder = $a % $b; $a = $b; $b = $remainder; }
        return ['n' => intdiv($numerator, $a), 'd' => intdiv($denominator, $a)];
    }
}

/** New for/function syntax has its own parser so earlier source limits and timelines remain stable. */
final class AdvancedProgramValidator
{
    private array $tokens = [];
    private int $cursor = 0;
    private int $operations = 0;
    private int $statements = 0;
    private array $functions = [];
    private array $main = [];
    private array $usedGlobals = [];
    private array $requirements = [];
    private int $literalInputs = 0;
    private array $memory = [];
    private array $frames = [];
    private int $stackCells = 0;
    private int $calls = 0;
    private int $entries = 0;
    private int $time = 0;
    private int $serial = 0;
    private ?array $last = null;
    private ?int $stopAt = null;

    public function __construct(private readonly string $source, private readonly array $bindings, private readonly \Closure $calculate, private readonly \Closure $compare)
    {
        if ($source === '' || strlen($source) > 2048) { throw new \InvalidArgumentException('for·함수 프로그램은 1~2048자입니다.'); }
        $this->lex();
        $this->main = $this->sequence(0, null, false);
        if ($this->peek() !== null) { $this->syntax('예상하지 않은 기호입니다.'); }
        if ($this->main === []) { $this->syntax('실행할 문장을 입력하세요.'); }
        foreach ($this->functions as $name => &$function) {
            $locals = [];
            foreach ($function['body'] as $statement) {
                if ($statement['type'] === 'let') {
                    $local = $statement['name'];
                    if (isset($locals[$local]) || in_array($local, $function['params'], true) || isset($this->functions[$local])) { $this->syntax('매개변수·지역 변수·함수 이름은 중복할 수 없습니다.'); }
                    $locals[$local] = true;
                }
            }
            $function['locals'] = $locals;
        } unset($function);
    }

    public static function accepts(string $source): bool
    {
        if (preg_match('/\bfor[ \t\r\n\f\v]*\(|\bfunction[ \t\r\n\f\v]+|\blet[ \t\r\n\f\v]+[A-Za-z_]|\breturn(?:[ \t\r\n\f\v]|;)/', $source) === 1) { return true; }
        preg_match_all('/(?<![A-Za-z0-9_.])([A-Za-z_][A-Za-z0-9_]*)[ \t\r\n\f\v]*\(/', $source, $calls);
        foreach ($calls[1] as $name) { if (!in_array($name, ['if','while','append','insert','pop'], true)) { return true; } }
        return false;
    }

    private function syntax(string $message): never
    {
        throw new \InvalidArgumentException('프로그램 ' . (($this->peek()['start'] ?? strlen($this->source)) + 1) . '번째: ' . $message);
    }

    private static function name(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,15}\z/D', $name) === 1 && !in_array($name, ['__proto__','prototype','constructor','function','for','if','else','while','let','return'], true);
    }

    private function lex(): void
    {
        for ($position = 0, $length = strlen($this->source); $position < $length;) {
            $character = $this->source[$position]; $start = $position;
            if (str_contains(" \t\r\n\f\v", $character)) { $position++; continue; }
            if (($character >= '0' && $character <= '9') || ($character === '.' && ctype_digit($this->source[$position + 1] ?? ''))) {
                while (ctype_digit($this->source[$position] ?? '')) { $position++; }
                if (($this->source[$position] ?? '') === '.') {
                    $position++; $fractionStart = $position;
                    while (ctype_digit($this->source[$position] ?? '')) { $position++; }
                    if ($fractionStart === $position || $position - $fractionStart > 6) { $this->syntax('소수점 뒤에는 1~6자리 숫자가 필요합니다.'); }
                }
                $text = substr($this->source, $start, $position - $start); [$whole,$fraction] = array_pad(explode('.',$text),2,'');
                $whole = ltrim($whole,'0'); if (strlen($whole) > 6) { $this->syntax('숫자는 0~999999입니다.'); }
                $denominator = 10 ** strlen($fraction); $numerator = (int)$whole * $denominator + (int)$fraction;
                if ($numerator > 999999 * $denominator) { $this->syntax('숫자는 0~999999입니다.'); }
                $a = $numerator; $b = $denominator; while ($b !== 0) { [$a,$b] = [$b,$a % $b]; }
                $exact = ['n'=>intdiv($numerator,$a ?: 1),'d'=>intdiv($denominator,$a ?: 1)];
                $this->tokens[] = ['text'=>$text,'kind'=>'number','start'=>$start,'end'=>$position,'value'=>$exact]; $this->literalInputs++; continue;
            }
            if (str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_',$character)) {
                $position++; while (isset($this->source[$position]) && str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789',$this->source[$position])) { $position++; }
                $text = substr($this->source,$start,$position-$start);
                if (strlen($text)>16 || in_array($text,['__proto__','prototype','constructor'],true)) { $this->syntax('이름의 길이와 예약어를 확인하세요.'); }
                $this->tokens[]=['text'=>$text,'kind'=>'identifier','start'=>$start,'end'=>$position]; continue;
            }
            $pair=substr($this->source,$position,2);
            if(in_array($pair,['<=','>=','==','!='],true)){$position+=2;$this->tokens[]=['text'=>$pair,'kind'=>'symbol','start'=>$start,'end'=>$position];continue;}
            if(!str_contains('+-*/=<>()[\]{};,.',$character)){$this->syntax('지원하는 수식·제어·함수 문법만 사용하세요.');}
            $this->tokens[]=['text'=>$character,'kind'=>'symbol','start'=>$start,'end'=>++$position];
        }
    }

    private function peek(int $offset=0): ?array { return $this->tokens[$this->cursor+$offset] ?? null; }
    private function take(): array { $token=$this->peek(); if($token===null)$this->syntax('값이나 기호가 필요합니다.');$this->cursor++;return $token; }
    private function expect(string $text): array { if(($this->peek()['text']??null)!==$text)$this->syntax($text.' 기호가 필요합니다.');return $this->take(); }
    private function identifier(): string { $token=$this->take();if($token['kind']!=='identifier'||!self::name($token['text']))$this->syntax('사용할 수 없는 이름입니다.');return $token['text']; }
    private function counted(): void { if(++$this->statements>64)$this->syntax('모든 선언·헤더·본문을 합해 문장은 64개까지입니다.'); }
    private function operation(): void { if(++$this->operations>128)$this->syntax('산술 연산은 전체 128개까지입니다.'); }
    private function sequence(int $depth, ?string $function, bool $closing): array
    {
        $body=[];
        while($this->peek()!==null&&(!$closing||$this->peek()['text']!=='}')){
            if($this->peek()['text']===';')$this->syntax('빈 문장은 사용할 수 없습니다.');
            $statement=$this->statement($depth,$function);$body[]=$statement;
            if(($this->peek()['text']??null)===';'){$this->take();continue;}
            if($this->peek()===null||$closing&&$this->peek()['text']==='}')break;
            if(in_array($statement['type'],['if','while','for','function'],true))continue;
            $gap=substr($this->source,$statement['end'],$this->peek()['start']-$statement['end']);
            if(!str_contains($gap,"\r")&&!str_contains($gap,"\n"))$this->syntax('문장 사이에는 세미콜론이나 줄바꿈이 필요합니다.');
        }
        if($closing)$this->expect('}');
        return $body;
    }
    private function block(int $depth, ?string $function): array { $this->expect('{');return $this->sequence($depth,$function,true); }
    private function comparison(): array
    {
        $left=$this->add(0);$operator=$this->take()['text'];
        if(!in_array($operator,['<','<=','>','>=','==','!='],true))$this->syntax('하나의 비교 연산이 필요합니다.');
        return ['left'=>$left,'right'=>$this->add(0),'operator'=>$operator];
    }
    private function statement(int $depth, ?string $function): array
    {
        $this->counted();$token=$this->peek();$word=$token['text'];
        if($word==='function'){
            if($function!==null||$depth!==0)$this->syntax('함수는 프로그램 맨 바깥에서만 선언하세요.');
            $this->take();$name=$this->identifier();
            if(isset($this->functions[$name])||array_key_exists($name,$this->bindings['fractions']))$this->syntax('함수 이름이 다른 함수나 초기 변수와 겹칩니다.');
            $this->expect('(');$params=[];
            if(($this->peek()['text']??null)!==')'){do{$parameter=$this->identifier();if(in_array($parameter,$params,true))$this->syntax('매개변수 이름이 중복됩니다.');$params[]=$parameter;if(($this->peek()['text']??null)!==',')break;$this->take();}while(true);}
            $this->expect(')');if(count($params)>8)$this->syntax('함수 매개변수는 최대 8개입니다.');
            $this->functions[$name]=['params'=>$params,'body'=>[]];
            $body=$this->block(0,$name);$this->functions[$name]['body']=$body;
            return ['type'=>'function','name'=>$name,'end'=>$this->tokens[$this->cursor-1]['end']];
        }
        if(in_array($word,['if','while','for'],true)&&($this->peek(1)['text']??null)==='('){
            if($depth>=4)$this->syntax('제어 블록은 4겹까지입니다.');$this->take();$this->expect('(');
            $init=null;$update=null;if($word==='for'){$this->counted();$init=$this->assignmentHeader();$this->expect(';');}
            $condition=$this->comparison();
            if($word==='for'){$this->expect(';');$this->counted();$update=$this->assignmentHeader();}
            $this->expect(')');$body=$this->block($depth+1,$function);$otherwise=[];
            if($word==='if'&&($this->peek()['text']??null)==='else'){$this->take();$otherwise=$this->block($depth+1,$function);}
            return ['type'=>$word,...$condition,'body'=>$body,'otherwise'=>$otherwise,'init'=>$init,'update'=>$update,'end'=>$this->tokens[$this->cursor-1]['end']];
        }
        if($word==='let'){
            if($function===null||$depth!==0)$this->syntax('let은 함수의 직접 본문에서만 선언하세요. 블록·main·for let은 지원하지 않습니다.');
            $this->take();$name=$this->identifier();$this->expect('=');$value=$this->add(0);
            return ['type'=>'let','name'=>$name,'value'=>$value,'end'=>$value['end']];
        }
        if($word==='return'){
            if($function===null)$this->syntax('return은 함수 안에서만 사용할 수 있습니다.');$this->take();
            $value=in_array($this->peek()['text']??null,[';','}'],true)?null:$this->add(0);
            return ['type'=>'return','value'=>$value,'end'=>$value['end']??$token['end']];
        }
        if($token['kind']==='identifier'&&($this->peek(1)['text']??null)==='.'&&($this->peek(2)['text']??null)!=='length'){
            $name=$this->identifier();$this->expect('.');$method=$this->identifier();
            if(!in_array($method,['append','insert','pop'],true))$this->syntax('지원하는 리스트 메서드가 아닙니다.');
            $args=$this->arguments();
            if($method==='append'&&count($args)!==1||$method==='insert'&&count($args)!==2||$method==='pop'&&count($args)>1)$this->syntax('리스트 메서드의 인수 개수를 확인하세요.');
            return ['type'=>'mutation','name'=>$name,'method'=>$method,'args'=>$args,'end'=>$this->tokens[$this->cursor-1]['end']];
        }
        $saved=$this->cursor;$ops=$this->operations;$target=null;
        if($token['kind']==='identifier'){
            $target=$this->reference(0);
            if(($this->peek()['text']??null)==='='){
                if($target['type']==='length')$this->syntax('length는 읽기 전용입니다.');$this->take();$value=$this->add(0);
                return ['type'=>'assignment','target'=>$target,'value'=>$value,'end'=>$value['end']];
            }$this->cursor=$saved;$this->operations=$ops;
        }
        $value=$this->add(0);return ['type'=>'expression','value'=>$value,'end'=>$value['end']];
    }
    private function assignmentHeader(): array
    {
        if(($this->peek()['kind']??null)!=='identifier'||($this->peek()['text']??null)==='let')$this->syntax('for 헤더에는 기존 변수의 대입문이 필요합니다.');
        $target=$this->reference(0);if($target['type']==='length')$this->syntax('length는 읽기 전용입니다.');$this->expect('=');$value=$this->add(0);
        return ['type'=>'assignment','target'=>$target,'value'=>$value,'end'=>$value['end']];
    }
    private function arguments(): array
    {
        $this->expect('(');$args=[];
        if(($this->peek()['text']??null)!==')'){do{$args[]=$this->add(0);if(($this->peek()['text']??null)!==',')break;$this->take();}while(true);}
        $this->expect(')');return $args;
    }
    private function reference(int $depth): array
    {
        $token=$this->take();if($token['kind']!=='identifier')$this->syntax('변수 이름이 필요합니다.');$name=$token['text'];
        if(!self::name($name))$this->syntax('사용할 수 없는 이름입니다.');
        if(($this->peek()['text']??null)==='['){if($depth>=16)$this->syntax('표현식 중첩은 16겹까지입니다.');$this->take();$index=$this->add($depth+1);$end=$this->expect(']')['end'];return ['type'=>'index','name'=>$name,'index'=>$index,'end'=>$end];}
        if(($this->peek()['text']??null)==='.'){ $this->take();$this->expect('length');return ['type'=>'length','name'=>$name,'end'=>$this->tokens[$this->cursor-1]['end']];}
        return ['type'=>'ref','name'=>$name,'end'=>$token['end']];
    }
    private function unary(int $depth): array
    {
        if($depth>16)$this->syntax('표현식 중첩은 16겹까지입니다.');$token=$this->peek();if($token===null)$this->syntax('계산할 값이 필요합니다.');
        if(in_array($token['text'],['+','-'],true)){$this->take();$this->operation();$value=$this->unary($depth+1);return ['type'=>'unary','operator'=>$token['text']==='+'?'positive':'negative','operand'=>$value,'end'=>$value['end']];}
        if($token['text']==='('){$this->take();$value=$this->add($depth+1);$value['end']=$this->expect(')')['end'];return $value;}
        if($token['kind']==='number'){$this->take();return ['type'=>'literal','value'=>$token['value'],'end'=>$token['end']];}
        if($token['kind']==='identifier'&&($this->peek(1)['text']??null)==='('){$name=$this->identifier();$args=$this->arguments();return ['type'=>'call','name'=>$name,'args'=>$args,'end'=>$this->tokens[$this->cursor-1]['end']];}
        return $this->reference($depth);
    }
    private function product(int $depth): array
    {
        $left=$this->unary($depth);while(in_array($this->peek()['text']??null,['*','/'],true)){$operator=$this->take()['text'];$this->operation();$right=$this->unary($depth);$left=['type'=>'binary','operator'=>$operator,'left'=>$left,'right'=>$right,'end'=>$right['end']];}return $left;
    }
    private function add(int $depth): array
    {
        $left=$this->product($depth);while(in_array($this->peek()['text']??null,['+','-'],true)){$operator=$this->take()['text'];$this->operation();$right=$this->product($depth);$left=['type'=>'binary','operator'=>$operator,'left'=>$left,'right'=>$right,'end'=>$right['end']];}return $left;
    }

    private function declared(string $name, ?string $function, array $active): void
    {
        if($function!==null){
            $prototype=$this->functions[$function];
            if(in_array($name,$prototype['params'],true)||isset($prototype['locals'][$name])){
                return; // The binding is lexically known; an actual read/write checks initialization.
            }
        }
        if(!array_key_exists($name,$this->bindings['fractions']))$this->syntax('변수 '.$name.'의 초기값이 필요합니다.');
        $this->usedGlobals[$name]=true;
    }
    private function localName(string $name, ?string $function): bool
    {
        return $function!==null&&(in_array($name,$this->functions[$function]['params'],true)||isset($this->functions[$function]['locals'][$name]));
    }
    private function requireKind(string $name, string $kind, ?string $function): void
    {
        if($kind==='any')return;
        if($function!==null&&in_array($name,$this->functions[$function]['params'],true)){
            $old=$this->requirements[$function][$name]??null;
            if($old!==null&&$old!==$kind)$this->syntax('매개변수를 숫자와 리스트로 동시에 사용할 수 없습니다.');
            $this->requirements[$function][$name]=$kind;return;
        }
        $actual=$this->localName($name,$function)?'number':(array_is_list($this->bindings['fractions'][$name])?'list':'number');
        if($actual!==$kind)$this->syntax('숫자와 리스트의 사용 위치를 확인하세요.');
    }
    private function validateExpression(array $node, ?string $function, array $active, string $kind='number'): void
    {
        if($node['type']==='ref'){$this->declared($node['name'],$function,$active);$this->requireKind($node['name'],$kind,$function);return;}
        if(in_array($node['type'],['index','length'],true)){
            $this->declared($node['name'],$function,$active);$this->requireKind($node['name'],'list',$function);
            if($node['type']==='index')$this->validateExpression($node['index'],$function,$active);
        }elseif($node['type']==='call'){
            if(!isset($this->functions[$node['name']]))$this->syntax('정의하지 않은 함수 '.$node['name'].'입니다.');
            $params=$this->functions[$node['name']]['params'];if(count($params)!==count($node['args']))$this->syntax('함수 인수 개수가 매개변수와 다릅니다.');
            foreach($node['args'] as $index=>$argument)$this->validateExpression($argument,$function,$active,$this->requirements[$node['name']][$params[$index]]??'any');
        }elseif($node['type']==='unary')$this->validateExpression($node['operand'],$function,$active);
        elseif($node['type']==='binary'){$this->validateExpression($node['left'],$function,$active);$this->validateExpression($node['right'],$function,$active);}
        if($kind==='list')$this->syntax('이 위치에는 기존 리스트의 참조가 필요합니다.');
    }
    private function validateBody(array $body, ?string $function, array &$active, bool $top=true): void
    {
        foreach($body as $position=>$statement){
            $type=$statement['type'];
            if($type==='function')continue;
            if($type==='let'){$this->validateExpression($statement['value'],$function,$active);$active[$statement['name']]=true;}
            elseif($type==='return'){if($statement['value']!==null)$this->validateExpression($statement['value'],$function,$active);}
            elseif($type==='assignment'){$this->validateExpression($statement['target'],$function,$active);$this->validateExpression($statement['value'],$function,$active);}
            elseif(in_array($type,['if','while','for'],true)){
                if($type==='for'){$copy=$active;$this->validateBody([$statement['init']],$function,$copy,false);}
                $this->validateExpression($statement['left'],$function,$active);$this->validateExpression($statement['right'],$function,$active);
                $copy=$active;$this->validateBody($statement['body'],$function,$copy,false);
                if($type==='if'){$copy=$active;$this->validateBody($statement['otherwise'],$function,$copy,false);}
                if($type==='for'){$copy=$active;$this->validateBody([$statement['update']],$function,$copy,false);}
            }elseif($type==='mutation'){
                $this->declared($statement['name'],$function,$active);$this->requireKind($statement['name'],'list',$function);
                foreach($statement['args'] as $argument)$this->validateExpression($argument,$function,$active);
            }else{
                $call=$statement['value']['type']==='call';
                if(!$call&&($function!==null||!$top||$position!==count($body)-1))$this->syntax('숫자 표현식은 main의 마지막 문장에만 놓으세요.');
                $this->validateExpression($statement['value'],$function,$active);
            }
        }
    }
    private static function hasCall(array $node): bool
    {
        return match($node['type']){
            'call'=>true,'unary'=>self::hasCall($node['operand']),'binary'=>self::hasCall($node['left'])||self::hasCall($node['right']),'index'=>self::hasCall($node['index']),default=>false,
        };
    }
    private static function expressionCells(array $node): int
    {
        return match($node['type']){
            'call'=>1+array_sum(array_map(self::expressionCells(...),$node['args'])),
            'unary'=>1+self::expressionCells($node['operand']),
            'binary'=>1+self::expressionCells($node['left'])+self::expressionCells($node['right']),
            'index'=>self::expressionCells($node['index']),default=>0,
        };
    }
    private static function bodyCells(array $body): int
    {
        $cells=0;
        foreach($body as $s){
            if(in_array($s['type'],['if','while','for'],true)){
                $cells+=self::expressionCells($s['left'])+self::expressionCells($s['right'])+(self::hasCall($s['right'])?1:0)+self::bodyCells($s['body']);
                if($s['type']==='if')$cells+=self::bodyCells($s['otherwise']);
                if($s['type']==='for')$cells+=self::bodyCells([$s['init'],$s['update']]);
            }elseif($s['type']==='assignment')$cells+=self::expressionCells($s['target'])+self::expressionCells($s['value']);
            elseif(in_array($s['type'],['let','return','expression'],true)&&$s['value']!==null)$cells+=self::expressionCells($s['value']);
            elseif($s['type']==='mutation'){$cells+=array_sum(array_map(self::expressionCells(...),$s['args']));if(count($s['args'])===2&&self::hasCall($s['args'][1]))$cells++;}
        }return $cells;
    }
    private function validate(): void
    {
        foreach($this->functions as $name=>$function){
            if(isset($this->functions[$name]['params']))foreach($function['params'] as $param)if(isset($this->functions[$param]))$this->syntax('매개변수 이름이 함수 이름과 겹칩니다.');
            $this->requirements[$name]=[];
        }
        for($pass=0;$pass<129;$pass++){
            $before=$this->requirements;
            foreach($this->functions as $name=>$function){$active=array_fill_keys($function['params'],true);$this->validateBody($function['body'],$name,$active);}
            $active=[];$this->validateBody($this->main,null,$active);
            if($before===$this->requirements)break;
        }
        foreach($this->functions as $name=>&$function){
            $function['cells']=1+count($function['params'])+count($function['locals'])+self::bodyCells($function['body']);
            if($function['cells']>128)$this->syntax('한 함수의 호출 프레임은 128칸을 넘을 수 없습니다.');
        }unset($function);
    }

    private function tick(int $count=1): void
    {
        for($index=0;$index<$count;$index++){if($this->stopAt!==null&&$this->time>=$this->stopAt)throw new AdvancedPauseSignal();if($this->time>=2047){$this->time=2048;throw new \DomainException('step-limit');}$this->time++;}
    }
    private function descriptor(string $name): array
    {
        $frame=$this->frames===[]?null:$this->frames[count($this->frames)-1];
        if($frame!==null&&(in_array($name,$this->functions[$frame['function']]['params'],true)||isset($this->functions[$frame['function']]['locals'][$name])))return ['type'=>'binding','frame'=>$frame['id'],'name'=>$name];
        return ['type'=>'binding','frame'=>null,'name'=>$name];
    }
    private function frameIndex(int $id): int
    {
        foreach($this->frames as $index=>$frame)if($frame['id']===$id)return $index;
        throw new \DomainException('type-error');
    }
    private static function immediate(array $value): array { return ['type'=>'value','value'=>$value]; }
    private function any(array $reference): array
    {
        if($reference['type']==='value')return ['kind'=>'number','value'=>$reference['value']];
        if($reference['type']==='element')return ['kind'=>'number','value'=>$this->memory[$reference['name']]['slots'][$reference['index']]];
        if($reference['type']==='length'){$list=$this->listName($reference['binding']);return ['kind'=>'number','value'=>['n'=>$this->memory[$list]['length'],'d'=>1]];}
        if($reference['type']==='void')throw new \DomainException('void-return');
        if($reference['frame']!==null){
            $value=$this->frames[$this->frameIndex($reference['frame'])]['values'][$reference['name']]??null;
            if($value===null)throw new \DomainException('uninitialized-local');return $value;
        }
        $value=$this->memory[$reference['name']];
        return isset($value['length'])?['kind'=>'list','name'=>$reference['name']]:['kind'=>'number','value'=>$value];
    }
    private function numeric(array $reference): array
    {
        $value=$this->any($reference);if($value['kind']!=='number'||$value['value']===null)throw new \DomainException('type-error');return $value['value'];
    }
    private function listName(array $reference): string
    {
        $value=$this->any($reference);if($value['kind']!=='list')throw new \DomainException('type-error');return $value['name'];
    }
    private function write(array $reference,array $value,bool $initialize=false): void
    {
        if($reference['type']==='element'){
            if($reference['index']<0||$reference['index']>=$this->memory[$reference['name']]['length'])throw new \DomainException('index-range');
            $this->memory[$reference['name']]['slots'][$reference['index']]=$value;return;
        }
        if($reference['frame']!==null){$index=$this->frameIndex($reference['frame']);if(!$initialize&&$this->frames[$index]['values'][$reference['name']]===null)throw new \DomainException('uninitialized-local');$this->frames[$index]['values'][$reference['name']]=['kind'=>'number','value'=>$value];return;}
        if(isset($this->memory[$reference['name']]['length']))throw new \DomainException('type-error');
        $this->memory[$reference['name']]=$value;
    }
    private function resolve(array $node): array
    {
        $index=$this->value($node['index']);$this->tick();$exact=$this->numeric($index);$list=$this->listName($this->descriptor($node['name']));$this->tick();
        if($exact['d']!==1)throw new \DomainException('index-not-integer');
        if($exact['n']<0||$exact['n']>=$this->memory[$list]['length'])throw new \DomainException('index-range');
        return ['type'=>'element','name'=>$list,'index'=>$exact['n']];
    }
    private function value(array $node,bool $used=true): array
    {
        if($node['type']==='literal')return self::immediate($node['value']);
        if($node['type']==='ref')return $this->descriptor($node['name']);
        if($node['type']==='length')return ['type'=>'length','binding'=>$this->descriptor($node['name'])];
        if($node['type']==='index')return $this->resolve($node);
        if($node['type']==='call')return $this->invoke($node,$used);
        $first=$this->value($node['type']==='unary'?$node['operand']:$node['left']);$second=null;
        if($node['type']==='binary'){
            if(self::hasCall($node['right'])){$this->tick();$first=self::immediate($this->numeric($first));}
            $second=$this->value($node['right']);
        }
        $this->tick();$this->tick();$left=$this->numeric($first);$right=$second===null?null:$this->numeric($second);$this->tick();
        try{$result=($this->calculate)($node['operator'],$left,$right);}
        catch(\DivisionByZeroError){throw new \DomainException('division-by-zero');}
        catch(\OverflowException){throw new \DomainException('range');}
        $this->tick();return self::immediate($result);
    }
    private function assign(array $statement): void
    {
        $target=$statement['type']==='let'?$this->descriptor($statement['name']):($statement['target']['type']==='index'?$this->resolve($statement['target']):$this->descriptor($statement['target']['name']));
        $reference=$this->value($statement['value']);
        if(in_array($statement['value']['type'],['unary','binary'],true))$number=$this->numeric($reference);
        else{$this->tick();$this->tick();$number=$this->numeric($reference);$this->tick();}
        $this->write($target,$number,$statement['type']==='let');
        if($this->frames===[]&&$statement['type']!=='let')$this->last=['kind'=>'number','value'=>$number];
    }
    private function condition(array $statement): bool
    {
        $this->tick();$left=$this->value($statement['left']);
        if(self::hasCall($statement['right'])){$this->tick();$left=self::immediate($this->numeric($left));}
        $right=$this->value($statement['right']);$this->tick();$a=$this->numeric($left);$b=$this->numeric($right);$this->tick();
        $comparison=($this->compare)($a,$b);$this->tick();
        return match($statement['operator']){'<'=>$comparison<0,'<='=>$comparison<=0,'>'=>$comparison>0,'>='=>$comparison>=0,'=='=>$comparison===0,'!='=>$comparison!==0};
    }
    private function mutate(array $statement): void
    {
        $this->tick();$references=[];
        foreach($statement['args'] as $index=>$argument){
            $references[]=$this->value($argument);
            if($index===0&&count($statement['args'])===2&&self::hasCall($statement['args'][1])){$this->tick();$references[0]=self::immediate($this->numeric($references[0]));}
        }
        $this->tick();$name=$this->listName($this->descriptor($statement['name']));$length=$this->memory[$name]['length'];$method=$statement['method'];
        $raw=$method==='append'?['n'=>$length,'d'=>1]:($references===[]?['n'=>$length-1,'d'=>1]:$this->numeric($references[0]));
        $prepared=$method==='pop'?null:$this->numeric($references[$method==='append'?0:1]);$this->tick();
        if($raw['d']!==1)throw new \DomainException('index-not-integer');$index=$raw['n'];
        if($index<0||$index>($method==='pop'?$length-1:$length))throw new \DomainException('index-range');
        if($method!=='pop'&&$length>=16)throw new \DomainException('list-capacity');
        if($method==='pop'){
            $this->tick();
            for($at=$index;$at<$length-1;$at++){$this->tick();$buffer=$this->memory[$name]['slots'][$at+1];$this->tick();$this->memory[$name]['slots'][$at]=$buffer;}
            $this->tick();$this->memory[$name]['slots'][$length-1]=null;$this->tick();$this->memory[$name]['length']=$length-1;
        }else{
            for($at=$length;$at>$index;$at--){$this->tick();$buffer=$this->memory[$name]['slots'][$at-1];$this->tick();$this->memory[$name]['slots'][$at]=$buffer;}
            $this->tick();$this->memory[$name]['slots'][$index]=$prepared;$this->tick();$this->memory[$name]['length']=$length+1;
        }
        if($this->frames===[])$this->last=['kind'=>'list','name'=>$name];
    }
    private function invoke(array $node,bool $used): array
    {
        $this->tick();$arguments=[];
        foreach($node['args'] as $argument){$reference=$this->value($argument);$this->tick();$arguments[]=$this->any($reference);}
        $prototype=$this->functions[$node['name']];$this->tick();
        if($this->calls>=128)throw new \DomainException('call-limit');
        if(count($this->frames)>=8)throw new \DomainException('call-depth-limit');
        if($this->stackCells+$prototype['cells']>128)throw new \DomainException('stack-limit');
        $this->calls++;$values=array_fill_keys([...$prototype['params'],...array_keys($prototype['locals'])],null);
        $this->frames[]=['id'=>++$this->serial,'function'=>$node['name'],'values'=>$values,'cells'=>$prototype['cells'],'base'=>$this->stackCells];$this->stackCells+=$prototype['cells'];
        foreach($prototype['params'] as $index=>$name){$this->tick();$this->frames[count($this->frames)-1]['values'][$name]=$arguments[$index];}
        $returned=null;
        try{$this->run($prototype['body']);$this->tick();}
        catch(AdvancedReturnSignal $signal){$returned=$signal->value;}
        $this->tick();array_pop($this->frames);$this->stackCells-=$prototype['cells'];$this->tick();
        if($returned===null){if($used)throw new \DomainException('void-return');return ['type'=>'void'];}
        return self::immediate($returned);
    }
    private function run(array $body): void
    {
        foreach($body as $statement){
            $type=$statement['type'];
            if($type==='function')continue;
            if($type==='assignment'||$type==='let')$this->assign($statement);
            elseif($type==='return'){
                $this->tick();$value=null;
                if($statement['value']!==null){$reference=$this->value($statement['value']);$this->tick();$value=$this->numeric($reference);}
                throw new AdvancedReturnSignal($value);
            }elseif($type==='if')$this->run($this->condition($statement)?$statement['body']:$statement['otherwise']);
            elseif($type==='while'||$type==='for'){
                if($type==='for')$this->assign($statement['init']);
                while($this->condition($statement)){
                    if($this->entries>=128){$this->tick();throw new \DomainException('loop-limit');}
                    $this->entries++;$this->run($statement['body']);if($type==='for')$this->assign($statement['update']);$this->tick();
                }
            }elseif($type==='mutation')$this->mutate($statement);
            else{
                $reference=$this->value($statement['value'],$statement['value']['type']!=='call');
                if($this->frames===[]&&$reference['type']!=='void')$this->last=['kind'=>'number','value'=>$this->numeric($reference)];
            }
        }
    }
    public function analyze(bool $details=false,?int $cursor=null): array
    {
        $this->validate();
        foreach($this->bindings['fractions'] as $name=>$value)$this->memory[$name]=array_is_list($value)?['length'=>count($value),'slots'=>array_pad($value,16,null)]:$value;
        $inputs=$this->literalInputs;foreach($this->usedGlobals as $name=>$_){$value=$this->bindings['fractions'][$name];$inputs+=array_is_list($value)?count($value)+1:1;}$this->time=$inputs;$fault=null;$paused=false;$this->stopAt=$cursor;
        if($cursor!==null&&$cursor<$inputs)throw new \InvalidArgumentException('내부 RAM 진단 커서는 초기 입력 이후여야 합니다.');
        try{$this->run($this->main);if($this->last!==null)$this->tick(2);}
        catch(AdvancedPauseSignal){$paused=true;}
        catch(\DomainException $error){$fault=$error->getMessage();}
        $result=$paused||$fault!==null||$this->last===null?null:($this->last['kind']==='list'?array_slice($this->memory[$this->last['name']]['slots'],0,$this->memory[$this->last['name']]['length']):$this->last['value']);
        $analysis=['literalCount'=>$inputs,'operationCount'=>$this->operations,'end'=>$this->time,'fault'=>$fault,'result'=>$result];
        $frames=array_map(function(array $frame):array{$fn=$this->functions[$frame['function']];return ['function'=>$frame['function'],'base'=>$frame['base'],'cells'=>$frame['cells'],'params'=>(object)array_intersect_key($frame['values'],array_fill_keys($fn['params'],true)),'locals'=>(object)array_intersect_key($frame['values'],$fn['locals'])];},$this->frames);
        return $details?['analysis'=>$analysis,'memory'=>array_intersect_key($this->memory,$this->usedGlobals),'bodyEntries'=>$this->entries,'calls'=>$this->calls,'stackCells'=>$this->stackCells,'depth'=>count($this->frames),'frames'=>$frames,'time'=>$this->time]:$analysis;
    }
}
final class AdvancedReturnSignal extends \Exception
{
    public function __construct(public readonly ?array $value) { parent::__construct('function-return'); }
}
final class AdvancedPauseSignal extends \Exception {}
