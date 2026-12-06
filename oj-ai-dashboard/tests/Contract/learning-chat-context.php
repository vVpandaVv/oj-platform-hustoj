<?php
/**
 * Released result chat context authorization regressions.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

require __DIR__ . '/submission-result-ui-g4-imp-06-s05.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1;
use OJAI\Dashboard\Platform\Addon_Manifest;
use OJAI\Dashboard\Platform\Student_Result_Page_Handler;
use OJAI\Dashboard\Submission\Assessment\Port\Submission_Result_Query_Port_Interface;

$result_query = new class($release_id) implements Submission_Result_Query_Port_Interface {
	/**
	 * Actor-scoped authorization fixture.
	 *
	 * @var G4_S05_Result_Query
	 */
	public G4_S05_Result_Query $authorization;
	/**
	 * Current result state.
	 *
	 * @var string
	 */
	public string $state = 'released';
	/**
	 * Number of authorized content reads.
	 *
	 * @var int
	 */
	public int $body_reads = 0;

	/**
	 * Initialize the result query fixture.
	 *
	 * @param string $id Release identifier.
	 */
	public function __construct( string $id ) {
		$this->authorization = new G4_S05_Result_Query( $id );
	}

	/**
	 * Read the authorization fixture.
	 *
	 * @param string $id Release identifier.
	 * @param int    $actor Authenticated actor.
	 * @return array|null
	 */
	public function authorization_snapshot( string $id, int $actor ): ?array {
		return $this->authorization->authorization_snapshot( $id, $actor );
	}

	/**
	 * Read the student-facing result after authorization.
	 *
	 * @param string $id Release identifier.
	 * @param int    $actor Authenticated actor.
	 * @param array  $context Authorized context.
	 * @return array|null
	 */
	public function find_current_for_actor( string $id, int $actor, array $context ): ?array {
		++$this->body_reads;
		g4_s05_same( 42, $actor, 'Chat query must preserve the authenticated learner.' );
		g4_s05_same( 'member-r2', $context['revision'], 'Chat must pin the current membership revision.' );
		return array(
			'state'      => $this->state,
			'hash'       => str_repeat( 'b', 64 ),
			'projection' => array( 'feedback' => '학생에게 공개된 설명' ),
		);
	}
};
$chat_policy  = new G4_S05_Page_Policy();
$chat_handler = new Student_Result_Page_Handler( $chat_policy, $result_query );
$chat_query   = new AddonChatContextQueryV1( 42, Addon_Manifest::PUBLIC_RESULT, 'release', $release_id );
$chat         = $chat_handler->chat_context( $chat_query );
g4_s05_same( 42, $chat?->ownerUserId(), 'Chat result must be actor-owned.' );
g4_s05_assert( str_contains( json_encode( $chat?->sections(), JSON_UNESCAPED_UNICODE ), '학생에게 공개된 설명' ), 'Chat must include the released public projection.' );
g4_s05_same( null, $chat_handler->chat_context( new AddonChatContextQueryV1( 43, Addon_Manifest::PUBLIC_RESULT, 'release', $release_id ) ), 'Another actor must not read this release.' );
$before                     = $result_query->body_reads;
$chat_policy->denied_status = 403;
g4_s05_same( null, $chat_handler->chat_context( $chat_query ), 'Revoked permissions must block chat.' );
g4_s05_same( $before, $result_query->body_reads, 'Denied actors must not read result content.' );
$chat_policy->denied_status = null;
foreach ( array( 'draft', 'withdrawn' ) as $state ) {
	$result_query->authorization->snapshot['release_state'] = $state;
	g4_s05_same( null, $chat_handler->chat_context( $chat_query ), 'Unreleased or withdrawn results must not enter chat.' );
}
$result_query->authorization->snapshot['release_state'] = 'released';
$result_query->authorization->snapshot['target_state']  = 'revoked';
g4_s05_same( null, $chat_handler->chat_context( $chat_query ), 'Revoked targets must not enter chat.' );
$result_query->authorization->snapshot['target_state']     = 'active';
$result_query->authorization->snapshot['assignment_state'] = 'withdrawn';
g4_s05_same( null, $chat_handler->chat_context( $chat_query ), 'Withdrawn assignments must not enter chat.' );
$result_query->authorization->snapshot['assignment_state'] = 'open';
$result_query->state                                       = 'withdrawn';
g4_s05_same( null, $chat_handler->chat_context( $chat_query ), 'A release withdrawn between policy and content reads must be blocked.' );
echo "Released-result chat authorization regressions passed.\n";
