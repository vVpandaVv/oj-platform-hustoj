<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
ob_start();
require __DIR__ . '/assessment-workflow-source.php';
ob_end_clean();

use OJAI\Dashboard\Platform\Participation_Source;
use OJAI\Dashboard\Submission\Student\Infrastructure\WordPress_Participation_Repository;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Access_Policy_Decision, Context_Authorization_Result};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

$participation_checks = 0;
/**
 * Require the observed native participation invariant in the isolated fixture.
 *
 * @param bool   $ok Observed invariant.
 * @param string $reason Original teacher command reason.
 * @throws \Throwable Propagates validation or dependency failures.
 */
function verify_participation( bool $ok, string $reason ): void {
	global $participation_checks;
	++$participation_checks;
	if ( ! $ok ) {
		throw new RuntimeException( $reason ); }
}
/**
 * Require the forbidden native operation to fail with its expected status.
 *
 * @param callable $run Forbidden operation to execute.
 * @param int      $status Expected failure status.
 * @param string   $reason Original teacher command reason.
 * @throws \Throwable Propagates validation or dependency failures.
 */
function reject_participation( callable $run, int $status, string $reason ): void {
	try {
		$run();
	} catch ( DomainException $error ) {
		verify_participation( $status === $error->getCode(), $reason );
		return; }
	throw new RuntimeException( 'Not rejected: ' . $reason );
}
$native_db            = new class( $db ) {
	/** Current isolated database error.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Connect the owned repositories and public platform dependencies.
	 *
	 * @param object $database Owned database connection.
	 */
	public function __construct( private object $database ) {}
	/**
	 * Reserve common participation before the original native start.
	 *
	 * @param string $sql Owned prepared SQL statement.
	 * @param mixed  ...$values SQL placeholder values.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function prepare( string $sql, ...$values ): string {
		return $this->database->prepare( $sql, ...$values ); }
	/**
	 * Execute owned repository SQL against the isolated native schema.
	 *
	 * @param string $sql Owned prepared SQL statement.
	 * @param string $format Requested database result format.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function get_row( string $sql, string $format ): ?array {
		return $this->database->get_results( preg_replace( '/ FOR UPDATE$/D', '', $sql ), $format )[0] ?? null; }
	/**
	 * Execute owned repository SQL against the isolated native schema.
	 *
	 * @param string $sql Owned prepared SQL statement.
	 * @param string $format Requested database result format.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function get_results( string $sql, string $format ): array {
		return $this->database->get_results( $sql, $format ); }
	/**
	 * Execute the native preparation metadata transaction in owned SQLite.
	 *
	 * @param string $sql Original production transaction statement.
	 * @return int|false
	 */
	public function query( string $sql ): int|false {
		return $this->database->pdo->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql );
	}
	/**
	 * Append production native audit metadata without changing answer records.
	 *
	 * @param string $table Owned native table.
	 * @param array  $row Original metadata row.
	 * @return int
	 */
	public function insert( string $table, array $row ): int {
		$this->database->insert( $table, $row );
		return 1;
	}
};
$native_policy        = new class() implements Access_Policy_Port_Interface {
	/** Whether the original context is currently active.
	 *
	 * @var bool
	 */
	public bool $active = true;
	/**
	 * Return only the explicitly granted native fixture authorization.
	 *
	 * @param Access_Policy_Request $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function authorize( Access_Policy_Request $request ): Access_Policy_Decision {
		$context = $request->context();
		$actor   = $request->actor_user_id();
		$teacher = 42 === $actor;
		if ( ! $context ) {
			return $teacher ? Access_Policy_Decision::allowed( $request->correlation_id() ) : Access_Policy_Decision::denied( 403, 'denied', $request->correlation_id() ); }
		$self = 1 === $actor && 1 === $context->learner_user_id() && 'participate' === $context->operation();
		return $this->active && ( $teacher || $self ) && 'group:5' === $context->id() && 'r7' === $context->expected_revision()
			? Access_Policy_Decision::allowed( $request->correlation_id(), Context_Authorization_Result::allowed( 'group', 'group:5', 'active', 'r7', $teacher ? 'owner' : 'member' ) )
			: Access_Policy_Decision::denied( 403, 'denied', $request->correlation_id() );
	}
};
$native_repository    = new WordPress_Participation_Repository( $native_db );
$participation_source = new Participation_Source( $runtime, $native_policy, $native_repository );
$db->pdo->exec( "UPDATE oj_ai_worksheets SET owner_user_id=42,lock_version=7 WHERE public_id='" . $id . "'" );
$db->pdo->exec( "UPDATE oj_ai_assignments SET state='open',closes_at_utc='" . gmdate( 'Y-m-d H:i:s', time() + 3600 ) . "' WHERE public_id='" . $id . "'" );
$db->pdo->exec( 'DELETE FROM oj_ai_submissions WHERE learner_user_id=1' );
$GLOBALS['workflow_actor'] = 42;
$scope                     = Participation_Source::scope( $id, $id );
$draft                     = $participation_source( 42, Participation_Source::scope( $id ), 'policy.read' );
verify_participation( $draft['teacher'] && ! $draft['policyRequired'], 'Draft settings use worksheet ownership and original capabilities without inventing a group.' );
$GLOBALS['workflow_actor'] = 1;
reject_participation( fn() => $participation_source( 1, Participation_Source::scope( $id ), 'policy.save' ), 403, 'A learner cannot configure worksheet draft policy.' );
$native_context = $scope + array( 'student' => 1 );
$unconfigured   = $participation_source( 1, $native_context, 'prepare' );
verify_participation( ! $unconfigured['policyRequired'] && 'not_started' === $unconfigured['native']['state'], 'The pre-existing native target remains unmanaged.' );
verify_participation( null === $participation_source->prepare( 1, $id, 'old' ), 'No common start is created for an old unmarked distribution.' );
$foreign            = $native_context;
$foreign['student'] = 2;
reject_participation( fn() => $participation_source( 1, $foreign, 'resume' ), 403, 'Another learner is outside the native authority.' );
$boundary = new class( $participation_source ) {
	/** Whether the explicit gateway simulates a pin failure.
	 *
	 * @var bool
	 */
	public bool $fail_pin = false;
	/** Ordered gateway boundary calls.
	 *
	 * @var array
	 */
	public array $calls = array();
	/**
	 * Connect the owned repositories and public platform dependencies.
	 *
	 * @param object $source Actual source authorization callback.
	 */
	public function __construct( private object $source ) {}
	/**
	 * Provide the explicit platform gateway boundary for the native fixture.
	 *
	 * @param int   $actor Current authenticated actor.
	 * @param array $context Exact native scope and generation.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function policy( int $actor, array $context ): array {
		( $this->source )( $actor, $context, 'policy.read' );
		return array(
			'managed'  => false,
			'revision' => 0,
			'policy'   => \CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy::defaults(),
		); }
	/**
	 * Exercise native authorization before recording the fixture policy pin.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param array  $context Exact native scope and generation.
	 * @param int    $expected Expected policy revision.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function freezePolicy( int $actor, array $context, int $expected, string $request ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Mirrors the public platform gateway method name.
		$trusted = ( $this->source )( $actor, $context, 'policy.freeze' );
		verify_participation( $trusted['policyRequired'], 'A native publication being committed is required even before its audit receipt is visible.' );
		if ( $this->fail_pin ) {
			throw new DomainException( 'pin unavailable', 503 ); }
		$this->calls[] = 'freeze';
		return array( 'pinnedRevision' => 1 );
	}
	/**
	 * Reserve common participation before the original native start.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param array  $context Exact native scope and generation.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function prepare( int $actor, array $context, string $request ): array {
		$source        = ( $this->source )( $actor, $context + array( 'student' => $actor ), 'prepare' );
		$this->calls[] = 'prepare';
		return array(
			'managed'       => true,
			'reservationId' => 'native-reservation',
		); }
	/**
	 * Require the real committed native generation at the explicit gateway boundary.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param array  $context Exact native scope and generation.
	 * @param string $reservation Prepared common participation receipt.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function begin( int $actor, array $context, string $reservation, string $request ): array {
		$source = ( $this->source )( $actor, $context, 'begin', array( 'reservation' => array( 'preparationRevision' => 'initial' ) ) );
		verify_participation( 'active' === $source['native']['state'], 'Bind requires the real started native answer root.' );
		$this->calls[] = 'begin';
		return array(); }
	/**
	 * Reauthorize the original native generation at the explicit gateway boundary.
	 *
	 * @param int   $actor Current authenticated actor.
	 * @param array $context Exact native scope and generation.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function resume( int $actor, array $context ): array {
		( $this->source )( $actor, $context, 'resume' );
		$this->calls[] = 'resume';
		return array(); }
	/**
	 * Require the native terminal state at the explicit gateway boundary.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param array  $context Exact native scope and generation.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function end( int $actor, array $context, string $request ): array {
		$source = ( $this->source )( $actor, $context, 'end' );
		if ( 'finished' !== $source['native']['state'] ) {
			throw new DomainException( 'native still active', 409 );
		} $this->calls[] = 'end';
		return array(); }
};
( new ReflectionProperty( $runtime, 'participation_gateway' ) )->setValue( $runtime, $boundary );
$GLOBALS['workflow_actor'] = 42;
$marker                    = $participation_source->pin( 42, $id );
verify_participation(
	$marker === array(
		'assignment' => $id,
		'revision'   => 1,
	),
	'Publication obtains the immutable pin through the public gateway.'
);
$metadata = json_encode( array( 'participation' => $marker ), JSON_THROW_ON_ERROR );
$db->insert(
	'oj_ai_audit_events',
	array(
		'id'               => 9999,
		'public_id'        => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
		'object_type'      => 'assignment',
		'object_public_id' => $id,
		'action_key'       => 'assignment.created',
		'metadata_json'    => $metadata,
		'metadata_hash'    => hash( 'sha256', $metadata ),
	)
);
$GLOBALS['workflow_actor'] = 1;
$reservation               = $participation_source->prepare( 1, $id, 'start-1' );
verify_participation( $reservation['managed'], 'A pinned distribution prepares the common parent before native start.' );
$submission = '01ARZ3NDEKTSV4RRFFQ69G5FAA';
$db->insert(
	'oj_ai_submissions',
	array(
		'id'                  => 991,
		'public_id'           => $submission,
		'assignment_id'       => 1,
		'learner_user_id'     => 1,
		'state'               => 'draft',
		'started_at_utc'      => gmdate( 'Y-m-d H:i:s' ),
		'lock_version'        => 0,
		'official_attempt_no' => 0,
	)
);
$participation_source->begun( 1, $id, $reservation );
$context = $native_context + array( 'attempt' => $submission . ':initial' );
$read    = $participation_source( 1, $context, 'resume' );
verify_participation( $read['policyRequired'] && $read['native']['attempt'] === $context['attempt'], 'Actual answer root is the initial generation.' );
$db->pdo->exec( 'UPDATE oj_ai_submissions SET lock_version=104,official_attempt_no=4 WHERE id=991' );
verify_participation( $participation_source( 1, $context, 'resume' )['native']['attempt'] === $context['attempt'], 'Autosave CAS and official submission count never become control generations.' );
$request = array(
	'kind'   => 'rest',
	'method' => 'POST',
	'path'   => '/oj-ai/v1/me/submissions/' . $submission . '/commands/autosave',
);
verify_participation( $participation_source( 1, $context, 'request', array( 'request' => $request ) )['requestAllowed'], 'The exact native autosave stays accessible.' );
$request['path'] = '/oj-ai/v1/me/submissions/01ARZ3NDEKTSV4RRFFQ69G5FAB/commands/autosave';
verify_participation( ! $participation_source( 1, $context, 'request', array( 'request' => $request ) )['requestAllowed'], 'Another answer root is not a required resource.' );
reject_participation( fn() => $participation_source->finished( 1, $id ), 409, 'A student cannot release access controls before native submission.' );
$db->pdo->exec( "UPDATE oj_ai_submissions SET state='submitted' WHERE id=991" );
$participation_source->finished( 1, $id );
verify_participation( 'end' === end( $boundary->calls ), 'The native submitted state releases the parent without changing grades.' );
$reopen = '01ARZ3NDEKTSV4RRFFQ69G5FAC';
$db->insert(
	'oj_ai_submission_receipts',
	array(
		'id'            => 992,
		'public_id'     => $reopen,
		'submission_id' => 991,
		'receipt_no'    => 2,
		'action'        => 'reopen',
	)
);
$db->pdo->exec( "UPDATE oj_ai_submissions SET state='reopened' WHERE id=991" );
reject_participation( fn() => $participation_source( 1, $context, 'resume' ), 409, 'A teacher reopen invalidates the former generation.' );
$context['attempt'] = $submission . ':' . $reopen;
verify_participation( $participation_source( 1, $context, 'resume' )['native']['attempt'] === $context['attempt'], 'The immutable teacher reopen receipt defines a fresh stable generation.' );
$native_policy->active = false;
reject_participation( fn() => $participation_source( 1, $context, 'resume' ), 403, 'Revoked native group access always wins over the common allowlist.' );
$native_policy->active = true;
$db->pdo->exec( "UPDATE oj_ai_audit_events SET metadata_hash='bad' WHERE id=9999" );
reject_participation( fn() => $participation_source( 1, $context, 'resume' ), 503, 'Corrupt native pin evidence fails closed.' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only numeric assertion count.
echo 'Worksheet participation: ' . $participation_checks . " checks passed (native SQLite source, explicit gateway boundary).\n";
