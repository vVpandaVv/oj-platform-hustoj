<?php
/**
 * UTF-8 export of the teacher's selected immutable assignment snapshot.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\ReportExport\Domain;

/** Formats a saved private report as plain text. */
final class Assignment_Report_Text {
	/**
	 * Render only the selected saved fields.
	 *
	 * @param string $title Assignment title.
	 * @param array  $saved Verified saved snapshot.
	 */
	public static function file( string $title, array $saved ): array {
		$fields = $saved['fields'];
		return array(
			'filename' => '배포보고서-' . $saved['id'] . '.txt',
			'text'     => implode(
				"\n\n",
				array(
					$title,
					'저장 시각 (UTC): ' . $saved['saved_at'],
					"활동 결과와 근거\n" . $fields['evidence'],
					"관찰한 점\n" . $fields['observations'],
					"다음 수업에서 보완할 점\n" . $fields['next_lesson'],
				)
			) . "\n",
		);
	}
}
