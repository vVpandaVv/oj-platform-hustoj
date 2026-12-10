<?php
/**
 * Assignment projections for the learning workspace.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Infrastructure;

use OJAI\Dashboard\Assessment\Project\Infrastructure\Worksheet_Gradebook_Mode;
use OJAI\Dashboard\Submission\Student\Infrastructure\Student_Assessment_Visibility;
use OJAI\Dashboard\Reporting\Report\Domain\Assignment_Report_Draft;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_Result_Query;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Non_Submission_Grade_Repository;
use OJAI\Dashboard\Submission\Student\Infrastructure\WordPress_Student_Assignment_Repository;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id_Generator;

/** Reads assignments and assessment states for the authorized group revisions. */
final class Workspace_Assignments {
	/**
	 * Bind optional accepted public result gateways.
	 *
	 * @param \Closure|null $legacy_allowed Native release guard.
	 * @param \Closure|null $publication_results Batch publication reader.
	 */
	public function __construct( private ?\Closure $legacy_allowed = null, private ?\Closure $publication_results = null ) {}
	/**
	 * Project a page using the caller role, publication and visibility policy.
	 *
	 * @param array $q Authorized workspace query.
	 * @param array $groups Allowed group IDs mapped to their current revisions.
	 * @param bool  $preview Include published student-facing response labels.
	 * @throws \RuntimeException If the assignment query fails.
	 */
	public function page( array $q, array $groups, bool $preview = false ): array {
		global $wpdb;
		$teacher        = $q['teacher'];
		$candidates     = $teacher && 'assessments' === $q['scope'] && 'gradebook_candidates' === ( $q['view'] ?? null );
		$selected       = $teacher && 'assessments' === $q['scope'] && 'gradebook_selected' === ( $q['view'] ?? null );
		$assessment     = 'assessments' === $q['scope'] && ! $candidates;
		$today          = $assessment && ! $teacher && 'today' === ( $q['view'] ?? null );
		$status_only    = $teacher && in_array( $q['view'] ?? null, array( 'submissions', 'teacher_today' ), true );
		$teacher_scores = $teacher && ! $status_only;
		$select         = 'a.public_id,a.title_snapshot,a.context_id,a.context_revision,a.due_at_utc,w.public_id AS worksheet';
		$from           = " FROM oj_ai_assignments a JOIN oj_ai_worksheet_publications p ON p.public_id=a.worksheet_publication_public_id
			AND p.publication_hash=a.publication_hash AND p.state='active'
			JOIN oj_ai_worksheets w ON w.id=p.worksheet_id";
		if ( ! $candidates ) {
			$from .= " JOIN oj_ai_assignment_targets t ON t.assignment_id=a.id AND t.state='active' AND t.learner_user_id>0
				AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision";
		}
		$where = array( "a.context_type='group'", "a.state IN ('scheduled','open','closed')" );
		if ( $teacher && ( 'choices' === $q['scope'] || ( 'resolve' === $q['scope'] && 'link_candidate' === ( $q['view'] ?? null ) ) ) ) {
			// Authoring archives apply to new links, not to an existing assignment or its grades.
			$where[] = "w.state <> 'archived' AND NOT EXISTS (
				SELECT 1 FROM oj_ai_assessment_project_worksheets m
				JOIN oj_ai_assessment_projects project ON project.id=m.project_id
				WHERE m.worksheet_id=w.id AND project.state='archived')";
		}
		if ( $preview ) {
			$select .= ',a.state AS assignment_state,a.opens_at_utc,a.closes_at_utc,a.publication_hash,p.content_hash,
				p.response_schema_schema,p.response_schema_version,p.response_schema_json,p.response_schema_hash';
		}
		$gradebook = $assessment && ! $today && ! $status_only;
		$args      = array();
		if ( $candidates || ( $gradebook && ! $selected ) ) {
			$from   .= " LEFT JOIN {$wpdb->options} gm ON gm.option_name=CONCAT(%s,HEX(w.public_id))";
			$args[]  = Worksheet_Gradebook_Mode::PREFIX;
			$default = "(gm.option_value='graded' OR (COALESCE(gm.option_value,'auto')='auto'
				AND (JSON_EXTRACT(p.grading_schema_json,'$.payload.bindings[0]') IS NOT NULL
					OR CAST(REPLACE(JSON_EXTRACT(p.grading_schema_json,'$.payload.rubric.total_points'),'\"','') AS DECIMAL(20,4))>0)))";
			if ( $candidates ) {
				// A column is a deployed assignment, even before it has any active student targets.
				$select .= ',CASE WHEN ' . $default . ' THEN 1 ELSE 0 END AS gradebook_default';
			} else {
				// Filter before pagination; an absent score does not make a worksheet writing-only.
				$where[] = $default;
			}
		}
		$conditions = array();
		foreach ( $groups as $id => $revision ) {
			$conditions[] = '(a.context_id=%s AND a.context_revision=%s)';
			array_push( $args, $id, $revision );
		}
		$where[] = '(' . implode( ' OR ', $conditions ) . ')';
		if ( ! $teacher ) {
			$where[] = Student_Assessment_Visibility::sql();
			$where[] = 't.learner_user_id=%d';
			$args[]  = $q['actor_id'];
			if ( ! $assessment ) {
				$select .= ',own.state AS own_state';
				$from   .= ' LEFT JOIN oj_ai_submissions own ON own.assignment_id=a.id AND own.learner_user_id=t.learner_user_id';
			}
		}
		$design = false;
		if ( 'resolve' === $q['scope'] || ! empty( $q['ref'] ) ) {
			if ( ! preg_match( '/^worksheet:(design:)?([0-9A-HJKMNP-TV-Z]{26})$/D', $q['ref'] ?? '', $m ) ) {
				return array();
			}
			$design  = 'design:' === $m[1];
			$where[] = $design ? 'w.public_id=%s' : 'a.public_id=%s';
			$args[]  = $m[2];
		}
		if ( $assessment ) {
			$select .= ',t.learner_user_id,a.state AS assignment_state,s.state AS submission_state,r.public_id AS submitted';
			if ( ! $today ) {
				$select .= ',e.public_id AS confirmed,l.public_id AS released';
			}
			if ( $teacher ) {
				$select .= ',p.grading_schema_hash,a.publication_hash,a.exception_policy_schema,a.exception_policy_version,a.exception_policy_hash,
					p.publication_hash AS published_hash,p.content_hash,p.grading_schema_schema,p.grading_schema_version,
					s.official_revision_public_id,t.public_id AS target,t.non_submission_grade_schema,t.non_submission_grade_version,
					t.non_submission_grade_hash';
				// An absence has no separate status column. Verify its hash-pinned snapshot before reporting it as confirmed.
				$absence = 's.official_revision_public_id IS NULL AND t.non_submission_grade_json IS NOT NULL';
				$select .= ",CASE WHEN $absence THEN a.exception_policy_json END AS exception_policy_json,
					CASE WHEN s.official_revision_public_id IS NULL THEN t.non_submission_grade_json END AS non_submission_grade_json";
				$select .= $status_only ? ",CASE WHEN $absence THEN p.grading_schema_json END AS grading_schema_json" : ',p.grading_schema_json';
			}
			if ( $teacher_scores ) {
				$select .= ',v.official_score,v.score_overrides_json,v.score_overrides_hash,
					CASE WHEN pv.decision=\'draft\' THEN pv.official_score
						WHEN pv.id IS NULL AND pr.abstained=0 AND pr.safety_flagged=0 THEN pr.candidate_score END AS draft_score,
					pr.maximum_score AS draft_maximum,pv.score_overrides_json AS draft_marks_json,pv.score_overrides_hash AS draft_marks_hash';
			}
			$from .= " LEFT JOIN oj_ai_submissions s ON s.assignment_id=a.id AND s.learner_user_id=t.learner_user_id
				LEFT JOIN oj_ai_submission_revisions r ON r.submission_id=s.id AND r.public_id=s.official_revision_public_id
				AND s.state IN ('submitted','auto_submitted','proxy_submitted','locked')";
			if ( ! $today ) {
				$from .= " LEFT JOIN oj_ai_submission_evaluation_reviews v ON v.public_id=s.official_review_public_id AND v.content_hash=s.official_review_hash
				AND v.decision IN ('accepted','adjusted') AND v.official_score IS NOT NULL
				LEFT JOIN oj_ai_submission_evaluations e ON e.id=v.submission_evaluation_id AND e.state='reviewed'
				AND e.submission_revision_public_id=r.public_id AND e.submission_revision_hash=r.content_hash
				LEFT JOIN oj_ai_submission_release_revisions l ON l.public_id=s.current_release_public_id AND l.content_hash=s.current_release_hash
				AND l.submission_evaluation_id=e.id AND l.submission_review_id=v.id AND l.state IN ('released','corrected')";
			}
			if ( $teacher_scores ) {
				// Drafts and rejections append a review without touching the evaluation. Rank both clocks before filtering state.
				$from .= " LEFT JOIN oj_ai_submission_evaluations pe ON s.official_review_public_id IS NULL AND s.official_review_hash IS NULL
					AND pe.id=(SELECT ev.id FROM oj_ai_submission_evaluations ev
						LEFT JOIN oj_ai_submission_evaluation_reviews last_decision ON last_decision.submission_evaluation_id=ev.id
						AND last_decision.review_no=(SELECT MAX(h.review_no) FROM oj_ai_submission_evaluation_reviews h WHERE h.submission_evaluation_id=ev.id)
						WHERE ev.submission_revision_public_id=r.public_id
						AND ev.submission_revision_hash=r.content_hash AND ev.worksheet_publication_public_id=p.public_id
						AND ev.publication_hash=p.publication_hash
						ORDER BY CASE WHEN last_decision.created_at_utc>ev.updated_at_utc THEN last_decision.created_at_utc ELSE ev.updated_at_utc END DESC,
						CASE WHEN ev.state='cancelled' THEN 1 ELSE 0 END DESC,
						CASE WHEN last_decision.created_at_utc>=ev.updated_at_utc THEN last_decision.id ELSE 0 END DESC,ev.public_id DESC LIMIT 1)
					AND pe.state='review_required'
					LEFT JOIN oj_ai_submission_evaluation_results pr ON pr.id=(SELECT MAX(res.id) FROM oj_ai_submission_evaluation_results res
						WHERE res.submission_evaluation_id=pe.id)
					LEFT JOIN oj_ai_submission_evaluation_reviews pv ON pv.submission_evaluation_id=pe.id AND pv.submission_evaluation_result_id=pr.id
						AND pv.review_no=(SELECT MAX(rev.review_no) FROM oj_ai_submission_evaluation_reviews rev WHERE rev.submission_evaluation_id=pe.id)";
			}
		}
		$sql    = 'SELECT ' . ( $assessment || $preview ? '' : 'DISTINCT ' ) . $select . $from . ' WHERE ' . implode( ' AND ', $where )
			. ' ORDER BY a.public_id' . ( $assessment ? ',t.learner_user_id' : '' ) . ' LIMIT %d OFFSET %d';
		$args[] = min( 100, max( 0, (int) ( $q['limit'] ?? 0 ) ) );
		$args[] = max( 0, (int) ( $q['offset'] ?? 0 ) );
		$rows   = Assignment_Report_Rows::read( $wpdb, $sql, $args );
		if ( null === $rows ) {
			throw new \RuntimeException( 'Assignment query failed.' );
		}
		$publications = ! $teacher && $assessment && ! $today && $this->publication_results
			? ( $this->publication_results )( (int) $q['actor_id'], array_values( array_unique( array_column( $rows, 'public_id' ) ) ) ) : array();
		$out          = array();
		$limits       = array();
		$repo         = null;
		foreach ( $rows as $r ) {
			$id  = $r['public_id'];
			$row = array(
				'ref'      => $design ? $q['ref'] : 'worksheet:' . $id,
				'title'    => $r['title_snapshot'],
				'kind'     => $gradebook || ( $candidates && $r['gradebook_default'] ) ? '평가지' : '활동지',
				'group_id' => (int) substr( $r['context_id'], 6 ),
				'url'      => ! $teacher ? '/oj-addons/oj-ai-dashboard/assignments/' . $id
					: ( $assessment || $candidates ? '/oj-console/addons/oj-ai-dashboard/reports?' . http_build_query(
						array(
							'assignment_id'    => $id,
							'worksheet_id'     => $r['worksheet'],
							'context_type'     => 'group',
							'context_id'       => $r['context_id'],
							'context_revision' => $r['context_revision'],
						)
					)
					: '/oj-addons/oj-ai-dashboard/assignment-previews/' . (int) substr( $r['context_id'], 6 ) . '/' . $id ),
			);
			if ( $r['due_at_utc'] ) {
				$row['due_at'] = get_date_from_gmt( $r['due_at_utc'] );
			}
			if ( $candidates ) {
				$row['gradebook_default'] = (bool) $r['gradebook_default'];
			}
			if ( $preview ) {
				$row['labels'] = ( new WordPress_Student_Assignment_Repository() )->published_response_labels( $r, gmdate( 'Y-m-d H:i:s' ) );
			}
			if ( ! $assessment && ! $teacher ) {
				$row['context'] = in_array( $r['own_state'], array( 'submitted', 'auto_submitted', 'proxy_submitted', 'locked' ), true )
					? '제출 완료' : ( null === $r['own_state'] ? '미제출' : '작성 중' );
			}
			if ( $assessment ) {
				$row['student_id'] = (int) $r['learner_user_id'];
				$past              = 'closed' === $r['assignment_state'] || ( $r['due_at_utc'] && $r['due_at_utc'] <= gmdate( 'Y-m-d H:i:s' ) );
				$row['state']      = $r['submitted'] ? 'submitted' : ( $past ? 'not_submitted' : ( $r['submission_state'] ? 'draft' : 'not_started' ) );
				if ( $status_only && $r['confirmed'] ) {
					$row['state'] = $r['released'] ? 'published' : 'confirmed';
				} elseif ( $teacher_scores && ( $r['confirmed'] || null !== $r['draft_score'] ) ) {
					$row['state'] = $r['confirmed'] ? ( $r['released'] ? 'published' : 'confirmed' ) : 'draft';
					$row['score'] = (float) ( $r['confirmed'] ? $r['official_score'] : $r['draft_score'] );
					$grading      = Assignment_Report_Draft::profile( $r, 'grading_schema' )['payload'];
					$labels       = array_column( $grading['bindings'], 'label', 'criterion_id' );
					$maximum      = $r['confirmed'] ? ( $grading['rubric']['total_points'] ?? null ) : $r['draft_maximum'];
					if ( is_numeric( $maximum ) ) {
						$row['max_score'] = (float) $maximum;
					}
					$key   = $r['confirmed'] ? 'score_overrides' : 'draft_marks';
					$marks = $r[ $key . '_json' ] ? Assignment_Report_Draft::profile( $r, $key )['items'] : array();
					foreach ( $marks as $mark ) {
						if ( isset( $labels[ $mark['criterion_id'] ] ) && is_numeric( $mark['official_points'] ?? null ) && is_numeric( $mark['maximum_points'] ?? null ) ) {
							$row['rubric'][] = array(
								'label'     => $labels[ $mark['criterion_id'] ],
								'score'     => (float) $mark['official_points'],
								'max_score' => (float) $mark['maximum_points'],
							);
						}
					}
				} elseif ( $teacher && ! $r['submitted'] && null === $r['official_revision_public_id']
					&& ( null !== $r['non_submission_grade_hash'] || null !== $r['non_submission_grade_json']
					|| null !== $r['non_submission_grade_version'] || null !== $r['non_submission_grade_schema'] ) ) {
					$repo          ??= new WordPress_Non_Submission_Grade_Repository( new Canonical_Json(), new Public_Id_Generator() );
					$limits[ $id ] ??= $repo->published_limits( $r, array( 'publication_hash' => $r['published_hash'] ) + $r );
					$grade           = $repo->verified_grade( $id, $r['target'], $r, $limits[ $id ] );
					if ( 'confirmed' === ( $grade['status'] ?? null ) ) {
						$row['state'] = 'confirmed';
						if ( $teacher_scores ) {
							$row['score']     = (float) $grade['score'];
							$row['max_score'] = (float) $grade['maximum_score'];
							$bindings         = array_column( $limits[ $id ]['bindings'], null, 'binding_key' );
							foreach ( $grade['items'] ?? array() as $item ) {
								$binding         = $bindings[ $item['binding_key'] ];
								$row['rubric'][] = array(
									'label'     => $binding['label'],
									'score'     => (float) $item['score'],
									'max_score' => (float) $binding['maximum_points'],
								);
							}
						}
					}
				} elseif ( ! $teacher && ! $today && ! empty( $publications[ $id ]['publicationManaged'] ) ) {
					$public = $publications[ $id ];
					if ( $public['published'] && is_array( $public['publication'] ?? null ) ) {
						$snapshot     = $public['publication'];
						$row['state'] = 'published';
						$row['url']   = $public['url'] ?? '/oj-addons/oj-ai-dashboard/assignment-results/' . rawurlencode( $id );
						if ( in_array( 'score', $snapshot['fields'] ?? array(), true ) && isset( $snapshot['score'] ) ) {
							$row['score']     = $snapshot['score']['total'];
							$row['max_score'] = $snapshot['score']['maximum'];
						}
						if ( in_array( 'rubric', $snapshot['fields'] ?? array(), true ) ) {
							foreach ( $snapshot['rubric'] ?? array() as $item ) {
								$row['rubric'][] = array(
									'label'     => $item['title'] ?? $item['id'],
									'score'     => $item['score'],
									'max_score' => $item['maximum'],
								); }
						}
					}
				} elseif ( ! $teacher && ! $today && $r['released'] ) {
					// Use the same integrity-checked public projection as the student's result screen.
					$result = ( new WordPress_Submission_Result_Query( new Canonical_Json(), null, $this->publication_results ? null : $this->legacy_allowed ) )->find_current_for_actor(
						$r['released'],
						$row['student_id'],
						array(
							'type'            => 'group',
							'id'              => $r['context_id'],
							'revision'        => $r['context_revision'],
							'label'           => $r['context_id'],
							'lifecycle_state' => 'active',
							'attributes'      => array(),
						)
					);
					if ( in_array( $result['state'] ?? '', array( 'released', 'corrected' ), true ) ) {
						$row['state'] = 'published';
						$row['url']   = '/oj-addons/oj-ai-dashboard/results/' . $r['released'];
						$score        = $result['projection']['score'];
						if ( 'hidden' !== $score['visibility'] ) {
							$row['score'] = (float) $score['total'];
						}
						if ( 'total_and_criteria' === $score['visibility'] ) {
							foreach ( $score['criteria'] as $item ) {
								$row['rubric'][] = array(
									'label'     => $item['label'],
									'score'     => (float) $item['points'],
									'max_score' => (float) $item['maximum_points'],
								);
							}
						}
					}
				}
				if ( ! isset( $row['max_score'] ) && ! empty( $row['rubric'] ) ) {
					$row['max_score'] = array_sum( array_column( $row['rubric'], 'max_score' ) );
				}
			}
			$out[] = $row;
		}
		return $out;
	}
}
