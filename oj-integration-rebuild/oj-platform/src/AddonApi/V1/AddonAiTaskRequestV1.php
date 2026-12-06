<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use InvalidArgumentException;

final class AddonAiTaskRequestV1
{
    /**
     * @param array<string, mixed> $input
     * @param list<array{mime:string,data:string}> $images Base64 images for vision models (Addon API 1.12).
     */
    public function __construct(
        private readonly string $taskKey,
        private readonly string $contractVersion,
        private readonly int $actorUserId,
        private readonly string $idempotencyKey,
        private readonly array $input,
        private readonly array $images = []
    ) {
        ValueValidator::contributionKey($this->taskKey, 'taskKey');
        ValueValidator::safeToken($this->contractVersion, 'contractVersion', 64);
        ValueValidator::positiveUserId($this->actorUserId, 'actorUserId');
        ValueValidator::safeToken($this->idempotencyKey, 'idempotencyKey', 128);
        ValueValidator::jsonMap($this->input, 'input', 1048576);
        if (! array_is_list($this->images) || count($this->images) > 4) {
            throw new InvalidArgumentException('AI 작업 이미지는 4개까지 보낼 수 있습니다.');
        }
        $total = 0;
        foreach ($this->images as $image) {
            $mime = is_array($image) ? ($image['mime'] ?? null) : null;
            $data = is_array($image) ? ($image['data'] ?? null) : null;
            if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || ! is_string($data) || $data === ''
                || strlen($data) > 6291456 || strspn($data, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=') !== strlen($data)) {
                throw new InvalidArgumentException('AI 작업 이미지 형식이 올바르지 않습니다.');
            }
            $total += strlen($data);
        }
        if ($total > 12582912) {
            throw new InvalidArgumentException('AI 작업 이미지는 모두 합해 12MB를 넘을 수 없습니다.');
        }
    }

    public function taskKey(): string { return $this->taskKey; }
    public function contractVersion(): string { return $this->contractVersion; }
    public function actorUserId(): int { return $this->actorUserId; }
    public function idempotencyKey(): string { return $this->idempotencyKey; }
    /** @return array<string, mixed> */
    public function input(): array { return $this->input; }
    /** @return list<array{mime:string,data:string}> */
    public function images(): array { return $this->images; }
}
