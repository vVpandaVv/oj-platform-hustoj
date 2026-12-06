<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use OJ\EssayInterview\Core\Plugin;
use WP_Error;

/**
 * Saved learning content and rubrics. Importing copies the payload into a draft, so editing a saved item
 * never changes an assessment that already used it. Shared items are read-only for other teachers.
 *
 * D-013 (Addon API 1.14): every saved item is a platform shared material `library_item`. New items are
 * registered with the chosen scope (default 학교 내부); visibility follows the scope and only the creator and
 * co-editors delete or change sharing. Items saved before the upgrade (not registered) keep the legacy rule:
 * `shared = 1` acts as 사이트 공개, `shared = 0` as 나만, creator = `owner_id`. The owner registers such an
 * item with that scope the first time they open its sharing settings. Built-in rubrics stay global and
 * read-only. On older platforms the previous rule (owner or shared flag) applies unchanged.
 */
final class Library
{
    public const ITEM_TYPE = 'library_item';
    public const CONSOLE_PATH = '/oj-console/addons/oj-essay-interview';
    private const SCOPES = ['private', 'school', 'site'];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'oj_essay_library';
    }

    private static function level(int $score, string $description): array
    {
        return ['score' => $score, 'description' => $description];
    }

    /** Built-in rubrics every teacher can start from. */
    public static function builtins(): array
    {
        $four = static fn (string $full, string $most, string $some): array => [
            self::level(0, '학생의 답변에서 이 기준에 해당하는 수행이 아직 드러나지 않았다.'), self::level(4, $some), self::level(7, $most), self::level(10, $full)];
        return [
            ['id' => 'builtin-1', 'kind' => 'rubric', 'title' => '설명·근거·적용 3항목', 'shared' => true, 'builtin' => true, 'owner' => false,
                'payload' => ['rubric' => [
                    ['label' => '원리 설명', 'goal' => '현상이 일어나는 까닭을 학습한 원리로 설명한다.', 'unobservedScore' => 0,
                        'levels' => $four('원리를 정확히 들어 현상의 까닭을 자기 말로 설명했다.', '원리를 들어 설명했으나 일부 연결이 빠졌다.', '현상만 말하고 원리와 연결하지 못했다.')],
                    ['label' => '근거 제시', 'goal' => '자신의 설명을 뒷받침하는 근거를 든다.', 'unobservedScore' => 0,
                        'levels' => $four('설명과 직접 관련된 근거를 들고 그 관계를 설명했다.', '관련된 근거를 들었으나 관계 설명이 부족했다.', '근거가 설명과 잘 이어지지 않았다.')],
                    ['label' => '생활 적용', 'goal' => '배운 원리를 새로운 상황에 적용해 판단한다.', 'unobservedScore' => 0,
                        'levels' => $four('새 상황에서 원리를 적용해 판단하고 까닭을 말했다.', '원리를 적용해 판단했으나 까닭이 부족했다.', '판단했으나 원리와 연결하지 못했다.')],
                ]]],
            ['id' => 'builtin-2', 'kind' => 'rubric', 'title' => '개념 이해 1항목', 'shared' => true, 'builtin' => true, 'owner' => false,
                'payload' => ['rubric' => [
                    ['label' => '개념 이해', 'goal' => '핵심 개념의 뜻과 까닭을 자기 말로 설명한다.', 'unobservedScore' => 0,
                        'levels' => $four('뜻과 까닭을 정확히 설명하고 예를 들었다.', '뜻과 까닭을 대체로 설명했다.', '뜻의 일부만 말했다.')],
                ]]],
        ];
    }

    /** Item ids the teacher may open through the platform (registered items only). @return list<int>|null null when unavailable */
    private static function visibleIds(AddonSchoolGatewayV1 $schools, int $teacherId): ?array
    {
        $ids = [];
        try {
            for ($offset = 0; $offset < 5000; $offset += 500) {
                $page = $schools->visibleSharedIds($teacherId, self::ITEM_TYPE, 500, $offset);
                array_push($ids, ...$page);
                if (count($page) < 500) {
                    break;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Who may open and change one stored row.
     * @param list<int>|null $visible registered ids the teacher may open (null = ask the platform for this row)
     * @return array{view: bool, edit: bool, scope: string, registered: bool}
     */
    private static function access(?AddonSchoolGatewayV1 $schools, int $teacherId, array $row, ?array $visible = null): array
    {
        $id = (int) $row['id'];
        $owner = (int) $row['owner_id'] === $teacherId;
        $legacyScope = (int) $row['shared'] === 1 ? 'site' : 'private';
        if ($schools !== null) {
            try {
                $item = $schools->sharedItem(self::ITEM_TYPE, $id);
                if ($item !== null) {
                    $view = $visible !== null ? in_array($id, $visible, true) : $schools->canViewShared($teacherId, self::ITEM_TYPE, $id) === true;
                    return ['view' => $view, 'edit' => $view && $schools->canEditShared($teacherId, self::ITEM_TYPE, $id) === true,
                        'scope' => $item->scope(), 'registered' => true];
                }
            } catch (\Throwable) {
                // The platform could not answer: only the saving teacher keeps access until it can.
                return ['view' => $owner, 'edit' => $owner, 'scope' => $legacyScope, 'registered' => false];
            }
        }
        return ['view' => $owner || $legacyScope === 'site', 'edit' => $owner, 'scope' => $legacyScope, 'registered' => false];
    }

    public static function listing(int $teacherId): array|WP_Error
    {
        global $wpdb;
        $schools = Plugin::schools();
        $visible = $schools !== null ? self::visibleIds($schools, $teacherId) : null;
        $extra = $visible ? ' OR id IN (' . implode(',', array_map('intval', $visible)) . ')' : '';
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE owner_id = %d OR shared = 1' . $extra . ' ORDER BY id DESC', $teacherId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        $items = [];
        foreach ($rows as $row) {
            $access = self::access($schools, $teacherId, $row, $visible);
            if (!$access['view']) {
                continue;
            }
            $items[] = ['id' => (int) $row['id'], 'kind' => $row['kind'], 'title' => $row['title'],
                'shared' => $access['scope'] !== 'private', 'builtin' => false, 'owner' => $access['edit'],
                'summary' => self::summary($row['kind'], json_decode($row['payload'], true) ?: []), 'updatedAt' => Store::stamp($row['updated_at'])]
                + ($schools !== null ? ['scope' => $access['scope']] : []);
        }
        $builtins = array_map(static fn (array $item): array => array_diff_key($item, ['payload' => true]) + ['summary' => self::summary('rubric', $item['payload'])],
            self::builtins());
        return [...$items, ...$builtins];
    }

    /** The class editor receives only level scores and their descriptions from the teacher's own library. */
    public static function classRubricPage(int $actor, int $before): array
    {
        if (!AssessmentShare::allowed($actor)) { throw new \DomainException('내 보관함을 열 권한이 없습니다.'); }
        global $wpdb;
        $values = [$actor];
        $cursor = '';
        if ($before > 0) { $cursor = ' AND id < %d'; $values[] = $before; }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table()
            ." WHERE owner_id=%d AND kind='rubric'".$cursor.' ORDER BY id DESC LIMIT 11', ...$values), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) { throw new \RuntimeException('보관 루브릭을 불러오지 못했습니다.'); }
        $more = count($rows)>10;
        $rows = array_slice($rows,0,10);
        $items = [];
        foreach ($rows as $row) {
            if (!self::access(Plugin::schools(),$actor,$row)['view']) { continue; }
            $saved = json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            $criteria = [];
            foreach ($saved['rubric'] as $criterion) {
                $levels = [];
                foreach ($criterion['levels'] as $level) {
                    if (!is_int($level['score']) || $level['score'] < 0) { throw new \DomainException('저장된 루브릭의 정수 점수를 확인하세요.'); }
                    $levels[] = ['score'=>$level['score'],'label'=>$level['description']];
                }
                $criteria[] = ['name'=>$criterion['label'],'levels'=>$levels];
            }
            $items[] = ['title'=>$row['title'],'criteria'=>$criteria];
        }
        return ['items'=>$items,'next'=>$more ? (int)end($rows)['id'] : null];
    }

    private static function summary(string $kind, array $payload): string
    {
        if ($kind === 'content') {
            return '자료 ' . count($payload['materials'] ?? []) . '개 · 학습 내용 ' . count($payload['units'] ?? []) . '개';
        }
        return count($payload['rubric'] ?? []) . '개 항목 · ' . array_sum(array_map(static fn (array $c): int => max(array_column($c['levels'], 'score')), $payload['rubric'] ?? [])) . '점';
    }

    /** Saves the content (step 1) or rubric (step 2) of one of the teacher's assessments. */
    public static function save(int $teacherId, array $body): array|WP_Error
    {
        global $wpdb;
        $kind = $body['kind'] ?? null;
        $title = $body['title'] ?? null;
        $assignment = $body['assignment'] ?? null;
        $scope = $body['scope'] ?? null;
        if (!in_array($kind, ['content', 'rubric'], true) || !AssignmentInput::validText($title, 120) || !is_int($assignment)
            || !is_bool($body['shared'] ?? false) || ($scope !== null && !in_array($scope, self::SCOPES, true))) {
            return new WP_Error('essay_invalid', '보관할 이름과 종류를 확인해 주세요.', ['status' => 400]);
        }
        $row = Authoring::own($assignment, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($kind === 'content') {
            $content = Authoring::content($row);
            $payload = ['topic' => $row['topic'], 'materials' => $content['materials'], 'units' => $content['units'],
                'outOfScope' => $content['outOfScope'], 'helpEnabled' => Store::policy($row)['helpEnabled']];
        } else {
            $payload = ['rubric' => array_map(static fn (array $c): array => array_diff_key($c, ['coreQuestions' => true]), Store::policy($row)['criteria'])];
            if (!$payload['rubric']) {
                return new WP_Error('essay_invalid', '보관할 루브릭이 없습니다.', ['status' => 400]);
            }
        }
        $schools = Plugin::schools();
        // D-013: new items default to 학교 내부. The legacy flag keeps 사이트 공개 only, so an older platform never widens a scope.
        $scope = $schools === null ? null : ($scope ?? (($body['shared'] ?? false) === true ? 'site' : 'school'));
        $sharedFlag = $scope === null ? (int) ($body['shared'] ?? false) : (int) ($scope === 'site');
        $now = gmdate('Y-m-d H:i:s');
        $saved = $wpdb->insert(self::table(), ['owner_id' => $teacherId, 'kind' => $kind, 'title' => trim($title),
            'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE), 'shared' => $sharedFlag, 'created_at' => $now, 'updated_at' => $now]);
        if (!$saved) {
            return Store::dbError();
        }
        if ($schools !== null && $scope !== null && (int) $wpdb->insert_id > 0) {
            try {
                $schools->registerShared($teacherId, self::ITEM_TYPE, (int) $wpdb->insert_id, $scope);
            } catch (\Throwable) {
                // Not registered: the legacy rule applies (사이트 공개 only when chosen, otherwise 나만).
            }
        }
        return self::listing($teacherId);
    }

    private static function row(int $id): array|WP_Error
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A);
        if ($wpdb->last_error || !$row) {
            return $wpdb->last_error ? Store::dbError() : Store::missing();
        }
        return $row;
    }

    public static function remove(int $teacherId, int $id): array|WP_Error
    {
        global $wpdb;
        $schools = Plugin::schools();
        if ($schools === null) {
            if ($wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE id = %d AND owner_id = %d', $id, $teacherId)) === false) {
                return Store::dbError();
            }
            return self::listing($teacherId);
        }
        $row = self::row($id);
        if (is_wp_error($row)) {
            return $row;
        }
        $access = self::access($schools, $teacherId, $row);
        if (!$access['edit']) {
            return $access['view']
                ? new WP_Error('essay_forbidden', '만든 사람과 공동 편집자만 보관함에서 지울 수 있습니다.', ['status' => 403])
                : Store::missing();
        }
        if ($wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE id = %d', $id)) === false) {
            return Store::dbError();
        }
        if ($access['registered']) {
            try {
                $schools->forgetShared(self::ITEM_TYPE, $id);
            } catch (\Throwable) {
                // The row is gone; a stale registration only points at nothing.
            }
        }
        return self::listing($teacherId);
    }

    /**
     * The platform "공개 범위 · 편집 권한" panel for one saved item (Addon API 1.14). The saving teacher registers
     * an item from before the upgrade here with its legacy scope (shared → 사이트 공개, otherwise 나만).
     * @return array{html: string}|WP_Error
     */
    public static function sharing(int $teacherId, int $id): array|WP_Error
    {
        $schools = Plugin::schools();
        if ($schools === null) {
            return new WP_Error('essay_sharing_unavailable', '이 플랫폼 버전에서는 공유 설정을 쓸 수 없습니다. 보관할 때 고른 공유 여부가 그대로 적용됩니다.', ['status' => 409]);
        }
        $row = self::row($id);
        if (is_wp_error($row)) {
            return $row;
        }
        $access = self::access($schools, $teacherId, $row);
        if (!$access['view']) {
            return Store::missing();
        }
        try {
            if (!$access['registered']) {
                if ((int) $row['owner_id'] !== $teacherId) {
                    return Store::missing();
                }
                $schools->registerShared($teacherId, self::ITEM_TYPE, $id, $access['scope']);
            }
            $path = function_exists('home_url') ? (string) wp_parse_url(home_url(self::CONSOLE_PATH), PHP_URL_PATH) : '';
            return ['html' => $schools->sharingPanelHtml($teacherId, self::ITEM_TYPE, $id, str_starts_with($path, '/') ? $path : self::CONSOLE_PATH)];
        } catch (\Throwable $error) {
            $message = $error instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1
                && $error->problem()->code() === 'addon_access_denied' ? $error->getMessage() : '공유 설정을 불러오지 못했습니다. 잠시 후 다시 시도하세요.';
            return new WP_Error('essay_sharing_failed', $message, ['status' => 409]);
        }
    }

    /** @return array{kind:string,title:string,payload:array}|WP_Error */
    public static function item(int $teacherId, string $id): array|WP_Error
    {
        global $wpdb;
        foreach (self::builtins() as $builtin) {
            if ($builtin['id'] === $id) {
                return $builtin;
            }
        }
        if (!ctype_digit($id)) {
            return Store::missing();
        }
        $schools = Plugin::schools();
        if ($schools !== null) {
            $row = self::row((int) $id);
            if (is_wp_error($row)) {
                return $row;
            }
            if (!self::access($schools, $teacherId, $row)['view']) {
                return Store::missing();
            }
            return ['kind' => $row['kind'], 'title' => $row['title'], 'payload' => json_decode($row['payload'], true) ?: []];
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d AND (owner_id = %d OR shared = 1)', (int) $id, $teacherId), ARRAY_A);
        if ($wpdb->last_error || !$row) {
            return $wpdb->last_error ? Store::dbError() : Store::missing();
        }
        return ['kind' => $row['kind'], 'title' => $row['title'], 'payload' => json_decode($row['payload'], true) ?: []];
    }
}
