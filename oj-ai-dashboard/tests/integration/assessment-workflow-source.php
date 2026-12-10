<?php
/**
 * Native source, granular authorization, cursor, and independent-output integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
preg_match( "/define\\(\\s*'OJ_AI_DASHBOARD_VERSION'\\s*,\\s*'([^']+)'/", file_get_contents( ABSPATH . 'oj-ai-dashboard.php' ), $version );
define( 'OJ_AI_DASHBOARD_VERSION', $version[1] );
define( 'OJ_AI_DASHBOARD_FILE', ABSPATH . 'oj-ai-dashboard.php' );
define( 'OJ_AI_DASHBOARD_DIR', ABSPATH );
spl_autoload_register(
	static function ( string $class ): void {
		foreach ( array(
			'OJAI\\Dashboard\\'                       => ABSPATH . 'src/',
			'CodingPanda\\OjPlatform\\AddonApi\\V1\\' => dirname( ABSPATH ) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1/',
			'CodingPanda\\OjPlatform\\Modules\\'      => dirname( ABSPATH ) . '/oj-integration-rebuild/oj-platform/modules/',
			'CodingPanda\\OjPlatform\\Shared\\'       => dirname( ABSPATH ) . '/oj-integration-rebuild/oj-platform/src/Shared/',
		) as $prefix => $root ) {
			if ( str_starts_with( $class, $prefix ) ) {
				$file = $root . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) {
						require_once $file; }
			}
		}
	}
);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{WorkflowService, SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\{WorkflowRepository, CommandLeaseRepository, BatchWorkflowRepository};
use OJAI\Dashboard\Platform\{Assessment_Workflow_Source, Assessment_Workflow_Publication, Addon_Runtime_Bridge, Addon_Manifest, Addon_Integration};
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Access_Policy_Decision, Context_Authorization_Result};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\{WordPress_Assessment_Workflow_Source, WordPress_Submission_Evaluation_Query};
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;

$GLOBALS['workflow_actor'] = 42;
/**
 * Return the explicitly selected synthetic actor.
 *
 * @return int
 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
 */
function get_current_user_id(): int {
	return $GLOBALS['workflow_actor']; }
/**
 * Return a synthetic management name.
 *
 * @param int $id Synthetic id.
 * @return object
 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
 */
function get_userdata( int $id ): object {
	return (object) array( 'display_name' => '학생 ' . $id ); }
$checks = 0;
/**
 * Require the concrete source or workflow invariant.
 *
 * @param bool   $ok Synthetic ok.
 * @param string $message Synthetic message.
 * @return void
 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
 */
function verify_workflow( bool $ok, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $ok ) {
		throw new RuntimeException( $message ); } }
/**
 * Require the forbidden operation to fail.
 *
 * @param callable $fn Synthetic fn.
 * @param string   $message Synthetic message.
 * @return void
 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
 */
function reject_workflow( callable $fn, string $message ): void {
	try {
		$fn();
	} catch ( Throwable ) {
		verify_workflow( true, $message );
		return;
	} throw new RuntimeException( $message ); }

/** SQL uses the real owned table catalog; transaction race semantics belong to the core repository gates. */
final class Workflow_Source_SQLite {
	/** Synthetic fixture state.
	 *
	 * @var PDO Synthetic process-local test data.
	 */
	public PDO $pdo;
	/** Synthetic fixture state.
	 *
	 * @var string Synthetic process-local test data.
	 */
	public string $last_error = '';
	/** Synthetic fixture state.
	 *
	 * @var int Synthetic process-local test data.
	 */
	public int $reads = 0;
	/**
	 * Create isolated dependencies for this integration fixture.
	 *
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		foreach ( ( new OJAI\Dashboard\Database\Foundation\Schema_Catalog() )->tables() as $table ) {
			$columns = array();
			foreach ( $table->columns() as $name => $type ) {
				$columns[] = $name . ( 'id' === $name ? ' INTEGER PRIMARY KEY' : ( str_contains( $type, 'INT' ) ? ' INTEGER' : ' TEXT' ) ); }
			$this->pdo->exec( 'CREATE TABLE ' . $table->name() . '(' . implode( ',', $columns ) . ')' );
		}
	}
	/**
	 * Bind source SQL literals using the isolated connection.
	 *
	 * @param string $sql Synthetic sql.
	 * @param mixed  ...$args Synthetic args.
	 * @return string
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function prepare( string $sql, ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( $match ) use ( $args, &$i ) {
				$value = $args[ $i++ ];
				return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
			},
			$sql
		); }
	/**
	 * Execute production source SQL against the isolated database.
	 *
	 * @param string $sql Synthetic sql.
	 * @param string $format Synthetic format.
	 * @return array
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function get_results( string $sql, string $format ): array {
		++$this->reads;
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	/**
	 * Insert a synthetic native record into the real owned schema.
	 *
	 * @param string $table Synthetic table.
	 * @param array  $row Synthetic row.
	 * @return void
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function insert( string $table, array $row ): void {
		$sql = 'INSERT INTO ' . $table . '(' . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')';
		$this->pdo->prepare( $sql )->execute( array_values( $row ) ); }
}

/** Process-local workflow store; source SQL and services remain production implementations. */
final class Native_Workflow_Memory implements WorkflowRepository, CommandLeaseRepository, BatchWorkflowRepository {
	/** Synthetic fixture state.
	 *
	 * @var array Synthetic process-local test data.
	 */
	public array $states = array();
	/** Synthetic fixture state.
	 *
	 * @var array Synthetic process-local test data.
	 */
	public array $commands = array();
	/** Synthetic fixture state.
	 *
	 * @var int Synthetic process-local test data.
	 */
	public int $batch_reads = 0;
	/**
	 * Read the current process-local workflow snapshot.
	 *
	 * @param string $key Synthetic key.
	 * @return array|null
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function load( string $key ): ?array {
		return $this->states[ $key ] ?? null; }
	/**
	 * Read only the requested process-local snapshots.
	 *
	 * @param array $keys Synthetic keys.
	 * @return array
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function loadMany( array $keys ): array {
		++$this->batch_reads;
		return array_intersect_key( $this->states, array_flip( $keys ) ); }
	/**
	 * Reject a changed request under an existing command identifier.
	 *
	 * @param string $key Synthetic key.
	 * @param int    $actor Synthetic actor.
	 * @param string $id Synthetic id.
	 * @param string $hash Synthetic hash.
	 * @return array|null
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function replay( string $key, int $actor, string $id, string $hash ): ?array {
		$r = $this->commands[ $key . $actor . $id ] ?? null;
		if ( $r && $r[0] !== $hash ) {
			throw new DomainException( 'conflict', 409 );
		} return $r[1] ?? null; }
	/**
	 * Compare the saved revision and retain the exact command result.
	 *
	 * @param string $key Synthetic key.
	 * @param int    $expected Synthetic expected.
	 * @param array  $next Synthetic next.
	 * @param array  $event Synthetic event.
	 * @param int    $actor Synthetic actor.
	 * @param string $id Synthetic id.
	 * @param string $hash Synthetic hash.
	 * @return array
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function commit( string $key, int $expected, array $next, array $event, int $actor, string $id, string $hash ): array {
		if ( ( $this->states[ $key ]['revision'] ?? 0 ) !== $expected ) {
			throw new DomainException( 'CAS', 409 );
		} $this->states[ $key ]                = $next;
		$this->commands[ $key . $actor . $id ] = array( $hash, $next );
		return $next; }
	/**
	 * Reserve a synthetic AI command without external transport.
	 *
	 * @param string $key Synthetic key.
	 * @param int    $actor Synthetic actor.
	 * @param string $id Synthetic id.
	 * @param string $hash Synthetic hash.
	 * @return array|null
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function acquire( string $key, int $actor, string $id, string $hash ): ?array {
		return null; }
	/**
	 * Leave no external worker or request behind.
	 *
	 * @param string $key Synthetic key.
	 * @param int    $actor Synthetic actor.
	 * @param string $id Synthetic id.
	 * @param string $hash Synthetic hash.
	 * @param bool   $uncertain Synthetic uncertain.
	 * @return void
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function fail( string $key, int $actor, string $id, string $hash, bool $uncertain ): void {}
}

$canonical       = new Canonical_Json();
$db              = new Workflow_Source_SQLite();
$GLOBALS['wpdb'] = $db;
$id              = str_pad( '1', 26, '0', STR_PAD_LEFT );
$publication     = str_pad( '2', 26, '0', STR_PAD_LEFT );
$hash            = str_repeat( 'a', 64 );
$binding         = array(
	'binding_key'    => str_repeat( 'b', 64 ),
	'criterion_id'   => 'explain',
	'response_id'    => 'r1',
	'label'          => '설명',
	'maximum_points' => '10.0000',
	'levels'         => array(
		array(
			'level_key' => 'zero',
			'label'     => '미달',
			'points'    => '0.0000',
		),
		array(
			'level_key' => 'full',
			'label'     => '충족',
			'points'    => '10.0000',
		),
	),
);
$payload         = array(
	'bindings' => array( $binding ),
	'rubric'   => array(
		'total_points'     => '10.0000',
		'exception_scores' => array(
			'not_submitted' => '0.0000',
			'long_absence'  => null,
		),
	),
);
$profile         = $canonical->encode(
	array(
		'schema_id'    => 'grading',
		'payload'      => $payload,
		'payload_hash' => hash( 'sha256', $canonical->encode( $payload ) ),
	)
);
$db->insert(
	'oj_ai_worksheets',
	array(
		'id'        => 1,
		'public_id' => $id,
		'state'     => 'active',
	)
);
$db->insert(
	'oj_ai_worksheet_publications',
	array(
		'id'                     => 1,
		'public_id'              => $publication,
		'worksheet_id'           => 1,
		'state'                  => 'active',
		'publication_hash'       => $hash,
		'content_hash'           => $hash,
		'grading_schema_schema'  => 'grading',
		'grading_schema_version' => 1,
		'grading_schema_json'    => $profile,
		'grading_schema_hash'    => hash(
			'sha256',
			$profile
		),
	)
);
$db->insert(
	'oj_ai_assignments',
	array(
		'id'                              => 1,
		'public_id'                       => $id,
		'worksheet_publication_public_id' => $publication,
		'publication_hash'                => $hash,
		'state'                           => 'open',
		'title_snapshot'                  => '실제 연결 검증',
		'context_type'                    => 'group',
		'context_id'                      => 'group:5',
		'context_revision'                => 'r7',
	)
);
foreach ( array( 1, 2 ) as $student ) {
	$target  = str_pad( (string) ( 10 + $student ), 26, '0', STR_PAD_LEFT );
	$grade   = array(
		'assignment_id'    => $id,
		'target_id'        => $target,
		'publication_hash' => $hash,
		'status'           => 'confirmed',
		'category'         => 'not_submitted',
		'score'            => '0.0000',
		'maximum_score'    => '10.0000',
		'memo'             => '원본 예외 정책',
		'revision'         => 1,
		'actor_user_id'    => 42,
		'updated_at_utc'   => '2026-12-03 10:00:00',
		'previous_hash'    => null,
		'items'            => array(),
	);
	$json    = $canonical->encode( $grade );
	$display = $canonical->encode( array( 'display_name' => '학생 ' . $student ) );
	$db->insert(
		'oj_ai_assignment_targets',
		array(
			'id'                           => $student,
			'public_id'                    => $target,
			'assignment_id'                => 1,
			'learner_user_id'              => $student,
			'state'                        => 'active',
			'display_snapshot_schema'      => 'oj_ai.assignment_target_display',
			'display_snapshot_version'     => 1,
			'display_snapshot_json'        => $display,
			'display_snapshot_hash'        => hash( 'sha256', $display ),
			'target_type'                  => 'group',
			'target_context_id'            => 'group:5',
			'target_context_revision'      => 'r7',
			'non_submission_grade_schema'  => 'assignment_target_grade',
			'non_submission_grade_version' => 2,
			'non_submission_grade_json'    => $json,
			'non_submission_grade_hash'    => hash(
				'sha256',
				$json
			),
		)
	);
}
$policy     = new class() implements Access_Policy_Port_Interface {
	/** Synthetic fixture state.
	 *
	 * @var array Synthetic process-local test data.
	 */
	public array $caps = array( Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS, Caps::MANAGE_STUDENT_NOTES, Caps::VIEW_REPORTS, Caps::PUBLISH_FEEDBACK );
	/**
	 * Return only the explicitly authorized synthetic context.
	 *
	 * @param Access_Policy_Request $r Synthetic r.
	 * @return Access_Policy_Decision
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function authorize( Access_Policy_Request $r ): Access_Policy_Decision {
		$c       = $r->context();
		$teacher = 42 === $r->actor_user_id() && ! array_diff( $r->required_capabilities(), $this->caps );
		$self    = in_array( $r->actor_user_id(), array( 1, 2 ), true ) && 'participate' === $c->operation() && $c->learner_user_id() === $r->actor_user_id();
		return ( $teacher || $self ) && 'group:5' === $c->id() ? Access_Policy_Decision::allowed( $r->correlation_id(), Context_Authorization_Result::allowed( 'group', 'group:5', 'active', 'r7', $teacher ? 'owner' : 'member' ) ) : Access_Policy_Decision::denied( 403, 'denied', $r->correlation_id() );
	}
};
$gateway    = new class() implements Api\AddonAssignmentRosterGatewayV1, Api\AddonLearningContextGatewayV1 {
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param Api\AddonAssignmentRosterQueryV1 $query Synthetic query.
	 * @return Api\AddonAssignmentLearnerPageV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function listAssignmentLearners( Api\AddonAssignmentRosterQueryV1 $query ): Api\AddonAssignmentLearnerPageV1 {
		if ( '' !== $query->cursor() ) {
			return new Api\AddonAssignmentLearnerPageV1( true, array(), '', 'roster-7', null );
		}
		return new Api\AddonAssignmentLearnerPageV1( true, array( new Api\AddonAssignmentLearnerV1( 1, 'm1', '학생 1' ), new Api\AddonAssignmentLearnerV1( 2, 'm2', '학생 2' ), new Api\AddonAssignmentLearnerV1( 3, 'm3', '배포 제외' ) ), 'next-page', 'roster-7', null ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param Api\AddonTeachingContextQueryV1 $q Synthetic q.
	 * @return Api\AddonContextPageV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function listTeachingContexts( Api\AddonTeachingContextQueryV1 $q ): Api\AddonContextPageV1 {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param Api\AddonLearningContextQueryV1 $q Synthetic q.
	 * @return Api\AddonContextPageV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function listLearningContexts( Api\AddonLearningContextQueryV1 $q ): Api\AddonContextPageV1 {
		throw new LogicException( 'unused' ); }
	/**
	 * Return only the explicitly authorized synthetic context.
	 *
	 * @param Api\AddonContextAccessRequestV1 $q Synthetic q.
	 * @return Api\AddonContextAccessDecisionV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function authorize( Api\AddonContextAccessRequestV1 $q ): Api\AddonContextAccessDecisionV1 {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param Api\AddonContextSnapshotRequestV1 $q Synthetic q.
	 * @return Api\AddonContextSnapshotResultV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function snapshot( Api\AddonContextSnapshotRequestV1 $q ): Api\AddonContextSnapshotResultV1 {
		throw new LogicException( 'unused' ); }
};
$ai_gateway = new class() implements Api\AddonAiTaskGatewayV1 {
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param string $key Synthetic key.
	 * @return Api\AddonAiTaskRouteDecisionV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function canRoute( string $key ): Api\AddonAiTaskRouteDecisionV1 {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param string $key Synthetic key.
	 * @return Api\AddonAiTaskRoutingSnapshotV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function snapshot( string $key ): Api\AddonAiTaskRoutingSnapshotV1 {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param Api\AddonAiTaskRequestV1 $q Synthetic q.
	 * @return Api\AddonAiTaskResultV1
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function execute( Api\AddonAiTaskRequestV1 $q ): Api\AddonAiTaskResultV1 {
		throw new LogicException( 'unused' ); }
};
$snapshot   = new Api\AddonRuntimeSnapshotV1(
	'oj-ai-dashboard',
	OJ_AI_DASHBOARD_VERSION,
	Addon_Integration::PLATFORM_RANGE,
	'2.22.0',
	Addon_Integration::ADDON_API_RANGE,
	'1.17.0',
	'accepted',
	'',
	'catalog-1',
	Addon_Manifest::contribution_counts() + array(
		'console_local_nav'          => Addon_Manifest::local_nav_count(),
		'assessment_workflow_source' => 1,
		// The platform counts the registered participation source; the bridge must accept it.
		'participation_source'       => 1,
	),
	'workflow-test'
);
$runtime    = new Addon_Runtime_Bridge();
$runtime->connect(
	new class( $snapshot, $gateway, $ai_gateway ) implements Api\AddonRuntimeContextV1 {
		/**
		 * Create isolated dependencies for this integration fixture.
		 *
		 * @param mixed $state Synthetic state.
		 * @param mixed $groups Synthetic groups.
		 * @param mixed $ai Synthetic ai.
		 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
		 */
		public function __construct( private $state, private $groups, private $ai ) {}
		/**
		 * Fulfil the declared public gateway contract for this fixture.
		 *
		 * @return Api\AddonRuntimeSnapshotV1
		 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
		 */
		public function snapshot(): Api\AddonRuntimeSnapshotV1 {
			return $this->state; }
		/**
		 * Fulfil the declared public gateway contract for this fixture.
		 *
		 * @return Api\AddonContextGatewayV1
		 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
		 */
		public function contexts(): Api\AddonContextGatewayV1 {
			return $this->groups; }
		/**
		 * Fulfil the declared public gateway contract for this fixture.
		 *
		 * @return Api\AddonAiTaskGatewayV1
		 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
		 */
		public function aiTasks(): Api\AddonAiTaskGatewayV1 {
			return $this->ai; }
	}
);
$repository = new WordPress_Assessment_Workflow_Source( new WordPress_Submission_Evaluation_Query( $canonical, null, $db ), $canonical, $db );
$loader     = new Assessment_Workflow_Source( $policy, $runtime, $repository, $canonical );
$context    = array(
	'source'     => 'oj-ai-dashboard',
	'evaluation' => 'worksheet:' . $id,
	'assignment' => 'worksheet:' . $id,
	'student'    => 1,
);
$native     = $loader( 42, $context, 'read' );
verify_workflow( 0.0 === $native['confirmedGrade']['grade']['total'] && array() === $native['confirmedGrade']['grade']['items'], 'Preserve native zero and total-only absence without inventing rubric items.' );
verify_workflow( array( 1, 2 ) === array_column( $native['metadata']['students'], 'id' ) && '' === $native['metadata']['nextRosterCursor'], 'Read the complete active assignment targets rather than intersecting the current group roster.' );
verify_workflow( $native['sourceRevision'] === $loader( 42, $context + array( 'outputKind' => 'note' ), 'read' )['sourceRevision'], 'Permission hints do not alter source revision.' );
$policy->caps = array( Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS );
reject_workflow( fn () => $loader( 42, $context + array( 'outputKind' => 'note' ), 'output.save' ), 'Feedback permission cannot edit notes.' );
reject_workflow( fn () => $loader( 42, $context + array( 'publicationFields' => array( 'score' ) ), 'publication.save' ), 'Feedback permission cannot publish.' );
$policy->caps = array( Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS, Caps::MANAGE_STUDENT_NOTES, Caps::VIEW_REPORTS, Caps::PUBLISH_FEEDBACK );
foreach ( array( 'feedback', 'note', 'report' ) as $kind ) {
	reject_workflow( fn()=> $loader( 42, $context + array( 'outputKind' => $kind ), 'output.generate' ), 'No submission: block ' . $kind . ' generation.' );
	reject_workflow( fn()=> $loader( 42, $context + array( 'outputKind' => $kind ), 'output.approve' ), 'No submission: block ' . $kind . ' approval.' );
}
reject_workflow( fn()=> $loader( 42, $context + array( 'publicationFields' => array( 'score' ) ), 'publication.save' ), 'No submission: block publication while retaining the original gradebook exception score.' );
$native_query         = new class() implements \OJAI\Dashboard\Submission\Assessment\Port\Submission_Evaluation_Query_Port_Interface {
	/** Synthetic fixture state.
	 *
	 * @var array Synthetic process-local test data.
	 */
	public array $detail = array();
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param int    $actor Synthetic actor.
	 * @param string $type Synthetic type.
	 * @param string $id Synthetic id.
	 * @param string $revision Synthetic revision.
	 * @param string $assignment Synthetic assignment.
	 * @param string $cursor Synthetic cursor.
	 * @param int    $limit Synthetic limit.
	 * @return array
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function list_unevaluated_context( int $actor, string $type, string $id, string $revision, string $assignment, string $cursor, int $limit ): array {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param int    $actor Synthetic actor.
	 * @param string $type Synthetic type.
	 * @param string $id Synthetic id.
	 * @param string $revision Synthetic revision.
	 * @param string $assignment Synthetic assignment.
	 * @param string $state Synthetic state.
	 * @param string $cursor Synthetic cursor.
	 * @param int    $limit Synthetic limit.
	 * @return array
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function list_context( int $actor, string $type, string $id, string $revision, string $assignment, string $state, string $cursor, int $limit ): array {
		throw new LogicException( 'unused' ); }
	/**
	 * Fulfil the declared public gateway contract for this fixture.
	 *
	 * @param string $id Synthetic id.
	 * @param string $type Synthetic type.
	 * @param string $context Synthetic context.
	 * @param string $revision Synthetic revision.
	 * @return array|null
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function authorization_snapshot( string $id, string $type, string $context, string $revision ): ?array {
		throw new LogicException( 'unused' ); }
	/**
	 * Require the official result selection and return the declared Q17 projection.
	 *
	 * @param string $id Synthetic id.
	 * @param string $type Synthetic type.
	 * @param string $context Synthetic context.
	 * @param string $revision Synthetic revision.
	 * @param string $result_id Synthetic result id.
	 * @return array|null
	 * @throws \Throwable Fails a fixture assertion or propagates a source dependency failure.
	 */
	public function find_context( string $id, string $type, string $context, string $revision, string $result_id = '' ): ?array {
		verify_workflow( in_array( $result_id, array( 'official-result', 'official-result-two' ), true ), 'Select the official review result instead of a later AI proposal.' );
		$detail = $this->detail;
		if ( 'native-evaluation-two' === $id ) {
			$detail['evaluation']['learner']['user_id']         = 2;
			$detail['source']['submission_revision']['id']      = 'official-submission-two';
			$detail['source']['responses'][0]['answer']['text'] = '두 번째 학생의 별도 원문';
			$detail['reviews'][0]['id']                         = 'official-review-two';
			$detail['reviews'][0]['result_id']                  = 'official-result-two';
			$detail['reviews'][0]['official_score']             = '0.0000';
			$detail['reviews'][0]['score_decisions']['value']['items'][0]['official_points'] = '0.0000';
		}
		return $detail;
	}
};
$native_query->detail = array(
	'evaluation' => array(
		'assignment' => array( 'id' => $id ),
		'learner'    => array( 'user_id' => 1 ),
	),
	'source'     => array(
		'submission_revision' => array(
			'id'          => 'official-submission',
			'is_official' => true,
		),
		'bindings'            => array( $binding ),
		'responses'           => array(
			array(
				'response_id' => 'r1',
				'label'       => '설명 문항',
				'kind'        => 'text',
				'answer'      => array( 'text' => '본인 원문' ),
			),
		),
		'rubric'              => array( 'total_points' => '10.0000' ),
	),
	'reviews'    => array(
		array(
			'id'              => 'official-review',
			'is_official'     => true,
			'result_id'       => 'official-result',
			'official_score'  => '7.5000',
			'created_at_utc'  => '2026-12-03 10:00:00',
			'score_decisions' => array(
				'value' => array(
					'items' => array(
						array(
							'binding_key'     => $binding['binding_key'],
							'source'          => 'teacher_assigned',
							'official_points' => '7.5000',
							'reason_note'     => '원문 근거',
						),
					),
				),
			),
		),
	),
);
$db->insert(
	'oj_ai_submissions',
	array(
		'id'                          => 1,
		'assignment_id'               => 1,
		'learner_user_id'             => 1,
		'public_id'                   => 'native-submission',
		'state'                       => 'locked',
		'official_revision_public_id' => 'official-submission',
		'official_review_public_id'   => 'official-review',
		'official_review_hash'        => str_repeat( 'c', 64 ),
	)
);
$db->insert(
	'oj_ai_submission_revisions',
	array(
		'id'            => 1,
		'submission_id' => 1,
		'public_id'     => 'official-submission',
	)
);
$db->insert(
	'oj_ai_submission_evaluations',
	array(
		'id'                            => 1,
		'public_id'                     => 'native-evaluation',
		'submission_revision_public_id' => 'official-submission',
	)
);
$db->insert(
	'oj_ai_submission_evaluation_results',
	array(
		'id'                       => 1,
		'submission_evaluation_id' => 1,
		'public_id'                => 'official-result',
	)
);
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 1,
		'submission_evaluation_id'        => 1,
		'submission_evaluation_result_id' => 1,
		'public_id'                       => 'official-review',
		'content_hash'                    => str_repeat( 'c', 64 ),
		'decision'                        => 'adjusted',
		'created_by_user_id'              => 42,
	)
);
$normal       = new WordPress_Assessment_Workflow_Source( $native_query, $canonical, $db );
$normal_grade = $normal->official( $normal->assignment( $id ), $normal->target( $id, 1 ) );
verify_workflow( 7.5 === $normal_grade['grade']['total'] && 'teacher_assigned' === $normal_grade['grade']['items'][0]['source'], 'Preserve exact native manual criterion score and provenance through the Q17 value envelope.' );

$db->insert(
	'oj_ai_submissions',
	array(
		'id'                          => 2,
		'assignment_id'               => 1,
		'learner_user_id'             => 2,
		'public_id'                   => 'native-submission-two',
		'state'                       => 'locked',
		'official_revision_public_id' => 'official-submission-two',
		'official_review_public_id'   => 'official-review-two',
		'official_review_hash'        => str_repeat( 'd', 64 ),
	)
);
$db->insert(
	'oj_ai_submission_revisions',
	array(
		'id'            => 2,
		'submission_id' => 2,
		'public_id'     => 'official-submission-two',
	)
);
$db->insert(
	'oj_ai_submission_evaluations',
	array(
		'id'                            => 2,
		'public_id'                     => 'native-evaluation-two',
		'submission_revision_public_id' => 'official-submission-two',
	)
);
$db->insert(
	'oj_ai_submission_evaluation_results',
	array(
		'id'                       => 2,
		'submission_evaluation_id' => 2,
		'public_id'                => 'official-result-two',
	)
);
$db->insert(
	'oj_ai_submission_evaluation_reviews',
	array(
		'id'                              => 2,
		'submission_evaluation_id'        => 2,
		'submission_evaluation_result_id' => 2,
		'public_id'                       => 'official-review-two',
		'content_hash'                    => str_repeat( 'd', 64 ),
		'decision'                        => 'adjusted',
		'created_by_user_id'              => 42,
	)
);
$GLOBALS['native_test_consent'] = true;
$fixture_consent                = static fn ( array $destination ): bool => $GLOBALS['native_test_consent'] && 'fixture' === ( $destination['provider_key'] ?? '' ) && str_repeat( 'a', 64 ) === ( $destination['profile_fingerprint'] ?? '' );
$loader                         = new Assessment_Workflow_Source( $policy, $runtime, $normal, $canonical, $fixture_consent );
verify_workflow( 0.0 === $loader( 42, array_replace( $context, array( 'student' => 2 ) ), 'read' )['confirmedGrade']['grade']['total'], 'Submitted zero is distinct from a missing submission.' );

$ai_context        = $context + array( 'outputKind' => 'report' );
$guard_source      = $loader( 42, $ai_context, 'output.generate' );
$guard_destination = array(
	'task_key'            => 'assessment_report',
	'provider_key'        => 'fixture',
	'model_key'           => 'no-network-model',
	'profile_fingerprint' => str_repeat( 'a', 64 ),
	'profile_key'         => 'fixture',
	'routing_revision'    => 1,
	'role'                => 'primary',
);
verify_workflow( true === $guard_source['authorizeAi']( $guard_destination ), 'AI guard rechecks the current authorized native source and consent.' );
$GLOBALS['native_test_consent'] = false;
verify_workflow( false === $guard_source['authorizeAi']( $guard_destination ), 'Consent withdrawal after source loading blocks AI dispatch/result.' );
$GLOBALS['native_test_consent'] = true;
verify_workflow( false === $guard_source['authorizeAi']( array_replace( $guard_destination, array( 'task_key' => 'assessment_note' ) ) ), 'A report consent callback cannot authorize another task.' );
verify_workflow( array( 'responses' ) === array_keys( $guard_source['aiEvidence'] ) && ! isset( $guard_source['aiEvidence']['native'], $guard_source['aiEvidence']['metadata'] ), 'AI evidence includes only the explicit student-response allowlist.' );
$store    = new Native_Workflow_Memory();
$registry = new SourceRegistry();
$registry->register( 'oj-ai-dashboard', $loader );
/** Synthetic provider rechecks the same official consent callback before/after its fixture response. */
final class Native_Workflow_Ai {
	/**
	 * Return the explicit synthetic destination.
	 *
	 * @param string $task Task key.
	 * @return array
	 */
	public function routing( string $task ): array {
		return array(
			'task_key'            => $task,
			'provider_key'        => 'fixture',
			'model_key'           => 'no-network-model',
			'profile_fingerprint' => str_repeat( 'a', 64 ),
			'profile_key'         => 'fixture',
			'routing_revision'    => 1,
			'role'                => 'primary',
		); }
	/**
	 * Generate a test-only response after current source consent checks.
	 *
	 * @param string        $task Task key.
	 * @param array         $source Prompt-safe source.
	 * @param callable|null $authorize Current consent callback.
	 * @return array
	 * @throws \Throwable Denies missing or revoked synthetic consent.
	 */
	public function __invoke( string $task, array $source, ?callable $authorize = null ): array {
		if ( ! $authorize || true !== $authorize( $this->routing( $task ) ) ) {
			throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied( 'Fixture consent denied.' ); }
		verify_workflow( ! isset( $source['metadata'], $source['context'] ), 'AI input has no report metadata or canonical account context.' );
		$output = str_ends_with( $task, 'feedback' ) ? array(
			'feedback'  => '설명',
			'strengths' => '강점',
			'next'      => '다음 활동',
			'overall'   => '종합',
		) : array(
			'body'  => '확정 근거의 ' . $task,
			'basis' => '활동 근거',
		);
		if ( true !== $authorize( $this->routing( $task ) ) ) {
			throw new \CodingPanda\OjPlatform\Shared\Ai\AiDestinationDenied( 'Fixture consent revoked.' ); }
		return array(
			'output'   => $output,
			'approved' => false,
		);
	}
}
$fixture_ai         = new Native_Workflow_Ai();
$service            = new WorkflowService( $store, $registry, $fixture_ai );
$fixture_ai_consent = static fn ( string $kind, array $contexts ): array => array(
	'approved'     => true,
	'destinations' => array( $fixture_ai->routing( 'assessment_' . $kind ) ),
	'contexts'     => $contexts,
);
$serial             = 0;
$send               = function ( string $action, array $payload, array $ctx ) use ( $service, &$serial, $fixture_ai_consent ): array {
	if ( 'output.generate' === $action ) {
		$payload['aiConsent'] = $fixture_ai_consent( $payload['kind'], array( $ctx ) ); }
	$view = $service->read( 42, $ctx );
	return $service->execute(
		42,
		array(
			'action'           => $action,
			'context'          => $ctx,
			'payload'          => $payload,
			'expectedRevision' => $view['revision'],
			'sourceRevision'   => $view['source']['sourceRevision'],
			'rubricRevision'   => $view['source']['rubricRevision'],
			'commandId'        => 'native-command-' . ( ++$serial ),
		)
	);
};
foreach ( array( 'note', 'feedback', 'report' ) as $kind ) {
	$draft = $send( 'output.generate', array( 'kind' => $kind ), $context );
	verify_workflow( isset( $draft['outputs'][ $kind ]['draft'] ), $kind . ' individual generation.' );
	$approved = $send(
		'output.approve',
		array(
			'kind'           => $kind,
			'outputRevision' => $draft['outputs'][ $kind ]['draft']['revision'],
		),
		$context
	);
	verify_workflow( isset( $approved['outputs'][ $kind ]['approved'] ), $kind . ' individual approval.' );
	foreach ( array( 'output.generate', 'output.approve' ) as $action ) {
		$items = array();
		foreach ( array( 1, 2 ) as $student ) {
			$ctx     = array_replace( $context, array( 'student' => $student ) );
			$v       = $service->read( 42, $ctx );
			$items[] = array(
				'context'          => $ctx,
				'expectedRevision' => $v['revision'],
				'sourceRevision'   => $v['source']['sourceRevision'],
				'rubricRevision'   => $v['source']['rubricRevision'],
				'payload'          => 'output.approve' === $action ? array( 'outputRevision' => $v['outputs'][ $kind ]['draft']['revision'] ) : array(
					'replaceDraft' => true,
					'aiConsent'    => $fixture_ai_consent( $kind, array( $ctx ) ),
					'reason'       => '교사가 선택한 일괄 초안 재생성',
				),
			); }
		$result = $service->execute(
			42,
			array(
				'action'    => 'bulk',
				'commandId' => 'native-bulk-' . ( ++$serial ),
				'payload'   => array(
					'kind'   => $kind,
					'action' => $action,
					'items'  => $items,
				),
			)
		);
		verify_workflow( 2 === $result['success'] && 0 === $result['failed'], $kind . ' same-service bulk ' . $action . ': ' . json_encode( $result, JSON_UNESCAPED_UNICODE ) );
	}
}
$published                 = $send( 'publication.save', array( 'fields' => array( 'score', 'report' ) ), $context );
$GLOBALS['workflow_actor'] = 1;
$public                    = $service->read( 1, $context );
verify_workflow( $public['published'] && 7.5 === $public['publication']['score']['total'] && ! isset( $public['source'], $public['outputs'], $public['confirmedGrade'] ), 'Student sees only selected immutable public projection, preserving the native official score.' );
reject_workflow( fn () => $service->read( 1, array_replace( $context, array( 'student' => 2 ) ) ), 'Another learner is forbidden.' );
$before = $db->reads;
$batch  = $loader( 1, $context + array( 'publicationContexts' => array( $context ) ), 'publication.read.batch' );
verify_workflow( 1 === $db->reads - $before && array( $context ) === $batch['authorizedContexts'], 'Batch authorizes own active target in one owned SQL read.' );
$GLOBALS['workflow_actor'] = 42;
$send(
	'output.save',
	array(
		'kind' => 'report',
		'body' => '새 교사 초안',
	),
	$context
);
$GLOBALS['workflow_actor'] = 1;
verify_workflow( $public['publication'] === $service->read( 1, $context )['publication'], 'New teacher draft preserves published snapshot.' );
$GLOBALS['workflow_actor'] = 42;
$send( 'publication.save', array( 'revoke' => true ), $context );
$GLOBALS['workflow_actor'] = 1;
$revoked                   = $service->read( 1, $context );
verify_workflow( $revoked['publicationManaged'] && null === $revoked['publication'] && ! $revoked['published'], 'Explicit revoke remains managed and cannot revive native publication.' );

$GLOBALS['workflow_actor'] = 42;
$manual_body               = '교사가 직접 작성한 보고서입니다. 원문은 첨부 옵션으로만 표시합니다.';
$off                       = $send(
	'output.save',
	array(
		'kind'              => 'report',
		'body'              => $manual_body,
		'includeSubmission' => false,
	),
	$context
);
verify_workflow( $off['outputs']['report']['draft']['body'] === $manual_body && ! $off['outputs']['report']['draft']['includeSubmission'] && ! isset( $off['outputs']['report']['draft']['submissionSnapshot'] ), 'Submission off: handwritten body unchanged and no attachment.' );
$on     = $send(
	'output.save',
	array(
		'kind'              => 'report',
		'body'              => $manual_body,
		'includeSubmission' => true,
	),
	$context
);
$report = $on['outputs']['report']['draft'];
verify_workflow( $report['body'] === $manual_body && $report['includeSubmission'] && '본인 원문' === $report['submissionSnapshot']['payload']['responses'][0]['answer']['text'], 'Handwritten save attaches exact submitted source without AI regeneration.' );
verify_workflow( ! isset( $report['submissionSnapshot']['payload']['bindings'], $report['submissionSnapshot']['payload']['rubric'], $report['submissionSnapshot']['payload']['evidence'] ), 'Submission attachment omits teacher rubric, answers and AI evidence.' );
$approval = $send(
	'output.approve',
	array(
		'kind'           => 'report',
		'outputRevision' => $report['revision'],
	),
	$context
);
verify_workflow( $approval['outputs']['report']['approved']['submissionSnapshot'] === $report['submissionSnapshot'], 'Approval keeps an immutable submission attachment.' );
$public_on = $send( 'publication.save', array( 'fields' => array( 'score', 'report' ) ), $context );
verify_workflow( $public_on['publication']['report']['submissionSnapshot'] === $report['submissionSnapshot'], 'Publication keeps the exact approved attachment.' );
$approved_snapshot = $service->reportSnapshot( 42, $context, 'approved' );
verify_workflow( $approved_snapshot['report']['body'] === $manual_body && $approved_snapshot['context'] === $context && 'approved' === $approved_snapshot['version'], 'Teacher report view reads the selected student and immutable approved version.' );
$GLOBALS['workflow_actor'] = 1;
$student_snapshot          = $service->reportSnapshot( 1, $context, 'published' );
verify_workflow( $student_snapshot['report']['submissionSnapshot'] === $report['submissionSnapshot'], 'Student report view contains only their published attachment.' );
reject_workflow( fn()=> $service->reportSnapshot( 1, $context, 'draft' ), 'Student cannot request teacher draft PDF.' );
reject_workflow( fn()=> $service->reportSnapshot( 1, array_replace( $context, array( 'student' => 2 ) ), 'published' ), 'Another student report is forbidden.' );
$GLOBALS['workflow_actor'] = 42;
// Source authorization also protects the immutable report/PDF after native archive.
$archive_native_before = $loader( 42, $context, 'read' );
unset( $archive_native_before['authorizeAi'] );
$archive_store_before = serialize( $store->states );
foreach ( array( 'oj_ai_worksheets', 'oj_ai_assessment_projects' ) as $archive_table ) {
	if ( 'oj_ai_assessment_projects' === $archive_table ) {
		$db->insert(
			'oj_ai_assessment_projects',
			array(
				'id'    => 1,
				'state' => 'draft',
			)
		);
		$db->insert(
			'oj_ai_assessment_project_worksheets',
			array(
				'project_id'   => 1,
				'worksheet_id' => 1,
			)
		);
	}
	$db->pdo->exec( "UPDATE $archive_table SET state='archived' WHERE id=1" );
	$GLOBALS['workflow_actor'] = 1;
	reject_workflow( fn() => $service->read( 1, $context ), 'Archived source hides student public results.' );
	reject_workflow( fn() => $service->reportSnapshot( 1, $context, 'published' ), 'Archived source hides report/PDF and its attached original.' );
	reject_workflow( fn() => $loader( 1, $context + array( 'publicationContexts' => array( $context ) ), 'publication.read.batch' ), 'Archived source cannot authorize batch publication.' );
	$GLOBALS['workflow_actor'] = 42;
	$archived_teacher          = $loader( 42, $context, 'read' );
	unset( $archived_teacher['authorizeAi'] );
	verify_workflow( $archived_teacher === $archive_native_before, 'Teacher native grades, evidence and source revision are unchanged by archive.' );
	verify_workflow( serialize( $store->states ) === $archive_store_before, 'Archive does not write grades, approvals or public snapshots.' );
	$db->pdo->exec( "UPDATE $archive_table SET state='active' WHERE id=1" );
	$GLOBALS['workflow_actor'] = 1;
	verify_workflow( $service->reportSnapshot( 1, $context, 'published' ) === $student_snapshot, 'Restore reads the exact original published report and attached submission.' );
}
$GLOBALS['workflow_actor'] = 42;
$new_off                   = $send(
	'output.save',
	array(
		'kind'              => 'report',
		'body'              => '새 수기 초안',
		'includeSubmission' => false,
	),
	$context
);
verify_workflow( $new_off['outputs']['report']['approved']['submissionSnapshot'] === $report['submissionSnapshot'] && $new_off['publication']['report']['submissionSnapshot'] === $report['submissionSnapshot'], 'New off draft preserves prior approved and public attachment.' );
$on_html  = \OJAI\Dashboard\Platform\Assessment_Report_Html::render( $approved_snapshot );
$off_html = \OJAI\Dashboard\Platform\Assessment_Report_Html::render(
	array_replace(
		$approved_snapshot,
		array(
			'report'  => $new_off['outputs']['report']['draft'],
			'version' => 'draft',
		)
	)
);
verify_workflow( str_contains( $on_html, '본인 원문' ) && ! str_contains( $off_html, '본인 원문' ), 'PDF serializer honors attachment on/off without inserting raw response into report body.' );
$unsafe                   = $approved_snapshot;
$unsafe['report']['body'] = '<img src=x onerror=alert(1)><script>bad()</script>';
$escaped                  = \OJAI\Dashboard\Platform\Assessment_Report_Html::render( $unsafe );
verify_workflow( ! str_contains( $escaped, '<script>' ) && str_contains( $escaped, '&lt;script&gt;' ), 'Report/PDF text is escaped, not executable markup.' );
$public_html = \OJAI\Dashboard\Platform\Worksheet_Public_Result::html(
	array(
		'publication' => $public_on['publication'],
		'published'   => true,
	),
	$context
);
verify_workflow( str_contains( $public_html, '보고서 PDF 다운로드' ) && str_contains( $public_html, '본인 원문' ) && ! str_contains( $public_html, '공개 결과 보기' ), 'Student native result directly shows published report with no intermediate entry screen.' );
$revoked_html = \OJAI\Dashboard\Platform\Worksheet_Public_Result::html(
	array(
		'publication' => null,
		'published'   => false,
	),
	$context
);
verify_workflow( ! str_contains( $revoked_html, '본인 원문' ) && ! str_contains( $revoked_html, 'data-worksheet-public-pdf' ), 'Revoked publication never renders previous report or download.' );
if ( '1' === getenv( 'OJAI_NATIVE_PDF_CHECK' ) ) {
	require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
	if ( ! defined( 'OJ_AI_DASHBOARD_DIR' ) ) {
		define( 'OJ_AI_DASHBOARD_DIR', dirname( __DIR__, 2 ) );
	}
	$renderer = new \OJAI\Dashboard\Reporting\WorksheetPdf\Infrastructure\Dompdf_Html_To_Pdf_Renderer();
	$pdf      = $renderer->render( $on_html );
	verify_workflow( str_starts_with( $pdf->bytes(), '%PDF-' ) && $pdf->page_count() >= 1, 'Existing Dompdf renderer and packaged Korean font create a real PDF.' );
	$out = getenv( 'OJAI_NATIVE_ARTIFACT_DIR' );
	if ( $out ) {
		file_put_contents( $out . '/report-submission-on.pdf', $pdf->bytes() );
		file_put_contents( $out . '/report-submission-off.pdf', $renderer->render( $off_html )->bytes() );}
}

// A report-only teacher has a real document roster, but never receives the private grading DTO.
$saved_caps   = $policy->caps;
$policy->caps = array( Caps::VIEW_WORKSPACE, Caps::VIEW_REPORTS );
$scope        = array(
	'context_type'     => 'group',
	'context_id'       => 'group:5',
	'context_revision' => 'r7',
	'cursor'           => '',
);
$before       = $db->reads;
$scopes       = $loader->scopes( 42, $scope );
verify_workflow( 1 === count( $scopes['items'] ) && $scopes['items'][0]['id'] === $id, 'Report-only discovery lists only the current context distribution.' );
verify_workflow( 1 === $db->reads - $before, 'Scope discovery is one bounded owned SQL query, not a grading-detail loop.' );
reject_workflow( fn()=>$loader->scopes( 42, array_replace( $scope, array( 'context_id' => 'group:6' ) ) ), 'Other group scope is denied.' );
reject_workflow( fn()=>$loader->scopes( 42, array_replace( $scope, array( 'context_revision' => 'stale' ) ) ), 'Stale group revision is denied.' );
reject_workflow( fn()=>$loader->scopes( 42, array_replace( $scope, array( 'cursor' => 'unsafe-cursor' ) ) ), 'Invalid scope cursor is denied.' );
$limited_source = $loader( 42, $context, 'read' );
verify_workflow( ! $limited_source['metadata']['canReadGrading'] && ! $limited_source['metadata']['canGrade'] && ! $limited_source['metadata']['canReadSubmission'] && ! $limited_source['metadata']['submissionAvailable'] && $limited_source['metadata']['hasOfficialSubmission'], 'Report-only permissions distinguish existence from original-answer access.' );
verify_workflow( null === $limited_source['submission'] && array() === $limited_source['aiEvidence']['responses'] && array() === $limited_source['aiRubric'], 'Report-only readers never attach or send private source answers/rubrics to AI.' );
$limited_view = $service->read( 42, $context );
verify_workflow( array() === $limited_view['source']['rubric'] && array() === $limited_view['source']['evidence'] && ! isset( $limited_view['gradeDraft'] ) && ! isset( $limited_view['confirmedGrade']['grade']['items'] ), 'Common report view removes private rubric, evidence, and drafts.' );
reject_workflow( fn()=>$service->reportSnapshot( 42, $context, 'approved' ), 'An existing source-attached report cannot be downloaded by a report-only reader.' );
reject_workflow(
	fn()=>$send(
		'output.save',
		array(
			'kind'              => 'report',
			'body'              => '범위 검증',
			'includeSubmission' => true,
		),
		$context
	),
	'Report-only reader cannot create a new source attachment.'
);
$policy->caps = $saved_caps;
$native_query->detail['reviews'][0]['official_score'] = '9.0000';
reject_workflow( fn () => $normal->official( $normal->assignment( $id ), $normal->target( $id, 1 ) ), 'Reject corrupted total instead of exporting inconsistent native scores.' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only numeric assertion count.
echo 'Native activity workflow: ' . $checks . " checks passed (owned SQLite source; real shared service; in-memory workflow store and AI fixture).\n";
