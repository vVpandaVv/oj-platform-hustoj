<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;
use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;

final class AddonChatContextProviderDefinitionV1
{
    public function __construct(private readonly string $key, private readonly array $pageKeys, private readonly AddonChatContextProviderV1 $provider)
    {
        ValueValidator::contributionKey($key);
        if (!array_is_list($pageKeys) || $pageKeys === [] || count($pageKeys)>8) { throw new \InvalidArgumentException('Invalid chat context pages.'); }
        foreach ($pageKeys as $page) { if (!is_string($page)) { throw new \InvalidArgumentException('Invalid chat context page.'); } ValueValidator::contributionKey($page); }
        if (count(array_unique($pageKeys))!==count($pageKeys)) { throw new \InvalidArgumentException('Duplicate chat context pages.'); }
    }
    public function key(): string { return $this->key; }
    public function pageKeys(): array { return $this->pageKeys; }
    public function provider(): AddonChatContextProviderV1 { return $this->provider; }
}
