<?php
/**
 * Current, explicitly enabled assignment/review pairs. Never reads student answers.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Infrastructure;

use RuntimeException;

/** Finds eligible reviewed submissions without loading response content. */
final class Assignment_Draft_Candidates {
	private const ELIGIBLE = " FROM oj_ai_report_snapshots p
		JOIN oj_ai_assignments a ON a.public_id=p.subject_public_id AND a.context_type=p.context_type
			AND a.context_id=p.context_id AND a.context_revision=p.context_revision
		JOIN oj_ai_assignment_targets t ON t.assignment_id=a.id AND t.state='active'
		JOIN oj_ai_submissions s ON s.assignment_id=a.id AND s.learner_user_id=t.learner_user_id
		JOIN oj_ai_submission_revisions r ON r.public_id=s.official_revision_public_id AND r.submission_id=s.id
		JOIN oj_ai_submission_evaluation_reviews v ON v.public_id=s.official_review_public_id AND v.content_hash=s.official_review_hash
			AND v.decision IN ('accepted','adjusted') AND v.official_score IS NOT NULL
		JOIN oj_ai_submission_evaluations e ON e.id=v.submission_evaluation_id AND e.state='reviewed'
			AND e.submission_revision_public_id=r.public_id AND e.submission_revision_hash=r.content_hash
		WHERE p.report_type='assignment_draft_policy' AND p.subject_type='assignment' AND p.state='ready'
			AND p.source_watermark<>'off' AND NOT EXISTS (SELECT 1 FROM oj_ai_report_snapshots newer
				WHERE newer.report_type=p.report_type AND newer.subject_type=p.subject_type AND newer.subject_public_id=p.subject_public_id AND newer.id>p.id)
			AND (a.state='closed' OR (a.state IN ('open','scheduled') AND a.closes_at_utc<=%s))
			AND s.state IN ('submitted','auto_submitted','proxy_submitted','locked')";

	/**
	 * Select the connection for eligibility reads.
	 *
	 * @param object|null $connection Optional WordPress-compatible connection.
	 */
	public function __construct( private ?object $connection = null ) {}

	/**
	 * Read eligibility rows using bound values.
	 *
	 * @param string $sql Internal query template.
	 * @param mixed  ...$args Placeholder values.
	 * @throws RuntimeException If the eligibility query fails.
	 */
	private function rows( string $sql, mixed ...$args ): array {
		$rows = Assignment_Report_Rows::read( $this->connection ?? $GLOBALS['wpdb'], $sql, $args );
		if ( null === $rows ) {
			throw new RuntimeException( 'Draft eligibility unavailable.' );
		}
		return $rows;
	}

	/**
	 * Read one cursor page of targets past their deadline.
	 *
	 * @param int    $after Last processed target key.
	 * @param string $now Current UTC database time.
	 */
	public function page( int $after, string $now ): array {
		return $this->rows(
			'SELECT t.id AS cursor_id, a.context_type,a.context_id,a.context_revision,
			p.public_id AS epoch,p.generated_by_user_id AS actor,e.public_id AS evaluation,e.lock_version,
			v.id AS review_pk,v.public_id AS review,v.content_hash AS review_hash' . self::ELIGIBLE .
			' AND t.id>%d ORDER BY t.id LIMIT 12',
			$now,
			$after
		);
	}

	/**
	 * Identify a policy epoch and review for repeatable draft jobs.
	 *
	 * @param array $row Eligible review and policy identifiers.
	 */
	public static function correlation( array $row ): string {
		return 'auto-record:' . $row['epoch'] . ':' . $row['review'];
	}

	/**
	 * Check for an existing revision or matching run before dispatch.
	 *
	 * @param array  $row Eligible review.
	 * @param string $operation Draft operation key.
	 */
	public function needed( array $row, string $operation ): bool {
		$table = 'feedback_draft' === $operation ? 'oj_ai_submission_feedback_revisions' : 'oj_ai_student_note_revisions';
		// An existing revision (including teacher edits/rejections) is never replaced by this sweep.
		if ( $this->rows( "SELECT id FROM $table WHERE submission_review_id=%d LIMIT 1", $row['review_pk'] ) ) {
			return false;
		}
		return ! $this->rows(
			"SELECT id FROM oj_ai_evaluation_runs WHERE subject_type='submission_evaluation' AND
			evaluation_public_id=%s AND operation_key=%s AND (correlation_id=%s OR
			(SUBSTR(correlation_id,1,12)='auto-record:' AND SUBSTR(correlation_id,-26)=%s AND state NOT IN ('failed','cancelled'))) LIMIT 1",
			$row['evaluation'],
			$operation,
			self::correlation( $row ),
			$row['review']
		);
	}

	/**
	 * Recheck automatic job eligibility against the current policy epoch.
	 *
	 * @param string $run_id Public run identifier.
	 * @param string $now Current UTC database time.
	 */
	public function allows_run( string $run_id, string $now ): bool {
		$run = $this->rows( 'SELECT correlation_id,evaluation_public_id,operation_key FROM oj_ai_evaluation_runs WHERE public_id=%s', $run_id )[0] ?? null;
		if ( ! $run ) {
			return false;
		}
		$tag = (string) $run['correlation_id'];
		if ( ! str_starts_with( $tag, 'auto-record:' ) ) {
			return true; // Manual jobs retain the existing execution/consent policy.
		}
		$parts = explode( ':', $tag );
		if ( 3 !== count( $parts ) ) {
			return false;
		}
		$table = match ( $run['operation_key'] ) {
			'feedback_draft' => 'oj_ai_submission_feedback_revisions',
			'special_note_draft' => 'oj_ai_student_note_revisions',
			default => null,
		};
		return null !== $table && (bool) $this->rows(
			'SELECT t.id' . self::ELIGIBLE . " AND e.public_id=%s AND v.public_id=%s
			AND NOT EXISTS (SELECT 1 FROM $table existing WHERE existing.submission_review_id=v.id)
			AND EXISTS (SELECT 1 FROM oj_ai_report_snapshots origin WHERE origin.public_id=%s AND origin.report_type=p.report_type
				AND origin.subject_public_id=p.subject_public_id AND origin.source_watermark=p.source_watermark) LIMIT 1",
			$now,
			$run['evaluation_public_id'],
			$parts[2],
			$parts[1]
		);
	}
}
