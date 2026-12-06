<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolRoleGrantService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/**
 * D-013: assigns accounts to a school with a role, or removes chosen members.
 * D-014: a teacher or school admin assignment can add an operator-made role
 * in the same step (checkbox "역할도 함께 부여"); removal keeps roles.
 */
final class SaveSchoolMembersActionHandler implements ActionHandler
{
    private const ACTION = 'oj_school_members_save';

    public function __construct(
        private readonly SchoolService $schools,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses,
        private readonly ?SchoolRoleGrantService $roleGrants = null
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $schoolId = $request->bodyInt('school_id');
        $back = '/oj-console/schools/' . max(0, $schoolId);
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, SchoolService::CAPABILITY)->userId();
            if ($request->bodyString('operation') === 'remove') {
                $removed = $this->schools->remove($actorUserId, $schoolId, $request->bodyIntList('user_ids'));
                if ($removed === 0) {
                    throw new DomainException('뺄 사람을 고르세요.');
                }

                return $this->responses->redirect($back, new UiMessage(
                    'auth.school_members_removed', MessageTone::Success, '구성원 정리 완료',
                    $removed . '명을 이 학교에서 뺐습니다. 역할은 그대로 남습니다(다른 학교에도 속할 수 있습니다). 필요하면 사용자 역할 화면에서 빼세요.'
                ), $actorUserId);
            }

            $role = SchoolRole::tryFrom($request->bodyString('role'));
            if ($role === null) {
                throw new DomainException('역할을 고르세요.');
            }
            $grantRole = $role !== SchoolRole::Student && $this->roleGrants !== null
                && $request->bodyString('grant_' . $role->value) === '1'
                ? $request->bodyString('grant_' . $role->value . '_role') : '';
            if ($grantRole !== '') {
                // Refuse before anyone is assigned.
                $this->roleGrants?->assertCanGrant($actorUserId, $role, $grantRole);
            }
            $logins = preg_split('/\R/u', $request->bodyString('logins')) ?: [];
            $result = $this->schools->assign($actorUserId, $schoolId, $logins, $role);
            $message = $result['assigned'] . '명을 ' . $role->label() . '(으)로 배정했습니다.';
            $warning = false;
            if ($grantRole !== '' && $this->roleGrants !== null) {
                $school = $this->schools->find($schoolId);
                $granted = $this->roleGrants->grant(
                    $actorUserId,
                    $school === null || $school->isDefault() ? 0 : $school->id(),
                    $school?->name() ?? '',
                    $role,
                    $grantRole,
                    $result['user_ids']
                );
                $label = $this->roleGrants->roleChoices()[$grantRole] ?? $grantRole;
                $message .= ' ' . $label . ' 역할: ' . count($granted['granted']) . '명에게 부여'
                    . ($granted['already'] !== [] ? ', ' . count($granted['already']) . '명은 이미 있음' : '') . '.';
                if ($granted['refused'] !== []) {
                    $warning = true;
                    $message .= ' 역할을 주지 못한 아이디: ' . implode(', ', array_slice($granted['refused'], 0, 20))
                        . (count($granted['refused']) > 20 ? ' 외 ' . (count($granted['refused']) - 20) . '개' : '');
                }
            }
            if ($result['missing'] !== []) {
                $message .= ' 찾지 못한 아이디: ' . implode(', ', array_slice($result['missing'], 0, 20))
                    . (count($result['missing']) > 20 ? ' 외 ' . (count($result['missing']) - 20) . '개' : '');
            }

            return $this->responses->redirect($back, new UiMessage(
                'auth.school_members_assigned',
                $result['missing'] === [] && ! $warning ? MessageTone::Success : MessageTone::Warning,
                '구성원 배정',
                $message
            ), $actorUserId);
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId, $back);
        } catch (Throwable) {
            return $this->failure('구성원을 저장하지 못했습니다.', $actorUserId, $back);
        }
    }

    private function failure(string $message, int $actorUserId, string $back): HttpResponse
    {
        return $this->responses->redirect($back, new UiMessage(
            'auth.school_members_failed', MessageTone::Danger, '구성원 저장 실패', $message
        ), $actorUserId);
    }
}
