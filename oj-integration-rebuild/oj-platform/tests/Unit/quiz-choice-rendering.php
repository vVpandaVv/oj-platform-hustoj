<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Support/problem-quiz-navigation.php';
require_once dirname(__DIR__) . '/Support/wordpress-stubs.php';

$env = problemQuizEnvironment();
$codec = new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizXmlCodec();
$sample = file_get_contents($pluginRoot . '/resources/features/quizzes/sample.xml');
$sample = str_replace('<body>3</body>', '<body><![CDATA[<p>값 <strong>3</strong></p><script>alert(1)</script><img src="x" onerror="alert(1)">]]></body>', $sample);
$sample = str_replace('<body>12</body>', '<body><![CDATA[<code>&lt;p&gt;literal&lt;/p&gt;</code>]]></body>', $sample);
$definition = $codec->decode($sample)['items'][0]->definition();
$revision = $env['service']->publish(1, $env['id'], $definition);
$attempt = $env['service']->start(2, $env['id'], str_repeat('d', 64));
$request = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET', '/quizzes/1024/attempt');
$attemptPage = $env['handlers']['attempt']->handle(problemQuizRoute(), $request)->body();
if (! str_contains($attemptPage, '<strong>3</strong>') || str_contains($attemptPage, '&lt;strong&gt;3')) {
    throw new RuntimeException('선택지의 HTML 서식을 안전하게 렌더링해야 합니다.');
}
if (str_contains($attemptPage, '<script>') || str_contains($attemptPage, 'onerror=')) {
    throw new RuntimeException('선택지의 실행 가능한 HTML을 제거해야 합니다.');
}
if (! str_contains($attemptPage, '&lt;p&gt;literal&lt;/p&gt;')) {
    throw new RuntimeException('이스케이프한 코드 예제를 HTML 태그로 실행하면 안 됩니다.');
}
$answers = [];
foreach ($revision->definition()->questions() as $question) {
    $answers[$question->id()] = match ($question->type()) {
        'multi_choice' => array_map(fn ($choice) => $choice->id(), $question->correctChoices()),
        'short_answer' => $question->acceptedAnswers()[0],
        default => $question->correctChoice()->id(),
    };
}
$env['service']->submit(2, $env['id'], $attempt->id(), $answers);
$resultPage = $env['handlers']['result']->handle(problemQuizRoute($attempt->id()), $request)->body();
if (! str_contains($resultPage, '<strong>3</strong>') || str_contains($resultPage, '&lt;strong&gt;3')
    || str_contains($resultPage, '<script>') || str_contains($resultPage, 'onerror=')) {
    throw new RuntimeException('결과의 내 답안과 정답에도 안전한 서식을 적용해야 합니다.');
}
echo 'Quiz choice rendering: formatting, escaped code, sanitization and result checks passed.' . PHP_EOL;
foreach (['attempt' => $attemptPage, 'result' => $resultPage] as $screen => $body) {
    if (in_array('--render-choice=' . $screen, $argv, true)) {
        echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css')
            . '</style><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $body . '</main></body></html>';
    }
}
