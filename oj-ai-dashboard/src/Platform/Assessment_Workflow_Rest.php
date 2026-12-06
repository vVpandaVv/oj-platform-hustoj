<?php
/**
 * Native worksheet assessment REST boundary.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use DomainException;
use OJAI\Dashboard\Contracts\Module_Interface;
use OJAI\Dashboard\Rest\Correlation_Id_Factory;
use OJAI\Dashboard\Rest\Port\Current_Actor_Port_Interface;
use OJAI\Dashboard\Rest\Rest_Envelope_Factory;
use OJAI\Dashboard\Rest\Rest_Permission_Handoff;
use OJAI\Dashboard\Rest\Rest_Problem;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Reporting\WorksheetPdf\Port\Html_To_Pdf_Renderer_Port_Interface;
use Throwable;

/** The gateway owns persistence, revisions, exact source permissions and idempotency. */
final class Assessment_Workflow_Rest implements Module_Interface {

	/**
	 * Bind only owned REST services and the official platform gateway.
	 *
	 * @param Addon_Runtime_Bridge                $runtime Platform runtime.
	 * @param Rest_Permission_Handoff             $permissions REST authorization.
	 * @param Current_Actor_Port_Interface        $actors Server actor.
	 * @param Rest_Envelope_Factory               $envelopes Response factory.
	 * @param Correlation_Id_Factory              $correlations Request correlation.
	 * @param Html_To_Pdf_Renderer_Port_Interface $pdf Existing private PDF renderer.
	 * @param Assessment_Workflow_Source|null     $source Native bounded scope reader.
	 */
	public function __construct(
		private Addon_Runtime_Bridge $runtime,
		private Rest_Permission_Handoff $permissions,
		private Current_Actor_Port_Interface $actors,
		private Rest_Envelope_Factory $envelopes,
		private Correlation_Id_Factory $correlations,
		private Html_To_Pdf_Renderer_Port_Interface $pdf,
		private ?Assessment_Workflow_Source $source = null
	) {}

	/** Register the owned REST module. @return void */
	public function register() {
		add_action( 'rest_api_init', $this->register_routes( ... ) );
	}

	/** Register the source-restricted command route. @return void */
	public function register_routes(): void {
		register_rest_route(
			'oj-ai/v1',
			'/assessment-workflow/commands',
			array(
				'methods'             => 'POST',
				'permission_callback' => $this->permission( ... ),
				'callback'            => $this->dispatch( ... ),
			)
		);
	}

	/**
	 * Apply the existing REST actor, nonce and idempotency foundation.
	 *
	 * @param object $request WordPress REST request.
	 * @return true|\WP_Error
	 */
	public function permission( object $request ) {
		$command      = $request->get_json_params();
		$student_read = is_array( $command ) && 'student' === ( $command['audience'] ?? null ) && in_array( $command['action'] ?? '', array( 'read', 'report.read', 'report.pdf' ), true )
			&& ( $command['context']['student'] ?? null ) === $this->actors->current_actor_user_id();
		return $this->permissions->check(
			$request,
			$student_read ? Access_Policy_Request::SHELL_PUBLIC : Access_Policy_Request::SHELL_CONSOLE,
			'assessment.workflow.command',
			array_merge( array( $student_read ? Caps::PARTICIPATE : Caps::VIEW_WORKSPACE ), in_array( $command['action'] ?? '', array( 'ai.consent.approve', 'ai.consent.revoke' ), true ) ? array( Caps::MANAGE_POLICIES ) : array() )
		);
	}

	/**
	 * Dispatch to a source-limited gateway and return a private response.
	 *
	 * @param object $request Authorized REST request.
	 * @return \WP_REST_Response|\WP_Error
	 * @throws \Throwable Propagates failures of the common response factory.
	 */
	public function dispatch( object $request ) {
		$grant       = $this->permissions->take( $request );
		$correlation = $grant ? $grant->authorization()->correlation_id() : $this->correlations->create();
		try {
			if ( ! $grant || $this->actors->current_actor_user_id() < 1 ) {
				throw new DomainException( '로그인 상태를 확인하세요.', 403 );
			}
			if ( strlen( (string) $request->get_body() ) > 1048576 || $request->get_query_params() ) {
				throw new DomainException( '요청 범위를 확인하세요.', 413 );
			}
			$command = $request->get_json_params();
			if ( ! is_array( $command ) || array_is_list( $command ) ) {
				throw new DomainException( '평가 요청 객체를 확인하세요.' );
			}
			if ( ! is_string( $command['commandId'] ?? null ) || ! hash_equals( $grant->metadata()->idempotency_key(), $command['commandId'] ) ) {
				throw new DomainException( '요청과 중복 방지 식별자가 다릅니다.' );
			}
			$actor   = $this->actors->current_actor_user_id();
			$gateway = $this->runtime->assessment_workflow();
			if ( ! $gateway || ! method_exists( $gateway, 'execute' ) || ! method_exists( $gateway, 'read' ) ) {
				throw new \RuntimeException( 'Assessment command gateway unavailable.' );
			}
			$action  = $command['action'] ?? '';
			$allowed = array( 'read', 'output.generate', 'output.save', 'output.approve', 'publication.save', 'bulk', 'report.read', 'report.pdf', 'ai.routing', 'ai.consent.approve', 'ai.consent.revoke', 'scope.list' );
			if ( ! in_array( $action, $allowed, true ) ) {
				throw new DomainException( '처리할 문서 작업을 확인하세요.' );
			}
			$context = $command['context'] ?? array();
			if ( ! in_array( $action, array( 'bulk', 'scope.list' ), true ) ) {
				Assessment_Workflow_Source::assignment_id( $context );
				if ( 'oj-ai-dashboard' !== ( $context['source'] ?? null ) ) {
					throw new DomainException( '이 활동지의 평가만 처리할 수 있습니다.', 403 );
				}
			}
			if ( 'scope.list' === $action ) {
				if ( ! $this->source || ! is_array( $command['scope'] ?? null ) ) {
					throw new DomainException( '문서 대상 범위를 확인하세요.' ); }
				$result = $this->source->scopes( $actor, $command['scope'] );
			} elseif ( str_starts_with( $action, 'ai.' ) ) {
				$task = $command['task'] ?? '';
				if ( ! is_string( $task ) || ! in_array( $task, array( 'assessment_feedback', 'assessment_note', 'assessment_report' ), true ) || ! method_exists( $gateway, 'aiRouting' ) ) {
					throw new DomainException( '문서 AI 작업을 확인하세요.' );
				}
				$routing  = $gateway->aiRouting( $actor, $context, $task );
				$fallback = $routing['fallback_destination'] ?? null;
				unset( $routing['fallback_destination'] );
				$destinations = array_filter( array( $routing, $fallback ) );
				$consent      = new Assessment_Workflow_Consent( new \OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json() );
				if ( 'ai.routing' === $action ) {
					$result = array( 'destinations' => array_map( $consent->status( ... ), $destinations ) );
				} else {
					$chosen = $command['destination'] ?? null;
					if ( ! in_array( $chosen, $destinations, true ) ) {
						throw new DomainException( 'AI 목적지가 바뀌었습니다. 다시 확인하세요.', 409 ); }
					$result = $consent->change( $actor, $chosen, $command, $correlation );
				}
			} elseif ( 'read' === $action ) {
				$result = $gateway->read( $actor, $context );
			} elseif ( in_array( $action, array( 'report.read', 'report.pdf' ), true ) ) {
				$version = $command['version'] ?? 'approved';
				if ( ! in_array( $version, array( 'draft', 'approved', 'published' ), true ) || ! method_exists( $gateway, 'reportSnapshot' ) ) {
					throw new DomainException( '확인할 보고서 판을 선택하세요.' );
				}
				if ( isset( $command['reportRevision'] ) ) {
					$context['reportRevision'] = $command['reportRevision'];
				}
				$result = $gateway->reportSnapshot( $actor, $context, $version );
				if ( 'report.pdf' === $action ) {
					$rendered = $this->pdf->render( Assessment_Report_Html::render( $result ) );
					$result   = array(
						'filename'       => 'worksheet-report-' . (int) $context['student'] . '-' . $version . '.pdf',
						'mime'           => 'application/pdf',
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary PDF transport in a private authenticated JSON response, not executable code.
						'base64'         => base64_encode( $rendered->bytes() ),
						'pages'          => $rendered->page_count(),
						'reportRevision' => $result['report']['revision'] ?? null,
					);
				}
			} else {
				$result = $gateway->execute( $actor, $command );
			}
			$response = $this->envelopes->success( $result, $correlation );
			$response->header( 'Cache-Control', 'private, no-store' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
			return $response;
		} catch ( DomainException $error ) {
			$status = in_array( $error->getCode(), array( 403, 404, 409, 413 ), true ) ? $error->getCode() : 422;
			return $this->envelopes->problem( Rest_Problem::operation( $status, 'oj_ai_workflow_rejected', $error->getMessage(), $correlation ) );
		} catch ( Throwable ) {
			return $this->envelopes->problem( Rest_Problem::for_status( 503, $correlation ) );
		}
	}
}
