<?php
/**
 * Owned official image metadata for evaluation transport.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Submission\Assessment\Infrastructure;

use OJAI\Dashboard\Platform\Evaluation_Image_Failure;
use OJAI\Dashboard\Storage\Port\Evaluation_Image_Metadata_Port_Interface;

/** Never authorizes arbitrary IDs; the collector supplies verified source references. */
final class WordPress_Evaluation_Image_Metadata implements Evaluation_Image_Metadata_Port_Interface {
	/**
	 * Initialize the owned-table query boundary.
	 *
	 * @param object|null $database WordPress or isolated database adapter.
	 */
	public function __construct( private ?object $database = null ) {
	}

	/**
	 * Resolve a publication's worksheet without adding a field to legacy schemas.
	 *
	 * @param string $publication_id Exact publication ID.
	 * @param string $hash Verified publication hash.
	 * @return string|null
	 */
	public function worksheet_owner( string $publication_id, string $hash ): ?string {
		$row = $this->row(
			'SELECT w.public_id FROM oj_ai_worksheet_publications p INNER JOIN oj_ai_worksheets w ON w.id = p.worksheet_id WHERE p.public_id = %s AND p.content_hash = %s LIMIT 1',
			array( $publication_id, $hash )
		);
		return isset( $row['public_id'] ) && is_string( $row['public_id'] ) ? $row['public_id'] : null;
	}

	/**
	 * Read an attachment and its original file from the exact official revision.
	 *
	 * @param string $submission_id Submission ID.
	 * @param string $revision_id Official revision ID.
	 * @param string $attachment_id Attachment ID.
	 * @return array<string,mixed>|null
	 */
	public function attachment( string $submission_id, string $revision_id, string $attachment_id ): ?array {
		return $this->row(
			'SELECT f.*, a.public_id AS attachment_id, a.response_key, a.state AS attachment_state, a.mime_type AS attachment_mime, a.byte_size AS attachment_size, a.sha256 AS attachment_hash, a.created_by_user_id AS attachment_creator FROM oj_ai_submission_attachments a INNER JOIN oj_ai_submissions s ON s.id = a.submission_id INNER JOIN oj_ai_submission_revisions r ON r.id = a.submission_revision_id AND r.submission_id = s.id INNER JOIN oj_ai_private_files f ON f.public_id = a.file_public_id WHERE s.public_id = %s AND r.public_id = %s AND a.public_id = %s LIMIT 1',
			array( $submission_id, $revision_id, $attachment_id )
		);
	}

	/**
	 * Read exact owned-table metadata with bound identifiers.
	 *
	 * @param string            $sql Owned-table SQL.
	 * @param array<int,string> $values Bound values.
	 * @return array<string,mixed>|null
	 * @throws Evaluation_Image_Failure Metadata storage is unavailable.
	 */
	private function row( string $sql, array $values ): ?array {
		$db = $this->database ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $db ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'get_row' ) ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		$prepared = $db->prepare( $sql, ...$values );
		if ( ! is_string( $prepared ) || '' === $prepared ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		$this->reset_error( $db );
		$row = $db->get_row( $prepared, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( '' !== (string) $db->last_error || ( null !== $row && ! is_array( $row ) ) ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		return $row;
	}

	/**
	 * Clear the adapter's last operation error before an owned query.
	 *
	 * @param object $database Query adapter.
	 */
	private function reset_error( object $database ): void {
		$database->last_error = '';
	}
}
