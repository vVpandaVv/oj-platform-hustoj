<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups;

use CodingPanda\OjPlatform\Kernel\Module\Module as ModuleContract;
use CodingPanda\OjPlatform\Kernel\Module\ModuleDefinition;
use CodingPanda\OjPlatform\Kernel\Module\ModuleId;
use CodingPanda\OjPlatform\Kernel\Module\ModuleType;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition;

final class Module implements ModuleContract
{
    /**
     * @param DefinitionRegistry<SchemaTableDefinition> $schemas
     * @param list<array<string, mixed>> $configuration
     */
    public function __construct(
        private readonly DefinitionRegistry $schemas,
        private readonly array $configuration,
        private readonly ?\Closure $connectHooks = null
    ) {
    }

    public function definition(): ModuleDefinition
    {
        return new ModuleDefinition(
            new ModuleId('groups'),
            ModuleType::Optional,
            ['auth', 'platform_db', 'submissions', 'judge_db', 'jobs']
        );
    }

    public function register(): void
    {
        foreach ($this->configuration as $definition) {
            $this->schemas->register(
                SchemaTableDefinition::fromArray($definition)
            );
        }
    }

    public function connect(): void
    {
        if ($this->connectHooks !== null) {
            ($this->connectHooks)();
        }
    }
}
