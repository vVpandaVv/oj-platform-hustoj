<?php
declare(strict_types=1);

namespace FocusTracker\Rest\Controllers;

use FocusTracker\Addon\Context_Resolver;
use FocusTracker\Support\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Lets the console dashboard's "새 활동 만들기" form populate a group
 * picker without the addon touching oj-platform's internal repositories —
 * thin passthrough to Context_Resolver::list_teaching_contexts().
 *
 * New schedules target groups only, so the default list contains groups.
 * `?scope=filter` also returns classes so older class-targeted schedules
 * stay filterable; those rows carry `legacy: true` and are never offered
 * as a new target.
 */
final class Contexts_Controller {
    public static function register_routes(): void {
        register_rest_route('focus-tracker/v1', '/contexts', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'index'),
            'permission_callback' => array(__CLASS__, 'can_manage'),
        ));
    }

    public static function can_manage(): bool|WP_Error {
        return Capabilities::can_manage() ?: new WP_Error('focus_tracker_forbidden', __('관리 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
    }

    public static function index(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if ('review' === $request->get_param('scope')) {
            $actor = get_current_user_id();
            $group = $request->get_param('context_id');
            if (!is_string($group) || strlen($group) > 160 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]*$/D', $group)) {
                return new WP_Error('focus_tracker_invalid_group', __('대상 그룹을 선택해 주세요.', 'focus-tracker'), ['status'=>400]);
            }
            try {
                $revision = Context_Resolver::authorize($actor, 'group', $group, Context_Resolver::OPERATION_MANAGE);
                if ($revision === null) { return new WP_Error('focus_tracker_context_denied', __('이 그룹을 관리할 권한이 없습니다.', 'focus-tracker'), ['status'=>403]); }
                $roster = Context_Resolver::verified_learner_ids($actor, 'group', $group, $revision);
            } catch (\Throwable $e) { $roster = null; }
            return $roster === null ? new WP_Error('focus_tracker_roster_unavailable', __('그룹 명단을 확인할 수 없습니다.', 'focus-tracker'), ['status'=>503])
                : rest_ensure_response(['learnerCount'=>count($roster)]);
        }
        $filter = 'filter' === $request->get_param('scope');
        $contexts = Context_Resolver::list_teaching_contexts(get_current_user_id(), $filter ? array('group', 'class') : array('group'));

        return rest_ensure_response(array_map(static function (array $context): array {
            return array(
                'type' => $context['type'],
                'id' => $context['id'],
                'label' => $context['label'],
                'legacy' => 'group' !== $context['type'],
            );
        }, $contexts));
    }
}
