<?php
/**
 * Public OJ Platform AI execution adapter for worksheet evaluation.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Worksheet\Evaluation\Infrastructure;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskRequestV1;
use Closure;
use OJAI\Dashboard\Platform\Addon_Runtime_Bridge;
use OJAI\Dashboard\Platform\Evaluation_Image_Failure;
use OJAI\Dashboard\Platform\Evaluation_Images;
use OJAI\Dashboard\Platform\Evaluation_Image_Review;
use OJAI\Dashboard\Worksheet\Evaluation\Domain\Worksheet_Evaluation_Gateway_Result;
use OJAI\Dashboard\Worksheet\Evaluation\Domain\Worksheet_Evaluation_Routing_Snapshot;
use OJAI\Dashboard\Worksheet\Evaluation\Domain\Worksheet_Evaluation_Work_Item;
use OJAI\Dashboard\Worksheet\Evaluation\Port\Worksheet_Evaluation_Execution_Port_Interface;
use OJAI\Dashboard\Worksheet\Evaluation\Port\Worksheet_Evaluation_Source_Port_Interface;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public OJ Platform AI execution adapter for worksheet evaluation.
 */
final class Platform_Worksheet_Evaluation_Execution implements Worksheet_Evaluation_Execution_Port_Interface {
	/**
	 * Explicit original-image approval, separate from legacy text consent.
	 *
	 * @var Closure|null
	 */
	private ?Closure $image_consent;
	/**
	 * Initialize platform worksheet evaluation execution dependencies and state.
	 *
	 * @param Addon_Runtime_Bridge                            $runtime Runtime.
	 * @param Worksheet_Evaluation_Source_Port_Interface|null $sources Exact owned source.
	 * @param Evaluation_Images|null                          $images Private image transport.
	 * @param callable|null                                   $image_consent Original-image approval guard.
	 * @throws \Throwable An invalid callable was provided.
	 */
	public function __construct(
		private Addon_Runtime_Bridge $runtime,
		private ?Worksheet_Evaluation_Source_Port_Interface $sources = null,
		private ?Evaluation_Images $images = null,
		?callable $image_consent = null
	) {
		$this->image_consent = null === $image_consent ? null : Closure::fromCallable( $image_consent );
	}

	/**
	 * Snapshot.
	 *
	 * @param string $task_key Task key.
	 * @return Worksheet_Evaluation_Routing_Snapshot|null
	 */
	public function snapshot( string $task_key ): ?Worksheet_Evaluation_Routing_Snapshot {
		$gateway = $this->runtime->ai_tasks();
		if ( null === $gateway ) {
			return null;
		}
		try {
			$snapshot = $gateway->snapshot( $task_key );
			if ( ! $snapshot->isAvailable() || ! hash_equals( $task_key, $snapshot->taskKey() ) ) {
				return null;
			}
			return new Worksheet_Evaluation_Routing_Snapshot(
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
	 * Execute platform worksheet evaluation execution.
	 *
	 * @param Worksheet_Evaluation_Work_Item $item Item.
	 * @return Worksheet_Evaluation_Gateway_Result
	 */
	public function execute( Worksheet_Evaluation_Work_Item $item ): Worksheet_Evaluation_Gateway_Result {
		$gateway = $this->runtime->ai_tasks();
		if ( null === $gateway ) {
			return Worksheet_Evaluation_Gateway_Result::failure(
				'invalid_gateway_response',
				false,
				$this->fallback_correlation( $item, 'unavailable' ),
				0
			);
		}
		$started = hrtime( true );
		try {
			$images = $this->images( $item );
			if ( array() !== $images && ! $this->image_approved( $item ) ) {
				return Worksheet_Evaluation_Gateway_Result::failure( 'external_processing_not_approved', false, $this->fallback_correlation( $item, 'consent' ), $this->duration_ms( $started ) );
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
				return Worksheet_Evaluation_Gateway_Result::failure( 'external_processing_not_approved', false, $this->fallback_correlation( $item, 'consent' ), $this->duration_ms( $started ) );
			}
			if ( $result->isSuccessful() ) {
				$review = array() === $images ? null : Evaluation_Image_Review::parse( $result->output(), $images );
				if ( null !== $review && ! $review->readable() ) {
					return Worksheet_Evaluation_Gateway_Result::failure( 'image_unreadable', false, $result->correlationId(), $duration, null, $review );
				}
				$snapshot = $result->routingSnapshot();
				return Worksheet_Evaluation_Gateway_Result::success(
					null === $review ? $result->output() : $review->evaluation(),
					new Worksheet_Evaluation_Routing_Snapshot(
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
				return Worksheet_Evaluation_Gateway_Result::failure(
					'invalid_gateway_response',
					false,
					$this->fallback_correlation( $item, 'invalid' ),
					$duration
				);
			}
			return Worksheet_Evaluation_Gateway_Result::failure(
				$problem->code(),
				'addon_ai_task_failed' === $problem->code() && $problem->retryable(),
				$result->correlationId(),
				$duration,
				$this->safe_message( $problem->message() )
			);
		} catch ( Evaluation_Image_Failure $failure ) {
			return Worksheet_Evaluation_Gateway_Result::failure( $failure->reason(), false, $this->fallback_correlation( $item, 'image' ), $this->duration_ms( $started ) );
		} catch ( Throwable ) {
			return Worksheet_Evaluation_Gateway_Result::failure(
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
	 * @param Worksheet_Evaluation_Work_Item $item Trusted queued run.
	 * @return bool
	 */
	private function image_approved( Worksheet_Evaluation_Work_Item $item ): bool {
		return null !== $this->image_consent && ( $this->image_consent )( $item );
	}

	/**
	 * Resolve only images from the exact owned worksheet revision.
	 *
	 * @param Worksheet_Evaluation_Work_Item $item Leased source.
	 * @return list<array<string,mixed>>
	 * @throws \Throwable Source verification or image transport failed.
	 */
	private function images( Worksheet_Evaluation_Work_Item $item ): array {
		$media = array_filter(
			$item->input()['worksheet']['payload']['media'] ?? array(),
			static fn ( array $reference ): bool => in_array( $reference['kind'] ?? '', array( 'image', 'drawing' ), true )
		);
		if ( array() === $media ) {
			return array();
		}
		if ( null === $this->sources || null === $this->images ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		$source = $this->sources->find_owned( $item->actor_user_id(), $item->revision_id() );
		if ( null === $source ) {
			throw new Evaluation_Image_Failure( 'source_stale' );
		}
		return $this->images->worksheet( $item, $source );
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
	 * @param Worksheet_Evaluation_Work_Item $item Item.
	 * @param string                         $suffix Suffix.
	 * @return string
	 */
	private function fallback_correlation( Worksheet_Evaluation_Work_Item $item, string $suffix ): string {
		return 'worker:' . substr( hash( 'sha256', $item->run_id() . ':' . $item->attempt_no() . ':' . $suffix ), 0, 32 );
	}

	/**
	 * Safe message.
	 *
	 * @param string $message Message.
	 * @return string|null
	 */
	private function safe_message( string $message ): ?string {
		$message = trim( $message );
		if ( '' === $message || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message ) ) {
			return null;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 500 ) : substr( $message, 0, 500 );
	}
}
