<?php
/**
 * Platform submission evaluation execution.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Submission\Assessment\Infrastructure;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
use Closure;
use OJAI\Dashboard\Platform\Addon_Runtime_Bridge;
use OJAI\Dashboard\Platform\Evaluation_Image_Failure;
use OJAI\Dashboard\Platform\Evaluation_Images;
use OJAI\Dashboard\Platform\Evaluation_Image_Review;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Gateway_Result;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Routing_Snapshot;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Work_Item;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Score_Input_Builder;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Evaluation_Execution_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Evaluation_Source_Port_Interface;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Platform submission evaluation execution.
 */
final class Platform_Submission_Evaluation_Execution implements Submission_Evaluation_Execution_Port_Interface {
	/**
	 * Explicit original-image consent, re-read for each transmission.
	 *
	 * @var Closure|null
	 */
	private ?Closure $image_consent;
	/**
	 * Initialize platform submission evaluation execution dependencies and state.
	 *
	 * @param Addon_Runtime_Bridge                             $runtime Runtime.
	 * @param Submission_Evaluation_Source_Port_Interface|null $sources Official sources.
	 * @param Submission_Score_Input_Builder|null              $inputs Frozen input verifier.
	 * @param Evaluation_Images|null                           $images Authorized image transport.
	 * @param callable|null                                    $image_consent Explicit image approval guard.
	 * @throws \Throwable An invalid callable was provided.
	 */
	public function __construct(
		private Addon_Runtime_Bridge $runtime,
		private ?Submission_Evaluation_Source_Port_Interface $sources = null,
		private ?Submission_Score_Input_Builder $inputs = null,
		private ?Evaluation_Images $images = null,
		?callable $image_consent = null
	) {
		$this->image_consent = null === $image_consent ? null : Closure::fromCallable( $image_consent );
	}

	/**
	 * Snapshot.
	 *
	 * @param string $task_key Task key.
	 * @return Submission_Evaluation_Routing_Snapshot|null
	 */
	public function snapshot( string $task_key ): ?Submission_Evaluation_Routing_Snapshot {
		$gateway = $this->runtime->ai_tasks();
		if ( null === $gateway ) {
			return null;
		}
		try {
			$snapshot = $gateway->snapshot( $task_key );
			if ( ! $snapshot->isAvailable() || ! hash_equals( $task_key, $snapshot->taskKey() ) ) {
				return null;
			}
			return new Submission_Evaluation_Routing_Snapshot(
				$snapshot->taskKey(),
				$snapshot->providerKey(),
				$snapshot->modelKey(),
				$snapshot->profileFingerprint(),
				$snapshot->routingRevision()
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Execute platform submission evaluation execution.
	 *
	 * @param Submission_Evaluation_Work_Item $item Item.
	 * @return Submission_Evaluation_Gateway_Result
	 */
	public function execute( Submission_Evaluation_Work_Item $item ): Submission_Evaluation_Gateway_Result {
		$gateway = $this->runtime->ai_tasks();
		if ( null === $gateway ) {
			return Submission_Evaluation_Gateway_Result::failure( 'invalid_gateway_response', false, $this->fallback_correlation( $item, 'unavailable' ), 0 );
		}
		$started = hrtime( true );
		try {
			$images = $this->images( $item );
			if ( array() !== $images && ! $this->image_approved( $item ) ) {
				return Submission_Evaluation_Gateway_Result::failure( 'external_processing_not_approved', false, $this->fallback_correlation( $item, 'consent' ), $this->duration_ms( $started ) );
			}
			$result   = $gateway->execute(
				new AddonAiTaskRequestV1(
					$item->task_key(),
					$item->contract_version(),
					$item->actor_user_id(),
					$item->run_idempotency_key(),
					array() === $images ? $item->input() : Evaluation_Image_Review::input( $item->input(), $images ),
					$images
				)
			);
			$duration = $this->duration_ms( $started );
			if ( array() !== $images && ! $this->image_approved( $item ) ) {
				return Submission_Evaluation_Gateway_Result::failure( 'external_processing_not_approved', false, $this->fallback_correlation( $item, 'consent' ), $this->duration_ms( $started ) );
			}
			if ( $result->isSuccessful() ) {
				$review = array() === $images ? null : Evaluation_Image_Review::parse( $result->output(), $images );
				if ( null !== $review && ! $review->readable() ) {
					return Submission_Evaluation_Gateway_Result::failure( 'image_unreadable', false, $result->correlationId(), $duration, $review );
				}
				$snapshot = $result->routingSnapshot();
				return Submission_Evaluation_Gateway_Result::success(
					null === $review ? $result->output() : $review->evaluation(),
					new Submission_Evaluation_Routing_Snapshot(
						$snapshot->taskKey(),
						$snapshot->providerKey(),
						$snapshot->modelKey(),
						$snapshot->profileFingerprint(),
						$snapshot->routingRevision()
					),
					$result->correlationId(),
					$duration,
					$review
				);
			}
			$problem = $result->problem();
			if (
				null === $problem
				|| ! in_array( $problem->code(), array( 'addon_ai_task_failed', 'addon_ai_task_unroutable' ), true )
				|| ! hash_equals( $problem->correlationId(), $result->correlationId() )
			) {
				return Submission_Evaluation_Gateway_Result::failure( 'invalid_gateway_response', false, $this->fallback_correlation( $item, 'invalid' ), $duration );
			}
			return Submission_Evaluation_Gateway_Result::failure(
				$problem->code(),
				'addon_ai_task_failed' === $problem->code() && $problem->retryable(),
				$result->correlationId(),
				$duration
			);
		} catch ( Evaluation_Image_Failure $failure ) {
			return Submission_Evaluation_Gateway_Result::failure( $failure->reason(), false, $this->fallback_correlation( $item, 'image' ), $this->duration_ms( $started ) );
		} catch ( Throwable ) {
			return Submission_Evaluation_Gateway_Result::failure(
				'invalid_gateway_response',
				false,
				$this->fallback_correlation( $item, 'exception' ),
				$this->duration_ms( $started )
			);
		}
	}

	/**
	 * Read current original-image approval for both sides of inference.
	 *
	 * @param Submission_Evaluation_Work_Item $item Trusted queued run.
	 * @return bool
	 */
	private function image_approved( Submission_Evaluation_Work_Item $item ): bool {
		return null !== $this->image_consent && ( $this->image_consent )( $item );
	}

	/**
	 * Rebuild the frozen text contract before attaching private images.
	 *
	 * @param Submission_Evaluation_Work_Item $item Leased source.
	 * @return list<array<string,mixed>>
	 * @throws \Throwable Source verification or image transport failed.
	 */
	private function images( Submission_Evaluation_Work_Item $item ): array {
		$payload = $item->input()['operation_payload'] ?? array();
		$media   = array_filter(
			$payload['worksheet_context']['blocks'] ?? array(),
			static fn ( array $block ): bool => in_array( $block['type'] ?? '', array( 'img', 'oj_ai_drawing', 'video' ), true )
		);
		if ( array() === ( $payload['artifacts'] ?? array() ) && array() === $media ) {
			return array();
		}
		if ( null === $this->sources || null === $this->inputs || null === $this->images ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		$source = $this->sources->find_official( $item->submission_id(), $item->revision_id() );
		if ( null === $source ) {
			throw new Evaluation_Image_Failure( 'source_stale' );
		}
		$input = $this->inputs->build(
			(string) ( $item->input()['operation_payload']['subject']['evaluation_ref'] ?? '' ),
			$item->submission_id(),
			$item->revision_id(),
			$source->official_revision(),
			$source->publication(),
			$source->configuration(),
			$source->artifact_representations()
		);
		if ( ! hash_equals( $item->input_digest(), $input->gateway_input_hash() ) ) {
			throw new Evaluation_Image_Failure( 'source_stale' );
		}
		return $this->images->submission( $item, $source, $input->artifact_references() );
	}

	/**
	 * Duration ms.
	 *
	 * @param int $started Started.
	 * @return int
	 */
	private function duration_ms( int $started ): int {
		return min( 300000, max( 0, (int) round( ( hrtime( true ) - $started ) / 1000000 ) ) );
	}

	/**
	 * Fallback correlation.
	 *
	 * @param Submission_Evaluation_Work_Item $item Item.
	 * @param string                          $suffix Suffix.
	 * @return string
	 */
	private function fallback_correlation( Submission_Evaluation_Work_Item $item, string $suffix ): string {
		return 'worker:' . substr( hash( 'sha256', $item->run_id() . ':' . $item->attempt_no() . ':' . $suffix ), 0, 32 );
	}
}
