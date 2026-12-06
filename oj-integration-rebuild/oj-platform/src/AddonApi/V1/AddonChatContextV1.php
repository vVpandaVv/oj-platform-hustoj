<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;
use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;

final class AddonChatContextV1
{
    /** @param list<array{label:string,kind:string,content:string}> $sections */
    public function __construct(private readonly string $resourceType, private readonly string $resourceId, private readonly string $title, private readonly string $version, private readonly array $sections, private readonly string $visibility = 'public', private readonly int $ownerUserId = 0)
    {
        ValueValidator::safeToken($resourceType, 'resourceType', 40);
        ValueValidator::safeToken($resourceId, 'resourceId', 100);
        ValueValidator::text($title, 'title', 240);
        ValueValidator::safeToken($version, 'version', 100);
        ValueValidator::oneOf($visibility, ['public','actor_owned'], 'visibility');
        if (($visibility==='public' && $ownerUserId!==0) || ($visibility==='actor_owned' && $ownerUserId<1)
            || !array_is_list($sections) || $sections===[] || count($sections)>8) { throw new \InvalidArgumentException('Invalid chat evidence.'); }
        $bytes=0;
        foreach ($sections as $section) {
            if (!is_array($section) || count($section)!==3 || array_diff(array_keys($section),['label','kind','content'])!==[]
                || !is_string($section['label']??null) || !is_string($section['kind']??null) || !is_string($section['content']??null)) { throw new \InvalidArgumentException('Invalid chat section.'); }
            ValueValidator::label($section['label']);
            ValueValidator::oneOf($section['kind'], ['text','code'], 'kind');
            ValueValidator::text($section['content'], 'content', 12000, false, true);
            $bytes+=strlen($section['content']);
        }
        if ($bytes>24000) { throw new \InvalidArgumentException('Chat evidence exceeds 24KB.'); }
    }
    public function resourceType(): string { return $this->resourceType; }
    public function resourceId(): string { return $this->resourceId; }
    public function title(): string { return $this->title; }
    public function version(): string { return $this->version; }
    public function sections(): array { return $this->sections; }
    public function visibility(): string { return $this->visibility; }
    public function ownerUserId(): int { return $this->ownerUserId; }
}
