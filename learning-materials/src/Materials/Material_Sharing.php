<?php
declare(strict_types=1);

namespace LearningMaterials\Materials;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use LearningMaterials\Addon\Runtime_Bridge;
use LearningMaterials\Support\Capabilities;
use Throwable;

/**
 * D-013 shared-material rules for a learning material (item type
 * "material"). Only the creator and co-editors edit or delete; the manage
 * capability alone no longer edits other teachers' materials.
 *
 * Registered materials follow the platform's scope (나만/학교 내부/사이트 공개).
 * Legacy materials (never registered) follow:
 *   - creator = uploaded_by_user_id; only the creator edits.
 *   - scope = 사이트 공개 when publication_status is "published" and no group
 *     is assigned, otherwise 학교 내부 (the creator's schools).
 *   - uploaded_by_user_id = 0 (unknown creator): the pre-1.14 rule stays
 *     (every manage-cap holder edits, visibility unchanged).
 * Group restrictions stay on top of the scope: a member of an assigned
 * group always sees the material (the teacher handed it to that group).
 *
 * Without the school gateway (platform before Addon API 1.14) every method
 * answers with the pre-1.14 behaviour.
 */
final class Material_Sharing {
    public const ITEM_TYPE = 'material';

    private ?AddonSchoolGatewayV1 $schools;

    public function __construct(?AddonSchoolGatewayV1 $schools = null, bool $use_runtime = true) {
        $this->schools = $schools ?? ($use_runtime ? Runtime_Bridge::schools() : null);
    }

    public function available(): bool {
        return null !== $this->schools;
    }

    /**
     * May the user change or delete this material? The caller still checks
     * the manage capability (uploading is a teacher action).
     */
    public function can_edit(int $user_id, Material $material, ?bool $has_manage = null): bool {
        $has_manage ??= Capabilities::can_manage();
        if (null === $this->schools) {
            return $has_manage;
        }
        if ($user_id <= 0 || $material->id <= 0) {
            return false;
        }
        try {
            $answer = $this->schools->canEditShared($user_id, self::ITEM_TYPE, $material->id);
        } catch (Throwable) {
            return false;
        }
        if (null !== $answer) {
            return $answer;
        }
        if ($material->uploaded_by_user_id > 0) {
            return $user_id === $material->uploaded_by_user_id;
        }

        return $has_manage;
    }

    /**
     * Does the material's sharing scope reach this user? Group membership is
     * checked separately by Material_Access.
     *
     * @param list<string> $group_ids
     */
    public function in_scope(int $user_id, Material $material, array $group_ids): bool {
        if (null === $this->schools || $material->id <= 0) {
            return true;
        }
        try {
            $answer = $this->schools->canViewShared($user_id, self::ITEM_TYPE, $material->id);
            if (null !== $answer) {
                return $answer;
            }
            if ($material->uploaded_by_user_id <= 0) {
                return true;
            }
            if ($user_id === $material->uploaded_by_user_id) {
                return true;
            }
            if ('published' === $material->publication_status && array() === $group_ids) {
                return true;
            }
            if ($user_id <= 0) {
                return false;
            }
            foreach ($this->schools->schoolKeysOf($material->uploaded_by_user_id) as $school_key) {
                if ($this->schools->belongsTo($user_id, (int) $school_key)) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /** Register a newly uploaded material (default scope 학교 내부). */
    public function register(int $creator_user_id, int $material_id): void {
        if (null === $this->schools || $creator_user_id <= 0 || $material_id <= 0) {
            return;
        }
        try {
            $this->schools->registerShared($creator_user_id, self::ITEM_TYPE, $material_id);
        } catch (Throwable) {
            // The material stays usable under the legacy rule (creator = uploader).
        }
    }

    public function forget(int $material_id): void {
        if (null === $this->schools || $material_id <= 0) {
            return;
        }
        try {
            $this->schools->forgetShared(self::ITEM_TYPE, $material_id);
        } catch (Throwable) {
            // Nothing else to clean up; a stale share row points at a missing material.
        }
    }

    /** Platform "공개 범위 · 편집 권한" panel; '' for legacy materials or old platforms. */
    public function panel_html(int $viewer_user_id, int $material_id, string $return_path): string {
        if (null === $this->schools || $viewer_user_id <= 0 || $material_id <= 0) {
            return '';
        }
        try {
            return $this->schools->sharingPanelHtml($viewer_user_id, self::ITEM_TYPE, $material_id, $return_path);
        } catch (Throwable) {
            return '';
        }
    }
}
