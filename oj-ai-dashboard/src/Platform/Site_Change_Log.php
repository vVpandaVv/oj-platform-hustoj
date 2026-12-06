<?php
/**
 * D-013 site-policy change log through the Addon API 1.14 school gateway.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends this add-on's site-policy changes (external AI consent, evaluation
 * policy, rubric, review rule and curriculum catalog) to 운영 › 변경 기록 so
 * the other site admins are notified. The add-on's own audit tables stay the
 * source of truth; the platform record is a notice. Older platforms without
 * the school gateway record nothing, and a log outage never fails the saved
 * change.
 */
final class Site_Change_Log {
	private const RESOURCE_LABELS = array(
		'policy'      => '평가 정책',
		'rubric'      => '평가 기준',
		'review_rule' => '검토 규칙',
	);

	private const SUBJECT_LABELS = array(
		'worksheet_quality'  => '활동지 품질',
		'student_submission' => '학생 제출물',
	);

	/**
	 * School gateway of the accepted runtime.
	 *
	 * @var AddonSchoolGatewayV1|null
	 */
	private static $schools = null;

	/**
	 * Capture the gateway from an accepted runtime context (null on older platforms).
	 *
	 * @param object $context Accepted add-on runtime context.
	 * @return void
	 */
	public static function connect( object $context ): void {
		if ( ! interface_exists( AddonSchoolRuntimeContextV1::class ) || ! $context instanceof AddonSchoolRuntimeContextV1 ) {
			return;
		}
		try {
			self::$schools = $context->schools();
		} catch ( Throwable ) {
			self::$schools = null;
		}
	}

	/**
	 * Test seam and reset.
	 *
	 * @param AddonSchoolGatewayV1|null $schools Gateway or null.
	 * @return void
	 */
	public static function use_gateway( ?AddonSchoolGatewayV1 $schools ): void {
		self::$schools = $schools;
	}

	/**
	 * Record one changed site-policy value.
	 *
	 * @param int    $actor_user_id Authenticated actor.
	 * @param string $key Setting key.
	 * @param string $label Korean one-line label.
	 * @param mixed  $before Value before.
	 * @param mixed  $after Value after.
	 * @param bool   $sensitive Hide values in the change log.
	 * @return bool Whether the platform accepted the record.
	 */
	public static function record( int $actor_user_id, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false ): bool {
		if ( null === self::$schools || $actor_user_id < 1 || $before === $after ) {
			return false;
		}
		try {
			self::$schools->recordSiteChange( $actor_user_id, strtolower( $key ), $label, $before, $after, $sensitive );
			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Record a created or activated assessment configuration revision.
	 *
	 * @param string              $resource_type policy, rubric or review_rule.
	 * @param int                 $actor_user_id Authenticated actor.
	 * @param array<string,mixed> $result Repository command result.
	 * @return bool
	 */
	public static function record_configuration( string $resource_type, int $actor_user_id, array $result ): bool {
		$revision = $result['revision'] ?? null;
		if ( ! empty( $result['replayed'] ) || ! is_array( $revision ) || ! isset( self::RESOURCE_LABELS[ $resource_type ] ) ) {
			return false;
		}
		$subject  = is_string( $revision['subject_type'] ?? null ) ? $revision['subject_type'] : '';
		$summary  = array(
			'revision_id' => (string) ( $revision['revision_id'] ?? '' ),
			'revision_no' => (int) ( $revision['revision_no'] ?? 0 ),
		);
		$base     = '활동지 평가 ' . self::RESOURCE_LABELS[ $resource_type ] . ' (' . ( self::SUBJECT_LABELS[ $subject ] ?? $subject ) . ')';
		$activate = 'activate' === ( $result['operation'] ?? '' );
		if ( $activate ) {
			$before = null === ( $result['retired_revision_id'] ?? null ) ? null : array( 'revision_id' => (string) $result['retired_revision_id'] );
			return self::record( $actor_user_id, $resource_type . '.' . $subject . '.active', $base . ' 적용 판', $before, $summary );
		}
		return self::record( $actor_user_id, $resource_type . '.' . $subject . '.draft', $base . ' 새 판', null, $summary + array( 'state' => 'draft' ) );
	}

	/**
	 * Record a saved curriculum or achievement standard.
	 *
	 * @param string              $resource_type curriculum or standard.
	 * @param int                 $actor_user_id Authenticated actor.
	 * @param array<string,mixed> $result Repository command result.
	 * @return bool
	 */
	public static function record_curriculum( string $resource_type, int $actor_user_id, array $result ): bool {
		$item = $result[ 'standard' === $resource_type ? 'achievement_standard' : 'curriculum' ] ?? null;
		if ( ! empty( $result['replayed'] ) || ! empty( $result['unchanged'] ) || ! is_array( $item ) ) {
			return false;
		}
		if ( 'standard' === $resource_type ) {
			$id = (string) ( $item['standard_public_id'] ?? '' );
			return self::record(
				$actor_user_id,
				'curriculum.standard.' . $id,
				'성취기준 목록 변경',
				null,
				array(
					'operation'     => (string) ( $result['operation'] ?? '' ),
					'code'          => (string) ( $item['code'] ?? '' ),
					'curriculum_id' => (string) ( $item['curriculum_id'] ?? '' ),
					'lock_version'  => (int) ( $item['lock_version'] ?? 0 ),
				)
			);
		}
		$id = (string) ( $item['curriculum_id'] ?? '' );
		return self::record(
			$actor_user_id,
			'curriculum.' . $id,
			'교육과정 목록 변경',
			null,
			array(
				'operation'    => (string) ( $result['operation'] ?? '' ),
				'title'        => mb_substr( (string) ( $item['title'] ?? '' ), 0, 120 ),
				'state'        => (string) ( $item['state'] ?? '' ),
				'lock_version' => (int) ( $item['lock_version'] ?? 0 ),
			)
		);
	}

	/**
	 * Record an external AI consent approval or revocation.
	 *
	 * @param string      $scope worksheet or submission.
	 * @param int         $actor_user_id Authenticated actor.
	 * @param string      $operation approve or revoke.
	 * @param string|null $before_hash Consent hash before.
	 * @param string|null $after_hash Consent hash after.
	 * @param bool        $replayed Idempotent replay.
	 * @return bool
	 */
	public static function record_consent( string $scope, int $actor_user_id, string $operation, ?string $before_hash, ?string $after_hash, bool $replayed ): bool {
		if ( $replayed ) {
			return false;
		}
		$label = 'submission' === $scope ? '외부 AI 전송 동의 (학생 제출물 평가)' : '외부 AI 전송 동의 (활동지 평가)';
		return self::record(
			$actor_user_id,
			'external_ai_consent.' . ( 'submission' === $scope ? 'submission' : 'worksheet' ),
			$label,
			null === $before_hash ? array( 'state' => 'not_approved' ) : array(
				'state'        => 'approved',
				'consent_hash' => $before_hash,
			),
			'approve' === $operation && null !== $after_hash ? array(
				'state'        => 'approved',
				'consent_hash' => $after_hash,
			) : array( 'state' => 'not_approved' )
		);
	}
}
