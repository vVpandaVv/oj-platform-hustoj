<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Application\RoleMigrationService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\RoleMigrationActionHandler;

/**
 * D-014 화면 4 "한 번에 정리해 옮기기" (/oj-console/roles/migrate), site
 * operators only. Four server-rendered steps — 추천 역할 확인, 사람별
 * 미리보기, 확인 필요, 적용 — and a result page. Pages only read; every
 * choice is posted to RoleMigrationActionHandler and kept in the operator's
 * plan. Nothing changes until 적용.
 */
final class RoleMigrationPageHandler implements RouteHandler
{
    private const STEPS = [1 => '추천 역할 확인', 2 => '사람별 미리보기', 3 => '확인 필요', 4 => '적용'];
    private const OPERATORS_SHOWN = 20;

    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly RoleMigrationService $migration,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly CurrentAccountProvider $accounts
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        if (! $this->migration->isOperator($actor)) {
            return $this->pages->respond('정리해 옮기기', $this->header('') . '<div class="ojp-notice ojp-notice--warning" role="status">'
                . '<p>정리해 옮기기는 사이트 운영자만 할 수 있습니다.</p></div>', 'users.roles', $request, 403);
        }

        if ($request->queryString('step') === 'done') {
            return $this->pages->respond('정리해 옮기기', $this->renderResult($actor, $request->queryString('result')), 'users.roles', $request);
        }

        $reference = $request->queryString('plan');
        $plan = $reference !== '' ? $this->migration->loadPlan($reference, $actor) : null;
        $expired = $reference !== '' && $plan === null;
        if ($plan === null) {
            $reference = '';
        }
        $step = (int) $request->queryString('step', '1');
        $reached = $plan === null ? 1 : (int) $plan['reached'];
        if ($step < 1 || $step > 4 || $step > $reached) {
            $step = min(max(1, $step), $reached);
        }
        if ($step === 4 && ! is_array($plan['snapshot'] ?? null)) {
            $step = 3;
        }
        $page = max(1, (int) $request->queryString('page', '1'));

        $body = match ($step) {
            2 => $this->renderPeople($plan ?? $this->migration->newPlan(), $reference, $page),
            3 => $this->renderConfirm($plan ?? $this->migration->newPlan(), $reference, $page),
            4 => $this->renderApply($plan ?? $this->migration->newPlan(), $reference),
            default => $this->renderTemplates($plan, $reference),
        };

        return $this->pages->respond(
            '정리해 옮기기',
            $this->header($this->stepNav($step, $reached, $reference))
                . ($expired ? '<div class="ojp-notice ojp-notice--warning" role="status"><p>이전 계획이 만료되어 1단계부터 다시 시작합니다. 아무것도 바뀌지 않았습니다.</p></div>' : '')
                . $body,
            'users.roles',
            $request
        );
    }

    private function header(string $steps): string
    {
        return '<header class="ojp-page-header"><div><a class="ojp-back-link" href="/oj-console/roles">‹ 역할과 권한</a>'
            . '<p class="ojp-eyebrow">역할과 권한</p><h1>한 번에 정리해 옮기기</h1>'
            . '<p>기본 업무 역할과 거기에 남은 애드온 권한을 가진 사람을 운영 역할로 옮깁니다. 마지막 적용 전에는 아무것도 바뀌지 않습니다.</p>'
            . '</div></header>' . $steps;
    }

    private function stepNav(int $current, int $reached, string $reference): string
    {
        $items = '';
        foreach (self::STEPS as $number => $label) {
            $text = '<span class="ojp-migrate-steps__number" aria-hidden="true">' . $number . '</span><span>' . $label . '</span>';
            $class = 'ojp-migrate-steps__item' . ($number === $current ? ' is-current' : ($number < $current ? ' is-done' : ''));
            if ($number === $current) {
                $items .= '<li class="' . $class . '" aria-current="step"><span class="ojp-migrate-steps__chip">' . $text . '</span></li>';
            } elseif ($number <= $reached) {
                $items .= '<li class="' . $class . '"><a class="ojp-migrate-steps__chip" href="' . $this->escape($this->url($number, $reference)) . '">' . $text . '</a></li>';
            } else {
                $items .= '<li class="' . $class . '"><span class="ojp-migrate-steps__chip">' . $text . '</span></li>';
            }
        }

        return '<nav aria-label="정리해 옮기기 단계"><ol class="ojp-migrate-steps">' . $items . '</ol></nav>';
    }

    /** @param array<string, mixed>|null $plan */
    private function renderTemplates(?array $plan, string $reference): string
    {
        $status = $this->migration->templateStatus();
        $cards = '';
        $skips = '';
        foreach ($status as $key => $item) {
            $ready = $item['role'] !== null;
            $state = $ready
                ? '<p><span class="ojp-status-badge ojp-status-badge--success">준비됨</span> 만든 역할: <strong>' . $this->escape($item['roleLabel']) . '</strong></p>'
                : '<p><span class="ojp-status-badge ojp-status-badge--warning">없음</span> 이 견본으로 만든 역할이 아직 없습니다.</p>';
            $actions = $ready
                ? '<a class="ojp-button" href="/oj-console/roles/edit?role=' . rawurlencode((string) $item['role']) . '" target="_blank" rel="noopener">역할 고치기 (새 탭)</a>'
                : '<form method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
                    . $this->security->hiddenFields(RoleMigrationActionHandler::TEMPLATE)
                    . '<input type="hidden" name="plan" value="' . $this->escape($reference) . '">'
                    . '<input type="hidden" name="template" value="' . $this->escape($key) . '">'
                    . '<button class="ojp-button ojp-button--primary" type="submit">견본으로 만들기</button></form>'
                    . '<a class="ojp-button" href="/oj-console/roles/edit?template=' . rawurlencode($key) . '" target="_blank" rel="noopener">고쳐서 만들기 (새 탭)</a>';
            $cards .= '<li class="ojp-role-card"><div><h3>' . $this->escape($item['label']) . '</h3>'
                . '<p>' . $this->escape($item['description']) . '</p>' . $state . '</div>'
                . '<div class="ojp-command-group">' . $actions . '</div></li>';
            if (! $ready) {
                $skips .= '<label class="ojp-check"><input type="checkbox" name="skip[' . $this->escape($key) . ']" value="1"'
                    . (! empty($plan['skip'][$key]) ? ' checked' : '') . '><span>' . $this->escape($item['label'])
                    . ' 견본 건너뛰기 <small>이 견본의 역할은 추천하지 않습니다.</small></span></label>';
            }
        }

        return '<section class="ojp-section" aria-labelledby="migrate-templates"><div class="ojp-section-heading"><div>'
            . '<h2 id="migrate-templates">1. 추천 역할 확인</h2>'
            . '<p>학교 관리자는 학교 운영 담당, 교사와 수업·그룹·대회·문제 업무 역할을 가진 사람은 교사 역할을 추천합니다.'
            . ' 견본으로 만들기는 견본의 이름과 권한 그대로 역할을 만들고 변경 기록에 남깁니다. 이전용 역할은 만들지 않습니다.</p></div></div>'
            . '<ul class="ojp-role-cards">' . $cards . '</ul>'
            . '<form class="ojp-migrate-form" method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields(RoleMigrationActionHandler::SAVE)
            . '<input type="hidden" name="plan" value="' . $this->escape($reference) . '">'
            . '<input type="hidden" name="step" value="1">'
            . ($skips !== '' ? '<fieldset class="ojp-role-fieldset"><legend>만들지 않고 넘어가기</legend>' . $skips . '</fieldset>' : '')
            . '<div class="ojp-command-group"><button class="ojp-button ojp-button--primary" type="submit">다음: 사람별 미리보기</button></div>'
            . '</form></section>';
    }

    /** @param array<string, mixed> $plan */
    private function renderPeople(array $plan, string $reference, int $page): string
    {
        $candidates = $this->migration->candidates();
        $total = count($candidates['ids']);
        $pages = max(1, (int) ceil($total / RoleMigrationService::PAGE_SIZE));
        $page = min($page, $pages);
        $people = $this->migration->plansFor(array_slice($candidates['ids'], ($page - 1) * RoleMigrationService::PAGE_SIZE, RoleMigrationService::PAGE_SIZE), $plan);
        $roles = $this->migration->roleChoices();

        $rows = '';
        foreach ($people as $person) {
            $options = '<option value="' . RoleMigrationService::CHOICE_RECOMMENDED . '"' . ($person['choice'] === RoleMigrationService::CHOICE_RECOMMENDED ? ' selected' : '') . '>추천대로 ('
                . $this->escape($person['recommendedLabel'] !== '' ? $person['recommendedLabel'] : '변경 없음') . ')</option>';
            foreach ($roles as $key => $label) {
                $options .= '<option value="' . $this->escape($key) . '"' . ($person['choice'] === $key ? ' selected' : '') . '>' . $this->escape($label) . '</option>';
            }
            $options .= '<option value="' . RoleMigrationService::CHOICE_NONE . '"' . ($person['choice'] === RoleMigrationService::CHOICE_NONE ? ' selected' : '') . '>변경 없음</option>';
            $id = $person['userId'];
            $rows .= '<tr' . ($person['changed'] ? '' : ' class="is-off"') . '><th scope="row">' . $this->person($person) . '</th>'
                . '<td data-label="지금">' . $this->escape(implode(', ', $person['roleLabelsBefore'])) . '</td>'
                . '<td data-label="추천">' . ($person['recommendedLabel'] !== '' ? '<strong>' . $this->escape($person['recommendedLabel']) . '</strong>' : '변경 없음')
                . ($person['reason'] !== '' ? '<small class="ojp-migrate-note">' . $this->escape($person['reason']) . '</small>' : '') . '</td>'
                . '<td data-label="바뀌는 권한">' . $this->diff($person) . '</td>'
                . '<td data-label="고르기"><label class="ojp-visually-hidden" for="choice-' . $id . '">' . $this->escape($person['name']) . ' 옮길 역할</label>'
                . '<select class="ojp-select" id="choice-' . $id . '" name="choice[' . $id . ']">' . $options . '</select></td></tr>';
        }
        $operators = '';
        if ($candidates['operators'] !== []) {
            $names = [];
            foreach (array_slice($candidates['operators'], 0, self::OPERATORS_SHOWN) as $identity) {
                $names[] = $this->escape($identity->displayName()) . ' (' . $this->escape($identity->userLogin()) . ')';
            }
            $more = count($candidates['operators']) - count($names);
            $operators = '<div class="ojp-notice ojp-notice--info" role="status"><p><strong>그대로 유지: 사이트 운영자 ' . count($candidates['operators']) . '명</strong> · '
                . implode(', ', $names) . ($more > 0 ? ' 외 ' . $more . '명' : '') . '. 관리자 역할은 바꾸지 않습니다.</p></div>';
        }
        $empty = $people === [] ? '<div class="ojp-empty-state"><p>기본 업무 역할, 운영 역할, 학교 교사·관리자 지정을 가진 사람이 없습니다.</p></div>' : '';

        return '<section class="ojp-section" aria-labelledby="migrate-people"><div class="ojp-section-heading"><div>'
            . '<h2 id="migrate-people">2. 사람별 미리보기</h2>'
            . '<p>대상 ' . $total . '명. 학생(학습자)만인 계정은 대상이 아닙니다. 적용하면 고른 역할을 더하고, 그 역할이 모두 담는 기본 업무 역할은 뺍니다.'
            . ' 담지 못하는 기본 업무 역할은 남기고 3단계에서 확인합니다. <span class="ojp-migrate-lost">잃는 권한</span>은 빨간색, '
            . '<span class="ojp-migrate-gained">새 권한</span>은 초록색입니다.</p></div></div>'
            . $operators . $empty
            . '<form class="ojp-migrate-form" method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields(RoleMigrationActionHandler::SAVE)
            . '<input type="hidden" name="plan" value="' . $this->escape($reference) . '">'
            . '<input type="hidden" name="step" value="2"><input type="hidden" name="page" value="' . $page . '">'
            . ($rows !== '' ? '<div class="ojp-table-wrap"><table class="ojp-table ojp-role-addon-table ojp-migrate-table"><thead><tr>'
                . '<th scope="col">사람</th><th scope="col">지금</th><th scope="col">추천</th><th scope="col">바뀌는 권한</th><th scope="col">고르기</th>'
                . '</tr></thead><tbody>' . $rows . '</tbody></table></div>' : '')
            . '<div class="ojp-command-group">'
            . ($rows !== '' ? '<button class="ojp-button" type="submit" name="go" value="stay">선택 반영해 다시 계산</button>' : '')
            . '<button class="ojp-button" type="submit" name="go" value="step1">이전 단계</button>'
            . '<button class="ojp-button ojp-button--primary" type="submit" name="go" value="step3">다음: 확인 필요</button>'
            . '</div>'
            . $this->pager($page, $pages)
            . '</form></section>';
    }

    /** @param array<string, mixed> $plan */
    private function renderConfirm(array $plan, string $reference, int $page): string
    {
        $plans = $this->migration->allPlans($plan);
        $needed = $this->migration->needingConfirmation($plans);
        $summary = $this->migration->summarize($plans);
        $pages = max(1, (int) ceil(count($needed) / RoleMigrationService::PAGE_SIZE));
        $page = min($page, $pages);
        $items = '';
        $shown = '';
        foreach (array_slice($needed, ($page - 1) * RoleMigrationService::PAGE_SIZE, RoleMigrationService::PAGE_SIZE) as $person) {
            $id = $person['userId'];
            $shown .= '<input type="hidden" name="shown[]" value="' . $id . '">';
            $decisions = '';
            foreach ($person['uncovered'] as $roleKey) {
                $drop = in_array($roleKey, $person['drops'], true);
                $name = 'decision[' . $id . '][' . $this->escape($roleKey) . ']';
                $decisions .= '<fieldset class="ojp-migrate-decision"><legend>' . $this->escape($this->migration->roleLabel($roleKey))
                    . ' <small>' . $this->escape($person['targetLabel']) . ' 역할이 모두 담지 않는 기본 업무 역할</small></legend>'
                    . '<label class="ojp-check"><input type="radio" name="' . $name . '" value="keep"' . ($drop ? '' : ' checked') . '><span>남기기 (원래 뜻 그대로 함께 가짐)</span></label>'
                    . '<label class="ojp-check"><input type="radio" name="' . $name . '" value="drop"' . ($drop ? ' checked' : '') . '><span>빼기</span></label></fieldset>';
            }
            $addon = '';
            if ($person['lostAddon'] !== []) {
                $addon = '<p class="ojp-migrate-note">기본 업무 역할의 애드온 권한은 모두 빠집니다. 계속 필요하면 '
                    . ($person['target'] !== '' && isset($this->migration->roleChoices()[$person['target']])
                        ? '<a class="ojp-action-link" href="/oj-console/roles/edit?role=' . rawurlencode($person['target']) . '" target="_blank" rel="noopener">'
                            . $this->escape($person['targetLabel']) . ' 역할에 그 단계를 더하세요 (새 탭)</a>. 고친 뒤 이 화면을 다시 열면 반영됩니다.'
                        : '2단계에서 그 단계를 담은 운영 역할을 고르세요.')
                    . ' 그렇지 않으면 잃습니다.</p>';
            }
            $items .= '<li class="ojp-migrate-person"><h3>' . $this->person($person) . '</h3>'
                . '<p>' . $this->escape(implode(', ', $person['roleLabelsBefore'])) . ' → <strong>' . $this->escape(implode(', ', $person['roleLabelsAfter'])) . '</strong></p>'
                . $this->diff($person) . $decisions . $addon . '</li>';
        }
        $accept = $summary['losing'] > 0
            ? '<label class="ojp-check ojp-migrate-accept"><input type="checkbox" name="accept" value="1"' . ($plan['accepted'] ? ' checked' : '') . '>'
                . '<span>' . $summary['losing'] . '명이 위의 빨간 권한을 잃는 것을 확인했습니다.</span></label>'
            : '';

        return '<section class="ojp-section" aria-labelledby="migrate-confirm"><div class="ojp-section-heading"><div>'
            . '<h2 id="migrate-confirm">3. 확인 필요</h2>'
            . '<p>고른 역할이 담지 못하는 기본 업무 역할은 사람마다 남길지 뺄지 고릅니다. 빼면 그 역할에서만 오던 권한을 잃습니다.'
            . ' 기본 업무 역할에 남은 애드온 권한은 적용할 때 모두 빠집니다.</p></div></div>'
            . '<form class="ojp-migrate-form" method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields(RoleMigrationActionHandler::SAVE)
            . '<input type="hidden" name="plan" value="' . $this->escape($reference) . '">'
            . '<input type="hidden" name="step" value="3"><input type="hidden" name="page" value="' . $page . '">' . $shown
            . ($items !== '' ? '<ul class="ojp-migrate-people">' . $items . '</ul>' : '<div class="ojp-empty-state"><p>확인할 항목이 없습니다. 모든 권한이 그대로 이어집니다.</p></div>')
            . $accept
            . '<div class="ojp-command-group">'
            . ($items !== '' ? '<button class="ojp-button" type="submit" name="go" value="stay">선택 반영해 다시 계산</button>' : '')
            . '<button class="ojp-button" type="submit" name="go" value="step2">이전 단계</button>'
            . '<button class="ojp-button ojp-button--primary" type="submit" name="go" value="step4">다음: 적용</button>'
            . '</div>'
            . $this->pager($page, $pages)
            . '</form></section>';
    }

    /** @param array<string, mixed> $plan */
    private function renderApply(array $plan, string $reference): string
    {
        $plans = $this->migration->allPlans($plan);
        $summary = $this->migration->summarize($plans);
        $changed = $this->migration->changedSinceSnapshot($plan, $plans);
        $leftovers = $this->migration->leftoverRoleCount();
        $metrics = '<dl class="ojp-metrics">'
            . $this->metric('바뀌는 사람', $summary['changed'] . '명')
            . $this->metric('더하는 역할', (string) $summary['rolesAdded'])
            . $this->metric('빼는 역할', (string) $summary['rolesRemoved'])
            . $this->metric('잃는 권한', (string) $summary['lost'])
            . $this->metric('새 권한', (string) $summary['gained'])
            . $this->metric('애드온 권한을 정리할 기본 역할', $leftovers . '개')
            . '</dl>';
        $list = '';
        foreach ($plans as $person) {
            if ($person['changed']) {
                $list .= '<li>' . $this->escape($person['name']) . ' (' . $this->escape($person['login']) . '): '
                    . $this->escape(implode(', ', $person['roleLabelsBefore'])) . ' → ' . $this->escape(implode(', ', $person['roleLabelsAfter'])) . '</li>';
            }
        }
        $form = '<form class="ojp-migrate-form" method="post" action="' . $this->escape($this->actionUrls->actionUrl()) . '">'
            . '<input type="hidden" name="plan" value="' . $this->escape($reference) . '">';
        if ($changed !== []) {
            $items = '';
            foreach ($changed as $line) {
                $items .= '<li>' . $this->escape($line) . '</li>';
            }

            $body = '<div class="ojp-notice ojp-notice--warning" role="status"><p><strong>미리보기 뒤에 바뀐 사람 ' . count($changed) . '명</strong></p>'
                . '<p>역할, 학교 소속이나 역할의 권한이 바뀌었습니다. 아래 요약은 지금 기준입니다. 확인한 뒤 다시 확인을 누르면 적용할 수 있습니다.</p>'
                . '<ul class="ojp-migrate-list">' . $items . '</ul></div>'
                . $form . $this->security->hiddenFields(RoleMigrationActionHandler::SAVE) . '<input type="hidden" name="step" value="4">'
                . '<div class="ojp-command-group"><a class="ojp-button" href="' . $this->escape($this->url(3, $reference)) . '">3단계 다시 보기</a>'
                . '<button class="ojp-button ojp-button--primary" type="submit">바뀐 내용으로 다시 확인</button></div></form>';
        } elseif ($summary['changed'] === 0 && $leftovers === 0) {
            $body = '<div class="ojp-notice ojp-notice--success" role="status"><p>옮길 사람이 없습니다. 이미 정리되어 있습니다.</p></div>'
                . '<div class="ojp-command-group"><a class="ojp-button" href="/oj-console/roles">역할과 권한으로</a></div>';
        } else {
            $body = $form . $this->security->hiddenFields(RoleMigrationActionHandler::APPLY)
                . '<p>적용하면 사람마다 역할을 바꾸고, 기본 업무 역할에서 애드온 권한을 모두 뺍니다. 사람마다 한 줄씩 변경 기록에 남고 다른 사이트 운영자에게 알립니다.'
                . ' 적용할 때 모든 내용을 다시 계산해, 미리보기 뒤에 바뀐 것이 있으면 적용하지 않고 이 화면으로 돌아옵니다.</p>'
                . '<div class="ojp-command-group"><a class="ojp-button" href="' . $this->escape($this->url(3, $reference)) . '">이전 단계</a>'
                . '<button class="ojp-button ojp-button--primary" type="submit" data-ojp-confirm="' . $summary['changed'] . '명의 역할을 바꾸고 기본 업무 역할의 애드온 권한을 정리할까요?">적용</button></div></form>';
        }

        return '<section class="ojp-section" aria-labelledby="migrate-apply"><div class="ojp-section-heading"><div>'
            . '<h2 id="migrate-apply">4. 적용</h2><p>아래 내용으로 한 번에 적용합니다.</p></div></div>'
            . $metrics
            . ($list !== '' ? '<details class="ojp-migrate-details"><summary>바뀌는 사람 ' . $summary['changed'] . '명 보기</summary><ul class="ojp-migrate-list">' . $list . '</ul></details>' : '')
            . $body . '</section>';
    }

    private function renderResult(int $actor, string $reference): string
    {
        $result = $this->migration->loadResult($reference, $actor);
        if ($result === null) {
            return $this->header('') . '<div class="ojp-notice ojp-notice--info" role="status"><p>적용 결과를 찾지 못했습니다. 변경 기록에서 확인하세요.</p></div>'
                . '<div class="ojp-command-group"><a class="ojp-button" href="/oj-console/changes">변경 기록 보기</a><a class="ojp-button" href="/oj-console/roles">역할과 권한으로</a></div>';
        }
        $refused = is_array($result['refused'] ?? null) ? $result['refused'] : [];
        $refusedHtml = '';
        if ($refused !== []) {
            $items = '';
            foreach ($refused as $line) {
                $items .= '<li>' . $this->escape((string) $line) . '</li>';
            }
            $refusedHtml = '<div class="ojp-notice ojp-notice--warning" role="status"><p><strong>역할을 바꾸지 못한 사람 ' . count($refused) . '명</strong> · 역할 배정 규칙에 막혔습니다. 사용자 화면에서 직접 확인하세요.</p>'
                . '<ul class="ojp-migrate-list">' . $items . '</ul></div>';
        }

        return $this->header('') . '<section class="ojp-section" aria-labelledby="migrate-result"><div class="ojp-section-heading"><div>'
            . '<h2 id="migrate-result">적용 결과</h2><p>다시 열면 이미 옮긴 사람은 바뀔 것이 없다고 나옵니다.</p></div></div>'
            . '<dl class="ojp-metrics">'
            . $this->metric('바뀐 사람', (int) ($result['changed'] ?? 0) . '명')
            . $this->metric('더한 역할', (string) (int) ($result['rolesAdded'] ?? 0))
            . $this->metric('뺀 역할', (string) (int) ($result['rolesRemoved'] ?? 0))
            . $this->metric('잃은 권한', (string) (int) ($result['lost'] ?? 0))
            . $this->metric('새 권한', (string) (int) ($result['gained'] ?? 0))
            . $this->metric('애드온 권한을 정리한 기본 역할', (int) ($result['cleaned'] ?? 0) . '개')
            . '</dl>' . $refusedHtml
            . '<div class="ojp-command-group"><a class="ojp-button ojp-button--primary" href="/oj-console/roles">역할과 권한으로</a>'
            . '<a class="ojp-button" href="/oj-console/changes">변경 기록 보기</a>'
            . '<a class="ojp-button" href="' . RoleMigrationActionHandler::PATH . '">다시 확인하기</a></div></section>';
    }

    /** @param array<string, mixed> $person */
    private function person(array $person): string
    {
        return '<a class="ojp-table-title" href="/oj-console/users/' . (int) $person['userId'] . '/permissions">' . $this->escape($person['name']) . '</a>'
            . ' <small class="ojp-migrate-note">' . $this->escape($person['login'])
            . ($person['schools'] !== [] ? ' · ' . $this->escape(implode(', ', $person['schools'])) : '') . '</small>';
    }

    /** @param array<string, mixed> $person */
    private function diff(array $person): string
    {
        if (! $person['changed']) {
            return '<span class="ojp-muted">바뀌는 것 없음</span>';
        }
        $html = '<ul class="ojp-migrate-diff">';
        if ($person['lostLabels'] !== []) {
            $html .= '<li class="ojp-migrate-lost">− 잃는 권한 ' . count($person['lostLabels']) . '개: ' . $this->escape(implode(', ', $person['lostLabels'])) . '</li>';
        }
        if ($person['gainedLabels'] !== []) {
            $html .= '<li class="ojp-migrate-gained">+ 새 권한 ' . count($person['gainedLabels']) . '개: ' . $this->escape(implode(', ', $person['gainedLabels'])) . '</li>';
        }
        if ($person['removed'] !== []) {
            $html .= '<li>뺄 역할: ' . $this->escape(implode(', ', array_map(fn (string $r): string => $this->migration->roleLabel($r), $person['removed']))) . '</li>';
        }
        if ($person['added'] !== []) {
            $html .= '<li>더할 역할: ' . $this->escape(implode(', ', array_map(fn (string $r): string => $this->migration->roleLabel($r), $person['added']))) . '</li>';
        }
        $kept = array_values(array_diff($person['uncovered'], $person['drops']));
        if ($kept !== []) {
            $html .= '<li>남는 기본 역할: ' . $this->escape(implode(', ', array_map(fn (string $r): string => $this->migration->roleLabel($r), $kept))) . '</li>';
        }
        if ($person['lostLabels'] === [] && $person['gainedLabels'] === []) {
            $html .= '<li>권한은 그대로</li>';
        }

        return $html . '</ul>';
    }

    private function pager(int $page, int $pages): string
    {
        if ($pages <= 1) {
            return '';
        }

        return '<nav class="ojp-pagination" aria-label="사람 목록 페이지">'
            . ($page > 1 ? '<button class="ojp-button ojp-button--small" type="submit" name="go" value="prev">이전</button>' : '<span></span>')
            . '<span>' . $page . ' / ' . $pages . '</span>'
            . ($page < $pages ? '<button class="ojp-button ojp-button--small" type="submit" name="go" value="next">다음</button>' : '<span></span>')
            . '</nav>';
    }

    private function metric(string $label, string $value): string
    {
        return '<div><dt>' . $this->escape($label) . '</dt><dd>' . $this->escape($value) . '</dd></div>';
    }

    private function url(int $step, string $reference): string
    {
        $query = ['step' => $step];
        if ($reference !== '') {
            $query['plan'] = $reference;
        }

        return RoleMigrationActionHandler::PATH . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
