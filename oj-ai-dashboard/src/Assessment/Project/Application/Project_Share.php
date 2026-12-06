<?php
/**
 * Project and worksheet providers for assessment sharing.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Assessment\Project\Application;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1;
use DomainException;
use OJAI\Dashboard\Assessment\Project\Domain\Project_Configuration;
use OJAI\Dashboard\Assessment\Project\Infrastructure\Share_Transaction;
use OJAI\Dashboard\Assessment\Project\Infrastructure\Worksheet_Gradebook_Mode;
use OJAI\Dashboard\Assessment\Project\Infrastructure\WordPress_Project_Repository;
use OJAI\Dashboard\Storage\Application\{Read_Worksheet_Asset_Content, Stage_Worksheet_Asset, Stage_Worksheet_Asset_Command};
use OJAI\Dashboard\Worksheet\Authoring\Application\{Create_Worksheet, Create_Worksheet_Command, Read_Worksheets, Save_Worksheet_Draft, Save_Worksheet_Draft_Command};
use OJAI\Dashboard\Worksheet\Authoring\Domain\{Canonical_Json, Public_Id_Generator, Worksheet_Document_Id_Rewriter, Worksheet_Preparation};

/** Exports pinned worksheet revisions and imports independent teacher-owned copies. */
final class Project_Share {
	/**
	 * Connect the share providers to the existing project, worksheet and asset services.
	 *
	 * @param \Closure                     $can_manage Management capability check for the given actor.
	 * @param WordPress_Project_Repository $projects Project and revision store.
	 * @param Read_Worksheets              $worksheets Worksheet revision reader.
	 * @param Create_Worksheet             $create Worksheet draft creator.
	 * @param Save_Worksheet_Draft         $save Worksheet draft writer.
	 * @param Read_Worksheet_Asset_Content $assets Revision-scoped asset reader.
	 * @param Stage_Worksheet_Asset        $stage Imported worksheet asset writer.
	 * @param Public_Id_Generator          $ids Generator for new local identities.
	 * @param Canonical_Json               $canonical Command payload encoder.
	 */
	public function __construct(
		private \Closure $can_manage,
		private WordPress_Project_Repository $projects,
		private Read_Worksheets $worksheets,
		private Create_Worksheet $create,
		private Save_Worksheet_Draft $save,
		private Read_Worksheet_Asset_Content $assets,
		private Stage_Worksheet_Asset $stage,
		private Public_Id_Generator $ids,
		private Canonical_Json $canonical
	) {}

	/**
	 * Register the project and single-worksheet callbacks with the host.
	 *
	 * @param array $providers Existing share providers.
	 * @return array Providers keyed by share type.
	 */
	public function register( array $providers ): array {
		$providers['oj-ai-dashboard'] = array(
			'can_import' => array( $this, 'allowed' ),
			'export'     => array( $this, 'download' ),
			'import'     => array( $this, 'restore' ),
		);
		$providers['oj-ai-worksheet'] = array(
			'can_import'         => array( $this, 'allowed' ),
			'export'             => array( $this, 'download_sheet' ),
			'import'             => fn( int $actor, array $data, array $files ): array => $this->restore( $actor, $data, $files, true ),
			'workspace_provider' => 'oj-ai-dashboard',
			'from_workspace'     => static fn( int $actor, string $ref ): ?string => preg_match( '/\Aworksheet:(design:)?[0-9A-HJKMNP-TV-Z]{26}\z/D', $ref ) ? $ref : null,
			'to_workspace'       => static fn( int $actor, array $result ): string => 'worksheet:design:' . $result['ref'],
		);
		return $providers;
	}

	/**
	 * Check whether an authenticated actor may manage worksheet shares.
	 *
	 * @param int $actor User ID.
	 * @return bool Whether the actor may manage shares.
	 */
	public function allowed( int $actor ): bool {
		return $actor > 0 && ( $this->can_manage )( $actor );
	}

	/**
	 * Export a project with its worksheet-pinned revisions.
	 *
	 * @param int    $actor User ID.
	 * @param string $ref Project public ID.
	 * @return array Project title, portable definition and attachment bytes.
	 * @throws DomainException When the actor cannot export or the package is invalid.
	 */
	public function download( int $actor, string $ref ): array {
		if ( ! $this->allowed( $actor ) ) {
			throw new DomainException( '평가를 관리할 권한이 필요합니다.' );
		}
		$project = $this->projects->read( $actor, $ref );
		return $this->package( $actor, $project );
	}

	/**
	 * Export a design revision or the revision and rubric pinned by a deployment.
	 *
	 * @param int    $actor User ID.
	 * @param string $ref Workspace reference for the design or deployment.
	 * @return array Worksheet package for the resolved revision.
	 * @throws DomainException When access, revision identity or rubric integrity cannot be verified.
	 */
	public function download_sheet( int $actor, string $ref ): array {
		global $wpdb;
		if ( ! $this->allowed( $actor ) || ! preg_match( '/\Aworksheet:(design:)?([0-9A-HJKMNP-TV-Z]{26})\z/D', $ref, $m ) ) {
			throw new DomainException( '공유할 활동지를 확인하세요.' );
		}
		if ( 'design:' === $m[1] ) {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the current owner and draft revision at export time.
				$wpdb->prepare(
					'SELECT public_id AS worksheet_id, current_revision_public_id AS revision_id FROM oj_ai_worksheets WHERE public_id=%s AND owner_user_id=%d',
					$m[2],
					$actor
				),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck deployment and worksheet ownership against the pinned publication.
				$wpdb->prepare(
					'SELECT w.public_id AS worksheet_id,r.public_id AS revision_id,p.public_id AS publication,p.grading_schema_json,p.grading_schema_hash FROM oj_ai_assignments a
				JOIN oj_ai_worksheet_publications p ON p.public_id=a.worksheet_publication_public_id AND p.publication_hash=a.publication_hash
				JOIN oj_ai_worksheet_revisions r ON r.id=p.worksheet_revision_id AND r.worksheet_id=p.worksheet_id
				JOIN oj_ai_worksheets w ON w.id=p.worksheet_id WHERE a.public_id=%s AND a.created_by_user_id=%d AND w.owner_user_id=%d',
					$m[2],
					$actor,
					$actor
				),
				ARRAY_A
			);
		}
		if ( ! $row ) {
			throw new DomainException( '교사가 소유한 활동지 판을 이 배포본에서 확인할 수 없습니다.' );
		}
		$source  = $this->worksheets->revision( $actor, $row['revision_id'] );
		$pin     = $source['teacher_document']['settings']['assessment_project'] ?? null;
		$project = null;
		if ( is_array( $pin ) && is_string( $pin['project_id'] ?? null ) && is_string( $pin['revision_id'] ?? null ) ) {
			$project = $this->projects->read( $actor, $pin['project_id'], $pin['revision_id'] );
			if ( ( $pin['content_hash'] ?? null ) !== $project['content_hash'] ) {
				throw new DomainException( '활동지에 고정된 평가 기준의 판을 확인할 수 없습니다.' );
			}
		}
		if ( isset( $row['publication'] ) ) {
			$raw    = (string) $row['grading_schema_json'];
			$rubric = json_decode( $raw, true )['payload']['rubric'] ?? null;
			if ( ! hash_equals( (string) $row['grading_schema_hash'], hash( 'sha256', $raw ) )
				|| ! preg_match( '/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $rubric['revision_id'] ?? '' ) ) {
				throw new DomainException( '배포 시점의 채점 기준 원본을 확인할 수 없습니다.' );
			}
			if ( null === $project ) {
				$legacy = $this->projects->for_publication( $row['publication'], $rubric['revision_id'] );
				if ( $legacy ) {
					$project = $this->projects->read( $actor, $legacy['project_id'], $legacy['revision_id'] );
				}
			}
			if ( $project && ( $project['revision_id'] !== $rubric['revision_id'] || Project_Configuration::rubric( $project )['content_hash'] !== ( $rubric['content_hash'] ?? null ) ) ) {
				throw new DomainException( '발행본과 원본 활동지의 채점 기준 판이 다릅니다.' );
			}
		}
		if ( null === $project ) {
			throw new DomainException( '이 판의 프로젝트 기준을 복원할 수 없습니다. 원본 활동지에 기준을 연결해 새로 배포하세요.' );
		}
		$project['worksheets'] = array(
			$row + array(
				'criteria_revision_no' => $project['revision_no'],
				'project_revision_id'  => $project['revision_id'],
			),
		);
		return $this->package( $actor, $project );
	}

	/**
	 * Collect revision-pinned worksheets, linked problems and verified assets.
	 *
	 * @param int   $actor User ID.
	 * @param array $project Project revision with selected worksheet references.
	 * @return array Project title, portable definition and attachment bytes.
	 * @throws DomainException When a referenced attachment cannot be read or verified.
	 */
	private function package( int $actor, array $project ): array {
		$versions    = array( $project['revision_no'] => $project );
		$groups      = array();
		$files       = array();
		$problem_ids = array();
		$rewriter    = new Worksheet_Document_Id_Rewriter();
		foreach ( $project['worksheets'] as $entry ) {
			$version                = (int) $entry['criteria_revision_no'];
			$versions[ $version ] ??= $this->projects->read( $actor, $project['project_id'], $entry['project_revision_id'] );
			$source                 = $this->worksheets->revision( $actor, $entry['revision_id'] );
			$document               = $source['teacher_document'];
			$assets                 = array();
			foreach ( $rewriter->asset_ids( $document ) as $id ) {
				$image = $this->assets->execute( $actor, $id, 'revision', $entry['revision_id'] );
				$path  = 'worksheets/' . $id . '.' . strtolower( pathinfo( $image->original_name(), PATHINFO_EXTENSION ) );
				$bytes = file_get_contents( $image->path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the authorized local asset, not a remote URL.
				if ( false === $bytes || ! hash_equals( $image->sha256(), hash( 'sha256', $bytes ) ) ) {
					throw new DomainException( '활동지 첨부 원본을 읽지 못했습니다.' );
				}
				$files[ $path ] = $bytes;
				$assets[ $id ]  = array(
					'path' => $path,
					'name' => $image->original_name(),
					'mime' => $image->mime_type(),
				);
			}
			$this->problem_links( $document, $problem_ids, null );
			$groups[ $version ][] = array(
				'document'  => $document,
				'assets'    => $assets,
				'links'     => $source['achievement_links'],
				'standards' => $source['standard_snapshots'],
				'gradebook' => Worksheet_Gradebook_Mode::read( $entry['worksheet_id'] ),
			);
		}
		ksort( $versions, SORT_NUMERIC );
		$revisions = array();
		foreach ( $versions as $version => $row ) {
			$revisions[] = array(
				'state'         => $row['state'],
				'configuration' => $row['configuration'],
				'worksheets'    => $groups[ $version ] ?? array(),
			);
		}
		$problems = $problem_ids ? AddonAssessmentProblemsV1::export( $actor, array_keys( $problem_ids ), $files ) : array();
		return array(
			'title'      => $project['title'],
			'definition' => array(
				'title'     => $project['title'],
				'revisions' => $revisions,
				'problems'  => $problems,
			),
			'files'      => $files,
		);
	}

	/**
	 * Import the definition and attachments within the share transaction.
	 *
	 * @param int   $actor Destination owner ID.
	 * @param array $d Portable project definition.
	 * @param array $files Attachment bytes keyed by package path.
	 * @param bool  $one_sheet Require exactly one worksheet and return its reference.
	 * @return array Imported reference and console URL.
	 * @throws DomainException When the actor lacks access or the package is inconsistent.
	 */
	public function restore( int $actor, array $d, array $files, bool $one_sheet = false ): array {
		if ( ! $this->allowed( $actor ) || ! is_array( $d['revisions'] ?? null ) || ! array_is_list( $d['revisions'] )
			|| ! $d['revisions'] || ! is_array( $d['problems'] ?? null ) ) {
			throw new DomainException( '활동지 평가의 기준과 문제 목록을 확인하세요.' );
		}
		return Share_Transaction::run(
			function () use ( $actor, $d, $files, $one_sheet ): array {
				$problem_ids = array();
				$count       = 0;
				foreach ( $d['revisions'] as $revision ) {
					if ( ! is_array( $revision['worksheets'] ?? null ) || ! array_is_list( $revision['worksheets'] ) || ! is_array( $revision['configuration'] ?? null ) ) {
						throw new DomainException( '평가 기준과 연결 활동지 구성이 잘못되었습니다.' );
					}
					foreach ( $revision['worksheets'] as $sheet ) {
						$document = $sheet['document'] ?? null;
						if ( ! is_array( $document ) ) {
							throw new DomainException( '활동지 본문이 필요합니다.' );
						}
						$this->problem_links( $document, $problem_ids, array() );
						++$count;
					}
				}
				if ( $count > 250 || count( $d['revisions'] ) > 251 || ( $one_sheet && ( 1 !== $count || 1 !== count( $d['revisions'] ) ) ) ) {
					throw new DomainException( '평가 파일의 활동지 또는 기준 판 수를 확인하세요.' );
				}
				$mapping    = ( $problem_ids || $d['problems'] ) ? AddonAssessmentProblemsV1::restore( $actor, array_keys( $problem_ids ), $d['problems'], $files ) : array();
				$project    = $this->projects->create(
					$actor,
					array(
						'title'              => $d['title'],
						'copy_from'          => null,
						'source_revision_id' => null,
					),
					$this->token(),
					$this->token()
				);
				$used       = array();
				$identities = array();
				foreach ( $d['revisions'] as $version ) {
					$config = $version['configuration'];
					$this->new_config_ids( $config, $identities );
					$project = $this->projects->save(
						$actor,
						$project['project_id'],
						$project['revision_id'],
						array(
							'title'         => $d['title'],
							'state'         => $version['state'],
							'configuration' => $config,
						),
						$this->token(),
						$this->token()
					);
					foreach ( $version['worksheets'] as $sheet ) {
						$worksheet = $this->restore_sheet( $actor, $sheet, $project, $identities, $mapping, $files, $used );
					}
				}
				if ( array_diff_key( $files, $used ) ) {
					throw new DomainException( '평가에 연결되지 않은 첨부 파일이 있습니다.' );
				}
				if ( $one_sheet ) {
					if ( ! isset( $worksheet ) ) {
						throw new DomainException( '평가 파일의 활동지 또는 기준 판 수를 확인하세요.' );
					}
					return array(
						'ref' => $worksheet,
						'url' => '/oj-console/addons/oj-ai-dashboard/worksheets/' . $worksheet,
					);
				}
				return array(
					'ref' => $project['project_id'],
					'url' => '/oj-console/addons/oj-ai-dashboard/projects?project_id=' . $project['project_id'],
				);
			}
		);
	}

	/**
	 * Preserve local identities for criteria that recur across pinned revisions.
	 *
	 * @param array $value Configuration subtree to rewrite in place.
	 * @param array $ids Source-to-local ID map shared across revisions.
	 * @throws DomainException When a source identifier is invalid.
	 */
	private function new_config_ids( array &$value, array &$ids ): void {
		foreach ( $value as $key => &$child ) {
			if ( is_array( $child ) ) {
				$this->new_config_ids( $child, $ids );
			} elseif ( in_array( $key, array( 'goal_id', 'standard_id', 'criterion_id', 'level_key' ), true ) ) {
				if ( ! is_string( $child ) || '' === $child ) {
					throw new DomainException( '평가 기준 식별자를 확인하세요.' );
				}
				$child = $ids[ $child ] ??= $this->ids->create()->value();
			}
		}
	}

	/**
	 * Recreate one worksheet as a private draft bound to the imported project revision.
	 *
	 * @param int   $actor Destination owner ID.
	 * @param array $sheet Portable worksheet with document, links, standards and assets.
	 * @param array $project Destination project revision.
	 * @param array $ids Configuration ID mapping.
	 * @param array $problems Imported problem ID mapping.
	 * @param array $files Attachment bytes keyed by package path.
	 * @param array $used Package paths consumed during restore.
	 * @return string New worksheet public ID.
	 * @throws DomainException When the worksheet or its references are invalid.
	 * @throws \RuntimeException When a temporary upload cannot be opened or written.
	 */
	private function restore_sheet( int $actor, array $sheet, array $project, array $ids, array $problems, array &$files, array &$used ): string {
		$document = $sheet['document'];
		if ( ! is_array( $sheet['links'] ?? null ) || ! is_array( $sheet['standards'] ?? null ) || ! is_array( $sheet['assets'] ?? null ) ) {
			throw new DomainException( '활동지 연결 정보가 잘못되었습니다.' );
		}
		$unused = array();
		$this->problem_links( $document, $unused, $problems );
		$command   = $this->token();
		$created   = $this->create->execute( new Create_Worksheet_Command( $actor, $command, 'absent', $document['title'], $document['locale'], $this->token(), $command, $this->canonical ), $project );
		$asset_map = array();
		foreach ( $sheet['assets'] as $source => $asset ) {
			$path = $asset['path'] ?? null;
			if ( ! is_string( $path ) || ! isset( $files[ $path ] ) ) {
				throw new DomainException( '활동지 첨부 원본이 없습니다.' );
			}
			$temp = tmpfile();
			if ( false === $temp ) {
				throw new \RuntimeException( '활동지 임시 파일을 열지 못했습니다.' );
			}
			try {
				$bytes = $files[ $path ];
				if ( fwrite( $temp, $bytes ) !== strlen( $bytes ) || ! fflush( $temp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The staging service needs a local upload; write only to the tmpfile handle.
					throw new \RuntimeException( '활동지 파일을 읽지 못했습니다.' );
				}
				$upload               = array(
					'name'     => $asset['name'],
					'type'     => $asset['mime'],
					'tmp_name' => stream_get_meta_data( $temp )['uri'],
					'error'    => UPLOAD_ERR_OK,
					'size'     => strlen( $bytes ),
				);
				$staged               = $this->stage->execute( new Stage_Worksheet_Asset_Command( $actor, $created->worksheet_id(), $command, 'draft', $created->revision_id(), $upload, $this->token(), $command ) );
				$asset_map[ $source ] = $staged->asset_id();
				$used[ $path ]        = true;
			} finally {
				fclose( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the tmpfile handle unlinks the staged upload.
			}
		}
		$snapshots = $sheet['standards'];
		foreach ( $snapshots as &$snapshot ) {
			$id = $snapshot['standard_public_id'] ?? null;
			if ( ! is_string( $id ) || '' === $id ) {
				throw new DomainException( '성취기준 연결을 확인하세요.' );
			}
			$snapshot['standard_public_id'] = $ids[ $id ] ??= $this->ids->create()->value();
		}
		unset( $snapshot );
		$ready                                      = Worksheet_Preparation::ready( $document );
		$rewritten                                  = ( new Worksheet_Document_Id_Rewriter() )->rewrite( $document, $sheet['links'], $asset_map, $this->token(), $ids );
		$document                                   = $rewritten['teacher_document'];
		$document['settings']['assessment_project'] = Project_Configuration::pin( $project );
		if ( $ready && ! empty( $document['settings']['assessment_bindings'] ) && ! empty( $document['settings']['learning_goals'] ) ) {
			$document['settings']['preparation'] = array(
				'state'               => 'confirmed',
				'rubric_revision_id'  => $project['revision_id'],
				'rubric_content_hash' => Project_Configuration::rubric( $project )['content_hash'],
			);
		}
		$this->save->execute( new Save_Worksheet_Draft_Command( $actor, $created->worksheet_id(), $command, 'draft', $created->revision_id(), $document, $rewritten['achievement_links'], array_values( $asset_map ), $this->token(), $command, $this->canonical ), $snapshots );
		Worksheet_Gradebook_Mode::save( $created->worksheet_id(), $sheet['gradebook'] );
		if ( function_exists( 'do_action' ) ) {
			$key = Worksheet_Gradebook_Mode::PREFIX . strtoupper( bin2hex( $created->worksheet_id() ) );
			do_action( 'oj_assessment_share_on_rollback', static fn() => wp_cache_delete( $key, 'options' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The rollback hook belongs to the host share transaction.
		}
		return $created->worksheet_id();
	}

	/**
	 * Translate problem links between this site and the portable share format.
	 *
	 * @param array      $node Document subtree to traverse in place.
	 * @param array      $ids Referenced source problem IDs, collected by key.
	 * @param array|null $map Local IDs on import, or null to export portable links.
	 */
	private function problem_links( array &$node, array &$ids, ?array $map ): void {
		if ( 'a' === ( $node['type'] ?? null ) && is_string( $node['url'] ?? null ) ) {
			$url = $node['url'];
			if ( null === $map ) {
				$base = rtrim( home_url( '/problems/' ), '/' );
				if ( preg_match( '~^' . preg_quote( $base, '~' ) . '/([1-9][0-9]*)/?(?:[?#].*)?$~D', $url, $match ) ) {
					$id          = (int) $match[1];
					$ids[ $id ]  = true;
					$node['url'] = 'oj-problem:' . $id;
				}
			} elseif ( preg_match( '/^oj-problem:([1-9][0-9]*)$/D', $url, $match ) ) {
				$id         = (int) $match[1];
				$ids[ $id ] = true;
				if ( isset( $map[ $id ] ) ) {
					$node['url'] = home_url( '/problems/' . $map[ $id ] );
				}
			}
		}
		foreach ( $node as &$child ) {
			if ( is_array( $child ) ) {
				$this->problem_links( $child, $ids, $map );
			}
		}
	}

	/**
	 * Generate an independent command token for the imported copy.
	 *
	 * @return string Hex-encoded random token.
	 */
	private function token(): string {
		return bin2hex( random_bytes( 32 ) );
	}
}
