<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\RoleMigrationService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/**
 * D-014 화면 4 "한 번에 정리해 옮기기" (site operators only):
 * - TEMPLATE: 견본으로 만들기 — creates the 교사 / 학교 운영 담당 role.
 * - SAVE: stores one step's choices in the operator's plan (nothing else changes).
 * - APPLY: applies the recomputed plan, or sends the operator back when the
 *   data changed since they confirmed it.
 */
final class RoleMigrationActionHandler implements ActionHandler
{
    public const TEMPLATE = 'oj_role_migration_template';
    public const SAVE = 'oj_role_migration_save';
    public const APPLY = 'oj_role_migration_apply';
    public const PATH = '/oj-console/roles/migrate';

    public function __construct(
        private readonly string $action,
        private readonly RoleMigrationService $migration,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $reference = $request->bodyString('plan');
        try {
            $actorUserId = $this->guard->actor($this->action, $request, RoleMigrationService::OPERATOR_CAPABILITY)->userId();

            return match ($this->action) {
                self::TEMPLATE => $this->createTemplateRole($actorUserId, $request, $reference),
                self::APPLY => $this->apply($actorUserId, $reference),
                default => $this->save($actorUserId, $request, $reference),
            };
        } catch (DomainException $error) {
            return $this->back($actorUserId, $reference, $request, $error->getMessage());
        } catch (Throwable) {
            return $this->back($actorUserId, $reference, $request, '처리하지 못했습니다. 잠시 뒤 다시 시도해 주세요.');
        }
    }

    private function createTemplateRole(int $actorUserId, HttpRequest $request, string $reference): HttpResponse
    {
        $roleKey = $this->migration->createTemplateRole($actorUserId, $request->bodyString('template'));

        return $this->responses->redirect($this->url(1, $reference), new UiMessage(
            'auth.role_migration_template_created',
            MessageTone::Success,
            '추천 역할을 만들었습니다',
            $this->migration->roleLabel($roleKey) . ' 역할을 견본 그대로 만들었습니다. 필요하면 역할 고치기에서 바꾸세요.'
        ), $actorUserId);
    }

    private function save(int $actorUserId, HttpRequest $request, string $reference): HttpResponse
    {
        $plan = $reference !== '' ? $this->migration->loadPlan($reference, $actorUserId) : null;
        if ($plan === null) {
            if ($request->bodyInt('step') !== 1) {
                throw new DomainException('정리해 옮기기 계획이 만료되었습니다. 1단계부터 다시 확인하세요.');
            }
            $plan = $this->migration->newPlan();
            $reference = '';
        }
        $body = $request->body();
        $step = $request->bodyInt('step');
        $page = max(1, $request->bodyInt('page', 1));
        $go = $request->bodyString('go');

        if ($step === 1) {
            $skip = is_array($body['skip'] ?? null) ? $body['skip'] : [];
            $plan['skip'] = [];
            foreach ([RoleMigrationService::TEMPLATE_TEACHER, RoleMigrationService::TEMPLATE_SCHOOL_OPERATOR] as $key) {
                if (! empty($skip[$key])) {
                    $plan['skip'][$key] = true;
                }
            }
            $plan['snapshot'] = null;
            $missing = $this->migration->missingTemplates($plan);
            if ($missing !== []) {
                throw new DomainException(implode(', ', $missing) . ' 역할을 만들거나, 그 견본을 건너뛴다고 표시해 주세요.');
            }
            $plan['reached'] = max((int) $plan['reached'], 2);
            $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

            return $this->responses->redirect($this->url(2, $reference), $this->saved('사람별 추천 역할과 바뀌는 권한을 확인하세요.'), $actorUserId);
        }

        if ($step === 2) {
            $choices = is_array($body['choice'] ?? null) ? $body['choice'] : [];
            $roles = $this->migration->roleChoices();
            foreach ($choices as $userId => $choice) {
                $choice = is_string($choice) ? $choice : '';
                if ((int) $userId < 1) {
                    continue;
                }
                if ($choice === RoleMigrationService::CHOICE_RECOMMENDED) {
                    unset($plan['choices'][(string) (int) $userId]);
                } elseif ($choice === RoleMigrationService::CHOICE_NONE || isset($roles[$choice])) {
                    $plan['choices'][(string) (int) $userId] = $choice;
                }
            }
            $plan['snapshot'] = null;
            [$nextStep, $nextPage] = match ($go) {
                'prev' => [2, max(1, $page - 1)],
                'next' => [2, $page + 1],
                'step1' => [1, 1],
                'step3' => [3, 1],
                default => [2, $page],
            };
            $plan['reached'] = max((int) $plan['reached'], $nextStep);
            $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

            return $this->responses->redirect($this->url($nextStep, $reference, $nextPage), $this->saved('선택을 저장했습니다. 적용하기 전에는 아무것도 바뀌지 않습니다.'), $actorUserId);
        }

        if ($step === 3) {
            $decisions = is_array($body['decision'] ?? null) ? $body['decision'] : [];
            foreach (array_map('intval', is_array($body['shown'] ?? null) ? $body['shown'] : []) as $userId) {
                if ($userId < 1) {
                    continue;
                }
                $drops = [];
                foreach (is_array($decisions[$userId] ?? null) ? $decisions[$userId] : [] as $roleKey => $decision) {
                    if ($decision === 'drop' && is_string($roleKey)) {
                        $drops[] = $roleKey;
                    }
                }
                if ($drops === []) {
                    unset($plan['drops'][(string) $userId]);
                } else {
                    $plan['drops'][(string) $userId] = $drops;
                }
            }
            $plan['accepted'] = $request->bodyBool('accept');
            $plan['snapshot'] = null;
            if ($go === 'step4') {
                $plans = $this->migration->allPlans($plan);
                if ($this->migration->summarize($plans)['losing'] > 0 && ! $plan['accepted']) {
                    $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

                    return $this->responses->redirect($this->url(3, $reference, $page), new UiMessage(
                        'auth.role_migration_failed',
                        MessageTone::Danger,
                        '정리해 옮기기',
                        '잃는 권한이 있습니다. 확인했다는 칸을 체크한 뒤 다음으로 넘어가세요.'
                    ), $actorUserId);
                }
                $plan['snapshot'] = $this->migration->snapshot($plans);
                $plan['reached'] = 4;
                $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

                return $this->responses->redirect($this->url(4, $reference), $this->saved('적용할 내용을 마지막으로 확인하세요.'), $actorUserId);
            }
            [$nextStep, $nextPage] = match ($go) {
                'prev' => [3, max(1, $page - 1)],
                'next' => [3, $page + 1],
                'step2' => [2, 1],
                default => [3, $page],
            };
            $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

            return $this->responses->redirect($this->url($nextStep, $reference, $nextPage), $this->saved('선택을 저장했습니다.'), $actorUserId);
        }

        if ($step === 4) {
            // 다시 확인: the operator has seen what changed since the preview.
            if (! is_array($plan['snapshot'])) {
                throw new DomainException('3단계 확인을 먼저 마치세요.');
            }
            $plans = $this->migration->allPlans($plan);
            if ($this->migration->summarize($plans)['losing'] > 0 && ! $plan['accepted']) {
                throw new DomainException('잃는 권한을 3단계에서 확인해 주세요.');
            }
            $plan['snapshot'] = $this->migration->snapshot($plans);
            $reference = $this->migration->savePlan($actorUserId, $reference, $plan);

            return $this->responses->redirect($this->url(4, $reference), $this->saved('바뀐 내용으로 다시 확인했습니다. 아래 요약을 보고 적용하세요.'), $actorUserId);
        }

        throw new DomainException('단계를 다시 고르세요.');
    }

    private function apply(int $actorUserId, string $reference): HttpResponse
    {
        $result = $this->migration->apply($actorUserId, $reference);
        if ($result['status'] === 'changed') {
            return $this->responses->redirect($this->url(4, $reference), new UiMessage(
                'auth.role_migration_changed',
                MessageTone::Warning,
                '미리보기 뒤에 바뀐 내용이 있습니다',
                '아무것도 적용하지 않았습니다. 바뀐 사람을 확인하고 다시 확인을 누른 뒤 적용하세요: ' . implode(', ', array_slice($result['changed'], 0, 10))
                    . (count($result['changed']) > 10 ? ' 외 ' . (count($result['changed']) - 10) . '명' : '')
            ), $actorUserId);
        }

        return $this->responses->redirect(self::PATH . '?step=done&result=' . rawurlencode((string) $result['result']), new UiMessage(
            'auth.role_migration_applied',
            MessageTone::Success,
            '정리해 옮기기를 적용했습니다',
            '바뀐 내용은 변경 기록에 남았고 다른 사이트 운영자에게 알렸습니다.'
        ), $actorUserId);
    }

    private function back(int $actorUserId, string $reference, HttpRequest $request, string $message): HttpResponse
    {
        $step = match ($this->action) {
            self::APPLY => 4,
            self::TEMPLATE => 1,
            default => max(1, min(4, $request->bodyInt('step', 1))),
        };
        if ($reference !== '' && $actorUserId > 0 && $this->migration->loadPlan($reference, $actorUserId) === null) {
            $reference = '';
            $step = 1;
        }

        return $this->responses->redirect($this->url($step, $reference, max(1, $request->bodyInt('page', 1))), new UiMessage(
            'auth.role_migration_failed',
            MessageTone::Danger,
            '정리해 옮기기',
            $message
        ), $actorUserId);
    }

    private function saved(string $body): UiMessage
    {
        return new UiMessage('auth.role_migration_saved', MessageTone::Info, '저장했습니다', $body);
    }

    private function url(int $step, string $reference, int $page = 1): string
    {
        $query = ['step' => $step];
        if ($reference !== '') {
            $query['plan'] = $reference;
        }
        if ($page > 1) {
            $query['page'] = $page;
        }

        return self::PATH . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
