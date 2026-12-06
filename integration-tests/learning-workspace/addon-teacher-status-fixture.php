<?php
declare(strict_types=1);

use OjCodeLab\Projects\Project_Repository as Projects;
use OjCodeLab\Projects\Submission_Repository as Submissions;
use OjCodeLab\Rest\Controllers\Project_Teacher_Controller as Teacher;
use OjPrimm\Application\ActivityManagement;
use OjPrimm\Application\PrimmService;
use OjPrimm\Storage\WpdbManagementStore;
use OjPrimm\Storage\WpdbRepository;

// CLI only. Each product gets a separate process and an in-memory SQLite database.
if (PHP_SAPI !== 'cli') { exit(1); }
$root = dirname(__DIR__, 2);
if (($argv[1] ?? '') === 'code') {
    ob_start();
    require $root . '/oj-code-lab/tests/projects.php';
    ob_end_clean();
    as_user(1);
    $g = new \OjCodeLabProjectsTest\FakeGateway();
    $g->teachers['group|8'][] = 1;
    $g->learners['group|8'] = [10, 11];
    use_gateway($g);
    $index = data(Teacher::index(req(['view'=>'templates'])));
    $sample = Projects::find_sample('quiz-app-v1');
    $index['items'] = array_values(array_filter($index['items'], static fn($p) => $p['id'] === $sample['id']));
    $deployment = data(Teacher::assign(req(['id'=>$sample['id'],'contextType'=>'group','contextId'=>'8','templateRevision'=>$sample['revision']])));
    $id = $deployment['id'];
    $internal = Projects::find($id)['internalId'];
    $stamp = '2026-11-01 12:01:00';
    $sid = Submissions::insert($internal,10,1,[['id'=>'c1','type'=>'code','code'=>'print("NOTEBOOK_SOURCE_OK")','outputs'=>[]]],hash('sha256','source'),[],[],$stamp);
    $GLOBALS['wpdb']->update('wp_oj_code_lab_project_submissions',['score'=>83,'feedback'=>'PRIVATE_FEEDBACK_83','graded_at'=>$stamp,'graded_by'=>1],['id'=>$sid]);
    $full = data(Teacher::learner(req(['id'=>$id,'user_id'=>10])));
    if ($full['submissions'][0]['feedback'] !== 'PRIVATE_FEEDBACK_83' || (float)$full['submissions'][0]['score'] !== 83.0) { throw new RuntimeException('Missing private control'); }
    foreach ([[10,2,'UNGRADED_ORIGINAL'],[12,1,'REMOVED_MEMBER_ORIGINAL']] as [$uid,$attempt,$value]) {
        Submissions::insert($internal,$uid,$attempt,[['id'=>'c1','type'=>'code','code'=>$value,'outputs'=>[]]],hash('sha256',$value),[],[],$stamp);
    }
    $q = ['id'=>$id,'view'=>'submissions'];
    $assignments=data(Teacher::index(req(['view'=>'assignments'])));
    $assignments['items']=array_values(array_filter($assignments['items'],static fn($p)=>$p['id']===$id));
    $counts=$assignments['items'][0]['counts'];
    if ($counts['submitted']!==1 || $counts['attempts']!==2 || !empty($counts['graded'])) throw new RuntimeException('Incorrect scoped multi-attempt count');
    if (status(Teacher::learner(req($q+['user_id'=>12])))!==403) throw new RuntimeException('Former learner original accessible');
    $grading=data(Teacher::learner(req(['id'=>$id,'user_id'=>10])));
    $latest=$grading['submissions'][0];
    if ($latest['gradedAt']!==null || $latest['score']!==null || $latest['grade']!==null) throw new RuntimeException('Ungraded attempt inherited a result');
    $result = ['index'=>$index,'deployment'=>$deployment,'assignments'=>$assignments,'overview'=>data(Teacher::show(req(['id'=>$id,'view'=>'overview']))),
        'family'=>data(Teacher::show(req(['id'=>$id,'view'=>'deployments']))), 'header'=>data(Teacher::show(req($q))), 'gradeHeader'=>data(Teacher::show(req(['id'=>$id]))), 'gradeRoster'=>data(Teacher::roster(req(['id'=>$id]))),
        'grading'=>$grading,'roster'=>data(Teacher::roster(req($q))),'source'=>data(Teacher::learner(req($q+['user_id'=>10])))];
} elseif (($argv[1] ?? '') === 'primm-console') {
    // Render the authorized addon fragment, then pass it through the same console renderer as production.
    $argv[1]='teacher'; $argv[2]='--shell';
    ob_start();
    require $root.'/oj-primm/tests/render-ui.php';
    $fragment=ob_get_clean();
    $assets=new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator {
        private const BASE='/asset/oj-integration-rebuild/oj-platform/resources/';
        public function stylesheetUrl(): string { return self::BASE.'ui/css/oj-ui-system.css'; }
        public function scriptUrl(): string { return self::BASE.'ui/js/oj-ui.js'; }
        public function mathJaxLoaderUrl(): string { return self::BASE.'features/mathjax/js/loader.js'; }
        public function iconSpriteUrl(): string { return self::BASE.'ui/icons/lucide.svg'; }
        public function faviconUrl(): string { return self::BASE.'ui/icons/favicon.svg'; }
    };
    $site=new class implements \CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider, \CodingPanda\OjPlatform\Modules\Settings\Contract\SiteBrandingProvider {
        public function logoutUrl(string $redirectPath='/login'): string { return '/logout'; }
        public function logoutFields(): string { return ''; }
        public function serviceName(): string { return 'Local PRIMM'; }
        public function shortDescription(): string { return ''; }
        public function supportLine(): string { return ''; }
    };
    $console=new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets),$site,$site);
    $actor=new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(19,'teacher','teacher@example.test','합성 교사');
    $content='<link rel="stylesheet" href="/asset/oj-primm/resources/css/primm.css">'.$fragment.'<script defer src="/asset/oj-primm/resources/js/primm.js"></script>';
    $menu=new \CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuItem('addon.oj_primm.teacher_menu','PRIMM 수업','/oj-console/addons/oj-primm');
    $result=['console'=>$console->render('PRIMM 수업 관리',$content,'addon.oj_primm.teacher_menu',$actor,[$menu]),'fragment'=>$fragment];
} elseif (($argv[1] ?? '') === 'primm') {
    require_once $root . '/oj-primm/src/Core/Autoloader.php';
    \OjPrimm\Core\Autoloader::register();
    require_once $root . '/oj-primm/tests/Support/SqlWpdb.php';
    require_once $root . '/oj-primm/tests/Support/ReleaseFixture.php';
    define('ARRAY_A','ARRAY_A');
    $db = \OjPrimmTests\SqlWpdb::create();
    $repo = new WpdbRepository($db,true);
    $store = new WpdbManagementStore($db,$repo);
    $p = new \OjPrimmTests\Platform();
    $service = new PrimmService($repo,$p,$store);
    $manager = new ActivityManagement($repo,$store,$p);
    $p->learners = [['user_id'=>20,'display_name'=>'합성 학생','management_name'=>'PRIVATE_MANAGEMENT_NAME'],
        ['user_id'=>21,'display_name'=>'완료 학생','management_name'=>'']];
    for ($n=22;$n<50;++$n) { $p->learners[]=['user_id'=>$n,'display_name'=>'미시작 학생 '.$n,'management_name'=>'']; }
    $a = $service->saveActivity(['title'=>'그룹 관찰 활동','draft'=>true,'request_key'=>'browser-draft-0001','context_type'=>'group','context_id'=>'group:8','target_problem_id'=>100]);
    $review = $manager->edit($a['id'],['expected_revision'=>1,'request_key'=>'browser-edit-0001','patch'=>['assessment_criteria'=>['변경 이유 설명'],'criterion_ids'=>['criterion_reason'],'stage_criteria'=>['modify'=>['변경 이유 설명']]]]);
    $id = $review['activity']['id'];
    $q = ['activity_id'=>$id,'context_type'=>'group','context_id'=>'group:8'];
    $draftOverview = $manager->overview($id,$q);
    $drafts = $service->teacherActivities('group','group:8','',25,true);
    $deployed = $manager->publish($id,['expected_revision'=>$review['revision']]);
    $secret = hash('sha256','PRIVATE_PRIMM_REQUEST');
    $repo->saveAttempt($id,20,0,['status'=>'in_progress','current_stage'=>'modify','responses'=>['predict'=>'PREDICT_SOURCE_OK'],'draft_code'=>'print("MODIFY_SOURCE_OK")','is_accepted'=>false,'verified_at'=>null],
        ['stage'=>'modify','type'=>'draft_saved','payload'=>[]],$secret);
    $p->actor = 21;
    foreach (['predict','run','investigate','modify','make'] as $version=>$stage) {
        $service->progress($id,['stage'=>$stage,'expected_version'=>$version,'advance'=>true,'responses'=>[$stage=>'LEARNER21_'.$stage]]);
    }
    $p->actor = $p->teacher;
    foreach ([20=>'2026-11-28 23:57:13',21=>'2026-11-29 00:04:56'] as $uid=>$stamp) {
        $db->update('test_oj_primm_attempts',['updated_at'=>$stamp],['activity_id'=>$id,'user_id'=>$uid]);
    }
    $other=$manager->cloneActivity($id,['context_type'=>'group','context_id'=>'group:7','request_key'=>'browser-clone-0001'])['activity']['id'];
    $manager->publish($other,['expected_revision'=>1]);
    $otherScope=['activity_id'=>$other,'context_type'=>'group','context_id'=>'group:7'];
    if ($repo->findAttempt($id,20)['last_request_hash'] !== $secret || $manager->report($q)['items'][0]['management_name'] !== 'PRIVATE_MANAGEMENT_NAME') { throw new RuntimeException('Missing private controls'); }
    $result = ['drafts'=>$drafts,'draftOverview'=>$draftOverview,'review'=>$review,'deployed'=>$deployed,'publishedView'=>$manager->manage($id),'catalog'=>$service->teacherActivities('group','group:8','',25,true),
        'otherStatus'=>$manager->report($otherScope+['view'=>'submissions']),'otherReport'=>$manager->report($otherScope+['view'=>'report']),
        'overview'=>$manager->overview($id,$q),'status'=>$manager->report($q+['view'=>'submissions']),
        'complete'=>$manager->report($q+['view'=>'submissions','status'=>'process_complete']),
        'originals'=>[20=>$manager->original($id,20,$q),21=>$manager->original($id,21,$q)]];
} else { throw new InvalidArgumentException('Expected code or primm'); }
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
