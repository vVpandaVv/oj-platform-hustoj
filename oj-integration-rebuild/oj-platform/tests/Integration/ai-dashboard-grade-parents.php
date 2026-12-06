<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardGradeParents as Parents;

require dirname(__DIR__, 2) . '/modules/Migration/Infrastructure/WordPress/AiDashboardGradeParents.php';

final class GradeParentResult extends mysqli_result
{
    public function __construct(private array $rows) {}
    public function fetch_all(int $mode = MYSQLI_NUM): array { return $this->rows; }
}

// No student data or running database needed. Only two identity columns may be read.
$db = new class extends mysqli {
    public array $calls = [];
    public array $parents = [];
    public function __construct() {}
    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        if (!preg_match('/^SELECT id, public_id FROM `(oj_ai_(?:worksheet_evaluations|submission_evaluations|evaluation_runs))` FORCE INDEX \(PRIMARY\) WHERE id IN \((CAST\(\? AS UNSIGNED\)(?:,CAST\(\? AS UNSIGNED\))*)\) ORDER BY id( LOCK IN SHARE MODE)?$/D', $query, $m)
            || !$params || count($params) > 200 || count($params) !== substr_count($m[2], '?') || count(array_unique($params)) !== count($params)) {
            throw new LogicException('Unexpected parent query');
        }
        $this->calls[] = [$m[1], $params, isset($m[3])];
        $rows = [];
        foreach ($params as $id) {
            if (isset($this->parents[$m[1]][$id])) { $rows[] = [$id, $this->parents[$m[1]][$id]]; }
        }
        return new GradeParentResult($rows);
    }
};
$check = static function (bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } };
$denied = static function (callable $operation, string $message) use ($check): void {
    try { $operation(); } catch (DomainException $e) { $check(str_contains($e->getMessage(), $message), 'Wrong refusal'); return; }
    throw new RuntimeException('Restore unexpectedly allowed');
};
$key = static fn (string $table): string => 'oj-ai-dashboard:oj_ai_' . $table;
$row = static fn (?string ...$values): array => array_map(static fn ($v) => $v === null ? null : base64_encode($v), $values);
$pid = static fn (string $n): string => str_pad($n, 26, '0', STR_PAD_LEFT);
$saved = [];
foreach (array_keys(Parents::REFERENCES + Parents::GRADE_LINKS) as $table) {
    $columns = (Parents::REFERENCES[$table] ?? []) + (Parents::GRADE_LINKS[$table] ?? []);
    $saved["oj-ai-dashboard:$table"] = ['schema'=>'same-schema', 'binding'=>'same-pin', 'pk'=>['id'],
        'columns'=>['id', ...array_keys($columns), 'example_text'], 'rows'=>[]];
}
$wk = $key('worksheet_evaluation_results');
$item = $key('worksheet_evaluation_items');
$sub = $key('student_note_revisions');
$we = 'oj_ai_worksheet_evaluations';
$se = 'oj_ai_submission_evaluations';
$er = 'oj_ai_evaluation_runs';
$max = '18446744073709551615';
$saved[$wk]['rows'] = [$row('1', '960', '961', 'unchanged'), $row('2', '11', $max, 'unchanged result')];
$saved[$item]['rows'] = [$row('3', '2', 'edited item')];
$saved[$sub]['rows'] = [$row('4', '12', null, null, 'restored note'), $row('5', '12', null, '4', 'later note')];
$live = $saved;
$live[$item]['rows'][0] = $row('3', '2', 'old item');
$live[$sub]['rows'] = [];
$live[$wk]['rows'][] = $row('6', '962', '963', 'target only');
$db->parents = [$we=>[960=>$pid('1'), 11=>$pid('2')], $er=>[961=>$pid('3'), $max=>$pid('4')], $se=>[12=>$pid('5')]];
$proof = Parents::capture($db, $saved);
$check(count($db->calls) === 3 && array_sum(array_map('count', $proof['anchors'])) === 5, 'Export must capture all distinct referenced parents');
$check($proof['anchors'][$er]['id:'.$max] === hash('sha256', implode("\0", ['oj-ai-grade-parent-v1', $er, $max, $pid('4')])), 'Unsigned ID or domain mismatch');
foreach (array_merge(...array_values(array_map('array_values', $db->parents))) as $publicId) {
    $check(!str_contains(json_encode($proof, JSON_THROW_ON_ERROR), $publicId), 'Raw parent identity escaped');
}
$db->calls = [];
$run = static function (bool $apply) use ($db, &$saved, &$live, &$proof): void { Parents::assertRestorable($db, $saved, $live, $apply, $proof); };
Parents::assertRestorable($db, $saved, $saved, false, $proof);
$check(!$db->calls, 'Unchanged rows queried parents');
$run(false);
$check(count($db->calls) === 3 && array_column($db->calls, 2) === [false, false, false], 'Preview needs one unlocked batch per parent');
$check(array_column($db->calls, 1, 0) === [$er=>[$max], $se=>['12'], $we=>['11']], 'Only changed rows and their ancestors may cause a probe');
$run(true);
$check(array_column(array_slice($db->calls, 3), 2) === [true, true, true], 'Apply must recheck and share-lock parents');
echo "Verified changed item via unchanged result, two missing notes via one parent; unrelated parents not probed.\n";
foreach ([[$er, $max], [$se, '12'], [$we, '11']] as [$table, $id]) {
    $original = $db->parents[$table][$id];
    $run(false);
    $db->parents[$table][$id] = $pid('999');
    $denied(fn () => $run(true), '오프라인 복구');
    $denied(fn () => $run(false), '오프라인 복구');
    $db->parents[$table][$id] = $original;
}
unset($db->parents[$se][12]);
$denied(fn () => $run(true), '오프라인 복구');
$denied(fn () => $run(false), '오프라인 복구');
$denied(fn () => Parents::capture($db, $saved), '오프라인 복구');
$db->parents[$se][12] = 'not a public id';
$denied(fn () => Parents::capture($db, $saved), '오프라인 복구');
$db->parents[$se][12] = $pid('5');
$originalProof = $proof;
foreach ([null, ['version'=>2, 'anchors'=>[]], ['version'=>1, 'anchors'=>[]]] as $invalid) {
    $proof = $invalid;
    $denied(fn () => $run(false), '식별 증명');
}
$proof = $originalProof;
echo "All three numeric IDs reused: preview/apply refused. Missing, invalid and unproven identities refused.\n";

$live[$wk]['binding'] = 'other-site';
$db->calls = [];
$denied(fn () => $run(false), '설치');
$check(!$db->calls, 'Wrong binding must not probe parents');
$live[$wk]['binding'] = 'same-pin';
foreach ([null, 'not-base64!', base64_encode('0'), base64_encode('18446744073709551616')] as $invalid) {
    $saved[$wk]['rows'][1][1] = $invalid;
    $denied(fn () => $run(false), '참조 ID');
}
$check(!$db->calls, 'Invalid ID must not reach SQL');

$saved = $live = array_map(static fn ($part) => array_replace($part, ['rows'=>[]]), $saved);
$expected = array_map('strval', range(1, 201));
$db->parents[$se] = array_combine($expected, array_map($pid, $expected));
$saved[$sub]['rows'] = array_map(fn ($id) => $row($id, $id, null, null, 'note'), $expected);
$proof = Parents::capture($db, $saved);
$run(false);
$check(array_map(static fn ($call) => count($call[1]), $db->calls) === [200, 1, 200, 1], 'Expected bounded batches on export and restore');
echo "201 distinct parents: export and preview each issue two indexed identity reads (200 + 1).\n";
