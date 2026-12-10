<?php
/**
 * Synthetic-only text and image evaluation transport regression.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OJAI\Dashboard\Platform\Addon_Runtime_Bridge;
use OJAI\Dashboard\Platform\Evaluation_Images;
use OJAI\Dashboard\Platform\Evaluation_Image_Failure;
use OJAI\Dashboard\Security\Policy;
use OJAI\Dashboard\Storage\Infrastructure\Local_Private_File_Store;
use OJAI\Dashboard\Storage\Port\Evaluation_Image_Metadata_Port_Interface;
use OJAI\Dashboard\Storage\Port\Worksheet_Asset_Lifecycle_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Domain as Score;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\Platform_Submission_Evaluation_Execution;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Evaluation_Source_Port_Interface;
use OJAI\Dashboard\Worksheet\Authoring\Domain as Document;
use OJAI\Dashboard\Worksheet\Evaluation\Domain as Quality;
use OJAI\Dashboard\Worksheet\Evaluation\Infrastructure\Platform_Worksheet_Evaluation_Execution;
use OJAI\Dashboard\Worksheet\Evaluation\Port\Worksheet_Evaluation_Source_Port_Interface;

require __DIR__ . '/submission-assessment-input-g4-imp-01-s02.php';
define( 'OJ_AI_WEB_ROOT', ABSPATH );
$loader = require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
$loader->addPsr4( 'CodingPanda\\OjPlatform\\AddonApi\\V1\\', dirname( __DIR__, 3 ) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1' );
$loader->addPsr4( 'CodingPanda\\OjPlatform\\', dirname( __DIR__, 3 ) . '/oj-integration-rebuild/oj-platform/src' );

/** Role checks must receive the queued teacher, not a worker session identity. */
final class Evaluation_Images_Policy implements Policy\Port\Access_Policy_Port_Interface {
	/**
	 * Number of current-policy reads.
	 *
	 * @var int
	 */
	public int $calls = 0;
	/**
	 * First denied read.
	 *
	 * @var int
	 */
	public int $deny_at = PHP_INT_MAX;
	/**
	 * Expected owned revision.
	 *
	 * @var string
	 */
	public string $revision;

	/**
	 * Authorize synthetic source scope.
	 *
	 * @param Policy\Access_Policy_Request $request Queued actor and scope.
	 */
	public function authorize( Policy\Access_Policy_Request $request ): Policy\Access_Policy_Decision {
		++$this->calls;
		g4_s02_same( 7, $request->actor_user_id(), 'Image authorization must use the queued actor.' );
		if ( $this->calls >= $this->deny_at ) {
			return Policy\Access_Policy_Decision::denied( 403, 'test_access_revoked', $request->correlation_id() );
		}
		$student = 'submission.evaluation.execute' === $request->action_key();
		return Policy\Access_Policy_Decision::allowed( $request->correlation_id(), null, Policy\Object_Authorization_Result::allowed( $student ? '4' : $this->revision, $student ? 'submitted' : 'draft', $student ? 'context_staff' : 'owner' ) );
	}
}

/** Fixture metadata supplies no real files or student information. */
final class Evaluation_Images_Metadata implements Evaluation_Image_Metadata_Port_Interface, Worksheet_Asset_Lifecycle_Port_Interface {
	/**
	 * Fixture asset rows.
	 *
	 * @var array
	 */
	public array $assets = array();
	/**
	 * Fixture answer rows.
	 *
	 * @var array
	 */
	public array $answers = array();
	/**
	 * Fixture worksheet owner.
	 *
	 * @var string
	 */
	public string $owner;
	/**
	 * Requested scopes.
	 *
	 * @var array
	 */
	public array $scopes = array();

	/**
	 * Read exact fixture publication ownership.
	 *
	 * @param string $publication_id Publication ID.
	 * @param string $hash Publication hash.
	 */
	public function worksheet_owner( string $publication_id, string $hash ): ?string {
		$this->scopes[] = array( $publication_id, $hash );
		return $this->owner;
	}

	/**
	 * Read one fixture attachment in the exact official scope.
	 *
	 * @param string $submission_id Submission ID.
	 * @param string $revision_id Revision ID.
	 * @param string $attachment_id Attachment ID.
	 */
	public function attachment( string $submission_id, string $revision_id, string $attachment_id ): ?array {
		$this->scopes[] = array( $submission_id, $revision_id, $attachment_id );
		return $this->answers[ $attachment_id ] ?? null;
	}

	/**
	 * Read one fixture worksheet asset.
	 *
	 * @param string $asset_id Asset ID.
	 */
	public function find_by_public_id( string $asset_id ): ?array {
		return $this->assets[ $asset_id ] ?? null;
	}

	/**
	 * This test must never mutate an attachment.
	 *
	 * @param int    $actor_user_id Actor ID.
	 * @param string $worksheet_id Worksheet ID.
	 * @param string $asset_id Asset ID.
	 * @param string $purged_at_utc Purge time.
	 * @throws LogicException A forbidden mutation was attempted.
	 */
	public function mark_quarantined_purged( int $actor_user_id, string $worksheet_id, string $asset_id, string $purged_at_utc ): bool {
		throw new LogicException( 'Image transport must not purge data.' );
	}
}

/** Recording gateway cannot reach any model or network endpoint. */
final class Evaluation_Images_Gateway implements Api\AddonAiTaskGatewayV1 {
	/**
	 * Synthetic provider response variation.
	 *
	 * @var Closure|null
	 */
	public ?Closure $transform = null;
	/**
	 * Simulate an in-flight revocation without any external connection.
	 *
	 * @var Closure|null
	 */
	public ?Closure $after_execute = null;
	/**
	 * Recorded public requests.
	 *
	 * @var array
	 */
	public array $requests = array();

	/**
	 * Return a synthetic route.
	 *
	 * @param string $task_key Public task key.
	 */
	public function canRoute( string $task_key ): Api\AddonAiTaskRouteDecisionV1 {
		return new Api\AddonAiTaskRouteDecisionV1( true, '', 'r1', 'images:test-route' );
	}

	/**
	 * Return a synthetic snapshot.
	 *
	 * @param string $task_key Public task key.
	 */
	public function snapshot( string $task_key ): Api\AddonAiTaskRoutingSnapshotV1 {
		return new Api\AddonAiTaskRoutingSnapshotV1( true, $task_key, 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1', null );
	}

	/**
	 * Record only, with no persistence, score approval or publication.
	 *
	 * @param Api\AddonAiTaskRequestV1 $request Synthetic public request.
	 */
	public function execute( Api\AddonAiTaskRequestV1 $request ): Api\AddonAiTaskResultV1 {
		$this->requests[] = $request;
		if ( null !== $this->after_execute ) {
			( $this->after_execute )();
		}
		$output = array( 'synthetic' => true );
		if ( array() !== $request->images() ) {
			$rows   = array_map(
				static function ( array $image ): array {
					unset( $image['data'], $image['mime'] );
					return array_merge(
						$image,
						array(
							'readable'    => true,
							'status'      => 'readable',
							'observation' => 'Synthetic image inspected.',
						)
					);
				},
				$request->images()
			);
			$output = array(
				'evaluation'        => $output,
				'image_assessments' => $rows,
			);
		}
		if ( null !== $this->transform ) {
			$output = ( $this->transform )( $output );
		}
		return new Api\AddonAiTaskResultV1( true, $output, $this->snapshot( $request->taskKey() ), 'images:test-request', null );
	}
}

// Install a recording public gateway without booting WordPress or querying real data.
$gateway = new Evaluation_Images_Gateway();
$runtime = new Addon_Runtime_Bridge();
$context = new class() implements Api\AddonContextGatewayV1 {
	/**
	 * Reject unrelated context operations.
	 *
	 * @param Api\AddonTeachingContextQueryV1 $query Context query.
	 * @throws LogicException An unrelated API was called.
	 */
	public function listTeachingContexts( Api\AddonTeachingContextQueryV1 $query ): Api\AddonContextPageV1 {
		throw new LogicException( 'Unexpected context call.' );
	}
	/**
	 * Reject unrelated context operations.
	 *
	 * @param Api\AddonContextAccessRequestV1 $request Context query.
	 * @throws LogicException An unrelated API was called.
	 */
	public function authorize( Api\AddonContextAccessRequestV1 $request ): Api\AddonContextAccessDecisionV1 {
		throw new LogicException( 'Unexpected context call.' );
	}
	/**
	 * Reject unrelated context operations.
	 *
	 * @param Api\AddonContextSnapshotRequestV1 $request Context query.
	 * @throws LogicException An unrelated API was called.
	 */
	public function snapshot( Api\AddonContextSnapshotRequestV1 $request ): Api\AddonContextSnapshotResultV1 {
		throw new LogicException( 'Unexpected context call.' );
	}
};
foreach ( array(
	'state'    => 'ready',
	'contexts' => $context,
	'ai_tasks' => $gateway,
	'snapshot' => ( new ReflectionClass( Api\AddonRuntimeSnapshotV1::class ) )->newInstanceWithoutConstructor(),
) as $field => $value ) {
	( new ReflectionProperty( $runtime, $field ) )->setValue( $runtime, $value );
}

$root = sys_get_temp_dir() . '/oj-ai-evaluation-images-' . bin2hex( random_bytes( 5 ) );
mkdir( $root, 0700, true );
$canvas = imagecreatetruecolor( 3, 2 );
imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 30, 120, 160 ) );
imagepng( $canvas, $root . '/synthetic.png' );
unset( $canvas );
$png   = file_get_contents( $root . '/synthetic.png' );
$hash  = hash( 'sha256', $png );
$files = new Local_Private_File_Store( $root );
$files->put_quarantined( $root . '/synthetic.png', 'images/synthetic.png', $hash );
$metadata                      = new Evaluation_Images_Metadata();
$metadata->owner               = g4_s02_id( 100 );
$asset_id                      = g4_s02_id( 101 );
$base                          = array(
	'public_id'          => $asset_id,
	'owner_type'         => 'worksheet',
	'owner_public_id'    => $metadata->owner,
	'purpose'            => 'worksheet_asset',
	'storage_key'        => 'images/synthetic.png',
	'original_name'      => 'synthetic.png',
	'mime_type'          => 'image/png',
	'byte_size'          => strlen( $png ),
	'sha256'             => $hash,
	'state'              => 'ready',
	'scan_state'         => 'clean',
	'purged_at_utc'      => null,
	'expires_at_utc'     => null,
	'created_by_user_id' => 11,
);
$metadata->assets[ $asset_id ] = $base;
$policy                        = new Evaluation_Images_Policy();
$images                        = new Evaluation_Images( $files, $metadata, $policy, $metadata );

// Reuse the real legacy builder fixture, replacing only synthetic image identities and hashes.
$publication['student_document']['payload']['document_id']               = g4_s02_id( 102 );
$publication['student_document']['payload']['nodes'][3]['asset_id']      = $asset_id;
$publication['student_document']['payload_hash']                         = hash( 'sha256', $canonical->encode( $publication['student_document']['payload'] ) );
$publication['manifest']['profiles']['student_document']['payload_hash'] = $publication['student_document']['payload_hash'];
g4_s02_rehash_publication( $canonical, $publication );
g4_s02_rebind_official( $canonical, $integrity, $submission_id, $publication['publication_hash'], $official_revision );
foreach ( $artifacts as $index => &$artifact ) {
	$is_image = in_array( $index, array( 0, 3 ), true );
	if ( $is_image ) {
		$artifact['source_hash']                   = $hash;
		$artifact['representation']['source_hash'] = $hash;
		$artifact['representation_hash']           = hash( 'sha256', $canonical->encode( $artifact['representation'] ) );
	}
	$row                       = $base;
	$row['owner_type']         = 'submission';
	$row['owner_public_id']    = $submission_id;
	$row['purpose']            = 'submission_attachment';
	$row['mime_type']          = $is_image ? 'image/png' : 'application/json';
	$row['sha256']             = $artifact['source_hash'];
	$row['attachment_id']      = $artifact['attachment_id'];
	$row['response_key']       = $artifact['response_id'];
	$row['attachment_state']   = 'bound';
	$row['attachment_mime']    = $row['mime_type'];
	$row['attachment_size']    = $row['byte_size'];
	$row['attachment_hash']    = $row['sha256'];
	$row['attachment_creator'] = 11;
	$metadata->answers[ $artifact['attachment_id'] ] = $row;
}
unset( $artifact );
$input         = $builder->build( $evaluation_ref, $submission_id, $revision_id, $official_revision, $publication, $configuration, $artifacts );
$source        = new Score\Submission_Evaluation_Source( $submission_id, 4, 'submitted', 'group', '7', 'rev1', $official_revision, $publication, $configuration, $artifacts );
$sources       = new class( $source ) implements Submission_Evaluation_Source_Port_Interface {
	/**
	 * Retain only fixture data.
	 *
	 * @param Score\Submission_Evaluation_Source $source Synthetic official source.
	 */
	public function __construct( public Score\Submission_Evaluation_Source $source ) {}
	/**
	 * Return the exact synthetic official revision.
	 *
	 * @param string $submission_id Submission ID.
	 * @param string $official_revision_id Official revision ID.
	 * @param bool   $manual Manual scoring flag.
	 */
	public function find_official( string $submission_id, string $official_revision_id, bool $manual = false ): ?Score\Submission_Evaluation_Source {
		return $this->source;
	}
};
$item          = new Score\Submission_Evaluation_Work_Item(
	1,
	2,
	g4_s02_id( 103 ),
	g4_s02_id( 104 ),
	7,
	$submission_id,
	4,
	$revision_id,
	$source->source_hash(),
	'submitted',
	$publication_id,
	$source->publication_hash(),
	'group',
	'7',
	'rev1',
	'student_submission_assessment.v1',
	$input->gateway_input_hash(),
	'images:submission:1',
	$input->gateway_input(),
	new Score\Submission_Evaluation_Routing_Snapshot( 'addon.oj_ai_dashboard.student_submission_assessment', 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1' ),
	'11111111-1111-1111-1111-111111111111',
	2,
	1,
	1,
	'running',
	'2026-12-10 00:00:00'
);
$consent_store = (object) array( 'value' => Score\Submission_External_Ai_Consent_Record::approve( $item->planned_routing(), 7, '2026-12-10 00:00:00', $canonical )->to_array() );
$image_consent = new OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_Evaluation_Execution_Consent( $canonical, static fn () => $consent_store->value );
$execution     = new Platform_Submission_Evaluation_Execution( $runtime, $sources, $builder, $images, $image_consent->allows_images( ... ) );
$result        = $execution->execute( $item );
g4_s02_assert( $result->is_successful(), 'Mixed submission transport failed: ' . $result->error_code() );
$request   = $gateway->requests[0];
$transport = $request->input();
$transport['operation_payload']['output_contract'] = $input->gateway_input()['operation_payload']['output_contract'];
unset( $transport['operation_payload']['image_review_contract'] );
g4_s02_same( $input->gateway_input(), $transport, 'Only the transport output wrapper may change; frozen text and rubric stay unchanged.' );
g4_s02_same( array( 'problem', 'answer', 'answer' ), array_column( $request->images(), 'purpose' ), 'Problem and answer bytes must retain separate purposes.' );
g4_s02_same( array( 0, 1, 2 ), array_column( $request->images(), 'position' ), 'Mixed image order must be stable and contiguous.' );
g4_s02_same( $attachment_ids[0], $request->images()[1]['attachment_id'], 'Image ID must map to the actual official attachment.' );
g4_s02_same( $response_ids[7], $request->images()[1]['question_id'], 'Image must map to its answer question.' );
g4_s02_same( $png, base64_decode( $request->images()[1]['data'], true ), 'Transport must include actual original bytes, not OCR or a URL.' );
g4_s02_same( $hash, $request->images()[1]['sha256'], 'Transport must bind original SHA-256.' );
g4_s02_same( 'images:submission:1', $request->idempotencyKey(), 'Transport must preserve run idempotency.' );
g4_s02_same( 7, $request->actorUserId(), 'Gateway actor must be the queued teacher.' );

// The same real adapter must refuse partial requests before the recording gateway is called.
$checks = 10;

// Identity sorting in the builder must not replace a student's image/page order.
$order_publication = $publication;
$order_publication['response_schema']['payload']['items'][7]['constraints']['max_files'] = 2;
$order_publication['response_schema']['payload_hash']                                    = hash( 'sha256', $canonical->encode( $order_publication['response_schema']['payload'] ) );
$order_publication['manifest']['profiles']['response_schema']['payload_hash']            = $order_publication['response_schema']['payload_hash'];
g4_s02_rehash_publication( $canonical, $order_publication );
$second_image_id                  = g4_s02_id( 1100 );
$order_artifacts                  = $artifacts;
$second_artifact                  = $artifacts[0];
$second_artifact['attachment_id'] = $second_image_id;
$order_artifacts[]                = $second_artifact;
$order_revision                   = $official_revision;
$order_revision['response']['answers'][ $response_ids[7] ] = array( $second_image_id, $attachment_ids[0] );
$order_set = array_column( $order_artifacts, 'attachment_id' );
sort( $order_set, SORT_STRING );
$order_revision['attachment_set_hash'] = hash( 'sha256', $canonical->encode( $order_set ) );
g4_s02_rebind_official( $canonical, $integrity, $submission_id, $order_publication['publication_hash'], $order_revision );
$order_input  = $builder->build( $evaluation_ref, $submission_id, $revision_id, $order_revision, $order_publication, $configuration, $order_artifacts );
$order_source = new Score\Submission_Evaluation_Source( $submission_id, 4, 'submitted', 'group', '7', 'rev1', $order_revision, $order_publication, $configuration, $order_artifacts );
$order_item   = clone $item;
foreach ( array(
	'source_hash'      => $order_source->source_hash(),
	'publication_hash' => $order_source->publication_hash(),
	'input'            => $order_input->gateway_input(),
	'input_digest'     => $order_input->gateway_input_hash(),
) as $field => $value ) {
	( new ReflectionProperty( $order_item, $field ) )->setValue( $order_item, $value );
}
$metadata->answers[ $second_image_id ] = array_replace( $metadata->answers[ $attachment_ids[0] ], array( 'attachment_id' => $second_image_id ) );
$sources->source                       = $order_source;
$order_result                          = $execution->execute( $order_item );
g4_s02_assert( $order_result->is_successful(), 'The two-image reversed UUID fixture must remain valid.' );
$order_request  = $gateway->requests[ count( $gateway->requests ) - 1 ];
$expected_order = array( $asset_id, $second_image_id, $attachment_ids[0], $attachment_ids[3] );
g4_s02_same( $expected_order, array_column( $order_request->images(), 'attachment_id' ), 'Transport must respect answer page order, then the drawing preview response.' );
g4_s02_same( array( 0, 1, 2, 3 ), array_column( $order_request->images(), 'position' ), 'Page positions must follow the actual transmitted sequence.' );
g4_s02_same( $expected_order, array_column( $order_result->image_review()->metadata()['image_assessments'], 'attachment_id' ), 'Audit observations must use the same student page order.' );
g4_s02_same( $official_revision, $source->official_revision(), 'Order repair must not rewrite the official source.' );
$sources->source = $source;
$ordered_refs    = new ReflectionMethod( $images, 'ordered_references' );
foreach ( array( 'missing', 'duplicate', 'unknown', 'question', 'hash' ) as $case ) {
	$bad_payload = $order_input->gateway_input()['operation_payload'];
	switch ( $case ) {
		case 'missing':
			array_pop( $bad_payload['responses'][7]['answer']['artifacts'] );
			break;
		case 'duplicate':
			$bad_payload['responses'][7]['answer']['artifacts'][1] = $bad_payload['responses'][7]['answer']['artifacts'][0];
			break;
		case 'unknown':
			$bad_payload['responses'][7]['answer']['artifacts'][0] = 'AR_UNKNOWN';
			break;
		case 'question':
			$bad_payload['responses'][7]['response_id'] = $response_ids[0];
			break;
		case 'hash':
			$bad_payload['artifacts'][0]['source_hash'] = str_repeat( '0', 64 );
			break;
	}
	try {
		$ordered_refs->invoke( $images, $bad_payload, $order_input->artifact_references() );
		throw new RuntimeException( 'Unbound page-order references must fail: ' . $case );
	} catch ( Evaluation_Image_Failure $failure ) {
		g4_s02_same( 'image_input_invalid', $failure->reason(), 'Page-order membership must be exact.' );
	}
}
$checks += 10;
foreach ( array(
	'missing'      => static function () use ( $metadata, $asset_id ): void {
		unset( $metadata->assets[ $asset_id ] ); },
	'oversized'    => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['byte_size'] = Evaluation_Images::MAXIMUM_BYTES + 1; },
	'quarantined'  => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['scan_state'] = 'pending'; },
	'wrong-owner'  => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['owner_public_id'] = g4_s02_id( 999 ); },
	'wrong-mime'   => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['mime_type'] = 'image/jpeg'; },
	'wrong-size'   => static function () use ( $metadata, $asset_id ): void {
		++$metadata->assets[ $asset_id ]['byte_size']; },
	'corrupt-hash' => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['sha256'] = str_repeat( 'c', 64 ); },
	'expired'      => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['expires_at_utc'] = '2000-01-01 00:00:00'; },
	'purged'       => static function () use ( $metadata, $asset_id ): void {
		$metadata->assets[ $asset_id ]['purged_at_utc'] = '2026-12-01 00:00:00'; },
) as $case => $mutate ) {
	$metadata->assets[ $asset_id ] = $base;
	$before                        = count( $gateway->requests );
	$mutate();
	$failed = $execution->execute( $item );
	g4_s02_assert( ! $failed->is_successful() && ! $failed->retryable() && array() === $failed->output(), 'Invalid image must not become a text-only score: ' . $case );
	g4_s02_same( $before, count( $gateway->requests ), 'Invalid image reached the gateway: ' . $case );
	$checks += 2;
}
$metadata->assets[ $asset_id ] = $base;
$answer_id                     = $attachment_ids[0];
$answer_row                    = $metadata->answers[ $answer_id ];
foreach ( array(
	'response_key'       => g4_s02_id( 900 ),
	'owner_public_id'    => g4_s02_id( 901 ),
	'attachment_state'   => 'quarantined',
	'attachment_creator' => 12,
	'attachment_hash'    => str_repeat( '0', 64 ),
	'scan_state'         => 'pending',
) as $field => $value ) {
	$metadata->answers[ $answer_id ] = array_replace( $answer_row, array( $field => $value ) );
	$before                          = count( $gateway->requests );
	$failed                          = $execution->execute( $item );
	g4_s02_assert( ! $failed->is_successful() && array() === $failed->output(), 'An invalid answer image must not become a grade: ' . $field );
	g4_s02_same( $before, count( $gateway->requests ), 'An invalid answer reached the provider: ' . $field );
	$checks += 2;
}
$metadata->answers[ $answer_id ] = $answer_row;
$policy->deny_at                 = $policy->calls + 2;
$before                          = count( $gateway->requests );
g4_s02_same( 'context_denied', $execution->execute( $item )->error_code(), 'Revocation after private reads must stop transport.' );
g4_s02_same( $before, count( $gateway->requests ), 'Post-read revoked access must not reach the gateway.' );
$policy->deny_at = PHP_INT_MAX;

// Worksheet self-review uses the same exact private bytes and queued media hashes.
$document              = array(
	'document_id' => g4_s02_id( 105 ),
	'nodes'       => array(
		array(
			'type'     => 'img',
			'node_id'  => g4_s02_id( 106 ),
			'asset_id' => $asset_id,
			'children' => array( array( 'text' => '' ) ),
		),
	),
);
$json                  = $canonical->encode( $document );
$doc                   = new Document\Canonical_Worksheet_Document( $document, $json, hash( 'sha256', $json ), '{}', hash( 'sha256', '{}' ), array(), array(), array() );
$projection            = new Document\Worksheet_Revision_Projection( array(), array(), array(), array(), '{}', hash( 'sha256', '{}' ), array() );
$worksheet_revision    = g4_s02_id( 107 );
$quality_source        = new Quality\Worksheet_Evaluation_Source(
	$metadata->owner,
	$worksheet_revision,
	'draft',
	$doc->document_hash(),
	$doc,
	$projection,
	array(
		array(
			'asset_id'  => $asset_id,
			'sha256'    => $hash,
			'mime_type' => 'image/png',
		),
	)
);
$quality_sources       = new class( $quality_source ) implements Worksheet_Evaluation_Source_Port_Interface {
	/**
	 * Retain a synthetic source only.
	 *
	 * @param Quality\Worksheet_Evaluation_Source $source Synthetic worksheet.
	 */
	public function __construct( public Quality\Worksheet_Evaluation_Source $source ) {}
	/**
	 * Resolve fixture ownership.
	 *
	 * @param int    $actor_user_id Queued teacher.
	 * @param string $revision_id Exact revision.
	 */
	public function find_owned( int $actor_user_id, string $revision_id ): ?Quality\Worksheet_Evaluation_Source {
		return $this->source; }
};
$quality_input         = array(
	'worksheet' => array(
		'payload' => array(
			'media' => array(
				array(
					'node_id'   => $document['nodes'][0]['node_id'],
					'role'      => 'primary',
					'kind'      => 'image',
					'sha256'    => $hash,
					'mime_type' => 'image/png',
				),
			),
		),
	),
);
$quality_item          = new Quality\Worksheet_Evaluation_Work_Item(
	1,
	2,
	g4_s02_id( 108 ),
	g4_s02_id( 109 ),
	7,
	$worksheet_revision,
	$doc->document_hash(),
	'draft',
	'worksheet_quality.v1',
	hash( 'sha256', $canonical->encode( $quality_input ) ),
	'images:worksheet:1',
	$quality_input,
	new Quality\Worksheet_Evaluation_Routing_Snapshot( 'addon.oj_ai_dashboard.worksheet_quality', 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1' ),
	'11111111-1111-1111-1111-111111111111',
	2,
	1,
	1,
	'running',
	'2026-12-10 00:00:00'
);
$policy->revision      = $worksheet_revision;
$quality_consent_store = (object) array( 'value' => Quality\External_Ai_Consent_Record::approve( $quality_item->planned_routing(), 7, '2026-12-10 00:00:00', $canonical )->to_array() );
$quality_image_consent = new OJAI\Dashboard\Worksheet\Evaluation\Infrastructure\WordPress_Worksheet_Evaluation_Execution_Consent( $canonical, static fn () => $quality_consent_store->value );
$quality_execution     = new Platform_Worksheet_Evaluation_Execution( $runtime, $quality_sources, $images, $quality_image_consent->allows_images( ... ) );
g4_s02_assert( $quality_execution->execute( $quality_item )->is_successful(), 'Worksheet self-review must carry original image bytes.' );
$last = $gateway->requests[ count( $gateway->requests ) - 1 ];
g4_s02_same( 'problem', $last->images()[0]['purpose'], 'Self-review must not label teacher material as an answer.' );
$transport = $last->input();
unset( $transport['image_review_contract'], $transport['output_contract'] );
g4_s02_same( $quality_input, $transport, 'Worksheet text contract must stay unchanged outside its transport wrapper.' );
$metadata->assets[ $asset_id ]['sha256'] = str_repeat( 'd', 64 );
g4_s02_assert( ! $quality_execution->execute( $quality_item )->is_successful(), 'Self-review must reject queued asset hash drift.' );
$checks += 6;

// New transport wiring is mandatory for image inputs; legacy text requests still work.
g4_s02_same( 'image_input_unavailable', ( new Platform_Submission_Evaluation_Execution( $runtime ) )->execute( $item )->error_code(), 'Legacy constructor must not silently omit images.' );
g4_s02_same( 'image_input_unavailable', ( new Platform_Worksheet_Evaluation_Execution( $runtime ) )->execute( $quality_item )->error_code(), 'Unwired worksheet image transport must fail closed.' );
$plain_item = new Quality\Worksheet_Evaluation_Work_Item(
	1,
	2,
	g4_s02_id( 108 ),
	g4_s02_id( 109 ),
	7,
	$worksheet_revision,
	$doc->document_hash(),
	'draft',
	'worksheet_quality.v1',
	hash( 'sha256', '{}' ),
	'images:legacy-text:1',
	array( 'text' => 'Synthetic text only.' ),
	new Quality\Worksheet_Evaluation_Routing_Snapshot( 'addon.oj_ai_dashboard.worksheet_quality', 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1' ),
	'11111111-1111-1111-1111-111111111111',
	2,
	1,
	1,
	'running',
	'2026-12-10 00:00:00'
);
g4_s02_assert( ( new Platform_Worksheet_Evaluation_Execution( $runtime ) )->execute( $plain_item )->is_successful(), 'Legacy text-only input must stay compatible.' );
$checks += 3;

// Exercise decoder and aggregate budgets using synthetic bytes, without a provider.
$append                        = new ReflectionMethod( $images, 'append' );
$limits                        = new ReflectionMethod( $images, 'limits' );
$problem_images                = new ReflectionMethod( $images, 'problem_images' );
$metadata->assets[ $asset_id ] = $base;
$repeated                      = $problem_images->invoke( $images, array_fill( 0, 5, $document['nodes'][0] ), $document['document_id'], $metadata->owner );
g4_s02_same( 1, count( $repeated ), 'Repeated references to one identical problem image must be sent once, not rejected as duplicate IDs.' );
++$checks;
$five_nodes = array();
for ( $index = 0; $index < 5; ++$index ) {
	$id                      = g4_s02_id( 200 + $index );
	$metadata->assets[ $id ] = array_replace( $base, array( 'public_id' => $id ) );
	$five_nodes[]            = array_replace( $document['nodes'][0], array( 'asset_id' => $id ) );
}
foreach ( array(
	'count' => static fn () => $problem_images->invoke( $images, $five_nodes, $document['document_id'], $metadata->owner ),
	'total' => static function () use ( $limits, $images ): void {
		$payload = array_fill( 0, 3, array( 'data' => str_repeat( 'A', 6291456 ) ) );
		$limits->invokeArgs( $images, array( &$payload ) );
	},
) as $case => $call ) {
	try {
		$call();
		throw new RuntimeException( 'Payload budget was not enforced: ' . $case );
	} catch ( Evaluation_Image_Failure $failure ) {
		g4_s02_same( 'image_input_too_large', $failure->reason(), 'Image budget must have a stable nonretryable diagnostic.' );
	}
	++$checks;
}
$nested = $problem_images->invoke(
	$images,
	array(
		$five_nodes[0],
		array(
			'type'     => 'blockquote',
			'children' => array(
				$five_nodes[1],
				array(
					'type'     => 'p',
					'children' => array( $five_nodes[2] ),
				),
			),
		),
	),
	$document['document_id'],
	$metadata->owner
);
g4_s02_same( array( 0, 1, 2 ), array_column( $nested, 'position' ), 'Nested image lists must be globally renumbered after merging.' );
g4_s02_same( array_column( array_slice( $five_nodes, 0, 3 ), 'asset_id' ), array_column( $nested, 'attachment_id' ), 'Parent and nested image source order must not change.' );
$append->invokeArgs( $images, array( &$nested, $answer_row, $response_ids[7], $answer_id, 'answer' ) );
g4_s02_same( array( 0, 1, 2, 3 ), array_column( $nested, 'position' ), 'An answer following nested problem images must use the final whole-list length.' );
$ambiguous = array( $repeated[0], array_replace( $repeated[0], array( 'question_id' => g4_s02_id( 999 ) ) ) );
try {
	$limits->invokeArgs( $images, array( &$ambiguous ) );
	throw new RuntimeException( 'One attachment ID with two question owners must not be silently collapsed.' );
} catch ( Evaluation_Image_Failure $failure ) {
	g4_s02_same( 'image_input_invalid', $failure->reason(), 'Cross-question duplicate attachment policy must be explicit.' );
}
$checks += 4;

// Manager-compatible AI transmission budgets are stricter than the public SDK ceiling.
$raw_boundary = str_pad( $png, Evaluation_Images::MAXIMUM_BYTES, "\0" );
$raw_payload  = array(
	array_replace(
		$repeated[0],
		array(
			'attachment_id' => g4_s02_id( 1401 ),
			'data'          => base64_encode( $raw_boundary ),
		)
	),
	array_replace(
		$repeated[0],
		array(
			'attachment_id' => g4_s02_id( 1402 ),
			'data'          => base64_encode( $raw_boundary ),
		)
	),
);
$limits->invokeArgs( $images, array( &$raw_payload ) );
g4_s02_same( 2, count( $raw_payload ), 'Exactly 4MiB per image and 8MiB total must fit the transmission budget.' );
$raw_overflow = array();
for ( $index = 0; $index < 3; ++$index ) {
	$raw_overflow[] = array_replace(
		$repeated[0],
		array(
			'attachment_id' => g4_s02_id( 1500 + $index ),
			'data'          => base64_encode( str_pad( $png, 3145728, "\0" ) ),
		)
	);
}
try {
	$limits->invokeArgs( $images, array( &$raw_overflow ) );
	throw new RuntimeException( 'SDK-valid base64 total must not bypass the Manager 8MiB raw budget.' );
} catch ( Evaluation_Image_Failure $failure ) {
	g4_s02_same( 'image_input_too_large', $failure->reason(), 'Manager byte totals need a local, specific preflight error.' );
}
$geometry = static function ( int $width, int $height ) use ( $png ): string {
	$header = substr_replace( $png, pack( 'NN', $width, $height ), 16, 8 );
	return substr_replace( $header, pack( 'N', crc32( substr( $header, 12, 17 ) ) ), 29, 4 );
};
// Header-only budget fixtures never reach GD raster allocation or a provider.
$pixel_payload = array(
	array_replace(
		$repeated[0],
		array(
			'attachment_id' => g4_s02_id( 1601 ),
			'data'          => base64_encode( $geometry( 4000, 4000 ) ),
		)
	),
	array_replace(
		$repeated[0],
		array(
			'attachment_id' => g4_s02_id( 1602 ),
			'data'          => base64_encode( $geometry( 4000, 4000 ) ),
		)
	),
);
$limits->invokeArgs( $images, array( &$pixel_payload ) );
g4_s02_same( 2, count( $pixel_payload ), 'The header preflight must permit exactly 32M total pixels.' );
$pixel_payload[1]['data'] = base64_encode( $geometry( 4000, 4001 ) );
try {
	$limits->invokeArgs( $images, array( &$pixel_payload ) );
	throw new RuntimeException( 'Aggregate pixels above 32M must fail before inference.' );
} catch ( Evaluation_Image_Failure $failure ) {
	g4_s02_same( 'image_input_too_large', $failure->reason(), 'Manager aggregate pixel budget must be enforced locally.' );
}
$pixel_bytes = $geometry( 5000, 4001 );
file_put_contents( $root . '/pixel-budget.png', $pixel_bytes );
$files->put_quarantined( $root . '/pixel-budget.png', 'images/pixel-budget.png', hash( 'sha256', $pixel_bytes ) );
$pixel_row    = array_replace(
	$base,
	array(
		'storage_key' => 'images/pixel-budget.png',
		'sha256'      => hash( 'sha256', $pixel_bytes ),
		'byte_size'   => strlen( $pixel_bytes ),
	)
);
$pixel_images = array();
try {
	$append->invokeArgs( $images, array( &$pixel_images, $pixel_row, $document['document_id'], $asset_id, 'problem' ) );
	throw new RuntimeException( 'A single image above 20M pixels must fail before raster allocation.' );
} catch ( Evaluation_Image_Failure $failure ) {
	g4_s02_same( 'image_input_too_large', $failure->reason(), 'Oversized geometry must not be hidden as a generic provider failure.' );
}
unset( $raw_boundary, $raw_payload, $raw_overflow );
$checks += 5;
$broken  = substr( $png, 0, 41 );
file_put_contents( $root . '/broken.png', $broken );
$files->put_quarantined( $root . '/broken.png', 'images/broken.png', hash( 'sha256', $broken ) );
$broken_row = array_replace(
	$base,
	array(
		'storage_key' => 'images/broken.png',
		'sha256'      => hash( 'sha256', $broken ),
		'byte_size'   => strlen( $broken ),
	)
);
$empty      = array();
try {
	$append->invokeArgs( $images, array( &$empty, $broken_row, $document['document_id'], $asset_id, 'problem' ) );
	throw new RuntimeException( 'A truncated image with a matching checksum must not be accepted.' );
} catch ( Evaluation_Image_Failure $failure ) {
	g4_s02_same( 'image_input_invalid', $failure->reason(), 'A valid hash is not enough for a corrupt image.' );
}
++$checks;

// Native original-image representation must not require an invented OCR transcript.
$source_adapter  = ( new ReflectionClass( OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_Evaluation_Source::class ) )->newInstanceWithoutConstructor();
$native_db       = new class() {
	/**
	 * No fixture storage error.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Synthetic source rows.
	 *
	 * @var array
	 */
	public array $rows = array();
	/**
	 * Retain bound SQL for this source-only fixture.
	 *
	 * @param string $sql SQL template.
	 * @param mixed  ...$values Bound values.
	 */
	public function prepare( string $sql, mixed ...$values ): string {
		return $sql; }
	/**
	 * Return fixture metadata only.
	 *
	 * @param string $sql SQL template.
	 * @param string $format Row format.
	 */
	public function get_results( string $sql, string $format ): array {
		return $this->rows; }
	/**
	 * No derived text is read for original image transport.
	 *
	 * @param string $sql SQL template.
	 * @param string $format Row format.
	 * @throws LogicException A derived-text lookup was attempted.
	 */
	public function get_row( string $sql, string $format ): ?array {
		throw new LogicException( 'Unexpected derived-text lookup.' ); }
};
$native_db->rows = array(
	array(
		'public_id'              => $attachment_ids[0],
		'response_key'           => $response_ids[7],
		'state'                  => 'bound',
		'mime_type'              => 'image/png',
		'byte_size'              => strlen( $png ),
		'sha256'                 => $hash,
		'ai_representation_json' => null,
	),
);
foreach ( array(
	'responses' => $validator,
	'canonical' => $canonical,
	'database'  => $native_db,
) as $field => $value ) {
	( new ReflectionProperty( $source_adapter, $field ) )->setValue( $source_adapter, $value );
}
$native_revision                        = $official_revision;
$native_revision['response']['answers'] = array( $response_ids[7] => $official_revision['response']['answers'][ $response_ids[7] ] );
$native_artifacts                       = ( new ReflectionMethod( $source_adapter, 'artifacts' ) )->invoke( $source_adapter, $submission_id, $revision_id, $native_revision, $publication );
g4_s02_same( 'image-original@1', $native_artifacts[0]['representation']['extractor_contract'], 'Native images must retain explicit original-byte provenance.' );
g4_s02_same( null, $native_artifacts[0]['text'], 'Image transport must not fabricate extracted text or evidence.' );
g4_s02_same( $hash, $native_artifacts[0]['source_hash'], 'Native image projection must retain the real attachment hash.' );
$checks += 3;

// A valid old consent hash remains valid for text, not for newly introduced original bytes.
$full_consent                       = $consent_store->value;
$legacy_consent                     = $full_consent;
$legacy_consent['input_categories'] = Score\Submission_External_Ai_Consent_Record::LEGACY_DATA_CATEGORIES;
unset( $legacy_consent['consent_hash'] );
$legacy_consent['consent_hash'] = hash( 'sha256', $canonical->encode( $legacy_consent ) );
$consent_store->value           = $legacy_consent;
g4_s02_assert( $image_consent->allows( $item ), 'An existing text approval must remain effective for text.' );
g4_s02_assert( ! $image_consent->allows_images( $item ), 'A text-only approval must never authorize original image bytes.' );
$before = count( $gateway->requests );
g4_s02_same( 'external_processing_not_approved', $execution->execute( $item )->error_code(), 'Old approval must block mixed image transport.' );
g4_s02_same( $before, count( $gateway->requests ), 'Unapproved image bytes must not reach the public gateway.' );
$consent_store->value = null;
g4_s02_assert( ! $image_consent->allows_images( $item ), 'Revocation must block original images.' );
$consent_store->value = $full_consent;
g4_s02_assert( $image_consent->allows_images( $item ), 'Explicit original-image approval must enable transport.' );
$full_quality_consent               = $quality_consent_store->value;
$legacy_quality                     = $full_quality_consent;
$legacy_quality['input_categories'] = Quality\External_Ai_Consent_Record::LEGACY_DATA_CATEGORIES;
unset( $legacy_quality['consent_hash'] );
$legacy_quality['consent_hash'] = hash( 'sha256', $canonical->encode( $legacy_quality ) );
$quality_consent_store->value   = $legacy_quality;
g4_s02_assert( $quality_image_consent->allows( $quality_item ), 'Legacy worksheet text approval must stay valid.' );
g4_s02_assert( ! $quality_image_consent->allows_images( $quality_item ), 'Legacy worksheet approval must not include original images.' );
$metadata->assets[ $asset_id ] = $base;
g4_s02_same( 'external_processing_not_approved', $quality_execution->execute( $quality_item )->error_code(), 'Worksheet original images need explicit approval.' );
$quality_consent_store->value = $full_quality_consent;
$checks                      += 9;
$gateway->after_execute       = static function () use ( $consent_store, $legacy_consent ): void {
	$consent_store->value = $legacy_consent;
};
$inflight                     = $execution->execute( $item );
g4_s02_same( 'external_processing_not_approved', $inflight->error_code(), 'Downgrading image approval during inference must invalidate its result.' );
g4_s02_same( array(), $inflight->output(), 'An in-flight image-consent revocation must not become a score.' );
$gateway->after_execute = null;
$consent_store->value   = $full_consent;
$checks                += 2;

foreach ( array( array( $execution, $item ), array( $quality_execution, $quality_item ) ) as list( $adapter, $queued ) ) {
	$gateway->transform = static function ( array $output ): array {
		$output['evaluation']                          = null;
		$output['image_assessments'][0]['readable']    = false;
		$output['image_assessments'][0]['status']      = 'unreadable';
		$output['image_assessments'][0]['observation'] = 'The model cannot inspect this synthetic image.';
		return $output;
	};
	$failed             = $adapter->execute( $queued );
	g4_s02_same( 'image_unreadable', $failed->error_code(), 'Both real adapters must reject a model readability failure.' );
	g4_s02_assert( ! $failed->retryable() && array() === $failed->output() && null !== $failed->image_review(), 'Unreadable output is private failure metadata, not a zero grade.' );
	$gateway->transform = static function ( array $output ): array {
		$output['image_assessments'][0]['sha256'] = str_repeat( '0', 64 );
		return $output;
	};
	$failed             = $adapter->execute( $queued );
	g4_s02_same( 'image_output_invalid', $failed->error_code(), 'Tampered attachment echoes must fail before normalization.' );
	g4_s02_same( null, $failed->image_review(), 'Unvalidated observations must never be persisted.' );
	$checks += 4;
}
$gateway->transform = null;

// Runtime-created private fixtures are removed individually; no recursive deletion.
$files->delete( 'images/synthetic.png' );
$files->delete( 'images/broken.png' );
unlink( $root . '/broken.png' );
unlink( $root . '/synthetic.png' );
foreach ( glob( $root . '/images/*' ) as $file ) {
	unlink( $file ); }
rmdir( $root . '/images' );
foreach ( glob( $root . '/*' ) as $file ) {
	if ( is_file( $file ) ) {
		unlink( $file ); }
}
rmdir( $root );
fwrite( STDOUT, 'Evaluation image transport checks passed: ' . $checks . ". No real provider or student data used.\n" );
