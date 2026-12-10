<?php
/**
 * Exercise worksheet workspace projections, grading and access using synthetic records.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
require __DIR__ . '/assignment-report.php';
use OJAI\Dashboard\Platform\Learning_Workspace as Workspace;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Decision, Access_Policy_Request, Context_Authorization_Result};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Result_Projection as Projection;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Assessment\Project\Infrastructure\Worksheet_Gradebook_Mode as Mode;

/**
 * Convert UTC deadlines to the fixture school timezone.
 *
 * @param string $utc UTC date and time.
 * @return string Local date and time.
 */
function get_date_from_gmt( $utc ) {
	return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Asia/Seoul' ) )->format( 'Y-m-d H:i:s' );
}
$wpdb = $db;
Workspace::connect(
	new class() implements Access_Policy_Port_Interface {
		/**
		 * Grant the synthetic teacher and learner their respective group scopes.
		 *
		 * @param Access_Policy_Request $r Requested action and scope.
		 * @return Access_Policy_Decision Fixture policy decision.
		 */
		public function authorize( Access_Policy_Request $r ): Access_Policy_Decision {
			$c       = $r->context();
			$teacher = 42 === $r->actor_user_id() && 'report' === $c->operation() && $r->required_capabilities() === array( Caps::VIEW_REPORTS );
			$self    = 1 === $r->actor_user_id() && 'participate' === $c->operation() && 1 === $c->learner_user_id() && $r->required_capabilities() === array( Caps::PARTICIPATE );
			if ( ( ! $teacher && ! $self ) || 'group' !== $c->type() || 'group:5' !== $c->id() ) {
				return Access_Policy_Decision::denied( 403, 'denied', $r->correlation_id() );
			}
			return Access_Policy_Decision::allowed( $r->correlation_id(), Context_Authorization_Result::allowed( 'group', 'group:5', 'active', 'context-r7', $teacher ? 'owner' : 'member' ) );
		}
	}
);
$id = static fn( $n )=>str_pad( (string) $n, 26, '0', STR_PAD_LEFT );
$db->insert(
	'oj_ai_worksheets',
	array(
		'id'        => 1,
		'public_id' => $id( 100 ),
		'state'     => 'active',
	)
);
$db->pdo->exec(
	"UPDATE oj_ai_assignments SET context_type='group',context_id='group:5',due_at_utc='2020-01-01 19:00:00';
	UPDATE oj_ai_worksheet_publications SET worksheet_id=1,state='active';
	UPDATE oj_ai_submissions SET state='submitted';
	UPDATE oj_ai_assignment_targets SET target_type='group',target_context_id='group:5',target_context_revision='context-r7'"
);
$update     = static function ( $table, $values, $pk = 1 ) use ( $db ) {
	$set = implode( ',', array_map( static fn( $key )=>$key . '=?', array_keys( $values ) ) );
	$db->pdo->prepare( "UPDATE $table SET $set WHERE id=?" )->execute( array( ...array_values( $values ), $pk ) );
};
$reviewHash = hash( 'sha256', 'review' );
$update(
	'oj_ai_submissions',
	array(
		'public_id'                 => $id( 201 ),
		'official_review_public_id' => $id( 202 ),
		'official_review_hash'      => $reviewHash,
	)
);
$update( 'oj_ai_submission_evaluations', array( 'public_id' => $id( 203 ) ) );
$update(
	'oj_ai_submission_evaluation_reviews',
	array(
		'public_id'    => $id( 202 ),
		'content_hash' => $reviewHash,
	)
);
$GLOBALS['g4_note_revision_rest_actor'] = 42;
$q                                      = array(
	'scope'     => 'assessments',
	'teacher'   => true,
	'actor_id'  => 42,
	'class_id'  => 1,
	'group_ids' => array( 5, 6 ),
	'ref'       => '',
	'offset'    => 0,
	'limit'     => 50,
);
$ask                                    = static fn( $change = array() )=>Workspace::query( array_replace( $q, $change ) );
$statusViews                            = array( 'submissions', 'teacher_today' );
$checkStatus                            = static function ( int $student, string $state ) use ( $ask, $db, $statusViews ) {
	$GLOBALS['g4_note_revision_rest_actor'] = 42;
	foreach ( $statusViews as $view ) {
		$before = $db->selects;
		$page   = $ask(
			array(
				'view'   => $view,
				'offset' => $student - 1,
				'limit'  => 1,
			)
		);
		ensure_record(
			$db->selects === $before + 1 && 1 === count( $page ) && $page[0]['student_id'] === $student && $page[0]['state'] === $state,
			$view . ': one scoped status row in one SELECT (expected ' . $state . ')'
		);
		ensure_record(
			! array_diff( array_keys( $page[0] ), array( 'ref', 'title', 'kind', 'group_id', 'url', 'due_at', 'student_id', 'state' ) ),
			$view . ': provider returned grading fields'
		);
		$sql = $db->last_select;
		ensure_record(
			! preg_match( '/evaluation_results|score_overrides|draft_score|candidate_score|SELECT MAX\(|SELECT ev\.id/i', $sql )
			&& ! str_contains( substr( $sql, 0, strpos( $sql, ' FROM ' ) ), 'official_score' ),
			$view . ': status selected grading details'
		);
		// Inspect the executed SQL projection too, before the provider constructs its response.
		$raw = $db->pdo->query( $sql )->fetch( PDO::FETCH_ASSOC );
		if ( $raw['submitted'] ) {
			ensure_record(
				! array_key_exists( 'official_score', $raw ) && null === ( $raw['grading_schema_json'] ?? null )
				&& null === ( $raw['non_submission_grade_json'] ?? null ) && null === ( $raw['exception_policy_json'] ?? null ),
				$view . ': submission fetched private score profiles'
			);
		}
	}
};
$rows                                   = $ask();
ensure_record( 4 === count( $rows ) && '2020-01-02 04:00:00' === $rows[0]['due_at'], 'active target roster and local deadline' );
ensure_record(
	'confirmed' === $rows[0]['state'] && 0.0 === $rows[0]['score'] && $rows[0]['rubric'][0] === array(
		'label'     => '해석',
		'score'     => 0.0,
		'max_score' => 5.0,
	),
	'confirmed zero and teacher rubric'
);
ensure_record( 'submitted' === $rows[2]['state'] && 'not_submitted' === $rows[3]['state'] && ! array_key_exists( 'score', $rows[3] ), 'missing is not zero' );
$checkStatus( 1, 'confirmed' );
// Use the same per-site options table for teacher saves and the joined gradebook read.
if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Read a worksheet option from the SQLite fixture.
	 *
	 * @param string $name Option name.
	 * @param mixed  $default Value returned when absent.
	 * @return mixed Stored value or the supplied default.
	 */
	function get_option( $name, $default = false ) {
		global $wpdb;
		$stmt = $wpdb->pdo->prepare( 'SELECT option_value FROM wp_fixture_options WHERE option_name=?' );
		$stmt->execute( array( $name ) );
		$value = $stmt->fetchColumn();
		return false === $value ? $default : $value;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Persist a worksheet mode in the site options fixture.
	 *
	 * @param string    $name Option name.
	 * @param mixed     $value Option value.
	 * @param bool|null $autoload Requested autoload flag.
	 * @return bool Whether the write succeeded.
	 */
	function update_option( $name, $value, $autoload = null ) {
		global $wpdb;
		ensure_record( false === $autoload, 'Worksheet modes must not autoload on every request' );
		return $wpdb->pdo->prepare( 'INSERT OR REPLACE INTO wp_fixture_options VALUES (?,?)' )->execute( array( $name, $value ) );
	}
}
$db->pdo->beginTransaction();
$sheet = $id( 90 );
$db->insert(
	'oj_ai_worksheets',
	array(
		'id'        => 2,
		'public_id' => $sheet,
		'state'     => 'active',
	)
);
$db->insert(
	'oj_ai_worksheet_publications',
	array(
		'id'               => 2,
		'worksheet_id'     => 2,
		'state'            => 'active',
		'public_id'        => 'writing-pub',
		'publication_hash' => 'wh',
	)
	+ json_pair(
		'grading_schema',
		array(
			'payload' => array(
				'bindings' => array(),
				'rubric'   => array( 'total_points' => '0.0000' ),
			),
		)
	)
);
$update(
	'oj_ai_assignments',
	array(
		'public_id'                       => $id( 10 ),
		'worksheet_publication_public_id' => 'writing-pub',
		'publication_hash'                => 'wh',
	),
	2
);
$db->insert(
	'oj_ai_assignment_targets',
	array(
		'assignment_id'           => 2,
		'learner_user_id'         => 1,
		'state'                   => 'active',
		'target_type'             => 'group',
		'target_context_id'       => 'group:5',
		'target_context_revision' => 'context-r7',
	)
);
ensure_record( $ask( array( 'limit' => 1 ) ) === array( $rows[0] ) && 2 === count( $ask( array( 'scope' => 'choices' ) ) ), 'Automatic writing-only sheet before exam does not consume the gradebook page' );
$db->insert(
	'oj_ai_assessment_projects',
	array(
		'id'    => 1,
		'state' => 'archived',
	)
);
$db->insert(
	'oj_ai_assessment_project_worksheets',
	array(
		'project_id'   => 1,
		'worksheet_id' => 2,
	)
);
$candidate = array(
	'scope' => 'resolve',
	'ref'   => 'worksheet:' . $id( 10 ),
	'view'  => 'link_candidate',
);
$reader    = array(
	'scope' => 'resolve',
	'ref'   => $candidate['ref'],
);
$listed    = static fn() => array_column(
	$ask(
		array(
			'scope' => 'choices',
			'limit' => 1,
		)
	),
	'ref'
);
ensure_record(
	$listed() === array( 'worksheet:' . $aid ) && ! $ask( $candidate ) && $ask( $reader ) !== array()
	&& $ask() === $rows,
	'Archived project filtered before pagination and new-link validation, without hiding existing links or grades'
);
$update( 'oj_ai_assessment_projects', array( 'state' => 'draft' ) );
ensure_record( $listed() === array( $candidate['ref'] ) && $ask( $candidate ) !== array(), 'Restoring the parent restores the candidate' );
$update( 'oj_ai_worksheets', array( 'state' => 'archived' ), 2 );
ensure_record(
	$listed() === array( 'worksheet:' . $aid ) && ! $ask( $candidate ) && $ask( $reader ) !== array(),
	'Archiving the worksheet alone also blocks a stale new selection, not its deployed assignment'
);
$update( 'oj_ai_worksheets', array( 'state' => 'active' ), 2 );
ensure_record( $listed() === array( $candidate['ref'] ), 'Restoring the worksheet does not require re-deployment' );
$update( 'oj_ai_worksheets', array( 'state' => 'archived' ) );
ensure_record( $ask() === $rows && 1 === count( $ask( array( 'scope' => 'choices' ) ) ), 'Archived graded source retains the same historical teacher scores' );
$GLOBALS['g4_note_revision_rest_actor'] = 1;
ensure_record(
	0 === count(
		$ask(
			array(
				'actor_id' => 1,
				'teacher'  => false,
				'scope'    => 'resolve',
				'ref'      => 'worksheet:' . $aid,
			)
		)
	),
	'Archived worksheet hides the existing student link without changing teacher history'
);
$GLOBALS['g4_note_revision_rest_actor'] = 42;
$update( 'oj_ai_worksheets', array( 'state' => 'active' ) );
ensure_record( 'graded' === Mode::save( $sheet, 'graded' ) && 'not_submitted' === $ask( array( 'limit' => 1 ) )[0]['state'] && ! isset( $ask( array( 'limit' => 1 ) )[0]['score'] ), 'Explicitly graded assessment with no submissions or marks' );
Mode::save( $id( 100 ), 'writing' );
ensure_record( 1 === count( $ask() ) && $ask()[0]['ref'] === 'worksheet:' . $id( 10 ), 'Writing override excludes all targets even with existing confirmed marks' );
$columnQuery   = array( 'view' => 'gradebook_candidates' );
$selectedQuery = array( 'view' => 'gradebook_selected' );
$columns       = $ask( $columnQuery );
ensure_record(
	array_column( $columns, 'ref' ) === array( 'worksheet:' . $id( 10 ), 'worksheet:' . $aid )
	&& array_column( $columns, 'gradebook_default' ) === array( true, false ),
	'Teacher column candidates include graded and writing deployments with separate automatic defaults'
);
foreach ( $columns as $column ) {
	ensure_record(
		! array_diff( array_keys( $column ), array( 'ref', 'title', 'kind', 'group_id', 'url', 'due_at', 'gradebook_default' ) )
		&& is_bool( $column['gradebook_default'] ) && str_contains( $column['url'], '/reports?' ),
		'Column candidates contain only teacher metadata, never student states or grades'
	);
}
ensure_record(
	! preg_match( '/assignment_targets|oj_ai_submissions|submission_evaluation|release_revisions|non_submission_grade/i', $db->last_select ),
	'Column candidate query does not read student targets, submissions, marks or releases'
);
$selectedRows = $ask( $selectedQuery );
ensure_record(
	5 === count( $selectedRows ) && ! isset( $selectedRows[0]['score'] )
	&& array_values( array_filter( $selectedRows, static fn( $row ) => 'worksheet:' . $aid === $row['ref'] ) ) === $rows
	&& 'writing' === Mode::read( $id( 100 ) ) && 'graded' === Mode::read( $sheet ),
	'Explicit selection reads the original writing-mode confirmed zero and rubric without changing modes or inventing blank scores'
);
ensure_record(
	$ask( array( 'scope' => 'choices' ) + $columnQuery ) === $ask( array( 'scope' => 'choices' ) )
	&& $ask( array( 'scope' => 'choices' ) + $selectedQuery ) === $ask( array( 'scope' => 'choices' ) ),
	'Gradebook hints do not alter the class-material choices contract'
);
Mode::save( $sheet, 'auto' );
ensure_record( array( false, false ) === array_column( $ask( $columnQuery ), 'gradebook_default' ), 'Automatic writing-only schema remains optional in the column list' );
$grading = $db->pdo->query( 'SELECT grading_schema_json FROM oj_ai_worksheet_publications WHERE id=2' )->fetchColumn();
foreach ( array(
	array( null, false ),
	array( '{"payload":{"bindings":[],"rubric":{"total_points":"2.0000"}}}', true ),
	array( '{"payload":{"bindings":[{"criterion_id":"c"}],"rubric":{"total_points":"0.0000"}}}', true ),
) as [ $schema, $default ] ) {
	$update( 'oj_ai_worksheet_publications', array( 'grading_schema_json' => $schema ), 2 );
	ensure_record( $default === $ask( $columnQuery )[0]['gradebook_default'], 'Candidate automatic default follows the original binding or positive-points classification' );
}
$update( 'oj_ai_worksheet_publications', array( 'grading_schema_json' => $grading ), 2 );
Mode::save( $sheet, 'graded' );
$db->pdo->exec( "UPDATE oj_ai_assignment_targets SET state='removed' WHERE assignment_id=2" );
ensure_record(
	2 === count( $ask( $columnQuery ) ) && 1 === count( $ask( $columnQuery + array( 'limit' => 1 ) ) )
	&& $ask(
		$columnQuery + array(
			'offset' => 1,
			'limit'  => 1,
		)
	)[0]['ref'] === 'worksheet:' . $aid
	&& $ask( $selectedQuery ) === $rows,
	'A deployment with no active targets remains selectable and paginates by assignment; it creates no student score rows'
);
$update( 'oj_ai_worksheets', array( 'state' => 'archived' ), 2 );
$update( 'oj_ai_assessment_projects', array( 'state' => 'archived' ) );
ensure_record( 2 === count( $ask( $columnQuery ) ) && ! $ask( $candidate ), 'Already deployed archived source remains a gradebook column while new class links stay blocked' );
foreach ( array(
	array( 'oj_ai_assignments', 'state', 'withdrawn', 'closed' ),
	array( 'oj_ai_assignments', 'context_revision', 'old-revision', 'context-r7' ),
	array( 'oj_ai_assignments', 'publication_hash', 'mismatched-hash', 'wh' ),
	array( 'oj_ai_worksheet_publications', 'state', 'retired', 'active' ),
) as [ $table, $field, $bad, $good ] ) {
	$update( $table, array( $field => $bad ), 2 );
	ensure_record( array_column( $ask( $columnQuery ), 'ref' ) === array( 'worksheet:' . $aid ), 'Candidate preserves native deployment, publication hash and group revision checks' );
	$update( $table, array( $field => $good ), 2 );
}
$update( 'oj_ai_worksheets', array( 'state' => 'active' ), 2 );
$update( 'oj_ai_assessment_projects', array( 'state' => 'draft' ) );
$db->pdo->exec( "UPDATE oj_ai_assignment_targets SET state='active' WHERE assignment_id=2" );
ensure_record( 5 === count( $ask( array( 'view' => 'teacher_today' ) ) ) && 5 === count( $ask( array( 'view' => 'submissions' ) ) ), 'Deadlines and submission tracking retain all worksheets' );
$GLOBALS['g4_note_revision_rest_actor'] = 1;
$learner                                = array(
	'teacher'  => false,
	'actor_id' => 1,
);
ensure_record( 1 === count( $ask( $learner ) ) && 2 === count( $ask( $learner + array( 'view' => 'today' ) ) ), 'Student grades filtered but tasks preserved' );
ensure_record(
	$ask( $learner + $columnQuery ) === $ask( $learner ) && $ask( $learner + $selectedQuery ) === $ask( $learner ),
	'Learners cannot use teacher gradebook hints to expose writing-mode results or private fields'
);
$GLOBALS['g4_note_revision_rest_actor'] = 42;
foreach ( array( $columnQuery, $selectedQuery ) as $hint ) {
	$before = $db->selects;
	ensure_record( ! $ask( $hint + array( 'group_ids' => array( 6 ) ) ) && $before === $db->selects, 'Gradebook hints cannot bypass the current group report permission' );
	$GLOBALS['g4_note_revision_rest_actor'] = 43;
	ensure_record( ! $ask( $hint ) && ! $ask( $hint + array( 'actor_id' => 43 ) ) && $before === $db->selects, 'Gradebook hints cannot spoof the signed-in actor or grant report access' );
	$GLOBALS['g4_note_revision_rest_actor'] = 42;
}
Mode::save( $sheet, 'auto' );
Mode::save( $id( 100 ), 'graded' );
ensure_record( 'graded' === Mode::read( $id( 100 ) ) && $ask() === $rows, 'Restoring grading restores original confirmed zero, rubric and targets' );
$db->pdo->rollBack();
echo "Worksheet designation: automatic, writing, graded, round trip, pagination, tasks and score privacy passed.\n";
$db->pdo->beginTransaction();
// Reuse learner 1's pinned revision. Bulk AI marks a result for review; manual prepare has no candidate.
$update(
	'oj_ai_submissions',
	array(
		'official_review_public_id' => null,
		'official_review_hash'      => null,
	)
);
$update(
	'oj_ai_submission_evaluations',
	array(
		'state'                           => 'review_required',
		'worksheet_publication_public_id' => 'pub',
		'publication_hash'                => 'pub-hash',
		'updated_at_utc'                  => '2026-01-01 09:00:00',
	)
);
$db->pdo->exec( 'DELETE FROM oj_ai_submission_evaluation_reviews WHERE id=1' );
$result = array(
	'submission_evaluation_id' => 1,
	'maximum_score'            => '5.0000',
	'candidate_score'          => '3.5000',
	'abstained'                => 0,
	'safety_flagged'           => 0,
);
$db->insert( 'oj_ai_submission_evaluation_results', array( 'id' => 1 ) + $result );
$checkScore = static function ( bool $teacher, string $state, ?float $score, string $case ) use ( $ask, $db ) {
	$GLOBALS['g4_note_revision_rest_actor'] = $teacher ? 42 : 1;
	$before                                 = $db->selects;
	$page                                   = $ask(
		array(
			'teacher'  => $teacher,
			'actor_id' => $teacher ? 42 : 1,
		)
	);
	ensure_record( array_column( $page, 'student_id' ) === ( $teacher ? array( 1, 2, 3, 4 ) : array( 1 ) ) && $db->selects === $before + 1, 'One SELECT, one row per authorized target: ' . $case );
	$row = $page[0];
	ensure_record(
		$row['state'] === $state && ( $row['score'] ?? null ) === $score
		&& ( null !== $score ? 5.0 === ( $row['max_score'] ?? null ) : ! array_intersect_key( $row, array_flip( array( 'score', 'max_score', 'rubric' ) ) ) ),
		$case . ': expected ' . $state . '/' . json_encode( $score ) . ', got ' . $row['state'] . '/' . json_encode( $row['score'] ?? null )
	);
	return $row;
};
$checkScore( true, 'draft', 3.5, 'bulk AI candidate before approval' );
$checkScore( false, 'submitted', null, 'student before approval' );
foreach ( array( 'abstained', 'safety_flagged' ) as $flag ) {
	$update( 'oj_ai_submission_evaluation_results', array( $flag => 1 ) );
	$checkScore( true, 'submitted', null, 'no usable AI candidate: ' . $flag );
	$update( 'oj_ai_submission_evaluation_results', array( $flag => 0 ) );
}
$update(
	'oj_ai_submission_evaluation_results',
	array(
		'candidate_score' => null,
		'abstained'       => 1,
	)
);
$checkScore( true, 'submitted', null, 'blank manual score sheet is not zero' );
$review = array(
	'submission_evaluation_id'        => 1,
	'submission_evaluation_result_id' => 1,
	'decision'                        => 'draft',
	'review_no'                       => 1,
	'public_id'                       => $id( 202 ),
	'content_hash'                    => $reviewHash,
	'official_score'                  => '0.0000',
)
	+ json_pair(
		'score_overrides',
		array(
			'items' => array(
				array(
					'criterion_id'    => 'c',
					'official_points' => '0.0000',
					'maximum_points'  => '5.0000',
				),
			),
		)
	);
$db->insert( 'oj_ai_submission_evaluation_reviews', array( 'id' => 1 ) + $review );
$draft = $checkScore( true, 'draft', 0.0, 'manual save before approval' );
$checkStatus( 1, 'submitted' );
ensure_record(
	$draft['rubric'] === array(
		array(
			'label'     => '해석',
			'score'     => 0.0,
			'max_score' => 5.0,
		),
	),
	'Teacher draft rubric belongs to the saved review'
);
$checkScore( false, 'submitted', null, 'student after private manual save' );
foreach ( array( null, ...$statusViews ) as $view ) {
	$before                                 = $db->selects;
	$GLOBALS['g4_note_revision_rest_actor'] = 43;
	ensure_record(
		! $ask(
			array(
				'view'     => $view,
				'actor_id' => 43,
			)
		) && ! $ask(
			array(
				'view'     => $view,
				'actor_id' => 42,
			)
		),
		'Ungrantable report or spoofed actor'
	);
	$GLOBALS['g4_note_revision_rest_actor'] = 42;
	ensure_record(
		! $ask(
			array(
				'view'      => $view,
				'group_ids' => array( 6 ),
			)
		) && $db->selects === $before,
		'No grade SQL for denied teacher, actor or group'
	);
}
$db->insert(
	'oj_ai_submission_evaluation_results',
	array(
		'id'              => 2,
		'candidate_score' => '4.0000',
	) + $result
);
$checkScore( true, 'draft', 4.0, 'a draft for an older result cannot replace the new candidate' );
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 3,
		'review_no'                       => 2,
		'submission_evaluation_result_id' => 2,
		'public_id'                       => $id( 205 ),
		'decision'                        => 'rejected',
		'official_score'                  => null,
	) + $review
);
$checkScore( true, 'submitted', null, 'rejected result is not a grade' );
$update( 'oj_ai_submission_evaluation_reviews', array( 'decision' => 'withdrawn' ), 3 );
$checkScore( true, 'submitted', null, 'withdrawal cannot revive an earlier draft' );
$db->insert(
	'oj_ai_submission_evaluations',
	array(
		'id'                              => 3,
		'public_id'                       => $id( 206 ),
		'submission_revision_public_id'   => 'r1',
		'submission_revision_hash'        => 'rh',
		'state'                           => 'review_required',

		'worksheet_publication_public_id' => 'pub',

		'publication_hash'                => 'pub-hash',

		'updated_at_utc'                  => '2026-01-02 09:00:00',
	)
);
$db->insert(
	'oj_ai_submission_evaluation_results',
	array(
		'id'                       => 3,
		'submission_evaluation_id' => 3,
		'candidate_score'          => '2.0000',
	) + $result
);
$checkScore( true, 'draft', 2.0, 'latest current evaluation only' );
$update( 'oj_ai_submission_evaluations', array( 'state' => 'queued' ), 3 );
$checkScore( true, 'submitted', null, 'retry in progress has no mark' );
$db->pdo->exec( 'DELETE FROM oj_ai_submission_evaluation_reviews WHERE id=3' );
$update( 'oj_ai_submission_evaluations', array( 'state' => 'review_required' ), 3 );
$update(
	'oj_ai_submissions',
	array(
		'official_review_public_id' => $id( 202 ),
		'official_review_hash'      => $reviewHash,
	)
);
$update( 'oj_ai_submission_evaluations', array( 'state' => 'reviewed' ) );
$update( 'oj_ai_submission_evaluation_reviews', array( 'submission_evaluation_result_id' => 2 ) );
foreach ( array( 'accepted', 'adjusted' ) as $decision ) {
	$update( 'oj_ai_submission_evaluation_reviews', array( 'decision' => $decision ) );
	$checkScore( true, 'confirmed', 0.0, $decision . ' official pointer wins over newer AI evaluation' );
	$checkScore( false, 'submitted', null, 'approval alone is not release: ' . $decision );
}
$update( 'oj_ai_submissions', array( 'official_review_hash' => 'wrong' ) );
$checkScore( true, 'submitted', null, 'broken official pin does not fall back to a candidate' );
// Withdrawal advances the official evaluation and clears the pointer atomically. Timestamps have second precision.
$update(
	'oj_ai_submissions',
	array(
		'official_review_public_id' => null,
		'official_review_hash'      => null,
	)
);
$stamp = '2026-01-02 09:00:00';
$update(
	'oj_ai_submission_evaluations',
	array(
		'state'          => 'review_required',
		'updated_at_utc' => $stamp,
	)
);
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 4,
		'public_id'                       => $id( 207 ),
		'review_no'                       => 2,
		'submission_evaluation_result_id' => 2,
		'decision'                        => 'withdrawn',

		'official_score'                  => null,

		'score_overrides_json'            => null,

		'score_overrides_hash'            => null,

		'created_at_utc'                  => $stamp,
	) + $review
);
$checkScore( true, 'submitted', null, 'withdrawn adjustment wins over a sibling AI candidate in the same second' );
// Rejecting a saved draft appends a review without touching the evaluation's updated_at_utc.
$update( 'oj_ai_submission_evaluations', array( 'updated_at_utc' => '2026-01-02 09:00:30' ), 3 );
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 5,
		'public_id'                       => $id( 208 ),
		'review_no'                       => 3,
		'submission_evaluation_result_id' => 2,
		'decision'                        => 'draft',
		'official_score'                  => '1.0000',
		'created_at_utc'                  => '2026-01-02 09:01:00',
	)
	+ json_pair(
		'score_overrides',
		array(
			'items' => array(
				array(
					'criterion_id'    => 'c',
					'official_points' => '1.0000',
					'maximum_points'  => '5.0000',
				),
			),
		)
	) + $review
);
$checkScore( true, 'draft', 1.0, 'latest saved teacher decision wins over pre-existing AI candidate' );
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 6,
		'public_id'                       => $id( 209 ),
		'review_no'                       => 4,
		'submission_evaluation_result_id' => 2,
		'decision'                        => 'rejected',

		'official_score'                  => null,

		'score_overrides_json'            => null,

		'score_overrides_hash'            => null,

		'created_at_utc'                  => '2026-01-02 09:02:00',
	) + $review
);
$checkScore( true, 'submitted', null, 'rejecting the draft cannot revive either AI candidate' );
$checkScore( false, 'submitted', null, 'student after withdrawn or rejected score' );
$update(
	'oj_ai_submission_evaluations',
	array(
		'state'          => 'cancelled',
		'updated_at_utc' => '2026-01-02 09:03:00',
	),
	3
);
$checkScore( true, 'submitted', null, 'cancelled evaluation cannot fall back to prior drafts or candidates' );
$update(
	'oj_ai_submissions',
	array(
		'official_review_public_id'   => null,
		'official_review_hash'        => null,
		'official_revision_public_id' => 'new-answer',
	)
);
$db->insert(
	'oj_ai_submission_revisions',
	array(
		'submission_id' => 1,
		'public_id'     => 'new-answer',
		'content_hash'  => 'new-hash',
	)
);
$checkScore( true, 'submitted', null, 'resubmission does not inherit prior marks' );
$db->pdo->rollBack();
echo "Worksheet teacher scores: bulk candidate 3.5, saved manual zero, confirmed precedence, retry and student isolation passed.\n";
$GLOBALS['g4_note_revision_rest_actor'] = 42;
ensure_record(
	$ask(
		array(
			'limit'  => 1,
			'offset' => 2,
		)
	) === array( $rows[2] ),
	'assessment page'
);
$choices = $ask( array( 'scope' => 'choices' ) );
$ref     = $choices[0]['ref'];
$db->pdo->beginTransaction();
$canonical     = new Canonical_Json();
$hash          = hash( 'sha256', 'synthetic pinned publication' );
$publicProfile = static function ( array $item ) use ( $canonical, $hash ) {
	$schema  = 'oj_ai.student_response_schema';
	$payload = array( 'items' => array( $item ) );
	$encoded = $canonical->encode(
		array(
			'schema_id'         => $schema,
			'schema_version'    => '1.0.0',
			'projector_version' => '1.0.0',
			'source_hash'       => $hash,
			'payload'           => $payload,

			'payload_hash'      => hash(
				'sha256',
				$canonical->encode( $payload )
			),
		)
	);
	return array(
		'response_schema_schema'  => $schema,
		'response_schema_version' => 1,
		'response_schema_json'    => $encoded,
		'response_schema_hash'    => hash( 'sha256', $encoded ),
	);
};
$question      = array(
	'response_id' => 'q1',
	'kind'        => 'short_text',
	'label'       => 'Explain <orbit> & time',
	'help_text'   => 'omit',
);
$update(
	'oj_ai_assignments',
	array(
		'state'            => 'open',
		'opens_at_utc'     => null,
		'closes_at_utc'    => '2099-05-20 12:00:00',
		'publication_hash' => $hash,
	)
);
$update(
	'oj_ai_worksheet_publications',
	array(
		'content_hash'     => $hash,
		'publication_hash' => $hash,
	) + $publicProfile( $question )
);
$preview = static fn( $group = 5 )=>Workspace::class_preview( 42, $group, substr( $ref, strlen( 'worksheet:' ) ) );
ensure_record( $preview()['labels'] === array( $question['label'] ) && ! preg_match( '/grading_schema|oj_ai_submissions|student_document/i', $db->last_select ), 'Read only pinned published question labels without teacher or learner records' );
ensure_record(
	null === $preview( 6 ) && ! isset(
		$ask(
			array(
				'scope'   => 'resolve',
				'ref'     => $ref,
				'preview' => true,
			)
		)[0]['labels']
	),
	'Preview requires its authorized group and is not a provider flag'
);
$update( 'oj_ai_assignments', array( 'state' => 'scheduled' ) );
ensure_record( $preview()['labels'] === array(), 'Future worksheet cannot reveal labels' );
$update( 'oj_ai_assignments', array( 'state' => 'open' ) );
$update( 'oj_ai_worksheet_publications', $publicProfile( $question + array( 'grading' => array( 'score' => 7 ) ) ) );
$rejected = false;
try {
	$preview();
} catch ( OJAI\Dashboard\Submission\Assignment\Application\Assignment_Failure $e ) {
	$rejected = true;
}
ensure_record( $rejected, 'Reject even correctly hashed public schema with a forbidden nested field' );
$db->pdo->rollBack();
ensure_record(
	1 === count( $choices ) && ! isset( $choices[0]['student_id'] ) && $ask(
		array(
			'scope' => 'resolve',
			'ref'   => $ref,
		)
	) === $choices,
	'distinct, exact resolve'
);
ensure_record(
	str_contains( $choices[0]['url'], '/assignment-previews/5/' ) && ! str_contains( $choices[0]['url'], '/reports' )
	&& ! isset( $choices[0]['context'], $choices[0]['score'] ),
	'Teacher class material is a read-only public preview, not a report or a submission'
);
ensure_record(
	$ask(
		array(
			'scope' => 'resolve',
			'ref'   => 'worksheet:design:' . $id( 999 ),
		)
	) === array(),
	'An undeployed design cannot be linked by its owner'
);
ensure_record(
	! $ask(
		array(
			'scope' => 'resolve',
			'ref'   => 'worksheet:' . str_repeat( 'B', 26 ),
		)
	) && ! $ask( array( 'group_ids' => array( 6 ) ) ),
	'no assignment without an authorized target'
);
$GLOBALS['g4_note_revision_rest_actor'] = 1;
$self                                   = array(
	'actor_id' => 1,
	'teacher'  => false,
);
$mixed                                  = array(
	'scope' => 'resolve',
	'ref'   => 'worksheet:design:' . $id( 100 ),
) + $self;
$visible                                = $ask( $mixed );
ensure_record( 1 === count( $visible ) && $visible[0]['ref'] === $mixed['ref'] && str_contains( $visible[0]['url'], '/assignments/' ), 'Released local worksheet resolves through the selected design and target roster' );
ensure_record( '제출 완료' === $visible[0]['context'] && ! isset( $visible[0]['student_id'], $visible[0]['score'] ), 'Only own submission status appears in class metadata' );
ensure_record( $ask( array_replace( $mixed, array( 'group_ids' => array( 6 ) ) ) ) === array() && $ask( array_replace( $mixed, array( 'ref' => 'worksheet:design:' . $id( 999 ) ) ) ) === array(), 'Other groups and undeployed worksheets have no learner URL' );
$db->pdo->beginTransaction();
foreach ( array( 'scheduled', 'open', 'closed', 'withdrawn' ) as $state ) {
	$update( 'oj_ai_assignments', array( 'state' => $state ) );
	$exact  = $ask( array_replace( $mixed, array( 'ref' => $ref ) ) );
	$legacy = $ask( $mixed );
	ensure_record( ( $exact !== array() ) === ( 'withdrawn' !== $state ) && count( $exact ) === count( $legacy ), 'Class and legacy links use the student assignment states' );
	if ( $exact ) {
		ensure_record( $exact[0]['url'] === $legacy[0]['url'] && $exact[0]['due_at'] === $legacy[0]['due_at'], 'Both tokens identify the same targeted assignment and deadline' );
	}
}
$db->pdo->rollBack();
ensure_record( ! $ask() && ! $ask( array( 'actor_id' => 1 ) ), 'actor and role cannot grant permission' );
$mine = $ask( $self );
ensure_record( 1 === count( $mine ) && 'submitted' === $mine[0]['state'] && ! isset( $mine[0]['score'] ) && ! isset( $mine[0]['rubric'] ), 'unreleased official score is private' );
$canonical = new Canonical_Json();
$time      = '2026-01-02 00:00:00';
foreach ( array( 'hidden', 'total', 'total_and_criteria' ) as $visibility ) {
	$score       = 'hidden' === $visibility ? null : '0.0000';
	$projection  = array(
		'schema_id'      => Projection::SCHEMA,
		'schema_version' => Projection::SCHEMA_VERSION,
		'worksheet'      => array( 'title' => '공개 활동지' ),
		'release'        => array(
			'state'           => 'released',
			'released_at_utc' => $time,
		),
		'score'          => array(
			'visibility' => $visibility,
			'total'      => $score,
			'criteria'   => 'total_and_criteria' === $visibility ? array(
				array(
					'label'          => '공개 항목',
					'points'         => $score,
					'maximum_points' => '5.0000',
				),
			) : array(),
		),
		'feedback'       => array(
			'visibility'       => 'shown',
			'overall_feedback' => '공개 피드백',
			'next_steps'       => array(),
			'criteria'         => array(
				array(
					'label'     => '항목',
					'strength'  => '확인',
					'next_step' => '연습',
				),
			),
		),
	);
	$json        = $canonical->encode( $projection );
	$hash        = hash( 'sha256', $json );
	$releaseHash = hash(
		'sha256',
		$canonical->encode(
			array(
				'evaluation_id'              => $id( 203 ),
				'review_id'                  => $id( 202 ),
				'feedback_id'                => null,
				'previous_release_id'        => null,
				'release_no'                 => 1,
				'release_reason_code'        => null,
				'release_reason_note'        => null,
				'released_at_utc'            => $time,
				'state'                      => 'released',
				'student_projection_hash'    => $hash,
				'student_projection_schema'  => Projection::SCHEMA,

				'student_projection_version' => Projection::VERSION,

				'visible_score'              => $score,
			)
		)
	);
	$db->pdo->exec( 'DELETE FROM oj_ai_submission_release_revisions' );
	$db->insert(
		'oj_ai_submission_release_revisions',
		array(
			'public_id'                  => $id( 204 ),
			'content_hash'               => $releaseHash,
			'submission_evaluation_id'   => 1,
			'submission_review_id'       => 1,
			'state'                      => 'released',
			'release_no'                 => 1,
			'visible_score'              => $score,
			'student_projection_schema'  => Projection::SCHEMA,
			'student_projection_version' => Projection::VERSION,
			'student_projection_json'    => $json,

			'student_projection_hash'    => $hash,

			'released_at_utc'            => $time,
		)
	);
	$update(
		'oj_ai_submissions',
		array(
			'current_release_public_id' => $id( 204 ),
			'current_release_hash'      => $releaseHash,
		)
	);
	$r = $ask( $self )[0] ?? array();
	ensure_record( 'published' === ( $r['state'] ?? '' ) && isset( $r['score'] ) === ( null !== $score ) && isset( $r['rubric'] ) === ( 'total_and_criteria' === $visibility ), 'published score policy: ' . $visibility );
	if ( isset( $r['rubric'] ) ) {
		ensure_record( '공개 항목' === $r['rubric'][0]['label'], 'student sees only public criterion' );
	}
	$GLOBALS['g4_note_revision_rest_actor'] = 42;
	$published                              = $ask()[0];
	ensure_record(
		'published' === $published['state'] && 0.0 === $published['score'] && '해석' === $published['rubric'][0]['label'],
		'Teacher keeps the official score and private rubric under release policy: ' . $visibility
	);
	$checkStatus( 1, 'published' );
	$GLOBALS['g4_note_revision_rest_actor'] = 1;
	$before                                 = $db->selects;
	$home                                   = $ask( $self + array( 'view' => 'today' ) );
	ensure_record(
		1 === count( $home ) && 'submitted' === $home[0]['state'] && ! isset( $home[0]['score'] ) && ! isset( $home[0]['rubric'] )
		&& $db->selects === $before + 1 && ! preg_match( '/evaluation_reviews|release_revisions|non_submission_grade|grading_schema/i', $db->last_select ),
		'Student home reads submitted status, not the grade or release projection'
	);
}
$update( 'oj_ai_submissions', array( 'current_release_hash' => hash( 'sha256', 'stale' ) ) );
ensure_record( ! isset( $ask( $self )[0]['score'] ), 'stale release not visible' );
// A separately confirmed absence grade belongs to the teacher only; it is not an official student release.
$payload = array(
	'bindings' => array(),
	'rubric'   => array( 'total_points' => '5.0000' ),
);
$profile = $canonical->encode(
	array(
		'schema_id'    => 'grading',
		'payload'      => $payload,
		'payload_hash' => hash( 'sha256', $canonical->encode( $payload ) ),
	)
);
$pubHash = hash( 'sha256', 'pub' );
$update(
	'oj_ai_worksheet_publications',
	array(
		'content_hash'           => $pubHash,
		'publication_hash'       => $pubHash,
		'grading_schema_schema'  => 'grading',
		'grading_schema_version' => 1,
		'grading_schema_json'    => $profile,
		'grading_schema_hash'    => hash( 'sha256', $profile ),
	)
);
$update( 'oj_ai_assignments', array( 'publication_hash' => $pubHash ) );
$exception = $canonical->encode(
	array(
		'assignment_id'    => $aid,
		'target_id'        => $id( 444 ),
		'publication_hash' => $pubHash,
		'status'           => 'confirmed',
		'category'         => 'base',
		'score'            => '0.0000',

		'maximum_score'    => '5.0000',

		'memo'             => '교사 전용',

		'revision'         => 1,

		'actor_user_id'    => 42,

		'updated_at_utc'   => $time,

		'previous_hash'    => null,
	)
);
$update(
	'oj_ai_assignment_targets',
	array(
		'public_id'                    => $id( 444 ),
		'non_submission_grade_json'    => $exception,
		'non_submission_grade_hash'    => hash( 'sha256', $exception ),
		'non_submission_grade_schema'  => 'assignment_target_grade',
		'non_submission_grade_version' => 1,
	),
	4
);
$GLOBALS['g4_note_revision_rest_actor'] = 42;
$absent                                 = $ask(
	array(
		'offset' => 3,
		'limit'  => 1,
	)
)[0] ?? array();
ensure_record( 'confirmed' === ( $absent['state'] ?? '' ) && 0.0 === $absent['score'] && 5.0 === $absent['max_score'] && ! isset( $absent['memo'] ), 'confirmed separate zero grade' );
$checkStatus( 4, 'confirmed' );
$GLOBALS['g4_note_revision_rest_actor'] = 1;
foreach ( array( array( 'oj_ai_assignment_targets', 'state', 'removed', 'active' ), array( 'oj_ai_assignments', 'state', 'withdrawn', 'closed' ), array( 'oj_ai_worksheet_publications', 'state', 'retired', 'active' ), array( 'oj_ai_assignments', 'context_revision', 'old', 'context-r7' ) ) as [$t, $k, $bad, $good] ) {
	$update( $t, array( $k => $bad ) );
	ensure_record(
		! $ask(
			$self + array(
				'scope' => 'resolve',
				'ref'   => $ref,
			)
		),
		'recheck target/publication/context'
	);
	$update( $t, array( $k => $good ) );
}

/**
 * Require provider failure to reach core without exposing its cause.
 *
 * @param callable $query Workspace request expected to fail.
 * @throws RuntimeException If the failure is missing or discloses private details.
 */
function safe_failure( callable $query ): void {
	try {
		$query();
	} catch ( RuntimeException $e ) {
		ensure_record( '활동지 작업공간을 조회하지 못했습니다.' === $e->getMessage() && null === $e->getPrevious(), 'Only a sanitized error may reach core' );
		return;
	}
	throw new RuntimeException( 'Expected unavailable, not an empty page.' );
}
$GLOBALS['g4_note_revision_rest_actor'] = 42;
$payload['bindings']                    = array(
	array(
		'binding_key'    => 'interpret',
		'label'          => '해석',
		'maximum_points' => '5.0000',
		'levels'         => array(),
	),
);
$profile                                = $canonical->encode(
	array(
		'schema_id'    => 'grading',
		'payload'      => $payload,
		'payload_hash' => hash( 'sha256', $canonical->encode( $payload ) ),
	)
);
$update(
	'oj_ai_worksheet_publications',
	array(
		'grading_schema_json' => $profile,
		'grading_schema_hash' => hash( 'sha256', $profile ),
	)
);
$grade             = json_decode( $exception, true, 64, JSON_THROW_ON_ERROR );
$grade['category'] = 'rubric';
$grade['items']    = array(
	array(
		'binding_key' => 'interpret',
		'level_key'   => null,
		'score'       => '0.0000',
	),
);
for ( $n = 5;$n <= 44;++$n ) {
	$grade['target_id'] = $id( 1000 + $n );
	$json               = $canonical->encode( $grade );
	$db->insert(
		'oj_ai_assignment_targets',
		array(
			'id'                           => $n,
			'public_id'                    => $grade['target_id'],
			'assignment_id'                => 1,
			'learner_user_id'              => $n,
			'state'                        => 'active',
			'target_type'                  => 'group',
			'target_context_id'            => 'group:5',
			'target_context_revision'      => 'context-r7',
			'non_submission_grade_json'    => $json,
			'non_submission_grade_hash'    => hash( 'sha256', $json ),
			'non_submission_grade_schema'  => 'assignment_target_grade',

			'non_submission_grade_version' => 2,
		)
	);
}
foreach ( array( 1, 10, 40 ) as $size ) {
	$before = $db->selects;
	$page   = $ask(
		array(
			'offset' => 4,
			'limit'  => $size,
		)
	);
	ensure_record( 1 === $db->selects - $before && array_column( $page, 'student_id' ) === range( 5, 4 + $size ), 'One SELECT per authorized grade page' );
	foreach ( $page as $row ) {
		ensure_record(
			'confirmed' === $row['state'] && 0.0 === $row['score'] && $row['rubric'] === array(
				array(
					'label'     => '해석',
					'score'     => 0.0,
					'max_score' => 5.0,
				),
			)
			&& ! isset( $row['memo'] ),
			'Teacher-only rubric grade on the correct learner'
		);
	}
}
// A dangling official pointer is not a non-submission, even when its revision cannot join.
$db->insert(
	'oj_ai_submissions',
	array(
		'assignment_id'               => 1,
		'learner_user_id'             => 44,
		'official_revision_public_id' => 'missing',
	)
);
ensure_record(
	! isset(
		$ask(
			array(
				'offset' => 43,
				'limit'  => 1,
			)
		)[0]['score']
	),
	'Conflict with an official revision stays ungraded'
);
$db->pdo->exec( 'DELETE FROM oj_ai_submissions WHERE learner_user_id=44' );
$last            = fn() => $ask(
	array(
		'offset' => 43,
		'limit'  => 1,
	)
);
$grade['status'] = 'withdrawn';
$json            = $canonical->encode( $grade );
$update(
	'oj_ai_assignment_targets',
	array(
		'non_submission_grade_json' => $json,
		'non_submission_grade_hash' => hash( 'sha256', $json ),
	),
	44
);
ensure_record( ! isset( $last()[0]['score'] ), 'Withdrawn absence grade stays ungraded' );
$grade['status'] = 'confirmed';
foreach ( array(
	'target_id'        => $id( 1043 ),
	'assignment_id'    => $id( 999 ),
	'publication_hash' => hash( 'sha256', 'other' ),
	'maximum_score'    => '6.0000',
) as $key => $bad ) {
	$json = $canonical->encode( array_replace( $grade, array( $key => $bad ) ) );
	$update(
		'oj_ai_assignment_targets',
		array(
			'non_submission_grade_json' => $json,
			'non_submission_grade_hash' => hash( 'sha256', $json ),
		),
		44
	);
	safe_failure( $last );
}
$update( 'oj_ai_assignment_targets', array( 'non_submission_grade_hash' => null ), 44 );
safe_failure( $last );
foreach ( $statusViews as $view ) {
	safe_failure(
		fn() => $ask(
			array(
				'view'   => $view,
				'offset' => 43,
				'limit'  => 1,
			)
		)
	);
}
// Student cannot acquire a separate grade by switching the actor or by requesting teacher scope.
$GLOBALS['g4_note_revision_rest_actor'] = 1;
$update( 'oj_ai_submissions', array( 'official_revision_public_id' => null ) );
$update(
	'oj_ai_assignment_targets',
	array(
		'non_submission_grade_schema'  => 'assignment_target_grade',
		'non_submission_grade_version' => 2,
		'non_submission_grade_json'    => $json,

		'non_submission_grade_hash'    => hash(
			'sha256',
			$json
		),
	)
);
ensure_record( ! isset( $ask( $self )[0]['score'] ) && ! $ask( array( 'actor_id' => 1 ) ), 'Teacher-only absence snapshot is not a public grade' );
echo "Teacher absence grade projection: 1 / 10 / 40 learners, 1 SELECT each.\n";
$db->last_error = 'private SQL detail';
safe_failure( fn() => $ask( $self ) );
$db->last_error = '';
$db->pdo->exec( 'DROP TABLE oj_ai_assignment_targets' );
safe_failure( fn() => $ask( $self ) );
ensure_record( $ask( $self + array( 'group_ids' => array( 6 ) ) ) === array(), 'denial is empty even when storage is unavailable' );
Workspace::connect(
	new class() implements Access_Policy_Port_Interface {
		/**
		 * Simulate an unavailable context provider.
		 *
		 * @param Access_Policy_Request $r Requested action and scope.
		 * @return Access_Policy_Decision Service-unavailable decision.
		 */
		public function authorize( Access_Policy_Request $r ): Access_Policy_Decision {
			return Access_Policy_Decision::denied( 503, 'context_unavailable', $r->correlation_id() );
		}
	}
);
safe_failure( fn() => $ask( $self ) );
Workspace::connect(
	new class() implements Access_Policy_Port_Interface {
		/**
		 * Simulate a gateway exception with private details.
		 *
		 * @param Access_Policy_Request $r Requested action and scope.
		 * @return Access_Policy_Decision Never returned by this failing gateway.
		 * @throws LogicException On every request to this gateway.
		 */
		public function authorize( Access_Policy_Request $r ): Access_Policy_Decision {
			throw new LogicException( 'private gateway detail' );
		}
	}
);
safe_failure( fn() => $ask( $self ) );
echo "Worksheet workspace: authority, target, deadline, pagination, missing vs zero, public policy and safe provider failures passed.\n";
