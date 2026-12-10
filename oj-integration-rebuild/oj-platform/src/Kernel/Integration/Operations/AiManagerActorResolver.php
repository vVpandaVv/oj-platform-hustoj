<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Operations;

use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider, UserProfileRepository, WordPressUserGateway};
use CodingPanda\OjPlatform\Modules\Classes\Contract\ClassContextAccess;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use DomainException;

final class AiManagerActorResolver
{
    public function __construct(private readonly WordPressUserGateway $users, private readonly UserProfileRepository $profiles,
        private readonly CurrentAccountProvider $current, private readonly ClassContextAccess $classes,
        private readonly GroupContextAccess $groups, private readonly Authorization $permissions,
        private readonly ?\CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog $addons = null) {}

    public function __invoke(?int $actor): array
    {
        $actor ??= $this->current->current()->identity()?->userId();
        if ($actor === null || $actor < 1 || $this->users->findById($actor) === null
            || $this->profiles->find($actor)?->accessStatus()->value !== 'active') {
            throw new DomainException('AI Manager 요청자의 활성 OJ 계정을 확인할 수 없습니다.');
        }
        $managedClasses = [];
        foreach ($this->classes->managedBy($actor) as $class) {
            if ($class->isEnabled() && !$class->isDeleted() && $this->classes->canManage($actor, $class)) { $managedClasses[] = 'class:' . $class->id(); }
        }
        $managedGroups = [];
        foreach ($this->groups->managedBy($actor) as $group) {
            if ($group->isEnabled() && !$group->isDeleted() && $this->groups->canManage($actor, $group)) { $managedGroups[] = 'group:' . $group->id(); }
        }
        $teacher = $managedClasses !== [] || $managedGroups !== [] || $this->permissions->can($actor, 'oj_create_classes');
        foreach ($this->addons?->groups() ?? [] as $addon) {
            foreach ($addon->capabilities(\CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup::OPERATE) as $capability) {
                if ($this->permissions->can($actor, $capability)) { $teacher = true; break 2; }
            }
        }
        $staff = $this->permissions->can($actor, 'oj_manage_settings');
        $role = $staff ? 'staff' : ($teacher ? 'teacher' : 'student');
        $courses = [...$managedClasses, ...$managedGroups];
        if ($role === 'student') {
            $courses = [];
            foreach ($this->classes->learningBy($actor) as $class) {
                if ($class->isEnabled() && !$class->isDeleted() && $this->classes->isActiveLearner($class->id(), $actor)) { $courses[] = 'class:' . $class->id(); }
            }
            foreach ($this->groups->learningBy($actor) as $group) {
                if ($group->isEnabled() && !$group->isDeleted() && $this->groups->isActiveMember($group->id(), $actor)) { $courses[] = 'group:' . $group->id(); }
            }
        }
        $courses = array_values(array_unique($courses)); sort($courses);
        if (count($courses) > 64) { throw new DomainException('AI Manager 수업 범위가 64개를 초과했습니다. 범위 지정 연결이 필요합니다.'); }
        return ['actor_id' => $actor, 'role' => $role, 'course_ids' => $courses];
    }
}
