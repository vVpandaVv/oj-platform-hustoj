<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Application;

use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupGradebookReader;
use DomainException;

/** Group-shared display choices; never modifies an assessment, answer or mark. */
final class GradebookLayoutService
{
    private const OPERATION = 'gradebook_layout';
    private const MAX_COLUMNS = 10000;

    public function __construct(
        private readonly AssessmentLedger $ledger,
        private readonly GroupAssessmentReader $feed
    ) {}

    public static function key(array $row): string
    {
        return hash('sha256', $row['provider_id'].'|'.$row['ref']);
    }

    public function read(int $actor, int $group): array
    {
        $this->ledger->group($actor, $group);
        return $this->current($group);
    }

    private function current(int $group): array
    {
        $row = $this->ledger->db->row(
            'SELECT payload FROM group_assessment_events WHERE group_id = %d AND entity_type = %s AND entity_id = 0 ORDER BY id DESC LIMIT 1',
            [$group, 'gradebook']
        );
        if ($row === null) { return ['revision'=>0, 'mode'=>'all', 'columns'=>[]]; }
        $data = AssessmentLedger::data($row['payload'] ?? null)['response'] ?? null;
        if (!is_array($data) || !is_int($data['revision'] ?? null) || $data['revision'] < 1) {
            throw new DomainException('저장된 성적표 구성을 확인할 수 없습니다.');
        }
        $input = self::input(['mode'=>$data['mode'] ?? null, 'columns'=>$data['columns'] ?? null]);
        return ['revision'=>$data['revision']] + $input;
    }

    private static function input(array $input): array
    {
        $mode = $input['mode'] ?? null;
        $columns = $input['columns'] ?? null;
        if (!in_array($mode, ['all', 'selected'], true) || !is_array($columns) || !array_is_list($columns)
            || count($columns) > self::MAX_COLUMNS) {
            throw new DomainException('표시할 평가 목록을 확인하세요.');
        }
        $seen = [];
        foreach ($columns as $key) {
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1 || isset($seen[$key])) {
                throw new DomainException('평가 선택에 중복되거나 올바르지 않은 항목이 있습니다.');
            }
            $seen[$key] = true;
        }
        if ($mode === 'all' && $columns !== []) {
            throw new DomainException('자동 전체 표시에서는 개별 평가 목록을 지정할 수 없습니다.');
        }
        return ['mode'=>$mode, 'columns'=>$columns];
    }

    /** Deployment choices do not require an existing learner result. */
    private static function available(array $data): array
    {
        $rows = [];
        foreach ($data['gradebookCandidates'] ?? [] as $column) {
            $rows[$column['provider_id'].'|'.$column['ref']] = $column;
        }
        foreach ($data['rows'] as $row) {
            $identity = $row['provider_id'].'|'.$row['ref'];
            $key = self::key($row);
            if (!isset($rows[$identity])) {
                $rows[$identity] = ['key'=>$key, 'provider_id'=>$row['provider_id'], 'ref'=>$row['ref'],
                    'title'=>$row['title'], 'provider'=>$row['provider'], 'deadline'=>$row['deadline'],
                    'url'=>$row['url'], 'defaultIncluded'=>true];
            } elseif ($rows[$identity]['deadline'] !== $row['deadline']) {
                $rows[$identity]['deadline'] = '학생별 마감';
            }
        }
        ksort($rows, SORT_STRING);
        return array_values($rows);
    }

    private function candidates(int $actor, int $group, array $data): array
    {
        if (!$this->feed instanceof GroupGradebookReader) { return $data; }
        $candidates = $this->feed->gradebookCandidates($actor, $group);
        $data['gradebookCandidates'] = $candidates['gradebookCandidates'] ?? [];
        $data['gradebookProviders'] = $candidates['gradebookProviders'] ?? [];
        $data['enabled'] = !empty($data['enabled']) && !empty($candidates['enabled']);
        $data['warnings'] = array_values(array_unique([...$data['warnings'], ...$candidates['warnings']]));
        return $data;
    }

    public function apply(int $actor, int $group, array $data): array
    {
        $layout = $this->read($actor, $group);
        $data = $this->candidates($actor, $group, $data);
        $available = self::available($data);
        $currentKeys = array_column($available, 'key');
        $order = $layout['mode'] === 'all'
            ? array_column(array_filter($available, static fn(array $column): bool => $column['defaultIncluded'] ?? true), 'key')
            : $layout['columns'];
        $ranks = array_flip($order);
        if ($layout['mode'] === 'selected' && $this->feed instanceof GroupGradebookReader) {
            $providers = array_values(array_unique(array_column(array_filter($available,
                static fn(array $column): bool => isset($ranks[$column['key']])), 'provider_id')));
            if ($providers) {
                $selected = $this->feed->gradebookSelected($actor, $group, $providers);
                $data['warnings'] = array_values(array_unique([...$data['warnings'], ...$selected['warnings']]));
                if (empty($selected['enabled'])) { $data['warnings'][] = '선택 평가 조회'; }
                // Each provider still authorizes its actual learners and exact native score snapshots.
                $data['rows'] = $selected['rows'];
            } else { $data['rows'] = []; }
        }
        $data['rows'] = array_values(array_filter($data['rows'], static fn(array $row): bool => isset($ranks[self::key($row)])));
        usort($data['rows'], static fn(array $a, array $b): int => $ranks[self::key($a)] <=> $ranks[self::key($b)]);
        $data['matrixColumnOrder'] = $order;
        $data['matrixColumns'] = array_values(array_filter($available, static fn(array $column): bool => isset($ranks[$column['key']])));
        usort($data['matrixColumns'], static fn(array $a, array $b): int => $ranks[$a['key']] <=> $ranks[$b['key']]);
        $data['gradebookLayout'] = $layout + [
            'available'=>$available,
            'providers'=>$data['gradebookProviders'] ?? [],
            'complete'=>!empty($data['enabled']) && $data['warnings'] === [],
            'unavailableCount'=>count(array_diff($layout['columns'], $currentKeys)),
        ];
        return $data;
    }

    public function save(int $actor, int $group, int $revision, array $input, string $command): array
    {
        $this->ledger->group($actor, $group);
        if ($revision < 0) { throw new DomainException('성적표 구성의 저장 판을 확인하세요.'); }
        $input = self::input($input);
        $request = ['revision'=>$revision, 'input'=>$input];
        return $this->ledger->write($actor, $group, $command, self::OPERATION, $request, function () use ($actor, $group, $revision, $input): array {
            $current = $this->current($group);
            if ($current['revision'] !== $revision) {
                throw new DomainException('다른 교사가 성적표 구성을 변경했습니다. 현재 선택을 확인한 뒤 최신 화면에서 다시 저장하세요.', 409);
            }
            $data = $this->feed instanceof GroupGradebookReader
                ? $this->feed->gradebookCandidates($actor, $group)
                : $this->feed->page($actor, true, $group, 0, GroupAssessmentReader::ALL_MATRIX_ACTIVITIES);
            if (empty($data['enabled']) || $data['warnings'] !== []) {
                throw new DomainException('평가 목록을 모두 확인하지 못해 구성을 저장하지 않았습니다. 기존 구성은 유지됩니다.');
            }
            $eligible = array_column(self::available($data), 'key');
            if (array_diff($input['columns'], $eligible) !== []) {
                throw new DomainException('현재 그룹에서 확인할 수 있는 평가만 선택하세요. 목록이 바뀌었다면 새로고침해 주세요.', 409);
            }
            // Retain unobservable prior choices without exposing their names or granting access.
            $columns = $input['columns'];
            if ($input['mode'] === 'selected') {
                foreach (array_diff($current['columns'], $eligible) as $key) { $columns[] = $key; }
                if (count($columns) > self::MAX_COLUMNS) { throw new DomainException('성적표 평가 목록이 너무 큽니다. 자동 전체 표시로 구성을 정리하세요.'); }
            }
            return ['revision'=>$revision + 1, 'mode'=>$input['mode'], 'columns'=>$columns];
        });
    }
}
