<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai;

use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment;

final class TextChatClient
{
    public function __construct(private readonly AiHttpJson $http, private readonly string $adapter) {}

    public function generate(AiProviderProfile $profile, array $messages, int $maxTokens, array $options, ?callable $onDelta): array
    {
        [$path, $body] = $this->request($profile, $messages, $maxTokens, $options, $onDelta !== null);
        $text = '';
        $complete = false;
        $receive = function (array $event) use (&$text, &$complete, $onDelta, $maxTokens): void {
            [$part, $reason, $done] = $this->part($event, $onDelta !== null);
            if ($complete && $part !== '') { throw new AiProviderException('invalid_response', '완료된 AI 응답 뒤에 추가 내용이 왔습니다.', false); }
            if (in_array($reason, ['length', 'MAX_TOKENS'], true)) {
                $earlyLimit = $this->adapter === 'ollama' && is_int($event['eval_count'] ?? null)
                    && $event['eval_count'] >= 0 && $event['eval_count'] < $maxTokens;
                throw new AiProviderException('output_truncated', $earlyLimit
                    ? 'AI 답변이 설정한 출력 토큰보다 적게 생성된 상태에서 길이 한도로 중단되었습니다. 입력·이전 대화·답변을 합한 전체 문맥(num_ctx) 한도를 확인해 주세요.'
                    : 'AI 답변이 출력 토큰 한도로 중단되었습니다. 표시된 내용은 미완성입니다.', false);
            }
            if ($reason !== '' && ! in_array($reason, ['stop', 'STOP', 'eos'], true)) {
                throw new AiProviderException('generation_stopped', 'AI 서버가 답변 생성을 중단했습니다.', false);
            }
            if (! is_string($part) || preg_match('//u', $part) !== 1 || strlen($text) + strlen($part) > 48000) {
                throw new AiProviderException('response_too_large', 'AI 채팅 답변이 UTF-8 48KB 한도를 초과했습니다.', false);
            }
            if ($part !== '') { $text .= $part; if ($onDelta !== null) { $onDelta($part); } }
            $complete = $complete || $done;
        };
        if ($onDelta !== null) {
            $this->http->postEvents($profile, $path, $body, $this->adapter !== 'ollama', $receive, $this->adapter === 'gemini');
        } else {
            $receive($this->http->post($profile, $path, $body, $this->adapter === 'gemini'));
        }
        if (! $complete || trim($text) === '') {
            throw new AiProviderException('invalid_response', 'AI 채팅 응답이 완료되지 않았거나 비어 있습니다.', false);
        }
        return ['text' => $text];
    }

    private function request(AiProviderProfile $profile, array $messages, int $maxTokens, array $options, bool $stream): array
    {
        if ($this->adapter === 'ollama') {
            $options = AiTaskAssignment::parseOllamaOptions($options);
            if (isset($options['num_ctx']) && $maxTokens >= $options['num_ctx']) {
                throw new AiProviderException('context_too_small', 'Ollama 문맥 토큰은 출력 토큰보다 커야 합니다.', false);
            }
            return ['/api/chat', ['model' => $profile->model(), 'messages' => $messages, 'stream' => $stream,
                'think' => false, 'truncate' => false, 'shift' => false,
                'options' => array_replace(['temperature' => 0.5, 'num_predict' => $maxTokens], $options)]];
        }
        if ($this->adapter === 'openai_compatible') {
            $body = ['model' => $profile->model(), 'messages' => $messages, 'stream' => $stream,
                'temperature' => 0.5, 'max_tokens' => $maxTokens];
            if ($stream) { $body['stream_options'] = ['include_usage' => true]; }
            return ['/v1/chat/completions', $body];
        }
        $system = []; $contents = [];
        foreach ($messages as $message) {
            if ($message['role'] === 'system') { $system[] = ['text' => $message['content']]; continue; }
            $contents[] = ['role' => $message['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $message['content']]]];
        }
        $model = str_starts_with($profile->model(), 'models/') ? substr($profile->model(), 7) : $profile->model();
        return ['/models/' . rawurlencode($model) . ($stream ? ':streamGenerateContent?alt=sse' : ':generateContent'),
            ['systemInstruction' => ['parts' => $system], 'contents' => $contents,
                'generationConfig' => ['temperature' => 0.5, 'maxOutputTokens' => $maxTokens]]];
    }

    private function part(array $event, bool $stream): array
    {
        if ($this->adapter === 'ollama') {
            return [$event['message']['content'] ?? '', (string) ($event['done_reason'] ?? ''), ($event['done'] ?? false) === true];
        }
        if ($this->adapter === 'openai_compatible') {
            $choice = $event['choices'][0] ?? [];
            $message = $choice[$stream ? 'delta' : 'message'] ?? [];
            return [$message['content'] ?? $message['refusal'] ?? '', (string) ($choice['finish_reason'] ?? ''),
                ! $stream || ($choice['finish_reason'] ?? null) !== null];
        }
        $candidate = $event['candidates'][0] ?? [];
        $text = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (($part['thought'] ?? false) !== true && is_string($part['text'] ?? null)) { $text .= $part['text']; }
        }
        return [$text, (string) ($candidate['finishReason'] ?? ''), ! $stream || isset($candidate['finishReason'])];
    }
}
