<?php
/**
 * Project sharing preserves pinned worksheet revisions, assets and import transactions.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use OJAI\Dashboard\Assessment\Project\Application\Project_Share;
use OJAI\Dashboard\Storage\Application\{Read_Worksheet_Asset_Content, Stage_Worksheet_Asset};
use OJAI\Dashboard\Storage\Domain\Worksheet_Asset_Upload_Profile;
use OJAI\Dashboard\Storage\Infrastructure\WordPress_Worksheet_Asset_Repository;
use OJAI\Dashboard\Storage\Port\{Private_File_Store_Port_Interface, Private_File_Read_Port_Interface};
use OJAI\Dashboard\Worksheet\Authoring\Application\{Create_Worksheet_Command, Read_Worksheets};
use OJAI\Dashboard\Worksheet\Authoring\Infrastructure\{Worksheet_Asset_Target_Reader, WordPress_Worksheet_Asset_Source_Reader};

require __DIR__ . '/assessment-projects.php';
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Read a synthetic sharing option.
	 *
	 * @param string $key Option key.
	 * @param mixed  $fallback Missing-option fallback.
	 * @return mixed
	 */
	function get_option( string $key, mixed $fallback = false ): mixed {
		return $GLOBALS['shareOptions'][ $key ] ?? $fallback;
	}
	/**
	 * Store a synthetic sharing option.
	 *
	 * @param string $key Option key.
	 * @param mixed  $value Option value.
	 * @param mixed  $autoload WordPress autoload preference.
	 * @return bool
	 */
	function update_option( string $key, mixed $value, mixed $autoload ): bool {
		$GLOBALS['shareOptions'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	/**
	 * Capture rollback callbacks from the sharing provider.
	 *
	 * @param string $hook WordPress action name.
	 * @param mixed  ...$args Action arguments.
	 * @return void
	 */
	function do_action( string $hook, mixed ...$args ): void {
		if ( 'oj_assessment_share_on_rollback' === $hook ) {
			$GLOBALS['projectShareUndo'][] = $args[0];
		}
	}
	/**
	 * Acknowledge invalidation of the fixture option cache.
	 *
	 * @param string $key Cache key.
	 * @param string $group Cache group.
	 * @return bool
	 */
	function wp_cache_delete( string $key, string $group ): bool {
		return true;
	}
}
$targets    = new Worksheet_Asset_Target_Reader( $worksheets );
$asset_rows = new WordPress_Worksheet_Asset_Repository( $db );
$files      = new class() implements Private_File_Store_Port_Interface, Private_File_Read_Port_Interface {
	/**
	 * Temporary files indexed by private storage key.
	 *
	 * @var array<string, resource>
	 */
	private array $handles = array();
	/**
	 * Preserve the bytes in temporary storage after verifying their digest.
	 *
	 * @param string $source_path Source path.
	 * @param string $storage_key Private storage key.
	 * @param string $sha256 Expected content digest.
	 * @return bool
	 */
	public function put_quarantined( string $source_path, string $storage_key, string $sha256 ): bool {
		$file  = tmpfile();
		$bytes = file_get_contents( $source_path );
		project_assert( hash( 'sha256', $bytes ) === $sha256, 'asset input hash mismatch' );
		fwrite( $file, $bytes );
		fflush( $file );
		$this->handles[ $storage_key ] = $file;
		return true;
	}
	/**
	 * Resolve a stored file and verify its digest.
	 *
	 * @param string $storage_key Private storage key.
	 * @param string $sha256 Expected content digest.
	 * @return string
	 */
	public function readable_path( string $storage_key, string $sha256 ): string {
		$path = stream_get_meta_data( $this->handles[ $storage_key ] )['uri'];
		project_assert( hash_file( 'sha256', $path ) === $sha256, 'asset store hash mismatch' );
		return $path;
	}
	/**
	 * Drop the handle to a stored file.
	 *
	 * @param string $storage_key Private storage key.
	 * @return void
	 */
	public function delete( string $storage_key ): void {
		unset( $this->handles[ $storage_key ] );
	}
	/**
	 * Count retained files for rollback assertions.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->handles );
	}
};
$share      = new Project_Share(
	static fn( int $actor ): bool => in_array( $actor, array( 41, 42 ), true ),
	$repo,
	new Read_Worksheets( $worksheets ),
	$create,
	$draft_saver,
	new Read_Worksheet_Asset_Content( $asset_rows, new WordPress_Worksheet_Asset_Source_Reader( $worksheets ), $targets, $files ),
	new Stage_Worksheet_Asset( $targets, $asset_rows, $files, new Worksheet_Asset_Upload_Profile(), $ids ),
	$ids,
	$json
);
$project    = $repo->create(
	41,
	array(
		'title'              => '평가 파일',
		'copy_from'          => null,
		'source_revision_id' => null,
	),
	$hash( 'package-1' ),
	$hash( 'package-1' )
);
foreach ( array( '첫째', '둘째' ) as $label ) {
	$config                              = $a['configuration'];
	$config['learning_goals'][0]['text'] = $label;
	$project                             = $repo->save(
		41,
		$project['project_id'],
		$project['revision_id'],
		array(
			'title'         => '평가 파일',
			'configuration' => $config,
			'state'         => 'confirmed',
		),
		$hash( 'criteria' . $label ),
		$hash( 'criteria' . $label )
	);
	$create->execute( new Create_Worksheet_Command( 41, 'project-share-sheet', 'absent', $label, 'ko-KR', $hash( 'sheet' . $label ), 'test-suite', $json ), $project );
}
$package = $share->download( 41, $project['project_id'] );
project_assert( 2 === count( $package['definition']['revisions'] ), 'Both worksheet-pinned revisions should travel' );
$asset_id   = $ids->create()->value();
$asset_path = 'worksheets/' . $asset_id . '.png';
$picture    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWsAAAAASUVORK5CYII=', true );
$package['definition']['revisions'][0]['worksheets'][0]['document']['nodes'][] = eval_s02_element(
	'img',
	array(
		'asset_id' => $asset_id,
		'alt'      => '조건 표',
		'width'    => 70,
	),
	array( eval_s02_element( 'caption', array(), array( array( 'text' => '조건' ) ) ) )
);
$package['definition']['revisions'][0]['worksheets'][0]['assets'][ $asset_id ] = array(
	'name' => 'diagram.png',
	'mime' => 'image/png',
	'path' => $asset_path,
);
$package['files'][ $asset_path ]              = $picture;
$first_doc                                    = &$package['definition']['revisions'][0]['worksheets'][0]['document'];
$question                                     = $seeded['nodes'][4];
$question['grading']['rubric_criterion_ids']  = array( $config['criteria'][0]['criterion_id'] );
$first_doc['nodes'][]                         = $question;
$first_doc['settings']['assessment_bindings'] = array(
	array(
		'criterion_id' => $config['criteria'][0]['criterion_id'],
		'scope'        => 'response',
		'response_id'  => $question['response_id'],
	),
);
unset( $first_doc );
$db->pdo->beginTransaction();
$copy = $share->restore( 42, $package['definition'], $package['files'] );
project_assert( $db->pdo->inTransaction(), 'Provider committed its host transaction' );
$db->pdo->commit();
$GLOBALS['projectShareUndo'] = array();
$stored                      = $repo->read( 42, $copy['ref'] );
$round_trip                  = $share->download( 42, $copy['ref'] );
project_assert( array_values( $round_trip['files'] ) === array( $picture ) && ! isset( $round_trip['files'][ $asset_path ] ), 'Image bytes or local attachment remapping lost on second export' );
$copied_doc      = $round_trip['definition']['revisions'][0]['worksheets'][0]['document'];
$copied_question = end( $copied_doc['nodes'] );
$binding         = $copied_doc['settings']['assessment_bindings'][0];
project_assert(
	$binding['response_id'] === $copied_question['response_id'] && $binding['response_id'] !== $question['response_id']
	&& $copied_question['grading']['rubric_criterion_ids'] === array( $binding['criterion_id'] ),
	'Rubric response binding was not executable after import'
);
project_assert( $copy['ref'] !== $project['project_id'] && 2 === count( $stored['worksheets'] ), 'Did not restore both worksheets in a new project' );
project_assert( $stored['configuration']['criteria'][0]['criterion_id'] !== $config['criteria'][0]['criterion_id'], 'Destination reused source criterion identifiers' );
foreach ( $stored['worksheets'] as $sheet ) {
	$pinned = $repo->read( 42, $copy['ref'], $sheet['project_revision_id'] );
	project_assert( $pinned['configuration']['learning_goals'][0]['text'] === $sheet['title'] && 'draft' === $sheet['state'], 'Restored worksheet lost its original pinned assessment revision' );
}
$before  = count( $repo->listing( 42 )['projects'] );
$invalid = $package['definition'];
$invalid['revisions'][1]['worksheets'][0]['document']['locale'] = '../invalid';
$db->pdo->beginTransaction();
try {
	$share->restore( 42, $invalid, $package['files'] );
	throw new LogicException( 'Malformed worksheet unexpectedly imported' );
} catch ( InvalidArgumentException $expected ) {
	$db->pdo->rollBack();
	foreach ( array_reverse( $GLOBALS['projectShareUndo'] ) as $undo ) {
		$undo();
	}
}
project_assert( count( $repo->listing( 42 )['projects'] ) === $before, 'Broken last worksheet retained a partial project' );
project_assert( 1 === $files->count(), 'Failed second worksheet retained an unattached image' );
$wpdb     = $db;
$provider = $share->register( array() )['oj-ai-worksheet'];
$first    = $stored['worksheets'][0];
$original = $provider['export']( 42, 'worksheet:design:' . $first['worksheet_id'] );
project_assert( 1 === count( $original['definition']['revisions'] ) && 1 === count( $original['definition']['revisions'][0]['worksheets'] ) && array_values( $original['files'] ) === array( $picture ), 'Mixed class used more than its selected worksheet or lost its diagram' );
$seedRow       = static function ( string $table, array $data ) use ( $db ): void {
	foreach ( ( new \OJAI\Dashboard\Database\Foundation\Schema_Catalog() )->tables()[ $table ]->columns() as $field => $type ) {
		if ( 'id' !== $field && str_contains( $type, 'NOT NULL' ) && ! array_key_exists( $field, $data ) ) {
			$data[ $field ] = str_contains( $type, 'INT' ) ? 1 : 'fixture';
		}
	}
	project_assert( false !== $db->insert( $table, $data ), 'Could not create immutable deployment fixture' );
};
$pub           = $ids->create()->value();
$aid           = $ids->create()->value();
$ph            = $hash( 'publish-selected' );
$wp            = (int) $db->get_var( $db->prepare( 'SELECT id FROM oj_ai_worksheets WHERE public_id=%s', $first['worksheet_id'] ) );
$rev           = (int) $db->get_var( $db->prepare( 'SELECT id FROM oj_ai_worksheet_revisions WHERE public_id=%s', $first['revision_id'] ) );
$rubric        = \OJAI\Dashboard\Assessment\Project\Domain\Project_Configuration::rubric( $repo->read( 42, $copy['ref'], $first['project_revision_id'] ) );
$publishedJson = $json->encode( array( 'payload' => array( 'rubric' => $rubric ) ) );
$seedRow(
	'oj_ai_worksheet_publications',
	array(
		'public_id'             => $pub,
		'worksheet_id'          => $wp,
		'worksheet_revision_id' => $rev,
		'publication_hash'      => $ph,
		'state'                 => 'active',
		'grading_schema_json'   => $publishedJson,
		'grading_schema_hash'   => hash( 'sha256', $publishedJson ),
	)
);
$seedRow(
	'oj_ai_assignments',
	array(
		'public_id'                       => $aid,
		'created_by_user_id'              => 42,
		'worksheet_publication_public_id' => $pub,
		'publication_hash'                => $ph,
	)
);
$ref    = $provider['from_workspace']( 42, 'worksheet:' . $aid );
$pinned = $provider['export']( 42, $ref );
project_assert( $pinned === $original, 'Assigned worksheet did not export the pinned revision, image and rubric' );
$db->pdo->beginTransaction();
$imported = $provider['import']( 41, $pinned['definition'], $pinned['files'] );
$db->pdo->commit();
project_assert( $imported['ref'] !== $first['worksheet_id'] && $provider['to_workspace']( 41, $imported ) === 'worksheet:design:' . $imported['ref'], 'Restored class reused a deployment ID' );
project_assert( array_values( $provider['export']( 41, 'worksheet:design:' . $imported['ref'] )['files'] ) === array( $picture ), 'Restored class worksheet lost its figure' );
$db->pdo->prepare( 'UPDATE oj_ai_worksheet_publications SET grading_schema_hash=? WHERE public_id=?' )->execute( array( str_repeat( '0', 64 ), $pub ) );
try {
	$provider['export']( 42, $ref );
	throw new LogicException( 'Corrupt published grading contract was shared' );
} catch ( DomainException $rejected ) {
	project_assert( str_contains( $rejected->getMessage(), '채점 기준' ), 'Unrecognized pinned rubric rejection' );
}
echo "Project sharing passed: two worksheets, two pinned configurations, original PNG bytes, response-specific rubric bindings, private drafts, database and file rollback.\n";
