<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai;

use CodingPanda\OjPlatform\Modules\Settings\Application\AiUsageRecorder;
use CodingPanda\OjPlatform\Modules\Settings\Contract\AiHttpResponse;
use CodingPanda\OjPlatform\Modules\Settings\Contract\AiHttpTransport;
use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use JsonException;

final class AiHttpJson
{
    private array $registeredCatalogs = [];

    public function __construct(private readonly AiHttpTransport $transport, private readonly ?AiUsageRecorder $usage = null,
        private readonly ?\CodingPanda\OjPlatform\Modules\Settings\Application\AiManagerSigner $managerSigner = null,
        private readonly ?\CodingPanda\OjPlatform\Modules\Settings\Contract\AiManagerCatalogReceiptStore $managerReceipts = null)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(AiProviderProfile $profile, string $path): array
    {
        return $this->decode($this->transport->request(
            'GET',
            $this->url($profile->baseUrl(), $path),
            $this->headers($profile),
            null,
            3,
            min(30, $profile->timeoutSeconds()),
            $profile->resolvedIps()
        ));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(
        AiProviderProfile $profile,
        string $path,
        array $body,
        bool $geminiAuthentication = false
    ): array {
        $this->registerCatalog($profile, $path === '/v1/connection-test');
        $body = $this->managerSigner?->prepareBody($profile, $path, $body) ?? $body;
        try {
            $encoded = json_encode(
                $body,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $error) {
            throw new AiProviderException(
                'invalid_request',
                'AI 요청을 만들 수 없습니다.',
                false
            );
        }
        $headers = $geminiAuthentication
            ? $this->geminiHeaders($profile)
            : $this->headers($profile);
        $headers = $this->managerSigner?->headers($profile, $path, $encoded, $headers) ?? $headers;

        $this->usage?->sending($headers['X-OJ-Request-Id']);
        $response = $this->transport->request(
            'POST',
            $this->url($profile->baseUrl(), $path),
            $headers,
            $encoded,
            3,
            $profile->timeoutSeconds(),
            $profile->resolvedIps()
        );
        if (($body['stream'] ?? false) === true && $path === '/api/chat') {
            $response = $this->assembleOllamaStream($response);
        }
        return $this->decode($response, true, $path === '/api/chat' && ($body['truncate'] ?? null) === false, isset($headers['X-OJ-Delegation']));
    }

    public function postEvents(AiProviderProfile $profile, string $path, array $body, bool $sse, callable $receive, bool $gemini = false): void
    {
        if (! $this->transport instanceof \CodingPanda\OjPlatform\Modules\Settings\Contract\StreamingAiHttpTransport) {
            throw new AiProviderException('transport_unavailable', '이 HTTP 전송기는 실시간 AI 수신을 지원하지 않습니다.', false);
        }
        $this->registerCatalog($profile);
        $body = $this->managerSigner?->prepareBody($profile, $path, $body) ?? $body;
        $headers = $gemini ? $this->geminiHeaders($profile) : $this->headers($profile);
        $headers['Accept'] = $sse ? 'text/event-stream' : 'application/x-ndjson';
        $encoded = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = $this->managerSigner?->headers($profile, $path, $encoded, $headers) ?? $headers;
        $this->usage?->sending($headers['X-OJ-Request-Id']);
        $metadata = [];
        $decoder = new AiEventStreamDecoder($sse, static function (array $event) use ($receive, &$metadata): void {
            if (isset($event['usage']) || isset($event['usageMetadata']) || ($event['done'] ?? false) === true) { $metadata = $event; }
            if (isset($event['error'])) { throw new AiProviderException('provider_unavailable', 'AI 서버가 실시간 응답을 중단했습니다.', true); }
            $receive($event);
        });
        $response = $this->transport->requestStream('POST', $this->url($profile->baseUrl(), $path), $headers,
            $encoded,
            3, $profile->timeoutSeconds(), $profile->resolvedIps(), [$decoder, 'push']);
        if ($response->statusCode() < 200 || $response->statusCode() >= 300) {
            $this->decode($response, true, $path === '/api/chat' && ($body['truncate'] ?? null) === false, isset($headers['X-OJ-Delegation']));
        }
        try { $decoder->finish(); }
        finally { $this->usage?->received($response->statusCode(), $metadata); }
    }

    private function registerCatalog(AiProviderProfile $profile, bool $force = false): void
    {
        $payload = $this->managerSigner?->catalogPayload($profile);
        if ($payload === null) { return; }
        $key = $this->managerSigner->catalogCacheKey($profile);
        $hash = $payload['catalog_hash'];
        $cached = $this->registeredCatalogs[$key] ?? null;
        if (!$force && ((is_array($cached) && $cached['hash'] === $hash && $cached['expires'] > time())
            || $this->managerReceipts?->has($key, $hash))) { return; }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = $this->managerSigner->headers($profile, '/v1/task-catalog', $body, $this->headers($profile));
        $response = $this->transport->request('POST', $this->url($profile->baseUrl(), '/v1/task-catalog'),
            $headers, $body, 3, min(30, $profile->timeoutSeconds()), $profile->resolvedIps());
        if ($response->statusCode() === 404) { throw new \DomainException('AI Manager가 업무 자동 등록을 지원하지 않습니다. 서버를 호환 버전으로 업데이트하세요.'); }
        $reply = $this->decode($response, false, false, true);
        if (($reply['registered'] ?? null) !== true || ($reply['catalog_hash'] ?? null) !== $hash
            || ($reply['task_count'] ?? null) !== count($payload['tasks']) || ($reply['protocol_version'] ?? null) !== 1) {
            throw new \DomainException('AI Manager 업무 자동 등록 응답을 확인하지 못했습니다. 서버를 호환 버전으로 업데이트하세요.');
        }
        $this->registeredCatalogs[$key] = ['hash' => $hash, 'expires' => time() + 300];
        $this->managerReceipts?->remember($key, $hash);
    }

    private function assembleOllamaStream(AiHttpResponse $response): AiHttpResponse
    {
        if ($response->statusCode() !== 200) { return $response; }
        $content = '';
        $final = null;
        foreach (preg_split('/\r?\n/', trim($response->body())) ?: [] as $line) {
            if (trim($line) === '') { continue; }
            try { $value = json_decode($line, true, 64, JSON_THROW_ON_ERROR); }
            catch (JsonException) { throw new AiProviderException('invalid_response', 'Ollama 스트리밍 JSON이 올바르지 않습니다.', false); }
            if (! is_array($value) || isset($value['error']) || $final !== null) {
                throw new AiProviderException('invalid_response', 'Ollama 스트리밍 응답이 올바르지 않습니다.', false);
            }
            $delta = $value['message']['content'] ?? '';
            if (! is_string($delta) || strlen($content) + strlen($delta) > 2097152) {
                throw new AiProviderException('invalid_response', 'Ollama 스트리밍 응답 한도를 초과했습니다.', false);
            }
            $content .= $delta;
            if (($value['done'] ?? null) === true) { $final = $value; }
        }
        if ($final === null) { throw new AiProviderException('invalid_response', 'Ollama 스트리밍 응답이 완료되지 않았습니다.', false); }
        $final['message'] = ['role' => 'assistant', 'content' => $content];
        return new AiHttpResponse($response->statusCode(), $response->headers(), json_encode($final, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $response->latencyMs());
    }

    /**
     * @return array<string, string>
     */
    public function geminiHeaders(AiProviderProfile $profile): array
    {
        return [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-OJ-Request-Id' => $this->requestId(),
            'x-goog-api-key' => $profile->secret(),
        ];
    }

    public function url(string $baseUrl, string $path): string
    {
        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
    }

    /**
     * Providers don't always honor a "JSON only" response format request
     * verbatim — some models still wrap the payload in a markdown code
     * fence regardless. Strip a leading/trailing fence before decoding.
     */
    public static function stripJsonFence(string $content): string
    {
        $trimmed = self::trimJsonPadding($content);
        if (! str_starts_with($trimmed, '```')) {
            return $trimmed;
        }
        $withoutOpening = preg_replace('/^```[a-zA-Z0-9_-]*\s*/', '', $trimmed, 1);
        $trimmed = $withoutOpening ?? $trimmed;
        $withoutClosing = preg_replace('/\s*```\s*$/', '', $trimmed, 1);
        $trimmed = $withoutClosing ?? $trimmed;

        return self::trimJsonPadding($trimmed);
    }

    private static function trimJsonPadding(string $content): string
    {
        $content = trim($content);

        return str_starts_with($content, "\xEF\xBB\xBF") ? trim(substr($content, 3)) : $content;
    }

    /**
     * @return array<string, string>
     */
    private function headers(AiProviderProfile $profile): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-OJ-Request-Id' => $this->requestId(),
        ];
        if ($profile->authenticationMethod() === 'bearer') {
            $headers['Authorization'] = 'Bearer ' . $profile->secret();
        } else {
            $headers['X-API-Key'] = $profile->secret();
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(AiHttpResponse $response, bool $recordUsage = false, bool $wholeContextRequired = false, bool $managerSigned = false): array
    {
        $status = $response->statusCode();
        $decoded = null;
        $jsonError = false;
        $isUtf8 = preg_match('//u', $response->body()) === 1;
        if ($isUtf8) {
            try { $decoded = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR); }
            catch (JsonException) { $jsonError = true; }
        }
        if ($recordUsage) { $this->usage?->received($status, is_array($decoded) ? $decoded : []); }
        if ($status < 200 || $status >= 300) {
            if ($managerSigned && is_array($decoded)) {
                $code = $decoded['detail']['code'] ?? $decoded['error']['code'] ?? null;
                $message = match ($code) {
                    'invalid_delegation', 'delegation_required' => 'AI Manager 서명 검증 실패: 서명자·공개키·연결 키 ID와 서버 시각을 확인하세요.',
                    'delegation_replayed' => 'AI Manager가 이미 사용한 서명을 거부했습니다. 새 요청으로 다시 검사하세요.',
                    'authorization_revoked' => 'AI Manager 요청 권한이나 서명자가 회수·만료되었습니다.',
                    'task_forbidden' => 'AI Manager에서 현재 역할의 업무 분류를 허용하지 않았습니다. 서버의 요청 권한을 확인하세요.',
                    'task_catalog_required', 'task_not_registered', 'task_catalog_changed', 'task_contract_mismatch', 'task_category_mismatch', 'task_disabled' => 'AI Manager의 자동 등록 업무·계약이 현재 요청과 다릅니다. 공통 AI 연결에서 후보 연결 검사를 다시 실행하세요.',
                    'task_catalog_invalid', 'task_catalog_conflict' => 'AI Manager 업무 등록 목록을 확인하지 못했습니다. 코어와 서버를 호환 버전으로 업데이트하세요.',
                    'role_model_forbidden' => 'AI Manager에서 현재 역할에 이 모델을 허용하지 않았습니다.',
                    'role_output_limit', 'role_context_limit' => 'AI Manager의 역할별 토큰 한도를 넘었습니다. 작업 배정과 서버 정책을 확인하세요.',
                    'server_limit_exceeded', 'omlx_options_limit', 'model_context_limit' => 'AI Manager의 선택 모델·실행기 토큰 한도를 넘었습니다. 모델 옵션과 실행기 한도를 확인하세요.',
                    'model_options_invalid', 'model_capabilities_unsupported' => 'AI Manager의 선택 모델 옵션·입력 형식 등록을 확인할 수 없습니다. 모델 설정을 확인하세요.',
                    'runtime_capabilities_unsupported', 'runtime_capabilities_unavailable' => 'AI Manager 실행기의 현재 한도 협상을 지원하지 않거나 읽지 못했습니다. 서버 개발본과 실행기 설정을 확인하세요.',
                    'model_changed', 'runtime_changed' => 'AI Manager 모델·실행기 설정이 검사 중 변경되었습니다. 새로 검사하세요.',
                    'role_images_forbidden', 'role_image_limit' => 'AI Manager의 역할별 이미지 권한·개수 한도를 확인하세요. 이미지를 제외한 채점은 하지 않았습니다.',
                    'model_images_unsupported' => 'AI Manager의 선택 모델이 이미지 입력을 지원하지 않습니다. 비전 모델을 선택하세요.',
                    'invalid_image', 'image_mime_mismatch', 'image_hash_mismatch', 'image_metadata_invalid', 'image_attachment_mismatch' => 'AI Manager가 이미지 바이트·형식·문항 연결을 검증하지 못했습니다. 원본 첨부를 확인하세요.',
                    'image_too_large', 'images_too_large', 'image_dimensions_exceeded', 'too_many_images' => 'AI Manager의 이미지 크기·해상도·개수 한도를 넘었습니다. 텍스트만으로 채점하지 않고 중단했습니다.',
                    'mixed_content_order_unsupported' => '선택 모델의 대화 형식이 텍스트·이미지 연결 순서를 보존하지 못했습니다. 지원되는 비전 모델·실행기를 확인하세요.',
                    'output_validation_failed' => 'AI Manager의 생성 응답이 요청한 출력 계약을 통과하지 못했습니다. 평가를 확정하지 않았습니다.',
                    'role_stream_forbidden' => 'AI Manager에서 현재 역할의 스트리밍을 허용하지 않았습니다.',
                    'stream_policy_conflict' => 'AI Manager의 저장된 스트리밍 정책과 요청 옵션이 다릅니다. 양쪽 설정을 확인하세요.',
                    'public_gate_not_ready' => 'AI Manager 공개 API의 서명·인증·프록시 준비 상태를 확인하세요.',
                    default => null,
                };
                if ($message !== null) { throw new AiProviderException('manager_' . $code, $message, false); }
            }
            $providerError = is_array($decoded) ? ($decoded['error'] ?? null) : null;
            if (is_array($providerError)) { $providerError = $providerError['message'] ?? null; }
            if ($wholeContextRequired && in_array($status, [400, 413, 500], true)
                && is_string($providerError)
                && preg_match('/(?:input|prompt).{0,160}(?:exceed|too long|longer than).{0,160}context|context.{0,160}(?:length|size).{0,160}exceed/is', $providerError) === 1) {
                throw new AiProviderException(
                    'context_too_small',
                    'Ollama 문맥 한도 초과. 본문을 자르지 않고 중단했습니다. AI 작업 배정의 문맥 토큰(num_ctx)을 확인하세요.',
                    false
                );
            }
            throw $this->statusError($status);
        }
        if (! $isUtf8) {
            throw new AiProviderException(
                'invalid_response',
                'AI Provider 응답이 UTF-8 형식이 아닙니다.',
                false
            );
        }
        if ($jsonError) {
            throw new AiProviderException(
                'invalid_response',
                'AI Provider가 올바른 JSON을 반환하지 않았습니다.',
                false
            );
        }
        if (! is_array($decoded)) {
            throw new AiProviderException(
                'invalid_response',
                'AI Provider 응답 객체가 올바르지 않습니다.',
                false
            );
        }

        return $decoded;
    }

    private function statusError(int $status): AiProviderException
    {
        return match (true) {
            $status === 400 => new AiProviderException(
                'invalid_request',
                'AI Provider가 요청을 거부했습니다(HTTP 400). 현재 모델의 문맥 길이와 요청 옵션을 확인해 주세요.',
                false
            ),
            in_array($status, [401, 403], true) => new AiProviderException(
                'authentication_failed',
                'AI Provider 인증에 실패했습니다.',
                false
            ),
            $status === 404 => new AiProviderException(
                'model_not_found',
                'AI 모델 또는 고정 API 경로를 찾을 수 없습니다.',
                false
            ),
            in_array($status, [408, 504], true) => new AiProviderException(
                'timeout',
                'AI Provider 응답 시간이 초과되었습니다.',
                true
            ),
            $status === 429 => new AiProviderException(
                'rate_limited',
                'AI Provider 요청 한도에 도달했습니다.',
                true
            ),
            $status >= 500 => new AiProviderException(
                'provider_unavailable',
                'AI Provider를 일시적으로 사용할 수 없습니다.',
                true
            ),
            default => new AiProviderException(
                'provider_rejected',
                'AI Provider 요청을 완료하지 못했습니다.',
                false
            ),
        };
    }

    private function requestId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function usesManager(AiProviderProfile $profile): bool { return $this->managerSigner?->usesProfile($profile) ?? false; }
}
