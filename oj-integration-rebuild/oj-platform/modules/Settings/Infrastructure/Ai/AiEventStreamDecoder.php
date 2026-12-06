<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai;

use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use Closure;
use JsonException;

final class AiEventStreamDecoder
{
    private string $buffer = '';
    private string $event = '';
    private bool $ended = false;
    private readonly Closure $receive;

    public function __construct(private readonly bool $sse, callable $receive) { $this->receive = Closure::fromCallable($receive); }

    public function push(string $bytes): void
    {
        $this->buffer .= $bytes;
        while (($newline = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $this->line(rtrim($line, "\r"));
        }
        if (strlen($this->buffer) > 262144) { $this->invalid(); }
    }

    public function finish(): void
    {
        if ($this->buffer !== '') { $this->line(rtrim($this->buffer, "\r")); $this->buffer = ''; }
        if ($this->event !== '') { $this->dispatch(); }
    }

    private function line(string $line): void
    {
        if (strlen($line) > 262144) { $this->invalid(); }
        if (! $this->sse) { if (trim($line) !== '') { $this->decode($line); } return; }
        if ($line === '') { $this->dispatch(); return; }
        if (str_starts_with($line, 'data:')) {
            $this->event .= ($this->event === '' ? '' : "\n") . ltrim(substr($line, 5), ' ');
            if (strlen($this->event) > 262144) { $this->invalid(); }
        } elseif (! str_starts_with($line, ':') && preg_match('/^(?:event|id|retry):/', $line) !== 1) { $this->invalid(); }
    }

    private function dispatch(): void
    {
        $data = trim($this->event); $this->event = '';
        if ($data === '') { return; }
        if ($this->ended) { $this->invalid(); }
        if ($data === '[DONE]') { $this->ended = true; return; }
        $this->decode($data);
    }

    private function decode(string $data): void
    {
        try { $event = json_decode($data, true, 64, JSON_THROW_ON_ERROR); }
        catch (JsonException) { $this->invalid(); }
        if (! is_array($event) || array_is_list($event)) { $this->invalid(); }
        ($this->receive)($event);
    }

    private function invalid(): never { throw new AiProviderException('invalid_response', 'AI 실시간 응답의 전송 형식이 올바르지 않습니다.', false); }
}
