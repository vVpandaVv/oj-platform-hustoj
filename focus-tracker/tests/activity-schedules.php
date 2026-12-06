<?php
declare(strict_types=1);

/** SQL-backed schedule management, using the production controllers and repositories. */
require __DIR__ . '/test-bootstrap.php';
require __DIR__ . '/platform-fixture.php';

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use FocusTracker\Addon\Runtime_Bridge;
use FocusTracker\Database\Activity_Repository as Activities;
use FocusTracker\Database\Installer;
use FocusTracker\Database\Participation_Repository as Participations;
use FocusTracker\Rest\Controllers\Activities_Controller as Controller;
use FocusTracker\Support\Clock;

$checks = 0;
function schedule_check(bool $condition, string $message): void {
    global $checks, $wpdb;
    ++$checks;
    if (! $condition) { throw new RuntimeException($message . ' ' . $wpdb->last_error); }
}
function schedule_error($result, int $status, string $message): void {
    schedule_check($result instanceof WP_Error && $result->data['status'] === $status, $message);
}

$gateway = new class implements Api\AddonAssignmentRosterGatewayV1 {
    public array $allowed = array('group:1' => true, 'group:2' => true, 'class:7' => true);
    public array $rosters = array('group:1' => array(1, 2), 'group:2' => array(3, 4), 'class:7' => array(5));
    public static function type(string $id): string { return str_starts_with($id, 'class:') ? 'class' : 'group'; }
    public static function label(string $id): string { return $id === 'class:7' ? '1교시 수업' : ($id === 'group:1' ? '첫째 모둠' : '둘째 모둠'); }
    public function context(string $id): Api\AddonContextSnapshotV1 {
        return new Api\AddonContextSnapshotV1(self::type($id), $id, self::label($id), 'active', 'revision-1', 'owner');
    }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $query): Api\AddonContextPageV1 {
        $items = array();
        if ($query->actorUserId() === 1) {
            foreach ($this->allowed as $id => $allowed) {
                if ($allowed && in_array(self::type($id), $query->types(), true)) { $items[] = new Api\AddonContextSummaryV1(self::type($id), $id, self::label($id), 'active', 'revision-1'); }
            }
        }
        return new Api\AddonContextPageV1(true, $items, '', null);
    }
    public function authorize(Api\AddonContextAccessRequestV1 $request): Api\AddonContextAccessDecisionV1 {
        $allowed = $request->actorUserId() === 1 && $request->contextType() === self::type($request->contextId()) && ($this->allowed[$request->contextId()] ?? false);
        return new Api\AddonContextAccessDecisionV1($allowed, $allowed ? '' : 'addon_context_denied', $allowed ? $this->context($request->contextId()) : null, 'schedule-context');
    }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $request): Api\AddonContextSnapshotResultV1 {
        return new Api\AddonContextSnapshotResultV1(true, $this->context($request->contextId()), null);
    }
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $query): Api\AddonAssignmentLearnerPageV1 {
        $items = array_map(static fn (int $id): Api\AddonAssignmentLearnerV1 => new Api\AddonAssignmentLearnerV1($id, 'membership-1'), $this->rosters[$query->contextId()] ?? array());
        return new Api\AddonAssignmentLearnerPageV1(true, $items, '', 'roster-1', null);
    }
};
Runtime_Bridge::connect(new class($gateway) implements Api\AddonRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $gateway) {}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 {
        return new Api\AddonRuntimeSnapshotV1('focus-tracker', FOCUS_TRACKER_VERSION, '^2.16.0', platform_fixture_core_version(), '^1.16', '1.16.0', 'accepted', '', 'schedule-catalog', array(), 'schedule-runtime');
    }
    public function contexts(): Api\AddonContextGatewayV1 { return $this->gateway; }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
});

$now = intdiv(Clock::now_ms(), 1000) * 1000;
$payload = static fn (string $context = 'group:1', int $start = -120000, int $end = 3600000): array => array(
    'name' => '모둠별 시간', 'context_type' => 'group', 'context_id' => $context,
    'starts_at' => gmdate('c', intdiv($now + $start, 1000)), 'ends_at' => gmdate('c', intdiv($now + $end, 1000)),
    'problem_ids' => array(123),
);
$create = static function (array $input): array {
    $result = Controller::create(new WP_REST_Request($input));
    schedule_check($result instanceof WP_REST_Response && isset($result->data['id']), 'A group schedule is created through the actual controller.');
    return $result->data;
};
$change = static fn (array $activity, array $input) => Controller::update(new WP_REST_Request($input, array('id' => $activity['id'])));

// Saved observations can precede the schedule. Each group's own roster is
// reconciled, with no change to the page-based raw-collection policy.
$first = Participations::find_or_create(array('activity_id' => null, 'user_id' => 1, 'problem_id' => 123, 'session_uid' => 'schedule-first', 'started_at_ms' => $now - 60000));
$second = Participations::find_or_create(array('activity_id' => null, 'user_id' => 3, 'problem_id' => 123, 'session_uid' => 'schedule-second', 'started_at_ms' => $now - 60000));
Participations::touch_heartbeat($first['id'], $now);
Participations::touch_heartbeat($second['id'], $now);
$a = $create($payload());
$b = $create($payload('group:2', -60000, 7200000));
schedule_check($a['contextId'] === 'group:1' && $b['contextId'] === 'group:2', 'Opaque group IDs must survive the API unchanged.');
schedule_check($a['status'] === 'scheduled' && $a['effectiveStatus'] === 'active', 'An automatically progressing active window must not stay labeled scheduled.');
schedule_check(Participations::activity_ids($first['id']) === array($a['id']), 'First-group observations reconcile only with that group.');
schedule_check(Participations::activity_ids($second['id']) === array($b['id']), 'Second-group observations remain separate.');
$list = Controller::index(new WP_REST_Request(array(), array('context_type' => 'group', 'context_id' => 'group:1')));
schedule_check($list instanceof WP_REST_Response && count($list->data) === 1 && $list->data[0]['id'] === $a['id'], 'The actual SQL list filters one group without leaking the other.');
schedule_check($list->data[0]['contextLabel'] === '첫째 모둠', 'Schedule rows show the current authorized group label.');
$all = Controller::index(new WP_REST_Request());
schedule_check(count($all->data) === 2, 'The all-context view includes both separately stored schedules.');
$changed = $change($a, array('name' => '첫째 모둠 수정', 'starts_at' => gmdate('c', intdiv($now - 180000, 1000)),
    'ends_at' => gmdate('c', intdiv($now + 1800000, 1000)), 'problem_ids' => array(123, 124, 123), 'weight_focus' => 4.5, 'weight_activity' => 0));
schedule_check($changed instanceof WP_REST_Response && $changed->data['name'] === '첫째 모둠 수정', 'The owning teacher can edit a group schedule.');
$storedA = Activities::find($a['id']);
$storedB = Activities::find($b['id']);
schedule_check($storedA['problem_ids'] === array(123, 124) && $storedA['weight_focus'] === 4.5 && $storedA['weight_activity'] === 0.0, 'Problem selection and scoring weights save with validation and deduplication.');
schedule_check($storedB['ends_at'] === str_replace(array('T', 'Z'), array(' ', ''), $b['endsAt']) && $storedB['problem_ids'] === array(123), 'Editing one group must not alter another group schedule.');

// The same instant is canonical UTC regardless of the request offset. Naive
// API callers retain the site's Asia/Seoul interpretation for compatibility.
$offset = $create(array_merge($payload(), array('starts_at' => '2026-10-24T09:30:00+09:00', 'ends_at' => '2026-10-24T10:30:00+09:00')));
$utc = $create(array_merge($payload(), array('starts_at' => '2026-10-24T00:30:00Z', 'ends_at' => '2026-10-24T01:30:00Z')));
$naive = $create(array_merge($payload(), array('starts_at' => '2026-10-24T09:30', 'ends_at' => '2026-10-24T10:30')));
schedule_check($offset['startsAt'] === '2026-10-24T00:30:00Z' && $offset['startsAt'] === $utc['startsAt'] && $utc['startsAt'] === $naive['startsAt'], 'Explicit offsets and legacy local input resolve to the same UTC instant.');
$midnight = $create(array_merge($payload(), array('starts_at' => '2026-10-24T00:15:00+09:00', 'ends_at' => '2026-10-24T00:45:00+09:00')));
schedule_check($midnight['startsAt'] === '2026-10-23T15:15:00Z', 'Timezone conversion correctly crosses a UTC day boundary.');
$dates = new ReflectionMethod(Controller::class, 'to_mysql_utc');
schedule_check($dates->invoke(null, '2028-02-29T09:00:00+09:00') === '2028-02-29 00:00:00', 'A real leap day is accepted.');
$GLOBALS['focus_test_timezone'] = 'America/New_York';
schedule_check($dates->invoke(null, '2026-10-24T09:00:00') === '2026-10-24 13:00:00', 'Legacy naive API dates use the configured site timezone rather than the PHP host timezone.');
schedule_check($dates->invoke(null, '2026-10-24T09:00:00Z') === '2026-10-24 09:00:00', 'Explicit client offsets remain authoritative when site and browser timezones differ.');
schedule_check($dates->invoke(null, '2026-03-08T02:30:00') === null, 'A nonexistent daylight-saving local time must not silently shift.');
$GLOBALS['focus_test_timezone'] = 'Asia/Seoul';
foreach (array('2026-02-29T09:00:00+09:00', '2026-04-31T09:00:00Z', 'tomorrow', '2026-10-24T24:00:00Z',
    '2026-10-24T10:60:00Z', '2026-10-24T10:00:60Z', '0000-01-01T10:00:00Z', '2026-10-24T10:00:00+99:00', '2026-10-24T10:00:00+14:30') as $invalid) {
    schedule_check($dates->invoke(null, $invalid) === null, 'Invalid or relative calendar values cannot silently roll over: ' . $invalid);
}
$fixed = array('status' => 'scheduled', 'starts_at' => '2026-10-24 00:00:00', 'ends_at' => '2026-10-24 01:00:00');
foreach (array('2026-10-23 23:59:59' => 'scheduled', '2026-10-24 00:00:00' => 'active',
    '2026-10-24 00:59:59' => 'active', '2026-10-24 01:00:00' => 'closed') as $instant => $expected) {
    schedule_check(Activities::effective_status($fixed, $instant) === $expected, 'Schedule status uses exact UTC start/end boundaries.');
}
$fixed['status'] = 'closed';
schedule_check(Activities::effective_status($fixed, '2026-10-23 23:59:59') === 'closed', 'An explicitly closed schedule stays closed.');

// Invalid edits leave the persisted schedule unchanged.
$targetPaths = array('/oj-addons/learning-materials/12', '/problems/123', '/problems/123/');
$planned = $create(array_merge($payload('group:1', 86400000, 90000000), array('target_pages' => $targetPaths)));
schedule_check(array_column($planned['targetPages'], 'key') === array('learning-materials:12', 'problem:123'), 'Targets are exact, canonical and deduplicated.');
schedule_check(Activities::find($planned['id'])['target_pages'] === $planned['targetPages'], 'Target selection survives a database round trip.');
schedule_error($change($planned, array('problem_ids' => array(456))), 400, 'A range edit cannot exclude an exact problem target.');
$newTargets = $change($planned, array('target_pages' => array('/oj-addons/oj-code-lab/lab')));
schedule_check($newTargets instanceof WP_REST_Response && $newTargets->data['targetPages'][0]['key'] === 'code-lab', 'A future schedule can change targets.');
schedule_error($change($a, array('target_pages' => $targetPaths)), 400, 'An active observation cannot retroactively change its targets.');
foreach (array('/wp-admin', '/login', '/problems/123?key=private', 'https://example.invalid/x') as $path) {
    schedule_error($change($planned, array('target_pages' => array($path))), 400, 'Only canonical learning pages are accepted.');
}
schedule_check(Activities::find($planned['id'])['target_pages'] === $newTargets->data['targetPages'], 'Invalid target writes preserve the old selection.');
$beforeInvalid = Activities::find($a['id']);
foreach (array(array('ends_at' => $beforeInvalid['starts_at']), array('starts_at' => 'tomorrow'), array('name' => ''),
    array('name' => array()), array('starts_at' => null), array('weight_focus' => -1), array('weight_activity' => 101),
    array('problem_ids' => array('123x')), array('problem_ids' => '123'), array('problem_ids' => array(0)),
    array('context_id' => 'group:2'), array('context_type' => 'class'), array('owner_user_id' => 2), array('status' => 'unknown')) as $invalid) {
    schedule_error($change($a, $invalid), 400, 'Invalid or cross-context schedule edits must fail.');
}
schedule_check(Activities::find($a['id']) === $beforeInvalid, 'Failed edits must not mutate the existing schedule.');
foreach (array(array('context_type' => 'contest'), array('context_id' => '../group:1'), array('context_id' => str_repeat('x', 161)),
    array('starts_at' => '2026-02-30T09:00:00Z'), array('starts_at' => array()), array('problem_ids' => array(-1))) as $invalid) {
    schedule_error(Controller::create(new WP_REST_Request(array_merge($payload(), $invalid))), 400, 'Invalid schedule creation is rejected before persistence.');
}
schedule_error(Controller::create(new WP_REST_Request($payload('group:99'))), 403, 'Unmanaged groups cannot receive a schedule.');
$GLOBALS['focus_test_user_id'] = 2;
schedule_error($change($a, array('name' => 'other teacher')), 404, 'Another teacher cannot edit a schedule they do not own.');
schedule_check(Controller::index(new WP_REST_Request())->data === array(), 'Another teacher cannot enumerate the owner schedules.');
$GLOBALS['focus_test_user_id'] = 1;
$gateway->allowed['group:1'] = false;
schedule_error($change($a, array('name' => 'revoked')), 403, 'Ownership alone does not bypass a revoked group role.');
schedule_error(Controller::index(new WP_REST_Request(array(), array('context_type' => 'group', 'context_id' => 'group:1'))), 403, 'A revoked group filter must fail closed.');
$visible = Controller::index(new WP_REST_Request())->data;
schedule_check(count($visible) === 1 && $visible[0]['contextId'] === 'group:2', 'Revoked group activities disappear from the aggregate owner list.');
$gateway->allowed['group:1'] = true;
$GLOBALS['focus_test_allowed'] = false;
schedule_error(Controller::can_manage(), 403, 'The REST feature permission remains mandatory.');
$GLOBALS['focus_test_allowed'] = true;

// Closing now seals the scoring window, and cannot be used to create a
// negative duration for a future schedule or to extend a past interval.
$future = $create($payload('group:1', 3600000, 7200000));
schedule_error($change($future, array('status' => 'closed')), 400, 'A future activity cannot be closed into a negative duration.');
$closed = $change($a, array('status' => 'closed'));
schedule_check($closed instanceof WP_REST_Response && $closed->data['status'] === 'closed' && $closed->data['effectiveStatus'] === 'closed', 'The teacher can close an active group schedule now.');
schedule_check(abs(Clock::mysql_to_ms(Activities::find($a['id'])['ends_at']) - Clock::now_ms()) < 2000, 'Early close uses the server UTC time.');
schedule_check(Activities::find($b['id'])['ends_at'] === $storedB['ends_at'], 'Early close cannot end another group schedule.');
schedule_error($change($a, array('status' => 'active')), 409, 'An explicitly closed schedule cannot be reopened.');
schedule_error($change($a, array('ends_at' => $payload()['ends_at'])), 409, 'An explicitly closed schedule cannot have its time changed.');
schedule_check($closed->data['canEditSchedule'] === false, 'The teacher UI receives an explicit immutable-schedule state after closing.');
$past = $create($payload('group:1', -7200000, -3600000));
$pastEnd = Activities::find($past['id'])['ends_at'];
$pastClose = $change($past, array('status' => 'closed'));
schedule_check($pastClose instanceof WP_REST_Response && Activities::find($past['id'])['ends_at'] === $pastEnd, 'Closing a naturally ended schedule does not extend its observation window.');
$filtered = Controller::index(new WP_REST_Request(array(), array('context_type' => 'group', 'context_id' => 'group:2', 'status' => 'active')));
schedule_check(count($filtered->data) === 1 && $filtered->data[0]['id'] === $b['id']
    && $filtered->data[0]['status'] === 'scheduled' && $filtered->data[0]['effectiveStatus'] === 'active',
    'Status filters use the effective time window rather than the stored scheduled flag.');
schedule_error(Controller::index(new WP_REST_Request(array(), array('context_type' => 'group'))), 400, 'An incomplete context filter is rejected.');

// A retained final snapshot must not be silently invalidated after its raw
// events have been deleted; a name-only change remains harmless.
$wpdb->query('INSERT INTO ' . Installer::scores_table() . ' (activity_id, user_id, raw_events_expired, finalized, total_active_seconds, total_hidden_seconds, focus_ratio, blur_count, avg_recovery_seconds, activity_window_ratio, score_focus, score_selfreg, score_activity, score_total, computed_at)'
    . ' VALUES (' . $b['id'] . ", 3, 1, 1, 60, 0, 100, 0, 0, 100, 8, 6, 6, 20, '2026-10-24 00:00:00')");
schedule_error($change($b, array('weight_focus' => 4)), 409, 'Archived scoring snapshots prohibit changes that require erased source records.');
$renamed = $change($b, array('name' => '보관된 모둠 활동'));
schedule_check($renamed instanceof WP_REST_Response && $renamed->data['name'] === '보관된 모둠 활동', 'An archived schedule may retain its snapshot while updating only its display name.');
schedule_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Installer::scores_table() . ' WHERE activity_id = ' . $b['id'] . ' AND raw_events_expired = 1') === 1, 'A display-name change preserves the archived final aggregate.');
schedule_check($renamed->data['canEditSchedule'] === false, 'The UI does not offer scoring-parameter edits for erased raw source.');

// 1.2.0: new schedules target groups (그룹) only. A class (수업) is a bundle of
// problems, never a cohort, so the server rejects it even if a client sends it.
$countBefore = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Installer::activities_table());
$classAttempt = Controller::create(new WP_REST_Request(array_merge($payload(), array('context_type' => 'class', 'context_id' => 'class:7'))));
schedule_error($classAttempt, 400, 'A class target is rejected on create even when the teacher manages that class.');
schedule_check($classAttempt->get_error_code() === 'focus_tracker_group_required' && str_contains($classAttempt->get_error_message(), '그룹을 선택'),
    'The class rejection explains in Korean that new schedules need a group.');
schedule_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Installer::activities_table()) === $countBefore, 'A rejected class target persists nothing.');
schedule_error($change($b, array('context_type' => 'class', 'context_id' => 'class:7')), 400, 'An existing group schedule cannot be moved onto a class.');
$picker = \FocusTracker\Rest\Controllers\Contexts_Controller::index(new WP_REST_Request())->data;
schedule_check($picker !== array() && array_unique(array_column($picker, 'type')) === array('group') && ! in_array(true, array_column($picker, 'legacy'), true),
    'The creation picker lists groups only.');
$filterContexts = \FocusTracker\Rest\Controllers\Contexts_Controller::index(new WP_REST_Request(array(), array('scope' => 'filter')))->data;
$legacyOption = array_values(array_filter($filterContexts, static fn (array $row): bool => $row['type'] === 'class'));
schedule_check(count($legacyOption) === 1 && $legacyOption[0]['id'] === 'class:7' && $legacyOption[0]['legacy'] === true,
    'The schedule filter still offers an older class target, flagged as legacy.');

// A schedule saved by an earlier release against a class keeps working: it
// is listed, labeled as an older class target, editable and reconciled
// against that class roster exactly as before. Nothing converts it.
$legacyStart = gmdate('Y-m-d H:i:s', intdiv($now - 60000, 1000));
$legacyEnd = gmdate('Y-m-d H:i:s', intdiv($now + 3600000, 1000));
$legacySession = Participations::find_or_create(array('activity_id' => null, 'user_id' => 5, 'problem_id' => 123, 'session_uid' => 'schedule-legacy', 'started_at_ms' => $now - 30000));
Participations::touch_heartbeat($legacySession['id'], $now);
$legacyId = Activities::create(array('name' => '이전 수업 일정', 'owner_user_id' => 1, 'context_type' => 'class', 'context_id' => 'class:7',
    'problem_ids' => array(123), 'starts_at' => $legacyStart, 'ends_at' => $legacyEnd, 'weight_focus' => 8.0, 'weight_selfreg' => 6.0, 'weight_activity' => 6.0));
$legacyList = Controller::index(new WP_REST_Request(array(), array('context_type' => 'class', 'context_id' => 'class:7')));
schedule_check($legacyList instanceof WP_REST_Response && count($legacyList->data) === 1 && $legacyList->data[0]['id'] === $legacyId
    && $legacyList->data[0]['contextType'] === 'class' && $legacyList->data[0]['legacyTarget'] === true && $legacyList->data[0]['contextLabel'] === '1교시 수업',
    'An older class-targeted schedule stays listed with its label and a legacy-target flag.');
$groupRows = array_values(array_filter(Controller::index(new WP_REST_Request())->data, static fn (array $row): bool => $row['contextType'] === 'group'));
schedule_check($groupRows !== array() && ! in_array(true, array_column($groupRows, 'legacyTarget'), true), 'Group schedules are never flagged as legacy targets.');
$legacyEdit = $change(array('id' => $legacyId), array('name' => '이전 수업 일정 수정', 'ends_at' => gmdate('c', intdiv($now + 1800000, 1000))));
schedule_check($legacyEdit instanceof WP_REST_Response && $legacyEdit->data['name'] === '이전 수업 일정 수정' && $legacyEdit->data['contextType'] === 'class',
    'The owner can still edit an older class-targeted schedule without it being converted.');
schedule_check(Activities::find($legacyId)['context_type'] === 'class' && Activities::find($legacyId)['context_id'] === 'class:7', 'The stored class target is never auto-converted.');
schedule_check(in_array($legacyId, Participations::activity_ids($legacySession['id']), true), 'The edited class schedule still reconciles against the class roster.');
$legacyDelete = Controller::delete(new WP_REST_Request(array(), array('id' => $legacyId, '_wpnonce' => 'focus-test-nonce')));
schedule_check($legacyDelete instanceof WP_REST_Response && $legacyDelete->data['deleted'] === true, 'An older class-targeted schedule can still be deleted (hidden) by its owner.');

// Reuse the closed first deployment, without a WordPress site or network.
$journal = static fn (array $body) => \FocusTracker\Rest\Controllers\Teacher_Journal_Controller::handle(new WP_REST_Request($body, ['id' => $a['id']]));
$call = static function (array $input) use ($journal) {
    $res = $journal($input);
    schedule_check($res instanceof WP_REST_Response, 'Journal ' . $input['action'] . ': ' . ($res instanceof WP_Error ? $res->message : 'ok'));
    return $res->data;
};
$group = $call(['action' => 'open']);
$settings = ['prepare' => true, 'sources' => ['actions'], 'direction' => 'actions'];
$group = $call(['action' => 'settings', 'settings' => $settings] + $group);
schedule_check((bool) wp_next_scheduled(\FocusTracker\Rest\Controllers\Teacher_Journal_Controller::JOB), 'Closing preparation has a scheduled server task.');
$events = \FocusTracker\Database\Event_Repository::class;
schedule_check($events::insert_batch($first['id'], [['type' => 'run', 'occurred_at' => $now - 45000]]) === 1, 'Persist a dated observation.');
function user_can($user, $cap): bool { return $user === 1 && current_user_can($cap); }
\FocusTracker\Rest\Controllers\Teacher_Journal_Controller::prepare($a['id']);
schedule_check(\FocusTracker\Database\Teacher_Journal::read($a['id'], 1)['revision'] === 1, 'Cron stored an actual unapproved draft before a teacher opened it.');
$note = $call(['action' => 'open', 'student' => 1]);
schedule_check($note['text'] === '관측된 동작: 실행 1회.' && !$note['approved'], 'Only observed selected facts in auto draft.');
schedule_check($call(['action' => 'open', 'student' => 2])['revision'] === 0, 'No evidence means no draft.');
schedule_error($journal(['action' => 'include', 'student' => 1] + $note), 409, 'Inclusion requires earlier approval.');
$note = $call(['action' => 'save', 'student' => 1, 'text' => '교사 전용 확인 문장'] + $note);
$note = $call(['action' => 'approve', 'student' => 1] + $note);
schedule_check(!$note['included'], 'Approval alone never includes a note.');
$note = $call(['action' => 'include', 'student' => 1] + $note);
$draft = $call(['action' => 'draft']);
$group = $call(['action' => 'save', 'text' => $draft['draft']] + $group);
schedule_error($journal(['action' => 'save', 'text' => 'stale', 'revision' => 0, 'scope' => $group['scope']]), 409, 'Concurrent edit rejected.');
schedule_check(str_contains($call(['action' => 'download'])['download'], '교사 전용 확인 문장'), 'Server download projects included notes.');
$status = \FocusTracker\Rest\Controllers\Scores_Controller::activity_scores(new WP_REST_Request([], ['id'=>$a['id']]));
schedule_check($status instanceof WP_REST_Response && count($status->data['rows']) === 2, 'Observation status uses the authorized roster.');
schedule_check(array_keys($status->data) === ['activity','rows'] && !array_diff(array_keys($status->data['activity']), ['id','name','status','weightFocus','weightSelfreg','weightActivity']), 'No journal or teacher-only fields in the status envelope or activity.');
$allowedFields = explode(' ', 'userId displayName totalActiveSeconds totalHiddenSeconds focusRatio blurCount avgRecoverySeconds activityWindowRatio scoreFocus scoreSelfreg scoreActivity activityEligible scoreTotal scoreEligible needsReview dataStatus finalized hasDeliveryGaps hasObservationGaps abandonedWithoutReturn');
foreach ($status->data['rows'] as $row) { schedule_check(!array_diff(array_keys($row), $allowedFields), 'Status rows only contain roster and observational metrics.'); }
schedule_check(!str_contains(json_encode($status->data, JSON_UNESCAPED_UNICODE), '교사 전용 확인 문장'), 'Approved and included private text stays out of status.');
$draftScope = ['revision'=>'','name'=>'두 문제 관찰','problem_ids'=>[123,124],'target_pages'=>['/problems/123','/oj-addons/learning-materials/12'],'weight_activity'=>0];
$saveDesign = static fn(array $data) => Controller::save_design(new WP_REST_Request($data));
$draft = $saveDesign($draftScope + ['context_id'=>'group:1','student'=>2])->data['design'];
schedule_check($draft['version'] === 1 && !isset($draft['scope']['context_id'], $draft['scope']['student']) && Controller::read_design()->data['design']['revision'] === $draft['revision'], 'Durable teacher design excludes group and student fields.');
schedule_error($saveDesign($draftScope), 409, 'A stale editor cannot overwrite the working copy.');
schedule_error($saveDesign(array_merge($draftScope, ['target_pages'=>['/problems/125']])), 400, 'A target outside the problem scope cannot pass review.');
$deploy = ['design_revision'=>$draft['revision'],'context_type'=>'group','context_id'=>'group:2','starts_at'=>gmdate('c',time()+60),'ends_at'=>gmdate('c',time()+3600)];
$preview = static fn($id) => \FocusTracker\Rest\Controllers\Contexts_Controller::index(new WP_REST_Request([],['scope'=>'review','context_id'=>$id]));
schedule_check($preview('group:2')->data === ['learnerCount'=>count($gateway->rosters['group:2'])], 'Review exposes only an authorized count, never roster identities.');
schedule_error($preview('group:999'),403,'Another group cannot be previewed.');
$frozen = $create($deploy + ['name'=>'ignored','weight_activity'=>91]);
schedule_check($create($deploy)['id'] === $frozen['id'], 'A repeated confirmation for the same revision, group and window reuses the deployment.');
schedule_check($frozen['designVersion'] === 1, 'Deployed version is stored.');
schedule_error($change($frozen,['weight_focus'=>99]),409,'Direct edits cannot change deployed observation criteria.');
schedule_check($change($frozen,['ends_at'=>gmdate('c',time()+3700)]) instanceof WP_REST_Response,'Frozen designs retain schedule management.');
schedule_check($frozen['contextId'] === 'group:2' && $frozen['name'] === $draft['scope']['name'] && $frozen['weightActivity'] == 0 && count($frozen['targetPages']) === 2, 'Deployment copies the reviewed scope, not spoofed scope fields.');
$nextDraft = $saveDesign(array_merge($draftScope, ['revision'=>$draft['revision'],'name'=>'다음 관찰','target_pages'=>[]]))->data['design'];
schedule_check($nextDraft['version'] === 2 && count(Activities::find($frozen['id'])['target_pages']) === 2, 'Changing the working copy leaves the deployed targets intact.');
schedule_error(Controller::create(new WP_REST_Request($deploy)),409,'Superseded review cannot deploy.');
schedule_error(Controller::create(new WP_REST_Request(array_merge($deploy,['design_revision'=>$nextDraft['revision'],'context_id'=>'group:999']))),403,'Deployment reauthorizes the selected group.');
$GLOBALS['focus_test_user_id'] = 3;
schedule_check(Controller::read_design()->data['design'] === null,'Another teacher does not receive the working copy.');
$GLOBALS['focus_test_allowed'] = false;
schedule_error(Controller::read_design(),403,'Learners cannot read teacher drafts.');
unset($GLOBALS['focus_test_allowed'], $GLOBALS['focus_test_user_id']);
$settings['sources'] = [];
$group = $call(['action' => 'settings', 'settings' => $settings] + $group);
schedule_check($group['included'] !== [] && $call(['action' => 'open', 'student' => 1])['text'] === $note['text'], 'New settings do not overwrite an approved note.');
$events::insert_batch($first['id'], [['type' => 'submit', 'occurred_at' => $now - 44000]]);
schedule_check(!str_contains($call(['action' => 'download'])['download'], '교사 전용 확인 문장'), 'Changed underlying evidence is excluded on download without opening the student.');
$stale = $call(['action' => 'open', 'student' => 1]);
schedule_check($stale['stale'] && !$stale['approved'] && !$stale['included'], 'Invalidation is durable.');
schedule_error($journal(['action' => 'open', 'student' => 3]), 403, 'Other group denied.');
$gateway->allowed['group:1'] = false;
schedule_error($journal(['action' => 'download']), 403, 'Access revoked after save.');
$gateway->allowed['group:1'] = true;
$GLOBALS['focus_test_allowed'] = false;
schedule_error($journal(['action' => 'open']), 403, 'No teacher capability, no private record.');
unset($GLOBALS['focus_test_allowed']);
$gateway->rosters['group:1'] = [2];
schedule_error($journal(['action' => 'download']), 409, 'A changed roster cannot download prior group free text.');
schedule_check(\FocusTracker\Privacy\Personal_Data::erase_user(1) && !\FocusTracker\Database\Teacher_Journal::read($a['id'], 0)['revision'], 'Erasure removes bound private records.');
fwrite(STDOUT, "Activity schedules: {$checks} SQL-backed checks passed\n");
