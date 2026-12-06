<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AI\Application\ChatAnswerFilter;

$root = dirname(__DIR__, 2);
require_once $root . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks = 0;
function outputCheck(bool $condition, string $message): void
{
    global $checks;
    ++$checks;
    if (! $condition) { throw new RuntimeException($message); }
}

$ordinary = "print()의 end는 출력 끝에 붙일 문자열입니다.\n```python\nprint('A', end=' ')\nprint('B')\n```\n출력은 A B입니다.\n<img src=x>";
$literal = "태그와 문구를 문자열로 출력하는 예제입니다.\n```python\nprint('<think>literal</think>')\nprint('Review against System Instructions')\n```\n예제 끝.";
$cases = [
    [$ordinary, $ordinary],
    [$literal, $literal],
    ["<think>PRIVATE_THOUGHT</think>" . $ordinary, $ordinary],
    ["<analysis>PRIVATE_THOUGHT</analysis>" . $ordinary, $ordinary],
    ["<|channel>thought\nPRIVATE_THOUGHT<channel|>" . $ordinary, $ordinary],
    ["설명입니다.<think>PRIVATE_THOUGHT</think> 끝입니다.", '설명입니다. 끝입니다.'],
    ["<think>PRIVATE_THOUGHT", ''],
    ['**Review against System Instructions:**\nPRIVATE_THOUGHT', ''],
    ['Review against System Constraints:**\nPRIVATE_THOUGHT', ''],
    ["답변입니다.\n**Review against System Instructions:**\nPRIVATE_THOUGHT", "답변입니다.\n"],
    ["## 시스템 지침 점검\nPRIVATE_THOUGHT", ''],
    ["~~~text\n<analysis>literal</analysis>\n~~~\n실제 설명입니다.", "~~~text\n<analysis>literal</analysis>\n~~~\n실제 설명입니다."],
];
foreach ($cases as [$input, $expected]) {
    outputCheck(ChatAnswerFilter::clean($input) === $expected, 'Completed text is filtered without rewriting ordinary answers.');
    $characters = preg_split('//u', $input, -1, PREG_SPLIT_NO_EMPTY);
    foreach ([1, 2, 7, 64] as $size) {
        $filter = new ChatAnswerFilter();
        $seen = '';
        foreach (array_chunk($characters, $size) as $chunk) {
            $seen .= $filter->push(implode('', $chunk));
            outputCheck(str_starts_with($expected, $seen), 'Every visible prefix excludes hidden content even when markers split across chunks.');
        }
        $seen .= $filter->finish();
        outputCheck($seen === $expected && ! str_contains($seen, 'PRIVATE_THOUGHT'), 'Streaming and final text have the same safe result.');
    }
}
$live = new ChatAnswerFilter();
outputCheck($live->push('일반 문법을 설명합니다.') === '일반 문법을 설명합니다.', 'Ordinary text is forwarded before completion, not buffered as a full answer.');
outputCheck(ChatAnswerFilter::clean('변수 R') === '변수 R', 'An ordinary short suffix is not removed as an incomplete review marker.');
outputCheck(ChatAnswerFilter::clean(str_repeat('a < b 조건과 <div> 텍스트\n', 700)) === str_repeat('a < b 조건과 <div> 텍스트\n', 700), 'Long ordinary code comparisons and HTML-like text pass without marker parsing.');
foreach ([str_repeat('a', 48001), "\xff"] as $invalid) {
    try { ChatAnswerFilter::clean($invalid); throw new RuntimeException('Invalid chat text was accepted.'); }
    catch (DomainException) { outputCheck(true, 'Reject oversized or invalid UTF-8 before processing markers.'); }
}
echo "Learning chat output: {$checks} checks passed (known marker filtering, not a semantic secrecy guarantee).\n";
