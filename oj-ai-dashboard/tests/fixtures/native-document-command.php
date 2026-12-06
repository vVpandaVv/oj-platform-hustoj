<?php
/**
 * CLI-only browser bridge to real native source SQL and shared document service.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 2 );
}
$input        = json_decode( stream_get_contents( STDIN ), true, 64, JSON_THROW_ON_ERROR );
$root         = dirname( __DIR__, 3 );
$store_path   = realpath( dirname( $input['store'] ) );
$allowed_root = realpath( $root . '/_notes/tmp' );
if ( ! $store_path || ! $allowed_root || ! str_starts_with( $store_path . DIRECTORY_SEPARATOR, $allowed_root . DIRECTORY_SEPARATOR ) || ! is_file( $store_path . '/.native-document-ui' ) ) {
	exit( 2 );
}
ob_start();
require dirname( __DIR__ ) . '/integration/assessment-workflow-source.php';
ob_end_clean();
$native_query->detail['reviews'][0]['official_score'] = '7.5000';
$handle = fopen( $input['store'], 'c+b' );
flock( $handle, LOCK_EX );
$stored     = stream_get_contents( $handle );
$ui_store   = $stored ? unserialize( $stored, array( 'allowed_classes' => array( Native_Workflow_Memory::class ) ) ) : new Native_Workflow_Memory();
$ui_service = new \CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService( $ui_store, $registry, new Native_Workflow_Ai() );
try {
	$command = $input['command'];
	if ( ! empty( $input['reportOnly'] ) ) {
		$policy->caps = array( \OJAI\Dashboard\Security\Addon_Capabilities::VIEW_WORKSPACE, \OJAI\Dashboard\Security\Addon_Capabilities::VIEW_REPORTS ); }
	$actor                     = $input['actor'] ?? 42;
	$GLOBALS['workflow_actor'] = $actor;
	if ( 'scope.list' === $command['action'] ) {
		$result = $loader->scopes( $actor, $command['scope'] );
	} elseif ( 'ai.routing' === $command['action'] ) {
		$result = array(
			'destinations' => array(
				array(
					'approved'    => true,
					'consent'     => array( 'consent_hash' => str_repeat( 'a', 64 ) ),
					'destination' => array(
						'task_key'            => $command['task'],
						'provider_key'        => 'fixture',
						'model_key'           => 'no-network-model',
						'profile_fingerprint' => str_repeat( 'a', 64 ),
						'profile_key'         => 'fixture',
						'routing_revision'    => 1,
						'role'                => 'primary',
					),
				),
			),
		);
	} elseif ( 'read' === $command['action'] ) {
		$result = $ui_service->read( $actor, $command['context'] );
	} elseif ( in_array( $command['action'], array( 'report.read', 'report.pdf' ), true ) ) {
		$result = $ui_service->reportSnapshot( $actor, $command['context'] + array_filter( array( 'reportRevision' => $command['reportRevision'] ?? null ), static fn ( $v ): bool => null !== $v ), $command['version'] );
		if ( 'report.pdf' === $command['action'] ) {
			require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
			if ( ! defined( 'OJ_AI_DASHBOARD_DIR' ) ) {
				define( 'OJ_AI_DASHBOARD_DIR', dirname( __DIR__, 2 ) );
			}
			$pdf    = ( new \OJAI\Dashboard\Reporting\WorksheetPdf\Infrastructure\Dompdf_Html_To_Pdf_Renderer() )->render( \OJAI\Dashboard\Platform\Assessment_Report_Html::render( $result ) );
			$result = array(
				'base64'   => base64_encode( $pdf->bytes() ),
				'filename' => 'native-student-report.pdf',
			);
		}
	} else {
		$result = $ui_service->execute( $actor, $command );
	}
	$output = array(
		'status' => 200,
		'data'   => $result,
	);
} catch ( Throwable $error ) {
	$output = array(
		'status'  => in_array( $error->getCode(), array( 403, 404, 409 ), true ) ? $error->getCode() : 422,
		'message' => $error->getMessage(),
	);
}
rewind( $handle );
ftruncate( $handle, 0 );
fwrite( $handle, serialize( $ui_store ) );
flock( $handle, LOCK_UN );
fclose( $handle );
echo json_encode( $output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
