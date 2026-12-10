<?php
/**
 * Assessment project page handler.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OJAI\Dashboard\Security\Addon_Capabilities;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Assessment\Project\Port\Project_Repository_Port_Interface;
use OJAI\Dashboard\Assessment\Project\Domain\Project_Failure;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Assessment project page handler.
 */
final class Assessment_Project_Page_Handler implements AddonPageHandlerV1 {
	/**
	 * Initialize assessment project page handler dependencies and state.
	 *
	 * @param Access_Policy_Port_Interface           $policy Policy.
	 * @param Project_Repository_Port_Interface|null $projects Projects.
	 * @param Addon_Runtime_Bridge|null              $runtime Runtime bridge whose reason code explains a 503.
	 */
	public function __construct( private Access_Policy_Port_Interface $policy, private ?Project_Repository_Port_Interface $projects = null, private ?Addon_Runtime_Bridge $runtime = null ) {
	}
	/**
	 * Handle assessment project page handler.
	 *
	 * @param AddonPageRequestV1 $request Request.
	 * @return AddonPageResponseV1
	 */
	public function handle( AddonPageRequestV1 $request ): AddonPageResponseV1 {
		$navigation = Worksheet_Workflow::workspace( $request, $this->policy, true );
		$allowed    = function ( string $capability, string $action = 'assessment_project.view' ) use ( $request ): bool {
			return $this->policy->authorize( new Access_Policy_Request( $request->actorUserId(), Access_Policy_Request::SHELL_CONSOLE, Access_Policy_Request::SURFACE_PAGE, $action, array( $capability ), null, null, true, $request->correlationId() ) )->is_allowed();
		};
		$design     = $this->policy->authorize( new Access_Policy_Request( $request->actorUserId(), Access_Policy_Request::SHELL_CONSOLE, Access_Policy_Request::SURFACE_PAGE, 'assessment_project.view', array( Addon_Capabilities::MANAGE_WORKSHEETS ), null, null, true, $request->correlationId() ) );
		if ( 503 === $design->status() ) {
			// Every capability check is denied while the runtime is unavailable, so this is not a permission problem.
			return Addon_Page_Response::html( '평가 목록', $navigation . $this->runtime_unavailable_markup(), 503 );
		}
		$can_design = $design->is_allowed();
		$can_deploy = $allowed( Addon_Capabilities::ASSIGN_WORKSHEETS );
		if ( ! $can_design && ( ! $can_deploy || '' !== ( $request->query()['project_id'] ?? '' ) ) ) {
			$available = Worksheet_Workflow::has_other_workspace( $request, $this->policy );
			$tasks     = '';
			if ( Worksheet_Workflow::platform_local_navigation() ) {
				foreach ( array(
					'assessments?type=submission&stage=report' => array( '학생별 문서', ! Worksheet_Workflow::stage_allowed( $request, $this->policy, 'assessment' ) && Worksheet_Workflow::stage_allowed( $request, $this->policy, 'report' ) ),
					'assessments' => array( '평가', $allowed( Addon_Capabilities::ASSESS_WORKSHEETS ) || Worksheet_Workflow::stage_allowed( $request, $this->policy, 'assessment' ) ),
					'reports'     => array( '보고서', $allowed( Addon_Capabilities::VIEW_REPORTS ) ),
				) as $path => [ $label, $visible ] ) {
					if ( $visible ) {
						$tasks .= '<li><a href="' . htmlspecialchars( home_url( '/oj-console/addons/oj-ai-dashboard/' . $path ), ENT_QUOTES, 'UTF-8' ) . '">' . $label . '</a></li>';
					}
				}
			}
			return Addon_Page_Response::html( '평가 목록', $navigation . '<section class="ojp-workspace oj-ai-projects" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2"><header class="ojp-workspace__header"><div><h1>평가 목록</h1><p>평가를 만들 권한이 없습니다. 담당 업무를 선택해 주세요.</p></div></header>' . ( '' === $tasks ? '' : '<ul>' . $tasks . '</ul>' ) . '</section>', $available && empty( $request->query()['project_id'] ) ? 200 : 403 );
		}
		$query      = $request->query();
		$project_id = $query['project_id'] ?? '';
		$stage      = $query['stage'] ?? 'criteria';
		if ( 'release' === $stage ) {
			// D-015: result publishing moved into the report stage; older links keep working.
			$stage          = Worksheet_Workflow::stage( $stage );
			$query['stage'] = $stage;
		}
		$worksheet_id = $query['worksheet_id'] ?? '';
		if ( ! is_string( $project_id ) || ( '' !== $project_id && ! Public_Id::is_valid( $project_id ) ) || ! is_string( $worksheet_id ) || ( '' !== $worksheet_id && ! Public_Id::is_valid( $worksheet_id ) ) || ! in_array( $stage, array( 'criteria', 'author', 'review', 'assignment', 'submissions', 'assessment', 'report', 'release' ), true ) ) {
			return Addon_Page_Response::html( '평가 프로젝트', $navigation . $this->message_header() . '<p>평가 주소가 올바르지 않습니다.</p>', 422 );
		}
		$body           = '';
		$review_list    = 'review' === $stage && ( '' === $worksheet_id || 'list' === ( $query['review_view'] ?? '' ) );
		$author_list    = 'author' === $stage && ( '' === $worksheet_id || 'list' === ( $query['author_view'] ?? '' ) );
		$current_checks = array();
		$can_check      = $review_list && $can_design && $allowed( Addon_Capabilities::ASSESS_WORKSHEETS, 'worksheet.evaluation.assess' );
		$overview       = '' !== $project_id && ! isset( $query['stage'] );
		if ( $overview ) {
			$stage = 'overview';
		}
		if ( '' !== $project_id ) {
			if ( null === $this->projects ) {
				return AddonPageResponseV1::unavailable( '평가 정보를 확인할 수 없습니다.', 'addon_runtime_unavailable' );
			}
			try {
				$project = $this->projects->read( $request->actorUserId(), $project_id );
				$ids     = array_column( $project['worksheets'], 'worksheet_id' );
				if ( '' !== $worksheet_id && ! in_array( $worksheet_id, $ids, true ) ) {
					return Addon_Page_Response::html( '평가 프로젝트', $navigation . $this->message_header() . '<p>이 평가의 활동지를 찾을 수 없습니다.</p>', 404 );
				}
				$worksheet_id = ( $worksheet_id ? $worksheet_id : $ids[0] ?? '' );
				if ( $review_list && $can_check ) {
					$current_checks = $this->projects->current_checks( $request->actorUserId(), $project_id );
				}
			} catch ( Project_Failure $failure ) {
				return Addon_Page_Response::html( '평가 프로젝트', $navigation . $this->message_header() . '<p>평가를 열 수 없습니다. 접근 권한을 확인해 주세요.</p>', $failure->status );
			} catch ( \Throwable ) {
				return AddonPageResponseV1::unavailable( '평가 정보를 불러오지 못했습니다.', 'addon_runtime_unavailable' );
			}
			if ( ! $overview && ! Worksheet_Workflow::stage_allowed( $request, $this->policy, $stage ) ) {
				$body = '<p role="status">이 단계의 작업 권한이 없습니다. 다른 단계를 선택해 주세요.</p>';
			} elseif ( ! $overview && ! $review_list && ! $author_list && '' !== $worksheet_id && 'criteria' !== $stage ) {
				$query['worksheet_id'] = $worksheet_id;
				if ( in_array( $stage, array( 'assessment', 'report', 'release' ), true ) ) {
					$query['type'] = 'submission';
				}
				$child_request = new AddonPageRequestV1( $request->routeKey(), $request->actorUserId(), array( 'worksheet_id' => $worksheet_id ), $query, $request->locale(), $request->correlationId() );
				$handler       = match ( $stage ) {
					'author', 'review' => new Worksheet_Workbench_Page_Handler( $this->policy, $request->routeKey(), Worksheet_Workbench_Page_Handler::MODE_EDIT ),
					'assignment', 'submissions' => new Assignment_Workbench_Page_Handler( $this->policy, $request->routeKey() ),
					default => new Worksheet_Evaluation_Workbench_Page_Handler( $this->policy, $request->routeKey() ),
				};
				$response = $handler->handle( $child_request );
				$body     = 200 === $response->status() ? Worksheet_Workflow::embedded_section( (string) $response->body() ) : '<p role="status">이 작업을 열 수 없습니다. 활동지 상태와 접근 권한을 확인해 주세요.</p>';
			}
		}
		$editor                   = '' !== $project_id && ! $author_list && ! $review_list && in_array( $stage, array( 'author', 'review' ), true ) && Worksheet_Workflow::stage_allowed( $request, $this->policy, $stage );
		$attrs                    = array(
			'id'                         => 'oj-ai-projects',
			'data-ojp-teacher-workspace' => 'compact',
			'data-ui-rebuild'            => '20261204',
			'data-design-system'         => 'clean-workspace-v2',
			'data-ojp-workspace-kind'    => $editor ? 'editor' : 'list',
			'class'                      => 'ojp-workspace oj-ai-projects oj-ai-project-scope' . ( $editor ? ' oj-ai-projects--editor ojp-workspace--editor' : '' ),
			'data-api-base'              => rest_url( 'oj-ai/v1' ),
			'data-nonce'                 => wp_create_nonce( 'wp_rest' ),
			'data-console-base'          => home_url( '/oj-console/addons/oj-ai-dashboard/' ),
			'data-icon-url'              => Addon_Icon::sprite_url(),
			'data-project-worksheet'     => $worksheet_id,
			'data-project-stage'         => $stage,
		);
		$attrs['data-can-design'] = $can_design ? '1' : '0';
		if ( $author_list && $can_design && Worksheet_Workflow::stage_allowed( $request, $this->policy, 'author' ) ) {
			$attrs['data-author-list'] = '1';
		}
		if ( $review_list ) {
			$attrs['data-review-list'] = '1';
			if ( $can_check ) {
				$attrs['data-current-checks'] = json_encode( $current_checks, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Keep strict JSON available to the standalone page contract; attribute escaping happens below.
			}
		}
		$attrs['data-can-template'] = $allowed( Addon_Capabilities::MANAGE_POLICIES ) ? '1' : '0';
		if ( 'assessment' === $stage && '' !== $worksheet_id && $allowed( Addon_Capabilities::REVIEW_ASSESSMENTS ) ) {
			foreach ( array( 'not_submitted', 'long_absence' ) as $category ) {
				$score = $project['configuration']['exception_scores'][ $category ] ?? null;
				if ( null !== $score ) {
					$attrs[ 'data-score-' . str_replace( '_', '-', $category ) ] = $score;
				}
			}
		}
		$attrs['data-can-summary'] = $allowed( Addon_Capabilities::VIEW_REPORTS ) ? '1' : '0';
		$capabilities              = array(
			'submissions' => Addon_Capabilities::MANAGE_SUBMISSIONS,
			'assignment'  => Addon_Capabilities::ASSIGN_WORKSHEETS,
			'assessment'  => Addon_Capabilities::REVIEW_ASSESSMENTS,
			'report'      => Addon_Capabilities::REVIEW_ASSESSMENTS,
			'release'     => Addon_Capabilities::PUBLISH_FEEDBACK,
		);
		foreach ( $capabilities as $key => $capability ) {
			$attrs[ 'data-can-' . $key ] = $allowed( $capability ) ? '1' : '0';
		}
		$html = '<section';
		foreach ( $attrs as $key => $value ) {
			$html .= ' ' . $key . '="' . htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"';
		}
		$html     .= '>';
		$locations = Worksheet_Workflow::project_locations( $request, $this->policy, '' !== $project_id, ! empty( $project['archived'] ) );
		if ( '' !== $project_id ) {
			$list_url = home_url( '/oj-console/addons/oj-ai-dashboard/projects' );
			$title    = isset( $project['title'] ) && is_string( $project['title'] ) && '' !== $project['title'] ? $project['title'] : '평가';
			// D-015 work bar: return link, title, status and actions on one row; the stage bar sits under it.
			$html .= '<header class="ojp-workspace__header oj-ai-project-header" data-project-header data-ojp-item-nav><div class="ojp-workspace__identity">' . $locations
				. '<div><h1><a data-project-title href="' . htmlspecialchars( $list_url . '?project_id=' . $project_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '">' . htmlspecialchars( $title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</a></h1>'
				. '<span class="meta" data-project-meta></span></div></div>'
				. '<div class="ojp-workspace__actions actions" data-project-actions></div></header>'
				. Worksheet_Workflow::navigation( $request, $stage, $worksheet_id, false, true, $this->policy )
				. '<div data-project-selection></div>';
		} else {
			// The list keeps the platform local navigation (D-011), so it does not claim its own item navigation.
			$html .= '<header class="ojp-workspace__header oj-ai-project-header" data-project-header><div class="ojp-workspace__identity"><div><h1>평가 목록</h1><span class="meta" data-project-meta></span></div></div>'
				. '<div class="ojp-workspace__actions actions" data-project-actions></div></header>';
		}
		$html .= '<div class="ojp-notice" data-project-notice role="status" aria-live="polite" hidden></div>';
		$html .= '<section class="oj-ai-project-content ojp-workspace__main" data-project-content></section><div class="oj-ai-project-stage" data-project-stage-body>' . $body . '</div><dialog class="ojp-dialog" data-project-dialog aria-labelledby="project-dialog-title"></dialog></section>';
		return Addon_Page_Response::html( '평가 목록', $html, 200, 'standard' );
	}

	/**
	 * Explain an unavailable runtime instead of reporting it as a missing permission.
	 *
	 * @return string
	 */
	private function runtime_unavailable_markup(): string {
		$code     = null === $this->runtime ? '' : (string) $this->runtime->code();
		$code     = 1 === preg_match( '/^[a-z][a-z0-9_]{2,99}$/D', $code ) ? $code : 'addon_runtime_not_ready';
		$settings = htmlspecialchars( home_url( '/oj-console/addons/oj-ai-dashboard/settings' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );

		return '<section class="ojp-workspace oj-ai-projects" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2" data-runtime-code="' . $code . '">'
			. '<header class="ojp-workspace__header"><div><h1>평가 목록</h1><p>활동지 평가를 지금 사용할 수 없습니다. 권한 문제가 아니라 시스템 점검이 필요한 상태입니다.</p></div></header>'
			. '<div class="ojp-notice ojp-notice--warning" role="status"><p>관리 권한이 있으면 <a href="' . $settings . '">설정 › 시스템 상태</a>에서 원인과 복구 방법을 확인하세요. 권한이 없으면 사이트 관리자에게 아래 코드를 알려 주세요.</p>'
			. '<p>코드 <code>' . $code . '</code></p></div></section>';
	}

	/**
	 * Page header for error messages.
	 *
	 * @return string
	 */
	private function message_header(): string {
		return '<header class="ojp-page-header"><div><a class="ojp-back-link" href="' . htmlspecialchars( home_url( '/oj-console/addons/oj-ai-dashboard/projects' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '">‹ 평가 프로젝트</a><p class="ojp-eyebrow">활동지 평가</p><h1>평가 프로젝트</h1></div></header>';
	}
}
