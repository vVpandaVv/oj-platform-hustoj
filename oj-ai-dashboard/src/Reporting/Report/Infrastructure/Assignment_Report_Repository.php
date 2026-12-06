<?php
/**
 * Immutable assignment reports in the existing private report snapshot inventory.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Infrastructure;

use OJAI\Dashboard\Reporting\Report\Domain\Assignment_Report_Draft as Draft;
use OJAI\Dashboard\Reporting\ReportExport\Domain\Assignment_Report_Text;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id_Generator;
use DomainException;
use RuntimeException;
use Throwable;

/** Reads and appends private, revision-pinned assignment records. */
final class Assignment_Report_Repository {
	/**
	 * Select the report snapshot connection.
	 *
	 * @param object|null $connection Optional WordPress-compatible connection.
	 */
	public function __construct( private ?object $connection = null ) {}

	/** Get the connection used by reads and transactions. */
	private function db(): object {
		return $this->connection ?? $GLOBALS['wpdb'];
	}

	/**
	 * Read snapshot rows using bound values.
	 *
	 * @param string $sql Internal query template.
	 * @param mixed  ...$args Placeholder values.
	 * @throws RuntimeException If the report query fails.
	 */
	private function rows( string $sql, mixed ...$args ): array {
		$rows = Assignment_Report_Rows::read( $this->db(), $sql, $args );
		if ( null === $rows ) {
			throw new RuntimeException( 'Report read failed.' );
		}
		return $rows;
	}

	/**
	 * Find the assignment in its exact context and publication.
	 *
	 * @param array  $scope Authorized context keys.
	 * @param string $id Assignment public ID.
	 * @param bool   $lock Lock the row for a snapshot write.
	 * @throws DomainException If the assignment is not available in this scope.
	 */
	private function assignment( array $scope, string $id, bool $lock = false ): array {
		$sql = "SELECT a.id, a.public_id, a.title_snapshot, a.publication_hash, p.publication_no,
			p.response_schema_json, p.response_schema_hash, p.grading_schema_json, p.grading_schema_hash
			FROM oj_ai_assignments a JOIN oj_ai_worksheet_publications p
			ON p.public_id = a.worksheet_publication_public_id AND p.publication_hash = a.publication_hash
			WHERE a.public_id = %s AND a.context_type = %s AND a.context_id = %s AND a.context_revision = %s
			AND a.state IN ('scheduled','open','closed')";
		return $this->rows( $sql . ( $lock ? ' FOR UPDATE' : '' ), $id, ...array_values( $scope ) )[0]
			?? throw new DomainException( 'Report assignment not found.', 404 );
	}

	/**
	 * Stream active roster targets into a draft from official evidence.
	 *
	 * @param array $assignment Pinned assignment publication.
	 */
	private function evidence( array $assignment ): string {
		// Resolve the latest revision first. Filtering for approval inside MAX would resurrect a withdrawn approval.
		$sql  = "SELECT t.id, t.display_snapshot_json, t.display_snapshot_hash,
			r.public_id AS revision_id, r.response_json, r.response_hash, v.public_id AS review_id, v.official_score,
			v.score_overrides_json, v.score_overrides_hash, f.feedback_json, f.feedback_hash, n.note_json, n.note_hash
			FROM oj_ai_assignment_targets t
			LEFT JOIN oj_ai_submissions s ON s.assignment_id=t.assignment_id AND s.learner_user_id=t.learner_user_id
			LEFT JOIN oj_ai_submission_revisions r ON r.submission_id=s.id AND r.public_id=s.official_revision_public_id
			LEFT JOIN oj_ai_submission_evaluation_reviews v ON v.public_id=s.official_review_public_id AND v.content_hash=s.official_review_hash
				AND v.decision IN ('accepted','adjusted') AND EXISTS (SELECT 1 FROM oj_ai_submission_evaluations e
					WHERE e.id=v.submission_evaluation_id AND e.submission_revision_public_id=r.public_id
					AND e.submission_revision_hash=r.content_hash AND e.state='reviewed')
			LEFT JOIN oj_ai_submission_feedback_revisions f ON f.submission_evaluation_id=v.submission_evaluation_id
				AND f.submission_review_id=v.id AND f.state='approved' AND f.audience='student'
				AND f.revision_no=(SELECT MAX(x.revision_no) FROM oj_ai_submission_feedback_revisions x WHERE x.submission_evaluation_id=v.submission_evaluation_id)
			LEFT JOIN oj_ai_student_note_revisions n ON n.submission_evaluation_id=v.submission_evaluation_id
				AND n.submission_review_id=v.id AND n.state='approved' AND n.include_in_reports=1
				AND n.id=(SELECT x.id FROM oj_ai_student_note_revisions x WHERE x.submission_evaluation_id=v.submission_evaluation_id ORDER BY x.id DESC LIMIT 1)
			WHERE t.assignment_id=%d AND t.learner_user_id IS NOT NULL AND t.state='active' AND t.id>%d ORDER BY t.id LIMIT 16";
		$rows = function () use ( $assignment, $sql ) {
			$after = 0;
			do {
				$page = $this->rows( $sql, $assignment['id'], $after );
				foreach ( $page as $row ) {
					$after = (int) $row['id'];
					yield $row;
				}
				$full_page = 16 === count( $page );
			} while ( $full_page );
		};
		return Draft::build( $assignment, $rows() );
	}

	/**
	 * Find the latest ready snapshot in the exact context revision.
	 *
	 * @param array  $scope Authorized context keys.
	 * @param string $id Assignment public ID.
	 * @param string $type Snapshot type.
	 */
	private function latest( array $scope, string $id, string $type = 'assignment_record' ): ?array {
		$row = $this->rows(
			"SELECT public_id, generated_at_utc, projection_json, projection_hash, source_watermark FROM oj_ai_report_snapshots
			WHERE report_type=%s AND subject_type='assignment' AND subject_public_id=%s AND state='ready'
			AND context_type=%s AND context_id=%s AND context_revision=%s ORDER BY id DESC LIMIT 1",
			$type,
			$id,
			...array_values( $scope )
		)[0] ?? null;
		return $row ? array(
			'id'       => $row['public_id'],
			'saved_at' => $row['generated_at_utc'],
			'source'   => $row['source_watermark'],
			'fields'   => Draft::profile( $row, 'projection' ),
		) : null;
	}

	/**
	 * Read the private record, current evidence or selected saved export.
	 *
	 * @param array       $scope Authorized context keys.
	 * @param string      $id Assignment public ID.
	 * @param string      $mode Requested report view.
	 * @param string|null $expected Snapshot ID selected for download.
	 * @throws DomainException If the assignment is unavailable or the saved selection has changed.
	 */
	public function read( array $scope, string $id, string $mode, ?string $expected ): array {
		$assignment = $this->assignment( $scope, $id );
		if ( 'draft' === $mode ) {
			$text = $this->evidence( $assignment );
			return array(
				'draft'  => $text,
				'source' => hash( 'sha256', $text ),
			);
		}
		$saved = $this->latest( $scope, $id );
		if ( 'download' === $mode ) {
			if ( null === $saved || $saved['id'] !== $expected ) {
				throw new DomainException( 'Saved report changed.', 409 );
			}
			return Assignment_Report_Text::file( $assignment['title_snapshot'], $saved );
		}
		return array(
			'saved'      => $saved,
			'title'      => $assignment['title_snapshot'],
			'automation' => $this->setting( $scope, $id ),
		);
	}

	/**
	 * Read the latest draft automation setting.
	 *
	 * @param array  $scope Authorized context keys.
	 * @param string $id Assignment public ID.
	 */
	private function setting( array $scope, string $id ): array {
		$last = $this->latest( $scope, $id, 'assignment_draft_policy' );
		return array(
			'version' => $last['id'] ?? null,
			'enabled' => $last['fields']['enabled'] ?? false,
		);
	}

	/**
	 * Append a policy revision only when the expected version is current.
	 *
	 * @param array  $scope Authorized context keys.
	 * @param string $id Assignment public ID.
	 * @param int    $actor Authorized teacher.
	 * @param array  $body Action and expected policy version.
	 * @throws DomainException For an invalid action, scope or conflicting policy version.
	 * @throws RuntimeException If the policy cannot be stored atomically.
	 */
	public function configure( array $scope, string $id, int $actor, array $body ): array {
		$action = $body['action'] ?? '';
		if ( ! in_array( $action, array( 'enable', 'disable', 'retry' ), true ) || ! array_key_exists( 'version', $body ) ) {
			throw new DomainException( 'Invalid setting.', 422 );
		}
		$db = $this->db();
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Report transaction unavailable.' );
		}
		try {
			$assignment = $this->assignment( $scope, $id, true );
			$last       = $this->latest( $scope, $id, 'assignment_draft_policy' );
			$enabled    = $last['fields']['enabled'] ?? false;
			if ( $body['version'] !== ( $last['id'] ?? null ) || ( 'enable' === $action ) === $enabled ) {
				throw new DomainException( 'Setting changed.', 409 );
			}
			// A retry changes the command key, but does not revoke a healthy in-flight job.
			$source = match ( $action ) {
				'enable' => ( new Public_Id_Generator() )->create()->value(),
				'retry' => $last['source'],
				default => 'off',
			};
			$setting = array(
				'enabled' => 'disable' !== $action,
				'action'  => $action,
			);
			$result  = $this->append( $scope, $id, $actor, $assignment, $source, $last['id'] ?? null, $setting, 'assignment_draft_policy' );
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Setting save failed.' );
			}
			return array(
				'automation' => array(
					'version' => $result['id'],
					'enabled' => $setting['enabled'],
				),
			);
		} catch ( Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * Append the edited private report against its saved and evidence versions.
	 *
	 * @param array  $scope Authorized context keys.
	 * @param string $id Assignment public ID.
	 * @param int    $actor Authorized teacher.
	 * @param array  $body Edited fields and expected versions.
	 * @throws DomainException For invalid fields, missing scope or stale evidence.
	 * @throws RuntimeException If the snapshot cannot be stored atomically.
	 */
	public function save( array $scope, string $id, int $actor, array $body ): array {
		$fields = $body['fields'] ?? null;
		if ( ! is_array( $fields ) || array_diff( Draft::FIELDS, array_keys( $fields ) ) || array_diff( array_keys( $fields ), Draft::FIELDS )
			|| ! array_key_exists( 'expected_id', $body ) || ! array_key_exists( 'source', $body ) ) {
			throw new DomainException( 'Invalid report.', 422 );
		}
		foreach ( $fields as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 1048576 || str_contains( $value, "\0" ) ) {
				throw new DomainException( 'Invalid report field.', 422 );
			}
		}
		if ( '' === trim( implode( '', $fields ) ) ) {
			throw new DomainException( 'Empty report.', 422 );
		}
		$db = $this->db();
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Report transaction unavailable.' );
		}
		try {
			$assignment = $this->assignment( $scope, $id, true );
			$previous   = $this->latest( $scope, $id );
			if ( $body['expected_id'] !== ( $previous['id'] ?? null ) ) {
				throw new DomainException( 'Saved report changed.', 409 );
			}
			$source = $previous['source'] ?? hash( 'sha256', '' );
			if ( null !== $body['source'] ) {
				$source = hash( 'sha256', $this->evidence( $assignment ) );
				if ( $source !== $body['source'] ) {
					throw new DomainException( 'Report evidence changed.', 409 );
				}
			}
			$saved = $this->append( $scope, $id, $actor, $assignment, $source, $body['expected_id'], $fields, 'assignment_record' );
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Report save failed.' );
			}
			return array( 'saved' => $saved );
		} catch ( Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * Insert one immutable snapshot within the caller transaction.
	 *
	 * @param array       $scope Authorized context keys.
	 * @param string      $id Assignment public ID.
	 * @param int         $actor Authorized teacher.
	 * @param array       $assignment Pinned assignment publication.
	 * @param string      $source Evidence watermark or policy epoch.
	 * @param string|null $previous Prior snapshot ID.
	 * @param array       $fields Private projection.
	 * @param string      $type Snapshot type.
	 * @throws \JsonException If the projection cannot be encoded.
	 * @throws RuntimeException If the insert fails.
	 */
	private function append( array $scope, string $id, int $actor, array $assignment, string $source, ?string $previous, array $fields, string $type ): array {
		$now      = gmdate( 'Y-m-d H:i:s' );
		$revision = ( new Public_Id_Generator() )->create()->value();
		$row      = $scope + array(
			'public_id'            => $revision,
			'lock_version'         => 0,
			'created_by_user_id'   => $actor,
			'created_at_utc'       => $now,
			'updated_by_user_id'   => $actor,
			'updated_at_utc'       => $now,
			'generated_by_user_id' => $actor,
			'generated_at_utc'     => $now,
			'report_type'          => $type,
			'subject_type'         => 'assignment',
			'subject_public_id'    => $id,
			'state'                => 'ready',
			'source_watermark'     => $source,
		);
		foreach ( array(
			'filter'          => $scope + array( 'assignment_id' => $id ),
			'source_manifest' => array(
				'publication_hash' => $assignment['publication_hash'],
				'source'           => $source,
				'previous'         => $previous,
			) + ( 'assignment_record' === $type ? array( 'evidence_hash' => $source ) : array() ),
			'projection'      => $fields,
		) as $key => $value ) {
			$json = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
			if ( false === $json ) {
				throw new RuntimeException( 'Report save failed.' );
			}
			$row[ $key . '_schema' ]  = 'oj_ai.' . $type . '.' . $key;
			$row[ $key . '_version' ] = 1;
			$row[ $key . '_json' ]    = $json;
			$row[ $key . '_hash' ]    = hash( 'sha256', $json );
		}
		if ( 1 !== $this->db()->insert( 'oj_ai_report_snapshots', $row ) ) {
			throw new RuntimeException( 'Report save failed.' );
		}
		return array(
			'id'       => $revision,
			'saved_at' => $now,
			'source'   => $source,
			'fields'   => $fields,
		);
	}
}
