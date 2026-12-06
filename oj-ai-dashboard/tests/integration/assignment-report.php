<?php
/**
 * CLI-only SQL and REST fixture backed by a process-local database.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

use OJAI\Dashboard\Database\Foundation\Schema_Catalog;
use OJAI\Dashboard\Reporting\Report\Infrastructure\Assignment_Report_Repository;
use OJAI\Dashboard\Reporting\Report\Presentation\Assignment_Report_Rest_Controller;
use OJAI\Dashboard\Rest\{Correlation_Id_Factory, Rest_Envelope_Factory, Rest_Permission_Handoff, Rest_Request_Authorizer};
use OJAI\Dashboard\Rest\Infrastructure\{WordPress_Current_Actor, WordPress_Rest_Nonce_Verifier, WordPress_Rest_Request_Adapter};
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Access_Policy_Decision, Context_Authorization_Result};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

// WordPress transport doubles; all request authorization, SQL and report projection below are production code.
ob_start();
require dirname( __DIR__ ) . '/Contract/student-note-review-approval-rest-g4-imp-05-s03.php';
ob_end_clean();
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Mirror WordPress JSON encoding for the fixture's valid UTF-8 payloads.
	 *
	 * @param mixed $value Fixture data.
	 * @param int   $flags JSON encoding flags requested by the repository.
	 * @param int   $depth Maximum nesting depth.
	 * @return string|false Encoded data, or false on failure without the throw flag.
	 */
	function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
		return json_encode( $value, $flags, $depth );
	}
}

/** Adapts the report repository's wpdb calls to an in-memory SQLite database. */
final class Assignment_Report_SQLite {
	/**
	 * In-memory fixture connection.
	 *
	 * @var PDO
	 */
	public PDO $pdo;

	/**
	 * Fixture options table name.
	 *
	 * @var string
	 */
	public string $options = 'wp_fixture_options';

	/**
	 * Simulated database error.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Number of result-set reads.
	 *
	 * @var int
	 */
	public int $selects = 0;

	/**
	 * Most recent result-set query.
	 *
	 * @var string
	 */
	public string $last_select = '';

	/** Create the fixture tables from the production schema catalog. */
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->sqliteCreateFunction( 'CONCAT', static fn( ...$parts ) => implode( '', $parts ) );
		$this->pdo->exec( 'CREATE TABLE wp_fixture_options (option_name TEXT PRIMARY KEY, option_value TEXT NOT NULL)' );
		foreach ( ( new Schema_Catalog() )->tables() as $table ) {
			$columns = array();
			foreach ( $table->columns() as $name => $type ) {
				$columns[] = $name . ( 'id' === $name ? ' INTEGER PRIMARY KEY' : ( str_contains( $type, 'INT' ) ? ' INTEGER' : ' TEXT' ) );
			}
			$this->pdo->exec( 'CREATE TABLE ' . $table->name() . '(' . implode( ',', $columns ) . ')' );
		}
	}

	/**
	 * Bind wpdb placeholders for SQLite without row locks.
	 *
	 * @param string $sql Query template.
	 * @param mixed  ...$args Placeholder values in order.
	 * @return string|null Prepared query.
	 */
	public function prepare( $sql, ...$args ) {
		$index = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( $m ) use ( $args, &$index ) {
				$value = $args[ $index++ ];
				return '%d' === $m[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
			},
			str_replace( ' FOR UPDATE', '', $sql )
		);
	}

	/**
	 * Read associative rows and record the query for SQL assertions.
	 *
	 * @param string $query Prepared query.
	 * @param string $format Requested wpdb result format.
	 * @return array Result rows.
	 */
	public function get_results( $query, $format ) {
		++$this->selects;
		$this->last_select = $query;
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}

	/**
	 * Read the first matching row.
	 *
	 * @param string $query Prepared query.
	 * @param string $format Requested wpdb result format.
	 * @return array|null First row, or null when absent.
	 */
	public function get_row( $query, $format ) {
		return $this->get_results( $query, $format )[0] ?? null;
	}

	/**
	 * Read the first column of the first matching row.
	 *
	 * @param string $query Prepared query.
	 * @return mixed Column value, or null when absent.
	 */
	public function get_var( $query ) {
		$value = $this->pdo->query( $query )->fetchColumn();
		return false === $value ? null : $value;
	}

	/**
	 * Execute a write or transaction statement on the fixture.
	 *
	 * @param string $sql SQL statement.
	 * @return int|false Number of affected rows, or false on failure.
	 */
	public function query( $sql ) {
		return $this->pdo->exec( 'START TRANSACTION' === $sql ? 'BEGIN IMMEDIATE' : $sql );
	}

	/**
	 * Insert a fixture row using bound values.
	 *
	 * @param string $table Fixture table name.
	 * @param array  $row Column names and values.
	 * @return int Number of inserted rows.
	 */
	public function insert( $table, $row ) {
		$stmt = $this->pdo->prepare( 'INSERT INTO ' . $table . '(' . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')' );
		$stmt->execute( array_values( $row ) );
		return $stmt->rowCount();
	}
}

/**
 * Pair the serialized snapshot with the hash of its exact bytes.
 *
 * @param string $key Snapshot column prefix.
 * @param array  $data Fixture payload.
 * @return array JSON and hash columns.
 * @throws JsonException If the payload cannot be encoded.
 */
function json_pair( string $key, array $data ): array {
	$json = json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	return array(
		$key . '_json' => $json,
		$key . '_hash' => hash( 'sha256', $json ),
	);
}

/**
 * Assert a report contract, preserving its diagnostic message.
 *
 * @param bool   $ok Expected condition.
 * @param string $message Failure diagnostic.
 * @throws RuntimeException If the condition is false.
 */
function ensure_record( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
$db    = new Assignment_Report_SQLite();
$scope = array(
	'context_type'     => 'class',
	'context_id'       => 'class-a',
	'context_revision' => 'context-r7',
);
$aid   = str_repeat( 'A', 26 );
$db->insert(
	'oj_ai_worksheet_publications',
	array(
		'public_id'        => 'pub',
		'publication_no'   => 3,
		'publication_hash' => 'pub-hash',
	)
	+ json_pair(
		'response_schema',
		array(
			'payload' => array(
				'items' => array(
					array(
						'response_id' => 'r',
						'kind'        => 'long_text',
						'label'       => '관찰 기록',
					),
				),
			),
		)
	)
	+ json_pair(
		'grading_schema',
		array(
			'payload' => array(
				'bindings' => array(
					array(
						'criterion_id' => 'c',
						'label'        => '해석',
					),
				),
			),
		)
	)
);
foreach ( array(
	1 => $aid,
	2 => str_repeat( 'B', 26 ),
) as $pk => $id ) {
	$db->insert(
		'oj_ai_assignments',
		array(
			'id'                              => $pk,
			'public_id'                       => $id,
			'worksheet_publication_public_id' => 'pub',
			'publication_hash'                => 'pub-hash',
			'title_snapshot'                  => '수업 기록',

			'state'                           => 'closed',
		) + $scope
	);
}
foreach ( array( 1, 2, 3, 4 ) as $i ) {
	$db->insert(
		'oj_ai_assignment_targets',
		array(
			'id'              => $i,
			'assignment_id'   => 1,
			'learner_user_id' => $i,
			'state'           => 'active',
		) + json_pair( 'display_snapshot', array( 'display_name' => '학생 ' . $i ) )
	);
	if ( 4 === $i ) {
		continue;
	}
	$db->insert(
		'oj_ai_submissions',
		array(
			'id'                          => $i,
			'assignment_id'               => 1,
			'learner_user_id'             => $i,
			'current_revision_public_id'  => 'draft',
			'official_revision_public_id' => 'r' . $i,
			'official_review_public_id'   => 'v' . $i,
			'official_review_hash'        => 'vh',
		)
	);
	$db->insert(
		'oj_ai_submission_revisions',
		array(
			'submission_id' => $i,
			'public_id'     => 'r' . $i,
			'content_hash'  => 'rh',
		) + json_pair( 'response', array( 'answers' => array( 'r' => '실제 답안 ' . $i ) ) )
	);
	if ( 3 === $i ) {
		continue;
	}
	$db->insert(
		'oj_ai_submission_evaluations',
		array(
			'id'                            => $i,
			'submission_revision_public_id' => 'r' . $i,
			'submission_revision_hash'      => 'rh',
			'state'                         => 'reviewed',
		)
	);
	$db->insert(
		'oj_ai_submission_evaluation_reviews',
		array(
			'id'                       => $i,
			'submission_evaluation_id' => $i,
			'public_id'                => 'v' . $i,
			'content_hash'             => 'vh',
			'decision'                 => 'accepted',
			'official_score'           => 0,
		)
		+ json_pair(
			'score_overrides',
			array(
				'items' => array(
					array(
						'criterion_id'    => 'c',
						'official_points' => 0,
						'maximum_points'  => 5,
					),
				),
			)
		)
	);
	$db->insert(
		'oj_ai_submission_feedback_revisions',
		array(
			'submission_evaluation_id' => $i,
			'submission_review_id'     => $i,
			'revision_no'              => 1,
			'audience'                 => 'student',
			'state'                    => 'approved',
		)
		+ json_pair( 'feedback', array( 'overall_feedback' => 1 === $i ? '승인 문장' : 'OLD-FEEDBACK' ) )
	);
	$db->insert(
		'oj_ai_student_note_revisions',
		array(
			'submission_evaluation_id' => $i,
			'submission_review_id'     => $i,
			'state'                    => 'approved',
			'include_in_reports'       => 1 === $i ? 1 : 0,
		)
		+ json_pair( 'note', array( 'summary' => array( 'text' => 1 === $i ? '포함한 세특' : 'EXCLUDED-NOTE' ) ) )
	);
}
$db->insert(
	'oj_ai_submission_feedback_revisions',
	array(
		'submission_evaluation_id' => 2,
		'submission_review_id'     => 2,
		'revision_no'              => 2,
		'audience'                 => 'student',
		'state'                    => 'teacher_draft',
	) + json_pair( 'feedback', array( 'overall_feedback' => 'PENDING-FEEDBACK' ) )
);
$db->insert(
	'oj_ai_submission_revisions',
	array(
		'submission_id' => 1,
		'public_id'     => 'draft',
		'content_hash'  => 'draft-hash',
	) + json_pair( 'response', array( 'answers' => array( 'r' => 'UNSUBMITTED-DRAFT' ) ) )
);

$policy      = new class() implements Access_Policy_Port_Interface {
	/**
	 * Whether the assigned teacher may dispatch a draft job.
	 *
	 * @var bool
	 */
	public bool $job_allowed = true;

	/**
	 * Check report and queue requests against the fixture teacher grants.
	 *
	 * @param Access_Policy_Request $r Requested action and scope.
	 * @return Access_Policy_Decision Fixture policy decision.
	 */
	public function authorize( Access_Policy_Request $r ): Access_Policy_Decision {
		$c = $r->context();
		if ( $r->surface() === Access_Policy_Request::SURFACE_JOB ) {
			$note = 'submission.student_note.generate' === $r->action_key();
			if ( ! $this->job_allowed || 42 !== $r->actor_user_id() || $c?->operation() !== ( $note ? 'report' : 'evaluate' )
				|| 'class-a' !== $c->id() || $r->object()?->action() !== ( $note ? 'report' : 'review' )
				|| $r->required_capabilities() !== array( Caps::VIEW_REPORTS, $note ? Caps::MANAGE_STUDENT_NOTES : Caps::REVIEW_ASSESSMENTS ) ) {
				return Access_Policy_Decision::denied( 403, 'job_denied', $r->correlation_id() );
			}
			return Access_Policy_Decision::allowed(
				$r->correlation_id(),
				Context_Authorization_Result::allowed( 'class', 'class-a', 'active', 'context-r7', 'educator' ),
				\OJAI\Dashboard\Security\Policy\Object_Authorization_Result::allowed( '1', 'reviewed', 'context_staff' )
			);
		}
		$caps = array( Caps::VIEW_REPORTS, Caps::REVIEW_ASSESSMENTS );
		if ( 'report.assignment.download' === $r->action_key() ) {
			$caps[] = Caps::EXPORT_REPORTS;
		}
		if ( 'report.assignment.automation' === $r->action_key() ) {
			$caps[] = Caps::MANAGE_STUDENT_NOTES;
		}
		if ( ! $r->request_integrity_verified() || ! in_array( $r->actor_user_id(), array( 42, 43 ), true ) || ! $c || 'class' !== $c->type() || 'class-a' !== $c->id()
			|| 'report' !== $c->operation() || $r->required_capabilities() !== $caps || 'context-r7' !== $c->expected_revision()
			|| ( 43 === $r->actor_user_id() && ( in_array( Caps::EXPORT_REPORTS, $caps, true ) || in_array( Caps::MANAGE_STUDENT_NOTES, $caps, true ) ) ) ) {
			return Access_Policy_Decision::denied( 403, 'report_access_denied', $r->correlation_id() );
		}
		return Access_Policy_Decision::allowed( $r->correlation_id(), Context_Authorization_Result::allowed( 'class', 'class-a', 'active', 'context-r7', 'educator' ) );
	}
};
$env         = new Rest_Envelope_Factory();
$corr        = new Correlation_Id_Factory();
$permissions = new Rest_Permission_Handoff( new WordPress_Rest_Request_Adapter( new WordPress_Current_Actor() ), new Rest_Request_Authorizer( $policy, new WordPress_Rest_Nonce_Verifier(), $corr ), $env, $corr );
$consent     = true;
$route_ready = static function () use ( &$consent ) {
	return $consent;
};
( new Assignment_Report_Rest_Controller( $permissions, new Assignment_Report_Repository( $db ), $env, $corr, $route_ready ) )->register_routes();
foreach ( array_slice( $GLOBALS['g4_note_revision_rest_routes'], -5 ) as [, $route, $def] ) {
	$routes[ basename( $route ) ] = $def;
}
$call = function ( string $mode, array $body = array(), int $actor = 42, ?array $query = null, ?string $assignment = null, string $nonce = 'valid-g4-note-revision-nonce' ) use ( $routes, $scope, $aid ) {
	$GLOBALS['g4_note_revision_rest_actor'] = $actor;
	$req                                    = new class( $routes[ $mode ]['methods'], $query ?? $scope, $body, $assignment ?? $aid, $nonce ) {
		/**
		 * Capture the inputs of one simulated REST request.
		 *
		 * @param string $method Registered HTTP method.
		 * @param array  $query Query parameters.
		 * @param array  $body JSON payload.
		 * @param string $id Assignment public ID.
		 * @param string $nonce Simulated REST nonce.
		 */
		public function __construct( private $method, private $query, private $body, private $id, private $nonce ) {}

		/**
		 * Return the registered HTTP method.
		 *
		 * @return string HTTP method.
		 */
		public function get_method() {
			return $this->method;
		}

		/**
		 * Return the simulated nonce or correlation header.
		 *
		 * @param string $key Header name.
		 * @return string Header value.
		 */
		public function get_header( $key ) {
			return 0 === strcasecmp( $key, 'X-WP-Nonce' ) ? $this->nonce : 'assignment-report-test-key';
		}

		/**
		 * Return the query parameters.
		 *
		 * @return array Request query parameters.
		 */
		public function get_query_params() {
			return $this->query;
		}

		/**
		 * Return the assignment route parameter.
		 *
		 * @return array Route parameters.
		 */
		public function get_url_params() {
			return array( 'assignment_id' => $this->id );
		}

		/**
		 * Return the decoded request body.
		 *
		 * @return array JSON parameters.
		 */
		public function get_json_params() {
			return $this->body;
		}
	};
	$r                                      = $routes[ $mode ]['permission_callback']( $req );
	if ( true === $r ) {
		$r = $routes[ $mode ]['callback']( $req );
	}
	return $r instanceof WP_Error ? array( 'status' => $r->get_error_data()['status'] ) : array(
		'status' => $r->get_status(),
		'data'   => $r->get_data()['data'],
	);
};

if ( in_array( '--bridge', $argv, true ) ) {
	$platform = getenv( 'OJ_PLATFORM_SOURCE' );
	if ( ! $platform ) {
		$platform = dirname( __DIR__, 3 ) . '/oj-integration-rebuild/oj-platform';
	}
	require_once $platform . '/src/Kernel/Autoloader.php';
	\CodingPanda\OjPlatform\Kernel\Autoloader::register( $platform );
	$handler = new ReflectionClass( \OJAI\Dashboard\Platform\Report_Dashboard_Page_Handler::class );
	echo json_encode( array( 'markup' => $handler->getMethod( 'record_dialog' )->invoke( $handler->newInstanceWithoutConstructor(), true, true ) ), JSON_THROW_ON_ERROR ) . "\n";
	for ( $line = fgets( STDIN ); false !== $line; $line = fgets( STDIN ) ) {
		$result = $call( ...json_decode( $line, true, 64, JSON_THROW_ON_ERROR ) );
		echo json_encode( $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n";
	}
	exit;
}
$draft = $call( 'draft' )['data'];
foreach ( array( '실제 답안 3', '학생 4 · 미제출', '제출 후 미확정 1명', '해석 · 기준별 확정 2명', '확정 점수: 0점', '승인 문장', '포함한 세특' ) as $needle ) {
	ensure_record( str_contains( $draft['draft'], $needle ), 'Missing evidence: ' . $needle );
}
foreach ( array( 'PENDING-FEEDBACK', 'OLD-FEEDBACK', 'EXCLUDED-NOTE', 'UNSUBMITTED-DRAFT' ) as $needle ) {
	ensure_record( ! str_contains( $draft['draft'], $needle ), 'Private/unapproved source in report.' );
}
$body = array(
	'expected_id' => null,
	'source'      => $draft['source'],
	'fields'      => array(
		'evidence'     => $draft['draft'],
		'observations' => '교사 기록',
		'next_lesson'  => '보완',
	),
);
ensure_record( 403 === $call( 'save', $body, 8 )['status'] && 403 === $call( 'draft', array(), 42, array( 'context_id' => 'other' ) + $scope )['status'], 'Actor or context permission.' );
ensure_record( 403 === $call( 'save', $body, 42, null, null, 'bad' )['status'], 'Invalid mutation nonce accepted.' );
$saved = $call( 'save', $body )['data']['saved'];
ensure_record( 409 === $call( 'save', $body, 43 )['status'], 'Stale write accepted.' );
ensure_record( 403 === $call( 'download', array(), 43, $scope + array( 'expected_id' => $saved['id'] ) )['status'], 'Missing export capability.' );
ensure_record( $call( 'record' )['data']['saved'] === $saved && null === $call( 'record', array(), 42, null, str_repeat( 'B', 26 ) )['data']['saved'], 'Reopen or assignment isolation.' );
$db->pdo->exec( 'UPDATE oj_ai_student_note_revisions SET include_in_reports=0' );
$body['expected_id'] = $saved['id'];
ensure_record( 409 === $call( 'save', $body )['status'], 'Changed evidence accepted.' );
$file = $call( 'download', array(), 42, $scope + array( 'expected_id' => $saved['id'] ) )['data'];
ensure_record( str_contains( $file['text'], $saved['fields']['evidence'] ) && str_contains( $file['filename'], $saved['id'] ), 'Immutable download drifted.' );
ensure_record( 0 === (int) $db->pdo->query( 'SELECT COUNT(*) FROM oj_ai_submission_release_revisions' )->fetchColumn(), 'Report created a student release.' );
echo "Assignment report: scoped REST, official evidence, approval/inclusion, immutable save, conflicts and download passed.\n";
