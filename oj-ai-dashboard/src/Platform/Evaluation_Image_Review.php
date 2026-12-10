<?php
/**
 * Private, request-bound image observations, separate from normalized grades.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Score_Output_Schema;

/** Model readability is a self-report, never proof of image quality or correctness. */
final class Evaluation_Image_Review {

	/**
	 * Keep only validated observations and the unchanged evaluation payload.
	 *
	 * @param array<string,mixed>|null $evaluation Existing evaluation output.
	 * @param array<string,mixed>      $metadata Private audit projection.
	 */
	private function __construct( private ?array $evaluation, private array $metadata ) {}

	/**
	 * Add a transport-only wrapper; never mutate the queued input or its digest.
	 *
	 * @param array<string,mixed>       $input Frozen input.
	 * @param list<array<string,mixed>> $images Authorized images.
	 * @return array<string,mixed>
	 * @throws Evaluation_Image_Failure The source contract is unavailable.
	 */
	public static function input( array $input, array $images ): array {
		$manifest = self::manifest( $images );
		$payload  = isset( $input['operation_payload'] ) ? $input['operation_payload'] : $input;
		$contract = $payload['output_contract'] ?? array();
		$schema   = $contract['json_schema'] ?? null;
		if ( ! is_array( $schema ) ) {
			if ( isset( $input['operation_payload'] ) ) {
				$schema = Submission_Score_Output_Schema::build(
					array_map( static fn ( array $binding ): string => (string) ( $binding['binding_ref'] ?? $binding['binding_key'] ), $payload['bindings'] ),
					array_column( $payload['evidence_catalog'] ?? array(), 'evidence_ref' ),
					$payload['subject']['evaluation_ref'],
					$payload['subject']['source_hash']
				);
			} else {
				$schema = self::worksheet_schema();
			}
		}
		// Existing #/$defs references must still resolve at the wrapper root.
		$definitions = $schema['$defs'] ?? array();
		unset( $schema['$defs'] );
		$choices = array();
		foreach ( $manifest as $image ) {
			$properties = array();
			foreach ( $image as $key => $value ) {
				$properties[ $key ] = array( 'const' => $value );
			}
			$choices[] = self::object(
				array_merge(
					$properties,
					array(
						'readable'    => array( 'type' => 'boolean' ),
						'status'      => array( 'enum' => array( 'readable', 'unreadable' ) ),
						'observation' => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 1000,
						),
					)
				)
			);
		}
		$wrapper = self::object(
			array(
				'evaluation'        => array( 'anyOf' => array( $schema, array( 'type' => 'null' ) ) ),
				'image_assessments' => array(
					'type'     => 'array',
					'items'    => array( 'anyOf' => $choices ),
					'minItems' => count( $manifest ),
					'maxItems' => count( $manifest ),
				),
			)
		);
		if ( array() !== $definitions ) {
			$wrapper['$defs'] = $definitions;
		}
		$payload['output_contract']       = array(
			'schema_id'           => 'oj_ai.image_evaluation_output',
			'schema_version'      => '1.0.0',
			'required_keys'       => array( 'evaluation', 'image_assessments' ),
			'evaluation_contract' => $contract,
			'json_schema'         => $wrapper,
		);
		$payload['image_review_contract'] = array(
			'schema_id'       => 'oj_ai.image_review',
			'schema_version'  => '1.0.0',
			'expected_images' => $manifest,
			'instruction'     => 'Return exactly evaluation and image_assessments at the root. All legacy evaluation-only output schema, prompt, required-key and policy instructions apply inside evaluation, never to the wrapper root; the original contract is output_contract.evaluation_contract. Report each supplied image in the given order with exact IDs, hash, purpose and position. Readability is your own observation, not a quality guarantee. If any image cannot be inspected, set readable=false, status=unreadable, explain why in observation and set evaluation=null. Never award zero points because an image cannot be read. Otherwise put the original evaluation result unchanged inside evaluation. Do not invent text citations from images.',
		);
		if ( isset( $input['operation_payload'] ) ) {
			$input['operation_payload'] = $payload;
			return $input;
		}
		return $payload;
	}

	/**
	 * Bind every observation to actual sent bytes, with exact membership and order.
	 *
	 * @param array<string,mixed>       $output Parsed provider response.
	 * @param list<array<string,mixed>> $images Actual transmitted images.
	 * @return self
	 * @throws Evaluation_Image_Failure The response is unbound, incomplete or malformed.
	 */
	public static function parse( array $output, array $images ): self {
		$canonical = new Canonical_Json();
		$raw_json  = json_encode( $output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve parsed provider numeric values; canonical audit data contains no floats.
		if ( strlen( $raw_json ) > 524288 || ! self::keys( $output, array( 'evaluation', 'image_assessments' ) ) ) {
			throw new Evaluation_Image_Failure( 'image_output_invalid' );
		}
		$manifest = self::manifest( $images );
		$rows     = $output['image_assessments'];
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) !== count( $manifest ) ) {
			throw new Evaluation_Image_Failure( 'image_output_invalid' );
		}
		$readable = true;
		foreach ( $rows as $position => $row ) {
			$expected = $manifest[ $position ];
			if ( ! is_array( $row ) || ! self::keys( $row, array_merge( array_keys( $expected ), array( 'readable', 'status', 'observation' ) ) ) ) {
				throw new Evaluation_Image_Failure( 'image_output_invalid' );
			}
			foreach ( $expected as $key => $value ) {
				if ( $row[ $key ] !== $value ) {
					throw new Evaluation_Image_Failure( 'image_output_invalid' );
				}
			}
			if ( ! is_bool( $row['readable'] ) || ( $row['readable'] ? 'readable' : 'unreadable' ) !== $row['status']
				|| ! is_string( $row['observation'] ) || '' === trim( $row['observation'] )
				|| 1 !== preg_match( '//u', $row['observation'] ) || mb_strlen( $row['observation'] ) > 1000
				|| 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $row['observation'] ) ) {
				throw new Evaluation_Image_Failure( 'image_output_invalid' );
			}
			$readable = $readable && $row['readable'];
		}
		$evaluation = $output['evaluation'];
		if ( ( null !== $evaluation && ( ! is_array( $evaluation ) || array_is_list( $evaluation ) ) ) || ( $readable && null === $evaluation ) ) {
			throw new Evaluation_Image_Failure( 'image_output_invalid' );
		}
		return new self(
			$evaluation,
			array(
				'schema_id'               => 'oj_ai.image_review',
				'schema_version'          => '1.0.0',
				'readability_basis'       => 'model_self_report',
				'manifest_sha256'         => hash( 'sha256', $canonical->encode( $manifest ) ),
				'transport_output_sha256' => hash( 'sha256', $raw_json ),
				'status'                  => $readable ? 'readable' : 'unreadable',
				'image_assessments'       => $rows,
			)
		);
	}

	/** Whether all images were reported readable. */
	public function readable(): bool {
		return 'readable' === $this->metadata['status'];
	}

	/**
	 * Return the existing grade payload, never the wrapper.
	 *
	 * @return array<string,mixed>
	 */
	public function evaluation(): array {
		return $this->evaluation ?? array();
	}

	/**
	 * Return private audit data without bytes or grade output.
	 *
	 * @return array<string,mixed>
	 */
	public function metadata(): array {
		return $this->metadata;
	}

	/**
	 * Return event-safe digest, count and state only.
	 *
	 * @return array<string,mixed>
	 */
	public function summary(): array {
		return array(
			'sha256' => hash( 'sha256', ( new Canonical_Json() )->encode( $this->metadata ) ),
			'count'  => count( $this->metadata['image_assessments'] ),
			'status' => $this->metadata['status'],
		);
	}

	/**
	 * Build the exact request-local manifest from authorized bytes.
	 *
	 * @param list<array<string,mixed>> $images Trusted transport images.
	 * @return list<array<string,mixed>>
	 * @throws Evaluation_Image_Failure Manifest integrity failed.
	 */
	private static function manifest( array $images ): array {
		if ( count( $images ) < 1 || count( $images ) > 4 ) {
			throw new Evaluation_Image_Failure( 'image_output_invalid' );
		}
		$manifest = array();
		$seen     = array();
		foreach ( $images as $position => $image ) {
			$bytes = is_string( $image['data'] ?? null ) ? base64_decode( $image['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Hash authorized image bytes; never execute decoded data.
			if ( ! is_string( $image['attachment_id'] ?? null ) || isset( $seen[ $image['attachment_id'] ] )
				|| ! is_string( $image['question_id'] ?? null ) || '' === $image['question_id']
				|| ! in_array( $image['purpose'] ?? null, array( 'problem', 'answer' ), true )
				|| $position !== ( $image['position'] ?? null ) || false === $bytes
				|| ! is_string( $image['sha256'] ?? null ) || ! hash_equals( hash( 'sha256', $bytes ), $image['sha256'] ) ) {
				throw new Evaluation_Image_Failure( 'image_output_invalid' );
			}
			$seen[ $image['attachment_id'] ] = true;
			$manifest[]                      = array(
				'attachment_id' => $image['attachment_id'],
				'question_id'   => $image['question_id'],
				'purpose'       => $image['purpose'],
				'sha256'        => $image['sha256'],
				'position'      => $position,
			);
		}
		return $manifest;
	}

	/**
	 * Check exact response keys.
	 *
	 * @param array<string,mixed> $value Object.
	 * @param array<int,string>   $keys Required keys.
	 * @return bool
	 */
	private static function keys( array $value, array $keys ): bool {
		$actual = array_keys( $value );
		sort( $actual );
		sort( $keys );
		return $actual === $keys;
	}

	/**
	 * Describe a closed object.
	 *
	 * @param array<string,mixed> $properties Properties.
	 * @return array<string,mixed>
	 */
	private static function object( array $properties ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Describe existing worksheet output; its normalizer owns semantic validation.
	 *
	 * @return array<string,mixed>
	 */
	private static function worksheet_schema(): array {
		$text       = array( 'type' => 'string' );
		$confidence = array( 'type' => array( 'number', 'string' ) );
		$evidence   = self::object(
			array(
				'anchor_type' => $text,
				'anchor_id'   => $text,
				'field'       => $text,
				'quote'       => $text,
			)
		);
		$dimension  = self::object(
			array(
				'dimension_key' => $text,
				'rating'        => $text,
				'confidence'    => $confidence,
				'summary'       => $text,
			)
		);
		$finding    = self::object(
			array(
				'dimension_key'  => $text,
				'severity'       => $text,
				'title'          => $text,
				'rationale'      => $text,
				'evidence'       => array(
					'type'     => 'array',
					'items'    => $evidence,
					'maxItems' => 3,
				),
				'recommendation' => $text,
				'confidence'     => $confidence,
			)
		);
		return self::object(
			array(
				'schema_id'      => array( 'const' => 'oj_ai.worksheet_quality_output' ),
				'schema_version' => array( 'const' => '1.0.0' ),
				'source_hash'    => $text,
				'status'         => array( 'enum' => array( 'completed', 'partial', 'abstained' ) ),
				'summary'        => $text,
				'abstain_reason' => array( 'type' => array( 'string', 'null' ) ),
				'dimensions'     => array(
					'type'     => 'array',
					'items'    => $dimension,
					'maxItems' => 12,
				),
				'findings'       => array(
					'type'     => 'array',
					'items'    => $finding,
					'maxItems' => 100,
				),
				'limitations'    => array(
					'type'     => 'array',
					'items'    => $text,
					'maxItems' => 20,
				),
			)
		);
	}
}
