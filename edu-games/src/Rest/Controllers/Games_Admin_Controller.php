<?php
declare(strict_types=1);

namespace EduGames\Rest\Controllers;

use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;

/**
 * Operator-only game catalog management, used by the OJ Console addon
 * page instead of a standalone WordPress admin menu (C28-R01).
 */
final class Games_Admin_Controller {
    public static function register_routes(): void {
        register_rest_route(
            'edu-games/v1',
            '/admin/games',
            array(
                'methods' => \WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'list_games'),
                'permission_callback' => array(Capabilities::class, 'can_manage'),
            )
        );

        register_rest_route(
            'edu-games/v1',
            '/admin/games/visibility',
            array(
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'save_visibility'),
                'permission_callback' => array(Capabilities::class, 'can_manage'),
            )
        );
    }

    public static function list_games(\WP_REST_Request $request) {
        $games = function_exists('edu_games_registry') ? \edu_games_registry()->catalog(false) : array();
        // D-013: the value this person edits (school default for its admin,
        // otherwise their own value in that school; site option on older platforms).
        $user_id = (int) get_current_user_id();
        $closed_ids = Game_Visibility::editor_closed_ids($user_id, Game_Visibility::editor_school($user_id, $request->get_param('school')));

        return rest_ensure_response(
            array_values(
                array_map(
                    static function (array $game) use ($closed_ids): array {
                        $game_id = sanitize_key((string) ($game['id'] ?? ''));

                        return array(
                            'id' => $game_id,
                            'title' => (string) ($game['title'] ?? $game_id),
                            'description' => (string) ($game['description'] ?? ''),
                            'category' => (string) ($game['category'] ?? ''),
                            'status' => (string) ($game['status'] ?? 'planned'),
                            'statusLabel' => (string) ($game['statusLabel'] ?? ''),
                            'block' => (string) ($game['block'] ?? ''),
                            'shortcode' => (string) ($game['shortcode'] ?? ''),
                            'isOpen' => ! in_array($game_id, $closed_ids, true),
                        );
                    },
                    $games
                )
            )
        );
    }

    public static function save_visibility(\WP_REST_Request $request) {
        $games = function_exists('edu_games_registry') ? \edu_games_registry()->catalog(false) : array();
        $all_ids = array_keys($games);

        $params = $request->get_json_params();
        $open_ids = is_array($params) && isset($params['openIds']) && is_array($params['openIds'])
            ? array_map('sanitize_key', $params['openIds'])
            : array();

        $user_id = (int) get_current_user_id();
        $school = Game_Visibility::editor_school($user_id, is_array($params) ? ($params['school'] ?? null) : null);
        try {
            $target = Game_Visibility::save_open_ids($open_ids, $all_ids, $user_id, $school);
        } catch (\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1 $error) {
            $denied = 'addon_access_denied' === $error->problem()->code();

            return new \WP_Error('edu_games_visibility', $denied ? $error->getMessage() : '공개 설정을 저장하지 못했습니다. 잠시 뒤 다시 시도해 주세요.', array('status' => $denied ? 403 : 503));
        }
        $response = array('saved' => true, 'target' => $target);
        $schools = \EduGames\Addon\AiModelLab\Runtime_Bridge::schools();
        if ('teacher' === $target && null !== $schools && null !== $school) {
            try {
                $response['bannerHtml'] = $schools->teacherDefaultBannerHtml($user_id, Game_Visibility::SCHOOL_KEY, $school, Game_Visibility::built_in(), \EduGames\Addon\Console_Manage_Page_Handler::return_path($user_id, $school));
            } catch (\Throwable $error) {
                $response['bannerHtml'] = '';
            }
        }

        return rest_ensure_response($response);
    }
}
