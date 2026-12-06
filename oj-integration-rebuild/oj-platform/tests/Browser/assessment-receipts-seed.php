<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemId,QuizAttemptItem,QuizDefinition,QuizQuestion,QuizResultPolicy};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\{ProblemPlatformDatabase,WordPressQuizRepository,WordPressProblemAssignmentRepository};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\WordPress\{WordPressHookRegistrar,WordPressErrorReporter};
use CodingPanda\OjPlatform\Modules\Settings\Application\FeatureService;

$site = realpath((string)getenv('F_WP'));
if (PHP_SAPI !== 'cli' || !$site || !str_starts_with(basename(dirname($site,2)), 'rubric-e2e-receipts-')
    || !is_file(dirname($site,2).'/.f-audit')) { exit(2); }
require $site.'/wp-load.php';
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR,$e::class.': '.str_replace((string)getenv('F_PASS'),'[redacted]',$e->getMessage())
        .' @ '.basename($e->getFile()).':'.$e->getLine().PHP_EOL);
    exit(1);
});
if (DB_NAME !== 'f_audit' || !WP_HTTP_BLOCK_EXTERNAL || !preg_match('/^127\.0\.0\.1:([0-9]+)$/D',DB_HOST,$m)
    || realpath($wpdb->get_var('SELECT @@datadir')) !== realpath(dirname($site,2).'/db')) { exit(2); }
wp_set_current_user(1);
if (($argv[1] ?? '')==='activate') {
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    foreach (['oj-primm','oj-essay-interview'] as $name) {
        if (is_wp_error(activate_plugin($name.'/'.$name.'.php'))) { throw new RuntimeException('Cannot activate '.$name); }
    }
    exit(0);
}
$container = (new CompositionRoot(PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.3'),
    new WordPressHookRegistrar(),new WordPressErrorReporter()))->build();
$container->get(\CodingPanda\OjPlatform\Kernel\Boot\Kernel::class)->boot();
$features = $container->get(FeatureService::class);
$flags = [];
foreach ($features->definitions() as $feature) { $flags[$feature->key()] = true; }
$features->save($flags,$features->snapshot()->revision());
$judge = new mysqli('127.0.0.1','root',getenv('F_PASS'),'jol',(int)$m[1]);
foreach (['source_code'=>'source','source_code_user'=>'source','compileinfo'=>'error','runtimeinfo'=>'error'] as $table=>$col) {
    $judge->query("CREATE TABLE $table(solution_id INT PRIMARY KEY, $col TEXT)");
}
$judge->query("INSERT INTO source_code_user VALUES(801,'SYNTHETIC-LEARNER-CODE'),(809,'OFF-SCOPE-809')");
$teacher = new WP_User((int)username_exists('rubric_teacher'));
foreach (['oj_manage_problems','oj_manage_quizzes'] as $cap) { $teacher->add_cap($cap); }
foreach (['oj_primm_teach','oj_primm_settings'] as $cap) { $teacher->add_cap(AddonCapabilityKeyV1::wordpress($cap)); }
$repo = new WordPressQuizRepository(new ProblemPlatformDatabase($wpdb));
$learner = (int)username_exists('rubric_learner');
(new WP_User($learner))->add_cap(AddonCapabilityKeyV1::wordpress('oj_primm_learn'));
(new WP_User($learner))->add_cap(AddonCapabilityKeyV1::wordpress('oj_essay_interview_learn'));
$peer = (int)username_exists('rubric_peer');
$p = new ProblemId(101);
(new WordPressProblemAssignmentRepository(new ProblemPlatformDatabase($wpdb)))->assignOwner($p,$teacher->ID,$teacher->ID);
$question = new QuizQuestion(0,wp_generate_uuid4(),'Sample question','Respond','short_answer',null,5,1,true,[],['PRIVATE-KEY']);
$definition = new QuizDefinition('Receipt quiz','',10,QuizResultPolicy::ScoreOnly,null,false,false,true,[$question]);
$repo->saveDraft($p,$definition,$teacher->ID);
$rev = $repo->publishDraft($p,$definition,$teacher->ID);
$qid = $rev->definition()->questions()[0]->id();
$ids = [];
foreach ([$learner,$learner,$peer,$peer] as $i=>$uid) {
    $a = $repo->startAttempt($rev,$uid,hash('sha256','receipt-'.$i));
    $repo->finalizeAttempt($a->id(),$uid,[new QuizAttemptItem($qid,null,'submitted <sample> '.$i,false,0)],0,5);
    $ids[] = $a->id();
}
if (!$wpdb->update('quiz_attempt_summaries',['attempt_kind'=>'replacement'],['id'=>$ids[1]])
    || !$wpdb->update('quiz_attempt_summaries',['attempt_kind'=>'regrade'],['id'=>$ids[3]])) { throw new RuntimeException('Could not seed replacement/regrade'); }
$repo->startAttempt($rev,$peer,hash('sha256','unfinished'));
echo wp_json_encode($ids);
