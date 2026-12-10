<?php
/**
 * Live archive visibility for student-owned assessment reads.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Student\Infrastructure;

/** Keeps archived roots private without changing deployment or publication snapshots. */
final class Student_Assessment_Visibility {

	/**
	 * Build an owned-table predicate using a fixed internal assignment alias.
	 *
	 * @param string $alias Internal assignment alias, never request data.
	 * @return string
	 * @throws \InvalidArgumentException For an unsupported internal alias.
	 */
	public static function sql( string $alias = 'a' ): string {
		if ( ! in_array( $alias, array( 'a', 'assignment_row' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported assignment alias.' );
		}
		return "EXISTS (SELECT 1 FROM oj_ai_worksheet_publications student_publication
			JOIN oj_ai_worksheets student_worksheet ON student_worksheet.id=student_publication.worksheet_id
			WHERE student_publication.public_id={$alias}.worksheet_publication_public_id
			AND student_publication.publication_hash={$alias}.publication_hash AND student_publication.state='active'
			AND student_worksheet.state<>'archived'
			AND NOT EXISTS (SELECT 1 FROM oj_ai_assessment_project_worksheets student_mapping
			JOIN oj_ai_assessment_projects student_project ON student_project.id=student_mapping.project_id
			WHERE student_mapping.worksheet_id=student_worksheet.id AND student_project.state='archived'))";
	}
}
