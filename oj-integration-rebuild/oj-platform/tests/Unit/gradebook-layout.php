<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest};
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus,AttemptLimiter,CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressUserApiGateway;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Groups\Application\{AssessmentLedger,GradebookLayoutService,GroupWorkspaceAssessments,IntegratedReportService,ManualAssessmentService};
use CodingPanda\OjPlatform\Modules\Groups\Contract\{AssessmentSourceReader,GroupAssessmentReader,GroupContextAccess};
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\AssessmentWorkspaceAction;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;

$root = dirname(__DIR__, 2);
require_once $root.'/src/Kernel/Autoloader.php';
Autoloader::register($root);

/** The production database boundary with actual SQLite transactions and schema indexes. */
final class GradebookLayoutDatabase implements ApplicationDatabase
{
    public readonly PDO $pdo;
    public array $writes = [];
    public array $queries = [];
    public bool $failEvent = false;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
    }

    private function query(string $sql, array $values): PDOStatement
    {
        $this->queries[] = ['sql'=>$sql, 'transaction'=>$this->pdo->inTransaction()];
        $sql = preg_replace('/\s+FOR UPDATE\b/i', '', $sql);
        $statement = $this->pdo->prepare(preg_replace('/%[dsf]/', '?', $sql));
        $statement->execute($values);
        return $statement;
    }

    public function row(string $sql, array $values=[]): ?array { return $this->query($sql, $values)->fetch() ?: null; }
    public function rows(string $sql, array $values=[]): array { return $this->query($sql, $values)->fetchAll(); }
    public function value(string $sql, array $values=[]): mixed
    {
        $value = $this->query($sql, $values)->fetchColumn();
        return $value === false ? null : $value;
    }
    public function insert(string $table, array $data, array $formats=[]): int
    {
        if ($this->failEvent && $table === 'group_assessment_events') { throw new RuntimeException('Injected event insert failure.'); }
        $this->writes[] = ['insert', $table];
        $this->query('INSERT INTO '.$table.' ('.implode(',', array_keys($data)).') VALUES ('
            .implode(',', array_fill(0, count($data), '?')).')', array_values($data));
        return (int) $this->pdo->lastInsertId();
    }
    public function update(string $table, array $data, array $where, array $formats=[], array $whereFormats=[]): int
    {
        $this->writes[] = ['update', $table];
        return $this->query('UPDATE '.$table.' SET '.implode(',', array_map(static fn($key)=>$key.'=?', array_keys($data)))
            .' WHERE '.implode(' AND ', array_map(static fn($key)=>$key.'=?', array_keys($where))),
            [...array_values($data), ...array_values($where)])->rowCount();
    }
    public function delete(string $table, array $where, array $whereFormats=[]): int
    {
        $this->writes[] = ['delete', $table];
        return $this->query('DELETE FROM '.$table.' WHERE '
            .implode(' AND ', array_map(static fn($key)=>$key.'=?', array_keys($where))), array_values($where))->rowCount();
    }
    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack(): void { $this->pdo->rollBack(); }
}

$count = 0;
$ok = static function (bool $value, string $message) use (&$count): void {
    ++$count;
    if (!$value) { throw new RuntimeException($message); }
};
$reject = static function (callable $call, string $message, ?int $code=null, string $type=DomainException::class) use ($ok): void {
    try { $call(); } catch (Throwable $error) {
        $ok($error instanceof $type && ($code === null || $error->getCode() === $code), $message.' (wrong error: '.$error->getMessage().')');
        return;
    }
    $ok(false, $message.' (unexpected success)');
};

$db = new GradebookLayoutDatabase();
foreach (require $root.'/config/groups-schema.php' as $table) {
    $columns = [];
    foreach ($table['columns'] as $column) {
        $sql = '"'.$column['name'].'" '.(str_contains($column['type'], 'INT') ? 'INTEGER' : 'TEXT');
        if (!empty($column['auto_increment'])) { $sql .= ' PRIMARY KEY AUTOINCREMENT'; }
        elseif (empty($column['nullable'])) { $sql .= ' NOT NULL'; }
        if (array_key_exists('default', $column)) { $sql .= ' DEFAULT '.($column['default'] === null ? 'NULL' : $db->pdo->quote((string) $column['default'])); }
        $columns[] = $sql;
    }
    $db->pdo->exec('CREATE TABLE '.$table['name'].' ('.implode(',', $columns).')');
    foreach ($table['indexes'] as $index) {
        if (!empty($index['primary'])) { continue; }
        $db->pdo->exec('CREATE '.(!empty($index['unique']) ? 'UNIQUE ' : '').'INDEX '.$index['name']
            .' ON '.$table['name'].' ('.implode(',', $index['columns']).')');
    }
}
foreach ([1=>10, 2=>12] as $group=>$owner) {
    $db->insert('learning_groups', ['id'=>$group, 'name'=>'검증 그룹 '.$group, 'slug'=>'gradebook-'.$group, 'description'=>'',
        'enabled'=>1, 'owner_user_id'=>$owner, 'created_at'=>'2026-12-06', 'updated_at'=>'2026-12-06']);
}
$db->insert('group_assessment_manual', ['id'=>1,'group_id'=>1,'reference'=>'original-score','title'=>'기존 외부 평가',
    'mode'=>'total','definition'=>'{"maximum":10,"rawMaximum":100}','revision'=>2,'created_by'=>10,'updated_by'=>10,
    'created_at'=>'2026-12-03','updated_at'=>'2026-12-03']);
$db->insert('group_assessment_marks', ['assessment_id'=>1,'group_id'=>1,'user_id'=>20,'revision'=>3,
    'payload'=>'{"confirmed":{"total":0,"evidence":"보존할 교사 근거"},"published":false}','updated_at'=>'2026-12-03']);
$db->insert('group_assessment_reports', ['group_id'=>1,'user_id'=>20,'scope'=>'student','title'=>'기존 학생 보고서',
    'revision'=>4,'payload'=>'{"published":{"body":"이미 공개한 원문","score":0}}','created_by'=>10,
    'created_at'=>'2026-12-03','updated_at'=>'2026-12-03']);
$protected = static function () use ($db): array {
    $snapshot=[];
    foreach (['group_assessment_manual','group_assessment_marks','group_assessment_reports'] as $table) {
        $snapshot[$table]=$db->rows('SELECT * FROM '.$table.' ORDER BY id');
    }
    return $snapshot;
};
$originalProtected = $protected();
$db->writes=[];
$groups = new class($db) implements GroupContextAccess {
    public array $managers = [1=>[10,11], 2=>[12]];
    public array $members = [20,21,22];
    public function __construct(private readonly ApplicationDatabase $db) {}
    public function findById(int $groupId): ?LearningGroup
    {
        $row = $this->db->row('SELECT * FROM learning_groups WHERE id = %d', [$groupId]);
        return $row === null ? null : LearningGroup::fromRow($row);
    }
    public function canManage(int $userId, LearningGroup $group): bool { return in_array($userId, $this->managers[$group->id()] ?? [], true); }
    public function managedBy(int $userId): array { return array_values(array_filter([$this->findById(1),$this->findById(2)], fn($group)=>$this->canManage($userId,$group))); }
    public function learningBy(int $userId): array { return [$this->findById(1)]; }
    public function activeLearnerUserIds(int $groupId): array { return $this->members; }
    public function isActiveMember(int $groupId, int $userId): bool { return in_array($userId, $this->members, true); }
    public function relationOf(int $userId, LearningGroup $group): string { return $this->canManage($userId, $group) ? 'manager' : 'none'; }
};
$accounts = new class implements CurrentAccountProvider {
    public int $id = 10;
    public AccessStatus $status = AccessStatus::Active;
    public bool $mustChange = false;
    public function current(): CurrentAccount { return new CurrentAccount(new UserIdentity($this->id, 'u'.$this->id, '', '검증 사용자'),
        new UserProfile($this->id, null, null, $this->status, $this->mustChange)); }
};
$clock = new class implements Clock { public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-12-06 12:00:00', new DateTimeZone('UTC')); } };
$feed = new class implements GroupAssessmentReader {
    public array $records = [];
    public array $warnings = [];
    public bool $enabled = true;
    public array $calls = [];
    public function page(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage=0, int $rosterSize=self::MATRIX_STUDENTS): array
    {
        $this->calls[] = compact('actor','teacher','groupId','page','size');
        return ['enabled'=>$this->enabled, 'warnings'=>$this->warnings, 'more'=>false, 'rows'=>$this->records[$groupId] ?? [],
            'matrixRoster'=>['page'=>0,'size'=>20,'total'=>3,'students'=>[20=>'학생 20']]];
    }
    public function studentToday(int $actor): array { throw new LogicException('Unexpected student read.'); }
    public function teacherToday(int $actor): array { throw new LogicException('Unexpected dashboard read.'); }
    public function submissions(int $actor, int $groupId, int $page, int $size): array { throw new LogicException('Unexpected submission read.'); }
};
$row = static fn(string $provider, string $ref, int $student=20): array => [
    'provider_id'=>$provider,'provider'=>$provider === 'edu-games' ? '교육 게임' : '코드 실습', 'ref'=>$ref,'title'=>'같은 평가 제목',
    'deadline'=>'마감 없음','group'=>'검증 그룹 1','group_id'=>1,'student_id'=>$student,'student'=>'학생 '.$student,
    'state'=>'confirmed','label'=>'확정 · 비공개','task'=>'공개 검토','score'=>'0','max'=>'10','rubric'=>'설명: 0/10',
    'metrics'=>'타수: 120','url'=>'/oj-console/addons/'.$provider.'/assessment',
];
$a = $row('lab', 'a'); $a2 = $row('lab', 'a', 21); $b = $row('edu-games', 'b'); $c = $row('lab', 'c', 22);
$foreign = $row('lab', 'other-group'); $foreign['group_id'] = 2;
$feed->records = [1=>[$a,$b,$a2,$c], 2=>[$foreign]];
$ka = hash('sha256', 'lab|a'); $kb = hash('sha256', 'edu-games|b'); $kc = hash('sha256', 'lab|c');
$kf = hash('sha256', 'lab|other-group');
$ledger = new AssessmentLedger($db, $groups, $accounts, new WordPressUserApiGateway(), $clock);
$service = new GradebookLayoutService($ledger, $feed);
$events = static fn(): int => (int) $db->value('SELECT COUNT(*) FROM group_assessment_events');
$apply = static fn(int $group=1): array => $service->apply(10, $group, $feed->page(10, true, $group, 0, GroupAssessmentReader::ALL_MATRIX_ACTIVITIES));

$ok($service->read(10,1) === ['revision'=>0,'mode'=>'all','columns'=>[]], 'Unconfigured group keeps automatic all mode.');
$initial = $apply();
$ok(count($initial['rows']) === 4 && count($initial['gradebookLayout']['available']) === 3, 'Native rows remain intact and duplicate student records form one choice.');
$ok(count(array_unique(array_column($initial['gradebookLayout']['available'],'key'))) === 3, 'Equal titles stay distinct by provider and reference.');
$ok($events() === 0, 'Reading and applying never persist settings.');
$saved = $service->save(10,1,0,['mode'=>'selected','columns'=>[$kb,$ka]],'gradebook-initial-command-0001');
$ok($saved === ['revision'=>1,'mode'=>'selected','columns'=>[$kb,$ka]], 'Selected order persists in the shared group ledger.');
$ok((new GradebookLayoutService($ledger,$feed))->read(10,1) === $saved, 'Fresh service restores the same persistent configuration.');
$shown = $apply();
$ok($shown['matrixColumnOrder'] === [$kb,$ka] && array_column($shown['rows'],'ref') === ['b','a','a'], 'Apply filters and orders by selected assessments.');
$ok($shown['matrixRoster'] === $initial['matrixRoster'], 'Selecting columns never changes the visible student roster.');
$csv = (new WorkspaceAssessmentView($feed))->excel($shown);
$ok(str_contains($csv,'학생 21') && !str_contains($csv,'학생 22') && substr_count(trim($csv),"\n") === 3, 'CSV keeps selected native records beyond the visible student page.');
$ok($feed->calls[array_key_last($feed->calls)]['size'] === GroupAssessmentReader::ALL_MATRIX_ACTIVITIES, 'Save obtains the complete group activity catalog.');
$stored = $db->row('SELECT * FROM group_assessment_events ORDER BY id DESC LIMIT 1');
$ok($stored['entity_type'] === 'gradebook' && (int)$stored['entity_id'] === 0 && (int)$stored['user_id'] === 0, 'Configuration audit is separated from marks and student documents.');
$ok(count(array_filter($db->queries, static fn($q)=>str_contains($q['sql'],'learning_groups') && str_contains($q['sql'],'FOR UPDATE') && $q['transaction'])) >= 1, 'Actual ledger write locks the group inside a transaction.');

$before = $events();
$ok($service->save(10,1,0,['mode'=>'selected','columns'=>[$kb,$ka]],'gradebook-initial-command-0001') === $saved && $events() === $before, 'Lost response retry is idempotent despite its old revision.');
$reject(fn()=>$service->save(10,1,0,['mode'=>'selected','columns'=>[$ka]],'gradebook-initial-command-0001'), 'Command identity cannot be reused for different contents.');
$reject(fn()=>$service->save(10,1,0,['mode'=>'selected','columns'=>[$ka]],'gradebook-stale-command-0001'), 'Stale revision cannot overwrite another saved layout.', 409);
$ok($events() === $before && $service->read(10,1) === $saved, 'Rejected requests add no audit event or configuration.');

foreach ([['mode'=>'selected','columns'=>[$ka,$ka]], ['mode'=>'selected','columns'=>['invalid']],
    ['mode'=>'selected','columns'=>['column'=>$ka]], ['mode'=>'all','columns'=>[$ka]], ['mode'=>'invalid','columns'=>[]],
    ['mode'=>'selected','columns'=>[1]], ['mode'=>'selected','columns'=>array_fill(0,10001,$ka)]] as $invalidIndex=>$input) {
    $reject(fn()=>$service->save(10,1,1,$input,'gradebook-invalid-command-'.$invalidIndex), 'Malformed or duplicate selection is rejected before persistence.');
}
$reject(fn()=>$service->save(10,1,1,['mode'=>'selected','columns'=>[$kf]],'gradebook-foreign-command-0001'), 'A valid key belonging to another group is rejected.', 409);
$reject(fn()=>$service->save(10,1,-1,['mode'=>'selected','columns'=>[]],'gradebook-negative-command-0001'), 'Negative revision is rejected.');
$reject(fn()=>$service->save(10,1,1,['mode'=>'selected','columns'=>[]],'short'), 'Invalid command identity is rejected.');
$ok($events() === $before, 'Invalid selections leave the stored layout unchanged.');

$empty = $service->save(10,1,1,['mode'=>'selected','columns'=>[]],'gradebook-empty-command-0001');
$ok($empty['columns'] === [] && $apply()['rows'] === [] && count($apply()['gradebookLayout']['available']) === 3, 'Explicit empty selection stays empty while choices remain available for recovery.');
$feed->records[1][] = $row('lab','new');
$ok($apply()['rows'] === [], 'A newly deployed assessment does not silently enter selected mode.');
$automatic = $service->save(10,1,2,['mode'=>'all','columns'=>[]],'gradebook-auto-command-0001');
$ok($automatic['columns'] === [] && count($apply()['rows']) === 5, 'Explicit automatic reset restores all current assessments.');
$chosen = $service->save(10,1,3,['mode'=>'selected','columns'=>[$kb,$ka]],'gradebook-select-again-command-0001');
$feed->records[1] = [$a,$a2,$c];
$missing = $apply();
$ok($missing['gradebookLayout']['unavailableCount'] === 1 && array_column($missing['rows'],'ref') === ['a','a'], 'Unavailable saved choice is hidden without fabricating a record.');
$kept = $service->save(10,1,4,['mode'=>'selected','columns'=>[$ka]],'gradebook-missing-command-0001');
$ok(in_array($kb,$kept['columns'],true), 'Saving visible choices preserves the unobservable previous choice.');
$reject(fn()=>$service->save(10,1,5,['mode'=>'selected','columns'=>[$kb]],'gradebook-missing-forged-command-0001'), 'Client cannot submit an unavailable key even when it existed before.', 409);
$feed->records[1] = [$a,$a2,$b,$c];
$ok(in_array('b',array_column($apply()['rows'],'ref'),true), 'Original choice is restored when the source becomes available again.');
$removed = $service->save(10,1,5,['mode'=>'selected','columns'=>[$ka]],'gradebook-remove-visible-command-0001');
$ok($removed['columns'] === [$ka] && !in_array('b',array_column($apply()['rows'],'ref'),true), 'Explicitly excluding a currently visible assessment removes its column.');

$stable = $service->read(10,1); $before = $events();
$feed->warnings = ['장애 도구'];
$reject(fn()=>$service->save(10,1,6,['mode'=>'selected','columns'=>[]],'gradebook-partial-command-0001'), 'Partial source failure blocks saving.');
$ok(!$apply()['gradebookLayout']['complete'] && $service->read(10,1) === $stable && $events() === $before, 'Partial catalog keeps the last durable selection.');
$feed->warnings = []; $feed->enabled = false;
$reject(fn()=>$service->save(10,1,6,['mode'=>'all','columns'=>[]],'gradebook-disabled-feed-command-0001'), 'Unavailable assessment feed blocks saving.');
$feed->enabled = true;
$db->failEvent = true;
$reject(fn()=>$service->save(10,1,6,['mode'=>'selected','columns'=>[$kc]],'gradebook-failed-event-command-0001'), 'Audit insert failure rolls back the change.', null, RuntimeException::class);
$db->failEvent = false;
$ok(!$db->pdo->inTransaction() && $service->read(10,1) === $stable && $events() === $before, 'Failed persistence leaves no transaction or replacement state.');

$accounts->id = 11;
$other = $service->save(11,1,6,['mode'=>'selected','columns'=>[$kc]],'gradebook-other-teacher-command-0001');
$accounts->id = 10;
$reject(fn()=>$service->save(10,1,6,['mode'=>'selected','columns'=>[$ka]],'gradebook-concurrent-command-0001'), 'Second teacher stale snapshot cannot replace the first teacher edit.', 409);
$ok($service->read(10,1) === $other && $service->read(10,1)['revision'] === 7, 'All managers read the same group-shared revision.');
$accounts->id = 12;
$ok($service->read(12,2)['revision'] === 0, 'Another group keeps independent configuration.');
$service->save(12,2,0,['mode'=>'selected','columns'=>[$kf]],'gradebook-second-group-command-0001');
$accounts->id = 10;
$ok($service->read(10,1) === $other, 'Writing a different group cannot alter this group.');
$reject(fn()=>$service->read(10,2), 'Other-group read is unauthorized.');
$reject(fn()=>$service->save(10,2,1,['mode'=>'all','columns'=>[]],'gradebook-foreign-write-command-0001'), 'Other-group write is unauthorized.');
$accounts->id = 20;
$reject(fn()=>$service->read(20,1), 'A student cannot read teacher layout.');
$reject(fn()=>$service->save(20,1,7,['mode'=>'all','columns'=>[]],'gradebook-student-write-command-0001'), 'A student cannot change teacher layout.');
$accounts->id = 10; $accounts->status = AccessStatus::Suspended;
$reject(fn()=>$service->read(10,1), 'Suspended account cannot read configuration.');
$accounts->status = AccessStatus::Active; $accounts->mustChange = true;
$reject(fn()=>$service->save(10,1,7,['mode'=>'all','columns'=>[]],'gradebook-password-required-command-0001'), 'Mandatory password change blocks a configuration write.');
$accounts->mustChange = false;
$groups->managers[1] = [11];
$reject(fn()=>$service->save(10,1,7,['mode'=>'all','columns'=>[]],'gradebook-revoked-command-0001'), 'Revoked manager cannot save a previously opened configuration.');
$groups->managers[1] = [10,11];
foreach (['enabled'=>0, 'deleted_at'=>'2026-12-06 12:00:00'] as $field=>$value) {
    $db->update('learning_groups',[$field=>$value],['id'=>1]);
    $reject(fn()=>$service->save(10,1,7,['mode'=>'all','columns'=>[]],'gradebook-inactive-'. $field.'-command-0001'), 'Inactive/deleted group rejects configuration changes.');
    $db->update('learning_groups',[$field=>$field === 'enabled' ? 1 : null],['id'=>1]);
}

// Actual action and account/CSRF guard, with only the WordPress nonce and provider boundaries replaced.
$security = new class implements ActionSecurity {
    public function hiddenFields(string $key): string { return ''; }
    public function verify(string $key, HttpRequest $request): bool { return $key === AssessmentWorkspaceAction::NAME && $request->bodyString('_layout_nonce') === 'valid'; }
};
$authorization = new class implements Authorization {
    public function can(int $userId,string $capability,?PermissionContext $context=null): bool { return false; }
    public function canAny(int $userId,array $capabilities): bool { return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$limiter = new class implements AttemptLimiter {
    public function consume(string $scope,string $identifier,int $limit,int $windowSeconds): bool { return true; }
    public function resetAll(): int { return 0; }
};
$errors = new class implements ErrorReporter { public array $errors=[]; public function report(Throwable $error): void { $this->errors[]=$error; } };
$sources = new class implements AssessmentSourceReader {
    public function group(int $actor,int $group,array $selection): array { return ['complete'=>true,'issues'=>[],'providers'=>[],'statuses'=>[],'records'=>[]]; }
};
$manual = new ManualAssessmentService($ledger,$sources);
$reports = new IntegratedReportService($ledger,$sources,$manual);
$guard = new ActionGuard($security,$accounts,$authorization,$limiter);
$action = new AssessmentWorkspaceAction($manual,$reports,$guard,$errors,$service);
$send = static function (array|string $payload, string $nonce='valid') use ($action) {
    return $action->handle(new HttpRequest('POST','/wp-admin/admin-post.php',[],[
        'operation'=>'gradebook.save','payload'=>is_string($payload) ? $payload : json_encode($payload,JSON_THROW_ON_ERROR), '_layout_nonce'=>$nonce,
    ]));
};
$payload = ['group'=>1,'revision'=>7,'input'=>['mode'=>'selected','columns'=>[$kb,$ka]],'commandId'=>'gradebook-actual-action-command-0001'];
$before = $events();
$ok($send($payload,'invalid')->status() === 400 && $events() === $before, 'Actual ActionGuard rejects an invalid nonce before writes.');
$response = $send($payload);
$body = json_decode($response->body(),true,512,JSON_THROW_ON_ERROR);
$ok($response->status() === 200 && $body['ok'] && $body['result']['revision'] === 8, 'Actual action reaches the real service and SQLite ledger.');
$ok($response->headers()['Cache-Control'] === 'private, no-store' && $response->headers()['X-Content-Type-Options'] === 'nosniff', 'Action response uses private, non-cacheable JSON.');
$ok($send($payload)->body() === $response->body(), 'Actual POST retry returns the same saved receipt.');
$stale = $payload; $stale['commandId'] = 'gradebook-actual-stale-command-0001';
$ok($send($stale)->status() === 409, 'Actual action preserves a revision conflict as HTTP 409.');
$bad = $payload; $bad['revision']='8'; $bad['commandId']='gradebook-illtyped-command-0001';
$ok($send($bad)->status() === 400, 'String revision is not silently coerced into an authorized write.');
$ok($send('{')->status() === 400 && $send('null')->status() === 400, 'Malformed or non-object payload is rejected.');
$accounts->id=20;
$studentPayload=$payload; $studentPayload['revision']=8; $studentPayload['commandId']='gradebook-action-student-command-0001';
$ok($send($studentPayload)->status() === 400, 'Actual action rejects a logged-in learner without group management rights.');
$accounts->id=10;
$ok($errors->errors === [], 'Expected validation and permission failures do not become unhandled application errors.');
$ok($protected() === $originalProtected, 'Original assessment definition, zero score, evidence and published report bytes remain unchanged.');
$unexpectedWrites=array_filter($db->writes, static fn($write)=>$write !== ['insert','group_assessment_events'] && $write !== ['update','learning_groups']);
$ok($unexpectedWrites === [] && count(array_filter($db->writes,static fn($write)=>$write === ['update','learning_groups'])) === 4,
    'Only append-only layout events are written; four group updates belong to explicit inactive/deleted test setup.');

// Native reader -> persisted layout -> real renderer/CSV; only raw providers and WP directory are boundary fixtures.
if (!function_exists('get_users')) {
    function get_users(array $query): array
    {
        return array_map(static fn($id)=>(object)['ID'=>$id,'user_login'=>'native'.$id,'display_name'=>'원본 학생 '.$id], $query['include']);
    }
}
$catalog = new class implements WorkspaceCatalog {
    public array $records = [];
    public ?array $candidates = null;
    public ?array $selected = null;
    public bool $candidateFailure = false;
    public bool $selectedFailure = false;
    public array $calls = [];
    public function providers(bool $teacher,bool $assessmentsOnly=false): array { return ['lab'=>'코드 실습','edu-games'=>'교육 게임']; }
    public function query(string $provider,array $query,?int &$sourceCount=null): array
    {
        $this->calls[] = [$provider,$query];
        $candidate = ($query['view'] ?? null) === 'gradebook_candidates';
        $selected = ($query['view'] ?? null) === 'gradebook_selected';
        if (($candidate && $this->candidateFailure) || ($selected && $this->selectedFailure)) { throw new RuntimeException('Injected source failure.'); }
        $records = $candidate ? ($this->candidates ?? $this->records) : ($selected ? ($this->selected ?? $this->records) : $this->records);
        $batch = array_slice($records[$provider] ?? [], $query['offset'], $query['limit']);
        $sourceCount = count($batch);
        return $batch;
    }
};
$groups->members = range(20,44);
$nativeRow = static fn(string $provider,string $ref,int $student): array => [
    'group_id'=>1,'student_id'=>$student,'ref'=>$ref,'state'=>'confirmed','title'=>$ref === 'a' ? '원본 평가 A' : ($ref === 'b' ? '원본 평가 B' : '제외할 원본 C'),
    'url'=>'/oj-console/addons/'.$provider.'/assessment','score'=>$ref === 'a' ? 0 : 8,'max_score'=>10,
    'rubric'=>[['label'=>'설명','score'=>$ref === 'a' ? 0 : 8,'max_score'=>10]],'metrics'=>[['label'=>'정확도','value'=>95,'unit'=>'%']],
];
$catalog->records['lab'] = array_map(static fn($student)=>$nativeRow('lab','a',$student),$groups->members);
$catalog->records['lab'][] = $nativeRow('lab','c',22);
$foreignNative = $nativeRow('lab','foreign',20); $foreignNative['group_id']=2;
$catalog->records['lab'][] = $foreignNative;
$catalog->records['edu-games'] = array_map(static fn($student)=>$nativeRow('edu-games','b',$student),$groups->members);
$flags = new class implements FeatureFlags { public function isEnabled(string $featureKey): bool { return $featureKey === 'groups'; } };
$nativeFeed = new GroupWorkspaceAssessments($catalog,$groups,$flags,new WordPressUserApiGateway(),$clock,$accounts);
$nativeLayouts = new GradebookLayoutService($ledger,$nativeFeed);
$nativeView = new WorkspaceAssessmentView($nativeFeed,$nativeLayouts,new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/wp-admin/admin-post.php'; }
    public function ajaxUrl(): string { return '/wp-admin/admin-ajax.php'; }
},$security);
$nativeData = $nativeFeed->page(10,true,1,0,GroupAssessmentReader::ALL_MATRIX_ACTIVITIES);
$ok($nativeData['matrixActor'] === 10 && $nativeData['matrixGroup'] === 1 && count($nativeData['rows']) === 51
    && !in_array('foreign',array_column($nativeData['rows'],'ref'),true), 'Real reader supplies the authenticated matrix scope and discards another group.');
$nativeApplied = $nativeLayouts->apply(10,1,$nativeData);
$ok(count($nativeApplied['rows']) === 50 && $nativeApplied['matrixColumnOrder'] === [$kb,$ka]
    && $nativeApplied['rows'][0]['ref'] === 'b' && $nativeApplied['rows'][25]['ref'] === 'a' && $nativeApplied['rows'][25]['score'] === '0',
    'Real native rows retain the selected order and actual zero score.');
$nativeHtml = $nativeView->report($nativeData,true,0,'/oj-console/groups/1/gradebook',true);
$document = new DOMDocument(); $document->loadHTML('<?xml encoding="UTF-8">'.$nativeHtml,LIBXML_NOERROR|LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
$matrix = '//table[caption="학생별 평가 상태와 점수"]';
$headers = $xpath->query($matrix.'/thead/tr/th');
$ok($headers->length === 3 && str_contains($headers->item(1)->textContent,'원본 평가 B') && str_contains($headers->item(2)->textContent,'원본 평가 A'),
    'Real WorkspaceAssessmentView automatically applies the persisted group selection and header order.');
$ok(str_contains($xpath->evaluate('string('.$matrix.'/tbody)'),'0/10점') && !str_contains($nativeHtml,'평가 열로 이동'),
    'Real table retains a zero grade and omits the removed column-jump control.');
$nativeCsv = $nativeView->excel($nativeData);
$ok(str_contains($nativeCsv,'원본 학생 44') && substr_count(trim($nativeCsv),"\n") === 50 && !str_contains($nativeCsv,'제외할 원본 C'),
    'Real view CSV uses all 50 selected native records including students beyond the first page.');
$laterData = $nativeFeed->page(10,true,1,0,GroupAssessmentReader::ALL_MATRIX_ACTIVITIES,1);
$ok(count($laterData['matrixRoster']['students']) === 5 && isset($laterData['matrixRoster']['students'][44]) && $nativeView->excel($laterData) === $nativeCsv,
    'Changing the real reader student page does not change the selected CSV record scope.');
$nativeSaved = $nativeLayouts->save(10,1,8,['mode'=>'selected','columns'=>[$kb,$ka]],'gradebook-native-reader-command-0001');
$eventCount = $events(); $queryCount = count($catalog->calls);
$ok($nativeLayouts->save(10,1,8,['mode'=>'selected','columns'=>[$kb,$ka]],'gradebook-native-reader-command-0001') === $nativeSaved
    && $events() === $eventCount && count($catalog->calls) === $queryCount && $nativeSaved['revision'] === 9,
    'Real reader-backed save has the same durable idempotent receipt without querying providers twice.');
$ok($protected() === $originalProtected, 'Native reader/view integration still preserves original marks and published report storage.');

// Deployment choices remain available before the first learner or grading result.
$candidate = static fn(string $provider, string $ref, bool $default=true): array => [
    'group_id'=>1, 'ref'=>$ref, 'title'=>'배포 평가 '.$ref,
    'url'=>'/oj-console/addons/'.$provider.'/assessment', 'gradebook_default'=>$default,
];
$catalog->candidates = ['lab'=>[$candidate('lab','a'), $candidate('lab','pending'), $candidate('lab','writing',false)],
    'edu-games'=>[$candidate('edu-games','b')]];
$foreignCandidate = $candidate('lab','foreign'); $foreignCandidate['group_id']=2;
$badRoute = $candidate('lab','bad-route'); $badRoute['url']='/oj-console/addons/other/private';
$catalog->candidates['lab'][]=$foreignCandidate; $catalog->candidates['lab'][]=$badRoute;
$pendingKey=hash('sha256','lab|pending'); $writingKey=hash('sha256','lab|writing');
$candidates=$nativeFeed->gradebookCandidates(10,1);
$ok(count($candidates['gradebookCandidates'])===4 && $candidates['rows']===[], 'Candidate-only records need no learner ID, state or grade.');
$ok(!in_array('foreign',array_column($candidates['gradebookCandidates'],'ref'),true)
    && !in_array('bad-route',array_column($candidates['gradebookCandidates'],'ref'),true), 'Candidate lookup keeps the group and registered-provider URL boundary.');
$ok(array_column($candidates['gradebookProviders'],'count')===[3,1], 'Teacher sees each accessible assessment provider and its actual candidate count.');
$nativeLayouts->save(10,1,9,['mode'=>'all','columns'=>[]],'candidate-default-mode-command-0001');
$automatic=$nativeLayouts->apply(10,1,$nativeData);
$ok(in_array($pendingKey,$automatic['matrixColumnOrder'],true) && !in_array($writingKey,$automatic['matrixColumnOrder'],true), 'Automatic display includes deployed empty assessments and preserves the worksheet writing classification.');
$ok(in_array($writingKey,array_column($automatic['gradebookLayout']['available'],'key'),true), 'Writing-only classification does not remove a teacher-selectable candidate.');
$ok(count(array_filter($automatic['matrixColumns'],static fn($c)=>$c['key']===$pendingKey))===1, 'A result-free deployment creates exactly one matrix column.');
$catalog->selected=['lab'=>[$nativeRow('lab','writing',20)],'edu-games'=>$catalog->records['edu-games']];
$catalog->selected['lab'][0]['score']=0;
$catalog->selected['lab'][0]['title']='작성용 활동지 평가';
$catalog->selected['lab'][0]['rubric']=[['label'=>'원본 0점','score'=>0,'max_score'=>10]];
$nativeLayouts->save(10,1,10,['mode'=>'selected','columns'=>[$pendingKey,$writingKey]],'candidate-writing-selection-command-0001');
$selected=$nativeLayouts->apply(10,1,$nativeData);
$ok($selected['matrixColumnOrder']===[$pendingKey,$writingKey] && count($selected['rows'])===1
    && $selected['rows'][0]['ref']==='writing' && $selected['rows'][0]['score']==='0', 'Explicit selection reads the real teacher-only native result, including zero.');
$ok($selected['rows'][0]['rubric']==='원본 0점: 0/10' && $selected['matrixRoster']===$nativeData['matrixRoster'], 'Native rubric zero and existing student window are preserved.');
$selectedCsv=$nativeView->excel($nativeData);
$ok(str_contains($selectedCsv,'작성용 활동지 평가') && str_contains($selectedCsv,'원본 0점: 0/10')
    && substr_count(trim($selectedCsv), "\n")===1 && !str_contains($selectedCsv,'배포 평가 pending'), 'CSV exports only real selected results, never synthetic zero or absent-learner rows.');
$selectedHtml=$nativeView->report($nativeData,true,0,'/oj-console/groups/1/gradebook',true);
$selectedDom=new DOMDocument(); $selectedDom->loadHTML('<?xml encoding="UTF-8">'.$selectedHtml,LIBXML_NOERROR|LIBXML_NOWARNING);
$selectedXpath=new DOMXPath($selectedDom);
$ok($selectedXpath->query($matrix.'/thead/tr/th')->length===3
    && $selectedXpath->query($matrix.'/tbody/tr[1]/td[1]//a')->length===0
    && str_contains($selectedXpath->evaluate('string('.$matrix.'/tbody/tr[1]/td[1])'),'평가 기록 없음'), 'Selected empty candidate remains a real column without a fabricated learner status or source link.');
$beforeCalls=count($catalog->calls); $accounts->id=20;
$deniedCandidates=$nativeFeed->gradebookCandidates(20,1);
$ok(!$deniedCandidates['enabled'] && count($catalog->calls)===$beforeCalls, 'Learner cannot request teacher candidate metadata or enlarge the group scope.');
$accounts->id=10; $groups->members=[];
$emptyRoster=$nativeFeed->page(10,true,1,0,GroupAssessmentReader::ALL_MATRIX_ACTIVITIES);
$ok($emptyRoster['matrixRoster']['total']===0 && $emptyRoster['rows']===[]
    && count($nativeFeed->gradebookCandidates(10,1)['gradebookCandidates'])===4, 'An authorized deployment remains selectable with an empty active roster.');
$groups->members=range(20,44); $catalog->records=['lab'=>[],'edu-games'=>[]];
$noResults=$nativeFeed->page(10,true,1,0,GroupAssessmentReader::ALL_MATRIX_ACTIVITIES);
$ok(count($noResults['matrixRoster']['students'])===20 && $noResults['matrixRoster']['total']===25, 'Current student directory still appears before any native result exists.');
$catalog->candidateFailure=true; $before=$events();
$failed=$nativeLayouts->apply(10,1,$noResults);
$ok(!$failed['gradebookLayout']['complete'] && $failed['warnings']!==[], 'A source failure is distinguishable from a provider with no evaluations.');
$reject(fn()=>$nativeLayouts->save(10,1,11,['mode'=>'selected','columns'=>[$writingKey]],'candidate-failed-source-command-0001'), 'Incomplete candidate lookup cannot replace the saved group configuration.');
$ok($events()===$before && $nativeLayouts->read(10,1)['columns']===[$pendingKey,$writingKey], 'Provider failure preserves the prior choice and appends no write.');
$catalog->candidateFailure=false; $catalog->selectedFailure=true;
$failedSelected=$nativeLayouts->apply(10,1,$noResults);
$ok($failedSelected['warnings']!==[] && $failedSelected['rows']===[], 'Failed selected-result read yields no guessed grade or submission status.');
$reject(fn()=>$nativeView->excel($noResults), 'CSV refuses an incomplete selected-result projection.');
$catalog->selectedFailure=false;
$ok($protected()===$originalProtected, 'Candidate selection never changes original definitions, marks, evidence or published reports.');

printf("Gradebook layout: %d checks passed.\n", $count);
