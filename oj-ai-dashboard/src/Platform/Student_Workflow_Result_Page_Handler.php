<?php
/**
 * Native student route for an authorized publication snapshot.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1, AddonPageRequestV1, AddonPageResponseV1};
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;

/** Keeps the student in the original activity result screen. */
final class Student_Workflow_Result_Page_Handler implements AddonPageHandlerV1 {
	/**
	 * Bind the source-scoped public reader.
	 *
	 * @param Assessment_Workflow_Publication $publication Public gateway reader.
	 */
	public function __construct( private Assessment_Workflow_Publication $publication ) {}
	/**
	 * Reauthorize the current actor and display the exact published snapshot.
	 *
	 * @param AddonPageRequestV1 $request Current platform page request.
	 * @return AddonPageResponseV1
	 */
	public function handle( AddonPageRequestV1 $request ): AddonPageResponseV1 {
		$assignment = $request->parameters()['assignment_id'] ?? '';
		if ( Addon_Manifest::PUBLIC_WORKFLOW_RESULT !== $request->routeKey() || ! Public_Id::is_valid( $assignment ) || $request->query() ) {
			return Addon_Page_Response::html( '내 결과', '<p>결과를 찾을 수 없습니다.</p>', 404 );
		}
		try {
			$result  = $this->publication->result( $request->actorUserId(), $assignment );
			$context = array(
				'source'     => 'oj-ai-dashboard',
				'evaluation' => 'worksheet:' . $assignment,
				'assignment' => 'worksheet:' . $assignment,
				'student'    => $request->actorUserId(),
			);
			return Addon_Page_Response::html( '내 결과', Worksheet_Public_Result::html( $result, $context ) );
		} catch ( \DomainException ) {
			return Addon_Page_Response::html( '내 결과', '<p>결과를 확인할 수 없습니다.</p>', 403 );
		} catch ( \Throwable ) {
			return AddonPageResponseV1::unavailable( '공개 결과를 불러올 수 없습니다. 플랫폼 호환 업데이트와 연결 상태를 확인해 주세요.', 'addon_runtime_unavailable' );
		}
	}
}
