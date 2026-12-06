<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Application;

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityImplication;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityChecker;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Contract\ContextRule;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\Permission\Domain\CapabilityScope;

final class PermissionService implements Authorization
{
    private const ADDON_BRIDGE_OWNER = 'addon_bridge';

    /**
     * @var list<ContextRule>
     */
    private array $contextRules;

    /** @var list<CapabilityImplication> */
    private array $implications = [];

    /**
     * @param DefinitionRegistry<CapabilityDefinition> $capabilities
     * @param list<ContextRule> $contextRules
     */
    public function __construct(
        private readonly DefinitionRegistry $capabilities,
        private readonly CapabilityChecker $checker,
        array $contextRules = []
    ) {
        $this->contextRules = array_values($contextRules);
    }

    /** D-013: capabilities implied by an appointment (a school admin's user management). */
    public function addImplication(CapabilityImplication $implication): void
    {
        $this->implications[] = $implication;
    }

    private function implied(int $userId, string $capability): bool
    {
        foreach ($this->implications as $implication) {
            if ($implication->implies($userId, $capability)) {
                return true;
            }
        }

        return false;
    }

    public function can(
        int $userId,
        string $capability,
        ?PermissionContext $context = null
    ): bool {
        if ($userId < 1) {
            return false;
        }

        $definition = $this->capabilities->find($capability);
        if (! $definition instanceof CapabilityDefinition) {
            return false;
        }

        // D-012: addon capabilities come only from the addon permission
        // screen. Super admins get them there like every other role, so an
        // addon page and the addon's own checks always agree.
        if ($definition->owner()->value() !== self::ADDON_BRIDGE_OWNER && $this->checker->isSuperAdmin($userId)) {
            return true;
        }

        $scope = $definition->scope();
        $hasGlobalCapability = $this->checker->userCan($userId, $capability);

        if ($scope === CapabilityScope::Global) {
            return $hasGlobalCapability
                || ($definition->owner()->value() !== self::ADDON_BRIDGE_OWNER && $this->implied($userId, $capability));
        }

        if ($scope === CapabilityScope::Creation) {
            return $context === null && $hasGlobalCapability;
        }

        if ($scope === CapabilityScope::GlobalOrContext && $hasGlobalCapability) {
            return true;
        }

        if ($context === null) {
            return false;
        }

        $matchingRules = array_values(array_filter(
            $this->contextRules,
            static fn (ContextRule $rule): bool => $rule->supports($capability, $context)
        ));

        if (count($matchingRules) !== 1) {
            return false;
        }

        return $matchingRules[0]->allows($userId, $capability, $context);
    }

    /**
     * @param list<string> $capabilities
     */
    public function canAny(int $userId, array $capabilities): bool
    {
        foreach (array_values(array_unique($capabilities)) as $capability) {
            if ($this->can($userId, $capability)) {
                return true;
            }
        }

        return false;
    }

    public function isSuperAdmin(int $userId): bool
    {
        return $userId > 0 && $this->checker->isSuperAdmin($userId);
    }
}
