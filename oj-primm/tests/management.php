<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Core/Autoloader.php';
OjPrimm\Core\Autoloader::register();
require_once __DIR__ . '/Support/SqlWpdb.php';
require_once __DIR__ . '/Support/ReleaseFixture.php';
defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

use OjPrimm\Application\ActivityManagement;
use OjPrimm\Application\PrimmService;
use OjPrimm\Storage\WpdbManagementStore;
use OjPrimm\Storage\WpdbRepository;
use OjPrimmTests\Platform;
use OjPrimmTests\SqlWpdb;

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void { ++$checks; if (! $condition) { throw new RuntimeException($label); } };
$reject = static function (callable $work, string $label) use ($assert): void { try { $work(); } catch (DomainException) { $assert(true, $label); return; } $assert(false, $label); };
$db = SqlWpdb::create(); $records = new WpdbRepository($db, true); $store = new WpdbManagementStore($db, $records); $platform = new Platform();
$manager = new ActivityManagement($records, $store, $platform); $lesson = OjPrimmTests\lesson();
$original = $store->version(null, OjPrimmTests\activity($lesson), 'first-lesson');
$assert($original['content_version'] === 1 && $original['revision'] === 1, 'New lessons have explicit immutable content version and revision.');
$edit = $manager->edit($original['id'], ['expected_revision' => 1, 'patch' => ['title' => '새 질문', 'lesson' => $lesson], 'request_key' => 'edit-key-0001']);
$assert($edit['state'] === 'draft' && $edit['activity']['id'] !== $original['id'] && $edit['activity']['content_version'] === 2, 'Editing creates a new unpublished version.');
$assert($records->findActivity($original['id'])['lesson']['verification']['status'] === 'verified' && $records->findActivity($original['id'])['title'] === '합계 수업', 'Existing students keep the original immutable material.');
$assert($edit['lesson']['verification']['status'] === 'not_executed', 'Browser supplied verified certificate cannot survive editing.');
$again = $manager->edit($original['id'], ['expected_revision' => 1, 'patch' => ['title' => '새 질문', 'lesson' => $lesson], 'request_key' => 'edit-key-0001']);
$assert($again['activity']['id'] === $edit['activity']['id'], 'Repeated edit request reuses one content version.');
$reject(fn () => $manager->edit($original['id'], ['expected_revision' => 1, 'patch' => ['title' => '다른 내용', 'lesson' => $lesson], 'request_key' => 'edit-key-0001']), 'Reusing a request key for another edit is rejected.');
$reject(fn () => $manager->publish($edit['activity']['id'], ['expected_revision' => 1]), 'Unverified draft cannot publish.');
$reject(fn () => $manager->edit($original['id'], ['expected_revision' => 9, 'patch' => ['title' => 'wrong']]), 'Stale editor revisions cannot make a version.');
$db->query('START TRANSACTION');
$validated = $manager->acceptGenerated(['id' => 99, 'creator_user_id' => 10, 'context_type' => 'class', 'context_id' => 'class:7',
    'target_problem_id' => 100, 'target_hash' => 'problem-one', 'draft_activity_id' => $edit['activity']['id'], 'draft_revision' => 1,
    'profile' => ['auto_publish' => true]], $lesson, ['status' => 'needs_review', 'reasons' => ['수정 요구를 확인하세요.']]);
$db->query('COMMIT');
$assert($validated['id'] === $edit['activity']['id'] && $validated['revision'] === 2 && $validated['status'] === 'review', 'Validated draft is updated inside generation transaction and semantic review gate is preserved.');
$reject(fn () => $manager->publish($validated['id'], ['expected_revision' => 2]), 'Review reasons require explicit acknowledgement.');
$published = $manager->publish($validated['id'], ['expected_revision' => 2, 'acknowledge_review' => true]);
$assert($published['state'] === 'active' && $published['revision'] === 3, 'Reviewed verified version may publish.');
$clone = $manager->cloneActivity($original['id'], ['context_type' => 'group', 'context_id' => 'group:8', 'request_key' => 'reuse-key-0001']);
$assert($clone['state'] === 'draft' && $clone['activity']['context_id'] === 'group:8' && $clone['lesson'] === $lesson, 'A group reuses verified content of an older class activity without AI regeneration.');
/* Review and deployment are bound to the group already chosen for the copy. */
$reviewedGroup = $manager->manage($clone['activity']['id']);
$assert($reviewedGroup['activity']['context_id'] === 'group:8' && $reviewedGroup['lesson'] === $lesson, 'Review loads the selected group and the saved five-step lesson without reselecting the target.');
$reject(fn () => $manager->cloneActivity($original['id'], ['context_type' => 'class', 'context_id' => 'class:8', 'request_key' => 'reuse-key-class']), 'A reuse is a new deployment and cannot target a class (1.2.0).');
$assert($records->findAttempt($clone['activity']['id'], 20) === null, 'Reuse never copies learner attempts.');
$platform->actor = 20; $service = new PrimmService($records, $platform, $store);
$reject(fn () => $manager->manage($original['id']), 'Students cannot retrieve editable lesson or reference solution.');
$reject(fn () => $service->activity($clone['activity']['id']), 'Unpublished reused version is not publicly readable.');
$first = $service->activity($original['id']);
$assert(! isset($first['demo']['expected_output']) && ! str_contains(json_encode($first), 'quality'), 'Predict projection still hides answer and internal quality evidence.');
$view = $service->progress($original['id'], ['stage' => 'predict', 'expected_version' => 0, 'responses' => ['predict' => '3'], 'advance' => true]);
$review = $service->activity($original['id'], 'predict');
$assert($review['review_only'] && $review['display_stage'] === 'predict' && $review['attempt']['current_stage'] === 'run', 'Completed-stage review keeps actual progress immutable.');
$reject(fn () => $service->activity($original['id'], 'make'), 'Future stages cannot be reviewed early.');
$platform->actor = 10;
$withdrawn = $manager->withdraw($original['id'], ['expected_revision' => 1]);
$platform->actor = 20;
$reject(fn () => $service->activity($original['id']), 'Withdrawal blocks original material even for learners with saved evidence.');
$assert($records->findAttempt($original['id'], 20)['first_prediction'] === '3', 'Withdrawal preserves the original learner evidence without exposing it.');
$reject(fn () => $service->activity($original['id'],'predict'), 'Completed-stage direct links cannot bypass withdrawal.');
$reject(fn () => $service->progress($original['id'], ['stage' => 'run', 'expected_version' => 1, 'responses' => ['run' => '비교'], 'advance' => true]), 'Withdrawn activities cannot accept new progress.');
$platform->actor = 21;
$reject(fn () => $service->activity($original['id']), 'New learners cannot enter a withdrawn activity.');
$platform->actor = 10;
$savedAttempt=$records->findAttempt($original['id'],20);
$savedActivity=$records->findActivity($original['id']);
$restored=$manager->restore($original['id'],['expected_revision'=>$withdrawn['revision']]);
$assert($restored['activity']['id']===$original['id'] && $restored['state']==='active' && $records->findAttempt($original['id'],20)===$savedAttempt,'Restore keeps the deployment ID and exact learner attempt.');
$assert(array_diff_key($records->findActivity($original['id']),array_flip(['status','revision','updated_at']))===array_diff_key($savedActivity,array_flip(['status','revision','updated_at'])),'Restore changes only lifecycle and CAS metadata, preserving frozen content, rubric and publication settings.');
$reject(fn () => $manager->restore($original['id'],['expected_revision'=>$withdrawn['revision']]),'Stale restore cannot overwrite a newer activity.');
$platform->actor=20;
$assert($service->activity($original['id'])['attempt']['first_prediction']==='3','The same original work reopens after authorized restoration.');
$reject(fn () => $manager->restore($original['id'],['expected_revision'=>$restored['revision']]),'A learner cannot restore an activity.');
$platform->actor=10;
$privateSubmissionHash = hash('sha256', 'private-submitted-source');
$chosen = $service->creationGroups()[0];
$manual = $service->saveActivity(['title'=>'Manual review fixture','draft'=>true,'request_key'=>'manual-draft-0001',
    'context_type'=>$chosen['type'],'context_id'=>$chosen['id'],'target_problem_id'=>100]);
$platform->actor = 20;
$reject(fn () => $service->activity($manual['id']), 'A freshly prepared manual example cannot be opened by a student.');
$platform->actor = 10;
$manualEdit = $manager->edit($manual['id'], ['expected_revision'=>1,'request_key'=>'manual-edit-0001','patch'=>[
    'assessment_criteria'=>['Explain the change'],'criterion_ids'=>['criterion_reason'],'stage_criteria'=>['modify'=>['Explain the change']]]]);
$savedReview = $manager->manage($manualEdit['activity']['id']);
$assert($savedReview['activity']['context_id'] === $chosen['id'] && $savedReview['manual_stages'] === PrimmService::STAGES && $savedReview['activity']['stage_criteria']['modify'] === $savedReview['assessment_criteria'], 'Manual review shows the real five prompts and linked criterion in the originally selected group.');
$deployed = $manager->publish($savedReview['activity']['id'], ['expected_revision'=>$savedReview['revision']]);
$assert($deployed['state'] === 'active' && $deployed['activity']['context_id'] === $chosen['id'], 'Explicit deployment uses the reviewed target without a second group field.');
$privateRecentHash = hash('sha256', 'private-recent-source');
for ($i = 20; $i < 270; ++$i) {
    $platform->learners[] = ['user_id' => $i, 'display_name' => $i === 20 ? '=FORMULA' : '학생 ' . $i, 'management_name' => '관리 ' . $i];
    if ($i < 230) { $records->saveAttempt($published['activity']['id'], $i, 0, ['status' => 'in_progress', 'current_stage' => 'modify',
        'responses' => [], 'is_accepted' => false, 'verified_at' => null] + ($i === 20 ? [
            'make_submission_watch' => ['active' => true, 'started_at' => '2026-10-25 12:00:00', 'baseline_id' => 99887766],
            'make_submission_linked' => ['id' => 99887767, 'source_hash' => $privateSubmissionHash],
            'make_submission_recent' => ['id' => 99887768, 'source_hash' => $privateRecentHash],
        ] : []), ['stage' => 'modify', 'type' => 'draft_saved', 'payload' => []], hash('sha256', 'attempt-' . $i)); }
}
$input = ['context_type' => 'class', 'context_id' => 'class:7', 'activity_id' => $published['activity']['id'], 'limit' => 100];
$total = []; $page = $manager->report($input);
$assert($page['total'] === 250 && $page['counts']['not_started'] === 40 && $page['counts']['in_progress'] === 210, 'Report includes all roster members and more than 200 attempts.');
$storedPrivateAttempt = $records->findAttempt($published['activity']['id'], 20);
$statusPage = $manager->report($input + ['view'=>'submissions','status'=>'in_progress']);
$statusRow = array_column($statusPage['items'],null,'user_id')[20];
$assessment=$manager->report($input+['view'=>'assessment']);
$evaluationRow=array_column($assessment['items'],null,'user_id')[20];
$assert(isset($assessment['criteria'],$assessment['stage_criteria']) && $evaluationRow['has_original'] &&
    !array_diff(array_keys($evaluationRow),['user_id','display_name','status','current_stage','verified_at','is_accepted','process_complete','has_original']),
    'Teacher observation projects evidence state without student originals, scores, feedback or private submission linkage.');
$reject(fn()=>$manager->report(array_replace($input,['view'=>'assessment','context_type'=>'group','context_id'=>'group:8'])), 'Assessment stays in the authorized activity scope.');
$reject(fn()=>$manager->report($input+['view'=>'assessment','cursor'=>$statusPage['next_cursor']]), 'Assessment rejects receipt cursors.');
$reportOnly=$manager->report($input+['view'=>'report']);
$reportOnlyRow=array_column($reportOnly['items'],null,'user_id')[20];
$assert($reportOnlyRow===$evaluationRow && !isset($reportOnlyRow['attempt']), 'Print report roster does not preload student responses or code.');
$reject(fn()=>$manager->report($input+['view'=>'report','cursor'=>$assessment['next_cursor']]), 'Report cannot reuse another view cursor.');
$reject(fn()=>$manager->report(['context_type'=>'class','context_id'=>'class:7','view'=>'submissions']), 'Receipts must identify a specific activity; no latest-activity fallback.');
$assert($statusPage['activity_id'] === $published['activity']['id'] && $statusPage['activity_title'] === $published['activity']['title'], 'A restored status view gets its title from the authorized activity, not from history or the private editor.');
$reject(fn () => $manager->report(['context_type'=>'group','context_id'=>'group:8','activity_id'=>$clone['activity']['id'],'view'=>'submissions']), 'A history URL cannot open submission status for an undeployed draft.');
$reject(fn () => $manager->report(array_replace($input,['context_type'=>'group','context_id'=>'group:8','view'=>'submissions'])), 'Changing the history group cannot resolve a different activity scope.');
$assert($statusPage['total'] === 210 && $statusPage['counts'] === array_diff_key($page['counts'],['accepted'=>1]) && $statusRow['current_stage'] === 'modify', 'Receipt totals omit judge results.');
$assert(!array_diff(array_keys($statusRow),['user_id','display_name','status','current_stage','process_complete','has_original','last_saved_at']) && $statusRow['has_original'], 'Status cannot preload originals, grades or private roster fields.');
$assert($statusRow['last_saved_at'] === $storedPrivateAttempt['updated_at'], 'Last saved is the persisted UTC attempt time.');
$unstarted=$manager->report($input+['view'=>'submissions','status'=>'not_started'])['items'][0];
$assert($unstarted['last_saved_at']===null && !$unstarted['has_original'],'No timestamp or original is invented for nonstarters.');
$roster=$platform->learners;
foreach ([1,10,40] as $size) {
    $platform->learners=array_slice($roster,0,$size); $db->selects=0;
    $receipts=$manager->report($input+['view'=>'submissions']);
    $assert(count($receipts['items'])===$size && $db->selects===2,'One activity and one receipt query for '.$size.' started learners.');
}
$platform->learners=$roster;
$raw = $manager->original($original['id'],20,$input);
$assert($raw === ['activity_id'=>$original['id'],'user_id'=>20,'source_token'=>\OjPrimm\Application\ObservationReport::sourceToken($records->findAttempt($original['id'],20)), 'responses'=>['predict'=>'3'],'draft_code'=>''], 'Read actual saved source bound to this learner and activity snapshot, without a judge result.');
$sourceAttempt=$records->findAttempt($original['id'],20);
$assert(\OjPrimm\Application\ObservationReport::sourceToken($sourceAttempt)!==\OjPrimm\Application\ObservationReport::sourceToken(array_replace($sourceAttempt,['draft_code'=>'changed code'])), 'Changing only saved code invalidates the print source snapshot.');
$assert(\OjPrimm\Application\ObservationReport::sourceToken($sourceAttempt)!==\OjPrimm\Application\ObservationReport::sourceToken(array_replace($sourceAttempt,['responses'=>['predict'=>'3 ']])), 'Print snapshot preserves exact response whitespace.');
$reject(fn()=>$manager->original($original['id'],20,['context_type'=>'group','context_id'=>'group:8']), 'Wrong scope cannot read source.');
$reject(fn()=>$manager->original($original['id'],9999,$input), 'Nonmember cannot read source.');
$reject(fn()=>$manager->original($original['id'],21,$input), 'Unstarted learner has no source.');
$platform->actor=20;
$reject(fn()=>$manager->original($original['id'],20,$input), 'Student cannot use the teacher endpoint.');
$platform->actor=10;
$overview=$manager->overview($published['activity']['id'],$input);
$assert($overview['objectives']===$lesson['objectives'] && $overview['stages'][3]['task']===$lesson['stages'][3]['task'] && !isset($overview['stages'][3]['tests']), 'Overview contains real task and no reference answers.');
$reject(fn () => $manager->report($input + ['view'=>'submissions','status'=>'not_started','cursor'=>$statusPage['next_cursor']]), 'A status cursor cannot be reused for a different filter.');
$catalogOnly = $service->teacherActivities('class','class:7','',25,true);
$assert($catalogOnly['attempts'] === [] && !empty($catalogOnly['activities']), 'Opening the activity list does not disclose learner attempts.');
$assert($storedPrivateAttempt['make_submission_watch']['baseline_id'] === 99887766
    && $storedPrivateAttempt['make_submission_linked']['source_hash'] === $privateSubmissionHash
    && $storedPrivateAttempt['make_submission_recent']['source_hash'] === $privateRecentHash
    && $storedPrivateAttempt['last_request_hash'] === hash('sha256', 'attempt-20'), 'Production storage retains the private cursor, source fingerprints and request hash before report projection.');
$reportedAttempt = array_column($page['items'], null, 'user_id')[20]['attempt'];
$reportedJson = json_encode($reportedAttempt, JSON_THROW_ON_ERROR);
$assert(array_intersect(array_keys($reportedAttempt), ['make_submission_watch', 'make_submission_linked', 'make_submission_recent', 'last_request_hash']) === []
    && !str_contains($reportedJson, '99887766') && !str_contains($reportedJson, $privateSubmissionHash)
    && !str_contains($reportedJson, $privateRecentHash) && !str_contains($reportedJson, hash('sha256', 'attempt-20'))
    && $reportedAttempt['current_stage'] === 'modify' && $reportedAttempt['status'] === 'in_progress', 'Teacher report retains progress while excluding private watch cursors, submitted-source fingerprints and request hashes.');
do { $page = $manager->report($input); $total = array_merge($total, $page['items']); $input['cursor'] = $page['next_cursor']; } while ($input['cursor'] !== '');
$assert(count($total) === 250 && count(array_unique(array_column($total, 'user_id'))) === 250, 'Stable cursor pagination neither drops nor duplicates learners.');
$search = $manager->report(array_replace($input, ['cursor' => '', 'search' => '학생 269']));
$assert($search['total'] === 1 && $search['items'][0]['user_id'] === 269, 'Teacher report searches the full roster, including nonstarters.');
$csv = $manager->exportCsv($input);
$receiptsCsv=$manager->exportCsv($input+['view'=>'submissions']);
$assert(substr_count($receiptsCsv,"\r\n")===251 && !str_contains($receiptsCsv,'정답') && !str_contains($receiptsCsv,'관리용'), 'Receipt CSV omits evaluation and private names.');
$assert(substr_count($csv, "\r\n") === 251 && str_contains($csv, "'=FORMULA"), 'Full CSV export covers all learners and neutralizes spreadsheet formulas.');
$badCursor = $manager->report(array_replace($input, ['cursor' => '']))['next_cursor'];
$platform->learners[] = ['user_id' => 999, 'display_name' => '새 학생', 'management_name' => '새 학생'];
$reject(fn () => $manager->report(array_replace($input, ['cursor' => $badCursor])), 'Membership changes invalidate the old report cursor.');
for ($i = 0; $i < 101; ++$i) { $store->version(null, OjPrimmTests\activity($lesson), 'catalog-' . $i); }
$db->pdo->exec("UPDATE test_oj_primm_attempts SET state_json=json_set(state_json,'$.status','process_complete') WHERE activity_id=" . (int)$published['activity']['id']);
$platform->learners=array_values(array_filter($platform->learners,static fn($r)=>$r['user_id']!==20));
$reject(fn()=>$manager->original($published['activity']['id'],20,$input), 'Removed member cannot reopen a saved original.');
$counts=$service->teacherActivities('class','class:7',(string)($published['activity']['id']+1),25,true);
$assert(array_column($counts['activities'],'completed_count','id')[$published['activity']['id']]===209, 'Count beyond 200 excludes removed member.');
foreach ([1,10,40] as $size) {
    $db->selects=0;$cards=$service->teacherActivities('class','class:7','',$size,true);
    $assert(count($cards['activities'])===$size && $db->selects===2, 'One page query plus one scoped count for '.$size.' activities.');
}
$seen = []; $cursor = '';
do { $catalog = $service->teacherActivities('class', 'class:7', $cursor, 25); $seen = array_merge($seen, array_column($catalog['activities'], 'id')); $cursor = $catalog['next_cursor']; } while ($cursor !== '');
$assert(count($seen) === 103 && count(array_unique($seen)) === 103, 'Teacher catalogue paginates beyond 100 activities.');
$manual = OjPrimmTests\activity($lesson); unset($manual['lesson']);
$manual = array_replace($manual, ['support_kind' => 'code_ordering', 'support_problem_id' => 101, 'support_hash' => 'old-support']);
$manual = $store->version(null, $manual, 'manual-source'); $platform->problemHashes[101] = 'new-support';
$reject(fn () => $manager->cloneActivity($manual['id'], ['context_type' => 'group', 'context_id' => 'group:8']), 'Changed support template blocks reuse before creating a broken activity.');
$reject(fn () => $manager->publish($manual['id'], ['expected_revision' => 1]), 'Changed support template cannot be published.');
$platform->hash = 'changed';
$reject(fn () => $manager->cloneActivity($published['activity']['id'], ['context_type' => 'group', 'context_id' => 'group:8']), 'Changed original problem blocks reuse of stale teaching content.');
$family=$original['id'];
$addVersion=static function(string $scope,string $status,int $family) use($db): int {
    $db->insert('test_oj_primm_activities',['creator_user_id'=>10,'family_id'=>$family,'context_type'=>'group','context_id'=>$scope,
        'title'=>'같은 이름','status'=>$status,'data_json'=>'{}']);
    return (int)$db->insert_id;
};
$foreign=$addVersion('group:9','active',$family);
$unrelated=$addVersion('group:7','active',0);
$draft=$addVersion('group:7','draft',$family);
$allowed=[];
for($i=0;$i<103;++$i){$allowed[]=$addVersion('group:7',$i%2?'withdrawn':'active',$family);}
$overview=$manager->overview($family,$input);
$ids=array_column($overview['deployments'],'id');
$assert(!array_diff($allowed,$ids)&&!array_intersect([$foreign,$unrelated,$draft],$ids),'Deployment family includes all authorized deployed versions, not other families, drafts or denied groups.');
$assert(!array_diff(array_keys($overview['deployments'][0]),['id','title','context_type','context_id','content_version','status','revision','updated_at','context_label','completed_count','target_count']),'Overview has no student roster, original, grades, invented schedule or private design fields.');
// D-017: a work copy newer than the group's last deployment is listed in the same table, without a completion count.
$copy=$addVersion('group:7','draft',$family);
$rows=array_column($manager->overview($family,$input)['deployments'],null,'id');
$assert(isset($rows[$copy]) && $rows[$copy]['completed_count']===null && is_int($rows[$copy]['revision']) && !isset($rows[$draft]),'Deployment table lists the newest work copy only.');
echo 'PRIMM management and full-roster checks passed: ' . $checks . " (production repositories over SQLite)\n";
