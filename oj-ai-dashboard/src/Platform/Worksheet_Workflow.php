<?php
/**
 * Worksheet workflow.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared navigation only; page and command policies remain authoritative.
 */
final class Worksheet_Workflow {

	private const STEPS = array(
		'criteria'    => '평가 기준',
		'author'      => '활동 설계',
		'review'      => '검토',
		'assignment'  => '배포',
		'submissions' => '제출 현황',
		'assessment'  => '평가',
		'report'      => '보고서',
		'release'     => '공개',
	);

	/**
	 * Preserve the native project stage, including its separate publication step.
	 *
	 * @param string $stage Stage.
	 * @return string
	 */
	public static function stage( string $stage ): string {
		return $stage;
	}

	/**
	 * Allowed.
	 *
	 * @param AddonPageRequestV1           $request Request.
	 * @param Access_Policy_Port_Interface $policy Policy.
	 * @param string                       ...$capabilities Capabilities.
	 * @return bool
	 */
	public static function allowed( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy, string ...$capabilities ): bool {
		return $policy->authorize( new Access_Policy_Request( $request->actorUserId(), Access_Policy_Request::SHELL_CONSOLE, Access_Policy_Request::SURFACE_PAGE, 'workflow.navigation', $capabilities, null, null, true, $request->correlationId() ) )->is_allowed();
	}

	/**
	 * Stage allowed.
	 *
	 * @param AddonPageRequestV1           $request Request.
	 * @param Access_Policy_Port_Interface $policy Policy.
	 * @param string                       $stage Stage.
	 * @return bool
	 */
	public static function stage_allowed( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy, string $stage ): bool {
		return match ( $stage ) {
			'criteria', 'author', 'review' => self::allowed( $request, $policy, Caps::MANAGE_WORKSHEETS ),
			'submissions' => self::allowed( $request, $policy, Caps::MANAGE_SUBMISSIONS ),
			'assignment' => self::allowed( $request, $policy, Caps::ASSIGN_WORKSHEETS ),
			'assessment' => self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::ASSESS_SUBMISSIONS ) || self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS ),
			// Document work and publication retain separate native stages and capabilities.
			'report' => self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS ) || self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::MANAGE_STUDENT_NOTES ) || self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::VIEW_REPORTS ) || self::stage_allowed( $request, $policy, 'release' ),
			'release' => self::allowed( $request, $policy, Caps::PUBLISH_FEEDBACK ) && self::stage_allowed( $request, $policy, 'assessment' ),
			default => false,
		};
	}

	/**
	 * Whether the platform draws the console local navigation (Addon API 1.3).
	 *
	 * @var bool
	 */
	private static bool $platform_local_navigation = false;

	/**
	 * Record whether the platform renders the local navigation for this request.
	 *
	 * @param bool $enabled Enabled.
	 * @return void
	 */
	public static function use_platform_local_navigation( bool $enabled ): void {
		self::$platform_local_navigation = $enabled;
	}

	/**
	 * Whether the platform renders the local navigation.
	 *
	 * @return bool
	 */
	public static function platform_local_navigation(): bool {
		return self::$platform_local_navigation;
	}

	/**
	 * Work areas the current user may open, in navigation order.
	 *
	 * @param AddonPageRequestV1           $request Request.
	 * @param Access_Policy_Port_Interface $policy Policy.
	 * @return array<int,array{0:string,1:string,2:string,3:bool}>
	 */
	public static function workspace_items( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy ): array {
		$worksheets = self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::VIEW_WORKSHEETS );
		$settings   = self::allowed( $request, $policy, Caps::MANAGE_POLICIES );
		return array(
			array( 'projects', '평가 목록', Addon_Manifest::CONSOLE_PROJECTS, self::allowed( $request, $policy, Caps::VIEW_WORKSPACE ) ),
			array( $worksheets ? 'worksheets' : 'criteria', '활동지 보관함', Addon_Manifest::CONSOLE_WORKSHEETS, $worksheets || $settings ),
			array( 'settings', '설정', Addon_Manifest::CONSOLE_SETTINGS, $settings ),
		);
	}

	/**
	 * Whether the user has a work area other than the project list.
	 *
	 * @param AddonPageRequestV1           $request Request.
	 * @param Access_Policy_Port_Interface $policy Policy.
	 * @return bool
	 */
	public static function has_other_workspace( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy ): bool {
		foreach ( self::workspace_items( $request, $policy ) as [ $path, , , $visible ] ) {
			if ( $visible && 'projects' !== $path ) {
				return true;
			}
		}
		return self::stage_allowed( $request, $policy, 'assignment' )
			|| self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::ASSESS_WORKSHEETS )
			|| self::stage_allowed( $request, $policy, 'assessment' )
			|| self::allowed( $request, $policy, Caps::VIEW_REPORTS ) || self::stage_allowed( $request, $policy, 'report' );
	}

	/**
	 * Workspace navigation for platforms without the console local navigation.
	 *
	 * On OJ Platform 2.1+ the platform draws the local navigation under the
	 * sidebar menu, so only a hidden marker for the workflow script is emitted.
	 *
	 * @param AddonPageRequestV1           $request Request.
	 * @param Access_Policy_Port_Interface $policy Policy.
	 * @param bool                         $project_owner Project owner.
	 * @return string
	 */
	public static function workspace( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy, bool $project_owner = false ): string {
		if ( Addon_Manifest::CONSOLE_PROJECTS === $request->routeKey() && ! $project_owner ) {
			return '';
		}
		$project_id = $request->query()['project_id'] ?? '';
		if ( is_string( $project_id ) && Public_Id::is_valid( $project_id ) && in_array( $request->routeKey(), array( Addon_Manifest::CONSOLE_PROJECTS, Addon_Manifest::CONSOLE_WORKSHEET_EDIT, Addon_Manifest::CONSOLE_ASSIGNMENTS, Addon_Manifest::CONSOLE_ASSESSMENTS, Addon_Manifest::CONSOLE_REPORTS ), true ) ) {
			return '';
		}
		if ( self::$platform_local_navigation ) {
			return '<a class="oj-ai-workspace-return" data-workspace-return data-workspace-base="' . self::escape( self::base() ) . '" data-workspace-reports="'
				. ( self::allowed( $request, $policy, Caps::VIEW_REPORTS ) ? '1' : '0' ) . '" hidden></a>';
		}
		$assessment = self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::ASSESS_WORKSHEETS ) || self::stage_allowed( $request, $policy, 'assessment' );
		$worksheets = self::allowed( $request, $policy, Caps::VIEW_WORKSPACE, Caps::VIEW_WORKSHEETS );
		$settings   = self::allowed( $request, $policy, Caps::MANAGE_POLICIES );
		$items      = self::workspace_items( $request, $policy );
		$current    = match ( $request->routeKey() ) {
			Addon_Manifest::CONSOLE_WORKSHEET_EDIT, Addon_Manifest::CONSOLE_CRITERIA => Addon_Manifest::CONSOLE_WORKSHEETS,
			Addon_Manifest::CONSOLE_ASSIGNMENTS, Addon_Manifest::CONSOLE_ASSESSMENTS, Addon_Manifest::CONSOLE_REPORTS => Addon_Manifest::CONSOLE_PROJECTS,
			Addon_Manifest::CONSOLE_STORAGE_DETAIL => Addon_Manifest::CONSOLE_SETTINGS,
			default => $request->routeKey(),
		};
		$html = '<nav class="oj-ai-workspace-nav" aria-label="활동지 평가 메뉴" data-workspace-navigation>';
		foreach ( $items as [ $path, $label, $route, $visible ] ) {
			if ( ! $visible ) {
				continue;
			}
			$html .= '<a data-workspace-link="' . $path . '" href="' . self::escape( self::base() . $path ) . '"' . ( $current === $route ? ' aria-current="page"' : '' ) . '>' . $label . '</a>';
		}
		$html     .= '</nav><a class="oj-ai-workspace-return" data-workspace-return hidden></a>';
		$library   = Addon_Manifest::CONSOLE_WORKSHEETS === $current;
		$secondary = $library ? array(
			array( 'worksheets', '활동지 보관함', Addon_Manifest::CONSOLE_WORKSHEETS, $worksheets ),
			array( 'criteria', '평가 기준', Addon_Manifest::CONSOLE_CRITERIA, $settings ),
		) : array(
			array( 'assignments', '배포·제출', Addon_Manifest::CONSOLE_ASSIGNMENTS, self::stage_allowed( $request, $policy, 'assignment' ) ),
			array( 'assessments', '평가', Addon_Manifest::CONSOLE_ASSESSMENTS, $assessment ),
			array( 'reports', '보고서', Addon_Manifest::CONSOLE_REPORTS, self::allowed( $request, $policy, Caps::VIEW_REPORTS ) ),
		);
		if ( Addon_Manifest::CONSOLE_SETTINGS === $current ) {
			return $html;
		}
		$links = '';
		foreach ( $secondary as [ $path, $label, $route, $visible ] ) {
			if ( ! $visible ) {
				continue;
			}
			$links .= '<a data-workspace-link="' . $path . '" href="' . self::escape( self::base() . $path ) . '"' . ( $request->routeKey() === $route ? ' aria-current="page"' : '' ) . '>' . $label . '</a>';
		}
		return $html . ( '' === $links ? '' : '<nav class="oj-ai-workspace-links" aria-label="' . ( $library ? '보관함 종류' : '전체 업무' ) . '">' . $links . '</nav>' );
	}

	/**
	 * Base.
	 *
	 * @return string
	 */
	private static function base(): string {
		return function_exists( 'home_url' ) ? (string) home_url( '/oj-console/addons/oj-ai-dashboard/' ) : '/oj-console/addons/oj-ai-dashboard/';
	}

	/**
	 * Return link of an assessment item (D-015 work bar).
	 *
	 * Inside an item the work bar starts with one "← 평가 목록" link; the list
	 * itself has no return link because the console local navigation (or the
	 * workspace navigation on older platforms) already lists the work areas.
	 *
	 * @param AddonPageRequestV1           $request Page request.
	 * @param Access_Policy_Port_Interface $policy Actor policy.
	 * @param bool                         $selected Inside a project.
	 * @param bool                         $archived Use the archived return destination.
	 * @return string
	 */
	public static function project_locations( AddonPageRequestV1 $request, Access_Policy_Port_Interface $policy, bool $selected, bool $archived ): string {
		unset( $request, $policy );
		if ( ! $selected ) {
			return '';
		}
		$list = self::base() . 'projects' . ( $archived ? '?list=archived' : '' );
		return '<a class="ojp-back-link oj-ai-project-back" data-ojp-return data-return href="' . self::escape( $list ) . '"><span aria-hidden="true">←</span> 평가 목록</a>';
	}

	/**
	 * Navigation.
	 *
	 * @param AddonPageRequestV1                $request Request.
	 * @param string                            $stage Stage.
	 * @param string                            $worksheet_id Worksheet public identifier.
	 * @param bool                              $editor Editor.
	 * @param bool                              $project_owner Project owner.
	 * @param Access_Policy_Port_Interface|null $policy Policy.
	 * @return string
	 */
	public static function navigation( AddonPageRequestV1 $request, string $stage, string $worksheet_id = '', bool $editor = false, bool $project_owner = false, ?Access_Policy_Port_Interface $policy = null ): string {
		if ( ! $project_owner || Addon_Manifest::CONSOLE_PROJECTS !== $request->routeKey() ) {
			return self::header( $request, $stage, $policy );
		}
		$query  = $request->query();
		$id     = $worksheet_id ? $worksheet_id : ( is_string( $query['worksheet_id'] ?? null ) ? $query['worksheet_id'] : '' );
		$id     = Public_Id::is_valid( $id ) ? $id : '';
		$base   = function_exists( 'home_url' ) ? (string) home_url( '/oj-console/addons/oj-ai-dashboard/' ) : '/oj-console/addons/oj-ai-dashboard/';
		$html   = '<nav class="oj-ai-workflow oj-ai-workbench__phases ojp-assessment-steps" data-ojp-teacher-phases="v1" data-oj-ai-workflow data-assessment-steps data-workflow-base="' . self::escape( $base ) . '" data-current-step="' . self::escape( $stage ) . '" data-workflow-worksheet="' . self::escape( $id ) . '" aria-label="평가 단계">';
		$number = 0;
		foreach ( self::STEPS as $key => $label ) {
			++$number;
			if ( 'list' === $stage || ( null !== $policy && ! self::stage_allowed( $request, $policy, $key ) ) ) {
				$html .= '<span class="ojp-tab" data-workflow-step="' . $key . '" aria-disabled="true" title="이 단계의 작업 권한이 필요합니다."><b class="ojp-step-index">' . $number . '</b><span>' . $label . '</span></span>';
				continue;
			}
			$params = array(
				'worksheet_id' => $id,
				'stage'        => $key,
			);
			foreach ( array( 'project_id', 'assignment_id', 'context_type', 'context_id', 'context_revision', 'publication_id', 'publication_hash' ) as $name ) {
				$value = $query[ $name ] ?? '';
				if ( is_string( $value ) && strlen( $value ) <= 191 && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.:@\/-]*$/D', $value ) ) {
					$params[ $name ] = $value;
				}
			}
			if ( in_array( $key, array( 'assessment', 'report', 'release' ), true ) ) {
				$params['type'] = 'submission';
			}
			if ( 'review' === $key ) {
				$params['review_view'] = 'list';
			}
			if ( 'author' === $key ) {
				$params['author_view'] = 'list';
			}
			$url     = $base . 'projects?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
			$current = $key === $stage ? ' aria-current="step"' : '';
			$local   = $editor && in_array( $key, array( 'criteria', 'author', 'review' ), true );
			$html   .= ( $local ? '<button type="button" data-action="workflow-' . $key . '"' : '<a href="' . self::escape( $url ) . '"' )
				. ' class="ojp-tab" data-workflow-step="' . $key . '"' . $current . '><b class="ojp-step-index">' . $number . '</b><span>' . $label . '</span>' . ( $local ? '</button>' : '</a>' );
		}
		return $html . '</nav>';
	}

	/**
	 * Workflow marker for list-level pages.
	 *
	 * Outside an assessment project the platform local navigation is the only
	 * navigation row, so no step bar is drawn. A hidden marker keeps the stage
	 * permissions and base URL available to the workflow script.
	 *
	 * @param AddonPageRequestV1                $request Request.
	 * @param string                            $stage Stage.
	 * @param Access_Policy_Port_Interface|null $policy Policy.
	 * @return string
	 */
	public static function header( AddonPageRequestV1 $request, string $stage, ?Access_Policy_Port_Interface $policy = null ): string {
		if ( Addon_Manifest::CONSOLE_PROJECTS === $request->routeKey() ) {
			return '';
		}
		$allowed = array();
		foreach ( array_keys( self::STEPS ) as $key ) {
			if ( null === $policy || self::stage_allowed( $request, $policy, $key ) ) {
				$allowed[] = $key;
			}
		}
		return '<span class="oj-ai-workflow-access" data-oj-ai-workflow-access data-workflow-base="' . self::escape( self::base() ) . '" data-current-step="' . self::escape( $stage ) . '" data-allowed-stages="' . self::escape( implode( ' ', $allowed ) ) . '" hidden></span>';
	}

	/**
	 * Turn page headers of a section embedded in another page into section headers.
	 *
	 * The host page owns the only h1 and the only ojp-page-header, so the
	 * platform places its navigation under the host header.
	 *
	 * @param string $html Embedded markup.
	 * @return string
	 */
	public static function embedded_section( string $html ): string {
		$html = (string) preg_replace( '/<header class="([^"]*?)\s*\b(?:ojp-page-header|ojp-workspace__header)\b([^"]*)"/', '<header class="$1$2 oj-ai-embedded-header"', $html );
		$html = (string) preg_replace( '/<h1(?=[\s>])/', '<h2 data-embedded-title', $html );
		return str_replace( '</h1>', '</h2>', $html );
	}

	/**
	 * Escape.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
