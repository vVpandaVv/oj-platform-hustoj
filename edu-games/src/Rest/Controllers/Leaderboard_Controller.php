<?php
declare(strict_types=1);

namespace EduGames\Rest\Controllers;

use EduGames\Games\Game_Visibility;
use EduGames\Groups\Group_Ranking_Service;
use EduGames\Rankings\Leaderboard_Service;
use EduGames\Support\Capabilities;

final class Leaderboard_Controller {
    public static function register_routes(): void {
        register_rest_route(
            'edu-games/v1',
            '/leaderboards/game/(?P<game>[a-z0-9-]+)',
            array(
                'methods' => \WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_game_leaderboard'),
                'permission_callback' => array(__CLASS__, 'can_read_leaderboard'),
                'args' => array(
                    'game' => array(
                        'required' => true,
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'limit' => array(
                        'required' => false,
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        register_rest_route(
            'edu-games/v1',
            '/leaderboards/groups',
            array(
                'methods' => \WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_group_standings'),
                'permission_callback' => array(__CLASS__, 'can_read_leaderboard'),
                'args' => array(
                    'game' => array(
                        'required' => true,
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'limit' => array(
                        'required' => false,
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        register_rest_route('edu-games/v1','/leaderboards/group-members',array(
            'methods'=>\WP_REST_Server::READABLE,
            'callback'=>array(__CLASS__,'get_group_members'),
            'permission_callback'=>array(__CLASS__,'can_read_leaderboard'),
            'args'=>array('game'=>array('required'=>true,'sanitize_callback'=>'sanitize_key')),
        ));

    }

    // Viewing rankings is a legitimate oversight need for teachers/managers
    // even without the addon's own "play" capability explicitly assigned to
    // their role — matches the manage-bypass already used elsewhere (see
    // Capabilities::can_preview_closed()).
    public static function can_read_leaderboard(): bool {
        return Capabilities::can_play() || Capabilities::can_manage();
    }

    public static function get_group_standings(\WP_REST_Request $request) {
        $game = sanitize_key((string) $request->get_param('game'));

        if (!isset(\edu_games_registry()->catalog(false)[$game]) || (!Capabilities::can_preview_closed() && !Game_Visibility::can_read_records($game))) {
            return new \WP_Error(
                'edu_games_closed',
                __('이 게임은 현재 공개되지 않았습니다.', 'edu-games'),
                array('status' => 404)
            );
        }

        $result=Group_Ranking_Service::page($game,(string)($request->get_param('variant')??'arcade'),(string)$request->get_param('level'),$request->get_param('page'),$request->get_param('perPage'));
        return is_wp_error($result)?$result:rest_ensure_response($result);
    }

    public static function get_game_leaderboard(\WP_REST_Request $request) {
        $game = sanitize_key((string) $request['game']);

        if (!isset(\edu_games_registry()->catalog(false)[$game]) || (!Capabilities::can_preview_closed() && !Game_Visibility::can_read_records($game))) {
            return new \WP_Error(
                'edu_games_closed',
                __('이 게임은 현재 공개되지 않았습니다.', 'edu-games'),
                array('status' => 404)
            );
        }

        $limit = absint($request->get_param('limit') ?? 0);

        if ($request->get_param('page') !== null) {
            $result = Leaderboard_Service::page($game,$request->get_param('page'),$request->get_param('perPage'));
            if(!is_wp_error($result)&&$request->get_param('overview')){
                $overview=Leaderboard_Service::overview($game);if(is_wp_error($overview))return $overview;$result['overview']=$overview;
            }
            return is_wp_error($result) ? $result : rest_ensure_response($result + array('game'=>$game,'myRank'=>isset($result['overview'])?($result['overview']['personal']['rank']??null):Leaderboard_Service::rank_for_user($game,get_current_user_id())));
        }

        return rest_ensure_response(
            array(
                'game' => $game,
                'leaderboard' => Leaderboard_Service::for_game($game, $limit),
                'myRank' => Leaderboard_Service::rank_for_user($game, get_current_user_id()),
            )
        );
    }

    public static function get_group_members(\WP_REST_Request $request) {
        $game=sanitize_key((string)$request->get_param('game'));
        if(!isset(\edu_games_registry()->catalog(false)[$game])||(!Capabilities::can_preview_closed()&&!Game_Visibility::can_read_records($game)))
            return new \WP_Error('edu_games_closed',__('이 게임은 현재 공개되지 않았습니다.','edu-games'),array('status'=>404));
        $result=Group_Ranking_Service::members($game,(string)($request->get_param('variant')??'arcade'),(string)$request->get_param('level'),
            $request->get_param('group_id')??'',$request->get_param('page'),$request->get_param('perPage'));
        return is_wp_error($result)?$result:rest_ensure_response($result);
    }
}
