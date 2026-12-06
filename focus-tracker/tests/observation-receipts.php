<?php
declare(strict_types=1);

use FocusTracker\Database\Activity_Repository;
use FocusTracker\Privacy\Privacy_Guard;
use FocusTracker\Rest\Controllers\Activities_Controller;
use FocusTracker\Rest\Controllers\Scores_Controller;

require __DIR__.'/test-bootstrap.php';
require __DIR__.'/platform-fixture.php';
require __DIR__.'/statistics-fixture.php';
function same($expected, $actual, string $description): void {
    if ($actual !== $expected) { throw new RuntimeException($description.': '.json_encode($actual)); }
}
platform_fixture_connect_runtime(1, [1,2]);
statistics_fixture_load();
$seed = statistics_fixture_seed();
[$one,$two] = array_values($seed['activityIds']);
$req = new WP_REST_Request([], ['id'=>$one]);
$read = static fn () => Activities_Controller::receipts($req);
$index = static fn () => array_column(Activities_Controller::index(new WP_REST_Request())->get_data(),'participantCount','id');
same([$one=>2,$two=>1], array_replace([$one=>null,$two=>null], $index()), 'Scope/dedup');
$a = Activity_Repository::find($one);
$seedStart = strtotime($a['starts_at'].' UTC')*1000+60000;
// The primary assignment and explicit link identify the very same session.
$wpdb->query("UPDATE wp_focus_tracker_participations SET activity_id=".(int)$one." WHERE session_uid='statistics-fixture-one-a'");
same(['rows'=>[
    ['userId'=>1,'displayName'=>'학생 1','sessionCount'=>2,'lastSessionRecordMs'=>$seedStart+360000],
    ['userId'=>2,'displayName'=>'학생 2','sessionCount'=>1,'lastSessionRecordMs'=>$seedStart+60000],
]], $read()->get_data(), 'Scoped receipt evidence, exact timestamp and field allowlist');
$wpdb->queries = []; $index(); $small = count($wpdb->queries);
for ($i=0;$i<24;++$i) { Activity_Repository::create($a); }
$wpdb->queries = []; $counts = $index(); $large = count($wpdb->queries);
same(26,count($counts),'List size');
same($small,$large,'No per-activity SQL in list or counts');
same(1,count(array_filter($wpdb->queries,static fn($sql)=>str_contains($sql,'UNION ALL SELECT l.activity_id'))),'One batch session projection');
same(24,count(array_filter($counts,static fn($n)=>$n===0)),'No invented receipt for an empty activity');

platform_fixture_connect_runtime(1,[2]);
same(1,$index()[$one],'Removed learner excluded from count');
same([2],array_column($read()->get_data()['rows'],'userId'),'Removed learner excluded from receipts');
same(0,$index()[$two],'Other group session not counted');
$start = strtotime($a['starts_at'].' UTC')*1000;
statistics_fixture_session(2,123,$start+1000,10,'out-of-scope-problem',[$two]);
same(0,$index()[$two],'Wrong-problem link cannot create a receipt');
statistics_fixture_session(2,124,$start+1000,10,'wrong-problem',[$two,$one]);
statistics_fixture_session(2,124,$start-60000,10,'wrong-time',[$two]);
same(1,$index()[$two],'Matching activity only');
$wpdb->query("DELETE FROM wp_focus_tracker_activity_links WHERE participation_id=(SELECT id FROM wp_focus_tracker_participations WHERE session_uid='statistics-fixture-wrong-problem') AND activity_id=".(int)$two);
same(0,$index()[$two],'Out-of-window link cannot create a receipt');
statistics_fixture_session(2,124,$start-10000,1200,'spans-whole-window',[$two]);
$spanning = Activities_Controller::receipts(new WP_REST_Request([],['id'=>$two]))->get_data();
same(['rows'=>[['userId'=>2,'displayName'=>'학생 2','sessionCount'=>1,'lastSessionRecordMs'=>null]]],$spanning,'No timestamp invented for an overlapping session without an in-window session boundary or retained heartbeat timestamp');
platform_fixture_connect_runtime(1,[1]);
$detail = new WP_REST_Request([],['id'=>$one,'user_id'=>2]);
same(403,Scores_Controller::timeline($detail)->get_error_data()['status'],'Removed learner original denied');
platform_fixture_connect_runtime(1,[1,2]);
Privacy_Guard::run(2,static fn()=>Privacy_Guard::set_state(2,'erasing'));
same(1,$index()[$one],'Erasure in progress hidden');
same([1],array_column($read()->get_data()['rows'],'userId'),'Erasing learner absent from detail');
Privacy_Guard::set_state(2,'open');
same(1,$index()[$one],'Pre-erasure activity remains hidden after watermark');
$wpdb->before_results = static function($sql) { if (str_contains($sql,'UNION ALL SELECT l.activity_id')) { throw new RuntimeException('offline'); } };
same(null,$index()[$one],'Unknown count never presented as zero');
same(503,$read()->get_error_data()['status'],'No partial rows on read error');
$wpdb->before_results = null;
$GLOBALS['focus_test_user_id'] = 2;
same(404,$read()->get_error_data()['status'],'Another activity owner cannot open receipts');
printf("Observation receipts: scope, deduplication, erasure, allowlist and denial verified; %d vs %d fixture SQL statements for 2 vs 26 activities in two contexts.\n",$small,$large);
