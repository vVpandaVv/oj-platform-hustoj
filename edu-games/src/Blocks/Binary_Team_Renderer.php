<?php
declare(strict_types=1);
namespace EduGames\Blocks;
use EduGames\Support\Capabilities;

final class Binary_Team_Renderer {
    public static function render(array $attributes=array(),bool $is_block=false): string {
        return self::render_game('binary-conversion',$is_block);
    }
    public static function render_game(string $game,bool $is_block=false,string $screen='student',string $room='',bool $console=false): string {
        if(!in_array($screen,array('student','teacher','board'),true))$screen='student';
        $manage=Capabilities::can_manage()||Capabilities::can_admin();
        if($screen!=='student'&&!$manage)return '<p>교사 전용 화면입니다.</p>';
        if(!preg_match('/^[A-Z2-9]{6}$/D',$room))$room='';
        $device=$game==='device-matching';$vault=$game==='cipher-vault';$slug=$device?'device-team':($vault?'cipher-team':'binary-team');$title=$device?'장치 카드 매칭 팀전':($vault?'암호 금고 팀전':'이진수 아케이드 팀전');
        Game_Shell_Renderer::assets();
        wp_enqueue_style('edu-games-team-personal-'.$slug,plugins_url('blocks/'.($device?'device-matching':'binary-arcade').'/style.css',EDU_GAMES_FILE),array('oj-platform-ui-system', 'edu-games-shell'),EDU_GAMES_VERSION);
        wp_enqueue_style('edu-games-binary-team',plugins_url('assets/binary-team/style.css',EDU_GAMES_FILE),array('oj-platform-ui-system', 'edu-games-shell'),EDU_GAMES_VERSION);
        wp_enqueue_script('edu-games-binary-socket',plugins_url('assets/binary-team/socket.js',EDU_GAMES_FILE),array('oj-platform-ui'),EDU_GAMES_VERSION,true);
        wp_enqueue_script('edu-games-device-board',plugins_url('assets/device-team/board.js',EDU_GAMES_FILE),array('oj-platform-ui'),EDU_GAMES_VERSION,true);
        wp_enqueue_style('edu-games-arcade',plugins_url('assets/arcade/style.css',EDU_GAMES_FILE),['oj-platform-ui-system', 'edu-games-shell'],EDU_GAMES_VERSION);
        wp_enqueue_script('edu-games-vault-board',plugins_url('assets/arcade/vault-board.js',EDU_GAMES_FILE),['oj-platform-ui'],EDU_GAMES_VERSION,true);
        wp_enqueue_script('edu-games-vault-team-board',plugins_url('assets/arcade/vault-team.js',EDU_GAMES_FILE),['oj-platform-ui', 'edu-games-vault-board'],EDU_GAMES_VERSION,true);
        wp_enqueue_style('edu-games-device-team',plugins_url('assets/device-team/style.css',EDU_GAMES_FILE),array('oj-platform-ui-system', 'edu-games-binary-team'),EDU_GAMES_VERSION);
        wp_enqueue_style('edu-games-team-operations',plugins_url('assets/binary-team/operations.css',EDU_GAMES_FILE),array('oj-platform-ui-system', 'edu-games-device-team'),EDU_GAMES_VERSION);
        wp_enqueue_script('edu-games-team-operations',plugins_url('assets/binary-team/operations.js',EDU_GAMES_FILE),array('oj-platform-ui'),EDU_GAMES_VERSION,true);
        wp_enqueue_script('edu-games-binary-team',plugins_url('assets/binary-team/view.js',EDU_GAMES_FILE),array('oj-platform-ui', 'edu-games-shell','edu-games-binary-socket','edu-games-device-board','edu-games-vault-team-board','edu-games-team-operations'),EDU_GAMES_VERSION,true);
        $config=array('gameId'=>$game,'channel'=>$slug,'title'=>$title,'restUrl'=>esc_url_raw(rest_url('edu-games/v1/'.$slug)),'nonce'=>wp_create_nonce('wp_rest'),'relayUrl'=>plugins_url('binary-relay.php',EDU_GAMES_FILE),
            'currentUserId'=>get_current_user_id(),'isLoggedIn'=>is_user_logged_in(),'manage'=>$manage,'admin'=>Capabilities::can_admin(),'screen'=>$screen,'initialRoom'=>$room,
            'teacherUrl'=>home_url('/oj-console/addons/edu-games/team-games?game='.$game),'studentUrl'=>home_url('/oj-addons/edu-games/'.$slug),
            'boardUrl'=>home_url('/oj-addons/edu-games/team-board?game='.$game),
            'websocketUrl'=>\EduGames\Multiplayer\Realtime_Settings::url(),'creditsUrl'=>plugins_url('assets/device-matching/ATTRIBUTION.md',EDU_GAMES_FILE),
            'hubUrl'=>home_url('/oj-addons/edu-games/games'),'soloUrl'=>home_url('/oj-addons/edu-games/games/'.$game),'help'=>\EduGames\Games\Help_Catalog::get($game,true));
        if($screen==='student')unset($config['teacherUrl'],$config['boardUrl']);
        // D-011: the console teacher screen starts with the platform page header
        // and a server-rendered game switch; the public block keeps its own heading.
        $console=$console&&$screen==='teacher';
        // The game shell still needs its in-surface heading (tool buttons mount
        // there); in the console it only names the game.
        if($console){$config['consoleNav']=true;unset($config['hubUrl']);}
        $class='ojp-app edu-game binary-team'.($device?' device-team':'').($vault?' vault-team':'');$wrapper=$is_block?get_block_wrapper_attributes(array('class'=>$class)):'class="'.$class.'"';
        $shell_heading='<header class="ep-heading"><h2>'.esc_html($title.($screen==='teacher'?' · 교사 운영실':($screen==='board'?' · 현황판':''))).'</h2>'
            .($screen!=='student'?'<a class="bt-link" href="'.esc_url($config['studentUrl']).'">학생 참가 화면</a>':'')
            .($vault?'':'<a class="bt-link" href="'.esc_url($config['soloUrl']).'">'.esc_html__('개인전','edu-games').'</a>').'</header>';
        $page_heading='';
        if($console){
            $actions='<a class="ojp-button ojp-button--tinted" href="'.esc_url($config['studentUrl']).'">학생 참가 화면</a>'
                .($vault?'':'<a class="ojp-button ojp-button--plain" href="'.esc_url($config['soloUrl']).'">'.esc_html__('개인전','edu-games').'</a>');
            $page_heading='<header class="ojp-page-header"><div><p class="ojp-eyebrow">'.esc_html__('학습 활동','edu-games').'</p><h1>'.esc_html__('실시간 팀전','edu-games').'</h1>'
                .'<p>'.esc_html($title.' 경기를 만들고 운영합니다.').'</p></div><div class="ojp-heading-actions">'.$actions.'</div></header>'
                .'<nav class="ojp-tabs eg-team-game-tabs" aria-label="팀전 게임">';
            foreach(array('binary-conversion'=>'이진수 아케이드','device-matching'=>'장치 카드 매칭','cipher-vault'=>'암호 금고') as $id=>$label){
                $page_heading.='<a class="ojp-tab'.($id===$game?' is-active" aria-current="page':'').'" href="'.esc_url(home_url('/oj-console/addons/edu-games/team-games?game='.$id)).'">'.esc_html($label).'</a>';
            }
            $page_heading.='</nav>';
            $shell_heading='<header class="ep-heading"><h2>'.esc_html($title).'</h2></header>';
        }
        return $page_heading.'<section '.$wrapper.' data-team-screen="'.$screen.'" data-binary-team data-config="'.esc_attr(wp_json_encode($config)).'">'
            .'<div class="bt-shell '.($device?'oj-device-shell':'oj-binary-shell').'">'.$shell_heading
            .($vault?Game_Shell_Renderer::cipher_navigation('team'):'')
            .'<p class="bt-message" data-bt-message role="status" aria-live="polite"></p><div data-bt-app></div></div></section>';
    }
}
