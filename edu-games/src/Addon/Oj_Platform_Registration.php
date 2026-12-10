<?php
declare(strict_types=1);

namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Blocks\AI_Model_Lab_Renderer;
use EduGames\Blocks\Binary_Arcade_Renderer;
use EduGames\Blocks\Character_Code_Renderer;
use EduGames\Blocks\Code_Typing_Renderer;
use EduGames\Blocks\Device_Matching_Renderer;
use EduGames\Blocks\Image_Data_Renderer;
use EduGames\Blocks\Keyword_Rain_Renderer;
use EduGames\Games\Modules\AI_Model_Lab\AI_Model_Lab_Module;
use EduGames\Games\Modules\Binary_Conversion\Binary_Conversion_Module;
use EduGames\Games\Modules\Character_Code\Character_Code_Module;
use EduGames\Games\Modules\Code_Typing\Code_Typing_Module;
use EduGames\Games\Modules\Device_Matching\Device_Matching_Module;
use EduGames\Games\Modules\Image_Data\Image_Data_Module;
use EduGames\Games\Modules\Keyword_Rain\Keyword_Rain_Module;
use EduGames\Support\Capabilities;
use EduGames\Support\Legacy_Play_Capability;

/**
 * Registers this plugin as an oj-platform Addon API v1 addon: one Console
 * menu over three console pages (local navigation), one PublicUI hub page/menu, and one PublicUI play
 * page per playable game — all wired to the same shortcode/block Renderer
 * classes so markup is never duplicated across entry points.
 */
final class Oj_Platform_Registration {
    public static function register(): void {
        add_action('oj_platform_register_addons', array(__CLASS__, 'build'), 10, 1);
    }

    public static function build(AddonRegistrationGatewayV1 $gateway): void {
        $gateway->register('edu-games', array(__CLASS__, 'manifest'));
    }

    public static function manifest(AddonManifestBuilderV1 $addon): void {
        $addon->manifest(
            namespace: 'edu_games',
            version: EDU_GAMES_VERSION,
            pluginFile: EDU_GAMES_FILE,
            requiresPlatform: '>=2.18.4 <3.0.0',
            requiresAddonApi: '^1.17',
            diagnosticLabel: '교육 게임 애드온',
            supportReference: 'edu-games/addon-api-v1'
        );

        $addon->capability(new AddonCapabilityDefinitionV1(Capabilities::PLAY, '교육 게임 플레이', 'learner'));
        $addon->capability(new AddonCapabilityDefinitionV1(Capabilities::MANAGE, '교육 게임 운영', 'educator'));
        $addon->capability(new AddonCapabilityDefinitionV1(Capabilities::ADMIN, '교육 게임 관리', 'operator'));

        self::register_console($addon);
        if(method_exists($addon,'registerAssessmentWorkflowSource')){$addon->registerAssessmentWorkflowSource([Workflow_Source::class,'load']);}
        if(method_exists($addon,'registerParticipationSource'))$addon->registerParticipationSource([\EduGames\Typing\Participation::class,'authorize']);
        if (method_exists($addon, 'registerLearningWorkspace')) {
            $addon->registerLearningWorkspace('교육 게임', [Learning_Workspace::class, 'query']);
        }
        self::register_public_hub($addon);
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.binary_team_assets', 'edu-games-binary-team',
            array('blocks/binary-arcade/style.css','blocks/device-matching/style.css','assets/binary-team/style.css','assets/device-team/style.css','assets/binary-team/operations.css','assets/arcade/style.css'), array('assets/binary-team/socket.js','assets/device-team/board.js','assets/arcade/vault-board.js','assets/arcade/vault-team.js','assets/binary-team/operations.js','assets/binary-team/view.js'), array(), EDU_GAMES_VERSION
        ));
        $addon->publicPage(new AddonPublicPageDefinitionV1(
            'addon.edu_games.binary_team', '/oj-addons/edu-games/binary-team',
            new Binary_Team_Page_Handler(), Capabilities::PLAY,
            array('addon.edu_games.shell_assets', 'addon.edu_games.binary_team_assets')
        ));
        self::register_play_assets($addon);
        $addon->publicPage(new AddonPublicPageDefinitionV1('addon.edu_games.cipher_team','/oj-addons/edu-games/cipher-team',new Cipher_Team_Page_Handler(),Capabilities::PLAY,['addon.edu_games.shell_assets','addon.edu_games.binary_team_assets']));
        $addon->publicPage(new AddonPublicPageDefinitionV1(
            'addon.edu_games.device_team','/oj-addons/edu-games/device-team',new Device_Team_Page_Handler(),Capabilities::PLAY,
            array('addon.edu_games.shell_assets','addon.edu_games.binary_team_assets')
        ));
        $addon->publicPage(new AddonPublicPageDefinitionV1(
            'addon.edu_games.team_board','/oj-addons/edu-games/team-board',new Team_Operations_Page_Handler(true),Capabilities::MANAGE,
            array('addon.edu_games.shell_assets','addon.edu_games.binary_team_assets')
        ));
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.shell_assets', 'edu-games-shell',
            array('assets/shell/shell.css','assets/shell/layouts.css'), array('assets/shell/shell.js'),
            array(), self::asset_version(array('assets/shell/shell.css','assets/shell/layouts.css','assets/shell/shell.js'))
        ));
        self::register_public_ranking($addon);
        self::register_game_pages($addon);

        // Grants access to the platform's class/group roster (Context
        // gateway), needed only by the AI Model Lab teacher report.
        // Registering it here is safe even if rejected/incompatible —
        // onReady simply never fires in that case.
        $addon->onReady(static function (AddonRuntimeContextV1 $runtime): void {
            Runtime_Bridge::connect($runtime);
            Legacy_Play_Capability::register($runtime);
        });
    }

    private static function register_console(AddonManifestBuilderV1 $addon): void {
        $addon->assetBundle(new AddonAssetBundleDefinitionV1('addon.edu_games.typing_evaluations_assets','edu-games-typing-evaluations',array('resources/css/typing-evaluations.css'),array('resources/js/assessment-workspace.js','resources/js/typing-evaluations.js'),array(),EDU_GAMES_VERSION));
        $addon->consolePage(new AddonConsolePageDefinitionV1('addon.edu_games.typing_evaluations','/oj-console/addons/edu-games/typing-evaluations',new Typing_Evaluations_Page_Handler(),Capabilities::MANAGE,array('addon.edu_games.typing_evaluations_assets')));
        $addon->consolePage(new AddonConsolePageDefinitionV1(
            'addon.edu_games.team_games','/oj-console/addons/edu-games/team-games',new Team_Operations_Page_Handler(),Capabilities::MANAGE,
            array('addon.edu_games.shell_assets','addon.edu_games.binary_team_assets')
        ));
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.report_assets', 'edu-games-report',
            array('resources/css/console-game-report.css','assets/rankings/pager.css'),
            array('assets/rankings/pager.js','resources/js/console-game-report.js'), array(), EDU_GAMES_VERSION
        ));
        $addon->consolePage(new AddonConsolePageDefinitionV1(
            'addon.edu_games.report', '/oj-console/addons/edu-games/report',
            new Console_Game_Report_Page_Handler(), Capabilities::MANAGE, array('addon.edu_games.report_assets')
        ));
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.console_assets',
            'edu-games-console',
            array('resources/css/console-manage.css'),
            array('resources/js/console-manage.js'),
            array(),
            EDU_GAMES_VERSION
        ));

        $addon->consolePage(new AddonConsolePageDefinitionV1(
            'addon.edu_games.manage',
            '/oj-console/addons/edu-games/manage',
            new Console_Manage_Page_Handler(),
            Capabilities::MANAGE,
            array('addon.edu_games.console_assets')
        ));

        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.ai_model_lab_report_assets',
            'edu-games-ai-model-lab-report',
            array('resources/css/console-manage.css'),
            array('resources/js/console-ai-model-lab-report.js'),
            array(),
            EDU_GAMES_VERSION
        ));

        $addon->consolePage(new AddonConsolePageDefinitionV1(
            'addon.edu_games.ai_model_lab_report',
            '/oj-console/addons/edu-games/report/ai-model-lab',
            new Console_Ai_Model_Lab_Report_Page_Handler(),
            Capabilities::MANAGE,
            array('addon.edu_games.ai_model_lab_report_assets')
        ));

        // D-011: realtime WebSocket settings live in the last local-nav
        // segment instead of the bottom of the manage page.
        $addon->consolePage(new AddonConsolePageDefinitionV1(
            'addon.edu_games.settings',
            '/oj-console/addons/edu-games/settings',
            new Console_Settings_Page_Handler(),
            Capabilities::ADMIN,
            array('addon.edu_games.console_assets')
        ));

        // One sidebar menu (D-010). The record and AI report screens are
        // reached through the local navigation under it; their addresses
        // stay the same.
        $addon->consoleMenu(new AddonConsoleMenuDefinitionV1(
            'addon.edu_games.manage_menu',
            __('교육 게임', 'edu-games'),
            'learning_support',
            'addon.edu_games.manage',
            Capabilities::MANAGE,
            90
        ));

        // Addon API 1.3 only (OJ Platform 2.1.0+); older builders skip it.
        if ($addon instanceof AddonConsoleLocalNavBuilderV1) {
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(
                'addon.edu_games.nav_manage', __('게임 공개', 'edu-games'), 'addon.edu_games.manage_menu', 'addon.edu_games.manage', 10
            ));
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(
                'addon.edu_games.nav_team_games', __('실시간 팀전', 'edu-games'), 'addon.edu_games.manage_menu', 'addon.edu_games.team_games', 15
            ));
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(
                'addon.edu_games.nav_report', __('게임 기록', 'edu-games'), 'addon.edu_games.manage_menu', 'addon.edu_games.report', 20
            ));
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1('addon.edu_games.nav_typing_evaluations',__('코드 타이핑 평가','edu-games'),'addon.edu_games.manage_menu','addon.edu_games.typing_evaluations',25));
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(
                'addon.edu_games.nav_ai_model_lab', __('AI 모델 훈련소 성적', 'edu-games'), 'addon.edu_games.manage_menu', 'addon.edu_games.ai_model_lab_report', 30
            ));
            $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(
                'addon.edu_games.nav_settings', __('설정', 'edu-games'), 'addon.edu_games.manage_menu', 'addon.edu_games.settings', 90
            ));
        }
    }

    private static function register_public_hub(AddonManifestBuilderV1 $addon): void {
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.hub_assets',
            'edu-games-hub',
            array('resources/css/public-hub.css','assets/typing/entry.css'),
            array('assets/typing/entry.js'),
            array(),
            EDU_GAMES_VERSION
        ));

        $addon->publicPage(new AddonPublicPageDefinitionV1(
            'addon.edu_games.games',
            '/oj-addons/edu-games/games',
            new Public_Game_Hub_Page_Handler(),
            Capabilities::PLAY,
            array('addon.edu_games.hub_assets')
        ));

        $addon->publicMenu(new AddonPublicMenuDefinitionV1(
            'addon.edu_games.games_menu',
            __('교육 게임', 'edu-games'),
            'learning_support',
            'addon.edu_games.games',
            Capabilities::PLAY,
            40,
            'learner'
        ));
    }

    private static function register_play_assets(AddonManifestBuilderV1 $addon): void {
        // Addon API v1 permits at most eight scripts per bundle. Pages load
        // their base bundle first (Chart.js and rankings), then this runtime.
        $styles = array('assets/play/style.css', 'assets/play/hands.css');
        $scripts = array('assets/play/missing.js', 'assets/play/rescue-scenes.js', 'assets/play/rescue.js', 'assets/play/hands.js', 'assets/play/core.js');
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.play_assets', 'edu-games-play', $styles, $scripts,
            array(), self::asset_version(array_merge($styles, $scripts))
        ));
    }

    private static function register_public_ranking(AddonManifestBuilderV1 $addon): void {
        $styles = array('assets/rankings/pager.css', 'assets/rankings/page.css');
        $scripts = array('assets/rankings/pager.js', 'assets/rankings/page.js');
        $addon->assetBundle(new AddonAssetBundleDefinitionV1(
            'addon.edu_games.ranking_assets',
            'edu-games-ranking',
            $styles,
            $scripts,
            array(),
            self::asset_version(array_merge($styles, $scripts))
        ));

        $addon->publicPage(new AddonPublicPageDefinitionV1(
            'addon.edu_games.ranking',
            '/oj-addons/edu-games/ranking',
            new Public_Ranking_Page_Handler(),
            Capabilities::PLAY,
            array('addon.edu_games.ranking_assets')
        ));

        $addon->publicMenu(new AddonPublicMenuDefinitionV1(
            'addon.edu_games.ranking_menu',
            __('게임 순위', 'edu-games'),
            'learning_support',
            'addon.edu_games.ranking',
            Capabilities::PLAY,
            45,
            'learner'
        ));
    }

    /** Individual games listed by the hub that also have a registered play page. */
    public static function game_material_catalog(): array {
        return array_intersect_key(\edu_games_registry()->catalog(false), self::renderer_map());
    }

    private static function register_game_pages(AddonManifestBuilderV1 $addon): void {
        // all() rather than catalog(): the cipher vault links its practice page
        // (character-code), which stays out of the hub and the material list.
        $games = function_exists('edu_games_registry') ? \edu_games_registry()->all(false) : array();
        $chatPages=[];

        foreach (self::renderer_map() as $game_id => $renderer) {
            if (! isset($games[$game_id])) {
                continue;
            }

            $definition = $games[$game_id];
            if ('playable' !== (string) ($definition['status'] ?? 'planned')) {
                continue;
            }

            $block_name = (string) ($definition['block'] ?? '');
            $block_folder = str_contains($block_name, '/') ? substr($block_name, strpos($block_name, '/') + 1) : $game_id;
            $key_suffix = str_replace('-', '_', $game_id);
            $title = (string) ($definition['title'] ?? $game_id);

            $styles = array('assets/rankings/pager.css', 'blocks/' . $block_folder . '/style.css');
            $scripts = array('assets/rankings/pager.js', 'assets/learning/progress.js', 'blocks/' . $block_folder . '/view.js');
            if (in_array($game_id,['cipher-vault','dance-bot'],true)) {$styles=['assets/rankings/pager.css','assets/arcade/style.css'];$scripts=['assets/rankings/pager.js','assets/arcade/vault-board.js','assets/arcade/view.js'];}
            if($game_id===Code_Typing_Module::ID){$styles[]='assets/typing/entry.css';$styles[]='assets/typing/verified.css';array_splice($scripts,2,0,array('assets/typing/entry.js','assets/typing/verified.js'));}
            if ($game_id==='typing-rhythm') {$styles=['blocks/code-typing/style.css','assets/typing/rhythm-text.css','assets/typing/rhythm-focus.css'];$scripts=['assets/typing/rhythm-text.js','assets/typing/rhythm-focus.js','assets/typing/rhythm.js'];}
            if (isset(\EduGames\Play\Catalog::GAMES[$game_id])) {
                $scripts[] = 'assets/vendor/chartjs/chart.umd.min.js';
            }
            if (isset(\EduGames\Boards\Catalog::GAMES[$game_id])) {
                $styles[] = 'assets/strategy/style.css';
                $scripts[] = 'assets/strategy/board-views.js';
                $scripts[] = 'assets/strategy/view.js';
            }

            $addon->assetBundle(new AddonAssetBundleDefinitionV1(
                'addon.edu_games.assets_' . $key_suffix,
                'edu-games-addon-' . $game_id,
                $styles,
                $scripts,
                array(),
                self::asset_version(array_merge($styles, $scripts))
            ));

            $bundles = array('addon.edu_games.assets_' . $key_suffix);
            if (isset(\EduGames\Play\Catalog::GAMES[$game_id])) {
                $bundles[] = 'addon.edu_games.play_assets';
            }
            $bundles[] = 'addon.edu_games.shell_assets';
            $addon->publicPage(new AddonPublicPageDefinitionV1(
                'addon.edu_games.games.' . $game_id,
                '/oj-addons/edu-games/games/' . $game_id,
                new Game_Play_Page_Handler($game_id, $title, $renderer),
                Capabilities::PLAY,
                $bundles
            ));
            if(\EduGames\Games\Help_Catalog::get($game_id)){
                $bucket=abs(crc32($game_id))%4;
                $chatPages[$bucket][]=\EduGames\Games\Help_Catalog::page_key($game_id);
                if(\EduGames\Games\Help_Catalog::get($game_id,true))$chatPages[$bucket][]=\EduGames\Games\Help_Catalog::page_key($game_id,true);
            }
        }
        if($addon instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1){
            foreach($chatPages as $bucket=>$pages)$addon->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1('addon.edu_games.chat_'.$bucket,$pages,new ChatContextProvider()));
        }
    }

    /**
     * @return array<string, callable>
     */
    private static function renderer_map(): array {
        return array(
            Binary_Conversion_Module::ID => array(Binary_Arcade_Renderer::class, 'render'),
            AI_Model_Lab_Module::ID => array(AI_Model_Lab_Renderer::class, 'render'),
            'typing-rhythm' => [\EduGames\Blocks\Typing_Rhythm_Renderer::class,'render'],
            Code_Typing_Module::ID => array(Code_Typing_Renderer::class, 'render'),
            Device_Matching_Module::ID => array(Device_Matching_Renderer::class, 'render'),
            Image_Data_Module::ID => array(Image_Data_Renderer::class, 'render'),
            Keyword_Rain_Module::ID => array(Keyword_Rain_Renderer::class, 'render'),
            Character_Code_Module::ID => array(Character_Code_Renderer::class, 'render'),
            'cipher-vault' => [\EduGames\Blocks\Arcade_Renderer::class,'vault'],
            'dance-bot' => [\EduGames\Blocks\Arcade_Renderer::class,'dance'],
        );
    }

    private static function asset_version(array $files): string {
        $times = array_map(static fn(string $file): int => is_file(EDU_GAMES_PATH.$file) ? (int)filemtime(EDU_GAMES_PATH.$file) : 0, $files);
        return EDU_GAMES_VERSION.'+assets.'.substr(hash('sha256', implode('|', $times)), 0, 12);
    }
}
