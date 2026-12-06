<?php
/**
 * Authorized worksheet contributions to the platform learning workspace.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Request, Context_Scope};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;
use OJAI\Dashboard\Reporting\Report\Infrastructure\Workspace_Assignments;

/** Resolve workspace rows only within the current actor's active groups. */
final class Learning_Workspace {
	/**
	 * Access policy supplied when the add-on connects.
	 *
	 * @var Access_Policy_Port_Interface|null
	 */
	private static ?Access_Policy_Port_Interface $policy = null;
	/**
	 * Native release publication guard.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $legacy_allowed = null;
	/**
	 * Bounded self-publication reader.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $publication_results = null;

	/**
	 * Bind the shared access policy for this request.
	 *
	 * @param Access_Policy_Port_Interface $policy Current policy.
	 * @param \Closure|null                $legacy_allowed Native release guard.
	 * @param \Closure|null                $publication_results Batch publication reader.
	 */
	public static function connect( Access_Policy_Port_Interface $policy, ?\Closure $legacy_allowed = null, ?\Closure $publication_results = null ): void {
		self::$policy              = $policy;
		self::$legacy_allowed      = $legacy_allowed;
		self::$publication_results = $publication_results;
	}

	/**
	 * Read the authorized workspace page without exposing dependency errors.
	 *
	 * @param array $q Platform workspace query.
	 * @return array
	 * @throws \RuntimeException When workspace authorization or retrieval fails.
	 */
	public static function query( array $q ): array {
		try {
			return self::authorized_page( $q );
		} catch ( \Throwable ) {
			throw new \RuntimeException( '활동지 작업공간을 조회하지 못했습니다.' );
		}
	}

	/**
	 * Resolve one worksheet assignment for a teacher's group preview.
	 *
	 * @param int    $actor Platform actor ID.
	 * @param int    $group Group ID.
	 * @param string $id    Assignment public ID.
	 * @return array|null
	 */
	public static function class_preview( int $actor, int $group, string $id ): ?array {
		$rows = self::authorized_page(
			array(
				'scope'     => 'resolve',
				'ref'       => 'worksheet:' . $id,
				'actor_id'  => $actor,
				'teacher'   => true,
				'group_ids' => array( $group ),
				'limit'     => 1,
			),
			true
		);
		return $rows[0] ?? null;
	}

	/**
	 * Match the caller to the signed-in actor and authorize each requested group.
	 *
	 * @param array $q       Platform workspace query.
	 * @param bool  $preview Whether to return the teacher preview projection.
	 * @return array
	 * @throws \RuntimeException When the group policy or its decision is unavailable.
	 */
	private static function authorized_page( array $q, bool $preview = false ): array {
		$actor = get_current_user_id();
		$scope = $q['scope'] ?? null;
		if ( ! $actor || $actor !== ( $q['actor_id'] ?? null )
			|| ! in_array( $scope, array( 'choices', 'resolve', 'assessments' ), true )
			|| ! is_bool( $q['teacher'] ?? null ) || ! is_array( $q['group_ids'] ?? null ) ) {
			return array();
		}
		$teacher = $q['teacher'];
		$groups  = array();
		foreach ( $q['group_ids'] as $group ) {
			if ( ! is_int( $group ) || $group < 1 || isset( $groups[ 'group:' . $group ] ) ) {
				continue;
			}
			$id = 'group:' . $group;
			if ( null === self::$policy ) {
				throw new \RuntimeException( 'Group authorization unavailable.' );
			}
			$grant = self::$policy->authorize(
				new Access_Policy_Request(
					$actor,
					$teacher ? 'console' : 'public',
					'page',
					'workspace.assignments',
					array( $teacher ? Caps::VIEW_REPORTS : Caps::PARTICIPATE ),
					new Context_Scope( 'group', $id, $teacher ? 'report' : 'participate', $teacher ? null : $actor ),
					null,
					true,
					'workspace-assignments'
				)
			);
			$c     = $grant->context();
			if ( $grant->status() >= 500 || $c?->is_unavailable() || ( $grant->is_allowed() && ! $c ) ) {
				throw new \RuntimeException( 'Group authorization unavailable.' );
			}
			if ( $grant->is_allowed() && $c?->is_allowed() && 'group' === $c->type() && $c->id() === $id && 'active' === $c->lifecycle_state() ) {
				$groups[ $id ] = $c->revision();
			}
		}
		return $groups ? ( new Workspace_Assignments( self::$legacy_allowed, self::$publication_results ) )->page( $q, $groups, $preview ) : array();
	}
}
