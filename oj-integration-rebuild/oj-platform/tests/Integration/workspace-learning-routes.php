<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Application\RouteDispatcher;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{HttpRequest, HttpResponse};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus, UserProfileRepository};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Groups\Application\{GroupSaveCommand, GroupService};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SecretVault, SettingsManager};

// Included only by the guarded CLI lifecycle fixture, after returning to core alone.
if (PHP_SAPI !== 'cli' || ($phase ?? '') !== 'learning-routes' || DB_NAME !== 'oj_workspace_test'
    || !WP_HTTP_BLOCK_EXTERNAL || realpath($wpdb->get_var('SELECT @@datadir')) !== realpath($root.'/db')) { exit(2); }
verify(array_values(get_option('active_plugins')) === ['oj-platform/oj-platform.php'], 'core alone for learning routes');
$users = $container->get(UserProfileRepository::class);
$active = static function (int $uid) use ($users): void {
    $profile = new UserProfile($uid, null, null, AccessStatus::Active, false);
    if ($users->find($uid)) { $users->save($profile); } else { $users->create($profile); }
};
$active(1);
$student = (int) username_exists('workspace_learner');
verify($student > 1, 'lifecycle student exists');
$peer = wp_insert_user(['user_login'=>'workspace_peer', 'user_pass'=>wp_generate_password(32), 'role'=>'subscriber']);
verify(is_int($peer), 'create independent peer');
$active($student);
$active($peer);
$groups = $container->get(GroupService::class);
$group = $groups->save(1, new GroupSaveCommand(0, 'Fixture assessment', 'fixture-assessment', '', 'private', 'manual', true, null, 'performance', null));
$groups->membership(1, $group, 'add', $student);
$get = static function (int $uid, string $path, array $query = []) use ($container): HttpResponse {
    wp_set_current_user($uid);
    return $container->get(RouteDispatcher::class)->dispatch(new HttpRequest('GET', $path, $query));
};
$guest = $get(0, '/dashboard');
verify($guest->status() === 302 && str_starts_with($guest->headers()['Location'] ?? '', '/login'), 'guest dashboard requires login');
verify($get(0, '/problems')->status() === 302, 'guest problem catalog requires login');
$blocked = new UserProfile($peer, null, null, AccessStatus::Suspended, false);
$users->save($blocked);
verify($get($peer, '/dashboard')->status() === 403, 'suspended account does not see fallback');
verify($get($peer, '/problems')->status() === 403, 'suspended account cannot view the catalog fallback');
$active($peer);
$dash = $get($student, '/dashboard');
verify($dash->status() === 200 && str_contains($dash->body(), '<h2>오늘 할 일</h2>')
    && str_contains($dash->body(), '채점 DB가 아직 설정되지 않아') && !str_contains($dash->body(), 'aria-label="학습 요약"'),
    'missing judge: own dashboard and independent assessments, not zero statistics; HTTP '.$dash->status());
$catalogQuery = ['page'=>'2', 'offset'=>'20'];
foreach ([$student, 1] as $viewer) {
    $catalog = $get($viewer, '/problems', $catalogQuery);
    verify($catalog->status() === 200 && str_contains($catalog->body(), '채점 DB가 아직 설정되지 않아 프로그래밍 문제를')
        && !str_contains($catalog->body(), '조건에 맞는 문제가 없습니다.'), 'unconfigured programming catalog is unavailable, not empty');
}

$judge = new mysqli('127.0.0.1', 'root', $pass, '', $port);
$judge->query('CREATE DATABASE jol CHARACTER SET utf8mb4');
$judge->select_db('jol');
$settings = $container->get(SettingsManager::class);
$vault = $container->get(SecretVault::class);
$credentials = ['username'=>'root', 'password'=>$pass];
$reference = $vault->store(['host'=>'127.0.0.1','port'=>$port,'database'=>'jol',
    'timestamp_contract'=>'utc-v1','read'=>$credentials,'write'=>$credentials]);
$settings->save('judge_database', $reference, $settings->read('judge_database')->revision());
verify($get($student, '/dashboard')->status() === 500, 'configured but broken judge schema is not mistaken for an unconfigured installation');
verify($get($student, '/problems')->status() === 500, 'unexpected catalog failure stays an error');
$judge->query('CREATE TABLE solution (solution_id INT PRIMARY KEY, problem_id INT, user_id VARCHAR(60), time INT, memory INT,
    in_date DATETIME, result INT, language INT, ip VARCHAR(40), contest_id INT, valid INT, num INT, code_length INT)');
$judge->query("INSERT INTO solution VALUES (731,1001,'workspace_learner',17,2048,'2026-11-01 00:00:00',4,6,'127.0.0.1',0,1,-1,30)");
$url = '/submissions/731';
$query = ['group_id'=>(string)$group];
$limited = $get($student, $url, $query);
verify($limited->status() === 200 && !isset($limited->headers()['Location'])
    && str_contains($limited->body(), '채점 결과만') && str_contains($limited->body(), '>맞았습니다</span>')
    && str_contains($limited->body(), 'href="/groups/'.$group.'/submissions"'),
    'result-only policy must render verdict in place without any source tables; HTTP '.$limited->status());
$deny = $get($peer, $url, $query);
verify($deny->status() === 404 && !str_contains($deny->body(), '채점 결과만'), 'an unrelated student cannot read the verdict');
verify($get($student, '/submissions/999999')->status() === 404, 'missing submission remains not found');
verify($get(0, $url)->status() === 302, 'guest submission requires login');

$markers = ['source_code_user'=>['source','USER_SOURCE_731("<&>");'], 'source_code'=>['source','JUDGE_SOURCE_731'],
    'compileinfo'=>['error','COMPILE_PRIVATE_731'], 'runtimeinfo'=>['error','RUNTIME_PRIVATE_731']];
foreach ($markers as $table=>[$field,$value]) {
    $judge->query("CREATE TABLE `$table` (solution_id INT PRIMARY KEY, `$field` TEXT)");
    $stmt = $judge->prepare("INSERT INTO `$table` VALUES (731, ?)");
    $stmt->bind_param('s', $value); $stmt->execute(); $stmt->close();
}
$limited = $get($student, $url, $query);
verify($limited->status() === 200 && str_contains($limited->body(), '채점 결과만'), 'still result-only with real private rows');
foreach (['USER_SOURCE_731','JUDGE_SOURCE_731','COMPILE_PRIVATE_731','RUNTIME_PRIVATE_731','data-oj-submission-poll',
    'data-oj-result-metrics','data-oj-submission-complete','data-oj-ai-feedback-panel','/submit/1001'] as $private) {
    verify(!str_contains($limited->body(), $private), 'private result-only markup: '.$private);
}
$judge->query('CREATE TABLE problem (problem_id INT PRIMARY KEY, title TEXT, description TEXT, input TEXT, output TEXT,
    sample_input TEXT, sample_output TEXT, hint TEXT, source TEXT, time_limit INT, memory_limit INT, spj CHAR(1),
    defunct CHAR(1), accepted INT, submit INT, bann TEXT, front TEXT, body TEXT, rear TEXT, langmask INT)');
$ready = $get($student, '/dashboard');
verify($ready->status() === 200 && str_contains($ready->body(), 'aria-label="학습 요약"')
    && !str_contains($ready->body(), '채점 DB가 아직 설정되지 않아'), 'configured dashboard recovers without caching a false empty snapshot');
$readyCatalog = $get($student, '/problems', $catalogQuery);
verify($readyCatalog->status() === 200 && str_contains($readyCatalog->body(), '조건에 맞는 문제가 없습니다.')
    && !str_contains($readyCatalog->body(), '채점 DB가 아직 설정되지 않아'), 'configured empty catalog is distinct from unavailable');
wp_set_current_user(1);
$groups->manager(1, $group, $peer, true);
$managed = $get($peer, $url);
verify($managed->status() === 200 && str_contains($managed->body(), htmlspecialchars($markers['source_code_user'][1], ENT_QUOTES)),
    'assigned group manager keeps existing access to the original submission');
wp_set_current_user(1);
$groups->membership(1, $group, 'remove', $student);
$full = $get($student, $url);
verify($full->status() === 200 && str_contains($full->body(), htmlspecialchars($markers['source_code_user'][1], ENT_QUOTES))
    && str_contains($full->body(), 'COMPILE_PRIVATE_731') && !str_contains($full->body(), 'JUDGE_SOURCE_731'),
    'owner after performance mode sees the unchanged escaped user source, not judge source');
foreach ($markers as $table=>[$field,$value]) {
    verify($judge->query("SELECT `$field` FROM `$table` WHERE solution_id=731")->fetch_row()[0] === $value,
        'opening routes must preserve the original bytes in '.$table);
}
$judge->close();
echo "Dashboard no-judge / unexpected judge failure, guest / suspended, restricted / owner / peer, source bytes and contextual return verified.\n";
