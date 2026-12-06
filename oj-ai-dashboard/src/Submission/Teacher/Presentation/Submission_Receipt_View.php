<?php
/**
 * Read-only teacher studio projections from integrity-checked submission records.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Submission\Teacher\Presentation;

/**
 * Project participation and officially submitted work without grading data.
 */
final class Submission_Receipt_View {
	/**
	 * Distinguish an official revision from a draft or an unstarted target.
	 *
	 * @param array $item Authorized target with its optional submission.
	 * @return array Roster identity and receipt metadata only.
	 */
	public static function roster_row( array $item ): array {
		$submitted = ! empty( $item['submission']['official_revision_id'] );
		return array(
			'student'          => $item['target']['display_name'],
			'target_id'        => $item['target']['id'],
			'participation'    => $submitted ? 'submitted' : ( empty( $item['submission'] ) ? 'missing' : 'in_progress' ),
			'submission_id'    => $submitted ? $item['submission']['id'] : null,
			'submitted_at_utc' => $submitted ? $item['submission']['submitted_at_utc'] : null,
		);
	}

	/**
	 * Return official answers and only the bound files in the official revision scope.
	 *
	 * @param array $submission Authorized and integrity-checked submission record.
	 * @return array Receipt detail without draft answers, grades or teacher notes.
	 */
	public static function detail( array $submission ): array {
		$official = $submission['official_revision'] ?? null;
		$files    = array();
		if ( null !== $official ) {
			foreach ( $submission['attachments'] ?? array() as $file ) {
				if ( 'bound' === $file['state'] && in_array( 'official', $file['revision_scope'], true ) ) {
					$files[] = array(
						'id'   => $file['id'],
						'name' => $file['name'],
					);
				}
			}
		}
		return array(
			'assignment_id'    => $submission['assignment_id'],
			'submission_id'    => $submission['id'],
			'student'          => $submission['target']['display_name'],
			'submitted_at_utc' => $submission['submitted_at_utc'],
			'answers'          => $official['response']['answers'] ?? array(),
			'files'            => $files,
		);
	}
}
