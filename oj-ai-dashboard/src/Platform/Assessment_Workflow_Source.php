<?php
/**
 * Permission-scoped bridge to independent shared assessment outputs.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssignmentRosterGatewayV1, AddonAssignmentRosterQueryV1};
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Context_Scope};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Source_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Non_Submission_Grade_Repository;
use OJAI\Dashboard\Worksheet\Authoring\Domain\{Canonical_Json, Public_Id, Public_Id_Generator};

/** Owns the native source boundary without writing platform data. */
final class Assessment_Workflow_Source {
	/**
	 * Current native consent reader.
	 *
	 * @var \Closure
	 */
	private \Closure $ai_consent;
	/**
	 * Bind the owned source and public runtime dependencies.
	 *
	 * @param Access_Policy_Port_Interface              $policy policy.
	 * @param Addon_Runtime_Bridge                      $runtime runtime.
	 * @param Assessment_Workflow_Source_Port_Interface $source source.
	 * @param Canonical_Json                            $canonical canonical.
	 * @param callable|null                             $ai_consent Current exact destination consent reader.
	 */
	public function __construct(
		private Access_Policy_Port_Interface $policy,
		private Addon_Runtime_Bridge $runtime,
		private Assessment_Workflow_Source_Port_Interface $source,
		private Canonical_Json $canonical,
		?callable $ai_consent = null
	) {
		$this->ai_consent = null === $ai_consent ? ( new Assessment_Workflow_Consent( $canonical ) )->allows( ... ) : \Closure::fromCallable( $ai_consent );
	}

	/**
	 * Discover report scopes without broadening the native grading API permissions.
	 *
	 * @param int   $actor Current teacher.
	 * @param array $scope Exact current context.
	 * @return array
	 * @throws \Throwable Rejects stale context, missing document capability, or unavailable storage.
	 */
	public function scopes( int $actor, array $scope ): array {
		if ( $actor < 1 || $actor !== get_current_user_id() || ! $this->source instanceof \OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Scope_Port_Interface ) {
			throw new \DomainException( '문서 대상 조회 권한을 확인하세요.', 403 ); }
		foreach ( array( 'context_type', 'context_id', 'context_revision' ) as $key ) {
			if ( ! is_string( $scope[ $key ] ?? null ) || strlen( $scope[ $key ] ) > 191 || '' === $scope[ $key ] ) {
				throw new \DomainException( '현재 그룹 범위를 확인하세요.' );}
		}
		foreach ( array( 'cursor', 'worksheet_id' ) as $key ) {
			if ( isset( $scope[ $key ] ) && ( ! is_string( $scope[ $key ] ) || ( '' !== $scope[ $key ] && ! Public_Id::is_valid( $scope[ $key ] ) ) ) ) {
				throw new \DomainException( '문서 목록 위치를 확인하세요.' );}
		}
		$granted = false;
		foreach ( self::capability_sets( 'read', array() ) as $caps ) {
			if ( $this->allowed( $actor, $scope, $caps, true, 0 ) ) {
				$granted = true;
					break;}
		}
		if ( ! $granted ) {
			throw new \DomainException( '현재 그룹의 결과 문서 권한이 필요합니다.', 403 );}
		return $this->source->scopes( $scope );
	}

	/**
	 * Authorize the operation and return the exact native assessment snapshot.
	 *
	 * @param int    $actor actor.
	 * @param array  $context context.
	 * @param string $operation operation.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function __invoke( int $actor, array $context, string $operation ): array {
		if ( $actor < 1 || $actor !== get_current_user_id() || 'oj-ai-dashboard' !== ( $context['source'] ?? null ) ) {
			throw new \DomainException( '활동지 평가 접근 권한을 확인하세요.', 403 );
		}
		if ( 'publication.read.batch' === $operation ) {
			return $this->publication_batch( $actor, $context['publicationContexts'] ?? array() ); }
		$id         = self::assignment_id( $context );
		$assignment = $this->source->assignment( $id );
		if ( ! $assignment ) {
			throw new \DomainException( '현재 배포된 활동지를 찾을 수 없습니다.', 403 ); }
		$student = $context['student'] ?? null;
		if ( ! is_int( $student ) || $student < 0 ) {
			throw new \DomainException( '평가 대상 학생을 확인하세요.', 403 ); }
		$teacher = false;
		foreach ( self::capability_sets( $operation, $context ) as $capabilities ) {
			if ( $this->allowed( $actor, $assignment, $capabilities, true, $student ) ) {
				$teacher = true;
				break; }
		}
		if ( ! $teacher && ( 'read' !== $operation || $student !== $actor
			|| ! $this->allowed( $actor, $assignment, array( Caps::PARTICIPATE ), false, $student ) ) ) {
			throw new \DomainException( '현재 그룹·활동지·처리 종류의 권한이 필요합니다.', 403 );
		}
		$target = $student > 0 ? $this->source->target( $id, $student ) : null;
		if ( $student > 0 && ! $target ) {
			throw new \DomainException( '활성 배포 대상 학생이 아닙니다.', 403 ); }
		if ( ( str_starts_with( $operation, 'output.' ) || ( 'publication.save' === $operation && empty( $context['publicationRevoke'] ) ) )
			&& empty( $target['official_revision_public_id'] ) ) {
			throw new \DomainException( '공식 제출물이 없는 학생은 결과 문서 생성·승인·공개 대상이 아닙니다.', 409 );
		}
		// A student's authorization read deliberately returns no private evidence, rubric, or native score.
		if ( ! $teacher ) {
			if ( 1 !== (int) ( $assignment['student_visible'] ?? 0 ) ) {
				throw new \DomainException( '현재 배포된 활동지를 찾을 수 없습니다.', 403 );
			}
			return array(
				'teacher'        => false,
				'gradingMode'    => 'native',
				'rubricLocked'   => true,
				'sourceRevision' => self::hash( array( $id, $assignment['publication_hash'], $target['public_id'] ) ),
				'rubricRevision' => $assignment['grading_schema_hash'],
				'rubric'         => array(),
				'evidence'       => array(),
				'metadata'       => array(),
			);
		}
		$limits                         = ( new WordPress_Non_Submission_Grade_Repository( $this->canonical, new Public_Id_Generator() ) )->published_limits( $assignment, $assignment );
		$rubric                         = self::rubric( $limits['bindings'], $assignment['grading_schema_hash'] );
		$official                       = $target ? $this->source->official( $assignment, $target ) : null;
		$basis                          = array(
			'assignment'      => $id,
			'publication'     => $assignment['publication_hash'],
			'rubric'          => $assignment['grading_schema_hash'],
			'contextRevision' => $assignment['context_revision'],
			'student'         => $student,
			'submission'      => $target['official_revision_public_id'] ?? null,
			'grade'           => $official['revision'] ?? null,
		);
		$revision                       = self::hash( $basis );
		$group                          = preg_match( '/^group:([1-9][0-9]*)$/D', $assignment['context_id'], $m ) ? (int) $m[1] : 0;
		$url                            = ( function_exists( 'home_url' ) ? home_url( '/oj-console/addons/oj-ai-dashboard/assessments' ) : '/oj-console/addons/oj-ai-dashboard/assessments' ) . '?' . http_build_query(
			array(
				'type'             => 'submission',
				'stage'            => 'assessment',
				'evaluation_id'    => $official['evaluationId'] ?? null,
				'assignment_id'    => $id,
				'context_type'     => $assignment['context_type'],
				'context_id'       => $assignment['context_id'],
				'context_revision' => $assignment['context_revision'],
			)
		);
		$metadata                       = array(
			'title'        => $assignment['title_snapshot'],
			'canonicalRef' => 'worksheet:' . $id,
			'groupIds'     => $group ? array( $group ) : array(),
			'sourceUrl'    => $url,
			'gradingUrl'   => $url,
			'sourceHash'   => $revision,
			'occurredAt'   => $official['at'] ?? $target['submitted_at_utc'] ?? null,
		);
		$user                           = $student > 0 ? get_userdata( $student ) : null;
		$metadata['studentName']        = $user ? $user->display_name : ( $student > 0 ? '학생 #' . $student : '' );
		$metadata['worksheetTitle']     = $assignment['title_snapshot'];
		$metadata['allowedOutputKinds'] = array();
		foreach ( array(
			'feedback' => Caps::REVIEW_ASSESSMENTS,
			'note'     => Caps::MANAGE_STUDENT_NOTES,
			'report'   => Caps::VIEW_REPORTS,
		) as $kind => $cap ) {
			if ( $this->allowed( $actor, $assignment, array( $cap ), true, $student ) ) {
				$metadata['allowedOutputKinds'][] = $kind;
			}
		}
		$metadata['canReadGrading']        = $this->allowed( $actor, $assignment, array( Caps::ASSESS_SUBMISSIONS ), true, $student ) || $this->allowed( $actor, $assignment, array( Caps::REVIEW_ASSESSMENTS ), true, $student );
		$metadata['canGrade']              = $this->allowed( $actor, $assignment, array( Caps::REVIEW_ASSESSMENTS ), true, $student );
		$metadata['canReadSubmission']     = $metadata['canReadGrading'];
		$metadata['hasOfficialSubmission'] = ! empty( $target['official_revision_public_id'] );
		$metadata['submissionAvailable']   = $metadata['canReadSubmission'] && $metadata['hasOfficialSubmission'];
		$metadata['canManageAiConsent']    = $this->allowed( $actor, $assignment, array( Caps::MANAGE_POLICIES ), true, $student );
		$metadata['canPublish']            = $this->allowed( $actor, $assignment, array( Caps::PUBLISH_FEEDBACK ), true, $student );
		$metadata                         += $this->roster( $actor, $assignment, $context );
		if ( $student && ! in_array( $student, array_column( $metadata['students'], 'id' ), true ) ) {
			// The context policy above rechecked this selected learner; do not invent a global roster total.
			$user                   = get_userdata( $student );
			$metadata['students'][] = array(
				'id'   => $student,
				'name' => $user ? $user->display_name : '학생 #' . $student,
			);
		}
		$native_evidence  = $official['evidence'] ?? array();
		$submission       = $official['submission'] ?? null;
		$approved_outputs = array_intersect_key( $official['approvedOutputs'] ?? array(), array_flip( $metadata['allowedOutputKinds'] ) );
		if ( $official ) {
			$official['rubricRevision'] = $assignment['grading_schema_hash'];
			unset( $official['evidence'], $official['submission'], $official['approvedOutputs'], $official['evaluationId'] ); }
		return array(
			'authorizeAi'     => function ( array $destination ) use ( $actor, $context, $revision ): bool {
				try {
					$kind = $context['outputKind'] ?? '';
					$task = array(
						'feedback' => 'assessment_feedback',
						'note'     => 'assessment_note',
						'report'   => 'assessment_report',
					)[ $kind ] ?? null;
					if ( $task !== ( $destination['task_key'] ?? null ) ) {
						return false; }
					$current = $this->__invoke( $actor, $context, 'output.generate' );
					return hash_equals( $revision, $current['sourceRevision'] ) && true === ( $this->ai_consent )( $destination );
				} catch ( \Throwable ) {
					return false; }
			},
			'aiRubric'        => $metadata['canReadGrading'] ? $rubric : array(),
			'aiEvidence'      => $metadata['canReadSubmission'] ? array( 'responses' => $submission['responses'] ?? array() ) : array(
				'responses'      => array(),
				'confirmedGrade' => $official ? array(
					'total'   => $official['grade']['total'],
					'maximum' => $official['grade']['maximum'],
				) : null,
			),
			'teacher'         => true,
			'gradingMode'     => 'native',
			'rubricLocked'    => true,
			'sourceRevision'  => $revision,
			'rubricRevision'  => $assignment['grading_schema_hash'],
			'rubric'          => $rubric,
			'confirmedGrade'  => $official,
			'submission'      => $metadata['canReadSubmission'] ? $submission : null,
			'approvedOutputs' => $approved_outputs,
			'metadata'        => $metadata,
			'evidence'        => array(
				'assignment'     => array(
					'title'       => $assignment['title_snapshot'],
					'publication' => $assignment['publication_hash'],
				),
				'native'         => $native_evidence,
				'interpretation' => '원래 활동지 채점 화면에서 교사가 확정한 점수만 사용합니다. 피드백·특기사항·보고서는 각각 생성·승인합니다.',
			),
		);
	}

	/**
	 * Authorize a bounded batch of self-owned publication contexts.
	 *
	 * @param int   $actor actor.
	 * @param array $contexts contexts.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private function publication_batch( int $actor, array $contexts ): array {
		if ( ! $contexts || count( $contexts ) > 100 ) {
			throw new \DomainException( '공개 결과 조회 범위를 확인하세요.', 403 ); }
		$ids = array();
		foreach ( $contexts as $context ) {
			if ( ! is_array( $context ) || 'oj-ai-dashboard' !== ( $context['source'] ?? null ) || $actor !== ( $context['student'] ?? null ) ) {
				throw new \DomainException( '본인에게 배포된 결과만 조회할 수 있습니다.', 403 );
			}
			$ids[] = self::assignment_id( $context );
		}
		$rows   = array_column( $this->source->public_assignments( array_values( array_unique( $ids ) ), $actor ), null, 'public_id' );
		$grants = array();
		foreach ( $ids as $id ) {
			$row = $rows[ $id ] ?? null;
			if ( ! $row ) {
				throw new \DomainException( '현재 배포 대상에 없는 결과가 포함되어 있습니다.', 403 ); }
			$scope              = $row['context_type'] . ':' . $row['context_id'] . ':' . $row['context_revision'];
			$grants[ $scope ] ??= $this->allowed( $actor, $row, array( Caps::PARTICIPATE ), false, $actor );
			if ( ! $grants[ $scope ] ) {
				throw new \DomainException( '현재 그룹의 결과 조회 권한이 없습니다.', 403 ); }
		}
		return array(
			'teacher'            => false,
			'authorizedContexts' => $contexts,
		);
	}

	/**
	 * Require the same canonical assignment and evaluation identifier.
	 *
	 * @param array $context context.
	 * @return string
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public static function assignment_id( array $context ): string {
		$assignment = $context['assignment'] ?? null;
		if ( ! is_string( $assignment ) || ! str_starts_with( $assignment, 'worksheet:' ) ) {
			throw new \DomainException( '활동지 과제 식별자를 확인하세요.', 403 ); }
		$id = substr( $assignment, 10 );
		if ( ! Public_Id::is_valid( $id ) || ( $context['evaluation'] ?? null ) !== 'worksheet:' . $id ) {
			throw new \DomainException( '활동지 평가와 과제가 다릅니다.', 403 ); }
		return $id;
	}

	/**
	 * Preserve each published response binding and its score rule.
	 *
	 * @param array  $bindings bindings.
	 * @param string $version version.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public static function rubric( array $bindings, string $version ): array {
		$criteria = array();
		foreach ( $bindings as $binding ) {
			$levels = array();
			foreach ( $binding['levels'] ?? array() as $level ) {
				$levels[] = array(
					'id'    => $level['level_key'],
					'label' => $level['label'],
					'score' => (float) $level['points'],
				); }
			$criteria[] = array(
				'id'               => $binding['binding_key'],
				'title'            => $binding['label'] ?? $binding['criterion_id'],
				'maximum'          => (float) $binding['maximum_points'],
				'rule'             => $levels ? 'fixed' : 'range',
				'step'             => 0.0001,
				'levels'           => $levels,
				'required'         => true,
				'evidenceRequired' => true,
			);
		}
		return $criteria ? array(
			'version'  => $version,
			'criteria' => $criteria,
		) : array();
	}

	/**
	 * Resolve the native capability required by the server-validated operation kind.
	 *
	 * @param string $operation operation.
	 * @param array  $context context.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private static function capability_sets( string $operation, array $context ): array {
		if ( 'read' === $operation ) {
			return array( array( Caps::ASSESS_SUBMISSIONS ), array( Caps::REVIEW_ASSESSMENTS ), array( Caps::MANAGE_STUDENT_NOTES ), array( Caps::VIEW_REPORTS ), array( Caps::PUBLISH_FEEDBACK ) ); }
		if ( str_starts_with( $operation, 'output.' ) ) {
			$cap = array(
				'feedback' => Caps::REVIEW_ASSESSMENTS,
				'note'     => Caps::MANAGE_STUDENT_NOTES,
				'report'   => Caps::VIEW_REPORTS,
			)[ $context['outputKind'] ?? '' ] ?? null;
			return $cap ? array( array( $cap ) ) : array();
		}
		if ( 'publication.save' === $operation ) {
			$caps = array( Caps::PUBLISH_FEEDBACK );
			if ( in_array( 'note', $context['publicationFields'] ?? array(), true ) ) {
				$caps[] = Caps::MANAGE_STUDENT_NOTES; }
			return array( $caps );
		}
		return array(); // Native grading and deployed rubric editing remain in the original tool.
	}

	/**
	 * Recheck native capability and active context revision for this learner.
	 *
	 * @param int   $actor actor.
	 * @param array $assignment assignment.
	 * @param array $caps caps.
	 * @param bool  $teacher teacher.
	 * @param int   $student student.
	 * @return bool
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private function allowed( int $actor, array $assignment, array $caps, bool $teacher, int $student ): bool {
		if ( $teacher ) {
			array_unshift( $caps, Caps::VIEW_WORKSPACE ); }
		$grant = $this->policy->authorize(
			new Access_Policy_Request(
				$actor,
				$teacher ? 'console' : 'public',
				'page',
				'assessment.workflow',
				$caps,
				new Context_Scope( $assignment['context_type'], $assignment['context_id'], $teacher ? 'report' : 'participate', $student > 0 ? $student : null, $assignment['context_revision'] ),
				null,
				true,
				'assessment-workflow'
			)
		);
		$c     = $grant->context();
		if ( $grant->status() >= 500 || $c?->is_unavailable() ) {
			throw new \RuntimeException( '현재 활동지 권한을 확인하지 못했습니다.' ); }
		return $grant->is_allowed() && $c?->is_allowed() && 'active' === $c->lifecycle_state()
			&& $assignment['context_id'] === $c->id() && $assignment['context_revision'] === $c->revision();
	}

	/**
	 * Page the authorized current roster and intersect it with active assignment targets.
	 *
	 * @param int   $actor actor.
	 * @param array $assignment assignment.
	 * @param array $context context.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private function roster( int $actor, array $assignment, array $context ): array {
		if ( $this->source instanceof \OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Assigned_Roster_Port_Interface ) {
			return $this->source->assigned_roster( $assignment, $context );
		}
		$gateway = $this->runtime->contexts();
		if ( ! $gateway instanceof AddonAssignmentRosterGatewayV1 ) {
			throw new \RuntimeException( '평가 대상 명단을 확인하지 못했습니다.' ); }
		$page = $gateway->listAssignmentLearners(
			new AddonAssignmentRosterQueryV1(
				$actor,
				$assignment['context_type'],
				$assignment['context_id'],
				$assignment['context_revision'],
				$context['rosterRevision'] ?? null,
				$context['rosterCursor'] ?? '',
				50
			)
		);
		if ( ! $page->isSuccessful() || ! $page->rosterRevision() ) {
			throw new \RuntimeException( '현재 배포 명단을 확인하지 못했습니다.' ); }
		$students = array();
		foreach ( $page->items() as $item ) {
			$students[] = array(
				'id'   => $item->learnerUserId(),
				'name' => $item->managementName(),
			); }
		return array(
			'students'         => $this->source->active_students( $assignment['public_id'], $students ),
			'nextRosterCursor' => $page->nextCursor(),
			'rosterRevision'   => $page->rosterRevision(),
		);
	}

	/**
	 * Hash only immutable source identity and selected native revisions.
	 *
	 * @param array $value value.
	 * @return string
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private static function hash( array $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Immutable source hash requires throwing JSON encoding.
		return hash( 'sha256', json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) ); }
}
