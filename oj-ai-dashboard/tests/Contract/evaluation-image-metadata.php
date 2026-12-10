<?php
/**
 * Real relational joins for official evaluation image metadata.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Evaluation_Image_Metadata;

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__, 2 ) . '/src/Core/Autoloader.php';
( new OJAI\Dashboard\Core\Autoloader( dirname( __DIR__, 2 ) . '/src' ) )->register();

$pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
$pdo->exec( 'CREATE TABLE oj_ai_worksheets (id INTEGER, public_id TEXT)' );
$pdo->exec( 'CREATE TABLE oj_ai_worksheet_publications (public_id TEXT, worksheet_id INTEGER, content_hash TEXT)' );
$pdo->exec( 'CREATE TABLE oj_ai_submissions (id INTEGER, public_id TEXT)' );
$pdo->exec( 'CREATE TABLE oj_ai_submission_revisions (id INTEGER, public_id TEXT, submission_id INTEGER)' );
$pdo->exec( 'CREATE TABLE oj_ai_submission_attachments (public_id TEXT, submission_id INTEGER, submission_revision_id INTEGER, file_public_id TEXT, response_key TEXT, state TEXT, mime_type TEXT, byte_size INTEGER, sha256 TEXT, created_by_user_id INTEGER)' );
$pdo->exec( 'CREATE TABLE oj_ai_private_files (public_id TEXT, owner_type TEXT, owner_public_id TEXT, purpose TEXT, mime_type TEXT, byte_size INTEGER, sha256 TEXT)' );
$pdo->exec( "INSERT INTO oj_ai_worksheets VALUES (1,'worksheet-a'),(2,'worksheet-b')" );
$pdo->exec( "INSERT INTO oj_ai_worksheet_publications VALUES ('publication-a',1,'hash-a'),('publication-b',2,'hash-b')" );
$pdo->exec( "INSERT INTO oj_ai_submissions VALUES (1,'submission-a'),(2,'submission-b')" );
$pdo->exec( "INSERT INTO oj_ai_submission_revisions VALUES (11,'revision-a',1),(12,'revision-b',2),(13,'revision-old',1)" );
$pdo->exec( "INSERT INTO oj_ai_private_files VALUES ('file-a','submission','submission-a','submission_attachment','image/png',100,'hash-a'),('file-b','submission','submission-b','submission_attachment','image/png',100,'hash-b')" );
$pdo->exec( "INSERT INTO oj_ai_submission_attachments VALUES ('attachment-a',1,11,'file-a','question-a','bound','image/png',100,'hash-a',7),('attachment-b',2,12,'file-b','question-b','bound','image/png',100,'hash-b',8),('attachment-old',1,13,'file-a','question-a','bound','image/png',100,'hash-a',7),('attachment-inconsistent',1,12,'file-a','question-a','bound','image/png',100,'hash-a',7)" );

$database = new class( $pdo ) {
	/**
	 * Last adapter error.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Keep the isolated SQL connection.
	 *
	 * @param PDO $pdo Relational fixture.
	 */
	public function __construct( private PDO $pdo ) {}

	/**
	 * Bind actual strings using the SQL driver's quoting, without rewriting predicates.
	 *
	 * @param string $sql Production SQL template.
	 * @param string ...$values Production bound values.
	 * @return string
	 * @throws RuntimeException The production parameter count changed.
	 */
	public function prepare( string $sql, string ...$values ): string {
		foreach ( $values as $value ) {
			$position = strpos( $sql, '%s' );
			if ( false === $position ) {
				throw new RuntimeException( 'Unexpected SQL parameters.' );
			}
			$sql = substr_replace( $sql, $this->pdo->quote( $value ), $position, 2 );
		}
		return $sql;
	}

	/**
	 * Execute the production join on the isolated fixture.
	 *
	 * @param string $sql Production SQL.
	 * @param string $format WordPress row format.
	 * @return array|null
	 */
	public function get_row( string $sql, string $format ): ?array {
		$row = $this->pdo->query( $sql )->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}
};
$metadata = new WordPress_Evaluation_Image_Metadata( $database );
$checks   = array(
	'worksheet-a' === $metadata->worksheet_owner( 'publication-a', 'hash-a' ),
	null === $metadata->worksheet_owner( 'publication-a', 'hash-b' ),
	null === $metadata->worksheet_owner( "publication-a' OR 1=1 --", 'hash-a' ),
	'question-a' === $metadata->attachment( 'submission-a', 'revision-a', 'attachment-a' )['response_key'],
	null === $metadata->attachment( 'submission-a', 'revision-a', 'attachment-b' ),
	null === $metadata->attachment( 'submission-a', 'revision-a', 'attachment-old' ),
	null === $metadata->attachment( 'submission-a', 'revision-a', 'attachment-inconsistent' ),
	null === $metadata->attachment( 'submission-a', 'revision-b', 'attachment-inconsistent' ),
	'submission-b' === $metadata->attachment( 'submission-b', 'revision-b', 'attachment-b' )['owner_public_id'],
	null === $metadata->attachment( "submission-a' OR 1=1 --", 'revision-a', 'attachment-a' ),
);
foreach ( $checks as $index => $passed ) {
	if ( ! $passed ) {
		throw new RuntimeException( 'Official image SQL boundary failed: ' . $index );
	}
}
fwrite( STDOUT, "PASS evaluation image metadata: 10 real SQLite publication/official-revision/cross-student/injection cases.\n" );
