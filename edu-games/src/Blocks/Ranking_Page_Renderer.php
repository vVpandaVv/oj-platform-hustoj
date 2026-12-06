<?php
declare(strict_types=1);
namespace EduGames\Blocks;
use EduGames\Support\Capabilities;
use EduGames\Games\{Game_Visibility,Game_Category_Labels};

final class Ranking_Page_Renderer {
    private static function levels(string $class): array {
        $rows=array();foreach($class::levels() as $id=>$level)$rows[]=array('id'=>$id,'title'=>$level['title']);return $rows;
    }
    public static function games(): array {
        $registry=function_exists('edu_games_registry')?edu_games_registry()->catalog(false):array();$games=array();
        foreach($registry as $id=>$game){
            if(($game['status']??'')!=='playable'||(!Game_Visibility::can_read_records($id)&&!Capabilities::can_preview_closed()))continue;
            $variants=array();$play=isset(\EduGames\Play\Catalog::GAMES[$id]);$canRun=Capabilities::can_play()&&Game_Visibility::can_read_records($id);
            if($play&&$canRun){$variants[]=array('id'=>'play','title'=>'현재 게임 · 오늘의 도전','api'=>'/play/'.$id.'/summary','archive'=>'/play/'.$id.'/archive','levels'=>self::levels(\EduGames\Play\Catalog::game($id)));}
            if($id==='code-typing')foreach(array('typing-v5'=>array('검정 v5 · 줄별 공백 반영 · Enter만',\EduGames\Typing\Rules::VERSION,'enter'),'typing-v5-space'=>array('검정 v5 · 줄별 공백 반영 · Enter·Space 동일',\EduGames\Typing\Rules::VERSION,'space-enter'),'typing-v4'=>array('검정 v4 · 공백 포함·수정 후 · Enter만',\EduGames\Typing\Rules::SPACE_VERSION,'enter'),'typing-v4-space'=>array('검정 v4 · 공백 포함·수정 후 · Enter·Space 동일',\EduGames\Typing\Rules::SPACE_VERSION,'space-enter'),'typing-v3'=>array('이전 검정 v3 · Enter만',\EduGames\Typing\Rules::PREVIOUS_VERSION,'enter'),'typing-v3-space'=>array('이전 검정 v3 · Space·Enter 허용',\EduGames\Typing\Rules::PREVIOUS_VERSION,'space-enter'),'typing-v2'=>array('이전 검정 v2 · 연속 일치 CPM',\EduGames\Typing\Rules::LEGACY_VERSION,'enter')) as $variant=>[$title,$version,$lineEnding])$variants[]=array('id'=>$variant,'title'=>$title,'version'=>$version,'lineEnding'=>$lineEnding,'api'=>'/typing/leaderboard','levels'=>array_map(static fn($s)=>array('id'=>$s['id'],'title'=>strtoupper($s['language']).' · '.$s['title']),\EduGames\Typing\Service::samples()));
            if(in_array($id,['cipher-vault','dance-bot'],true)) {
                $variants[]=['id'=>'verified-arcade','title'=>'현재 규칙 · 오늘의 완주 기록','api'=>'/arcade/'.$id.'/ranking','levels'=>[['id'=>'standard','title'=>'표준'],['id'=>'challenge','title'=>'도전']]];
            } else $variants[]=array('id'=>'arcade','title'=>$play?'이전 아케이드':'개인 최고 기록','levels'=>array());
            if($id==='code-typing')$variants[count($variants)-1]['title']='이전 검정 · 기존 CPM';
            $category=(string)($game['category']??'data-basics');
            $games[]=array('id'=>$id,'title'=>$play?\EduGames\Play\Catalog::TITLES[$id]:$game['title'],'category'=>Game_Category_Labels::label($category),'categoryId'=>$category,
                'icon'=>match($category){'hardware'=>'memory-stick','ai'=>'lightbulb','algorithms'=>'list','data-analysis'=>'chart-no-axes-column',default=>'database'},
                'tone'=>match($category){'hardware'=>'coral','ai'=>'amber','algorithms'=>'mint',default=>'blue'},'variants'=>$variants,
                'url'=>home_url('/oj-addons/edu-games/games/'.$id));
        }
        return $games;
    }
    public static function render(string $scope="overall"): string {
        $scope=in_array($scope,['overall','groups','members'],true)?$scope:'overall';
        Rank_Pager_Renderer::assets();
        wp_enqueue_style('edu-games-ranking-page',plugins_url('assets/rankings/page.css',EDU_GAMES_FILE),array('oj-platform-ui-system', 'edu-games-rank-pager'),EDU_GAMES_VERSION);
        wp_enqueue_script('edu-games-ranking-page',plugins_url('assets/rankings/page.js',EDU_GAMES_FILE),array('oj-platform-ui', 'edu-games-rank-pager'),EDU_GAMES_VERSION,true);
        $config=array('scope'=>$scope,'restUrl'=>esc_url_raw(rest_url('edu-games/v1')),'nonce'=>wp_create_nonce('wp_rest'),'games'=>self::games(),
            'userId'=>get_current_user_id(),'userName'=>(string)wp_get_current_user()->display_name,'isLoggedIn'=>is_user_logged_in(),
            'canView'=>Capabilities::can_play()||Capabilities::can_manage(),'canManage'=>Capabilities::can_manage(),
            'icons'=>plugins_url('assets/shell/icons.svg',EDU_GAMES_FILE),'hubUrl'=>home_url('/oj-addons/edu-games/games'),'groupMembersPath'=>'/leaderboards/group-members');
        return '<section class="ojp-app edu-rankings ojp-workspace ojp-workspace--list" data-ojp-density="compact" data-rankings-page data-config="'.esc_attr(wp_json_encode($config)).'">'
            .'<header class="ojp-workspace__header er-page-heading"><div class="ojp-workspace__identity"><p>교육 게임</p><h1>게임 순위</h1></div><a class="ojp-button ojp-button--plain er-back" href="'.esc_url($config['hubUrl']).'">게임 허브 <svg aria-hidden="true"><use href="'.esc_url($config['icons']).'#arrow-right"></use></svg></a></header>'
            .'<div data-er-app></div></section>';
    }
}
