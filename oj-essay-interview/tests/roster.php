<?php
declare(strict_types=1);

namespace OJ\EssayInterview\Core {
    final class Plugin {
        public static function runtime(): object { return $GLOBALS['runtime']; }
    }
}

namespace {
    use CodingPanda\OjPlatform\AddonApi\V1 as Api;
    use OJ\EssayInterview\Roster;

    spl_autoload_register(static function (string $class): void {
        $prefix = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
        if (str_starts_with($class, $prefix)) {
            require dirname(__DIR__, 2) . '/oj-platform-judge0/src/AddonApi/V1/'
                . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    });
    require dirname(__DIR__) . '/src/Roster.php';
    function check(bool $good, string $why): void {
        if (!$good) { throw new LogicException($why); }
    }
    function get_users(array $query): array {
        $rows = array_filter($GLOBALS['accounts'], static fn ($user) =>
            $query['search'] === '*candidate*' || $query['search'] === '*' . $user->user_login . '*');
        return array_slice($rows, $query['offset'], $query['number']);
    }

    $gateway = new class implements Api\AddonAssignmentRosterGatewayV1 {
        public int $bulkPages = 0;
        public bool $failedContext = true;
        public bool $membership = true;
        public bool $rosterDown = false;
        public function contexts(): self { return $this; }
        public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q): Api\AddonAssignmentLearnerPageV1 {
            ++$this->bulkPages;
            if ($this->rosterDown) {
                return new Api\AddonAssignmentLearnerPageV1(false, [], '', null,
                    new Api\AddonApiProblemV1('addon_context_unavailable', '명단 조회 장애', 'roster-test', true));
            }
            return new Api\AddonAssignmentLearnerPageV1(true,$this->membership ? [new Api\AddonAssignmentLearnerV1(107,'m1')] : [],'', 'r1',null);
        }
        public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $query): Api\AddonContextPageV1 {
            check($query->actorUserId() === 17, 'Actor is bound to the teacher');
            $first = $query->cursor() === '';
            return new Api\AddonContextPageV1(true, $first ? [
                new Api\AddonContextSummaryV1('class', 'class:1', '중지된 수업', 'inactive', 'v1'),
                new Api\AddonContextSummaryV1('class', 'class:2', '학급', 'active', 'v2'),
            ] : [new Api\AddonContextSummaryV1('group', 'group:3', '연습 그룹', 'active', 'v3')],
                $first ? 'next' : '', null);
        }
        public function authorize(Api\AddonContextAccessRequestV1 $request): Api\AddonContextAccessDecisionV1 {
            $learner = $request->learnerUserId();
            if ($learner === null) {
                $allow=$request->actorUserId()===17 && $request->operation()==='assign' && $request->contextId()==='group:3';
                return new Api\AddonContextAccessDecisionV1($allow,$allow?'':'addon_context_denied',
                    $allow?new Api\AddonContextSnapshotV1('group','group:3','연습 그룹','active','v3','owner'):null,'bulk-test');
            }
            check($learner !== null && $request->operation() === 'assign' && $request->actorUserId() === 17,
                'Every decision must authorize assignment to this specific learner');
            $id = $request->contextId();
            check($id !== 'class:1' && $request->expectedRevision() === ($id === 'class:2' ? 'v2' : 'v3'),
                'An active context and its current revision are required');
            $allowed = $this->membership && $id === 'group:3' && $learner === 107;
            $code = $id === 'class:2' && $this->failedContext ? 'addon_context_unavailable' : 'addon_context_denied';
            $snapshot = $allowed ? new Api\AddonContextSnapshotV1('group', $id, '연습 그룹', 'active', 'v3', 'owner') : null;
            return new Api\AddonContextAccessDecisionV1($allowed, $allowed ? '' : $code, $snapshot, 'roster-test');
        }
        public function snapshot(Api\AddonContextSnapshotRequestV1 $request): Api\AddonContextSnapshotResultV1 {
            throw new LogicException('Unexpected snapshot');
        }
    };
    $GLOBALS['runtime'] = $gateway;
    $GLOBALS['accounts'] = array_map(static fn ($id) => (object) [
        'ID' => $id, 'user_login' => 'candidate' . $id, 'display_name' => '학생' . $id,
    ], range(1, 107));
    check(Roster::search(17, 'candidate') === [['login'=>'candidate107', 'name'=>'학생107']],
        'An eligible learner on a later candidate and context page is found despite another failing class');
    check(Roster::allowsAll(17, [107]), 'Verified membership is sufficient on any one managed context');
    check(Roster::allowsAll(17, ['107', '107', 107]), 'Canonical wpdb string IDs retain the same SDK authorization and deduplicate');
    foreach ([['0'], [0], [-1], ['-1'], ['01'], ['107x'], [' 107'], [false], [107.0], [(string) PHP_INT_MAX . '0']] as $invalid) {
        check(!Roster::allowsAll(17, $invalid), 'Malformed, zero, negative or overflowing learner IDs fail closed');
    }
    try {
        Roster::allowsAll(17, [107, 32]);
        throw new LogicException('An unverified recipient was accepted');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), '명단'), 'Unknown membership must fail closed');
    }
    $gateway->failedContext = false;
    check(!Roster::allowsAll(17, ['32']), 'Canonical string ID cannot bypass another learner scope');
    check(!Roster::allowsAll(17, [107, 32]), 'Outside learner blocks the entire assignment');
    check(!Roster::search(17, 'candidate32'), 'Teacher cannot search outside the active roster');
    $gateway->membership = false;
    check(!Roster::allowsAll(17, [107]), 'Creation rechecks membership even after a successful search');
    check(!Roster::allowsAll(17, ['107']), 'Canonical string ID still rechecks revoked membership');
    $gateway->membership = true;
    $targets=$members=[];
    foreach (range(1,40) as $id) {
        $targets[]=['id'=>$id,'context_type'=>$id===40?'individual':'group','context_id'=>'group:3'];
        $members[$id]=[$id===39?99:107];
    }
    $allowed=Roster::readableTargets(17,$targets,$members);
    check(count($allowed)===39 && isset($allowed[40]) && !isset($allowed[39]) && $gateway->bulkPages===1,'40 targets reuse one verified group roster; foreign student denies entire target');
    $gateway->membership=false;
    check(!Roster::readableTargets(17,$targets,$members),'Revocation hides counts on next read');
    check(!Roster::readableTargets(17,$targets,$members,true),'Current-scope reads retain revoked membership denial');
    $gateway->membership=true;
    $gateway->rosterDown=true;
    check(!Roster::readableTargets(17,$targets,$members),'Legacy count projection still omits unavailable targets');
    try {
        Roster::readableTargets(17,$targets,$members,true);
        throw new LogicException('Unavailable SDK roster became a partial successful current list');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), '명단'), 'Current-scope roster outage fails closed');
    }
    echo "Learner-scoped search, pagination and assignment authorization OK\n";
}
