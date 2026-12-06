<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Infrastructure\WordPress;
use CodingPanda\OjPlatform\Modules\AI\Contract\ChatScreenTicket;
use CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy;
use DomainException;

final class WordPressChatScreenTicket implements ChatScreenTicket
{
    public function issue(): string
    {
        $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/') ?: '/';
        if (!ChatScreenPolicy::validPath($path) || str_starts_with($path, '/guardian-consent/')) { $path = '/private'; }
        $id = static fn (string $key): int => isset($_GET[$key]) && is_scalar($_GET[$key]) ? max(0, (int) $_GET[$key]) : 0;
        $body = base64_encode(json_encode(['path'=>$path,'class_id'=>$id('class_id'),'contest_id'=>$id('contest_id')], JSON_THROW_ON_ERROR));
        return $body . '.' . wp_create_nonce('oj_chat_screen:' . $body);
    }

    public function verify(string $ticket): array
    {
        [$body,$nonce] = array_pad(explode('.', $ticket, 2), 2, '');
        if (strlen($ticket) > 700 || $nonce === '' || !wp_verify_nonce($nonce, 'oj_chat_screen:' . $body)) {
            throw new DomainException('화면 연결이 만료되었습니다. 페이지를 새로고침해 주세요.');
        }
        return json_decode((string)base64_decode($body, true), true, 4, JSON_THROW_ON_ERROR);
    }
}
