<?php
/**
 * PublicUI student result Page handler.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextV1;
use OJAI\Dashboard\Security\Addon_Capabilities;
use OJAI\Dashboard\Security\Policy\Access_Policy_Decision;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Context_Scope;
use OJAI\Dashboard\Security\Policy\Object_Scope;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Result_Query_Port_Interface;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the result shell after the same current-release authorization used by Q33.
 */
final class Student_Result_Page_Handler implements AddonPageHandlerV1 {
	/**
	 * Initialize student result page handler dependencies and state.
	 *
	 * @param Access_Policy_Port_Interface           $policy Policy.
	 * @param Submission_Result_Query_Port_Interface $results Results.
	 * @param Assessment_Workflow_Publication|null   $publication Explicit shared publication decisions.
	 */
	public function __construct(
		private Access_Policy_Port_Interface $policy,
		private Submission_Result_Query_Port_Interface $results,
		private ?Assessment_Workflow_Publication $publication = null
	) {
	}

	/**
	 * Handle student result page handler.
	 *
	 * @param AddonPageRequestV1 $request Request.
	 * @return AddonPageResponseV1
	 */
	public function handle( AddonPageRequestV1 $request ): AddonPageResponseV1 {
		if ( Addon_Manifest::PUBLIC_RESULT !== $request->routeKey() ) {
			return AddonPageResponseV1::unavailable( '요청한 화면을 열 수 없습니다.', 'addon_handler_failed' );
		}
		if ( array() !== $request->query() || array( 'release_id' ) !== array_keys( $request->parameters() ) ) {
			return $this->not_found();
		}

		$release_id = $request->parameters()['release_id'];
		if ( ! Public_Id::is_valid( $release_id ) ) {
			return $this->not_found();
		}
		try {
			$snapshot = $this->results->authorization_snapshot( $release_id, $request->actorUserId() );
		} catch ( Throwable ) {
			return AddonPageResponseV1::unavailable( '결과를 불러올 수 없습니다. 플랫폼 호환 업데이트와 연결 상태를 확인해 주세요.', 'addon_runtime_unavailable' );
		}
		if ( null === $snapshot || 'active' !== $snapshot['target_state'] || 'withdrawn' === $snapshot['assignment_state'] ) {
			return $this->not_found();
		}

		$decision = $this->policy->authorize(
			new Access_Policy_Request(
				$request->actorUserId(),
				Access_Policy_Request::SHELL_PUBLIC,
				Access_Policy_Request::SURFACE_PAGE,
				Addon_Manifest::PUBLIC_RESULT,
				array( Addon_Capabilities::PARTICIPATE ),
				new Context_Scope(
					$snapshot['context_type'],
					$snapshot['context_id'],
					Context_Scope::OPERATION_PARTICIPATE,
					$request->actorUserId(),
					$snapshot['context_revision']
				),
				new Object_Scope( Object_Scope::TYPE_RELEASE, $release_id, 'self_view' ),
				true,
				$request->correlationId()
			)
		);
		if ( ! $decision->is_allowed() ) {
			return $this->denied_response( $decision );
		}
		if ( $this->publication ) {
			try {
				$public = $this->publication->release( $release_id, $request->actorUserId() ); } catch ( Throwable ) {
				return AddonPageResponseV1::unavailable( '공개 결과를 불러올 수 없습니다. 플랫폼 호환 업데이트와 연결 상태를 확인해 주세요.', 'addon_runtime_unavailable' ); }
				if ( $public['publicationManaged'] ) {
					return Addon_Page_Response::html( '내 결과', Worksheet_Public_Result::html( $public, $public['context'] ) );
				}
		}

		$body = '<section class="ojp-workspace oj-ai-student-page oj-ai-student-result-page" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2" data-oj-ai-route="' . $this->escape( Addon_Manifest::PUBLIC_RESULT ) . '">'
			. '<a class="oj-ai-student-back ojp-button ojp-button--plain" href="/oj-addons/oj-ai-dashboard/worksheets">활동지 목록</a>'
			. '<header class="oj-ai-student-page__header ojp-workspace__header"><div><h1>내 결과</h1></div></header>'
			. '<div id="oj-ai-student-result-app" data-release-id="' . $this->escape( $release_id ) . '" data-locale="' . $this->escape( $this->locale( $request->locale() ) ) . '" data-timezone="' . $this->escape( function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'Asia/Seoul' ) . '" aria-busy="true">'
			. '<p class="oj-ai-student-page__status" role="status" aria-live="polite">불러오는 중...</p>'
			. '</div></section>';

		return Addon_Page_Response::html( '내 결과', $body );
	}

	/**
	 * Read the current actor's released result through the existing result policy.
	 *
	 * @param AddonChatContextQueryV1 $query Chat context query.
	 * @return AddonChatContextV1|null
	 */
	public function chat_context( AddonChatContextQueryV1 $query ): ?AddonChatContextV1 {
		$id    = $query->resourceId();
		$actor = $query->actorUserId();
		if ( 'release' !== $query->resourceType() || ! Public_Id::is_valid( $id ) ) {
			return null;
		}
		$snapshot = $this->results->authorization_snapshot( $id, $actor );
		if ( ! $snapshot || 'active' !== $snapshot['target_state'] || 'withdrawn' === $snapshot['assignment_state'] || ! in_array( $snapshot['release_state'], array( 'released', 'corrected' ), true ) ) {
			return null;
		}
		$decision = $this->policy->authorize(
			new Access_Policy_Request(
				$actor,
				Access_Policy_Request::SHELL_PUBLIC,
				Access_Policy_Request::SURFACE_PAGE,
				Addon_Manifest::PUBLIC_RESULT,
				array( Addon_Capabilities::PARTICIPATE ),
				new Context_Scope( $snapshot['context_type'], $snapshot['context_id'], Context_Scope::OPERATION_PARTICIPATE, $actor, $snapshot['context_revision'] ),
				new Object_Scope( Object_Scope::TYPE_RELEASE, $id, 'self_view' ),
				true,
				'chat-result-' . substr( hash( 'sha256', $id ), 0, 12 )
			)
		);
		if ( ! $decision->is_allowed() ) {
			return null;
		}
		$current = $this->results->find_current_for_actor(
			$id,
			$actor,
			array(
				'type'            => $snapshot['context_type'],
				'id'              => $snapshot['context_id'],
				'label'           => '',
				'lifecycle_state' => 'active',
				'revision'        => $snapshot['context_revision'],
				'attributes'      => array(),
			)
		);
		if ( ! $current || ! in_array( $current['state'], array( 'released', 'corrected' ), true ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve throwing JSON validation in non-HTTP worker execution.
		$content = json_encode( $current['projection'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
		return new AddonChatContextV1(
			'release',
			$id,
			'본인에게 공개된 활동지 결과',
			$current['hash'],
			array(
				array(
					'label'   => '공개 확정 결과 (교사 초안·비공개 채점 자료 제외)',
					'kind'    => 'text',
					'content' => $content,
				),
			),
			'actor_owned',
			$actor
		);
	}

	/**
	 * Denied response.
	 *
	 * @param Access_Policy_Decision $decision Decision.
	 * @return AddonPageResponseV1
	 */
	private function denied_response( Access_Policy_Decision $decision ): AddonPageResponseV1 {
		if ( 503 === $decision->status() ) {
			return AddonPageResponseV1::unavailable( '결과를 불러올 수 없습니다. 플랫폼 호환 업데이트와 연결 상태를 확인해 주세요.', 'addon_runtime_unavailable' );
		}
		$status = in_array( $decision->status(), array( 403, 404, 409 ), true ) ? $decision->status() : 403;
		return Addon_Page_Response::html( '내 결과', $this->message( '결과를 확인할 수 없습니다.', $decision->code() ), $status );
	}

	/**
	 * Not found.
	 *
	 * @return AddonPageResponseV1
	 */
	private function not_found(): AddonPageResponseV1 {
		return Addon_Page_Response::html( '내 결과', $this->message( '결과를 확인할 수 없습니다.', 'not_found' ), 404 );
	}

	/**
	 * Message.
	 *
	 * @param string $message Message.
	 * @param string $code Code.
	 * @return string
	 */
	private function message( string $message, string $code ): string {
		return '<section class="ojp-workspace oj-ai-student-page oj-ai-student-result-page" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2" data-oj-ai-code="' . $this->escape( $code ) . '">'
			. '<a class="oj-ai-student-back ojp-button ojp-button--plain" href="/oj-addons/oj-ai-dashboard/worksheets">활동지 목록</a>'
			. '<header class="oj-ai-student-page__header ojp-workspace__header"><div><h1>내 결과</h1></div></header>'
			. '<p class="oj-ai-student-page__status" role="alert">' . $this->escape( $message ) . '</p></section>';
	}

	/**
	 * Locale.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function locale( string $value ): string {
		$value = str_replace( '_', '-', trim( $value ) );
		return 1 === preg_match( '/^[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?$/D', $value ) ? $value : 'ko-KR';
	}

	/**
	 * Escape.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
