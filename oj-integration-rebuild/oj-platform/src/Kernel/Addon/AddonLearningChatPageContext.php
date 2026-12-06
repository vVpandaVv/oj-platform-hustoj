<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use CodingPanda\OjPlatform\Modules\AI\Contract\LearningChatPageContextProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;

final class AddonLearningChatPageContext implements \CodingPanda\OjPlatform\Modules\AI\Contract\LearningChatSnapshotContextProvider, \CodingPanda\OjPlatform\Modules\AI\Contract\ChatScreenRouteProvider
{
    public function __construct(private readonly AcceptedAddonCatalog $catalog, private readonly Authorization $permissions, private readonly FeatureFlags $features, private readonly ErrorReporter $errors) {}

    public function resolve(int $userId, array $selection): ?array
    {
        return $this->read($userId, $selection, null);
    }

    public function matchesScreen(string $pageKey, string $path): bool
    {
        foreach ($this->catalog->accepted() as $entry) {
            foreach ($entry->manifest()?->publicPages() ?? [] as $page) {
                if ($page->key() !== $pageKey) { continue; }
                $route=explode('/',trim($page->path(),'/')); $parts=explode('/',trim($path,'/'));
                if (count($route)!==count($parts)) { return false; }
                foreach ($route as $i=>$part) {
                    if (!str_starts_with($part,'{') && $part!==$parts[$i]) { return false; }
                }
                return true;
            }
        }
        return false;
    }

    public function resolveSnapshot(int $userId, array $selection, array $fields): ?array
    {
        try {
            if ($fields === [] || array_is_list($fields) || strlen(json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 24000) { return null; }
        } catch (\JsonException) { return null; }
        return $this->read($userId, $selection, $fields);
    }

    private function read(int $userId, array $selection, ?array $fields): ?array
    {
        if (count($selection)!==4 || array_diff(array_keys($selection),['provider_key','page_key','resource_type','resource_id'])!==[]
            || count(array_filter($selection,'is_string'))!==4) { return null; }
        try {
            ValueValidator::contributionKey($selection['provider_key']);
            $query=new AddonChatContextQueryV1($userId,$selection['page_key'],$selection['resource_type'],$selection['resource_id']);
        } catch (\InvalidArgumentException) { return null; }
        if (!$this->catalog->isFrozen() || !$this->features->isEnabled(AddonCapabilityKeys::FEATURE_KEY)) { return null; }
        foreach ($this->catalog->accepted() as $entry) {
            $manifest=$entry->manifest(); if ($manifest===null) { continue; }
            $prefix='addon.'.$manifest->namespace().'.';
            foreach ($manifest->chatContextProviders() as $definition) {
                if (!str_starts_with($definition->key(),$prefix) || !str_starts_with($query->pageKey(),$prefix)
                    || $definition->key()!==$selection['provider_key'] || !in_array($query->pageKey(),$definition->pageKeys(),true)) { continue; }
                $page=null;
                foreach (array_merge($manifest->publicPages(),$manifest->consolePages()) as $candidate) { if ($candidate->key()===$query->pageKey()) { $page=$candidate; break; } }
                if ($page===null || !$this->permissions->can($userId,AddonCapabilityKeys::capabilityKey($page->capability()))
                    || ($page instanceof AddonConsolePageDefinitionV1 && !$this->permissions->can($userId,'oj_access_console'))) { return null; }
                try {
                    $provider=$definition->provider();
                    if ($fields !== null && !$provider instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatSnapshotProviderV1) { return null; }
                    $read = static fn() => $fields === null ? $provider->context($query) : $provider->snapshot($query,$fields);
                    // Actor-bound gateways require the same identity in a sessionless queue worker.
                    $previous = function_exists('get_current_user_id') ? get_current_user_id() : $userId;
                    if ($previous === $userId) {
                        $result = $read();
                    } else {
                        if ($previous !== 0 && !$this->permissions->can($previous, 'oj_manage_ai_feedback')) { return null; }
                        try {
                            if ((int) wp_set_current_user($userId)->ID !== $userId) { return null; }
                            $result = $read();
                        } finally { wp_set_current_user($previous); }
                    }
                    if ($result===null) { return null; }
                    if ($result->resourceType()!==$query->resourceType() || $result->resourceId()!==$query->resourceId()
                        || ($result->visibility()==='actor_owned' && $result->ownerUserId()!==$userId)) { throw new \UnexpectedValueException('Chat evidence resource or owner mismatch.'); }
                    $normalized=['provider_key'=>$definition->key(),'page_key'=>$query->pageKey(),'resource_type'=>$query->resourceType(),'resource_id'=>$query->resourceId()];
                    $evidence=$normalized+['title'=>$result->title(),'version'=>$result->version(),'sections'=>$result->sections()];
                    return ['selection'=>$normalized,'evidence'=>$evidence,'visibility'=>$result->visibility(),
                        'hash'=>hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
                } catch (\Throwable $error) { $this->errors->report($error); return null; }
            }
        }
        return null;
    }
}
