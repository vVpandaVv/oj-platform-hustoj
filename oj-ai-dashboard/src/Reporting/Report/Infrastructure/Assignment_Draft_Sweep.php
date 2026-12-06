<?php
/**
 * Catch up both deadline-before-review and review-before-deadline on the existing minute hook.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Reporting\Report\Infrastructure;

use Closure;
use OJAI\Dashboard\Contracts\Module_Interface;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Context_Scope, Object_Scope};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Application\{Generate_Submission_Feedback_Command, Generate_Student_Note_Draft_Command};
use OJAI\Dashboard\Submission\Assessment\Domain\{Submission_Feedback_Input_Builder, Student_Note_Input_Builder};
use OJAI\Dashboard\Submission\Student\Infrastructure\Auto_Submit_Due_Worker_Module;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use Throwable;

/** Dispatches eligible draft jobs under the original teacher and context. */
final class Assignment_Draft_Sweep implements Module_Interface {
	/**
	 * Wire eligibility, authorization and the two draft dispatchers.
	 *
	 * @param Assignment_Draft_Candidates  $candidates Eligible review query.
	 * @param Access_Policy_Port_Interface $policy Teacher and context authorization.
	 * @param Closure                      $consented_route Current route consent check.
	 * @param Closure                      $feedback Feedback command dispatcher.
	 * @param Closure                      $note Student note command dispatcher.
	 * @param Canonical_Json               $canonical Command payload encoder.
	 */
	public function __construct(
		private Assignment_Draft_Candidates $candidates,
		private Access_Policy_Port_Interface $policy,
		private Closure $consented_route,
		private Closure $feedback,
		private Closure $note,
		private Canonical_Json $canonical
	) {}

	/** Attach the draft sweep to the existing minute hook. */
	public function register(): void {
		add_action( Auto_Submit_Due_Worker_Module::SWEEP_HOOK, array( $this, 'tick' ), 20 );
	}

	/** Advance the cursor only after a successful page. */
	public function tick(): void {
		try {
			$key   = 'oj_ai_assignment_draft_sweep_cursor';
			$after = $this->process( (int) get_option( $key, 0 ), gmdate( 'Y-m-d H:i:s' ) );
			update_option( $key, $after, false );
		} catch ( Throwable ) {
			// No private data in cron errors. The next sweep can resume from the same cursor.
			return;
		}
	}

	/**
	 * Dispatch missing drafts and return the next target cursor.
	 *
	 * @param int    $after Last processed target key.
	 * @param string $now Current UTC database time.
	 */
	public function process( int $after, string $now ): int {
		$page = $this->candidates->page( $after, $now );
		if ( ! $page || ! ( $this->consented_route )() ) {
			return 0;
		}
		foreach ( $page as $row ) {
			foreach ( array( Submission_Feedback_Input_Builder::OPERATION, Student_Note_Input_Builder::OPERATION ) as $operation ) {
				try {
					if ( ! $this->candidates->needed( $row, $operation ) ) {
						continue;
					}
					$is_note = Student_Note_Input_Builder::OPERATION === $operation;
					$context = new Context_Scope( $row['context_type'], $row['context_id'], $is_note ? Context_Scope::OPERATION_REPORT : Context_Scope::OPERATION_EVALUATE, null, $row['context_revision'] );
					$tag     = $this->candidates::correlation( $row );
					$grant   = $this->policy->authorize(
						new Access_Policy_Request(
							(int) $row['actor'],
							Access_Policy_Request::SHELL_CONSOLE,
							Access_Policy_Request::SURFACE_JOB,
							$is_note ? 'submission.student_note.generate' : 'submission.feedback.generate',
							array( Caps::VIEW_REPORTS, $is_note ? Caps::MANAGE_STUDENT_NOTES : Caps::REVIEW_ASSESSMENTS ),
							$context,
							new Object_Scope( Object_Scope::TYPE_EVALUATION, $row['evaluation'], $is_note ? 'report' : 'review', (string) $row['lock_version'], 'reviewed' ),
							true,
							$tag
						)
					);
					$obj     = $grant->object();
					$ctx     = $grant->context();
					if ( ! $grant->is_allowed() || ! $ctx?->is_allowed() || ! $obj?->is_allowed() || $ctx->type() !== $row['context_type']
						|| $ctx->id() !== $row['context_id'] || $ctx->revision() !== $row['context_revision'] || 'context_staff' !== $obj->actor_relation() ) {
						continue;
					}
					$class   = $is_note ? Generate_Student_Note_Draft_Command::class : Generate_Submission_Feedback_Command::class;
					$key     = hash( 'sha256', $operation . ':' . $row['evaluation'] . ':' . $tag );
					$command = new $class(
						(int) $row['actor'],
						$row['evaluation'],
						'auto-' . $key,
						$row['review'],
						$row['review_hash'],
						$key,
						$tag,
						$ctx->type(),
						$ctx->id(),
						$ctx->revision(),
						(string) $obj->current_revision(),
						(string) $obj->current_state(),
						$obj->actor_relation(),
						$this->canonical
					);
					( $is_note ? $this->note : $this->feedback )( $command );
				} catch ( Throwable ) {
					// One unavailable evaluation must not block the remaining students/operation.
					continue;
				}
			}
		}
		return 12 === count( $page ) ? (int) end( $page )['cursor_id'] : 0;
	}
}
