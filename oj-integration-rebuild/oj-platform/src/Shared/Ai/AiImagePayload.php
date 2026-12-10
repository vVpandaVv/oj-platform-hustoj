<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Ai;

use InvalidArgumentException;

/** Bounded inline bytes with attachment provenance; never fetch URLs or files. */
final class AiImagePayload
{
    public const METADATA = ['question_id', 'attachment_id', 'purpose', 'sha256', 'position'];

    public static function validate(array $images): void
    {
        if (!array_is_list($images) || count($images) > 4) { throw new InvalidArgumentException('AI 작업 이미지는 4개까지 보낼 수 있습니다.'); }
        $total = 0; $ids = [];
        foreach ($images as $index => $image) {
            if (!is_array($image) || array_diff(array_keys($image), ['mime', 'data', ...self::METADATA]) !== []
                || !in_array($image['mime'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)
                || !is_string($image['data'] ?? null) || $image['data'] === '' || strlen($image['data']) > 6291456) {
                throw new InvalidArgumentException('AI 작업 이미지 형식이 올바르지 않습니다.');
            }
            $decoded = base64_decode($image['data'], true);
            if (!is_string($decoded) || base64_encode($decoded) !== $image['data']) { throw new InvalidArgumentException('AI 작업 이미지의 base64 형식이 올바르지 않습니다.'); }
            foreach (['question_id', 'attachment_id', 'purpose'] as $key) {
                if (array_key_exists($key, $image) && (!is_string($image[$key]) || strlen($image[$key]) > ($key === 'purpose' ? 64 : 191)
                    || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $image[$key]) !== 1)) {
                    throw new InvalidArgumentException('AI 이미지 문항·첨부·용도 식별자를 확인하세요.');
                }
            }
            if (array_key_exists('sha256', $image) && (!is_string($image['sha256']) || preg_match('/^[a-f0-9]{64}$/D', $image['sha256']) !== 1
                || !hash_equals($image['sha256'], hash('sha256', $decoded)))) { throw new InvalidArgumentException('AI 이미지 바이트와 원본 해시가 일치하지 않습니다.'); }
            if (array_key_exists('position', $image) && $image['position'] !== $index) { throw new InvalidArgumentException('AI 이미지 전달 순서가 첨부 순서와 다릅니다.'); }
            if (isset($image['attachment_id'])) {
                if (isset($ids[$image['attachment_id']])) { throw new InvalidArgumentException('AI 이미지 첨부 ID가 중복되었습니다.'); }
                $ids[$image['attachment_id']] = true;
            }
            $total += strlen($image['data']);
        }
        if ($total > 12582912) { throw new InvalidArgumentException('AI 작업 이미지는 모두 합해 12MB를 넘을 수 없습니다.'); }
    }

    public static function metadata(array $image): array { return array_intersect_key($image, array_flip(self::METADATA)); }

    public static function label(array $image): string
    {
        return 'OJ_ATTACHMENT_DATA ' . json_encode(self::metadata($image), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function openAiParts(array $message, bool $nativeMetadata): array
    {
        $parts = [['type' => 'text', 'text' => $message['content']]];
        foreach ($message['images'] as $image) {
            $metadata = self::metadata($image);
            if ($metadata !== [] && !$nativeMetadata) { $parts[] = ['type' => 'text', 'text' => self::label($image)]; }
            $part = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . $image['data']]];
            if ($metadata !== [] && $nativeMetadata) { $part['attachment'] = $metadata; }
            $parts[] = $part;
        }
        return $parts;
    }

    public static function ollamaMessages(array $message, bool $nativeMetadata): array
    {
        $images = $message['images'] ?? [];
        if ($images === []) { return [$message]; }
        $metadata = array_map(self::metadata(...), $images);
        if (!array_filter($metadata)) { return [['images' => array_column($images, 'data')] + $message]; }
        if ($nativeMetadata) { return [['images' => array_column($images, 'data'), 'image_metadata' => $metadata] + $message]; }
        $parts = [['role' => $message['role'], 'content' => $message['content']]];
        foreach ($images as $image) { $parts[] = ['role' => $message['role'], 'content' => self::label($image), 'images' => [$image['data']]]; }
        return $parts;
    }
}
