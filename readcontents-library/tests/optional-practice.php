<?php
declare(strict_types=1);

namespace OjMicrobit\Core {
    final class Plugin {
        public static ?object $context = null;
        public static function runtime(): ?object { return self::$context; }
    }
}

namespace {
    use ReadContents\Library\Editor\PublicSite\OptionalReadingBlocks;
    use ReadContents\Library\Editor\PublicSite\PlateHtmlRenderer;
    use ReadContents\Library\Editor\Storage\ContentRepository;
    require __DIR__.'/reader-wordpress.php';
    define('OJ_MICROBIT_VERSION', $argv[1] ?? '1.0.0-rc.16');
    $compatible = version_compare(OJ_MICROBIT_VERSION, '1.0.0-rc.16', '>=');
    $repo = new ContentRepository();
    $anchor = ['type'=>'a','url'=>'/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1',
        'target'=>'_blank','readContentsPractice'=>'microbit-signals-v1','children'=>[['text'=>'분석 실습 열기']]];
    $blocks = [['type'=>'p','children'=>[$anchor]]];
    $original = $blocks;
    $apply = static fn($value) => OptionalReadingBlocks::forReader($value, $repo, true);
    readerCheck($apply($blocks) === [], 'Absent or unconnected optional add-on hides recommendation');
    \OjMicrobit\Core\Plugin::$context = new class {
        public function snapshot(): object { return new class {
            public function status(): string { return $GLOBALS['practiceRuntimeStatus'] ?? 'accepted'; }
        }; }
    };
    readerCheck($apply($blocks) === [], 'No learner permission hides recommendation');
    $GLOBALS['readerExtraCapabilities'] = ['oj_addon_oj_microbit_learn'=>true,'manage_options'=>false];
    readerCheck($apply($blocks) === ($compatible ? $blocks : []), 'Permitted student and supported version');
    $GLOBALS['readerLoggedIn'] = false;
    readerCheck($apply($blocks) === [], 'Anonymous reader cannot open learner route');
    $GLOBALS['readerLoggedIn'] = true;
    $GLOBALS['practiceRuntimeStatus'] = 'rejected';
    readerCheck($apply($blocks) === [], 'Rejected platform connection hides recommendation');
    $GLOBALS['practiceRuntimeStatus'] = 'accepted';
    $GLOBALS['readerExtraCapabilities'] = ['oj_addon_oj_microbit_learn'=>false,'oj_addon_oj_microbit_teach'=>true,'manage_options'=>false];
    readerCheck($apply($blocks) === [], 'Teacher capability alone cannot grant learner page access');
    $GLOBALS['readerExtraCapabilities']['manage_options'] = true;
    readerCheck($apply($blocks) === [], 'manage_options alone does not grant the learner route (D-012)');
    $GLOBALS['readerExtraCapabilities'] = ['oj_addon_oj_microbit_learn'=>true];
    foreach ([
        '/oj-addons/oj-microbit/learn?mbView=signals&mbExample=unknown',
        '/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1&exerciseId=1',
        'https://outside.test/school/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1',
        '//outside.test/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1',
        'javascript:alert(1)',
        'https://reader-layout.test/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1',
        '/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1#other'
    ] as $url) {
        $invalid = $blocks; $invalid[0]['children'][0]['url'] = $url;
        readerCheck($apply($invalid) === [], 'Unsupported or misleading destination must stay hidden: '.$url);
    }
    $absolute = $blocks; $absolute[0]['children'][0]['url'] = home_url('/oj-addons/oj-microbit/learn?mbView=signals&mbExample=tmp102-v1');
    readerCheck($apply($absolute) === ($compatible ? $absolute : []), 'Subdirectory absolute URL supported');
    $unmarked = $blocks; unset($unmarked[0]['children'][0]['readContentsPractice']);
    readerCheck($apply($unmarked) === $unmarked, 'Existing ordinary practice links are not rewritten');
    $GLOBALS['readerExtraCapabilities'] = [];
    $inline = [['type'=>'p','children'=>[['text'=>'앞 문장 '],$anchor,['text'=>' 뒤 문장']]]];
    $rendered = (new PlateHtmlRenderer())->render($apply($inline));
    readerCheck(str_contains($rendered, '앞 문장 분석 실습 열기 뒤 문장') && !str_contains($rendered, '<a '), 'Inline label and prose survive without inaccessible URL');
    readerCheck($blocks === $original, 'Stored source blocks unchanged');
    echo 'PASS: optional practice availability, origin, preset, permission, version and source preservation ('.OJ_MICROBIT_VERSION.").\n";
}
