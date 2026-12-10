<?php
declare(strict_types=1);

// Invoked by the release replay driver in two isolated PHP processes. Use synthetic
// records throughout. No WordPress credentials, network calls or live students.
namespace OJ\EssayInterview {
    function time(): int { return (int) ($GLOBALS['replayNow'] ?? \time()); }
}
namespace {
use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
use OJ\EssayInterview\{Core\Plugin, Store};

const OJEI_RECOVERY_FIXTURE_ONLY = true;
require __DIR__ . '/engine-recovery.php';
[$script, $phase, $scratch] = $argv;
if (!in_array($phase, ['before','after'], true)) { throw new RuntimeException('Select the before or after fixture'); }
$replayNow = time();
$runtime = new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public array $reply = [], $calls = [];
    public function assessmentWorkflow(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 { return $GLOBALS['essayPublicationGateway']; }
    public function contexts(): ?object { return null; }
    public function snapshot(?string $task = null): self { return $this; }
    public function status(): string { return 'accepted'; }
    public function isAvailable(): bool { return true; }
    public function aiTasks(): self { return $this; }
    public function isSuccessful(): bool { return true; }
    public function output(): array { return $this->reply; }
    public function execute(AddonAiTaskRequestV1 $request): self {
        $input = $request->input(); $mode = $input['mode'];
        $this->calls[] = $mode;
        $GLOBALS['replayNow'] += 4; // Accountable student time must exclude these provider waits.
        if ($mode === 'socratic_question') {
            $seq = 1 + count(array_filter($input['transcript'], static fn($m) => $m['role'] === 'assistant'));
            $this->reply = ['criterion'=>1,'question'=>"이 상황에서 {$seq}번째 판단을 어떻게 설명하겠어요?",'purpose'=>'clarify','gap'=>'판단 과정'];
        } elseif ($mode === 'socratic_question_review') {
            $this->reply = ['safe'=>true,'grounded'=>true,'neutral'=>true];
        } elseif (in_array($mode, ['socratic_observe','socratic_verify'], true)) {
            $answers = array_values(array_filter($input['transcript'], static fn($m) => $m['role'] === 'student'));
            $count = count($answers);
            $evidence = [];
            if ($count >= 4) {
                $evidence[] = $GLOBALS['phase'] === 'before'
                    ? ['answer'=>4,'quote'=>$count === 5 ? '결과를 해석하고 오류를</em> 확인합니다.' : '결과를 해석하고 오류를 확인합니다.']
                    : ['answer'=>4,'segment'=>1];
            }
            $max = max(array_column($input['criteria'][0]['levels'], 'score'));
            $this->reply = ['items'=>[['criterion'=>1,'state'=>$count >= 6 ? 'scored' : 'insufficient',
                'score'=>$count >= 6 ? $max : null,'origin'=>$evidence ? 'student' : 'absent',
                'settled'=>$count >= 6,'evidence'=>$evidence,'boundaryEvidence'=>[],
                'gap'=>'다음 판단을 확인한다.','reason'=>'학생의 직접 수행을 확인한다.']]];
        } else {
            throw new RuntimeException("Unexpected fixture request: {$mode}");
        }
        return $this;
    }
};
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$runtime);
$id = recoveryAssignment();
$plan = json_decode($wpdb->get_var("SELECT blueprint FROM wp_oj_essay_assignments WHERE id={$id}"),true);
$plan['pacing'] = ['kind'=>'topic_time','version'=>1,'reviewPercent'=>10];
$wpdb->update('wp_oj_essay_assignments',['blueprint'=>wp_json_encode($plan)],['id'=>$id]);

if ($phase === 'before') {
    $state = Store::advance($id,6,0,null,1);
    $answers = ['확인할 조건이 있어요.','프로그램을 관리해요.','아직 모르겠어요.','결과를 해석하고 오류를 확인합니다.','다른 시간에도 함께 작업할 수 있어요.'];
    foreach ($answers as $i => $answer) {
        recoveredCheck(!is_wp_error($state) && $state['turn'] === $i+1 && $state['status'] === 'active','Each legacy question was actually issued');
        $replayNow += 7;
        $state = Store::advance($id,6,$i+1,$answer,1);
    }
    $row = Store::row($id,6);
    $pending = json_decode($row['question_bases'],true)['_pending']['engine'];
    recoveredCheck(is_wp_error($state) && $row['status'] === 'pending' && $pending['public']['state'] === 'recoverable'
        && $pending['diagnostic']['stage'] === 'grade.evidence' && $pending['diagnostic']['operation'] === 'socratic.observe'
        && $row['grade'] === null, 'The archived engine rejects the inserted closing tag with the original failure diagnostic');
    $columns = ['attempt','status','turn','transcript','question_bases','ledger','started_at','deadline_at','last_question_at'];
    $fields = array_intersect_key($row,array_fill_keys($columns,true));
    $bases = json_decode($fields['question_bases'],true);
    // The SQLite harness defines a test version. Reproduce a real pre-upgrade checkpoint header.
    $bases['_pending']['version'] = '2.16.10';
    $fields['question_bases'] = wp_json_encode($bases,JSON_UNESCAPED_UNICODE);
    file_put_contents($scratch, json_encode(['now'=>$replayNow,'fields'=>$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    echo "Old package: five answers saved once, grade.evidence on the first reader, no grade.\n";
} else {
    $old = json_decode(file_get_contents($scratch),true,flags:JSON_THROW_ON_ERROR);
    $replayNow = $old['now'] + 63; // No student was answering during the outage.
    $wpdb->update('wp_oj_essay_sessions',$old['fields'],['assignment_id'=>$id,'student_id'=>6]);
    $state = Store::advance($id,6,0,null,1);
    $new = Store::row($id,6);
    recoveredCheck(!is_wp_error($state) && $state['status'] === 'active' && $state['turn'] === 6
        && $new['deadline_at'] === $old['fields']['deadline_at'] && $new['grade'] === null,'Resume same turn and hard deadline without resubmission');
    $before = json_decode($old['fields']['transcript'],true);
    $after = json_decode($new['transcript'],true);
    recoveredCheck(count($before) === 10 && count($after) === 11 && array_slice($after,0,10) === $before
        && (int)$new['attempt'] === 1, 'All five original question/answer pairs, including their timestamps, survive the upgrade byte for byte in the transcript fields');
    $ledger = json_decode($new['ledger'],true);
    recoveredCheck($ledger['criteria']['c1']['evidenceQuotes'] === [['answer'=>4,'quote'=>'결과를 해석하고 오류를 확인합니다.']],
        'Both model readers used the server-owned source text');
    recoveredCheck($ledger['pacing']['spentSeconds']['c1'] === 35,'Only five seven-second answer intervals accrue');
    $replayNow += 7;
    $graded = Store::advance($id,6,6,'자료를 확인하고 조치를 결정해요.',1);
    $final = Store::row($id,6);
    recoveredCheck(!is_wp_error($graded) && $graded['status'] === 'graded' && json_decode($final['grade'],true)['total'] === 10
        && $final['teacher_grade'] === null && $final['published_grade'] === null,'A supported rubric level is proposed without teacher approval or publication');
    echo "New package: sixth question, 35 seconds of student time, five intact answers, unchanged deadline, final rubric 10/10, unpublished.\n";
}
}
