<?php
/**
 * Synthetic image response, worker, audit SQL and unchanged grade contracts.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use OJAI\Dashboard\Platform\Evaluation_Image_Review;
use OJAI\Dashboard\Platform\Evaluation_Image_Failure;
use OJAI\Dashboard\Submission\Assessment\Domain as Score;
use OJAI\Dashboard\Worksheet\Evaluation\Domain as Quality;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;

ob_start();
require __DIR__ . '/submission-evaluation-worker-g4-imp-02-s02.php';
require __DIR__ . '/worksheet-evaluation-worker-s04.php';
ob_end_clean();
$loader = require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
$loader->addPsr4( 'CodingPanda\\OjPlatform\\Modules\\', dirname( __DIR__, 3 ) . '/oj-integration-rebuild/oj-platform/modules' );
$canonical       = new Canonical_Json();
$score_fixture   = g4_s02_fixture( $canonical );
$quality_fixture = eval_s04_fixture( $canonical );
$score_output    = $score_fixture['output'];
$quality_output  = eval_s04_output( $quality_fixture );
$score_route     = new Score\Submission_Evaluation_Routing_Snapshot( OJAI\Dashboard\Platform\Addon_Manifest::TASK_STUDENT_ASSESSMENT, 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1' );
$quality_route   = new Quality\Worksheet_Evaluation_Routing_Snapshot( OJAI\Dashboard\Platform\Addon_Manifest::TASK_WORKSHEET_QUALITY, 'ollama', 'synthetic-vision', str_repeat( 'f', 64 ), 'r1' );
$canvas          = imagecreatetruecolor( 3, 2 );
ob_start();
imagepng( $canvas );
$png = ob_get_clean();
unset( $canvas );
$images = array();
foreach ( array( 'problem', 'answer' ) as $position => $purpose ) {
	$images[] = array(
		'mime'          => 'image/png',
		'data'          => base64_encode( $png ),
		'attachment_id' => g4_s02_id(),
		'question_id'   => $score_fixture['response_id'],
		'purpose'       => $purpose,
		'position'      => $position,
		'sha256'        => hash( 'sha256', $png ),
	);
}
$assessments = array_map(
	static function ( array $image ): array {
		unset( $image['mime'], $image['data'] );
		return array_merge(
			$image,
			array(
				'readable'    => true,
				'status'      => 'readable',
				'observation' => 'Synthetic plotted points are visible.',
			)
		);
	},
	$images
);
$wrapper     = array(
	'evaluation'        => $score_output,
	'image_assessments' => $assessments,
);
$review      = Evaluation_Image_Review::parse( $wrapper, $images );
$checks      = 0;

/**
 * Count deterministic assertions.
 *
 * @param bool   $condition Predicate.
 * @param string $message Context.
 * @throws RuntimeException An assertion failed.
 */
function image_review_check( bool $condition, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

image_review_check( $review->readable() && $review->evaluation() === $score_output, 'The existing evaluation payload must remain exact.' );
$transport = Evaluation_Image_Review::input( $score_fixture['input'], $images );
$schema    = CodingPanda\OjPlatform\Modules\Settings\Domain\AiStructuredOutput::fromInput( $transport );
image_review_check( isset( $schema['$defs']['item'] ) && ! isset( $schema['properties']['evaluation']['anyOf'][0]['$defs'] ), 'Submission $defs must remain at the wrapper root.' );
image_review_check( $score_fixture['input']['operation_payload']['output_contract'] === $transport['operation_payload']['output_contract']['evaluation_contract'], 'The old evaluation contract must be preserved inside the wrapper contract, not left at its root.' );
$legacy_directions = $score_fixture['input'];
$legacy_directions['operation_payload']['output_contract']['required_keys'] = array( 'items', 'summary' );
$legacy_directions['operation_payload']['output_contract']['format']        = 'legacy-evaluation-only';
$wrapped_directions = Evaluation_Image_Review::input( $legacy_directions, $images );
image_review_check( array( 'evaluation', 'image_assessments' ) === $wrapped_directions['operation_payload']['output_contract']['required_keys'] && ! isset( $wrapped_directions['operation_payload']['output_contract']['format'] ), 'Legacy root requirements must not conflict with wrapper root keys.' );
$quality_transport = Evaluation_Image_Review::input( $quality_fixture['input'], $images );
image_review_check( null !== CodingPanda\OjPlatform\Modules\Settings\Domain\AiStructuredOutput::fromInput( $quality_transport ), 'The worksheet wrapper must pass the real core schema guard.' );
image_review_check( 'model_self_report' === $review->metadata()['readability_basis'], 'Readability must not claim physical quality verification.' );
foreach ( array( 'missing', 'extra', 'duplicate', 'order', 'question', 'hash', 'position', 'purpose', 'status', 'readable', 'unknown', 'blank', 'oversize', 'null_evaluation' ) as $case ) {
	$bad = $wrapper;
	switch ( $case ) {
		case 'missing':
			array_pop( $bad['image_assessments'] );
			break;
		case 'extra':
			$bad['image_assessments'][] = $assessments[0];
			break;
		case 'duplicate':
			$bad['image_assessments'][1] = $assessments[0];
			break;
		case 'order':
			$bad['image_assessments'] = array_reverse( $assessments );
			break;
		case 'question':
			$bad['image_assessments'][0]['question_id'] = g4_s02_id();
			break;
		case 'hash':
			$bad['image_assessments'][0]['sha256'] = str_repeat( '0', 64 );
			break;
		case 'position':
			$bad['image_assessments'][0]['position'] = 1;
			break;
		case 'purpose':
			$bad['image_assessments'][0]['purpose'] = 'answer';
			break;
		case 'status':
			$bad['image_assessments'][0]['status'] = 'unreadable';
			break;
		case 'readable':
			$bad['image_assessments'][0]['readable'] = 'true';
			break;
		case 'unknown':
			$bad['image_assessments'][0]['unexpected'] = true;
			break;
		case 'blank':
			$bad['image_assessments'][0]['observation'] = ' ';
			break;
		case 'oversize':
			$bad['image_assessments'][0]['observation'] = str_repeat( 'a', 1001 );
			break;
		case 'null_evaluation':
			$bad['evaluation'] = null;
			break;
	}
	$rejected = false;
	try {
		Evaluation_Image_Review::parse( $bad, $images );
	} catch ( Evaluation_Image_Failure $error ) {
		$rejected = 'image_output_invalid' === $error->reason();
	}
	image_review_check( $rejected, 'Unbound image response must fail: ' . $case );
}
$tampered_images            = $images;
$tampered_images[0]['data'] = base64_encode( 'changed bytes' );
try {
	Evaluation_Image_Review::parse( $wrapper, $tampered_images );
	throw new RuntimeException( 'Changed transport bytes must fail.' );
} catch ( Evaluation_Image_Failure $error ) {
	image_review_check( 'image_output_invalid' === $error->reason(), 'Manifest bytes must match the transmitted hash.' );
}
$unreadable_output                                        = $wrapper;
$unreadable_output['evaluation']                          = null;
$unreadable_output['image_assessments'][1]['readable']    = false;
$unreadable_output['image_assessments'][1]['status']      = 'unreadable';
$unreadable_output['image_assessments'][1]['observation'] = 'The synthetic answer image cannot be inspected.';
$unreadable = Evaluation_Image_Review::parse( $unreadable_output, $images );
image_review_check( ! $unreadable->readable(), 'Unreadable images are not scores.' );

/** Actual production persistence SQL over catalog-owned columns, no server or student data. */
final class Image_Review_Sql_Database {
	/**
	 * Synthetic SQLite connection.
	 *
	 * @var PDO
	 */
	public PDO $connection;
	/**
	 * Storage diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Last inserted key.
	 *
	 * @var int
	 */
	public int $insert_id = 0;

	/** Create synthetic tables from the production column catalog. */
	public function __construct() {
		$this->connection = new PDO( 'sqlite::memory:' );
		$this->connection->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		foreach ( ( new Schema_Catalog() )->tables() as $table ) {
			$columns = array();
			foreach ( $table->columns() as $column => $type ) {
				$columns[] = $column . ( 'id' === $column ? ' INTEGER PRIMARY KEY' : ( str_contains( $type, 'INT' ) ? ' INTEGER' : ' TEXT' ) );
			}
			$this->connection->exec( 'CREATE TABLE ' . $table->name() . ' (' . implode( ',', $columns ) . ')' );
		}
	}
	/**
	 * Bind SQL placeholders in the fixture.
	 *
	 * @param string $sql SQL.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( string $sql, mixed ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $match ) use ( $args, &$i ): string {
				$value = $args[ $i++ ];
				return '%d' === $match[0] ? (string) (int) $value : $this->connection->quote( (string) $value );
			},
			$sql
		);
	}
	/**
	 * Execute production SQL with SQLite transaction and lock syntax only adapted.
	 *
	 * @param string $sql SQL.
	 * @return int
	 */
	public function query( string $sql ): int {
		return (int) $this->connection->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : str_replace( ' FOR UPDATE', '', $sql ) );
	}
	/**
	 * Read a production query row.
	 *
	 * @param string $sql SQL.
	 * @param string $format Row format.
	 * @return array|null
	 */
	public function get_row( string $sql, string $format ): ?array {
		$row = $this->connection->query( str_replace( ' FOR UPDATE', '', $sql ) )->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}
	/**
	 * Read one production query value.
	 *
	 * @param string $sql SQL.
	 * @return mixed
	 */
	public function get_var( string $sql ): mixed {
		$value = $this->connection->query( str_replace( ' FOR UPDATE', '', $sql ) )->fetchColumn();
		return false === $value ? null : $value;
	}
	/**
	 * Insert synthetic rows using real column names.
	 *
	 * @param string $table Table.
	 * @param array  $row Values.
	 * @return int
	 */
	public function insert( string $table, array $row ): int {
		$this->connection->prepare( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')' )->execute( array_values( $row ) );
		$this->insert_id = (int) $this->connection->lastInsertId();
		return 1;
	}
}

foreach ( array( 'submission', 'worksheet' ) as $kind ) {
	$is_score       = 'submission' === $kind;
	$payload        = $is_score ? $score_output : $quality_output;
	$current_review = Evaluation_Image_Review::parse(
		array(
			'evaluation'        => $payload,
			'image_assessments' => $assessments,
		),
		$images
	);
	if ( $is_score ) {
		$gateway    = Score\Submission_Evaluation_Gateway_Result::success( $payload, $score_route, 'images:review-test', 10, $current_review );
		$scenario   = g4_s02_worker_scenario( $score_fixture, $canonical, $score_route, $gateway );
		$item       = g4_s02_item( $score_fixture['input'], $score_route, 'running' );
		$normalized = ( new Score\Submission_Evaluation_Output_Normalizer( $canonical ) )->normalize( $gateway->output(), $score_fixture['input'] );
		$baseline   = ( new Score\Submission_Evaluation_Output_Normalizer( $canonical ) )->normalize( $score_output, $score_fixture['input'] );
	} else {
		$gateway    = Quality\Worksheet_Evaluation_Gateway_Result::success( $payload, $quality_route, 'images:review-test', 10, $current_review );
		$scenario   = eval_s04_scenario( $quality_fixture, $canonical, $quality_route, $gateway );
		$queued     = $scenario['repository']->claim_due( '2026-08-21 12:00:00', '123e4567-e89b-42d3-a456-426614174000', '2026-08-21 12:05:00' );
		$item       = $scenario['repository']->start_attempt( $queued, eval_s04_id(), '2026-08-21 12:00:00', '2026-08-21 12:05:00' );
		$scenario   = eval_s04_scenario( $quality_fixture, $canonical, $quality_route, $gateway );
		$normalized = ( new Quality\Worksheet_Evaluation_Output_Normalizer( $canonical ) )->normalize( $gateway->output(), $quality_fixture['input'] );
		$baseline   = ( new Quality\Worksheet_Evaluation_Output_Normalizer( $canonical ) )->normalize( $quality_output, $quality_fixture['input'] );
	}
	image_review_check( 'succeeded' === $scenario['worker']->run_once()->outcome(), $kind . ' worker must accept the separated payload.' );
	image_review_check( $normalized->normalized_json() === $baseline->normalized_json() && $normalized->provider_output_digest() === $baseline->provider_output_digest(), $kind . ' normalization and grade digest must not change.' );
	$failed_gateway = $is_score
		? Score\Submission_Evaluation_Gateway_Result::failure( 'image_unreadable', false, 'images:review-test', 10, $unreadable )
		: Quality\Worksheet_Evaluation_Gateway_Result::failure( 'image_unreadable', false, 'images:review-test', 10, null, $unreadable );
	foreach ( array( 'allowed', 'permission', 'source', 'consent', 'image_consent' ) as $boundary ) {
		$policy   = 'permission' === $boundary ? array( true, false ) : array( true, true );
		$sources  = 'source' === $boundary ? array( true, false ) : array( true, true );
		$scenario = $is_score
			? g4_s02_worker_scenario( $score_fixture, $canonical, $score_route, $failed_gateway, null, 'consent' === $boundary ? array( true, false ) : array( true, true ), $policy, $sources )
			: eval_s04_scenario( $quality_fixture, $canonical, $quality_route, $failed_gateway, null, true, $policy, $sources );
		if ( 'image_consent' === $boundary || ( ! $is_score && 'consent' === $boundary ) ) {
			$scenario['consent_port']->images_allowed = false;
		}
		image_review_check( 'failed' === $scenario['worker']->run_once()->outcome(), $kind . ' unreadable must be a terminal failure.' );
		image_review_check( null === $scenario['repository']->success && false === $scenario['repository']->failure['retry'], 'Unreadable must not create or retry a score.' );
		image_review_check( ( null !== $scenario['repository']->failure['image_review'] ) === ( 'allowed' === $boundary ), 'Observations must be discarded after revoked ' . $kind . ':' . $boundary );
	}
	foreach ( array( 'success', 'unreadable', 'cancelled' ) as $state ) {
		$db     = new Image_Review_Sql_Database();
		$tables = array(
			'oj_ai_' . $kind . '_evaluations' => array(
				array(
					'id'           => $item->evaluation_pk(),
					'public_id'    => $item->evaluation_id(),
					'state'        => 'running',
					'lock_version' => 1,
				),
			),
			'oj_ai_evaluation_runs'           => array(
				array(
					'id'                   => $item->run_pk(),
					'public_id'            => $item->run_id(),
					'evaluation_public_id' => $item->evaluation_id(),
					'state'                => 'running',
					'lock_version'         => $item->lock_version(),
					'lease_token'          => $item->lease_token(),
					'result_public_id'     => null,
				),
			),
			'oj_ai_evaluation_attempts'       => array(
				array(
					'id'                => 1,
					'evaluation_run_id' => $item->run_pk(),
					'attempt_no'        => $item->attempt_no(),
					'state'             => 'started',
				),
			),
		);
		foreach ( $tables as $table => $rows ) {
			foreach ( $rows as $row ) {
				$db->insert( $table, $row );
			}
		}
		$db->insert(
			'oj_ai_submission_release_revisions',
			array(
				'id'            => 1,
				'public_id'     => g4_s02_id(),
				'state'         => 'released',
				'visible_score' => '9.0000',
			)
		);
		$published_before = $db->connection->query( 'SELECT * FROM oj_ai_submission_release_revisions' )->fetchAll( PDO::FETCH_ASSOC );
		$repository       = $is_score
			? new OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_Evaluation_Work_Repository( $canonical, $db )
			: new OJAI\Dashboard\Worksheet\Evaluation\Infrastructure\WordPress_Worksheet_Evaluation_Work_Repository( $canonical, $db );
		if ( 'cancelled' === $state ) {
			$db->connection->exec( "UPDATE oj_ai_evaluation_runs SET state='cancelled', lock_version=lock_version+1, lease_token=NULL" );
		}
		$committed = 'unreadable' === $state
			? $repository->complete_failure( $item, 'gateway_failed', 'image_unreadable', 'images:review-test', null, 10, null, false, '2026-08-21 12:00:00', g4_s02_id(), g4_s02_id(), '2026-08-21 12:00:00', null, $unreadable )
			: $repository->complete_success( $item, $gateway, $normalized, g4_s02_id(), g4_s02_id(), g4_s02_id(), '2026-08-21 12:00:00' );
		image_review_check( $committed === ( 'cancelled' !== $state ), $kind . ' transaction CAS must remain enforced.' );
		image_review_check( $published_before === $db->connection->query( 'SELECT * FROM oj_ai_submission_release_revisions' )->fetchAll( PDO::FETCH_ASSOC ), 'Image review must never alter existing published scores.' );
		$results = (int) $db->get_var( 'SELECT COUNT(*) FROM oj_ai_' . $kind . '_evaluation_results' );
		image_review_check( $results === ( 'success' === $state ? 1 : 0 ), 'Unreadable or cancelled must not create a zero/result row.' );
		$audit = $db->get_row( 'SELECT * FROM oj_ai_audit_events', ARRAY_A );
		if ( 'cancelled' === $state ) {
			image_review_check( null === $audit, 'Cancelled owner must not append observations.' );
			continue;
		}
		$metadata = json_decode( $audit['metadata_json'], true, 64, JSON_THROW_ON_ERROR );
		image_review_check( hash( 'sha256', $audit['metadata_json'] ) === $audit['metadata_hash'], 'Image audit must be bound into the existing metadata hash.' );
		image_review_check( isset( $metadata['image_review']['image_assessments'][0]['observation'] ), 'Validated observations must survive actual SQL persistence.' );
		$event          = $db->get_row( 'SELECT * FROM oj_ai_outbox_events', ARRAY_A );
		$event_metadata = json_decode( $event['payload_json'], true, 64, JSON_THROW_ON_ERROR )['metadata'];
		image_review_check( array( 'count', 'sha256', 'status' ) === array_keys( $event_metadata['image_review'] ), 'Outbox must contain only digest, count and status.' );
		image_review_check( ! str_contains( $event['payload_json'], 'observation' ) && ! str_contains( $event['payload_json'], 'image_assessments' ) && ! str_contains( $audit['metadata_json'], base64_encode( $png ) ), 'Neither image bytes nor private observations may leak into outbox.' );
		$hash_input = array_intersect_key( $audit, array_flip( array( 'action_key', 'actor_user_id', 'after_digest', 'before_digest', 'correlation_id', 'metadata_hash', 'object_public_id', 'object_type', 'occurred_at_utc', 'previous_event_hash' ) ) );
		image_review_check( hash( 'sha256', $canonical->encode( $hash_input ) ) === $audit['event_hash'], 'Image metadata must remain inside the audit event hash chain.' );
	}
}
fwrite( STDOUT, 'Evaluation image review checks passed: ' . $checks . ". Synthetic model replies and SQLite only.\n" );
