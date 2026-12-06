<?php
declare(strict_types=1);

define('OJEI_STORE_FIXTURE_ONLY', true);
require __DIR__ . '/store.php';
require_once dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/Shared/Assessment/AssessmentRequirements.php';
require_once dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/Shared/Assessment/AssessmentArchive.php';

use OJ\EssayInterview\{Authoring, AssignmentInput, AssessmentShare, InterviewAI, Core\Plugin};
use CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive;

$checks = 0;
$verify = static function (bool $ok, string $label) use (&$checks): void { check($ok, $label); $checks++; };
$valid = static function (mixed $value): mixed {
    if (is_wp_error($value)) { throw new RuntimeException($value->get_error_message()); }
    return $value;
};
$GLOBALS['actor'] = 1; $GLOBALS['admin'] = true;
(new ReflectionProperty(Plugin::class, 'databaseReady'))->setValue(null, true);
InterviewAI::$ai = true;
$draft = $valid(Authoring::create(1, '성취기준 문답 검증'));
$id = $draft['id'];
$verify($draft['mode'] === 'socratic' && $draft['limit'] === null && $draft['settings']['engine'] === 3, 'new draft has an explicit policy and no question count');
$raw = $valid(Authoring::own($id, 1));
$verify((int)$raw['question_limit'] === 0 && json_decode($raw['rubric'], true)['dialoguePolicy'] === AssignmentInput::socraticPolicy(), 'stored zero is disambiguated by the reviewed policy, not used as a count');
$draft = $valid(Authoring::saveContent($id, 1, ['revision'=>$draft['revision'], 'title'=>$draft['title'],
    'topic'=>'온라인 작품 전시에 참여하기 위한 조건을 생각해 보세요.',
    'materials'=>[['name'=>'교사 참고','text'=>'접근 환경은 참여 기회와 관련된다.']],
    'units'=>[['id'=>'u1','kind'=>'concept','title'=>'참여 기회','statement'=>'접근 환경의 차이를 설명한다.', 'core'=>true,'public'=>false,'checked'=>true]],
    'outOfScope'=>'', 'helpEnabled'=>false, 'confirm'=>true]));
$rubric = [['label'=>'참여 문제 분석', 'goal'=>'원인과 대안을 근거로 연결한다.', 'standardCodes'=>['9정05-01'], 'units'=>['u1'],
    'levels'=>[['score'=>2,'description'=>'참여 조건을 일부 구별한다.','achievementLevel'=>'기초 수행'],
               ['score'=>6,'description'=>'원인과 대안을 근거로 연결한다.','achievementLevel'=>'충분한 수행']], 'unobservedScore'=>2]];
$draft = $valid(Authoring::saveCriteria($id, 1, ['revision'=>$draft['revision'], 'rubric'=>$rubric,
    'learningGoals'=>['참여의 차이를 설명한다.'], 'standards'=>[['code'=>'9정05-01','text'=>'디지털 사회의 특성과 변화를 탐구한다.']], 'confirm'=>true]));
$plan = ['kind'=>'socratic','version'=>1,'criteria'=>[['evidence'=>'사례의 참여 조건과 대안의 이유를 확인한다.',
    'publicContext'=>'온라인 전시회에 작품을 올리려 한다. 집에 통신 기기가 없는 학생도 있다.']]];
$body = ['revision'=>$draft['revision'],'mode'=>'socratic','limit'=>null,'durationMinutes'=>40,'blueprint'=>$plan,'approve'=>true];
$bad = $body; $bad['limit'] = 10000;
$verify(is_wp_error(Authoring::saveDesign($id, 1, $bad)), 'oversized numeric cap cannot stand in for unbounded dialogue');
$bad = $body; $bad['blueprint']['criteria'][0]['publicContext'] = '접근 환경은 참여 기회와 관련된다.';
$verify(is_wp_error(Authoring::saveDesign($id, 1, $bad)), 'private reference statements cannot become public context');
$verify($valid(Authoring::detail($id, 1))['revision'] === $draft['revision'], 'failed approval leaves revision and draft unchanged');
$draft = $valid(Authoring::saveDesign($id, 1, $body));
$verify($draft['status'] === 'design_approved' && $draft['limit'] === null && $draft['durationMinutes'] === 40, 'teacher approves a plan without predetermined questions');
$verify(!isset($draft['rubric'][0]['coreQuestions']) && $draft['rubric'][0]['unobservedScore'] === 2, 'plan removes scripts and retains the selected nonzero base score');
$copy = $valid(Authoring::copy($id, 1));
$verify($copy['mode'] === 'socratic' && $copy['settings']['engine'] === 3 && $copy['blueprint'] === $plan, 'copy retains the new engine and reviewed performance plan');
$pack = AssessmentShare::pack(1, (string)$id);
$verify($pack['definition']['limit'] === null && $pack['definition']['dialoguePolicy'] === AssignmentInput::socraticPolicy(), 'export identifies the unbounded policy explicitly');
$restored = AssessmentShare::restore(1, $pack['definition'], []);
$roundtrip = AssessmentShare::pack(1, $restored['ref']);
$verify($roundtrip['definition'] == $pack['definition'], 'actual canonical import/export retains standard links, level labels, base score and plan');
$verify(!isset($roundtrip['definition']['blueprint']['pacing']), 'an imported original Socratic plan is not silently rescheduled');
$pacedPlan = $plan + ['pacing'=>AssignmentInput::socraticPacing()];
$paced = $valid(Authoring::saveDesign($copy['id'], 1, ['revision'=>$copy['revision'],'mode'=>'socratic','limit'=>null,
    'durationMinutes'=>40,'blueprint'=>$pacedPlan,'approve'=>false]));
$verify($paced['blueprint'] === $pacedPlan && $paced['status'] !== 'design_approved', 'explicit pacing save retains the teacher review boundary');
$pacedPack = AssessmentShare::pack(1, (string)$copy['id']);
$pacedRestored = AssessmentShare::restore(1, $pacedPack['definition'], []);
$verify(AssessmentShare::pack(1, $pacedRestored['ref'])['definition'] === $pacedPack['definition'], 'time plan, scores and review state survive real SQL canonical sharing');
$count = (int)$wpdb->get_var('SELECT COUNT(*) FROM wp_oj_essay_assignments');
$invalid = $pack['definition']; $invalid['settings']['engine'] = 2;
try { AssessmentShare::restore(1, $invalid, []); $rejected = false; } catch (DomainException) { $rejected = true; }
$verify($rejected && (int)$wpdb->get_var('SELECT COUNT(*) FROM wp_oj_essay_assignments') === $count, 'invalid engine-policy pair is rejected before creating an assessment');
$legacy = $pack['definition'];
$legacy['mode'] = 'fixed'; $legacy['limit'] = 6; $legacy['settings']['engine'] = 2; $legacy['blueprint'] = null;
unset($legacy['dialoguePolicy']);
$legacy['criteria'][0]['coreQuestions'] = [['question'=>'온라인 전시에 참여하기 어려운 학생을 위해 무엇을 확인하겠어요?','followUp'=>'']];
$legacyImport = AssessmentShare::restore(1, $legacy, []);
$legacyExport = AssessmentShare::pack(1, $legacyImport['ref']);
$verify($legacyExport['definition'] == $legacy, 'legacy fixed definition remains unchanged through import/export');
$legacyDetail = $valid(Authoring::detail((int)$legacyImport['ref'], 1));
$verify($legacyDetail['mode'] === 'fixed' && $legacyDetail['limit'] === 6 && $legacyDetail['settings']['engine'] === 2, 'legacy six-question design is never silently switched to the new engine');
$provider = AssessmentShare::providers([])['oj-essay-interview'];
$verify($provider['share_schema'] === 4 && $provider['readable_share_schemas'] === [1,2,3,4], 'provider declares new format and still reads original formats');
$beforeDraft = $valid(Authoring::own($id, 1));
InterviewAI::$asker = static function (string $mode, array $input, array $schema) use ($rubric, $plan): array {
    if ($mode === 'draft_rubric') {
        check($input['standards'][0]['code'] === '검증-02', 'unsaved achievement standards reach the AI draft, not the stored policy');
        check($schema['properties']['criteria']['items']['properties']['standardCodes']['items']['enum'] === ['검증-02'], 'AI output is restricted to the reviewed standard identifiers');
        $criteria = $rubric; $criteria[0]['standardCodes'] = ['검증-02'];
        return ['criteria'=>$criteria];
    }
    if ($mode === 'socratic_plan') { return ['criteria'=>$plan['criteria']]; }
    throw new RuntimeException('Unexpected drafting operation');
};
$aiRubric = $valid(Authoring::draft($id, 1, 'rubric', ['standards'=>[['code'=>'검증-02','text'=>'새 수행 확인']], 'learningGoals'=>['새 수행']]));
$verify($aiRubric['rubric'][0]['standardCodes'] === ['검증-02'] && $aiRubric['rubric'][0]['levels'][1]['achievementLevel'] === '충분한 수행', 'AI rubric proposal preserves level and standard links');
$aiPlan = $valid(Authoring::draft($id, 1, 'blueprint', ['mode'=>'socratic']));
$verify($aiPlan['blueprint'] === $pacedPlan && $valid(Authoring::own($id, 1)) === $beforeDraft, 'new AI plan proposes pacing without a question script and never writes or approves the assessment');
$folder = dirname(__DIR__, 2) . '/_notes/tmp';
if (!is_dir($folder)) { mkdir($folder, 0777, true); }
$archivePath = $folder . '/socratic-authoring-' . bin2hex(random_bytes(8)) . '.zip';
try {
    AssessmentArchive::write($archivePath, 'oj-essay-interview', $pacedPack['definition'], [], ['oj-essay-interview'=>4]);
    $read = AssessmentArchive::read($archivePath);
    $verify($read['definition'] === $pacedPack['definition'] && $read['requires'] === ['oj-essay-interview'=>4], 'official checksummed archive preserves topic timing and declares the readable format');
} finally { if (is_file($archivePath)) { unlink($archivePath); } }
echo "PASS {$checks} Socratic authoring/share checks\n";
