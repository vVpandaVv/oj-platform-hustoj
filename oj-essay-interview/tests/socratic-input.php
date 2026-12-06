<?php
declare(strict_types=1);

require __DIR__ . '/input.php';

use OJ\EssayInterview\AssignmentInput;

$checks = 0;
$verify = static function (bool $condition, string $label) use (&$checks): void {
    check($condition, $label);
    $checks++;
};
$source = [['label'=>'참여 격차 판단', 'goal'=>'사례의 원인과 참여 대안을 근거와 연결한다.', 'standardCodes'=>['9정05-01'],
    'levels'=>[['score'=>2,'description'=>'관련 요소를 일부 구별한다.','achievementLevel'=>'기초 수행'],
               ['score'=>6,'description'=>'원인과 대안을 근거와 연결한다.','achievementLevel'=>'충분한 수행']],
    'unobservedScore'=>2]];
$rubric = AssignmentInput::rubric($source);
$standards = [['code'=>'9정05-01','text'=>'디지털 사회의 특성과 변화를 탐구한다.']];
$plan = ['kind'=>'socratic','version'=>1,'criteria'=>[['evidence'=>'원인과 대안의 연결 근거를 확인한다.',
    'publicContext'=>'학급 작품을 온라인에 전시한다. 휴대전화가 없는 학생도 있다.']]];
$verify(!is_wp_error($rubric) && $rubric[0]['standardCodes'] === ['9정05-01'], 'criterion-to-standard link survives normalization');
$verify($rubric[0]['levels'][1]['achievementLevel'] === '충분한 수행', 'level name stays attached to its actual score');
$verify($rubric[0]['unobservedScore'] === 2, 'teacher-selected nonzero time-insufficient base score survives');
$verify(AssignmentInput::socraticPlan($plan, $rubric, $standards, '') === $plan, 'approved performance plan is canonical without scripted questions');
$bad = $plan; $bad['criteria'][0]['openers'] = ['정해진 질문'];
$verify(is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, $standards, '')), 'reject scripted questions masquerading as exploration scope');
$bad = $plan; $bad['version'] = 2;
$verify(is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, $standards, '')), 'unknown policy version is not silently accepted');
$bad = $rubric; $bad[0]['standardCodes'] = ['외부코드'];
$verify(is_wp_error(AssignmentInput::socraticPlan($plan, $bad, $standards, '')), 'unregistered standards cannot be approved');
$bad = $rubric; unset($bad[0]['levels'][0]['achievementLevel']);
$verify(is_wp_error(AssignmentInput::socraticPlan($plan, $bad, $standards, '')), 'every scored performance must have a reviewed level name');
$verify(is_wp_error(AssignmentInput::socraticPlan($plan, $rubric, [...$standards,['code'=>'9정05-02','text'=>'디지털 이용 규칙을 탐구한다.']], '')), 'uncovered selected standards cannot disappear from evaluation');
$verify(is_wp_error(AssignmentInput::socraticPlan($plan, $rubric, [$standards[0],$standards[0]], '')), 'duplicate standard identifiers cannot make ambiguous links');
$verify(is_wp_error(AssignmentInput::socraticPlan($plan, $rubric, [], '')), 'approval requires explicit standards');
$bad = $plan; $bad['criteria'][0]['publicContext'] = '관련 요소를 일부 구별한다.';
$verify(is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, $standards, '')), 'rubric performance sentences are not exposed as public situations');
$bad = $plan; $bad['criteria'][0]['publicContext'] = '';
$verify(is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, $standards, '')), 'approval requires teacher-reviewed public situation');
$verify(!is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, [], '', false)), 'incomplete draft remains editable without claiming approval');
$bad = $source; $bad[0]['standardCodes'] = '9정05-01';
$verify(is_wp_error(AssignmentInput::rubric($bad)), 'reject malformed standard links');
$bad = $source; $bad[0]['levels'][0]['achievementLevel'] = ['기초'];
$verify(is_wp_error(AssignmentInput::rubric($bad)), 'reject malformed level labels');
$legacy = $source; unset($legacy[0]['standardCodes']);
foreach ($legacy[0]['levels'] as &$level) { unset($level['achievementLevel']); } unset($level);
$savedLegacy = AssignmentInput::rubric($legacy);
$verify(!isset($savedLegacy[0]['standardCodes']) && !isset($savedLegacy[0]['levels'][0]['achievementLevel']), 'legacy criteria do not acquire new meaning by default');
$verify(AssignmentInput::isSocraticPolicy(['version'=>1,'kind'=>'socratic']), 'JSON object key order is not a policy discriminator');
$verify(!AssignmentInput::isSocraticPolicy(['kind'=>'socratic','version'=>2]) && !AssignmentInput::isSocraticPolicy(['kind'=>'socratic','version'=>1,'limit'=>32]), 'unknown policy versions or count policy keys are rejected');

$paced = $plan + ['pacing'=>AssignmentInput::socraticPacing()];
$verify(AssignmentInput::socraticPlan($paced, $rubric, $standards, '') === $paced, 'explicit topic-time plan survives teacher validation');
$verify(!array_key_exists('pacing', AssignmentInput::socraticPlan($plan, $rubric, $standards, '')), 'old approved plans never acquire pacing implicitly');
$verify(AssignmentInput::isSocraticPacing(['reviewPercent'=>10,'version'=>1,'kind'=>'topic_time']), 'pacing JSON object order does not alter policy');
foreach ([null, ['kind'=>'topic_time','version'=>2,'reviewPercent'=>10],
    ['kind'=>'topic_time','version'=>1,'reviewPercent'=>0],
    ['kind'=>'topic_time','version'=>1,'reviewPercent'=>10,'score'=>4],
    ['kind'=>'topic_time','version'=>1,'reviewPercent'=>'10']] as $invalidPacing) {
    $bad = $plan + ['pacing'=>$invalidPacing];
    $verify(is_wp_error(AssignmentInput::socraticPlan($bad, $rubric, $standards, '')), 'malformed, unknown or score-bearing topic policy cannot be approved');
}
echo "PASS {$checks} Socratic authoring input checks\n";
