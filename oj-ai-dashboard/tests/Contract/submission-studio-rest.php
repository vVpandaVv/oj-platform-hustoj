<?php
/**
 * Receipt projections on actual REST handlers, using synthetic immutable records.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

use OJAI\Dashboard\Rest\{Rest_Permission_Handoff, Rest_Request_Authorizer};
use OJAI\Dashboard\Submission\Teacher\Application\Control_Teacher_Submission;
use OJAI\Dashboard\Submission\Teacher\Presentation\Teacher_Submission_Rest_Controller;

require __DIR__ . '/teacher-submission-query-g3-imp-06-s02.php';
require __DIR__ . '/rest-foundation.php';

$policy                      = new Rest_Foundation_Policy_Fixture();
$gate                        = new Rest_Permission_Handoff( $adapter, new Rest_Request_Authorizer( $policy, $nonces, $correlations ), $envelopes, $correlations );
$controller                  = new Teacher_Submission_Rest_Controller( $gate, $tsq_reader, ( new ReflectionClass( Control_Teacher_Submission::class ) )->newInstanceWithoutConstructor(), $tsq_canonical, $envelopes, $correlations );
$GLOBALS['oj_ai_rest_actor'] = 42;
$request                     = static function ( array $path ) {
	return new class( $path ) {
		/**
		 * Build a read-only receipt request.
		 *
		 * @param array $path Route identifiers.
		 */
		public function __construct( private array $path ) {}

		/** Return the HTTP method. */
		public function get_method(): string {
			return 'GET';
		}

		/**
		 * No additional headers are supplied by this request.
		 *
		 * @param string $name Header name.
		 * @return string
		 */
		public function get_header( string $name ): string {
			return '';
		}

		/** Return the selected route identifiers. */
		public function get_url_params(): array {
			return $this->path;
		}

		/** Restrict the request to the fixture class and receipt projection. */
		public function get_query_params(): array {
			return array(
				'context_type'     => 'class',
				'context_id'       => 'class-21',
				'context_revision' => 'class-r3',
				'projection'       => 'receipt',
			);
		}
	};
};
$list                        = $request( array( 'assignment_id' => $tsq_assignment_id ) );
g3_same( true, $controller->permissions_index( $list ), 'Read-only roster still requires context and object authorization.' );
$data = $controller->index( $list )->get_data()['data'];
g3_same( array( 'id', 'title', 'publication_id' ), array_keys( $data['assignment'] ), 'Roster header allowlist.' );
foreach ( $data['items'] as $row ) {
	g3_same( array( 'student', 'target_id', 'participation', 'submission_id', 'submitted_at_utc' ), array_keys( $row ), 'Participation is public to the authorized teacher; no scores, draft answers or review fields.' );
}
g3_same( array( 'missing', 'in_progress', 'submitted' ), array_column( $data['items'], 'participation' ), 'A draft counts as in progress without exposing its identifier or answers.' );
g3_same( array( null, null, $tsq_official_submission ), array_column( $data['items'], 'submission_id' ), 'No answer, draft and official submission stay distinct.' );
foreach ( array( $tsq_official_submission, $tsq_draft_submission ) as $id ) {
	$get = $request( array( 'submission_id' => $id ) );
	g3_same( true, $controller->permissions_show( $get ), 'Official-answer read allowed.' );
	$row = $controller->show( $get )->get_data()['data']['submission'];
	g3_same( array( 'assignment_id', 'submission_id', 'student', 'submitted_at_utc', 'answers', 'files' ), array_keys( $row ), 'Detail allowlist.' );
	g3_same( $id === $tsq_official_submission ? $tsq_detail['official_revision']['response']['answers'] : array(), $row['answers'], 'Only official answers, never autosave.' );
	g3_same(
		$id === $tsq_official_submission ? array(
			array(
				'id'   => $tsq_attachment_id,
				'name' => '풀이.pdf',
			),
		) : array(),
		$row['files'],
		'Only official attachment name and scoped identifier.'
	);
	g3_assert( $controller->permissions_history( $get ) instanceof WP_Error, 'Receipt projection is not a history query.' );
}
$GLOBALS['oj_ai_rest_actor'] = 0;
g3_assert( $controller->permissions_index( $list ) instanceof WP_Error, 'No anonymous roster.' );
echo "PASS studio REST: exact roster and detail envelopes, official/draft distinction, attachment allowlist, history rejection, anonymous denial.\n";
