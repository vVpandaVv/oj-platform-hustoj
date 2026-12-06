<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Context_Scope};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Student\Infrastructure\WordPress_Participation_Repository;
use OJAI\Dashboard\Submission\Student\Port\Participation_Lifecycle_Port_Interface;
use OJAI\Dashboard\Submission\Assignment\Port\Participation_Publication_Port_Interface;

/** Public platform policy adapter backed by the worksheet's original ACL and native lifecycle. */
final class Participation_Source implements Participation_Lifecycle_Port_Interface, Participation_Publication_Port_Interface, \OJAI\Dashboard\Submission\Teacher\Port\Participation_Control_Port_Interface {
	/** Native publication transaction before its immutable audit receipt.
	 *
	 * @var array<string,bool>
	 */
	private array $pending_publications = array();
	/**
	 * Connect the owned repositories and public platform dependencies.
	 *
	 * @param Addon_Runtime_Bridge               $runtime Accepted public platform runtime bridge.
	 * @param Access_Policy_Port_Interface       $policy Original activity access policy.
	 * @param WordPress_Participation_Repository $repository Owned participation record reader.
	 */
	public function __construct( private Addon_Runtime_Bridge $runtime, private Access_Policy_Port_Interface $policy, private WordPress_Participation_Repository $repository ) {}

	/**
	 * Build the stable worksheet and distribution scope.
	 *
	 * @param string $worksheet Worksheet public identifier.
	 * @param string $deployment Native distribution or draft identifier.
	 */
	public static function scope( string $worksheet, string $deployment = 'draft' ): array {
		return array(
			'source'     => 'oj-ai-dashboard',
			'assignment' => $worksheet,
			'deployment' => $deployment,
		);
	}

	/**
	 * Authorize the exact native scope and operation before applying the common participation policy.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param array  $context Exact native scope and generation.
	 * @param string $operation Requested source operation.
	 * @param array  $payload Trusted module payload.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function __invoke( int $actor, array $context, string $operation, array $payload = array() ): array {
		if ( $actor < 1 || $actor !== get_current_user_id() || 'oj-ai-dashboard' !== ( $context['source'] ?? '' ) ) {
			throw new \DomainException( '활동지 평가의 로그인과 출처를 확인하세요.', 403 ); }
		$worksheet  = (string) ( $context['assignment'] ?? '' );
		$deployment = (string) ( $context['deployment'] ?? '' );
		$draft      = 'draft' === $deployment;
		$row        = $draft ? $this->repository->worksheet( $worksheet ) : $this->repository->assignment( $deployment );
		if ( ! $row || ( ! $draft && $row['worksheet_public_id'] !== $worksheet ) ) {
			throw new \DomainException( '활동지와 배포 범위를 확인하세요.', 403 ); }
		$teacher           = $draft ? $this->draft_allowed( $actor, $row ) : $this->allowed( $actor, $row, true, null, $operation );
		$student           = (int) ( $context['student'] ?? $actor );
		$native            = null;
		$student_operation = in_array( $operation, array( 'prepare', 'begin', 'resume', 'end', 'prepare.cancel', 'request' ), true );
		$teacher_control   = $teacher && in_array( $operation, array( 'release', 'ack' ), true );
		if ( ! $teacher || $student_operation || isset( $context['attempt'] ) || ( $teacher_control && isset( $context['student'] ) ) ) {
			if ( $draft || ( $student_operation && $student !== $actor ) || ( ! $teacher && ( $student !== $actor || ! $this->allowed( $actor, $row, false, $student ) ) ) || ( $student_operation && ! $this->allowed( $actor, $row, false, $student ) ) ) {
				throw new \DomainException( '본인의 활동지 응시만 열 수 있습니다.', 403 ); }
			$native = $this->repository->native( $deployment, $student );
			if ( ! $native ) {
				throw new \DomainException( '현재 배포의 참여 대상이 아닙니다.', 403 ); }
		}
		if ( in_array( $operation, array( 'policy.save', 'policy.freeze', 'monitor', 'release', 'extend', 'ack' ), true ) && ! $teacher ) {
			throw new \DomainException( '담당 교사만 응시 설정과 현황을 관리할 수 있습니다.', 403 ); }
		$marker = $draft ? null : $this->repository->marker( $deployment );
		$result = array(
			'authorized'     => true,
			'teacher'        => $teacher,
			'scope'          => self::scope( $worksheet, $deployment ),
			'revision'       => $draft ? (string) $row['lock_version'] : (string) $row['publication_hash'],
			'policyRequired' => null !== $marker || isset( $this->pending_publications[ $deployment ] ),
			'returnUrl'      => '/oj-addons/oj-ai-dashboard/assignments/' . $deployment,
			'title'          => (string) ( $draft ? $row['title'] : $row['title_snapshot'] ),
		);
		if ( ! $draft ) {
			$result['policyScope'] = self::scope( $worksheet ); }
		if ( $native ) {
			$result['preparationRevision'] = ! empty( $native['reopen_id'] ) ? (string) $native['reopen_id'] : 'initial';
			if ( 'begin' === $operation && $result['policyRequired'] ) {
				$prepared = $payload['reservation']['preparationRevision'] ?? null;
				if ( ! is_string( $prepared ) ) {
					throw new \DomainException( '응시 준비 회차의 연결 정보를 확인하지 못했습니다.', 503 ); }
				if ( $prepared !== $result['preparationRevision'] ) {
					throw new \DomainException( '응시 준비 후 작성 회차가 변경되었습니다. 현재 회차로 다시 시작하세요.', 409 ); }
			}
			$attempt = $this->attempt( $native );
			if ( $teacher_control && isset( $context['attempt'] ) && ! $this->repository->has_generation( $deployment, $student, (string) $context['attempt'] ) ) {
				throw new \DomainException( '관리할 원래 작성 회차를 확인하세요.', 403 ); }
			if ( ! $teacher_control && isset( $context['attempt'] ) && (string) $context['attempt'] !== $attempt ) {
				throw new \DomainException( '활동지의 현재 작성 회차를 확인하세요.', 409 ); }
			$state = empty( $native['submission_id'] ) ? 'not_started' : ( in_array( $native['submission_state'], array( 'draft', 'conflict', 'reopened' ), true ) ? 'active' : 'finished' );
			if ( 'prepare' === $operation && ( 'open' !== $row['state'] || ( ! empty( $row['opens_at_utc'] ) && $row['opens_at_utc'] > gmdate( 'Y-m-d H:i:s' ) ) || ( ! empty( $row['closes_at_utc'] ) && $row['closes_at_utc'] <= gmdate( 'Y-m-d H:i:s' ) ) ) ) {
				throw new \DomainException( '활동지의 응시 가능한 기간을 확인하세요.', 409 ); }
			$result['native'] = array(
				'student' => $student,
				'state'   => $state,
			);
			if ( '' !== $attempt ) {
				$result['native']['attempt'] = $attempt; }
			$reservation = $this->repository->preparation( $deployment, $student, $native );
			if ( null !== $reservation ) {
				$result['native']['reservationId'] = $reservation;
			}
			if ( ! empty( $row['closes_at_utc'] ) ) {
				$result['restrictionExpiresAt'] = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $row['closes_at_utc'] . ' UTC' ) ); }
			if ( 'prepare.cancel' === $operation && 'not_started' !== $state ) {
				throw new \DomainException( '이미 시작한 활동지 응시는 취소할 수 없습니다.', 409 ); }
		}
		if ( 'monitor' === $operation ) {
			$cursor = (string) ( $payload['query']['nativeCursor'] ?? '' );
			if ( '' !== $cursor && ! preg_match( '/^[1-9][0-9]{0,17}$/D', $cursor ) ) {
				throw new \DomainException( '참여 명단의 조회 위치를 확인하세요.', 400 ); }
			$after                = (int) $cursor;
			$rows                 = $this->repository->roster( $deployment, $after );
			$result['nextCursor'] = count( $rows ) > 100 ? (string) $rows[99]['learner_user_id'] : '';
			$result['students']   = array();
			if ( function_exists( 'cache_users' ) ) {
				cache_users( array_map( 'intval', array_column( array_slice( $rows, 0, 100 ), 'learner_user_id' ) ) ); }
			foreach ( array_slice( $rows, 0, 100 ) as $entry ) {
				$id                   = (int) $entry['learner_user_id'];
				$user                 = function_exists( 'get_userdata' ) ? get_userdata( $id ) : null;
				$result['students'][] = array(
					'student'     => $id,
					'attempt'     => $this->attempt( $entry ),
					'nativeState' => empty( $entry['submission_id'] ) ? 'not_started' : ( in_array( $entry['submission_state'], array( 'draft', 'conflict', 'reopened' ), true ) ? 'active' : 'finished' ),
					'name'        => $user ? (string) $user->display_name : '학생 #' . $id,
				); }
		}
		if ( 'request' === $operation ) {
			$result['requestAllowed'] = $this->request_allowed( $payload['request'] ?? array(), $deployment, $native ); }
		return $result;
	}

	/**
	 * Pin the reviewed policy inside the native publication transaction.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function pin( int $actor, string $assignment ): ?array {
		$gateway = $this->runtime->participation();
		if ( ! $gateway ) {
			return null; }
		$row = $this->repository->assignment( $assignment );
		if ( ! $row ) {
			throw new \DomainException( '배포한 활동지를 확인하세요.', 503 ); }
		$scope                                     = self::scope( $row['worksheet_public_id'], $assignment );
		$this->pending_publications[ $assignment ] = true;
		try {
			$draft      = $gateway->policy( $actor, $scope );
			$p          = $draft['policy'];
			$controlled = $p['monitoring'] || 'unrestricted' !== $p['access'] || ! $p['aiHelp'] || 'required' === $p['fullscreen'];
			if ( $controlled && empty( $p['restrictionExpiresAt'] ) && empty( $row['closes_at_utc'] ) ) {
				throw \OJAI\Dashboard\Submission\Assignment\Application\Assignment_Failure::because( \OJAI\Dashboard\Submission\Assignment\Application\Assignment_Failure::PARTICIPATION_CONFIGURATION_REQUIRED );
			}
			$pin = $gateway->freezePolicy( $actor, $scope, (int) $draft['revision'], 'worksheet-publish-' . $assignment );
		} finally {
			unset( $this->pending_publications[ $assignment ] ); }
		if ( empty( $pin['pinnedRevision'] ) ) {
			throw new \DomainException( '활동지 응시 설정을 배포에 고정하지 못했습니다.', 503 ); }
		return array(
			'assignment' => $assignment,
			'revision'   => $pin['pinnedRevision'],
		);
	}

	/**
	 * Reserve common participation before the original native start.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function prepare( int $actor, string $assignment, string $request ): ?array {
		$gateway = $this->runtime->participation();
		if ( ! $gateway ) {
			return null; }
		if ( null === $this->repository->marker( $assignment ) ) {
			return null; }
		$row = $this->repository->assignment( $assignment );
		if ( ! $row ) {
			throw new \DomainException( '배포한 활동지를 확인하세요.', 403 ); }
		return $gateway->prepare( $actor, self::scope( $row['worksheet_public_id'], $assignment ), 'worksheet-start-' . $request );
	}

	/**
	 * Bind the committed native answer generation to its reserved participation.
	 *
	 * @param int        $actor Current authenticated actor.
	 * @param string     $assignment Distribution public identifier.
	 * @param array|null $reservation Prepared common participation receipt.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function begun( int $actor, string $assignment, ?array $reservation ): void {
		if ( ! ( $reservation['managed'] ?? false ) ) {
			return; }
		$context = $this->context( $actor, $assignment );
		$this->runtime->participation()?->begin( $actor, $context, (string) $reservation['reservationId'], 'worksheet-begin-' . $context['attempt'] );
	}

	/**
	 * Recheck the terminal native state and release its common participation.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function finished( int $actor, string $assignment ): void {
		$gateway = $this->runtime->participation();
		if ( ! $gateway ) {
			return; }
		if ( null === $this->repository->marker( $assignment ) ) {
			return; }
		$context = $this->context( $actor, $assignment );
		$gateway->end( $actor, $context, 'worksheet-end-' . $context['attempt'] );
	}

	/**
	 * Recover a committed start or acknowledge a completed native generation.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function synchronize( int $actor, string $assignment ): void {
		$gateway = $this->runtime->participation();
		$native  = $this->repository->native( $assignment, $actor );
		if ( ! $gateway || ! $native || empty( $native['submission_id'] ) ) {
			return; }
		if ( null === $this->repository->marker( $assignment ) ) {
			return; }
		$context = $this->context( $actor, $assignment );
		if ( in_array( $native['submission_state'], array( 'draft', 'conflict', 'reopened' ), true ) ) {
			$state = $gateway->state( $actor );
			if ( ! ( $state['managed'] ?? false ) ) {
				return; }
			$gateway->resume( $actor, $context );
		} else {
			try {
				$gateway->end( $actor, $context, 'worksheet-end-' . $context['attempt'] ); } catch ( \DomainException $error ) {
				// Native deadline finalization may create an absence result without a student start.
				if ( 409 !== $error->getCode() ) {
					throw $error; }
				}
		}
	}

	/**
	 * Explicitly continue the actual native generation without altering answers or timing.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function resume_current( int $actor, string $assignment, string $request ): void {
		$native = $this->repository->native( $assignment, $actor );
		if ( ! $native || empty( $native['submission_id'] ) || ! in_array( $native['submission_state'], array( 'draft', 'conflict', 'reopened' ), true ) ) {
			throw new \DomainException( '작성 가능한 활동지 응시 회차를 확인하세요.', 409 ); }
		$context = $this->context( $actor, $assignment );
		$gateway = $this->runtime->participation();
		if ( $gateway && null !== $this->repository->marker( $assignment ) ) {
			try {
				$existing = $gateway->resume( $actor, $context );
				if ( in_array( $existing['participation']['status'] ?? '', array( 'active', 'released', 'expired' ), true ) ) {
					return; }
			} catch ( \DomainException $error ) {
				if ( 409 !== $error->getCode() ) {
					throw $error; }
			}
		}
		$reservation = $this->prepare( $actor, $assignment, $request );
		if ( $reservation['managed'] ?? false ) {
			$this->repository->record_preparation( $assignment, $actor, $context['attempt'], (string) $reservation['reservationId'] );
		}
		$this->begun( $actor, $assignment, $reservation );
	}

	/**
	 * Require the exact prepared or bound generation while respecting an expired or released policy.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function assert_editing( int $actor, string $assignment ): void {
		if ( null === $this->repository->marker( $assignment ) ) {
			return; }
		$gateway = $this->runtime->participation();
		if ( ! $gateway ) {
			throw new \DomainException( '공통 응시 연결을 확인하세요.', 503 ); }
		$result = $gateway->resume( $actor, $this->context( $actor, $assignment ) );
		if ( ! in_array( $result['participation']['status'] ?? '', array( 'active', 'released', 'expired' ), true ) ) {
			throw new \DomainException( '현재 작성 회차의 응시 연결을 확인하세요.', 423 ); }
	}

	/**
	 * Read the pinned student policy after the original assignment page authorization.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function learner_configuration( int $actor, string $assignment ): array {
		$row = $this->repository->assignment( $assignment );
		if ( ! $row ) {
			throw new \DomainException( '배포한 활동지를 확인하세요.', 403 ); }
		$scope = self::scope( $row['worksheet_public_id'], $assignment );
		$this->__invoke( $actor, $scope + array( 'student' => $actor ), 'policy.read' );
		if ( null === $this->repository->marker( $assignment ) ) {
			return array( 'managed' => false ); }
		$policy = $this->runtime->participation()?->policy( $actor, $scope );
		if ( ! is_array( $policy ) || empty( $policy['pinnedRevision'] ) ) {
			throw new \DomainException( '고정한 응시 설정을 확인하지 못했습니다.', 503 ); }
		$native        = $this->repository->native( $assignment, $actor );
		$needs_prepare = ! $native || null === $this->repository->preparation( $assignment, $actor, $native );
		if ( $needs_prepare && $native && ! empty( $native['submission_id'] ) ) {
			$current = $this->runtime->participation()?->state( $actor );
			$known   = $current['participation'] ?? null;
			if ( is_array( $known ) && ( $known['context'] ?? null ) === $scope + array(
				'student' => $actor,
				'attempt' => $this->attempt( $native ),
			) ) {
				$needs_prepare = false;
			}
		}
		return $policy + array(
			'scope'        => $scope,
			'needsPrepare' => $needs_prepare,
		);
	}

	/**
	 * Release the prior common participation after a committed native teacher command.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $submission Native submission public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @param string $reason Original teacher command reason.
	 * @param string $action Committed native teacher control action.
	 * @param string $receipt Immutable native teacher control receipt.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function after_control( int $actor, string $submission, string $request, string $reason, string $action, string $receipt ): void {
		$gateway = $this->runtime->participation();
		if ( ! $gateway ) {
			return; }
		$native = $this->repository->submission( $submission );
		if ( ! $native ) {
			throw new \DomainException( '관리한 제출 기록을 확인하세요.', 403 ); }
		if ( $native['latest_control_id'] !== $receipt ) {
			return; }
		$current_native = $this->repository->native( $native['assignment_id'], (int) $native['learner_user_id'] );
		if ( ! $current_native ) {
			throw new \DomainException( '관리한 학생의 현재 배포를 확인하세요.', 403 ); }
		$current_attempt     = $this->attempt( $current_native );
		$current_preparation = ! empty( $current_native['reopen_id'] ) ? (string) $current_native['reopen_id'] : 'initial';
		$row                 = $this->repository->assignment( $native['assignment_id'] );
		if ( ! $row || null === $this->repository->marker( $native['assignment_id'] ) ) {
			return; }
		$scope  = self::scope( $row['worksheet_public_id'], $native['assignment_id'] );
		$cursor = '';
		do {
			$page = $gateway->monitor( $actor, $scope, array( 'cursor' => $cursor ) );
			foreach ( $page['items'] ?? array() as $item ) {
				$p            = $item['participation'] ?? array();
				$old_active   = 'active' === ( $p['status'] ?? '' ) && ! empty( $p['context']['attempt'] ) && ( 'reopen' !== $action || $p['context']['attempt'] !== $current_attempt );
				$old_prepared = 'prepared' === ( $p['status'] ?? '' ) && is_string( $p['preparationRevision'] ?? null ) && ( 'reopen' !== $action || $p['preparationRevision'] !== $current_preparation );
				if ( (int) ( $item['student'] ?? 0 ) === (int) $native['learner_user_id'] && ( $old_active || $old_prepared ) ) {
					$gateway->command(
						$actor,
						array(
							'operation'       => 'release',
							'participationId' => $p['id'],
							'requestId'       => 'worksheet-control-' . $request,
							'reason'          => '교사 응시 관리: ' . $reason,
						)
					);
				}
			}
			$cursor = (string) ( $page['nextCursor'] ?? '' );
		} while ( '' !== $cursor );
	}

	/**
	 * Resolve the actual native answer generation for this actor and distribution.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function context( int $actor, string $assignment ): array {
		$row    = $this->repository->assignment( $assignment );
		$native = $this->repository->native( $assignment, $actor );
		if ( ! $row || ! $native || '' === $this->attempt( $native ) ) {
			throw new \DomainException( '활동지의 실제 응시 회차를 확인하세요.', 409 ); }
		return self::scope( $row['worksheet_public_id'], $assignment ) + array(
			'student' => $actor,
			'attempt' => $this->attempt( $native ),
		);
	}

	/**
	 * Derive stable generation identity from the root and immutable reopen receipt.
	 *
	 * @param array $native Owned learner target and generation.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function attempt( array $native ): string {
		return empty( $native['submission_id'] ) ? '' : $native['submission_id'] . ':' . ( ! empty( $native['reopen_id'] ) ? $native['reopen_id'] : 'initial' );
	}

	/**
	 * Check worksheet ownership and the original draft management capabilities.
	 *
	 * @param int   $actor Current authenticated actor.
	 * @param array $row Owned native record.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function draft_allowed( int $actor, array $row ): bool {
		if ( (int) $row['owner_user_id'] !== $actor ) {
			return false; }
		$grant = $this->policy->authorize( new Access_Policy_Request( $actor, 'console', 'page', 'assessment.participation', array( Caps::VIEW_WORKSPACE, Caps::ASSIGN_WORKSHEETS ), null, null, true, 'assessment-participation' ) );
		if ( $grant->status() >= 500 ) {
			throw new \DomainException( '활동지 설정 권한을 확인하지 못했습니다.', 503 ); }
		return $grant->is_allowed();
	}

	/**
	 * Apply the original context and operation capabilities without granting new access.
	 *
	 * @param int      $actor Current authenticated actor.
	 * @param array    $row Owned native record.
	 * @param bool     $teacher Whether the operation uses the original teacher policy.
	 * @param int|null $student Native learner identifier.
	 * @param string   $operation Requested source operation.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function allowed( int $actor, array $row, bool $teacher, ?int $student, string $operation = '' ): bool {
		$teacher_cap = in_array( $operation, array( 'monitor', 'release', 'extend', 'ack' ), true ) ? Caps::MANAGE_SUBMISSIONS : Caps::ASSIGN_WORKSHEETS;
		$grant       = $this->policy->authorize( new Access_Policy_Request( $actor, $teacher ? 'console' : 'public', 'page', 'assessment.participation', $teacher ? array( Caps::VIEW_WORKSPACE, $teacher_cap ) : array( Caps::PARTICIPATE ), new Context_Scope( $row['context_type'], $row['context_id'], $teacher ? 'report' : 'participate', $student, $row['context_revision'] ), null, true, 'assessment-participation' ) );
		$c           = $grant->context();
		if ( $grant->status() >= 500 || $c?->is_unavailable() ) {
			throw new \DomainException( '현재 활동지 권한을 확인하지 못했습니다.', 503 ); }
		return $grant->is_allowed() && $c?->is_allowed() && 'active' === $c->lifecycle_state() && $row['context_revision'] === $c->revision();
	}

	/**
	 * Match only the current assignment and submission operations required for the assessment.
	 *
	 * @param array      $request Stable request identifier or current server request.
	 * @param string     $assignment Distribution public identifier.
	 * @param array|null $native Owned learner target and generation.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function request_allowed( array $request, string $assignment, ?array $native ): bool {
		$method = strtoupper( (string) ( $request['method'] ?? 'GET' ) );
		$path   = (string) ( $request['path'] ?? '' );
		if ( 'GET' === $method && $path === '/oj-addons/oj-ai-dashboard/assignments/' . $assignment ) {
			return true; }
		if ( 'rest' !== ( $request['kind'] ?? '' ) ) {
			return false; }
		if ( 'GET' === $method && '/oj-ai/v1/session-nonce' === $path ) {
			return true; }
		$a = '/oj-ai/v1/me/assignments/' . $assignment;
		if ( 'GET' === $method && ( $path === $a || preg_match( '~^' . preg_quote( $a, '~' ) . '/assets/[0-9A-HJKMNP-TV-Z]{26}/content$~D', $path ) ) ) {
			return true; }
		if ( 'POST' === $method && in_array( $path, array( $a . '/commands/start', $a . '/commands/participation-start' ), true ) ) {
			return true; }
		if ( ! $native || empty( $native['submission_id'] ) ) {
			return false; }
		$s = '/oj-ai/v1/me/submissions/' . $native['submission_id'];
		if ( 'GET' === $method && ( $path === $s || preg_match( '~^' . preg_quote( $s, '~' ) . '/attachments/[0-9A-HJKMNP-TV-Z]{26}/content$~D', $path ) ) ) {
			return true; }
		return 'POST' === $method && ( in_array( $path, array( $s . '/commands/autosave', $s . '/commands/submit', $s . '/attachments' ), true ) || preg_match( '~^' . preg_quote( $s, '~' ) . '/attachments/[0-9A-HJKMNP-TV-Z]{26}/commands/remove$~D', $path ) );
	}
}
