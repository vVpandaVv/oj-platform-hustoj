<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Classes\Domain\{ClassBlocks, ClassProblem, ClassProblemRubric};

use CodingPanda\OjPlatform\Shared\AssessmentDependencies;
use Closure;
use DomainException;

final class ClassAssessmentShare
{
    public function __construct(private readonly ClassService $classes, private readonly ClassProblemAssessment $assessment,
        private readonly Closure $withinImport) {}

    public function providers(array $providers): array
    {
        $providers['oj-class'] = ['can_import'=>$this->classes->canCreate(...), 'export'=>$this->export(...),
            'import'=>fn(int $actor,array $data,array $files):array =>
                ($this->withinImport)(fn() => $this->restore($actor,$data,$files))];
        return $providers;
    }

    public function export(int $actor, string $ref): array
    {
        if (!ctype_digit($ref)) { throw new DomainException('수업 번호를 확인해 주세요.'); }
        $class = $this->classes->findManaged((int)$ref, $actor);
        if (!$this->classes->canChangeSettings($actor,$class)) { throw new DomainException('수업 설정을 공유할 권한이 없습니다.'); }
        $deps = new AssessmentDependencies();
        $files = $items = $slots = $problems = [];
        foreach ($this->classes->classProblems($class->id()) as $problem) {
            $id = $problem->problemId();
            $slot = count($items) + 1;
            $slots[$id] = $slot;
            $items[] = $deps->export($actor,'oj-problem',(string)$id,$slot,$files);
            $problems[] = ['visible'=>$problem->isVisible(),'sort'=>$problem->sortOrder()];
        }
        $blocks = method_exists($class,'workspaceSections') ? ClassBlocks::fromSections($class->workspaceSections()) : [];
        foreach ($blocks as &$block) {
            foreach ($block['items'] as &$entry) {
                if (isset($entry['problem'])) {
                    $entry = ['problem'=>$slots[$entry['problem']] ?? throw new DomainException('수업 블록에 연결되지 않은 문제가 있습니다.')];
                } else {
                    $slot = count($items) + 1;
                    $items[] = $deps->exportActivity($actor,$entry['provider'],$entry['ref'],$slot,$files);
                    $entry = ['activity'=>$slot];
                }
            }
            unset($entry);
        }
        unset($block);
        $rubric = $this->assessment->exportDefinition($actor, $class->id());
        if ($rubric !== null) {
            $used = $rubric['practice'];
            foreach ($rubric['criteria'] as $criterion) { $used = array_merge($used, $criterion['problems']); }
            $rubric = ClassProblemRubric::remap($rubric, array_intersect_key($slots, array_flip($used)));
        }
        $data = ['schema'=>1,'title'=>$class->name(),'description'=>$class->description(),'progress'=>$class->progressVisibility(),
            'approval'=>$class->requiresApproval(),'blockly'=>$class->blocklyProfileKey(),'items'=>$items,
            'problems'=>$problems,'blocks'=>$blocks,'rubric'=>$rubric];
        return ['title'=>$class->name(),'definition'=>$data,'files'=>$files];
    }

    public function restore(int $actor, array $data, array $files): array
    {
        if (!$this->classes->canCreate($actor) || ($data['schema'] ?? null) !== 1) { throw new DomainException('수업을 가져올 수 없습니다.'); }
        $deps = new AssessmentDependencies();
        $items = AssessmentDependencies::list($data['items'] ?? null);
        $problems = AssessmentDependencies::list($data['problems'] ?? null);
        $blocks = AssessmentDependencies::list($data['blocks'] ?? null);
        if ($blocks && !class_exists(ClassBlocks::class)) { throw new DomainException('이 플랫폼에는 필요한 수업 블록 기능이 없습니다.'); }
        $map = $configs = $activities = [];
        foreach ($items as $index => $item) {
            $slot = $index + 1;
            if (isset($problems[$index])) {
                $config = $problems[$index];
                $id = (int)$deps->restore($actor,'oj-problem',$item,$slot,$files)['ref'];
                $map[$slot] = $id;
                $configs[] = new ClassProblem($id,$config['sort'],$config['visible'],null,null);
            } else {
                $activities[$slot] = $deps->restoreActivity($actor,$item,$slot,$files);
            }
        }
        if (count($map) !== count($problems)) { throw new DomainException('수업 문제의 원본이 빠졌습니다.'); }
        foreach ($blocks as &$block) {
            foreach ($block['items'] as &$entry) {
                if (isset($entry['problem'], $map[$entry['problem']])) { $entry = ['problem'=>$map[$entry['problem']]]; }
                elseif (isset($entry['activity'], $activities[$entry['activity']])) {
                    $slot = $entry['activity'];
                    $entry = $activities[$slot];
                    unset($activities[$slot]);
                } else { throw new DomainException('수업 블록의 원본 연결이 올바르지 않습니다.'); }
            }
            unset($entry);
        }
        unset($block);
        if ($activities) { throw new DomainException('수업과 연결되지 않은 활동이 포함되어 있습니다.'); }
        $command = new ClassSaveCommand(0,$data['title'],'shared-'.bin2hex(random_bytes(8)),$data['description'],
            'private',$data['progress'],false,null,null,null,$data['blockly'],[],[],array_values($map),$configs,$data['approval']);
        if ($blocks) {
            $command = $command->withBlocks(0, ClassBlocks::validate($blocks, [], array_values($map), static fn():bool => true));
        }
        $id = $this->classes->save($actor,$command);
        if ($data['rubric'] !== null) { $this->assessment->importDefinition($actor,$id,$data['rubric'],$map); }
        return ['ref'=>(string)$id, 'url'=>'/oj-console/classes/'.$id.'/edit'];
    }
}
