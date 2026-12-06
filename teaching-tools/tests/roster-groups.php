<?php
declare(strict_types=1);

// 1.3.0: rosters, live sessions and auto-join targets use groups (그룹) only.
// A 수업 (platform class) is a bundle of problems, not a cohort of students.
// Sessions created earlier against a class keep refreshing their roster.
// php tests/roster-groups.php

namespace {
    use CodingPanda\OjPlatform\AddonApi\V1 as Api;
    use TeachingTools\Addon\Seating\Runtime_Bridge;
    use TeachingTools\Rest\Controllers\Roster_Controller as Roster;

    spl_autoload_register(static function (string $class): void {
        $prefix = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1/' . substr($class, strlen($prefix)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });

    final class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public array $data = array()) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
    }
    final class WP_REST_Request implements ArrayAccess {
        public function __construct(private array $params = array()) {}
        public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
        public function offsetExists(mixed $offset): bool { return isset($this->params[$offset]); }
        public function offsetGet(mixed $offset): mixed { return $this->params[$offset] ?? null; }
        public function offsetSet(mixed $offset, mixed $value): void { $this->params[$offset] = $value; }
        public function offsetUnset(mixed $offset): void { unset($this->params[$offset]); }
    }
    function __(string $text, string $domain = ''): string { return $text; }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function get_current_user_id(): int { return 1; }
    function rest_ensure_response(mixed $value): mixed { return $value; }
    function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }

    require_once dirname(__DIR__) . '/src/Addon/Seating/Runtime_Bridge.php';
    require_once dirname(__DIR__) . '/src/Rest/Controllers/Roster_Controller.php';

    $checks = 0;
    function check(bool $ok, string $message): void { global $checks; ++$checks; if (! $ok) { throw new RuntimeException($message); } }

    $gateway = new class implements Api\AddonAssignmentRosterGatewayV1 {
        public array $queriedTypes = array();
        public array $rosterTypes = array();
        public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $query): Api\AddonContextPageV1 {
            $this->queriedTypes[] = $query->types();
            // Simulates a platform that answers with both kinds regardless of the filter.
            $items = array(
                new Api\AddonContextSummaryV1('class', 'class:7', '1교시 수업', 'active', 'rev-class'),
                new Api\AddonContextSummaryV1('group', 'group:3', '3반', 'active', 'rev-group'),
            );
            return new Api\AddonContextPageV1(true, $items, '', null);
        }
        public function authorize(Api\AddonContextAccessRequestV1 $request): Api\AddonContextAccessDecisionV1 { throw new LogicException('unused'); }
        public function snapshot(Api\AddonContextSnapshotRequestV1 $request): Api\AddonContextSnapshotResultV1 { throw new LogicException('unused'); }
        public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $query): Api\AddonAssignmentLearnerPageV1 {
            $this->rosterTypes[] = $query->contextType();
            $ids = $query->contextType() === 'class' ? array(11) : array(21, 22);
            return new Api\AddonAssignmentLearnerPageV1(true, array_map(static fn (int $id): Api\AddonAssignmentLearnerV1 => new Api\AddonAssignmentLearnerV1($id, 'm1', '학생 ' . $id, ''), $ids), '', 'roster-1', null);
        }
    };
    Runtime_Bridge::reset(new class ($gateway) implements Api\AddonRuntimeContextV1 {
        public function __construct(private Api\AddonContextGatewayV1 $gateway) {}
        public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
        public function contexts(): Api\AddonContextGatewayV1 { return $this->gateway; }
        public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
    });

    // Picker list: asks the platform for groups only and drops anything else.
    $list = Roster::list_contexts(new WP_REST_Request());
    check($gateway->queriedTypes === array(array('group')), 'The picker asks the platform for groups only.');
    check(count($list['items']) === 1 && $list['items'][0]['type'] === 'group' && $list['items'][0]['id'] === 'group:3', 'The picker never offers a class (수업).');

    // New roster loads accept groups and reject classes with a Korean message.
    $groupRoster = Roster::get_roster(new WP_REST_Request(array('type' => 'group', 'id' => 'group:3', 'revision' => 'rev-group')));
    check(! is_wp_error($groupRoster) && array_column($groupRoster['students'], 'id') === array(21, 22), 'A group roster loads.');
    $classRoster = Roster::get_roster(new WP_REST_Request(array('type' => 'class', 'id' => 'class:7', 'revision' => 'rev-class')));
    check(is_wp_error($classRoster) && $classRoster->code === 'teaching_tools_group_required' && $classRoster->data['status'] === 400
        && str_contains($classRoster->message, '그룹'), 'A class roster load is rejected with a Korean group-required message.');
    check($gateway->rosterTypes === array('group'), 'A rejected class roster never reaches the platform.');

    // Sessions created earlier against a class keep refreshing their roster
    // through the same server paths (roster-refresh), unchanged.
    $latest = Roster::latest_context('class', 'class:7', 1);
    check(! is_wp_error($latest) && $latest['revision'] === 'rev-class', 'A legacy class session can still resolve its current class revision.');
    $legacy = Roster::students_for_context('class', 'class:7', $latest['revision'], 1);
    check(! is_wp_error($legacy) && array_column($legacy, 'id') === array(11), 'A legacy class session still refreshes its class roster.');

    fwrite(STDOUT, "Roster groups: {$checks} checks passed (group-only picker and roster loads, legacy class session refresh).\n");
}
