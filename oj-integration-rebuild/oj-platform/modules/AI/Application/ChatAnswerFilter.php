<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

final class ChatAnswerFilter
{
    private const TAGS = ['<think>' => '</think>', '<analysis>' => '</analysis>', '<|channel>' => '<channel|>'];
    private const REVIEWS = [
        'Review against System Instructions', 'Review against System Constraints',
        'System instruction review', 'System prompt review',
        '내부 지침 검토', '시스템 지침 검토', '시스템 지침 점검',
    ];

    private string $pending = '';
    private string $closingTag = '';
    private string $fence = '';
    private bool $lineStart = true;
    private bool $blocked = false;
    private int $received = 0;

    public static function clean(string $text): string
    {
        if (strlen($text) > 48000 || preg_match('//u', $text) !== 1) {
            throw new \DomainException('채팅 답변의 전송 한도를 초과했거나 문자 형식이 올바르지 않습니다.');
        }
        // Status polling revisits ordinary history often; avoid reparsing each character.
        if (preg_match('/<(?:think|analysis|\|channel)|Review against System|System (?:instruction|prompt) review|내부 지침 검토|시스템 지침 (?:검토|점검)/iu', $text) !== 1) {
            return $text;
        }
        $filter = new self();
        $result = $filter->push($text) . $filter->finish();
        return $filter->blocked && preg_match('/[\p{L}\p{N}]/u', $result) !== 1 ? '' : $result;
    }

    public function push(string $part): string
    {
        $this->received += strlen($part);
        if (preg_match('//u', $part) !== 1 || $this->received > 48000) {
            throw new \DomainException('채팅 답변의 전송 한도를 초과했거나 문자 형식이 올바르지 않습니다.');
        }
        if ($this->blocked) { return ''; }
        $this->pending .= $part;
        return $this->drain(false);
    }

    public function finish(): string
    {
        return $this->drain(true);
    }

    private function drain(bool $finished): string
    {
        $output = '';
        $tokens = array_keys(self::TAGS);
        foreach (self::REVIEWS as $review) {
            array_push($tokens, $review, '**' . $review, '## ' . $review, '### ' . $review);
        }
        while ($this->pending !== '' && ! $this->blocked) {
            if ($this->closingTag !== '') {
                $end = stripos($this->pending, $this->closingTag);
                if ($end === false) {
                    // Keep only a possible split closing delimiter, never the thought text.
                    $this->pending = $finished ? '' : $this->overlap($this->pending, [$this->closingTag]);
                    break;
                }
                $this->pending = substr($this->pending, $end + strlen($this->closingTag));
                $this->closingTag = '';
                continue;
            }
            if ($this->lineStart) {
                if (! $finished && preg_match('/\A[ \t]*[`~]*$/D', $this->pending) === 1) { break; }
                if (preg_match('/\A[ \t]*(`{3,}|~{3,})/', $this->pending, $match) === 1) {
                    $marker = $match[1];
                    if ($this->fence === '') { $this->fence = $marker; }
                    elseif ($marker[0] === $this->fence[0] && strlen($marker) >= strlen($this->fence)) { $this->fence = ''; }
                    $output .= $match[0];
                    $this->pending = substr($this->pending, strlen($match[0]));
                    $this->lineStart = false;
                    continue;
                }
            }
            if ($this->fence === '') {
                foreach ($tokens as $token) {
                    if (strlen($this->pending) < strlen($token)
                        && strncasecmp($this->pending, $token, strlen($this->pending)) === 0) {
                        if (! $finished) { return $output; }
                        if ($this->pending[0] === '<' || stripos($this->pending, 'Review against') !== false) {
                            $this->pending = ''; return $output;
                        }
                    }
                    if (strncasecmp($this->pending, $token, strlen($token)) !== 0) { continue; }
                    if (isset(self::TAGS[$token])) {
                        $this->pending = substr($this->pending, strlen($token));
                        $this->closingTag = self::TAGS[$token];
                        continue 2;
                    }
                    // An unframed self-review has no reliable answer boundary. Suppress its tail.
                    $this->blocked = true;
                    $this->pending = '';
                    return $output;
                }
            }
            preg_match('/\A./us', $this->pending, $character);
            $char = $character[0];
            $output .= $char;
            $this->pending = substr($this->pending, strlen($char));
            if ($char === "\n") { $this->lineStart = true; }
            elseif ($char !== ' ' && $char !== "\t" && $char !== "\r") { $this->lineStart = false; }
        }
        return $output;
    }

    private function overlap(string $value, array $tokens): string
    {
        $length = 0;
        foreach ($tokens as $token) {
            for ($size = min(strlen($value), strlen($token) - 1); $size > $length; --$size) {
                if (strncasecmp(substr($value, -$size), $token, $size) === 0) { $length = $size; break; }
            }
        }
        return $length === 0 ? '' : substr($value, -$length);
    }
}
