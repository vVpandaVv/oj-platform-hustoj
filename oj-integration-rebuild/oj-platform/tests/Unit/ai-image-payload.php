<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__, 2));

use CodingPanda\OjPlatform\Shared\Ai\{AiImagePayload, AiTaskRequest};
use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{AiHttpTransport, AiHttpResponse};
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\{AiHttpJson, OpenAiCompatibleClient, OllamaClient, GeminiClient};

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) { throw new RuntimeException($label); }
    ++$checks;
};
$reject = static function (array $images, string $label) use ($assert): void {
    try { new AiTaskRequest('submission_feedback', '1', [], $images, 7); }
    catch (InvalidArgumentException) { $assert(true, $label); return; }
    throw new RuntimeException($label);
};
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jmK0AAAAASUVORK5CYII=', true);
$image = ['mime' => 'image/png', 'data' => base64_encode($bytes), 'question_id' => 'q1', 'attachment_id' => 'a1',
    'purpose' => 'student_answer', 'sha256' => hash('sha256', $bytes), 'position' => 0];
$images = [$image, array_replace($image, ['question_id' => 'q2', 'attachment_id' => 'a2', 'position' => 1])];
$request = new AddonAiTaskRequestV1('addon.oj_ai_dashboard.student_submission_assessment', '1', 7, 'synthetic-images', ['operation' => 'score'], $images);
$assert($request->images() === $images, 'Addon request retains exact bytes and provenance.');
$legacy = ['mime' => 'image/png', 'data' => $image['data']];
$assert((new AiTaskRequest('submission_feedback', '1', [], [$legacy]))->images() === [$legacy], 'Legacy two-field images remain supported.');
$reject([array_replace($image, ['sha256' => str_repeat('0', 64)])], 'Tampered image bytes fail.');
$reject([array_replace($image, ['position' => 1])], 'Reordered provenance fails.');
$reject([$image, array_replace($image, ['position' => 1])], 'Duplicate attachment IDs fail.');
$reject([array_replace($image, ['data' => "\n" . $image['data']])], 'Noncanonical base64 fails.');
$reject([array_replace($image, ['question_id' => '../private'])], 'Unsafe question IDs fail.');
$reject([array_replace($image, ['position' => '0'])], 'Position is an integer, not loosely coerced.');
$reject([array_replace($image, ['url' => 'https://example.com/private.png'])], 'URLs are not fetched through image records.');
$reject([array_replace($image, ['mime' => 'image/svg+xml'])], 'Active image formats are not accepted.');
$reject(array_fill(0, 5, $legacy), 'Image count is bounded.');
$message = ['role' => 'user', 'content' => '두 문항의 설명과 그림을 함께 판단하세요.', 'images' => $images];
$native = AiImagePayload::openAiParts($message, true);
$assert(count($native) === 3 && $native[1]['attachment']['question_id'] === 'q1' && $native[2]['attachment']['question_id'] === 'q2', 'Native multipart preserves image association and order.');
$assert(str_ends_with($native[1]['image_url']['url'], $image['data']), 'Native payload retains original bytes.');
$external = AiImagePayload::openAiParts($message, false);
$assert(count($external) === 5 && str_contains($external[1]['text'], '"attachment_id":"a1"') && str_contains($external[3]['text'], '"attachment_id":"a2"'), 'External OpenAI receives adjacent textual identity labels.');
$assert(!isset($external[2]['attachment']), 'External providers receive no private API extension properties.');
$ollamaNative = AiImagePayload::ollamaMessages($message, true);
$assert($ollamaNative[0]['images'] === array_column($images, 'data') && $ollamaNative[0]['image_metadata'][1]['position'] === 1, 'Native Ollama sidecar keeps the same exact attachment order.');
$ollamaExternal = AiImagePayload::ollamaMessages($message, false);
$assert(count($ollamaExternal) === 3 && $ollamaExternal[0]['content'] === $message['content'] && count($ollamaExternal[1]['images']) === 1, 'External Ollama gets explicit per-image turns after the text.');

$transport = new class implements AiHttpTransport {
    public array $bodies = [];
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse {
        $this->bodies[] = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        return new AiHttpResponse(200, [], json_encode(['choices' => [['message' => ['content' => '{"ok":true}']]],
            'message' => ['content' => '{"ok":true}'], 'done' => true,
            'candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]]], JSON_THROW_ON_ERROR), 1);
    }
};
$http = new AiHttpJson($transport);
$profile = static fn (string $adapter): AiProviderProfile => AiProviderProfile::tested('image-' . $adapter, 'Synthetic', $adapter,
    'https://ai.example.com', 'bearer', 'synthetic', 'model', 'revision', ['submission_feedback'], true, 30, ['203.0.113.10']);
(new OpenAiCompatibleClient($http))->generate($profile('openai_compatible_gateway'), [$message], 512);
$assert($transport->bodies[0]['messages'][0]['content'] === $external, 'Actual external OpenAI transport uses the supported multipart contract.');
(new OllamaClient($http))->generate($profile('ollama'), [$message], 512);
$assert($transport->bodies[1]['messages'] === $ollamaExternal, 'Actual Ollama transport preserves provenance.');
(new GeminiClient($http, $transport))->generate($profile('gemini'), [$message], 512);
$parts = $transport->bodies[2]['contents'][0]['parts'];
$assert($parts[0]['text'] === $message['content'] && str_contains($parts[1]['text'], '"question_id":"q1"') && $parts[2]['inline_data']['data'] === $image['data'], 'Actual Gemini transport retains text, adjacent metadata and bytes.');
$assert(str_contains($parts[3]['text'], '"question_id":"q2"'), 'Gemini second question is not associated with the first image.');
echo "AI image payload: {$checks} checks passed (synthetic bytes; no model inference).\n";
