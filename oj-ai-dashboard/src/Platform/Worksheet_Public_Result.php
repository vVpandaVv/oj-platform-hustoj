<?php
/**
 * Direct native student publication view.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

/** Reads only the immutable fields explicitly selected for this student. */
final class Worksheet_Public_Result {

	/**
	 * Display only the current student's explicitly published fields.
	 *
	 * @param array $result Authorized publication projection.
	 * @param array $context Exact authorized student context.
	 * @return string
	 * @throws \JsonException Rejects malformed context encoding.
	 */
	public static function html( array $result, array $context ): string {
		$back        = function_exists( 'home_url' ) ? home_url( '/oj-addons/oj-ai-dashboard/worksheets' ) : '/oj-addons/oj-ai-dashboard/worksheets';
		$html        = '<section class="ojp-workspace oj-ai-student-page oj-ai-student-result-page" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2"><a class="oj-ai-student-back ojp-button ojp-button--plain" href="' . self::escape( $back ) . '">활동지 목록</a><header class="ojp-workspace__header oj-ai-student-page__header"><h1>내 결과</h1></header>';
		$publication = $result['publication'] ?? null;
		if ( ! $publication ) {
			return $html . '<p role="status">아직 공개된 결과가 없습니다.</p></section>';
		}
		$html .= '<article class="oj-ai-native-report">';
		if ( isset( $publication['score'] ) ) {
			$html .= '<section><h2>점수</h2><p class="oj-ai-result-score">' . self::escape( $publication['score']['total'] ) . ' / ' . self::escape( $publication['score']['maximum'] ) . '점</p></section>';
		}
		if ( isset( $publication['rubric'] ) ) {
			$html .= '<section><h2>루브릭</h2><dl>';
			foreach ( $publication['rubric'] as $item ) {
				$html .= '<dt>' . self::escape( $item['title'] ?? $item['id'] ?? '평가 항목' ) . '</dt><dd>' . self::escape( $item['score'] ?? '미채점' ) . ' / ' . self::escape( $item['maximum'] ?? '' ) . '</dd>';
			}
			$html .= '</dl></section>';
		}
		foreach ( array(
			'feedback' => '선생님 피드백',
			'note'     => '선생님 관찰 기록',
			'report'   => '보고서',
		) as $kind => $label ) {
			$document = $publication[ $kind ] ?? null;
			if ( is_array( $document ) && is_string( $document['body'] ?? null ) ) {
				$html .= '<section><h2>' . $label . '</h2><p>' . nl2br( self::escape( $document['body'] ) ) . '</p>';
				if ( 'report' === $kind && true === ( $document['includeSubmission'] ?? false ) ) {
					$html .= '<h3>함께 공개된 내 제출물</h3>';
					foreach ( $document['submissionSnapshot']['payload']['responses'] ?? array() as $index => $response ) {
						$html .= '<h4>' . self::escape( $response['label'] ?? '문항 ' . ( $index + 1 ) ) . '</h4>' . Assessment_Report_Html::answer_html( $response['answer'] ?? null );
					}
				}
				$html .= '</section>';
			}
		}
		$html .= '</article>';
		if ( isset( $publication['report'] ) ) {
			$rest  = function_exists( 'rest_url' ) ? rest_url( 'oj-ai/v1/assessment-workflow/commands' ) : '/wp-json/oj-ai/v1/assessment-workflow/commands';
			$nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Throwing canonical context encoding also runs in framework-independent PDF/presentation tests.
			$html .= '<button type="button" class="oj-ai-student-primary ojp-button ojp-button--primary" data-worksheet-public-pdf data-report-revision="' . self::escape( $publication['report']['revision'] ) . '" data-api="' . self::escape( $rest ) . '" data-nonce="' . self::escape( $nonce ) . '" data-context="' . self::escape( json_encode( $context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) ) . '">보고서 PDF 다운로드</button><p data-worksheet-public-pdf-status role="status"></p>';
		}
		return $html . '</section>';
	}

	/**
	 * Escape a published plain-text value.
	 *
	 * @param mixed $value Published value.
	 * @return string
	 */
	private static function escape( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
