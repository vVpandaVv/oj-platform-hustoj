<?php
/**
 * Read only the add-on's own immutable native assessment evidence.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Assessment\Infrastructure;

use OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Source_Port_Interface;
use OJAI\Dashboard\Submission\Student\Infrastructure\Student_Assessment_Visibility;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Evaluation_Query_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Application\Manage_Non_Submission_Grade;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id_Generator;

/** Owns the native source boundary without writing platform data. */
final class WordPress_Assessment_Workflow_Source implements Assessment_Workflow_Source_Port_Interface, \OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Scope_Port_Interface, \OJAI\Dashboard\Submission\Assessment\Port\Assessment_Workflow_Assigned_Roster_Port_Interface {
	/**
	 * Bind the owned source and public runtime dependencies.
	 *
	 * @param Submission_Evaluation_Query_Port_Interface $evaluations evaluations.
	 * @param Canonical_Json                             $canonical canonical.
	 * @param object|null                                $database database.
	 */
	public function __construct(
		private Submission_Evaluation_Query_Port_Interface $evaluations,
		private Canonical_Json $canonical,
		private ?object $database = null
	) {}

	/**
	 * Page stored targets independently of changes in the current group membership.
	 *
	 * @param array $assignment Authorized native assignment.
	 * @param array $context Cursor and expected metadata revision.
	 * @return array
	 * @throws \Throwable Rejects corrupt, oversized or concurrently changed target metadata.
	 */
	public function assigned_roster( array $assignment, array $context ): array {
		$rows = $this->rows(
			'SELECT t.public_id,t.learner_user_id,t.state,t.snapshot_hash,t.display_snapshot_schema,t.display_snapshot_version,t.display_snapshot_hash,t.display_snapshot_json
			FROM oj_ai_assignment_targets t JOIN oj_ai_assignments a ON a.id=t.assignment_id
			WHERE a.public_id=%s AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision
			ORDER BY t.public_id ASC LIMIT 5001',
			array( $assignment['public_id'] )
		);
		if ( count( $rows ) > 5000 ) {
			throw new \DomainException( '배포 명단 한도를 초과했습니다. 명단을 확인한 후 다시 시도하세요.', 409 );
		}
		$heads    = array_map( static fn ( array $row ): array => array_intersect_key( $row, array_flip( array( 'public_id', 'learner_user_id', 'state', 'snapshot_hash', 'display_snapshot_hash' ) ) ), $rows );
		$revision = hash( 'sha256', $this->canonical->encode( array( $assignment['public_id'], $assignment['publication_hash'], $assignment['context_revision'], $heads ) ) );
		$cursor   = $context['rosterCursor'] ?? '';
		$expected = $context['rosterRevision'] ?? null;
		if ( ! is_string( $cursor ) || ( '' === $cursor ) !== ( null === $expected ) || ( '' !== $cursor && ( ! \OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id::is_valid( $cursor ) || ! in_array( $cursor, array_column( $rows, 'public_id' ), true ) ) ) ) {
			throw new \DomainException( '현재 배포의 명단 위치를 다시 확인하세요.', 409 );
		}
		if ( null !== $expected && ( ! is_string( $expected ) || ! hash_equals( $revision, $expected ) ) ) {
			throw new \DomainException( '배정 명단이 변경되었습니다. 처음부터 다시 불러와 주세요.', 409 );
		}
		$active   = array_values( array_filter( $rows, static fn ( array $row ): bool => 'active' === $row['state'] && (int) $row['learner_user_id'] > 0 && strcmp( $row['public_id'], $cursor ) > 0 ) );
		$page     = array_slice( $active, 0, 50 );
		$students = array();
		foreach ( $page as $row ) {
			$json = (string) $row['display_snapshot_json'];
			if ( 'oj_ai.assignment_target_display' !== $row['display_snapshot_schema'] || 1 !== (int) $row['display_snapshot_version'] || ! hash_equals( (string) $row['display_snapshot_hash'], hash( 'sha256', $json ) ) ) {
				throw new \RuntimeException( '저장된 배정 학생 표시 정보를 확인하지 못했습니다.' );
			}
			$display = json_decode( $json, true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $display ) || ! is_string( $display['display_name'] ?? null ) || '' === trim( $display['display_name'] ) || strlen( $display['display_name'] ) > 1020 ) {
				throw new \RuntimeException( '저장된 학생 이름을 확인하지 못했습니다.' );
			}
			$students[] = array(
				'id'   => (int) $row['learner_user_id'],
				'name' => $display['display_name'],
			);
		}
		return array(
			'students'         => $students,
			'nextRosterCursor' => count( $active ) > 50 ? $page[49]['public_id'] : '',
			'rosterRevision'   => $revision,
		);
	}

	/**
	 * List at most fifty hash-pinned distributions in the authorized context.
	 *
	 * @param array $scope Validated context, worksheet and cursor.
	 * @return array
	 * @throws \Throwable Propagates owned storage failures.
	 */
	public function scopes( array $scope ): array {
		$sql  = "SELECT a.public_id AS id,a.title_snapshot AS title,a.state FROM oj_ai_assignments a
		JOIN oj_ai_worksheet_publications p ON p.public_id=a.worksheet_publication_public_id AND p.publication_hash=a.publication_hash AND p.state='active'
		JOIN oj_ai_worksheets w ON w.id=p.worksheet_id
		WHERE a.context_type=%s AND a.context_id=%s AND a.context_revision=%s AND a.state IN ('scheduled','open','closed') AND a.public_id>%s";
		$args = array( $scope['context_type'], $scope['context_id'], $scope['context_revision'], $scope['cursor'] ?? '' );
		if ( ! empty( $scope['worksheet_id'] ) ) {
			$sql   .= ' AND w.public_id=%s';
			$args[] = $scope['worksheet_id']; }
		$rows = $this->rows( $sql . ' ORDER BY a.public_id ASC LIMIT 51', $args );
		$more = count( $rows ) > 50;
		$rows = array_slice( $rows, 0, 50 );
		return array(
			'items'      => $rows,
			'nextCursor' => $more ? end( $rows )['id'] : '',
		);
	}

	/**
	 * Read an active hash-pinned worksheet distribution.
	 *
	 * @param string $id id.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function assignment( string $id ): ?array {
		$rows = $this->rows(
			'SELECT a.*,p.publication_hash AS published_hash,p.content_hash,
			p.grading_schema_schema,p.grading_schema_version,p.grading_schema_json,p.grading_schema_hash,
			w.public_id AS worksheet_public_id,CASE WHEN ' . Student_Assessment_Visibility::sql() . " THEN 1 ELSE 0 END AS student_visible
			FROM oj_ai_assignments a JOIN oj_ai_worksheet_publications p
			ON p.public_id=a.worksheet_publication_public_id AND p.publication_hash=a.publication_hash AND p.state='active'
			JOIN oj_ai_worksheets w ON w.id=p.worksheet_id
			WHERE a.public_id=%s AND a.state IN ('scheduled','open','closed') LIMIT 1",
			array( $id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read self-owned active distribution scopes in one bounded query.
	 *
	 * @param array $ids ids.
	 * @param int   $student student.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function public_assignments( array $ids, int $student ): array {
		if ( ! $ids || count( $ids ) > 100 ) {
			throw new \DomainException( '공개 결과 조회 범위를 확인하세요.', 403 ); }
		return $this->rows(
			"SELECT a.public_id,a.context_type,a.context_id,a.context_revision FROM oj_ai_assignments a
			JOIN oj_ai_assignment_targets t ON t.assignment_id=a.id AND t.learner_user_id=%d AND t.state='active'
			AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision
			JOIN oj_ai_worksheet_publications p ON p.public_id=a.worksheet_publication_public_id AND p.publication_hash=a.publication_hash AND p.state='active'
			WHERE " . Student_Assessment_Visibility::sql() . " AND a.state IN ('scheduled','open','closed') AND a.public_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')',
			array_merge( array( $student ), $ids )
		);
	}

	/**
	 * Read the active learner target and official native pointers.
	 *
	 * @param string $id id.
	 * @param int    $student student.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function target( string $id, int $student ): ?array {
		$rows = $this->rows(
			"SELECT t.*,s.public_id AS submission_public_id,s.state AS submission_state,
			s.official_revision_public_id,s.official_review_public_id,s.official_review_hash,s.submitted_at_utc
			FROM oj_ai_assignment_targets t JOIN oj_ai_assignments a ON a.id=t.assignment_id
			LEFT JOIN oj_ai_submissions s ON s.assignment_id=a.id AND s.learner_user_id=t.learner_user_id
			WHERE a.public_id=%s AND t.learner_user_id=%d AND t.state='active'
			AND t.target_type=a.context_type AND t.target_context_id=a.context_id
			AND t.target_context_revision=a.context_revision LIMIT 1",
			array( $id, $student )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Keep only the learners assigned in this distribution revision.
	 *
	 * @param string $id id.
	 * @param array  $students students.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function active_students( string $id, array $students ): array {
		if ( ! $students ) {
			return array(); }
		$ids = array_values( array_filter( array_column( $students, 'id' ), static fn ( $value ): bool => is_int( $value ) && $value > 0 ) );
		if ( ! $ids ) {
			return array(); }
		$rows   = $this->rows(
			"SELECT t.learner_user_id FROM oj_ai_assignment_targets t
			JOIN oj_ai_assignments a ON a.id=t.assignment_id WHERE a.public_id=%s AND t.state='active'
			AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision
			AND t.learner_user_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
			array_merge( array( $id ), $ids )
		);
		$active = array_map( 'intval', array_column( $rows, 'learner_user_id' ) );
		return array_values( array_filter( $students, static fn ( array $student ): bool => in_array( $student['id'], $active, true ) ) );
	}

	/**
	 * Verify and project the native confirmed grade, preserving zero and absence totals.
	 *
	 * @param array $assignment assignment.
	 * @param array $target target.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function official( array $assignment, array $target ): ?array {
		if ( empty( $target['official_revision_public_id'] ) ) {
			$repository = new WordPress_Non_Submission_Grade_Repository( $this->canonical, new Public_Id_Generator(), $this->db() );
			$limits     = $repository->published_limits( $assignment, $assignment );
			$grade      = $repository->verified_grade( $assignment['public_id'], $target['public_id'], $target, $limits );
			if ( ! $grade || 'confirmed' !== $grade['status'] ) {
				return null; }
			return array(
				'grade'    => array(
					'total'    => (float) $grade['score'],
					'maximum'  => (float) $grade['maximum_score'],
					'items'    => $grade['items'] ?? array(),
					'category' => $grade['category'],
					'memo'     => $grade['memo'],
				),
				'revision' => $target['non_submission_grade_hash'],
				'actor'    => $grade['actor_user_id'],
				'at'       => $grade['updated_at_utc'],
				'evidence' => array(
					'absence' => $grade['category'],
					'memo'    => $grade['memo'],
				),
			);
		}
		if ( empty( $target['official_review_public_id'] ) ) {
			return null; }
		$rows = $this->rows(
			"SELECT e.public_id AS evaluation_id,r.public_id AS result_id,v.created_by_user_id AS actor
			FROM oj_ai_submission_evaluation_reviews v JOIN oj_ai_submission_evaluations e ON e.id=v.submission_evaluation_id
			JOIN oj_ai_submission_evaluation_results r ON r.id=v.submission_evaluation_result_id
			JOIN oj_ai_submission_revisions sr ON sr.public_id=e.submission_revision_public_id
			JOIN oj_ai_submissions s ON s.id=sr.submission_id JOIN oj_ai_assignments a ON a.id=s.assignment_id
			WHERE v.public_id=%s AND v.content_hash=%s AND v.decision IN ('accepted','adjusted')
			AND a.public_id=%s AND s.learner_user_id=%d AND e.submission_revision_public_id=%s LIMIT 1",
			array( $target['official_review_public_id'], $target['official_review_hash'], $assignment['public_id'], (int) $target['learner_user_id'], $target['official_revision_public_id'] )
		);
		if ( ! $rows ) {
			throw new \RuntimeException( '확정 채점의 원본 연결을 확인할 수 없습니다.' ); }
		$row    = $rows[0];
		$detail = $this->evaluations->find_context( $row['evaluation_id'], $assignment['context_type'], $assignment['context_id'], $assignment['context_revision'], $row['result_id'] );
		if ( ! $detail || ! $detail['source']['submission_revision']['is_official']
			|| $detail['evaluation']['assignment']['id'] !== $assignment['public_id']
			|| (int) $detail['evaluation']['learner']['user_id'] !== (int) $target['learner_user_id'] ) {
			throw new \RuntimeException( '확정 채점과 현재 제출판이 다릅니다.' );
		}
		$reviews = array_values( array_filter( $detail['reviews'], static fn ( array $review ): bool => $review['is_official'] ) );
		if ( 1 !== count( $reviews ) || $reviews[0]['result_id'] !== $row['result_id'] ) {
			throw new \RuntimeException( '공식 채점판을 확인하세요.' ); }
		$review   = $reviews[0];
		$marks    = $review['score_decisions']['value']['items'] ?? array();
		$bindings = array_column( $detail['source']['bindings'], null, 'binding_key' );
		$items    = array();
		$sum      = 0;
		$seen     = array();
		foreach ( $marks as $mark ) {
			$key = $mark['binding_key'] ?? '';
			if ( ! isset( $bindings[ $key ] ) || isset( $seen[ $key ] ) ) {
				throw new \RuntimeException( '채점 항목 연결이 다릅니다.' ); }
			$points = Manage_Non_Submission_Grade::units( $mark['official_points'] );
			if ( $points > Manage_Non_Submission_Grade::units( $bindings[ $key ]['maximum_points'] ) ) {
				throw new \RuntimeException( '확정 점수 범위를 확인하세요.' ); }
			$seen[ $key ] = true;
			$sum         += $points;
			$items[]      = array(
				'id'      => $key,
				'score'   => (float) $mark['official_points'],
				'maximum' => (float) $bindings[ $key ]['maximum_points'],
				'source'  => $mark['source'],
				'reason'  => $mark['reason_note'] ?? $mark['reason_code'] ?? '',
			);
		}
		if ( count( $items ) !== count( $bindings ) || $sum !== Manage_Non_Submission_Grade::units( $review['official_score'] ) ) {
			throw new \RuntimeException( '확정 항목 점수와 총점이 다릅니다.' );
		}
		$approved_outputs = array();
		$feedbacks        = $detail['feedback'] ?? array();
		$latest_feedback  = $feedbacks ? $feedbacks[ array_key_last( $feedbacks ) ] : null;
		if ( $latest_feedback && 'approved' === $latest_feedback['state'] && 'student' === ( $latest_feedback['audience'] ?? '' ) && $latest_feedback['review_id'] === $review['id'] ) {
			$value = $latest_feedback['profile']['value'];
			$lines = array();
			foreach ( $value['criterion_feedback'] ?? array() as $feedback_item ) {
				$lines[] = ( $feedback_item['strength'] ?? '' ) . "\n" . ( $feedback_item['next_step'] ?? '' );
			}
			$lines[]                      = $value['overall_feedback'] ?? '';
			$lines[]                      = implode( "\n", $value['next_steps'] ?? array() );
			$approved_outputs['feedback'] = array(
				'body'     => trim( implode( "\n\n", $lines ) ),
				'data'     => $value,
				'revision' => $latest_feedback['hash'],
				'at'       => $latest_feedback['created_at_utc'],
			);
		}
		$note_rows = $this->rows(
			"SELECT n.student_note_public_id FROM oj_ai_student_note_revisions n
			JOIN oj_ai_submission_evaluation_reviews v ON v.id=n.submission_review_id
			WHERE v.public_id=%s AND n.state='approved'
			AND n.revision_no=(SELECT MAX(latest.revision_no) FROM oj_ai_student_note_revisions latest WHERE latest.student_note_public_id=n.student_note_public_id)
			ORDER BY n.id DESC LIMIT 1",
			array( $review['id'] )
		);
		if ( $note_rows ) {
			$query  = new WordPress_Student_Note_Query( $this->canonical, new \OJAI\Dashboard\Submission\Assessment\Domain\Student_Note_Output_Normalizer( $this->canonical ), null, $this->db() );
			$note   = $query->find_context( $note_rows[0]['student_note_public_id'], $assignment['context_type'], $assignment['context_id'], $assignment['context_revision'] );
			$latest = $note['revisions'][ array_key_last( $note['revisions'] ?? array() ) ] ?? null;
			if ( $latest && 'approved' === $latest['state'] && ! empty( $latest['content']['summary']['text'] ) ) {
				$approved_outputs['note'] = array(
					'body'     => $latest['content']['summary']['text'],
					'data'     => array( 'summary' => $latest['content']['summary'] ),
					'revision' => $latest['hash'] ?? $latest['id'],
					'actor'    => $latest['approved_by_user_id'] ?? null,
					'at'       => $latest['approved_at_utc'] ?? null,
				);
			}
		}
		$responses = array();
		foreach ( $detail['source']['responses'] as $response ) {
			$responses[] = array_intersect_key( $response, array_flip( array( 'response_id', 'label', 'position', 'kind', 'answer' ) ) );
		}
		$source_revision = $detail['source']['submission_revision'];
		return array(
			'submission'      => array(
				'schema'    => 'oj-ai.student-submission@1',
				'revision'  => array(
					'id'          => $source_revision['id'],
					'contentHash' => $source_revision['content_hash'] ?? '',
					'revisionNo'  => $source_revision['revision_no'] ?? null,
				),
				'responses' => $responses,
			),
			'approvedOutputs' => $approved_outputs,
			'evaluationId'    => $row['evaluation_id'],
			'grade'           => array(
				'total'   => (float) $review['official_score'],
				'maximum' => (float) $detail['source']['rubric']['total_points'],
				'items'   => $items,
			),
			'revision'        => $target['official_review_hash'],
			'actor'           => (int) $row['actor'],
			'at'              => $review['created_at_utc'],
			'evidence'        => array(
				'responses'  => $detail['source']['responses'],
				'submission' => $detail['source']['submission_revision'],
				'review'     => $review['id'],
			),
		);
	}

	/**
	 * Return the owned database connection.
	 *
	 * @return object
	 */
	private function db(): object {
		global $wpdb;
		return $this->database ?? $wpdb; }
	/**
	 * Execute an owned prepared read and fail on storage errors.
	 *
	 * @param string $sql sql.
	 * @param array  $args args.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	private function rows( string $sql, array $args ): array {
		$db       = $this->db();
		$prepared = $db->prepare( $sql, ...$args );
		if ( ! is_string( $prepared ) ) {
			throw new \RuntimeException( '평가 원본 조회를 준비하지 못했습니다.' ); }
		$db->last_error = '';
		$rows           = $db->get_results( $prepared, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $db->last_error ) {
			throw new \RuntimeException( '평가 원본을 조회하지 못했습니다.' ); }
		return $rows;
	}
}
