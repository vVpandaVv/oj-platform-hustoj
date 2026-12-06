<?php
declare(strict_types=1);
namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPracticeTemplateV1;
use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;
use EduGames\Typing\Learning_Workspace as Typing_Workspace;

final class Learning_Workspace {
    public static function query(array $q): array {
        try {
            $actor = get_current_user_id();
            $scope = $q['scope'] ?? '';
            $ref = $q['ref'] ?? '';
            if (!$actor || ($q['actor_id'] ?? null) !== $actor || !is_bool($q['teacher'] ?? null)
                || !is_array($q['group_ids'] ?? null) || !is_string($ref)
                || !in_array($scope, ['choices', 'resolve', 'assessments'], true)
                || ($scope === 'choices' && !$q['teacher'])) return [];

            $limit = min(100, max(0, (int) ($q['limit'] ?? 0)));
            $offset = max(0, (int) ($q['offset'] ?? 0));
            if (!$limit) return [];
            if ($scope==='resolve' && str_starts_with($ref,'design:') && Game_Assessment_Share::host()) {
                if (!Capabilities::can_play()) { return []; }
                $closed = Game_Visibility::workspace_closed_ids($actor);
                if ($closed === null) { return []; }
                $rows = Game_Assessment_Share::host()->workspace($q);
                if (!$rows) { return []; }
                $game = basename((string)parse_url($rows[0]['url'],PHP_URL_PATH));
                return in_array($game,$closed,true) ? [] : $rows;
            }
            if ($ref !== '' && !str_starts_with($ref, 'game:') && !str_starts_with($ref, 'typing:')) return [];
            if ($scope === 'assessments' || str_starts_with($ref, 'typing:')) {
                return str_starts_with($ref, 'game:') ? [] : Typing_Workspace::query($q);
            }
            if ($scope === 'resolve' && $ref === '') return [];

            // One ordered list: playable games, owned designs, then assigned evaluations.
            $games = [];
            $seen = 0;
            $closed = Capabilities::can_play() ? Game_Visibility::workspace_closed_ids($actor) : null;
            if ($closed !== null) {
                foreach (Oj_Platform_Registration::game_material_catalog() as $id => $game) {
                    if (($game['status'] ?? '') !== 'playable' || in_array($id, $closed, true)) continue;
                    $key = 'game:' . $id;
                    if ($ref !== '' && $ref !== $key) continue;
                    if ($seen++ < $offset) continue;
                    $games[] = ['ref' => $key, 'title' => $game['title'], 'kind' => '교육 게임',
                        'url' => '/oj-addons/edu-games/games/' . $id, 'group_id' => 0];
                    if (count($games) === $limit) return $games;
                }
            }
            $skip = max(0, $offset - $seen);
            if ($ref==='' && $scope==='choices' && ($host=Game_Assessment_Share::host()) && $host->allowed($actor)) {
                $remaining = $limit - count($games);
                $legacySkip = null;
                if ((new \ReflectionMethod($host, 'designTitles'))->getNumberOfParameters() < 3) {
                    // The original V1 adapter returns all owned titles and has no paging parameters.
                    $titles = $host->designTitles($actor);
                    $designs = array_slice($titles, $skip, $remaining, true);
                    $legacySkip = max(0, $skip - count($titles));
                } else {
                    $designs = $host->designTitles($actor, offset: $skip, limit: $remaining);
                }
                foreach($designs as $designRef=>$title){
                    $games[]=['ref'=>$designRef,'title'=>$title,'kind'=>'공유 게임','url'=>'/oj-addons/edu-games','group_id'=>0];
                }
                if (count($games) === $limit || !$q['group_ids']) return $games;
                $skip = $legacySkip ?? ($designs ? 0 : self::typingOffset($host, $actor, $skip));
            }
            if ($ref !== '' || $scope === 'resolve' || !$q['group_ids']) return $games;
            $q['offset'] = $skip;
            $q['limit'] = $limit - count($games);
            return array_merge($games, Typing_Workspace::query($q));
        } catch (\Throwable) {
            throw new \RuntimeException('교육 게임 작업공간을 조회하지 못했습니다.');
        }
    }

    /** The design at $skip is absent. Locate the first absent index without fetching or counting the collection. */
    private static function typingOffset(AddonPracticeTemplateV1 $host, int $actor, int $skip): int {
        $low = $high = 0;
        // Bracket the boundary first: a deep typing page with no designs needs only one probe.
        while ($high < $skip && $host->designTitles($actor, offset: $high, limit: 1)) {
            $low = $high + 1;
            $high += min($low, $skip - $high);
        }
        while ($low < $high) {
            $at = $low + intdiv($high - $low, 2);
            if ($host->designTitles($actor, offset: $at, limit: 1)) $low = $at + 1;
            else $high = $at;
        }
        return $skip - $low;
    }
}
