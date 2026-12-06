<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use OjPhysicalComputing\Domain\SchemaValue;
use OjPhysicalComputing\Support\OperationError;

final class DeploymentReport
{
    public const PAGE_SIZE = 8;
    public function __construct(private readonly Service $service, private readonly Store $store) {}

    private function saved(array $deployment): ?array
    {
        $page = $this->store->list('report', ['parent_id'=>$deployment['id'], 'owner_id'=>$deployment['teacher_id']], 0, 1);
        return $page['items'] ? $this->service->owned($page['items'][0]['id'], 'report') : null;
    }

    private function view(array $deployment, ?array $record): array
    {
        return ['deploymentId'=>$deployment['id'], 'title'=>$deployment['title'], 'board'=>$deployment['board'],'closed'=>$deployment['state']==='closed',
            'revision'=>$record['revision'] ?? 0, 'savedAt'=>$record['updated_at'] ?? null,
            'fields'=>$record['data'] ?? ['evidence'=>'', 'observations'=>'', 'nextLesson'=>'']];
    }

    public function read(int $id): array
    {
        $deployment = $this->service->owned($id, 'deployment', false);
        return $this->view($deployment, $this->saved($deployment));
    }

    public function save(int $id, array $input): array
    {
        $deployment = $this->service->owned($id, 'deployment', false);
        $revision = SchemaValue::integer($input['revision'] ?? null, 0, PHP_INT_MAX, 'report.revision');
        $fields = [];
        foreach (['evidence'=>131072, 'observations'=>24000, 'nextLesson'=>24000] as $key=>$max) {
            $fields[$key] = SchemaValue::string($input['fields'][$key] ?? null, $max, 'report.'.$key, true);
        }
        if (!array_filter($fields, 'strlen')) throw new \InvalidArgumentException('저장할 보고서 내용을 입력하세요.');
        return $this->store->transaction(function () use ($deployment, $fields, $revision): array {
            // Serialize the first insert too, when there is no report revision to compare yet.
            $this->store->lock($deployment);
            $record = $this->saved($deployment);
            if (($record['revision'] ?? 0) !== $revision) throw new OperationError('conflict', 409, '다른 창에서 보고서를 저장했습니다. 입력을 보관한 뒤 저장본을 다시 여세요.');
            $record = $record ? $this->store->update($record, 'saved', $fields) :
                $this->store->insert('report', ['owner_id'=>$deployment['teacher_id'], 'teacher_id'=>$deployment['teacher_id'],
                    'parent_id'=>$deployment['id'], 'class_id'=>$deployment['class_id'], 'group_id'=>$deployment['group_id'],
                    'board'=>$deployment['board'], 'title'=>$deployment['title'], 'state'=>'saved', 'token'=>'deployment-report'], $fields);
            return $this->view($deployment, $record);
        });
    }

    public static function publicChecks(array $objective): array
    {
        $rows = [];
        foreach ($objective['scenarios'] ?? [] as $scenario) {
            if (($objective['_visibility'][$scenario['id']] ?? false) !== true) continue;
            $rows[] = ['name'=>$scenario['name'], 'passed'=>$scenario['passed'] ?? null];
        }
        return $rows;
    }

    private static function excerpt(string $value): string
    {
        return strlen($value) <= 400 ? $value : mb_strcut($value, 0, 400, 'UTF-8').'…';
    }

    /** An explicit draft request reads at most eight individual submissions, never the whole history. */
    public function evidence(int $id, callable $loadRoster): array
    {
        $deployment = $this->service->owned($id, 'deployment');
        $page = $loadRoster($deployment, self::PAGE_SIZE);
        $latest = $this->store->latestForRoster($id, array_column($page['items'], 'userId'));
        $items = [];
        foreach ($page['items'] as $learner) {
            $entry = ['name'=>$learner['displayName'], 'submission'=>null];
            if (isset($latest[$learner['userId']])) {
                $row = $this->store->get((int)$latest[$learner['userId']]['id'], 'submission');
                if ($row['parent_id'] !== $id || $row['owner_id'] !== $learner['userId'] || $row['teacher_id'] !== $deployment['teacher_id']
                    || $row['group_id'] !== $deployment['group_id'] || $row['class_id'] !== $deployment['class_id']) {
                    throw new OperationError('access_denied', 403, '배포의 제출 범위를 확인할 수 없습니다.');
                }
                $data = $row['data'];
                $file = $row['board'] === 'arduino-uno' ? 'sketch.ino' : 'main.ts';
                $review = in_array($row['state'], ['confirmed','released','reconfirmed'], true) ? $data['review'] : null;
                $entry['submission'] = ['id'=>$row['id'], 'file'=>$file, 'code'=>self::excerpt($data['project']['files'][$file] ?? ''),
                    'explanation'=>self::excerpt($data['explanation']), 'checks'=>self::publicChecks($data['objective']),
                    'scores'=>$review === null ? null : array_column($review['criteria'], 'score', 'id')];
            }
            $items[] = $entry;
        }
        $sheet = $deployment['data']['sheet'];
        return ['items'=>$items, 'nextCursor'=>$page['nextCursor'], 'contextRevision'=>$page['contextRevision'],
            'rosterRevision'=>$page['rosterRevision'], 'target'=>$page['groupTitle'] ?? $page['classTitle'],
            'sheetRevision'=>$deployment['data']['sheetRevision'], 'board'=>$deployment['board'],
            'connections'=>array_map(static fn($c)=>['pin'=>$c['pin'],'label'=>$c['label']], $sheet['exercise']['connections']),
            'criteria'=>array_map(static fn($r)=>['id'=>$r['id'],'label'=>$r['label'],'maxScore'=>$r['maxScore']], $sheet['rubric'])];
    }
}
