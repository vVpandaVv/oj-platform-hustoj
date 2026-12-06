<?php
/**
 * The production sweep dispatches to a recording queue without a network or model.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/assignment-report.php';

use OJAI\Dashboard\Reporting\Report\Infrastructure\{Assignment_Draft_Candidates, Assignment_Draft_Sweep};
use OJAI\Dashboard\Submission\Assessment\Application\{Generate_Submission_Feedback_Command, Generate_Student_Note_Draft_Command};
use OJAI\Dashboard\Submission\Assessment\Infrastructure\{WordPress_Submission_Feedback_Repository, WordPress_Student_Note_Repository};
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;

$rules     = new Assignment_Draft_Candidates( $db );
$requests  = array();
$enqueue   = static function ( $cmd ) use ( &$requests, $db ) {
	$op         = $cmd instanceof Generate_Submission_Feedback_Command ? 'feedback_draft' : 'special_note_draft';
	$id         = 'queued-' . ( count( $requests ) + 1 );
	$requests[] = array( $op, $cmd->expected_official_review_id(), $cmd->idempotency_storage_key(), $id );
	$db->insert(
		'oj_ai_evaluation_runs',
		array(
			'subject_type'         => 'submission_evaluation',
			'operation_key'        => $op,
			'state'                => 'queued',
			'public_id'            => $id,

			'evaluation_public_id' => $cmd->evaluation_id(),

			'correlation_id'       => $cmd->correlation_id(),
		)
	);
};
$sweep     = new Assignment_Draft_Sweep(
	$rules,
	$policy,
	$route_ready,
	static fn ( Generate_Submission_Feedback_Command $c ) => $enqueue( $c ),
	static fn ( Generate_Student_Note_Draft_Command $c ) => $enqueue( $c ),
	new Canonical_Json()
);
$configure = static fn( $action, $version, $actor = 42 ) => $call(
	'automation',
	array(
		'action'  => $action,
		'version' => $version,
	),
	$actor
);
$clock     = '2026-11-27 09:00:00';
$later     = '2026-11-27 09:05:00';
$review1   = str_repeat( 'C', 26 );
$review2   = str_repeat( 'D', 26 );
$review3   = str_repeat( 'E', 26 );
// Retain student 1's existing text; student 2 has no draft for their new official review.
$db->pdo->exec( "UPDATE oj_ai_assignments SET state='open',closes_at_utc='2026-11-27 09:05:00' WHERE id=1" );
$db->pdo->exec( "UPDATE oj_ai_submissions SET state='submitted'; UPDATE oj_ai_submission_evaluations SET lock_version=1" );
foreach ( array(
	1 => $review1,
	2 => $review2,
) as $i => $review ) {
	$eval = str_repeat( (string) $i, 26 );
	$hash = hash( 'sha256', $review );
	$db->pdo->prepare( 'UPDATE oj_ai_submissions SET official_review_public_id=?,official_review_hash=? WHERE id=?' )->execute( array( $review, $hash, $i ) );
	$db->pdo->prepare( 'UPDATE oj_ai_submission_evaluation_reviews SET public_id=?,content_hash=? WHERE id=?' )->execute( array( $review, $hash, $i ) );
	$db->pdo->prepare( 'UPDATE oj_ai_submission_evaluations SET public_id=? WHERE id=?' )->execute( array( $eval, $i ) );
}
$db->pdo->exec(
	'UPDATE oj_ai_submission_feedback_revisions SET submission_review_id=92 WHERE submission_review_id=2;
	UPDATE oj_ai_student_note_revisions SET submission_review_id=92 WHERE submission_review_id=2'
);
$sweep->process( 0, $later );
ensure_record( ! $requests && ! $call( 'record' )['data']['automation']['enabled'], 'All assignments must default to off.' );
ensure_record( 403 === $configure( 'enable', null, 43 )['status'], 'Activation requires student note capability.' );
$consent = false;
ensure_record( 409 === $configure( 'enable', null )['status'], 'No consent must block activation.' );
$consent = true;
$enabled = $configure( 'enable', null )['data']['automation'];
ensure_record( 409 === $configure( 'enable', null )['status'], 'Concurrent activation must conflict.' );
$sweep->process( 0, $clock );
ensure_record( ! $requests, 'Reviewed before close must wait.' );
$consent = false;
$sweep->process( 0, $later );
ensure_record( ! $requests, 'Revoked consent must block dispatch.' );
ensure_record( true === $call( 'record' )['data']['automation']['paused'], 'The report must show the paused state when consent is revoked.' );
$consent             = true;
$policy->job_allowed = false;
$sweep->process( 0, $later );
ensure_record( ! $requests, 'Revoked object permission must block dispatch.' );
$policy->job_allowed = true;
$sweep->process( 0, $later );
$sweep->process( 0, $later );
ensure_record( array_column( $requests, 0 ) === array( 'feedback_draft', 'special_note_draft' ) && array_unique( array_column( $requests, 1 ) ) === array( $review2 ), 'Deadline must enqueue both once and leave existing work alone.' );
ensure_record( $rules->allows_run( 'queued-1', $later ) && ! $rules->allows_run( 'queued-1', $clock ), 'Dispatch must still match an ended deployment at execution.' );
// The worker's last consent check and its commit are separate. Exercise each locked SQL
// snapshot with a teacher revision inserted between those two operations.
foreach ( array(
	array( 'queued-1', 'oj_ai_submission_feedback_revisions', WordPress_Submission_Feedback_Repository::class ),
	array( 'queued-2', 'oj_ai_student_note_revisions', WordPress_Student_Note_Repository::class ),
) as [$run, $table, $repository] ) {
	$repo     = new $repository( new Canonical_Json(), $db );
	$snapshot = new ReflectionMethod( $repo, 'success_snapshot' );
	$pk       = (int) $db->get_var( $db->prepare( 'SELECT id FROM oj_ai_evaluation_runs WHERE public_id=%s', $run ) );
	$db->pdo->beginTransaction();
	ensure_record( false === $snapshot->invoke( $repo, $pk )['auto_draft_conflict'], 'An earlier review must not block a new official review.' );
	$db->insert(
		$table,
		array(
			'submission_evaluation_id' => 2,
			'submission_review_id'     => 2,
			'revision_no'              => 3,
			'state'                    => 'teacher_draft',
		)
	);
	ensure_record( ! $rules->allows_run( $run, $later ) && true === $snapshot->invoke( $repo, $pk )['auto_draft_conflict'], 'A teacher draft must win before dispatch and at commit.' );
	$db->pdo->exec( "UPDATE oj_ai_evaluation_runs SET correlation_id='manual' WHERE id=$pk" );
	ensure_record( false === $snapshot->invoke( $repo, $pk )['auto_draft_conflict'], 'Manual revision semantics must not change.' );
	$db->pdo->rollBack();
}
$db->pdo->exec( "UPDATE oj_ai_evaluation_runs SET state='failed' WHERE public_id='queued-1'; UPDATE oj_ai_evaluation_runs SET state='succeeded' WHERE public_id='queued-2'" );
$sweep->process( 0, $later );
ensure_record( 2 === count( $requests ), 'Terminal failure must not cause an unbounded billing loop.' );
$retry = $configure( 'retry', $enabled['version'] )['data']['automation'];
$sweep->process( 0, $later );
$sweep->process( 0, $later );
ensure_record( 3 === count( $requests ) && 'feedback_draft' === $requests[2][0] && $requests[2][2] !== $requests[0][2], 'Retry must issue only a new failed operation.' );
// Explicit close followed by late approval; no waiting for the original schedule.
$db->pdo->exec( "UPDATE oj_ai_assignments SET state='closed' WHERE id=1" );
$db->insert(
	'oj_ai_submission_evaluations',
	array(
		'id'                            => 3,
		'public_id'                     => str_repeat( '3', 26 ),
		'submission_revision_public_id' => 'r3',
		'submission_revision_hash'      => 'rh',
		'state'                         => 'reviewed',
		'lock_version'                  => 1,
	)
);
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                       => 3,
		'submission_evaluation_id' => 3,
		'public_id'                => $review3,
		'content_hash'             => hash( 'sha256', $review3 ),
		'decision'                 => 'adjusted',
	)
);
$db->pdo->prepare( 'UPDATE oj_ai_submissions SET official_review_public_id=?,official_review_hash=? WHERE id=3' )->execute( array( $review3, hash( 'sha256', $review3 ) ) );
$sweep->process( 0, $clock );
ensure_record( 3 === count( $requests ), 'An official review without a confirmed score must not enqueue drafts.' );
$db->pdo->exec( 'UPDATE oj_ai_submission_evaluation_reviews SET official_score=0 WHERE id=3' );
$sweep->process( 0, $clock );
ensure_record( 5 === count( $requests ) && $requests[3][1] === $review3 && $requests[4][1] === $review3, 'Review after close must enqueue both for the newly confirmed submission.' );
$db->pdo->exec( 'UPDATE oj_ai_submissions SET official_review_public_id=NULL WHERE id=3' );
ensure_record( ! $rules->allows_run( 'queued-4', $later ), 'Withdrawn review must not execute.' );
$consent = false;
$off     = $configure( 'disable', $retry['version'] )['data']['automation'];
ensure_record( ! $off['enabled'] && ! $rules->allows_run( 'queued-3', $later ), 'Opt-out must block pending jobs even without AI consent.' );
$consent = true;
$configure( 'enable', $off['version'] );
ensure_record( ! $rules->allows_run( 'queued-3', $later ), 'Re-activation must not revive an old authorization.' );
$db->insert(
	'oj_ai_evaluation_runs',
	array(
		'public_id'      => 'manual',
		'correlation_id' => 'manual-correlation',
	)
);
ensure_record( $rules->allows_run( 'manual', $later ), 'Manual jobs must retain their original authorization path.' );
ensure_record( ! (int) $db->pdo->query( 'SELECT COUNT(*) FROM oj_ai_submission_release_revisions' )->fetchColumn(), 'No automatic publication.' );
echo "Assignment automation: opt-in, scope/consent, both trigger orders, draft preservation, dedup, retry, revocation and no publication passed.\n";
