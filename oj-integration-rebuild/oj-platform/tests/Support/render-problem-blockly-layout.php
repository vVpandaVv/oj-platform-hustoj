<?php
declare(strict_types=1);
// Production views/form/editor; existing isolated regression collaborators only.
$base=getenv('OJ_PLATFORM_ROOT')?:dirname(__DIR__,2);
$load=static function(string $file):array{ob_start();try{require $file;return get_defined_vars();}finally{ob_end_clean();}};
$block=$load($base.'/tests/Unit/blockly.php');
$problem=$load($base.'/tests/Unit/problem-detail-view.php');
$submissions=$load($base.'/tests/E2E/submissions-ui.php');
// Optional cached WordPress parser: real rich-text sanitizer, no WP bootstrap/database.
$wp=getenv('OJ_LAYOUT_WORDPRESS')?:'';
if($wp!==''){
    $wp=rtrim(str_replace('\\','/',$wp),'/').'/';
    if(!is_file($wp.'wp-includes/kses.php'))throw new RuntimeException('WordPress sanitizer not found');
    if(!defined('ABSPATH'))define('ABSPATH',$wp);
    if(!defined('WPINC'))define('WPINC','wp-includes');
    foreach(['plugin.php','functions.php','formatting.php','kses.php','class-wp-token-map.php','compat-utf8.php','utf8.php'] as $file)require_once $wp.'wp-includes/'.$file;
    foreach(['html5-named-character-references.php','class-wp-html-attribute-token.php','class-wp-html-span.php','class-wp-html-doctype-info.php','class-wp-html-text-replacement.php','class-wp-html-decoder.php','class-wp-html-tag-processor.php'] as $file)require_once $wp.'wp-includes/html-api/'.$file;
}

preg_match('/^ \* Version:\s*(\S+)/m',(string)file_get_contents($base.'/oj-platform.php'),$version);
$environment=\CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment::fromPluginFile($base.'/oj-platform.php',$version[1],'6.6','8.1');
$settings=new \CodingPanda\OjPlatform\Modules\Blockly\Application\BlocklySettingsProvider(new BlocklyTestSettings(),new BlocklyTestFeatures());
$assets=new \CodingPanda\OjPlatform\Modules\Blockly\Infrastructure\WordPress\WordPressBlocklyAssets($environment);
$extension=new \CodingPanda\OjPlatform\Modules\Blockly\Presentation\BlocklyEditorExtension($settings,new \CodingPanda\OjPlatform\Modules\Blockly\Application\BlocklyProfileCatalog(),$assets);
$registry=new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionEditorExtensionRegistry();$registry->register($extension);
$container=$submissions['container'];
$security=new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity { public function hiddenFields(string $key):string{return '<input type="hidden" name="action" value="'.htmlspecialchars($key,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="_oj_nonce" value="layout-fixture-nonce">';} public function verify(string $key,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request):bool{return false;} };
$formRenderer=new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionFormRenderer(
    new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionSettingsProvider(new BlocklyTestSettings()),
    new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionLanguageCatalog(),
    new \CodingPanda\OjPlatform\Modules\Submissions\Infrastructure\WordPress\WordPressAceEditorAssets($environment,new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionLanguageCatalog()),
    $registry,$problem['actionUrls'],$security,$container->get(\CodingPanda\OjPlatform\Modules\Submissions\Presentation\SubmissionHtml::class)
);
$policy=new \CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionCodePolicy(1024,'블록 출력 연습','full_code',[],'',"print('초안')\n",'',null,null,null,'problem-code-policy-v1:'.str_repeat('a',64));
$preferences=new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserSubmissionPreferences(6,'chrome',null,'blockly');
$form=$formRenderer->render(1024,$policy,null,$preferences,['contest_id'=>0,'contest_problem_number'=>0,'class_id'=>null,'group_id'=>null],5);
$pages=['blockly'=>$form];
$restrictedSettings=new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager { public function read(string $key,mixed $default=null):\CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot{return new \CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot(1,$key==='submission_rules'?['allow_code_copy'=>false,'allow_code_paste'=>false]:$default);} public function save(string $key,mixed $value,int $expectedRevision):\CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot{throw new LogicException('read only');} };
$restrictedForm=new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionFormRenderer(new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionSettingsProvider($restrictedSettings),new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionLanguageCatalog(),new \CodingPanda\OjPlatform\Modules\Submissions\Infrastructure\WordPress\WordPressAceEditorAssets($environment,new \CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionLanguageCatalog()),$registry,$problem['actionUrls'],$security,$container->get(\CodingPanda\OjPlatform\Modules\Submissions\Presentation\SubmissionHtml::class));
$pages['blockly-nocopy']=$restrictedForm->render(1024,$policy,null,$preferences,['contest_id'=>0,'contest_problem_number'=>0,'class_id'=>null,'group_id'=>null],5);
$samples=[];
foreach(['hello','math','questions'] as $kind){
    $hello=$kind==='hello';$many=$kind==='questions';
    $input=$hello?'':"  5  1\n1\t2 3 4 5\n\n";
    $output=$hello?"Hello\n":"  6\n\t끝\n\n";
    $description=$hello?'<p>문자열 Hello를 출력하세요.</p>':($many?'<p>긴 문장과 표를 읽고 차례대로 처리하세요.</p><ul><li>입력 자료를 저장합니다.</li><li>요약을 출력합니다.</li></ul><pre>공백을  유지하는 본문 코드</pre>':'길이가 \\(N\\)인 수열의 합 \\[S_i\\]를 구합니다.');
    $item=new \CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem(new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId(1024),$hello?'Hello 출력':($many?'자료 처리와 질문':'누적 합 연습'),$description,'첫째 줄을 읽습니다.','계산한 결과를 출력합니다.',$input,$output,'풀이를 단계별로 확인하세요.','기초100제(py)1',1,256,false,\CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility::Published,48,100,'','','','',null);
    $items=$many?[new \CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemDetailSectionItem('입력 공백은 어떻게 처리하나요?','/community/101','2026-12-04 · 댓글2개','답변 있음'),new \CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemDetailSectionItem('다른 풀이 방법이 궁금합니다.','/community/102','2026-12-04 · 댓글0개','답변 대기')]:[];
    $section=new \CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemDetailSection('problem-community','이 문제의 질문',$items,'질문하기','/community/new?context=problem&target=1024','전체 질문','/community?context=problem&target=1024');
    foreach(['teacher'=>true,'student'=>false] as $role=>$manage){
        $state=new \CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemDetailPageState($item,null,$manage,$manage,false);
        $pages[$kind.'-'.$role]=$problem['view']->render($state,[$section]);
    }
    $samples[$kind]=['input'=>$input,'output'=>$output];
}
$pages['questions-denied']=$problem['view']->render(new \CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemDetailPageState($item,null,false,false,false),[]);
echo 'OJ_PROBLEM_BLOCKLY_FIXTURE:'.json_encode(['wordPressSanitizer'=>function_exists('wp_kses_post'),'pages'=>$pages,'samples'=>$samples,'assets'=>$assets->urls(),'policyVersion'=>$policy->policyVersion(),'version'=>$version[1]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
