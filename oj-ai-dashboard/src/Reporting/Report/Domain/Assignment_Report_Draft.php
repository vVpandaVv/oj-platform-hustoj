<?php
/**
 * Private teacher report projected only from the assigned publication and official rows.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Domain;

use UnexpectedValueException;

/** Builds teacher evidence from hash-verified assignment and submission snapshots. */
final class Assignment_Report_Draft {
	public const FIELDS = array( 'evidence', 'observations', 'next_lesson' );

	/**
	 * Verify the stored hash before decoding a source envelope.
	 *
	 * @param array  $row Snapshot columns.
	 * @param string $key Column prefix.
	 * @throws UnexpectedValueException If the bytes do not match the pinned hash.
	 * @throws \JsonException If the verified bytes are not JSON.
	 */
	public static function profile( array $row, string $key ): array {
		$json = $row[ $key . '_json' ];
		if ( ! is_string( $json ) || ! hash_equals( (string) $row[ $key . '_hash' ], hash( 'sha256', $json ) ) ) {
			throw new UnexpectedValueException( 'Report source integrity failure.' );
		}
		return json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
	}

	/**
	 * Render one response for plain-text evidence.
	 *
	 * @param array $item Published question definition.
	 * @param mixed $value Stored answer.
	 * @throws UnexpectedValueException For an unknown response kind.
	 */
	private static function answer( array $item, mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		switch ( $item['kind'] ) {
			case 'short_text':
			case 'long_text':
			case 'number':
				return (string) $value;
			case 'checkbox':
				return $value ? '예' : '아니요';
			case 'single_choice':
			case 'multiple_choice':
				$options = array_column( $item['constraints']['options'], 'label', 'option_id' );
				return implode( ', ', array_map( static fn ( $id ) => $options[ $id ] ?? $id, (array) $value ) );
			case 'table':
				return count( $value ) . '행';
			case 'drawing':
				return '그림 제출';
			case 'file_upload':
			case 'image_upload':
				return count( $value ) . '개 첨부';
		}
		throw new UnexpectedValueException( 'Unknown response kind.' );
	}

	/**
	 * Summarize official submissions and approved feedback in roster order.
	 *
	 * @param array    $assignment Pinned publication schemas and title.
	 * @param iterable $rows Active targets and official evidence.
	 */
	public static function build( array $assignment, iterable $rows ): string {
		$questions = self::profile( $assignment, 'response_schema' )['payload']['items'];
		$bindings  = self::profile( $assignment, 'grading_schema' )['payload']['bindings'];
		$criteria  = array_column( $bindings, 'label', 'criterion_id' );
		$counts    = array_fill_keys( array_keys( $criteria ), 0 );
		$students  = array();
		$missing   = 0;
		$confirmed = 0;
		foreach ( $rows as $row ) {
			$name = self::profile( $row, 'display_snapshot' )['display_name'];
			if ( null === $row['revision_id'] ) {
				++$missing;
				$students[] = $name . ' · 미제출';
				continue;
			}
			$reviewed = null !== $row['review_id'];
			$lines    = array( $name . ( $reviewed ? ' · 교사 확정' : ' · 제출 · 미확정' ) );
			$answers  = self::profile( $row, 'response' )['answers'];
			foreach ( $questions as $question ) {
				$text = self::answer( $question, $answers[ $question['response_id'] ] ?? null );
				if ( '' !== trim( $text ) ) {
					$lines[] = $question['label'] . ': ' . $text;
				}
			}
			if ( $reviewed ) {
				++$confirmed;
				if ( null !== $row['official_score'] ) {
					$lines[] = '확정 점수: ' . (float) $row['official_score'] . '점';
				}
				$seen = array();
				foreach ( null === $row['score_overrides_json'] ? array() : self::profile( $row, 'score_overrides' )['items'] as $mark ) {
					$id = $mark['criterion_id'];
					if ( isset( $criteria[ $id ] ) ) {
						$seen[ $id ] = true;
						$lines[]     = $criteria[ $id ] . ': ' . (float) $mark['official_points'] . ' / ' . (float) $mark['maximum_points'] . '점';
					}
				}
				foreach ( array_keys( $seen ) as $id ) {
					++$counts[ $id ];
				}
				if ( null !== $row['feedback_json'] ) {
					$lines[] = '승인 피드백: ' . self::profile( $row, 'feedback' )['overall_feedback'];
				}
				if ( null !== $row['note_json'] ) {
					$lines[] = '세부능력 및 특기사항: ' . self::profile( $row, 'note' )['summary']['text'];
				}
			}
			$students[] = implode( "\n", $lines );
		}
		$submitted = count( $students ) - $missing;
		$summary   = array(
			$assignment['title_snapshot'] . ' · 배포본 ' . $assignment['publication_no'],
			"제출 {$submitted}명 · 미제출 {$missing}명 · 확정 {$confirmed}명 · 제출 후 미확정 " . ( $submitted - $confirmed ) . '명',
		);
		foreach ( $counts as $id => $count ) {
			$summary[] = $criteria[ $id ] . ' · 기준별 확정 ' . $count . '명';
		}
		return implode( "\n", $summary ) . "\n\n" . implode( "\n\n", $students );
	}
}
