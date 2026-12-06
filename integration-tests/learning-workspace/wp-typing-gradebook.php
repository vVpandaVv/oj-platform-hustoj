<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus, CurrentAccountProvider, UserProfileRepository, WordPressUserGateway};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Groups\Application\{GroupSaveCommand, GroupService, GroupWorkspaceAssessments};
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use EduGames\Reports\Roster;
use EduGames\Support\Capabilities;
use EduGames\Typing\{Rules, Service};

/** Called before deactivation in workspace-wordpress.php's isolated edu-games verify-one phase. */
function workspaceTypingGradebook($container): void
{
    global $wpdb;
    $root = realpath((string)getenv('OJW_ROOT'));
    $port = (int)getenv('OJW_PORT');
    if (PHP_SAPI !== 'cli' || !$root || !str_starts_with(basename($root), 'oj-workspace-')
        || realpath(dirname($root)) !== realpath(sys_get_temp_dir())
        || realpath(WP_CONTENT_DIR) !== realpath($root.'/content') || DB_NAME !== 'oj_workspace_test'
        || $port <= 1024 || $port > 65535 || DB_HOST !== '127.0.0.1:'.$port || $wpdb->prefix !== 'ojwt_'
        || getenv('OJW_ENTRY') !== 'edu-games/edu-games.php' || !WP_HTTP_BLOCK_EXTERNAL
        || !is_plugin_active('edu-games/edu-games.php') || count(get_option('active_plugins')) !== 2) {
        throw new LogicException('Typing gradebook requires the disposable edu-games WordPress harness.');
    }
    $check = static function (bool $ok, string $why): void {
        if (!$ok) throw new RuntimeException('Typing gradebook: '.$why);
    };
    $ok = static function ($value, string $step) {
        if (is_wp_error($value)) throw new RuntimeException($step.': '.$value->get_error_message());
        return $value;
    };
    $groups = $container->get(GroupService::class);
    $feed = new GroupWorkspaceAssessments($container->get(WorkspaceCatalog::class), $groups,
        $container->get(FeatureFlags::class), $container->get(WordPressUserGateway::class),
        $container->get(Clock::class), $container->get(CurrentAccountProvider::class));
    $view = new WorkspaceAssessmentView($feed);
    $profiles = $container->get(UserProfileRepository::class);
    $newUser = static function (string $name, array $caps) use ($profiles, $ok): int {
        $id = $ok(wp_insert_user(['user_login'=>'ojwt_'.$name, 'display_name'=>'Fixture '.$name,
            'user_pass'=>wp_generate_password(32), 'role'=>'subscriber']), 'create '.$name);
        $user = new WP_User($id);
        foreach ($caps as $cap) $user->add_cap($cap);
        $profile = new UserProfile($id, null, null, AccessStatus::Active, false);
        if ($profiles->find($id)) $profiles->save($profile); else $profiles->create($profile);
        return $id;
    };
    $createGroup = static fn(string $name): int => $groups->save(1,
        new GroupSaveCommand(0, 'Fixture '.$name, 'ojwt-'.$name, '', 'private', 'manual', true, null, 'normal', null));
    $deploy = static function (int $teacher, int $group, string $title) use ($ok, $check): int {
        wp_set_current_user($teacher);
        $contexts = array_column($ok(Roster::contexts('', true), 'teacher groups')['items'], null, 'id');
        $check(isset($contexts['group:'.$group]), 'native assignment context missing: '.$title);
        $sample = Service::samples()[0];
        $created = $ok(Service::create_evaluation(['title'=>$title, 'language'=>$sample['language'],
            'sampleIds'=>[$sample['id']], 'contexts'=>[$contexts['group:'.$group]], 'durationSeconds'=>60]), 'create '.$title);
        $id = $created['evaluation']['id'];
        $ok(Service::set_status($id, 'open'), 'open '.$title);
        return $id;
    };
    $page = static function (int $actor, bool $teacher, ?int $group) use ($feed, $check): array {
        wp_set_current_user($actor);
        $data = $feed->page($actor, $teacher, $group, 0, 25);
        $check($data['warnings'] === [], 'unexpected assessment warnings: '.implode(', ', $data['warnings']));
        return $data;
    };
    $original = get_current_user_id();
    try {
        wp_set_current_user(1);
        $manage = ['oj_access_console', 'oj_manage_own_groups', AddonCapabilityKeyV1::wordpress(Capabilities::MANAGE)];
        $play = [AddonCapabilityKeyV1::wordpress(Capabilities::PLAY)];
        $teacher = $newUser('manager', $manage);
        $otherTeacher = $newUser('othermanager', $manage);
        $typed = $newUser('typed', $play);
        $pending = $newUser('pending', $play);
        $outsider = $newUser('outside', $play);
        $group = $createGroup('typing');
        $other = $createGroup('other');
        $groups->manager(1, $group, $teacher, true);
        $groups->manager(1, $other, $otherTeacher, true);
        foreach ([[$group,$typed], [$group,$pending], [$other,$outsider]] as [$gid,$uid]) {
            $groups->membership(1, $gid, 'add', $uid);
        }
        $foreignTitle = 'Other typing assignment';
        $title = 'Assigned typing exercise';
        $foreign = $deploy($otherTeacher, $other, $foreignTitle);
        $id = $deploy($teacher, $group, $title);
        $ref = "typing:$id:$group";
        $otherRows = $page($otherTeacher, true, $other)['rows'];
        $check(array_column($otherRows, 'ref') === ["typing:$foreign:$other"]
            && $otherRows[0]['student_id'] === $outsider, 'foreign group positive control');

        wp_set_current_user($typed);
        $run = $ok(Service::start(['evaluationId'=>$id]), 'start assigned run');
        $chars = Rules::chars($run['samples'][0]['content']);
        $check(count($chars) >= 5, 'fixture sample too short');
        // Four matching characters and one wrong character: exactly 4 CPM and 80% over one minute.
        $text = implode('', array_slice($chars, 0, 4)).($chars[4] === 'x' ? 'y' : 'x');
        $saved = $ok(Service::update(['token'=>$run['token'], 'revision'=>$run['revision'], 'requestId'=>'fixture-input',
            'events'=>[['start'=>0,'delete'=>0,'text'=>$text,'kind'=>'type','at'=>0]]]), 'record native input');
        $private = $page($typed, false, $group)['rows'];
        $check(count($private) === 1 && $private[0]['student_id'] === $typed && $private[0]['state'] === 'submitted'
            && $private[0]['metrics'] === '' && $private[0]['score'] === '', 'running result disclosed to learner');
        // Early finish is rejected by the native service. Keep both the clock and database real.
        sleep(61);
        $finished = $ok(Service::update(['token'=>$run['token'], 'revision'=>$saved['revision'],
            'requestId'=>'fixture-finish', 'finish'=>true]), 'finish native run');
        $check($finished['status'] === 'finished', 'native run did not finish');

        $report = $page($teacher, true, $group);
        $rows = array_column($report['rows'], null, 'student_id');
        $check(count($report['rows']) === 2 && isset($rows[$typed], $rows[$pending])
            && array_keys($report['matrixRoster']['students']) === [$typed, $pending], 'teacher roster mismatch');
        foreach ($rows as $row) $check($row['provider_id'] === 'edu-games' && $row['ref'] === $ref
            && $row['group_id'] === $group && $row['score'] === '' && $row['max'] === '' && $row['rubric'] === '',
            'wrong group, source or invented grade');
        $metrics = '유효 타수: 4CPM; 입력 정확도: 80%';
        $check($rows[$typed]['state'] === 'published' && $rows[$typed]['metrics'] === $metrics, 'finished typing measurements');
        $check($rows[$pending]['state'] === 'not_started' && $rows[$pending]['metrics'] === ''
            && $rows[$pending]['due'] === '' && $rows[$pending]['deadline'] === '마감 없음', 'absent learner treated as graded or overdue');
        $html = $view->report($report, true, 0, "/oj-console/groups/$group/gradebook");
        foreach (['assessment-matrix','Fixture typed','Fixture pending',$title,$metrics] as $needle) {
            $check(str_contains($html, $needle), 'teacher gradebook missing '.$needle);
        }
        $check(!str_contains($html, $foreignTitle) && !str_contains($html, 'Fixture outside'), 'foreign roster in gradebook');
        $check(array_column($page($teacher, true, null)['rows'], 'ref') === [$ref, $ref]
            && $page($teacher, true, $other)['rows'] === [], 'foreign assignment in teacher scope');
        foreach ([$typed, $pending] as $student) {
            $own = $page($student, false, null)['rows'];
            $check(count($own) === 1 && $own[0]['student_id'] === $student && $own[0]['ref'] === $ref
                && $own[0]['state'] === $rows[$student]['state'] && $own[0]['metrics'] === $rows[$student]['metrics']
                && $own[0]['score'] === '', 'learner result differs from authorized self row');
            $check($page($student, false, $other)['rows'] === [] && $page($student, true, $group)['rows'] === [], 'learner scope escalation');
            $todo = $view->studentToday($student);
            $check(!str_contains($todo, $foreignTitle) && str_contains($todo, $title) === ($student === $pending)
                && ($student !== $pending || str_contains($todo, '마감 없음 · 제출 예정')), 'undated learner to-do');
        }
        echo "Typing gradebook: native group deployment, 4 CPM / 80%, absent learner, privacy and undated to-do verified.\n";
    } finally {
        wp_set_current_user($original);
    }
}
