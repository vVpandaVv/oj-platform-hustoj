<?php
/**
 * Native assignment roster regression against the real owned SQLite schema.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use OJAI\Dashboard\Security\Addon_Capabilities as Caps;

require __DIR__ . '/assessment-workflow-source.php';

$roster_checks = $checks;
$saved_caps    = $policy->caps;
$policy->caps  = array( Caps::VIEW_WORKSPACE, Caps::VIEW_REPORTS );
$add_target    = static function ( int $student ) use ( $db, $canonical ): void {
	$display = $canonical->encode( array( 'display_name' => '원배정 학생 ' . $student ) );
	$db->insert(
		'oj_ai_assignment_targets',
		array(
			'id'                       => 100 + $student,
			'public_id'                => str_pad( (string) ( 100 + $student ), 26, '0', STR_PAD_LEFT ),
			'assignment_id'            => 1,
			'learner_user_id'          => $student,
			'state'                    => 'active',
			'target_type'              => 'group',
			'target_context_id'        => 'group:5',
			'target_context_revision'  => 'r7',
			'display_snapshot_schema'  => 'oj_ai.assignment_target_display',
			'display_snapshot_version' => 1,
			'display_snapshot_json'    => $display,
			'display_snapshot_hash'    => hash( 'sha256', $display ),
		)
	);
};
$add_target( 4 );
$read_context = array_replace( $context, array( 'student' => 0 ) );
$record       = $loader( 42, $read_context, 'read' );
verify_workflow( array( 1, 2, 4 ) === array_column( $record['metadata']['students'], 'id' ), 'Report-only reader sees the stored active assignee who is absent from the current public group roster.' );
verify_workflow( '원배정 학생 4' === $record['metadata']['students'][2]['name'], 'Use the hash-checked assignment display snapshot, not an invented name or per-student core query.' );
verify_workflow( array( 'id', 'name' ) === array_keys( $record['metadata']['students'][2] ), 'Roster metadata contains only the assigned identity and display name.' );
verify_workflow( false === $record['metadata']['canReadGrading'] && false === $record['metadata']['canReadSubmission'], 'Seeing the original roster does not grant grading or raw submission permissions.' );
foreach ( range( 100, 150 ) as $student ) {
	$add_target( $student );
}
$assignment = $normal->assignment( $id );
$before     = $db->reads;
$first      = $normal->assigned_roster( $assignment, array() );
verify_workflow( 1 === $db->reads - $before && 50 === count( $first['students'] ) && '' !== $first['nextRosterCursor'], 'Fifty displayed targets come from one bounded owned metadata SQL read, without student-detail N+1.' );
$next_context = array(
	'rosterCursor'   => $first['nextRosterCursor'],
	'rosterRevision' => $first['rosterRevision'],
);
$second       = $normal->assigned_roster( $assignment, $next_context );
verify_workflow( 4 === count( $second['students'] ) && '' === $second['nextRosterCursor'], 'The cursor page includes all remaining assigned targets exactly once.' );
verify_workflow( 54 === count( array_unique( array_column( array_merge( $first['students'], $second['students'] ), 'id' ) ) ), 'Repeated cursor traversal neither omits nor duplicates targets.' );
reject_workflow( fn() => $normal->assigned_roster( $assignment, array_replace( $next_context, array( 'rosterCursor' => str_pad( '9999', 26, '0', STR_PAD_LEFT ) ) ) ), 'A foreign deployment cursor cannot be used as this assignment cursor.' );
$db->pdo->exec( "UPDATE oj_ai_assignment_targets SET state='revoked' WHERE learner_user_id=4" );
reject_workflow( fn() => $normal->assigned_roster( $assignment, $next_context ), 'A target revocation invalidates the previous roster revision rather than producing a partial success.' );
$fresh = $normal->assigned_roster( $assignment, array() );
verify_workflow( ! in_array( 4, array_column( $fresh['students'], 'id' ), true ), 'Revoked targets are excluded from the next complete roster.' );
reject_workflow(
	fn() => $loader->scopes(
		42,
		array(
			'context_type'     => 'group',
			'context_id'       => 'group:6',
			'context_revision' => 'r7',
		)
	),
	'Original assignment roster discovery still rejects an unauthorized group.'
);
$policy->caps = $saved_caps;
echo 'Native participant roster: ' . (int) ( $checks - $roster_checks ) . " additional checks passed.\n";
