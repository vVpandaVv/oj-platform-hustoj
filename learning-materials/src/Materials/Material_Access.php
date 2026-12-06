<?php
declare(strict_types=1);

namespace LearningMaterials\Materials;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonTeachingContextQueryV1;
use LearningMaterials\Addon\Runtime_Bridge;
use LearningMaterials\Support\Capabilities;
use Throwable;

/**
 * Group-based visibility rule for a material: no groups assigned means the
 * material is public to every logged-in member; otherwise the viewer must
 * be an active member of at least one assigned group, or hold the manage
 * capability. Membership is checked via authorize() with operation
 * 'participate' — the platform's Real Gateway treats view/assign/evaluate/
 * report/manage as staff-only (they all require the actor to already
 * manage the group), so 'participate' is the only operation that performs
 * the self-membership check an ordinary viewer needs.
 *
 * If the platform never granted this addon a Context gateway (declined at
 * registration, or the runtime bridge never connected), group-restricted
 * materials fail CLOSED — nobody but managers can see them — rather than
 * silently becoming public, since we can no longer verify membership.
 */
final class Material_Access {
    private ?Material_Sharing $sharing = null;

    /** @var array<string, bool> */
    private array $membership = array();

    public function __construct(?Material_Sharing $sharing = null) {
        $this->sharing = $sharing;
    }

    /**
     * With a material on a platform with the school gateway (D-013), the
     * sharing scope applies too: creators and co-editors always see it; a
     * material without groups is visible within its scope; a group-restricted
     * material is visible to members of an assigned group, and to manage-cap
     * holders only within its scope. See Material_Sharing for legacy rules.
     *
     * @param list<string> $group_ids
     */
    public function can_view(int $viewer_user_id, array $group_ids, ?Material $material = null): bool {
        if (null !== $material) {
            $sharing = $this->sharing ??= new Material_Sharing();
            if ($sharing->available()) {
                $manager = $this->is_manager($viewer_user_id);
                if ($viewer_user_id > 0 && $sharing->can_edit($viewer_user_id, $material, $manager)) {
                    return true;
                }
                if (array() === $group_ids) {
                    return $sharing->in_scope($viewer_user_id, $material, $group_ids);
                }
                if ($manager && $sharing->in_scope($viewer_user_id, $material, $group_ids)) {
                    return true;
                }

                return $this->is_member($viewer_user_id, $group_ids);
            }
        }
        if (array() === $group_ids) {
            return true;
        }
        if ($this->is_manager($viewer_user_id)) {
            return true;
        }

        return $this->is_member($viewer_user_id, $group_ids);
    }

    private function is_manager(int $viewer_user_id): bool {
        return $viewer_user_id > 0
            && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)
            && user_can($viewer_user_id,\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(Capabilities::MANAGE));
    }

    /** @param list<string> $group_ids */
    private function is_member(int $viewer_user_id, array $group_ids): bool {
        $gateway = Runtime_Bridge::context_gateway();
        if (null === $gateway) {
            return false;
        }

        foreach ($group_ids as $group_id) {
            $key = $viewer_user_id . '|' . $group_id;
            try {
                if ($this->membership[$key] ??= $gateway->authorize(new AddonContextAccessRequestV1(
                    $viewer_user_id,
                    'group',
                    $group_id,
                    'participate'
                ))->isAllowed()) return true;
            } catch (Throwable $error) {
                continue;
            }
        }

        return false;
    }

    /**
     * Labels of the groups a material is restricted to, resolved from the
     * viewer's own authorize() snapshots (only ever returns groups the
     * viewer can actually see). Returns '' both when the material has no
     * group restriction and when none of its groups resolved for this
     * viewer. Managers resolve staff-authorized snapshots first because
     * managing a group does not imply student membership. Callers should
     * treat an empty result plus a non-empty
     * $group_ids as "restricted, but no readable label".
     *
     * @param list<string> $group_ids
     */
    public function scope_label(int $viewer_user_id, array $group_ids): string {
        if (array() === $group_ids) {
            return '';
        }
        $gateway = Runtime_Bridge::context_gateway();
        if (null === $gateway) {
            return '';
        }

        $labels = array();
        $operations = Capabilities::can_manage() ? array('view', 'participate') : array('participate');
        foreach ($group_ids as $group_id) {
            foreach ($operations as $operation) {
                try {
                    $decision = $gateway->authorize(new AddonContextAccessRequestV1(
                        $viewer_user_id,
                        'group',
                        $group_id,
                        $operation
                    ));
                } catch (Throwable $error) {
                    continue;
                }
                if ($decision->isAllowed() && null !== $decision->snapshot()) {
                    $label = $decision->snapshot()->label();
                    if ('' !== trim($label)) {
                        $labels[] = $label;
                        break;
                    }
                }
            }
        }

        return implode(', ', $labels);
    }

    /**
     * Groups the given user manages, for the console form's checkbox list —
     * this is deliberately listTeachingContexts() (staff-side: "groups I
     * manage"), not listLearningContexts() (learner-side: "groups I'm
     * enrolled in"). A manager uploading materials is almost never also an
     * enrolled member of their own group, so the learner-side call would
     * come back empty for exactly the accounts that need this picker.
     *
     * @return array<string, string> group_id => label
     */
    public function group_choices(int $user_id): array {
        $gateway = Runtime_Bridge::context_gateway();
        if (null === $gateway) {
            return array();
        }

        $choices = array();
        $cursor = '';
        do {
            $page = $gateway->listTeachingContexts(new AddonTeachingContextQueryV1($user_id, array('group'), '', $cursor, 100));
            if (! $page->isSuccessful()) {
                break;
            }
            foreach ($page->items() as $summary) {
                $choices[$summary->id()] = $summary->label();
            }
            $cursor = $page->nextCursor();
        } while ('' !== $cursor && count($choices) < 500);

        return $choices;
    }
}
