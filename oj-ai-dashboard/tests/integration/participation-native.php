<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
require __DIR__ . '/participation-source.php';
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'CodingPanda\\OjPlatform\\Kernel\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__, 3 ) . '/oj-integration-rebuild/oj-platform/src/Kernel/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file; }
		}
	}
);
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService, SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context, Policy};
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;

$participation_checks = 0;
$db->pdo->exec( "UPDATE oj_ai_audit_events SET metadata_hash='" . hash( 'sha256', $metadata ) . "' WHERE id=9999" );
$common_clock = time();
$registry     = new SourceRegistry();
$registry->register( 'oj-ai-dashboard', $participation_source );
$common_store   = new MemoryParticipationRepository();
$common_service = new ParticipationService(
	$common_store,
	$registry,
	static function () use ( &$common_clock ): int {
		return $common_clock;
	}
);
$actual_gateway = new AddonParticipationGateway( 'oj-ai-dashboard', $common_service );
( new ReflectionProperty( $runtime, 'participation_gateway' ) )->setValue( $runtime, $actual_gateway );
$GLOBALS['workflow_actor']      = 42;
$policy                         = Policy::defaults();
$policy['monitoring']           = false;
$policy['restrictionExpiresAt'] = Policy::stamp( $common_clock + 20 );
$actual_gateway->savePolicy( 42, $draft['scope'], $policy, 0, 'worksheet-native-policy-0001' );
$pinned = $actual_gateway->freezePolicy( 42, $scope, 1, 'worksheet-native-freeze-0001' );
verify_participation( 1 === $pinned['pinnedRevision'], 'The real public gateway pins the native worksheet distribution.' );
$GLOBALS['workflow_actor'] = 1;
$pending                   = $actual_gateway->prepare( 1, $scope, 'worksheet-prepared-before-reopen' );
$changed_before_bind       = '01ARZ3NDEKTSV4RRFFQ69G5FAF';
$db->insert(
	'oj_ai_submission_receipts',
	array(
		'id'            => 995,
		'public_id'     => $changed_before_bind,
		'submission_id' => 991,
		'receipt_no'    => 3,
		'action'        => 'reopen',
	)
);
$changed_context = $scope + array(
	'student' => 1,
	'attempt' => $submission . ':' . $changed_before_bind,
);
reject_participation( fn() => $actual_gateway->begin( 1, $changed_context, $pending['reservationId'], 'worksheet-old-prepared-bind' ), 409, 'A native reopen cannot substitute its generation into an older prepared reservation.' );
verify_participation( 'prepared' === $common_store->lease( $pending['reservationId'] )['status'], 'Rejected cross-generation bind does not alter the prior preparation.' );
$GLOBALS['workflow_actor'] = 42;
$participation_source->after_control( 42, $submission, 'worksheet-prepared-reopen-control', '준비 중 재작성 허용', 'reopen', $changed_before_bind );
verify_participation( 'released' === $common_store->lease( $pending['reservationId'] )['status'], 'The teacher releases only the old prepared generation using its trusted native preparation revision.' );
$GLOBALS['workflow_actor'] = 1;
$reopen                    = $changed_before_bind;
$before                    = $native_repository->native( $id, 1 );
$participation_source->resume_current( 1, $id, 'worksheet-continue-0001' );
$state = $actual_gateway->state( 1 );
$first = $state['participation'];
verify_participation( $state['managed'] && 'active' === $first['status'] && $first['context']['attempt'] === $submission . ':' . $reopen, 'Explicit continue binds the real reopened generation through the actual platform service.' );
verify_participation( $before === $native_repository->native( $id, 1 ), 'Common continue changes no native answer root, state, timer or official submission count.' );
$participation_source->assert_editing( 1, $id );
verify_participation( false === $actual_gateway->events( 1, $first['id'], array() )['collected'], 'Monitoring OFF still admits native editing while storing no observations.' );
$request = array(
	'kind'   => 'rest',
	'key'    => '/oj-ai/v1/me/submissions/' . $submission . '/commands/autosave',
	'path'   => '/oj-ai/v1/me/submissions/' . $submission . '/commands/autosave',
	'method' => 'POST',
);
verify_participation( $actual_gateway->guard( 1, $request )['allowed'], 'The real platform guard permits the exact original autosave operation.' );
$request['path'] = '/oj-ai/v1/me/submissions/01ARZ3NDEKTSV4RRFFQ69G5FAT/commands/autosave';
$request['key']  = $request['path'];
verify_participation( ! $actual_gateway->guard( 1, $request )['allowed'], 'Another native submission is rejected by the actual central guard.' );
$request = array(
	'kind'   => 'rest',
	'key'    => '/oj-ai/v1/session-nonce',
	'path'   => '/oj-ai/v1/session-nonce',
	'method' => 'GET',
);
verify_participation( $actual_gateway->guard( 1, $request )['allowed'], 'The original authenticated nonce recovery route is available.' );
$next_reopen = '01ARZ3NDEKTSV4RRFFQ69G5FAD';
$db->insert(
	'oj_ai_submission_receipts',
	array(
		'id'            => 993,
		'public_id'     => $next_reopen,
		'submission_id' => 991,
		'receipt_no'    => 4,
		'action'        => 'reopen',
	)
);
$GLOBALS['workflow_actor'] = 42;
$participation_source->after_control( 42, $submission, 'worksheet-teacher-control-0001', '재작성 허용', 'reopen', $next_reopen );
verify_participation( 'released' === $common_store->lease( $first['id'] )['status'], 'A committed native teacher reopen releases the exact previous common generation.' );
$GLOBALS['workflow_actor'] = 1;
$participation_source->resume_current( 1, $id, 'worksheet-continue-0002' );
$second = $actual_gateway->state( 1 )['participation'];
verify_participation( $second['id'] !== $first['id'] && $second['context']['attempt'] === $submission . ':' . $next_reopen, 'The new native reopen obtains its own common participation identity.' );
$GLOBALS['workflow_actor'] = 42;
$participation_source->after_control( 42, $submission, 'worksheet-teacher-control-0001', '재작성 허용', 'reopen', $next_reopen );
verify_participation( 'active' === $common_store->lease( $second['id'] )['status'], 'Replaying the old teacher command cannot release the newly started generation.' );
$later = '01ARZ3NDEKTSV4RRFFQ69G5FAE';
$db->insert(
	'oj_ai_submission_receipts',
	array(
		'id'            => 994,
		'public_id'     => $later,
		'submission_id' => 991,
		'receipt_no'    => 5,
		'action'        => 'reopen',
	)
);
$participation_source->after_control( 42, $submission, 'worksheet-teacher-control-0001', '재작성 허용', 'reopen', $next_reopen );
verify_participation( 'active' === $common_store->lease( $second['id'] )['status'], 'An obsolete native control receipt has no effect on a later run.' );
$db->pdo->exec( 'DELETE FROM oj_ai_submission_receipts WHERE id=994' );
$GLOBALS['workflow_actor'] = 1;
$before                    = $native_repository->native( $id, 1 );
$common_clock             += 21;
verify_participation( ! $actual_gateway->state( 1 )['managed'], 'The common policy expires at the fixed server deadline.' );
$participation_source->assert_editing( 1, $id );
verify_participation( $before === $native_repository->native( $id, 1 ), 'The native answer remains editable and unchanged after common policy expiry.' );
$participation_source->resume_current( 1, $id, 'worksheet-continue-after-expiry' );
$leases = $common_store->leases( Context::key( $scope ), array( 1 ), 100 );
verify_participation( 3 === count( $leases ) && 'expired' === $common_store->lease( $second['id'] )['status'], 'Continue after expiry does not silently create another controlled participation.' );
$db->pdo->exec( "UPDATE oj_ai_submissions SET state='submitted' WHERE id=991" );
$participation_source->finished( 1, $id );
$participation_source->finished( 1, $id );
verify_participation( 'submitted' === $native_repository->native( $id, 1 )['submission_state'], 'Repeated real common end preserves the original submitted record.' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only numeric assertion count.
echo 'Worksheet actual common participation: ' . $participation_checks . " checks passed.\n";
