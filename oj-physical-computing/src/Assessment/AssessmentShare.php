<?php
declare(strict_types=1);

namespace OjPhysicalComputing\Assessment;

use InvalidArgumentException;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Domain\ExerciseSchema;
use OjPhysicalComputing\Support\ExerciseSharing;
use OjPhysicalComputing\Support\PlatformAccess;

final class AssessmentShare
{
    public static function register(array $providers): array
    {
        foreach (['sheet', 'exercise'] as $type) {
            $providers['oj-physical-' . $type] = [
                'can_import' => [self::class, 'allowed'],
                'export' => fn(int $actor, string $ref): array => self::download($actor, $ref, $type),
                'import' => fn(int $actor, array $definition, array $files): array => self::restore($actor, $definition, $files, $type),
            ];
            if ($type === 'sheet') {
                $providers['oj-physical-sheet'] += [
                    'workspace_provider'=>'oj-physical-computing',
                    'from_workspace'=>static fn(int $actor,string $ref):?string=>preg_match('/\Aphysical\.(deployment|sheet):([1-9][0-9]*)\z/D',$ref,$m)
                        ? ($m[1] === 'deployment' ? 'deployment:'.$m[2] : $m[2]) : null,
                    'to_workspace'=>static fn(int $actor,array $row):string=>'physical.sheet:'.$row['ref'],
                ];
            }
        }
        return $providers;
    }

    public static function allowed(int $actor): bool
    {
        $access = new PlatformAccess();
        try { $access->requireTeacher(); return $actor > 0 && $actor === $access->actorId(); }
        catch (\Throwable) { return false; }
    }

    private static function download(int $actor, string $ref, string $type): array
    {
        $deployment = $type === 'sheet' && str_starts_with($ref,'deployment:');
        if ($deployment) { $ref = substr($ref,11); }
        if (!self::allowed($actor) || !ctype_digit($ref) || (int)$ref < 1) {
            throw new InvalidArgumentException('공유할 평가를 확인하세요.');
        }
        if ($type === 'sheet') {
            $row = Module::service()->owned((int)$ref, $deployment ? 'deployment' : 'sheet');
            $frozen = $deployment ? $row['data']['sheet'] ?? null : $row['data'];
            if (!is_array($frozen)) { throw new InvalidArgumentException('이 배포본에는 고정된 평가지 원본이 없습니다. 원본 평가지를 선택하세요.'); }
            $content = Schema::sheet($frozen, false);
            unset($content['exercise']['status'], $content['exercise']['audience']);
            $title = $content['exercise']['title'];
        } else {
            $row = Plugin::service()->teacherExercise((int)$ref);
            if ((int)$row['ownerId'] !== $actor) { throw new InvalidArgumentException('직접 소유한 문제만 공유할 수 있습니다.'); }
            $content = ExerciseSchema::normalize($row);
            unset($content['status'], $content['audience']);
            $title = $content['title'];
        }
        return ['title' => $title, 'definition' => ['title' => $title, $type => $content], 'files' => []];
    }

    private static function restore(int $actor, array $definition, array $files, string $type): array
    {
        if (!self::allowed($actor) || $files || !is_array($definition[$type] ?? null)) {
            throw new InvalidArgumentException('피지컬 평가 파일을 확인하세요.');
        }
        $content = $definition[$type];
        $exercise = $type === 'sheet' ? ($content['exercise'] ?? null) : $content;
        if (!is_array($exercise) || !isset($exercise['title']) || $exercise['title'] !== ($definition['title'] ?? null)) {
            throw new InvalidArgumentException('문제 제목을 확인하세요.');
        }
        unset($exercise['audience']);
        $exercise['status'] = 'draft';
        if ($type === 'exercise') {
            $row = Plugin::repository()->saveExercise(ExerciseSchema::normalize($exercise), $actor, null, 0, true);
            $url = ExerciseSharing::CONSOLE_PATH;
        } else {
            $content['exercise'] = $exercise;
            $row = Module::service()->save(['sheet' => $content]);
            $url = '/oj-console/addons/oj-physical-computing/assessments?sheet_id='.$row['id'];
        }
        return ['ref' => (string)$row['id'], 'url' => $url];
    }
}
