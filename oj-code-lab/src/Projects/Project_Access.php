<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Addon\Context_Resolver;
use OjCodeLab\Addon\Runtime_Bridge;
use OjCodeLab\Support\Capabilities;
use OjCodeLab\Support\Shared_Content;
use WP_Error;

/**
 * Who may do what with a project. Template rules are local (owner, shared,
 * sample, site administrator); everything bound to a class or group is
 * re-authorized through the platform Context Gateway on every request:
 * assign (publish, edit settings), evaluate (grade), report (view) and
 * participate (a learner's own work).
 */
final class Project_Access {
    public const ASSIGN = 'assign';
    public const EVALUATE = 'evaluate';
    public const REPORT = 'report';
    public const PARTICIPATE = 'participate';

    /**
     * D-013 (Addon API 1.14): a template is a shared material "template"
     * (id = internal project id). Registered templates follow the platform
     * scope; legacy ones: visibility "site" = 사이트 공개, "private" = 나만,
     * creator = owner. Samples stay visible to every teacher and read-only.
     * The operator capability no longer opens other teachers' templates.
     * Older platforms keep the previous rule (owner, shared, sample, operator).
     *
     * @param array<string, mixed> $project
     */
    public static function can_view_template(array $project, int $user_id): bool {
        if ('template' !== $project['kind']) {
            return false;
        }
        if ('sample' === $project['visibility']) {
            return true;
        }
        if (! Shared_Content::available()) {
            return Capabilities::is_admin() || $project['ownerUserId'] === $user_id || 'site' === $project['visibility'];
        }
        $answer = Shared_Content::can_view(Shared_Content::TEMPLATE, (int) ($project['internalId'] ?? 0), $user_id);
        if (null !== $answer) {
            return $answer;
        }
        return ($user_id > 0 && $project['ownerUserId'] === $user_id) || 'site' === $project['visibility'];
    }

    /** Samples are never edited in place; templates by their creator and co-editors (D-013). */
    public static function can_edit_template(array $project, int $user_id): bool {
        if ('template' !== $project['kind'] || 'sample' === $project['visibility']) {
            return false;
        }
        if (! Shared_Content::available()) {
            return $project['ownerUserId'] === $user_id || Capabilities::is_admin();
        }
        $answer = Shared_Content::can_edit(Shared_Content::TEMPLATE, (int) ($project['internalId'] ?? 0), $user_id);
        if (null !== $answer) {
            return $answer;
        }
        return $user_id > 0 && $project['ownerUserId'] === $user_id;
    }

    /** Is this template registered with the platform (scope managed by the sharing panel)? */
    public static function is_shared_template(array $project): bool {
        return 'template' === $project['kind'] && 'sample' !== $project['visibility']
            && null !== Shared_Content::item(Shared_Content::TEMPLATE, (int) ($project['internalId'] ?? 0));
    }

    /**
     * Context authorization for an assignment. Returns the context revision or a 403.
     *
     * @param array<string, mixed> $project
     */
    public static function authorize(array $project, int $user_id, string $operation, ?int $learner_id = null): string|WP_Error {
        if ('assignment' !== $project['kind'] || null === $project['context']
            || ($operation === self::PARTICIPATE && ($project['status'] ?? null) !== 'published')) {
            return self::denied();
        }
        $revision = Context_Resolver::authorize($user_id, $project['context']['type'], $project['context']['id'], $operation, $learner_id);
        return null === $revision ? self::denied() : $revision;
    }

    public static function authorize_context(int $user_id, string $type, string $id, string $operation): string|WP_Error {
        if (! in_array($type, array('class', 'group'), true) || ! preg_match('/^[A-Za-z0-9:_-]{1,64}$/', $id)) {
            return new WP_Error('oj_code_lab_invalid_context', '배정 대상 형식이 올바르지 않습니다.', array('status' => 400));
        }
        $revision = Context_Resolver::authorize($user_id, $type, $id, $operation);
        return null === $revision ? self::denied() : $revision;
    }

    /**
     * 1.11.0: new assignments and retargeting accept only a group (학생 묶음).
     * A class (수업) is a bundle of problems, not a cohort; assignments made
     * for a class earlier keep working through authorize() unchanged.
     */
    public static function require_group_target(string $type): ?WP_Error {
        if ('group' === $type) {
            return null;
        }
        return new WP_Error('oj_code_lab_group_required', '프로젝트 과제는 그룹에만 배정할 수 있습니다. 그룹을 선택해 주세요. 이전에 수업에 배정한 과제는 그대로 열람·평가할 수 있습니다.', array('status' => 400));
    }

    /** Classes and groups the teacher manages; used to read existing assignments. @return list<array{type: string, id: string, label: string}> */
    public static function teaching_contexts(int $user_id): array {
        return Context_Resolver::list_teaching_contexts($user_id);
    }

    /** Groups the teacher can assign to (new assignments only). @return list<array{type: string, id: string, label: string}> */
    public static function assignable_groups(int $user_id): array {
        return Context_Resolver::list_teaching_contexts($user_id, array('group'));
    }

    /**
     * Classes and groups the learner belongs to, limited to $candidates.
     * Uses the platform learning-context list when available (one call),
     * otherwise authorizes "participate" per candidate (older platforms).
     *
     * @param list<array{type: string, id: string}> $candidates
     * @return list<array{type: string, id: string}>
     */
    public static function learner_contexts(int $user_id, array $candidates): array {
        if (array() === $candidates) {
            return array();
        }
        $wanted = array();
        foreach ($candidates as $context) {
            $wanted[$context['type'] . '|' . $context['id']] = $context;
        }
        $gateway = Runtime_Bridge::learning_contexts();
        $query_class = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonLearningContextQueryV1';
        if (null !== $gateway && class_exists($query_class)) {
            $found = array();
            $cursor = '';
            for ($page_no = 0; $page_no < 5; $page_no++) {
                $page = $gateway->listLearningContexts(new $query_class($user_id, array('class', 'group'), '', $cursor, 100));
                if (! $page->isSuccessful()) {
                    break;
                }
                foreach ($page->items() as $item) {
                    $key = $item->type() . '|' . $item->id();
                    if (isset($wanted[$key])) {
                        $found[$key] = $wanted[$key];
                    }
                }
                $cursor = $page->nextCursor();
                if ('' === $cursor) {
                    return array_values($found);
                }
            }
            return array_values($found);
        }
        $found = array();
        foreach (array_slice(array_values($wanted), 0, 100) as $context) {
            if (null !== Context_Resolver::authorize($user_id, $context['type'], $context['id'], self::PARTICIPATE)) {
                $found[] = $context;
            }
        }
        return $found;
    }

    private static function denied(): WP_Error {
        return new WP_Error('oj_code_lab_context_denied', '이 그룹(또는 이전 수업)의 프로젝트에 접근할 권한이 없습니다.', array('status' => 403));
    }
}
