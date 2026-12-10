<?php
/**
 * Exercise student archive guards against the real owned SQLite schema and queries.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
require __DIR__ . '/assignment-report.php';

use OJAI\Dashboard\Submission\Student\Infrastructure as Student;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_Result_Query;
use OJAI\Dashboard\Submission\Teacher\Port\Submission_Print_Source_Query_Port_Interface;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;

$public_id = static fn( string $letter ): string => str_repeat( $letter, 26 );
$pub       = $public_id( 'P' );
$sid       = $public_id( 'C' );
$file_id   = $public_id( 'F' );
$release   = $public_id( 'E' );
$hash      = str_repeat( 'a', 64 );
$db->insert(
	'oj_ai_worksheets',
	array(
		'id'    => 1,
		'state' => 'active',
	)
);
$db->insert(
	'oj_ai_assessment_projects',
	array(
		'id'    => 1,
		'state' => 'active',
	)
);
$db->insert(
	'oj_ai_assessment_project_worksheets',
	array(
		'project_id'   => 1,
		'worksheet_id' => 1,
	)
);
$db->pdo->exec(
	"UPDATE oj_ai_worksheet_publications SET public_id='$pub',worksheet_id=1,state='active',publication_hash='$hash';
	UPDATE oj_ai_assignments SET worksheet_publication_public_id='$pub',publication_hash='$hash',lock_version=0,due_at_utc='2026-01-01 00:00:00',closes_at_utc='2026-01-02 00:00:00';
	UPDATE oj_ai_assignment_targets SET public_id='" . $public_id( 'D' ) . "';
	UPDATE oj_ai_submissions SET public_id='$sid',lock_version=0,state='locked' WHERE id=1"
);
$db->insert(
	'oj_ai_submission_attachments',
	array(
		'submission_id'  => 1,
		'public_id'      => $public_id( 'G' ),
		'file_public_id' => $file_id,
	)
);
$db->insert(
	'oj_ai_submission_release_revisions',
	array(
		'public_id'                => $release,
		'submission_evaluation_id' => 1,
		'submission_review_id'     => 1,
		'content_hash'             => $hash,
		'state'                    => 'released',
	)
);
$db->pdo->exec(
	"UPDATE oj_ai_submissions SET current_release_public_id='$release',current_release_hash='$hash' WHERE id=1;
	UPDATE oj_ai_submission_evaluations SET submission_revision_hash='rh' WHERE id=1"
);
$canonical      = new Canonical_Json();
$assignments    = new Student\WordPress_Student_Assignment_Repository( $db, $canonical );
$submissions    = new Student\WordPress_Student_Submission_Query( $db, $canonical );
$attachments    = new Student\WordPress_Student_Attachment_Repository( $db, $canonical );
$worksheet_pdf  = new Student\WordPress_Own_Worksheet_Pdf_Source_Query( $db );
$print_source   = new class() implements Submission_Print_Source_Query_Port_Interface {
	/**
	 * Reject an unexpected original read after archive authorization failed.
	 *
	 * @param string $revision_id Requested immutable revision.
	 * @return array|null
	 * @throws LogicException If an archived request reaches private content.
	 */
	public function find_official_revision( string $revision_id ): ?array {
		throw new LogicException( 'Archived request reached original content.' );
	}
};
$submission_pdf = new Student\WordPress_Own_Submission_Pdf_Source_Query( $print_source, $db );
$results        = new WordPress_Submission_Result_Query( $canonical, $db );
$own_scope      = array(
	'type'            => 'class',
	'id'              => 'class-a',
	'label'           => '학급',
	'lifecycle_state' => 'active',
	'revision'        => 'context-r7',
	'attributes'      => array(),
);
$contexts       = array( 'class:class-a' => $own_scope );
$now            = '2026-12-06 00:00:00';
$before         = array();
foreach ( array( 'oj_ai_assignments', 'oj_ai_assignment_targets', 'oj_ai_submissions', 'oj_ai_submission_revisions', 'oj_ai_submission_evaluation_reviews', 'oj_ai_submission_release_revisions', 'oj_ai_worksheet_publications' ) as $table ) {
	$before[ $table ] = $db->pdo->query( "SELECT * FROM $table ORDER BY id" )->fetchAll( PDO::FETCH_ASSOC );
}
ensure_record( null !== $assignments->authorization_snapshot( $aid, 1 ), 'Active own assignment authorization succeeds' );
ensure_record( null !== $submissions->authorization_snapshot( $sid, 1 ), 'Active own submission authorization succeeds' );
ensure_record( null !== $attachments->find_by_file_public_id( $sid, 1, $file_id ), 'Active own attachment metadata is readable' );
ensure_record( null !== $worksheet_pdf->find_available( 1, $aid, $now ), 'Active own worksheet PDF source is readable' );
ensure_record( null !== $results->authorization_snapshot( $release, 1 ), 'Active own published result authorization succeeds' );
foreach ( array( 'oj_ai_assessment_projects', 'oj_ai_worksheets' ) as $archive_table ) {
	$db->pdo->exec( "UPDATE $archive_table SET state='archived' WHERE id=1" );
	ensure_record( null === $assignments->authorization_snapshot( $aid, 1 ) && null === $assignments->find_for_actor( $aid, 1, $own_scope, $now ), 'Archive hides direct assignment authorization and body' );
	ensure_record( array() === $assignments->list_for_actor( 1, $contexts, '', 20, $now )['items'], 'Archive is filtered before the native student list projection' );
	ensure_record( null === $submissions->authorization_snapshot( $sid, 1 ) && null === $submissions->find_for_actor( $sid, 1, $own_scope, $now ), 'Archive hides direct own-submission authorization and content' );
	ensure_record( null === $attachments->find_by_file_public_id( $sid, 1, $file_id ), 'Archive hides own attachment metadata' );
	ensure_record( null === $worksheet_pdf->find_available( 1, $aid, $now ) && null === $submission_pdf->find_current_official( 1, $sid ), 'Archive hides worksheet and submission PDF before original content is read' );
	ensure_record( null === $results->authorization_snapshot( $release, 1 ) && null === $results->find_current_for_actor( $release, 1, $own_scope ), 'Archive hides native result and result-PDF source authorization' );
	$db->pdo->exec( "UPDATE $archive_table SET state='active' WHERE id=1" );
	ensure_record( null !== $assignments->authorization_snapshot( $aid, 1 ) && null !== $results->authorization_snapshot( $release, 1 ), 'Restore recovers the same assigned and published bindings' );
}
ensure_record( null === $assignments->authorization_snapshot( $aid, 99 ) && null === $results->authorization_snapshot( $release, 99 ), 'Restore cannot grant an external student access' );
foreach ( $before as $table => $rows ) {
	ensure_record( $rows === $db->pdo->query( "SELECT * FROM $table ORDER BY id" )->fetchAll( PDO::FETCH_ASSOC ), 'Archive read guards preserve immutable native records: ' . $table );
}
echo "Worksheet archive: native assignment/submission/attachment/result/PDF SQL guards, restore and immutable snapshot preservation passed.\n";
