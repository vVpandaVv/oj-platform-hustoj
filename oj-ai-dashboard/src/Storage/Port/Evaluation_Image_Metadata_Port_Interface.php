<?php
/**
 * Metadata for exact official evaluation image references.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Storage\Port;

/** Keeps owned-table joins outside the image transport. */
interface Evaluation_Image_Metadata_Port_Interface {
	/**
	 * Resolve the worksheet owner of one verified publication.
	 *
	 * @param string $publication_id Publication ID.
	 * @param string $hash Publication hash.
	 * @return string|null
	 */
	public function worksheet_owner( string $publication_id, string $hash ): ?string;

	/**
	 * Read only an attachment bound to the exact official submission revision.
	 *
	 * @param string $submission_id Submission ID.
	 * @param string $revision_id Official revision ID.
	 * @param string $attachment_id Attachment ID.
	 * @return array<string,mixed>|null
	 */
	public function attachment( string $submission_id, string $revision_id, string $attachment_id ): ?array;
}
