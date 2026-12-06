<?php
/**
 * Teacher-only assignment snapshots. No student publication commands.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Presentation;

use DomainException;
use OJAI\Dashboard\Reporting\Report\Infrastructure\Assignment_Report_Repository;
use OJAI\Dashboard\Rest\Correlation_Id_Factory;
use OJAI\Dashboard\Rest\Rest_Envelope_Factory;
use OJAI\Dashboard\Rest\Rest_Permission_Handoff;
use OJAI\Dashboard\Rest\Rest_Problem;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Context_Scope;
use Throwable;

/** Handles scoped teacher report requests without publishing student results. */
final class Assignment_Report_Rest_Controller {
	/**
	 * Connect authorization, storage and the response envelope.
	 *
	 * @param Rest_Permission_Handoff      $permissions Request-scoped authorization.
	 * @param Assignment_Report_Repository $repository Private report snapshots.
	 * @param Rest_Envelope_Factory        $envelopes REST response factory.
	 * @param Correlation_Id_Factory       $correlations Request correlation IDs.
	 * @param \Closure|null                $consented_route Current AI route consent check.
	 */
	public function __construct(
		private Rest_Permission_Handoff $permissions,
		private Assignment_Report_Repository $repository,
		private Rest_Envelope_Factory $envelopes,
		private Correlation_Id_Factory $correlations,
		private ?\Closure $consented_route = null
	) {}

	/** Register private report reads and explicit write commands. */
	public function register_routes(): void {
		foreach ( array( 'record', 'draft', 'save', 'download', 'automation' ) as $mode ) {
			register_rest_route(
				'oj-ai/v1',
				'/reports/assignments/(?P<assignment_id>[0-9A-HJKMNP-TV-Z]{26})/' . $mode,
				array(
					'methods'             => in_array( $mode, array( 'save', 'automation' ), true ) ? 'POST' : 'GET',
					'permission_callback' => fn ( $request ) => $this->allow( $request, $mode ),
					'callback'            => fn ( $request ) => $this->handle( $request, $mode ),
				)
			);
		}
	}

	/**
	 * Check report capabilities and hand off the authorized scope.
	 *
	 * @param object $request REST request.
	 * @param string $mode Report operation.
	 */
	private function allow( object $request, string $mode ) {
		try {
			$q     = $request->get_query_params();
			$scope = new Context_Scope( $q['context_type'], $q['context_id'], Context_Scope::OPERATION_REPORT, null, $q['context_revision'] );
			if ( empty( $q['context_revision'] ) ) {
				return $this->envelopes->problem( Rest_Problem::for_status( 422, $this->correlations->create() ) );
			}
			$caps = array( Caps::VIEW_REPORTS, Caps::REVIEW_ASSESSMENTS );
			if ( 'automation' === $mode ) {
				$caps[] = Caps::MANAGE_STUDENT_NOTES;
			}
			if ( 'download' === $mode ) {
				$caps[] = Caps::EXPORT_REPORTS;
			}
			return $this->permissions->check( $request, Access_Policy_Request::SHELL_CONSOLE, 'report.assignment.' . $mode, $caps, $scope );
		} catch ( Throwable ) {
			return $this->envelopes->problem( Rest_Problem::for_status( 422, $this->correlations->create() ) );
		}
	}

	/**
	 * Apply the authorized operation within the matching context revision.
	 *
	 * @param object $request REST request.
	 * @param string $mode Report operation.
	 */
	private function handle( object $request, string $mode ) {
		$grant       = $this->permissions->take( $request );
		$correlation = $grant ? $grant->authorization()->correlation_id() : $this->correlations->create();
		try {
			$context = $grant?->authorization()->policy_decision()->context();
			$q       = $request->get_query_params();
			if ( ! $context?->is_allowed() || $context->type() !== $q['context_type'] || $context->id() !== $q['context_id']
				|| $context->revision() !== $q['context_revision'] ) {
				return $this->envelopes->problem( Rest_Problem::for_status( 403, $correlation ) );
			}
			$scope = array(
				'context_type'     => $context->type(),
				'context_id'       => $context->id(),
				'context_revision' => $context->revision(),
			);
			$id    = $request->get_url_params()['assignment_id'];
			if ( 'automation' === $mode ) {
				$body = (array) $request->get_json_params();
				if ( 'disable' !== ( $body['action'] ?? null ) && ( ! $this->consented_route || ! ( $this->consented_route )() ) ) {
					return $this->envelopes->problem(
						Rest_Problem::operation(
							409,
							'assignment_draft_consent_required',
							'학생 제출 평가의 AI 작업 배정과 현재 프로필의 전송 동의를 확인하세요.',
							$correlation
						)
					);
				}
				$data = $this->repository->configure( $scope, $id, $grant->metadata()->actor_user_id(), $body );
			} else {
				$data = 'save' === $mode
					? $this->repository->save( $scope, $id, $grant->metadata()->actor_user_id(), (array) $request->get_json_params() )
					: $this->repository->read( $scope, $id, $mode, $q['expected_id'] ?? null );
				if ( 'record' === $mode && ! empty( $data['automation']['enabled'] ) ) {
					$data['automation']['paused'] = ! $this->consented_route || ! ( $this->consented_route )();
				}
			}
			return $this->envelopes->success( $data, $correlation, 200, array( 'student_visible' => false ) );
		} catch ( Throwable $error ) {
			$status = $error instanceof DomainException && in_array( $error->getCode(), array( 403, 404, 409, 422 ), true ) ? $error->getCode() : 503;
			return $this->envelopes->problem( Rest_Problem::for_status( $status, $correlation ) );
		}
	}
}
