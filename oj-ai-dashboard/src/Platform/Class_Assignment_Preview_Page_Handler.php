<?php
/**
 * Read-only teacher preview for a group assignment.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1, AddonPageRequestV1, AddonPageResponseV1};
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;

/** Render only the assignment details authorized for the current teacher. */
final class Class_Assignment_Preview_Page_Handler implements AddonPageHandlerV1 {
	/**
	 * Resolve the assignment through the live group policy before rendering.
	 *
	 * @param AddonPageRequestV1 $request Platform page request.
	 * @return AddonPageResponseV1
	 */
	public function handle( AddonPageRequestV1 $request ): AddonPageResponseV1 {
		$title  = '활동지 배포 정보';
		$params = $request->parameters();
		$id     = $params['assignment_id'] ?? '';
		$group  = filter_var( $params['group_id'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$row    = null;
		if ( Addon_Manifest::PUBLIC_CLASS_PREVIEW === $request->routeKey() && ! $request->query() && $group && Public_Id::is_valid( $id ) ) {
			try {
				// Recheck the signed-in teacher, current group authority and live assignment, including on direct visits.
				$row = Learning_Workspace::class_preview( $request->actorUserId(), $group, $id );
			} catch ( \Throwable ) {
				return AddonPageResponseV1::unavailable( '활동지를 지금 열 수 없습니다.', 'addon_runtime_unavailable' );
			}
		}
		if ( null === $row ) {
			return Addon_Page_Response::html( $title, '<p>열 수 있는 활동지가 없습니다.</p>', 404 );
		}
		$body = '<section class="ojp-workspace" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2"><header class="ojp-workspace__header"><div><p>교사용 배포 정보</p><h1>' . esc_html( $row['title'] ) . '</h1></div></header>'
			. '<p>학생은 활동지 목록에서 배포와 제출 상태를 확인합니다. 교사용 미리보기에서는 작성하거나 제출할 수 없습니다.</p>';
		if ( isset( $row['due_at'] ) ) {
			$body .= '<p>마감: ' . esc_html( $row['due_at'] ) . '</p>';
		}
		if ( $row['labels'] ) {
			$body .= '<h2>학생에게 공개된 문항 표제</h2><ol>';
			foreach ( $row['labels'] as $label ) {
				$body .= '<li>' . esc_html( $label ) . '</li>';
			}
			$body .= '</ol>';
		}
		return Addon_Page_Response::html( $title, $body . '</section>' );
	}
}
