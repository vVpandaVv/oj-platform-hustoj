<?php
/**
 * Private, bounded image transport for the two evaluation subjects.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use Throwable;
use OJAI\Dashboard\Security\Addon_Capabilities;
use OJAI\Dashboard\Security\Policy\Access_Policy_Request;
use OJAI\Dashboard\Security\Policy\Context_Scope;
use OJAI\Dashboard\Security\Policy\Object_Scope;
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Storage\Port\Private_File_Read_Port_Interface;
use OJAI\Dashboard\Storage\Port\Evaluation_Image_Metadata_Port_Interface;
use OJAI\Dashboard\Storage\Port\Worksheet_Asset_Lifecycle_Port_Interface;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Source;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Work_Item;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;
use OJAI\Dashboard\Worksheet\Evaluation\Domain\Worksheet_Evaluation_Source;
use OJAI\Dashboard\Worksheet\Evaluation\Domain\Worksheet_Evaluation_Work_Item;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads only references from an already verified immutable source. */
final class Evaluation_Images {
	public const MAXIMUM_IMAGES       = 4;
	public const MAXIMUM_BYTES        = 4194304;
	public const MAXIMUM_TOTAL_BYTES  = 8388608;
	public const MAXIMUM_PIXELS       = 20000000;
	public const MAXIMUM_TOTAL_PIXELS = 32000000;
	public const MAXIMUM_BASE64       = 12582912;

	/**
	 * Initialize private read and authorization boundaries.
	 *
	 * @param Private_File_Read_Port_Interface         $files Private storage.
	 * @param Worksheet_Asset_Lifecycle_Port_Interface $assets Worksheet metadata.
	 * @param Access_Policy_Port_Interface             $policy Current actor policy.
	 * @param Evaluation_Image_Metadata_Port_Interface $metadata Exact original-file metadata.
	 */
	public function __construct(
		private Private_File_Read_Port_Interface $files,
		private Worksheet_Asset_Lifecycle_Port_Interface $assets,
		private Access_Policy_Port_Interface $policy,
		private Evaluation_Image_Metadata_Port_Interface $metadata
	) {
	}

	/**
	 * Collect teacher worksheet images from a frozen revision.
	 *
	 * @param Worksheet_Evaluation_Work_Item $item Leased run.
	 * @param Worksheet_Evaluation_Source    $source Reauthorized source.
	 * @return list<array<string,mixed>>
	 * @throws \Throwable Source, authorization or image validation failed.
	 */
	public function worksheet( Worksheet_Evaluation_Work_Item $item, Worksheet_Evaluation_Source $source ): array {
		$this->authorize( $item );
		if ( $item->revision_id() !== $source->revision_id() || $item->source_hash() !== $source->source_hash() || $item->source_state() !== $source->state() ) {
			throw new Evaluation_Image_Failure( 'source_stale' );
		}
		$snapshots = array_column( $source->asset_snapshots(), null, 'asset_id' );
		$document  = $source->document()->document();
		$planned   = array();
		foreach ( $item->input()['worksheet']['payload']['media'] ?? array() as $media ) {
			$planned[ $media['node_id'] . ':' . $media['role'] ] = $media;
		}
		$images = $this->problem_images( $document['nodes'], $document['document_id'], $source->worksheet_id(), $snapshots, $planned );
		$this->authorize( $item );
		return $images;
	}

	/**
	 * Collect problem and official student answer images in stable order.
	 *
	 * @param Submission_Evaluation_Work_Item $item Leased run.
	 * @param Submission_Evaluation_Source    $source Exact official submission.
	 * @param list<array<string,mixed>>       $references Verified artifact reference map.
	 * @return list<array<string,mixed>>
	 * @throws \Throwable Source, authorization or image validation failed.
	 */
	public function submission( Submission_Evaluation_Work_Item $item, Submission_Evaluation_Source $source, array $references ): array {
		$this->authorize( $item );
		if ( $item->source_hash() !== $source->source_hash() || $item->revision_id() !== $source->official_revision_id()
			|| $item->source_lock_version() !== $source->lock_version() || $item->source_state() !== $source->state()
			|| $item->publication_id() !== $source->publication_id() || $item->publication_hash() !== $source->publication_hash()
			|| $item->context_type() !== $source->context_type() || $item->context_id() !== $source->context_id()
			|| $item->context_revision() !== $source->context_revision() ) {
			throw new Evaluation_Image_Failure( 'source_stale' );
		}
		$document = $source->publication()['student_document']['payload'];
		$images   = array();
		if ( $this->has_problem_images( $document['nodes'] ) ) {
			$owner  = $this->metadata->worksheet_owner( $source->publication_id(), $source->publication_hash() );
			$images = $this->problem_images( $document['nodes'], (string) ( $document['document_id'] ?? $source->publication_id() ), (string) $owner );
		}
		foreach ( $this->ordered_references( $item->input()['operation_payload'], $references ) as $reference ) {
			$row = $this->metadata->attachment( $item->submission_id(), $item->revision_id(), $reference['attachment_id'] );
			if ( null === $row || $row['attachment_id'] !== $reference['attachment_id'] || $row['response_key'] !== $reference['response_id']
				|| 'bound' !== $row['attachment_state'] || 'submission' !== $row['owner_type'] || $item->submission_id() !== $row['owner_public_id']
				|| 'submission_attachment' !== $row['purpose'] || $reference['source_hash'] !== $row['sha256']
				|| $row['attachment_hash'] !== $row['sha256'] || $row['attachment_mime'] !== $row['mime_type']
				|| (int) $row['attachment_size'] !== (int) $row['byte_size']
				|| (int) $row['attachment_creator'] < 1 || (int) $row['attachment_creator'] !== (int) $row['created_by_user_id'] ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			if ( ! str_starts_with( $row['mime_type'], 'image/' ) ) {
				continue;
			}
			$this->append( $images, $row, $reference['response_id'], $reference['attachment_id'], 'answer' );
			if ( $row !== $this->metadata->attachment( $item->submission_id(), $item->revision_id(), $reference['attachment_id'] ) ) {
				throw new Evaluation_Image_Failure( 'source_stale' );
			}
		}
		$this->authorize( $item );
		return $images;
	}

	/**
	 * Respect frozen response positions and each answer's original page order.
	 *
	 * @param array<string,mixed>       $payload Frozen provider payload.
	 * @param list<array<string,mixed>> $references Builder's identity-sorted private map.
	 * @return list<array<string,mixed>>
	 * @throws Evaluation_Image_Failure Missing, repeated or cross-response references.
	 */
	private function ordered_references( array $payload, array $references ): array {
		$by_ref = array();
		foreach ( $references as $reference ) {
			$key = $reference['artifact_ref'];
			if ( isset( $by_ref[ $key ] ) ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			$by_ref[ $key ] = $reference;
		}
		$provider_seen = array();
		foreach ( $payload['artifacts'] ?? array() as $artifact ) {
			$key = $artifact['artifact_ref'];
			if ( ! isset( $by_ref[ $key ] ) || isset( $provider_seen[ $key ] ) ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			foreach ( array( 'response_id', 'source_hash', 'representation_hash', 'kind', 'role' ) as $field ) {
				if ( $artifact[ $field ] !== $by_ref[ $key ][ $field ] ) {
					throw new Evaluation_Image_Failure( 'image_input_invalid' );
				}
			}
			$provider_seen[ $key ] = true;
		}
		if ( count( $provider_seen ) !== count( $by_ref ) ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		$responses = $payload['responses'] ?? array();
		usort( $responses, static fn ( array $left, array $right ): int => $left['position'] <=> $right['position'] );
		$ordered = array();
		$seen    = array();
		foreach ( $responses as $position => $response ) {
			if ( $position !== $response['position'] ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			$answer = $response['answer'];
			$refs   = in_array( $response['kind'], array( 'image_upload', 'file_upload' ), true ) ? ( $answer['artifacts'] ?? array() ) : array();
			if ( 'drawing' === $response['kind'] && isset( $answer['document_artifact'], $answer['preview_artifact'] ) ) {
				$refs = array( $answer['document_artifact'], $answer['preview_artifact'] );
			}
			if ( ! is_array( $refs ) || ! array_is_list( $refs ) ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			foreach ( $refs as $key ) {
				if ( ! is_string( $key ) || ! isset( $by_ref[ $key ] ) || isset( $seen[ $key ] ) || $response['response_id'] !== $by_ref[ $key ]['response_id'] ) {
					throw new Evaluation_Image_Failure( 'image_input_invalid' );
				}
				$seen[ $key ] = true;
				$ordered[]    = $by_ref[ $key ];
			}
		}
		if ( count( $ordered ) !== count( $references ) ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		return $ordered;
	}

	/**
	 * Detect image references without touching private storage.
	 *
	 * @param array<int,mixed> $nodes Verified document nodes.
	 * @return bool
	 */
	private function has_problem_images( array $nodes ): bool {
		foreach ( $nodes as $node ) {
			if ( ( isset( $node['asset_id'] ) && in_array( $node['type'] ?? '', array( 'img', 'oj_ai_drawing' ), true ) ) || isset( $node['poster_asset_id'] ) ) {
				return true;
			}
			if ( isset( $node['children'] ) && $this->has_problem_images( $node['children'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Collect only asset IDs present in the authorized document.
	 *
	 * @param array<int,mixed>         $nodes Document tree.
	 * @param string                   $question_id Containing response or document ID.
	 * @param string                   $owner Worksheet ID.
	 * @param array<string,array>|null $snapshots Current worksheet asset hashes, if present.
	 * @param array<string,array>|null $planned Queued image hashes by node and role.
	 * @return list<array<string,mixed>>
	 * @throws \Throwable An asset is stale, inaccessible or invalid.
	 */
	private function problem_images( array $nodes, string $question_id, string $owner, ?array $snapshots = null, ?array $planned = null ): array {
		new Public_Id( $owner );
		$images = array();
		foreach ( $nodes as $node ) {
			$question = (string) ( $node['response_id'] ?? $question_id );
			foreach ( array( 'asset_id', 'poster_asset_id' ) as $property ) {
				if ( ! isset( $node[ $property ] ) || ( 'asset_id' === $property && ! in_array( $node['type'] ?? '', array( 'img', 'oj_ai_drawing' ), true ) ) ) {
					continue;
				}
				$id  = (string) $node[ $property ];
				$row = $this->assets->find_by_public_id( $id );
				if ( null === $row || $id !== $row['public_id'] || 'worksheet' !== $row['owner_type'] || $owner !== $row['owner_public_id'] || 'worksheet_asset' !== $row['purpose']
					|| ( null !== $snapshots && ( ! isset( $snapshots[ $id ] ) || $snapshots[ $id ]['sha256'] !== $row['sha256'] || $snapshots[ $id ]['mime_type'] !== $row['mime_type'] ) ) ) {
					throw new Evaluation_Image_Failure( 'image_input_invalid' );
				}
				if ( null !== $planned ) {
					$expected = $planned[ $node['node_id'] . ':' . ( 'asset_id' === $property ? 'primary' : 'poster' ) ] ?? null;
					if ( null === $expected || $expected['sha256'] !== $row['sha256'] || $expected['mime_type'] !== $row['mime_type'] ) {
						throw new Evaluation_Image_Failure( 'source_stale' );
					}
				}
				$this->append( $images, $row, $question, $id, 'problem' );
				if ( $row !== $this->assets->find_by_public_id( $id ) ) {
					throw new Evaluation_Image_Failure( 'source_stale' );
				}
			}
			if ( isset( $node['children'] ) ) {
				foreach ( $this->problem_images( $node['children'], $question, $owner, $snapshots, $planned ) as $image ) {
					$images[] = $image;
					$this->limits( $images );
				}
			}
		}
		$this->limits( $images );
		return $images;
	}

	/**
	 * Append one integrity-checked and decoded image, never a URL.
	 *
	 * @param list<array<string,mixed>> $images Current images.
	 * @param array<string,mixed>       $row Trusted metadata.
	 * @param string                    $question Question/response ID.
	 * @param string                    $id Attachment or worksheet asset ID.
	 * @param string                    $purpose problem or answer.
	 * @throws \Throwable Private storage or image validation failed.
	 */
	private function append( array &$images, array $row, string $question, string $id, string $purpose ): void {
		new Public_Id( $question );
		new Public_Id( $id );
		$size = (int) ( $row['byte_size'] ?? 0 );
		$hash = (string) ( $row['sha256'] ?? '' );
		$mime = (string) ( $row['mime_type'] ?? '' );
		if ( 'ready' !== ( $row['state'] ?? null ) || 'clean' !== ( $row['scan_state'] ?? null ) || null !== ( $row['purged_at_utc'] ?? null )
			|| ( null !== ( $row['expires_at_utc'] ?? null ) && $row['expires_at_utc'] <= gmdate( 'Y-m-d H:i:s' ) )
			|| ! in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp' ), true ) || $size < 1 || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		foreach ( $images as $existing ) {
			if ( $id === $existing['attachment_id'] ) {
				if ( $hash !== $existing['sha256'] || $mime !== $existing['mime'] || $question !== $existing['question_id'] || $purpose !== $existing['purpose'] ) {
					throw new Evaluation_Image_Failure( 'image_input_invalid' );
				}
				return;
			}
		}
		if ( count( $images ) >= self::MAXIMUM_IMAGES || $size > self::MAXIMUM_BYTES ) {
			throw new Evaluation_Image_Failure( 'image_input_too_large' );
		}
		try {
			$path  = $this->files->readable_path( (string) $row['storage_key'], $hash );
			$bytes = @file_get_contents( $path, false, null, 0, $size + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded verified private local storage, never a remote URL.
		} catch ( Throwable ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		if ( ! is_string( $bytes ) || strlen( $bytes ) !== $size || ! hash_equals( $hash, hash( 'sha256', $bytes ) ) ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Decoder warnings must not expose private content.
		if ( false === $info || $mime !== $info['mime'] || $info[0] < 1 || $info[1] < 1 ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		if ( $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > self::MAXIMUM_PIXELS ) {
			throw new Evaluation_Image_Failure( 'image_input_too_large' );
		}
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			throw new Evaluation_Image_Failure( 'image_input_unavailable' );
		}
		$decoded = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reject corrupt images without emitting decoder diagnostics.
		if ( false === $decoded ) {
			throw new Evaluation_Image_Failure( 'image_input_invalid' );
		}
		unset( $decoded );
		$images[] = array(
			'mime'          => $mime,
			'data'          => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Public AI contract binary codec.
			'question_id'   => $question,
			'attachment_id' => $id,
			'purpose'       => $purpose,
			'sha256'        => $hash,
			'position'      => count( $images ),
		);
		$this->limits( $images );
	}

	/**
	 * Enforce one shared payload budget and zero-based ordering.
	 *
	 * @param list<array<string,mixed>> $images Current payload.
	 * @throws Evaluation_Image_Failure The transport budget was exceeded.
	 */
	private function limits( array &$images ): void {
		$total     = 0;
		$raw_total = 0;
		$unique    = array();
		$seen      = array();
		foreach ( $images as $image ) {
			$id = $image['attachment_id'] ?? null;
			if ( null !== $id && isset( $seen[ $id ] ) ) {
				$original = $unique[ $seen[ $id ] ];
				foreach ( array( 'mime', 'sha256', 'question_id', 'purpose' ) as $field ) {
					if ( $image[ $field ] !== $original[ $field ] ) {
						throw new Evaluation_Image_Failure( 'image_input_invalid' );
					}
				}
				continue;
			}
			$image['position'] = count( $unique );
			$total            += strlen( $image['data'] );
			$bytes             = base64_decode( $image['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Bound synthetic/authorized image bytes, never executable content.
			if ( false === $bytes ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			if ( strlen( $bytes ) > self::MAXIMUM_BYTES ) {
				throw new Evaluation_Image_Failure( 'image_input_too_large' );
			}
			$raw_total += strlen( $bytes );
			if ( null !== $id ) {
				$seen[ $id ] = count( $unique );
			}
			$unique[] = $image;
		}
		if ( count( $unique ) > self::MAXIMUM_IMAGES || $total > self::MAXIMUM_BASE64 || $raw_total > self::MAXIMUM_TOTAL_BYTES ) {
			throw new Evaluation_Image_Failure( 'image_input_too_large' );
		}
		$pixels = 0;
		foreach ( $unique as $image ) {
			$bytes = base64_decode( $image['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Inspect bounded image geometry, never execute it.
			$info  = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- No private decoder diagnostics in responses.
			if ( false === $info || $info[0] < 1 || $info[1] < 1 ) {
				throw new Evaluation_Image_Failure( 'image_input_invalid' );
			}
			$pixels += $info[0] * $info[1];
			if ( $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > self::MAXIMUM_PIXELS || $pixels > self::MAXIMUM_TOTAL_PIXELS ) {
				throw new Evaluation_Image_Failure( 'image_input_too_large' );
			}
		}
		$images = $unique;
	}

	/**
	 * Recheck the queued actor rather than the worker's login session.
	 *
	 * @param Worksheet_Evaluation_Work_Item|Submission_Evaluation_Work_Item $item Trusted queued actor and scope.
	 * @throws \Throwable Current object or context access is denied.
	 */
	private function authorize( Worksheet_Evaluation_Work_Item|Submission_Evaluation_Work_Item $item ): void {
		$student  = $item instanceof Submission_Evaluation_Work_Item;
		$context  = $student ? new Context_Scope( $item->context_type(), $item->context_id(), Context_Scope::OPERATION_EVALUATE, null, $item->context_revision() ) : null;
		$object   = $student
			? new Object_Scope( Object_Scope::TYPE_SUBMISSION, $item->submission_id(), 'evaluate', (string) $item->source_lock_version(), $item->source_state() )
			: new Object_Scope( Object_Scope::TYPE_WORKSHEET_REVISION, $item->revision_id(), 'edit', $item->revision_id(), $item->source_state() );
		$decision = $this->policy->authorize(
			new Access_Policy_Request(
				$item->actor_user_id(),
				Access_Policy_Request::SHELL_CONSOLE,
				Access_Policy_Request::SURFACE_JOB,
				$student ? 'submission.evaluation.execute' : 'worksheet.evaluation.execute',
				array( $student ? Addon_Capabilities::ASSESS_SUBMISSIONS : Addon_Capabilities::ASSESS_WORKSHEETS ),
				$context,
				$object,
				true,
				'images:' . substr( hash( 'sha256', $item->run_id() . ':' . $item->lease_token() ), 0, 32 )
			)
		);
		$resolved = $decision->object();
		if ( ! $decision->is_allowed() || null === $resolved || ( $student ? 'context_staff' : 'owner' ) !== $resolved->actor_relation()
			|| ( $student && ( (string) $item->source_lock_version() !== $resolved->current_revision() || $item->source_state() !== $resolved->current_state() ) ) ) {
			throw new Evaluation_Image_Failure( 'context_denied' );
		}
	}
}
