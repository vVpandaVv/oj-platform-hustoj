<?php
/**
 * Workspace navigation.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use OJAI\Dashboard\Platform\Addon_Manifest;
use OJAI\Dashboard\Platform\Assessment_Project_Page_Handler;
use OJAI\Dashboard\Platform\Worksheet_Workflow;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\Access_Policy_Decision;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

$argv = array( __FILE__, 'projects' );
ob_start();
require dirname( __DIR__ ) . '/fixtures/render-workflow-page.php';
ob_end_clean();
$request = new AddonPageRequestV1( Addon_Manifest::CONSOLE_ASSIGNMENTS, 41, array(), array(), 'ko_KR', 'workspace-navigation' );
$check   = static function ( bool $passed, string $message ): void {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
};
$cases   = array(
	array( array( Caps::VIEW_WORKSPACE ), array( 'projects' ), array() ),
	array( array( Caps::VIEW_WORKSPACE, Caps::VIEW_WORKSHEETS, Caps::MANAGE_WORKSHEETS ), array( 'projects', 'worksheets' ), array( 'criteria', 'author', 'review' ) ),
	array( array( Caps::VIEW_WORKSPACE, Caps::ASSIGN_WORKSHEETS ), array( 'projects', 'assignments' ), array( 'assignment' ) ),
	array( array( Caps::VIEW_WORKSPACE, Caps::ASSESS_SUBMISSIONS ), array( 'projects', 'assessments' ), array( 'assessment' ) ),
	array( array( Caps::VIEW_WORKSPACE, Caps::REVIEW_ASSESSMENTS, Caps::PUBLISH_FEEDBACK ), array( 'projects', 'assessments' ), array( 'assessment', 'report', 'release' ) ),
	// Native publication remains separate; publishers retain the report handoff.
	array( array( Caps::VIEW_WORKSPACE, Caps::ASSESS_SUBMISSIONS, Caps::PUBLISH_FEEDBACK ), array( 'projects', 'assessments' ), array( 'assessment', 'report', 'release' ) ),
	array( array( Caps::VIEW_WORKSPACE, Caps::VIEW_REPORTS ), array( 'projects', 'reports' ), array( 'report' ) ),
	array( array( Caps::VIEW_WORKSPACE, Caps::MANAGE_POLICIES ), array( 'projects', 'criteria', 'settings' ), array() ),
);
foreach ( $cases as [$capabilities, $links, $stages] ) {
	$limited = new class($capabilities) implements Access_Policy_Port_Interface {
		/**
		 * Initialize workspace-navigation dependencies and state.
		 *
		 * @param array $capabilities Capabilities.
		 */
		public function __construct( private array $capabilities ) {
		}
		/**
		 * Authorize.
		 *
		 * @param Access_Policy_Request $request Request.
		 * @return Access_Policy_Decision
		 */
		public function authorize( Access_Policy_Request $request ): Access_Policy_Decision {
			return array_diff( $request->required_capabilities(), $this->capabilities )
				? Access_Policy_Decision::denied( 403, 'capability_denied', $request->correlation_id() )
				: Access_Policy_Decision::allowed( $request->correlation_id() );
		}
	};
	$markup  = Worksheet_Workflow::workspace( $request, $limited );
	preg_match_all( '/data-workspace-link="([^"]+)"/', $markup, $found );
	$check( $found[1] === $links, 'Navigation must match actual permissions' );
	$markup = Worksheet_Workflow::navigation( $request, 'assignment', '01K00000000000000000000001', false, false, $limited );
	$check( ! str_contains( $markup, '<nav' ) && str_contains( $markup, 'data-allowed-stages="' . implode( ' ', $stages ) . '"' ), 'Standalone tools keep permissions but cannot draw the project stage bar' );
	$inside = new AddonPageRequestV1( Addon_Manifest::CONSOLE_PROJECTS, 41, array(), array( 'project_id' => '01K00000000000000000000002' ), 'ko_KR', 'workspace-navigation' );
	$markup = Worksheet_Workflow::navigation( $inside, 'assignment', '01K00000000000000000000001', false, true, $limited );
	$dom    = new DOMDocument();
	@$dom->loadHTML( '<meta charset="utf-8">' . $markup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The fixture deliberately parses browser HTML without emitting libxml diagnostics.
	$xp = new DOMXPath( $dom );
	$check( 1 === $xp->query( '//nav[@aria-label="평가 단계" and contains(@class,"ojp-assessment-steps")]' )->length, 'Exactly one shared stage navigation' );
	$labels = array_map( static fn ( $item ) => preg_replace( '/^[0-9]+/', '', $xp->evaluate( 'string(.)', $item ) ), iterator_to_array( $xp->query( '//nav/*[@data-workflow-step]' ) ) );
	$check( array( '평가 기준', '활동 설계', '검토', '배포', '제출 현황', '평가', '보고서', '공개' ) === $labels, 'All project stages, in order' );
	$actual = array();
	foreach ( $xp->query( '//a[@data-workflow-step]' ) as $link ) {
		$actual[] = $link->getAttribute( 'data-workflow-step' );
	}
	$check( $actual === $stages, 'Unauthorized stages must not generate links' );
	if ( in_array( Caps::MANAGE_WORKSHEETS, $capabilities, true ) && ! in_array( Caps::ASSESS_WORKSHEETS, $capabilities, true ) ) {
		$projectId     = '01K00000000000000000000002';
		$repo          = new Project_Page_Test_Repository(
			array(
				'project_id' => $projectId,
				'worksheets' => array(),
			)
		);
		$reviewRequest = new AddonPageRequestV1(
			Addon_Manifest::CONSOLE_PROJECTS,
			41,
			array(),
			array(
				'project_id' => $projectId,
				'stage'      => 'review',
			),
			'ko_KR',
			'role-review'
		);
		$page          = ( new Assessment_Project_Page_Handler( $limited, $repo ) )->handle( $reviewRequest );
		$check( 200 === $page->status() && ! str_contains( $page->body(), 'data-current-checks' ) && 0 === $repo->check_reads, 'Design-only role must never query or serialize evaluation metadata' );
	}
	$check( 0 === $xp->query( '//select' )->length && $xp->query( '//span[@aria-disabled="true" and not(@href)]' )->length === 8 - count( $stages ), 'One set of visible controls enforces permissions at every width' );
	if ( ! in_array( Caps::MANAGE_WORKSHEETS, $capabilities, true ) ) {
		$projectRequest = new AddonPageRequestV1( Addon_Manifest::CONSOLE_PROJECTS, 41, array(), array(), 'ko_KR', 'workspace-navigation' );
		$response       = ( new Assessment_Project_Page_Handler( $limited ) )->handle( $projectRequest );
		$check( $response->status() === ( count( $links ) > 1 ? 200 : 403 ), 'Authorized operators must reach their visible workspaces from the landing page' );
	}
}
echo "Workspace navigation passed: eight permission profiles, visible entry points, disabled steps, mobile parity.\n";
