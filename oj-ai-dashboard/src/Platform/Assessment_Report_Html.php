<?php
/**
 * Immutable worksheet report serialization.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

/** Renders only the authorized report snapshot; no live/private source lookup. */
final class Assessment_Report_Html {
	/**
	 * Serialize only the authorized frozen report and optional submission.
	 *
	 * @param array $snapshot Authorized report DTO.
	 * @return string
	 * @throws \DomainException Rejects missing report content.
	 */
	public static function render( array $snapshot ): string {
		$report = $snapshot['report'] ?? array();
		if ( ! is_string( $report['body'] ?? null ) || '' === trim( $report['body'] ) ) {
			throw new \DomainException( '저장된 보고서 내용을 확인하세요.' );
		}
		$body = '<article class="oj-ai-native-report"><header><h1>' . self::escape( $snapshot['title'] ?? '활동지 평가 보고서' ) . '</h1>'
			. '<p>' . self::escape( $snapshot['studentName'] ?? '' ) . ' · ' . self::escape( $snapshot['worksheetTitle'] ?? '' ) . '</p>'
			. '<p>' . self::escape(
				array(
					'draft'     => '초안',
					'approved'  => '승인본',
					'published' => '학생 공개본',
				)[ $snapshot['version'] ?? 'approved' ]
			)
			. ' · 보고서 ' . self::escape( $report['revision'] ?? '' ) . '</p></header>'
			. '<section><h2>보고서</h2><p>' . nl2br( self::escape( $report['body'] ) ) . '</p></section>';
		if ( true === ( $report['includeSubmission'] ?? false ) && is_array( $report['submissionSnapshot'] ?? null ) ) {
			$attachment = $report['submissionSnapshot'];
			$payload    = $attachment['payload'] ?? $attachment;
			$body      .= '<section class="submission"><h2>학생 제출물</h2>';
			foreach ( $payload['responses'] ?? array() as $index => $response ) {
				$body .= '<h3>' . self::escape( $response['label'] ?? '문항 ' . ( $index + 1 ) ) . '</h3><div>'
					. self::answer( $response['answer'] ?? null ) . '</div>';
			}
			$body .= '</section>';
		}
		return '<!doctype html><html lang="ko"><head><meta charset="utf-8"><style>'
			. '@page{margin:20mm}body{font-family:"OJ Noto Sans KR",sans-serif;font-size:10pt;line-height:1.65;color:#202538}'
			. 'h1{font-size:19pt}h2{font-size:14pt}h3{font-size:11pt}p{white-space:normal;overflow-wrap:break-word}'
			. 'header{border-bottom:1px solid #d6dde7;margin-bottom:18pt}.submission{border-top:1px solid #d6dde7;margin-top:20pt}'
			. 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #d6dde7;padding:5pt;text-align:left}'
			. '</style></head><body>' . $body . '</article></body></html>';
	}

	/**
	 * Render an answer using the same allowlist as the PDF serializer.
	 *
	 * @param mixed $answer Frozen student answer.
	 * @return string
	 */
	public static function answer_html( mixed $answer ): string {
		return self::answer( $answer );
	}

	/**
	 * Serialize student text, choices and tables without executing markup.
	 *
	 * @param mixed $answer Frozen answer.
	 * @return string
	 */
	private static function answer( mixed $answer ): string {
		if ( null === $answer || '' === $answer ) {
			return '<p>미작성</p>';
		}
		if ( is_array( $answer ) ) {
			if ( isset( $answer['rows'] ) && is_array( $answer['rows'] ) ) {
				$body = '<table><tbody>';
				foreach ( $answer['rows'] as $row ) {
					$body .= '<tr>';
					foreach ( $row['cells'] ?? $row as $cell ) {
						$body .= '<td>' . self::answer( is_array( $cell ) ? ( $cell['value'] ?? $cell['text'] ?? $cell ) : $cell ) . '</td>';
					}
					$body .= '</tr>';
				}
				return $body . '</tbody></table>';
			}
			$text = array();
			foreach ( $answer as $key => $value ) {
				if ( in_array( $key, array( 'text', 'label', 'value', 'selected', 'filename', 'original_name' ), true ) || is_int( $key ) ) {
					$text[] = self::answer( $value );
				}
			}
			return $text ? implode( '', $text ) : '<p>첨부 자료 · 원본 활동지에서 확인</p>';
		}
		return '<p>' . nl2br( self::escape( is_bool( $answer ) ? ( $answer ? '선택함' : '선택하지 않음' ) : $answer ) ) . '</p>';
	}

	/**
	 * Escape all snapshot content at the output boundary.
	 *
	 * @param mixed $value Plain value.
	 * @return string
	 */
	private static function escape( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
