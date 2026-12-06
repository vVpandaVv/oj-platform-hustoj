<?php
/**
 * Bulk review/report page authorization and fixture rendering.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- CLI fixture reads the mask so enabled warnings fail the regression; no configuration is changed.
		if ( error_reporting() & $severity ) {
			throw new ErrorException( $message, 0, $severity, $file, $line );
		}
		return false;
	}
);

ob_start();
require __DIR__ . '/submission-feedback-workbench-g4-imp-04-s04.php';
ob_end_clean();

$policy = new G4_S04_Feedback_UI_Policy();
$html   = (string) g4_s04_feedback_ui_page( $policy, 'bulk-review-report' )->body();
foreach ( array( 'score', 'feedback', 'approve-feedback', 'note', 'release', 'print' ) as $action ) {
	g4_s04_feedback_ui_assert( str_contains( $html, 'data-workflow-bulk="' . $action . '" hidden disabled' ), 'Bulk action is missing or enabled before scope load.' );
}
g4_s04_feedback_ui_assert( str_contains( $html, 'data-review-role="workflow-dialog"' ), 'Confirmation must be discoverable.' );
g4_s04_feedback_ui_assert( str_contains( $html, 'data-review-role="workflow-student-work"><span>학생 작성 내용 포함</span>' ), 'Student originals must be an unchecked opt-in.' );
g4_s04_feedback_ui_assert( str_contains( $html, 'data-review-role="workflow-print-options" hidden' ), 'Original-work option is only shown for printing.' );
g4_s04_feedback_ui_assert( str_contains( $html, 'data-review-role="workflow-special-note"' ), 'Authorized users retain bulk special-note publication options.' );

$policy->denied_actions = array( 'submission.evaluation.review' );
$denied                 = (string) g4_s04_feedback_ui_page( $policy, 'bulk-review-denied' )->body();
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="score"' ), 'Denied score approval must not render.' );
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="approve-feedback"' ), 'Denied feedback approval must not render.' );
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="print"' ), 'Denied report printing must not render.' );
g4_s04_feedback_ui_assert( ! str_contains( $html, 'data-workflow-bulk="accept"' ) && ! str_contains( $html, 'data-workflow-bulk="teacher"' ), 'Score approval uses one standard button.' );
foreach ( array( '점수 일괄 승인', '피드백 일괄 승인', '특기사항 일괄 승인', '결과 일괄 공개', '학생별 보고서 출력', 'class="ojp-bulk-approve" role="toolbar" aria-label="일괄 처리"', 'ojp-bulk-approve__count' ) as $marker ) {
	g4_s04_feedback_ui_assert( str_contains( $html, $marker ), 'D-016 standard bulk control is missing: ' . $marker );
}
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="feedback"' ), 'Denied feedback request must not render.' );
$policy->denied_actions = array( 'submission.student_note.manage' );
$denied                 = (string) g4_s04_feedback_ui_page( $policy, 'bulk-note-denied' )->body();
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="note"' ), 'Denied special-note request must not render.' );
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="approve-note"' ), 'Denied special-note approval must not render.' );
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-review-role="workflow-special-note"' ), 'Bulk dialog must use the capability result, not an undefined variable or blanket true.' );
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-release-field="special-note"' ), 'Individual note publication also stays capability-gated.' );
$policy->denied_actions = array( 'submission.result.publish' );
$denied                 = (string) g4_s04_feedback_ui_page( $policy, 'bulk-release-denied' )->body();
g4_s04_feedback_ui_assert( ! str_contains( $denied, 'data-workflow-bulk="release"' ), 'Denied publication must not render a bulk release command.' );
g4_s04_feedback_ui_assert( str_contains( $html, 'data-review-role="workflow-release-options" hidden' ), 'Publication settings must remain hidden for other workflows.' );
restore_error_handler();

if ( '1' === getenv( 'OJAI_BULK_FIXTURE' ) ) {
	// This CLI-only fixture emits the production page, never a web response.
	fwrite( STDOUT, $html );
} else {
	fwrite( STDOUT, "Bulk review/report page contracts passed.\n" );
}
