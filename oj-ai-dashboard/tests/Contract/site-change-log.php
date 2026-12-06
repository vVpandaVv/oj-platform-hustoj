<?php
/**
 * D-013 phase 6b: site-policy changes reach the platform change log.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Autoloader;
use OJAI\Dashboard\Platform\Site_Change_Log;

$root     = dirname( __DIR__, 2 );
$platform = getenv( 'OJ_PLATFORM_SOURCE' );
$platform = $platform ? $platform : dirname( $root ) . '/oj-integration-rebuild/oj-platform';
define( 'ABSPATH', $root . '/' );
require $platform . '/src/Kernel/Autoloader.php';
Autoloader::register( $platform );
require $root . '/src/Core/Autoloader.php';
( new OJAI\Dashboard\Core\Autoloader( $root . '/src' ) )->register();

if ( ! interface_exists( Api\AddonSchoolGatewayV1::class ) ) {
	echo "SKIP site change log: platform without Addon API 1.14.\n";
	exit( 0 );
}

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

/** Records calls; validates keys like the platform. */
final class Ai_Fake_Change_Log implements Api\AddonSchoolGatewayV1 {
	/**
	 * Recorded site change rows.
	 *
	 * @var array
	 */
	public array $rows = array();

	/**
	 * Simulate an unavailable change log.
	 *
	 * @var bool
	 */
	public bool $fail = false;

	/**
	 * Use the default school in this site-scoped fixture.
	 *
	 * @param int $userId User identifier.
	 * @return array
	 */
	public function schoolKeysOf( int $userId ): array {
		return array( 0 );
	}

	/**
	 * Return the default school key.
	 *
	 * @param int $userId User identifier.
	 * @return int
	 */
	public function homeSchoolKey( int $userId ): int {
		return 0;
	}

	/**
	 * Do not grant school administration.
	 *
	 * @param int $userId User identifier.
	 * @param int $schoolKey School identifier.
	 * @return bool
	 */
	public function isSchoolAdmin( int $userId, int $schoolKey ): bool {
		return false;
	}

	/**
	 * Do not grant site operation privileges.
	 *
	 * @param int $userId User identifier.
	 * @return bool
	 */
	public function isSiteOperator( int $userId ): bool {
		return false;
	}

	/**
	 * No named school is configured.
	 *
	 * @param int $schoolKey School identifier.
	 * @return string
	 */
	public function schoolName( int $schoolKey ): string {
		return '';
	}

	/**
	 * Treat the fixture user as a member.
	 *
	 * @param int $userId User identifier.
	 * @param int $schoolKey School identifier.
	 * @return bool
	 */
	public function belongsTo( int $userId, int $schoolKey ): bool {
		return true;
	}

	/**
	 * Validate and record a site-wide policy change.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param string $label Change label.
	 * @param mixed  $before Previous value.
	 * @param mixed  $after Replacement value.
	 * @param bool   $sensitive Whether the values are sensitive.
	 * @return void
	 * @throws RuntimeException When the log is unavailable.
	 * @throws InvalidArgumentException When the key or label is invalid.
	 */
	public function recordSiteChange( int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false ): void {
		if ( $this->fail ) {
			throw new RuntimeException( 'outage' );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_.\-]{0,119}$/', $key ) || mb_strlen( $label ) > 80 || str_contains( $label, "\n" ) ) {
			throw new InvalidArgumentException( 'bad key or label: ' . $key );
		}
		$this->rows[] = compact( 'actorUserId', 'key', 'label', 'before', 'after', 'sensitive' );
	}

	/**
	 * Ignore school-specific events in the site log.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param int    $schoolKey School identifier.
	 * @param string $key Setting or log key.
	 * @param string $label Change label.
	 * @param mixed  $before Previous value.
	 * @param mixed  $after Replacement value.
	 * @return void
	 */
	public function recordSchoolChange( int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after ): void {}

	/**
	 * Use the supplied built-in school default.
	 *
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @param mixed  $builtIn Built-in default.
	 * @return Api\AddonSchoolDefaultV1
	 */
	public function schoolDefault( string $key, int $schoolKey, mixed $builtIn ): Api\AddonSchoolDefaultV1 {
		return new Api\AddonSchoolDefaultV1( 0, $builtIn );
	}

	/**
	 * Return the built-in value without a teacher override.
	 *
	 * @param string $key Setting or log key.
	 * @param int    $userId User identifier.
	 * @param int    $schoolKey School identifier.
	 * @param mixed  $builtIn Built-in default.
	 * @return Api\AddonTeacherDefaultV1
	 */
	public function teacherDefault( string $key, int $userId, int $schoolKey, mixed $builtIn ): Api\AddonTeacherDefaultV1 {
		return new Api\AddonTeacherDefaultV1( $builtIn, 0, null, false, false, 0, array() );
	}

	/**
	 * Return the synthetic school-default revision.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param string $label Change label.
	 * @param int    $schoolKey School identifier.
	 * @param mixed  $value Setting value.
	 * @return int
	 */
	public function saveSchoolDefault( int $actorUserId, string $key, string $label, int $schoolKey, mixed $value ): int {
		return 1;
	}

	/**
	 * Leave teacher defaults unchanged.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @param mixed  $value Setting value.
	 * @return void
	 */
	public function saveTeacherDefault( int $actorUserId, string $key, int $schoolKey, mixed $value ): void {}

	/**
	 * Leave the school default unchanged.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @return void
	 */
	public function returnToSchoolDefault( int $actorUserId, string $key, int $schoolKey ): void {}

	/**
	 * Leave the teacher override unchanged.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @return void
	 */
	public function restoreTeacherDefault( int $actorUserId, string $key, int $schoolKey ): void {}

	/**
	 * Report no default forks.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @return array
	 */
	public function defaultForkStatus( int $actorUserId, string $key, int $schoolKey ): array {
		return array();
	}

	/**
	 * Render no default banner.
	 *
	 * @param int    $userId User identifier.
	 * @param string $key Setting or log key.
	 * @param int    $schoolKey School identifier.
	 * @param mixed  $builtIn Built-in default.
	 * @param string $returnPath Return path.
	 * @return string
	 */
	public function teacherDefaultBannerHtml( int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath ): string {
		return '';
	}

	/**
	 * Reject unexpected shared-item registration.
	 *
	 * @param int         $creatorUserId Creator identifier.
	 * @param string      $itemType Shared item type.
	 * @param int         $itemId Shared item identifier.
	 * @param string|null $scope Sharing scope.
	 * @param int|null    $schoolKey School identifier.
	 * @return Api\AddonSharedItemV1
	 * @throws LogicException Always; the site log must not register shared items.
	 */
	public function registerShared( int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null ): Api\AddonSharedItemV1 {
		throw new LogicException( 'unused' );
	}

	/**
	 * Return no shared item.
	 *
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @return Api\AddonSharedItemV1|null
	 */
	public function sharedItem( string $itemType, int $itemId ): ?Api\AddonSharedItemV1 {
		return null;
	}

	/**
	 * Defer the shared-item view decision.
	 *
	 * @param int    $userId User identifier.
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @return bool|null
	 */
	public function canViewShared( int $userId, string $itemType, int $itemId ): ?bool {
		return null;
	}

	/**
	 * Defer the shared-item edit decision.
	 *
	 * @param int    $userId User identifier.
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @return bool|null
	 */
	public function canEditShared( int $userId, string $itemType, int $itemId ): ?bool {
		return null;
	}

	/**
	 * List no visible shared items.
	 *
	 * @param int    $userId User identifier.
	 * @param string $itemType Shared item type.
	 * @param int    $limit Page size.
	 * @param int    $offset Page offset.
	 * @return array
	 */
	public function visibleSharedIds( int $userId, string $itemType, int $limit = 200, int $offset = 0 ): array {
		return array();
	}

	/**
	 * Render no sharing panel.
	 *
	 * @param int    $viewerUserId Viewer identifier.
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @param string $returnPath Return path.
	 * @return string
	 */
	public function sharingPanelHtml( int $viewerUserId, string $itemType, int $itemId, string $returnPath ): string {
		return '';
	}

	/**
	 * Do not alter shared items.
	 *
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @return void
	 */
	public function forgetShared( string $itemType, int $itemId ): void {}

	/**
	 * Do not transfer shared items.
	 *
	 * @param int    $actorUserId Acting user.
	 * @param string $itemType Shared item type.
	 * @param int    $itemId Shared item identifier.
	 * @param int    $newCreatorUserId New creator identifier.
	 * @return void
	 */
	public function transferShared( int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId ): void {}
}

$activation = array(
	'operation'           => 'activate',
	'replayed'            => false,
	'retired_revision_id' => '01K00000000000000000000201',
	'revision'            => array(
		'revision_id'  => '01K00000000000000000000299',
		'revision_no'  => 3,
		'subject_type' => 'student_submission',
	),
);

// Older platform: nothing is recorded and nothing fails.
Site_Change_Log::use_gateway( null );
$check( false === Site_Change_Log::record_configuration( 'policy', 5, $activation ), 'Without the gateway nothing is recorded' );

$log = new Ai_Fake_Change_Log();
Site_Change_Log::use_gateway( $log );

$check( true === Site_Change_Log::record_configuration( 'policy', 5, $activation ), 'A policy activation is recorded' );
$row = $log->rows[0];
$check( 'policy.student_submission.active' === $row['key'] && 5 === $row['actorUserId'] && false === $row['sensitive'], 'Activation key and actor' );
$check( array( 'revision_id' => '01K00000000000000000000201' ) === $row['before'] && 3 === $row['after']['revision_no'], 'Activation records revision ids, not content' );
$check( str_contains( $row['label'], '평가 정책' ) && str_contains( $row['label'], '학생 제출물' ), 'Korean label names resource and subject' );

$check( false === Site_Change_Log::record_configuration( 'rubric', 5, array( 'replayed' => true ) + $activation ), 'Idempotent replays are not recorded twice' );
$created = array(
	'operation'           => 'create',
	'replayed'            => false,
	'retired_revision_id' => null,
	'revision'            => array(
		'revision_id'  => 'X1',
		'revision_no'  => 4,
		'subject_type' => 'worksheet_quality',
	),
);
$check( true === Site_Change_Log::record_configuration( 'review_rule', 5, $created ), 'A new draft revision is recorded' );
$check( 'review_rule.worksheet_quality.draft' === end( $log->rows )['key'] && 'draft' === end( $log->rows )['after']['state'], 'Draft key and state' );
$first_activation = array( 'retired_revision_id' => null ) + $activation;
$check( true === Site_Change_Log::record_configuration( 'rubric', 5, $first_activation ) && null === end( $log->rows )['before'], 'First activation has no previous revision' );
$check( false === Site_Change_Log::record_configuration( 'unknown', 5, $activation ), 'Unknown resources are ignored' );

$curriculum = array(
	'operation'  => 'update',
	'unchanged'  => false,
	'replayed'   => false,
	'curriculum' => array(
		'curriculum_id' => '01KCURRICULUM0000000000001',
		'title'         => '2022 개정 정보',
		'state'         => 'active',
		'lock_version'  => 2,
	),
);
$check( true === Site_Change_Log::record_curriculum( 'curriculum', 5, $curriculum ), 'A curriculum save is recorded' );
$check( 'curriculum.01kcurriculum0000000000001' === end( $log->rows )['key'], 'Public ids are lower-cased into a valid key' );
$check( false === Site_Change_Log::record_curriculum( 'curriculum', 5, array( 'unchanged' => true ) + $curriculum ), 'Unchanged saves are not recorded' );
$standard = array(
	'operation'            => 'create',
	'unchanged'            => false,
	'replayed'             => false,
	'achievement_standard' => array(
		'standard_public_id' => '01KSTD',
		'code'               => '[9정01-01]',
		'curriculum_id'      => '01KCUR',
		'lock_version'       => 0,
	),
);
$check( true === Site_Change_Log::record_curriculum( 'standard', 5, $standard ) && '[9정01-01]' === end( $log->rows )['after']['code'], 'An achievement standard save is recorded' );

$check( true === Site_Change_Log::record_consent( 'worksheet', 5, 'approve', null, 'hash-a', false ), 'Consent approval is recorded' );
$check( 'external_ai_consent.worksheet' === end( $log->rows )['key'] && 'approved' === end( $log->rows )['after']['state'], 'Consent key and state' );
$check( true === Site_Change_Log::record_consent( 'submission', 5, 'revoke', 'hash-b', null, false ) && 'not_approved' === end( $log->rows )['after']['state'], 'Consent revocation is recorded' );
$check( false === Site_Change_Log::record_consent( 'worksheet', 5, 'approve', null, 'hash-a', true ), 'Replayed consent commands are not recorded' );
$check( false === Site_Change_Log::record_consent( 'worksheet', 0, 'approve', null, 'hash-a', false ), 'No actor, no record' );

$count     = count( $log->rows );
$log->fail = true;
$check( false === Site_Change_Log::record_configuration( 'policy', 5, $activation ) && count( $log->rows ) === $count, 'A log outage never fails the saved change' );
Site_Change_Log::use_gateway( null );

printf( "Site change log contract passed (%d checks).\n", (int) $checks );
