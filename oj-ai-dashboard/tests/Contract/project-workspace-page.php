<?php
/**
 * Project workspace page.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use OJAI\Dashboard\Platform\Addon_Manifest;
use OJAI\Dashboard\Platform\Assessment_Project_Page_Handler;
use OJAI\Dashboard\Security\Addon_Capabilities;
use OJAI\Dashboard\Security\Policy\Access_Policy_Decision;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

$argv = array( __FILE__, 'projects' );
ob_start();
require dirname( __DIR__ ) . '/fixtures/render-workflow-page.php';
ob_end_clean();
$projectId   = '01K00000000000000000090001';
$worksheetId = '01HZY3M4N5P6Q7R8S9T0V1W2X3';
$repository  = new Project_Page_Test_Repository(
	array(
		'project_id'    => $projectId,
		'worksheets'    => array( array( 'worksheet_id' => $worksheetId ) ),
		'configuration' => array(
			'exception_scores' => array(
				'not_submitted' => '0',
				'long_absence'  => '6',
			),
		),
	)
);
$handler     = new Assessment_Project_Page_Handler( $policy, $repository );
$request     = static fn( array $query, int $actor = 41 ) => new AddonPageRequestV1( Addon_Manifest::CONSOLE_PROJECTS, $actor, array(), $query, 'ko_KR', 'project-page-contract' );
$check       = static function ( bool $passed, string $message ): void {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
};
foreach ( array( 'criteria', 'author', 'review', 'assignment', 'assessment', 'report', 'release' ) as $stage ) {
	$response = $handler->handle(
		$request(
			array(
				'project_id' => $projectId,
				'stage'      => $stage,
			)
		)
	);
	$body     = $response->body() ?? '';
	$check( 200 === ( $response->status() ), 'Stage failed: ' . $stage );
	$check( 'standard' === $response->layout(), 'Project must start at standard width: ' . $stage );
	$check( 1 === ( substr_count( $body, ' data-oj-ai-workflow ' ) ), 'Multiple tracks: ' . $stage );
	$check( ! str_contains( $body, 'data-workspace-navigation' ), 'Global work menus must not duplicate project steps: ' . $stage );
	$check( str_contains( $body, 'data-project-worksheet="' . $worksheetId . '"' ), 'Selected worksheet not resolved' );
	$check( ( 'assessment' === $stage ) === ( str_contains( $body, 'data-score-not-submitted="0"' ) && str_contains( $body, 'data-score-long-absence="6"' ) ), 'Latest project exception scores not scoped to grading' );
	if ( 'review' === $stage ) {
		$check( str_contains( $body, 'data-review-list="1"' ) && ! str_contains( $body, 'id="oj-ai-worksheet-authoring-app"' ), 'Review stage must list worksheets before loading an editor' );
		$detail = $handler->handle(
			$request(
				array(
					'project_id'   => $projectId,
					'stage'        => 'review',
					'worksheet_id' => $worksheetId,
					'review_view'  => 'result',
				)
			)
		);
		$check( 'standard' === $detail->layout() && str_contains( $detail->body(), 'id="oj-ai-worksheet-authoring-app"' ), 'Scoped worksheet review editor is missing' );
	}
	if ( 'author' === $stage ) {
		$check( str_contains( $body, 'data-author-list="1"' ) && ! str_contains( $body, 'id="oj-ai-worksheet-authoring-app"' ), 'Design must start at worksheet selection' );
		$detail = $handler->handle(
			$request(
				array(
					'project_id'   => $projectId,
					'stage'        => 'author',
					'worksheet_id' => $worksheetId,
				)
			)
		);
		$check( str_contains( $detail->body(), 'id="oj-ai-worksheet-authoring-app"' ) && str_contains( $detail->body(), 'data-role="basis-dialog"' ), 'Selected worksheet must open its real editor and criteria dialog' );
	}
	if ( in_array( $stage, array( 'assessment', 'report', 'release' ), true ) ) {
		$check( str_contains( $body, 'id="oj-ai-submission-review-app"' ), 'Submission stage missing' );
	}
}
$check(
	404 === ( $handler->handle(
		$request(
			array(
				'project_id' => $projectId,
				'stage'      => 'author',
			),
			42
		)
	)->status() ),
	'Another owner must be denied'
);
$check(
	404 === ( $handler->handle(
		$request(
			array(
				'project_id'   => $projectId,
				'stage'        => 'author',
				'worksheet_id' => '01K00000000000000000090002',
			)
		)
	)->status() ),
	'Unrelated worksheet must be denied'
);
$check( 422 === ( $handler->handle( $request( array( 'project_id' => array( $projectId ) ) ) )->status() ), 'Array project parameter must be denied' );
$check(
	422 === ( $handler->handle(
		$request(
			array(
				'project_id' => $projectId,
				'stage'      => array( 'author' ),
			)
		)
	)->status() ),
	'Array stage parameter must be denied'
);
$check(
	422 === ( $handler->handle(
		$request(
			array(
				'project_id' => $projectId,
				'stage'      => 'unknown',
			)
		)
	)->status() ),
	'Unknown stage must be denied'
);
foreach ( array(
	array( null, '평가 정보를 확인할 수 없습니다.' ),
	array( new Project_Page_Test_Repository( array(), read_failure: new RuntimeException( 'Private storage detail' ) ), '평가 정보를 불러오지 못했습니다.' ),
) as list( $store, $public_message ) ) {
	$response = ( new Assessment_Project_Page_Handler( $policy, $store ) )->handle( $request( array( 'project_id' => $projectId ) ) );
	$check( 'unavailable' === $response->kind() && 503 === $response->status() && 'addon_runtime_unavailable' === $response->code(), 'Storage failure must return a supported 503 response' );
	$check( $public_message === $response->message() && null === $response->body(), 'Storage details must stay out of the response' );
}
echo "Project workspace page contract passed: seven stages, actor/worksheet isolation, malformed parameters and both storage failure responses.\n";
