<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use OJ\EssayInterview\Core\Plugin;

final class AssessmentShare
{
    public static function providers(array $providers): array
    {
        $providers['oj-essay-interview'] = ['can_import'=>[self::class,'allowed'],
            'export'=>[self::class,'pack'], 'import'=>[self::class,'restore'],
            'share_schema'=>4, 'readable_share_schemas'=>[1,2,3,4],
            'workspace_provider'=>'oj-essay-interview', 'from_workspace'=>[self::class,'workspaceSource'],
            'to_workspace'=>static fn(int $actor,array $item): string => 'essay.design:'.$item['ref']];
        $providers['oj-essay-interview']['rubric_library_label'] = '내 논술 평가 보관함';
        $providers['oj-essay-interview']['rubric_library_page'] = [Library::class, 'classRubricPage'];
        return $providers;
    }

    public static function workspaceSource(int $actor, string $ref): ?string
    {
        global $wpdb;
        if (!self::allowed($actor)) { return null; }
        if (preg_match('/^essay\.design:([1-9][0-9]{0,17})$/D', $ref, $m)) {
            return is_wp_error(Authoring::own((int)$m[1], $actor)) ? null : $m[1];
        }
        if (!preg_match('/^essay\.target:([1-9][0-9]{0,17})$/D', $ref, $m)) { return null; }
        $base = $wpdb->prefix . 'oj_essay_';
        $target = $wpdb->get_row($wpdb->prepare("SELECT t.context_id,t.assignment_id FROM {$base}targets t
            JOIN {$base}assignments a ON a.id=t.assignment_id WHERE t.id=%d AND t.context_type='group'
            AND a.teacher_id=%d AND a.status='deployed'", (int)$m[1], $actor), ARRAY_A);
        if (!$target) { return null; }
        $access = Plugin::runtime()->contexts()->authorize(new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1(
            $actor, 'group', $target['context_id'], 'assign'));
        return $access->isAllowed() && $access->snapshot()?->lifecycleState() === 'active' ? (string)$target['assignment_id'] : null;
    }

    public static function allowed(int $actor): bool
    {
        return $actor > 0 && $actor === get_current_user_id() && Plugin::runtime() && Plugin::databaseReady()
            && current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::TEACH));
    }

    private static function checked(mixed $result): mixed
    {
        if (is_wp_error($result)) { throw new \DomainException($result->get_error_message()); }
        return $result;
    }

    public static function pack(int $actor, string $ref): array
    {
        if (!self::allowed($actor) || !ctype_digit($ref)) { throw new \DomainException('평가 공유 권한을 확인하세요.'); }
        $row = self::checked(Authoring::own((int)$ref, $actor));
        $policy = Store::policy($row);
        $definition = Authoring::content($row) + [
            'title'=>$row['title'] ?: $row['topic'], 'topic'=>$row['topic'],
            'stage'=>$row['status'] === 'deployed' ? 'design_approved' : $row['status'],
            'mode'=>$row['mode'], 'limit'=>$row['mode'] === 'socratic' ? null : (int)$row['question_limit'],
            'criteria'=>$policy['criteria'], 'material'=>$policy['material'], 'aids'=>$policy['aids'],
            'helpEnabled'=>$policy['helpEnabled'], 'durationMinutes'=>(int)($policy['durationMinutes'] ?? 0),
            'persona'=>array_intersect_key($policy, AssignmentInput::DEFAULT_PERSONA) + AssignmentInput::DEFAULT_PERSONA,
            'learningGoals'=>$policy['learningGoals'] ?? [], 'standards'=>$policy['standards'] ?? [],
            'blueprint'=>Authoring::blueprintOf($row), 'settings'=>Authoring::settings($row),
            'noteOptions'=>StudentNotes::options($row), 'figures'=>[],
        ];
        if (isset($policy['oralTasks'])) { $definition['oralTasks'] = $policy['oralTasks']; }
        if ($row['mode'] === 'socratic') { $definition['dialoguePolicy'] = AssignmentInput::socraticPolicy(); }
        $files = [];
        foreach (self::checked(Figures::listing((int)$ref)) as $figure) {
            $image = self::checked(Figures::image((int)$ref, $figure['id'], $actor));
            [$prefix,$encoded] = explode(',', $image['dataUrl'], 2);
            $figure['mime'] = substr($prefix, 5, -7);
            $ext = ['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$figure['mime']] ?? null;
            $bytes = base64_decode($encoded, true);
            if ($ext === null || $bytes === false) { throw new \DomainException('원본 그림을 읽을 수 없습니다.'); }
            $figure['path'] = 'figures/' . (count($files)+1) . '.' . $ext;
            unset($figure['id']);
            $files[$figure['path']] = $bytes;
            $definition['figures'][] = $figure;
        }
        return ['title'=>$definition['title'], 'definition'=>$definition, 'files'=>$files];
    }

    /** The platform owns the transaction, including the new row and all of its private figures. */
    public static function restore(int $actor, array $d, array $files): array
    {
        global $wpdb;
        if (!self::allowed($actor)) { throw new \DomainException('평가를 만들 권한이 없습니다.'); }
        if (array_key_exists('kind', $d)) {
            $d = OralTaskPack::upgrade($d, $files);
        }
        $required = ['title','topic','stage','mode','limit','criteria','material','aids','helpEnabled','durationMinutes','persona',
            'learningGoals','standards','blueprint','settings','noteOptions','figures','materials','units','outOfScope'];
        $socratic = ($d['mode'] ?? null) === 'socratic';
        if (array_diff($required,array_keys($d)) || array_diff(array_keys($d),[...$required,'oralTasks','dialoguePolicy'])
            || !in_array($d['stage'],['draft','content_confirmed','criteria_confirmed','design_approved'],true)
            || !in_array($d['mode'],AssignmentInput::MODES,true)
            || ($socratic ? ($d['limit'] !== null || !AssignmentInput::isSocraticPolicy($d['dialoguePolicy'] ?? null) || isset($d['oralTasks']))
                : (!is_int($d['limit']) || $d['limit'] < 2 || $d['limit'] > AssignmentInput::MAX_QUESTIONS || isset($d['dialoguePolicy'])))
            || !is_int($d['durationMinutes']) || $d['durationMinutes'] < 0 || $d['durationMinutes'] > AssignmentInput::MAX_DURATION_MINUTES
            || !is_array($d['figures']) || !array_is_list($d['figures']) || count($d['figures']) > Figures::MAX_FIGURES) {
            throw new \DomainException('평가 파일의 설계 항목과 문답 제한을 확인하세요.');
        }
        $content = self::checked(AssignmentInput::content($d));
        $persona = self::checked(AssignmentInput::persona($d['persona']));
        $criteria = $d['criteria'] === [] ? [] : self::checked(AssignmentInput::rubric($d['criteria']));
        foreach ($criteria as $criterion) {
            if (array_diff($criterion['units'] ?? [], array_column($content['units'],'id'))) { throw new \DomainException('평가 기준에 연결된 학습 내용이 없습니다.'); }
        }
        foreach ($content['units'] as $i => &$unit) {
            if (isset($unit['source']) && !AuthoringAI::quoted($content['materials'],$unit['source']['material'],$unit['source']['quote'])) {
                throw new \DomainException('학습 내용의 인용이 원본 자료와 다릅니다.');
            }
            $unit['sourceMissing'] = ($d['units'][$i]['sourceMissing'] ?? false) === true;
        }
        unset($unit);
        $stage = Authoring::STEPS[$d['stage']];
        if (($stage >= 1 && ($content['topic'] === '' || (!$content['materials'] && !$content['units'] && $d['material'] === '')
            || in_array(false,array_column($content['units'],'checked'),true))) || ($stage >= 2 && !$criteria)) {
            throw new \DomainException('확정된 설계에 필요한 학습 자료 또는 채점 기준이 없습니다.');
        }
        $policy = self::checked(AssignmentInput::settings($d,$criteria)) + self::checked(AssignmentInput::goals($d))
            + $persona + ['criteria'=>$criteria,'durationMinutes'=>$d['durationMinutes']];
        if ($socratic) { $policy['dialoguePolicy'] = AssignmentInput::socraticPolicy(); }
        if (array_key_exists('oralTasks', $d)) {
            $policy['oralTasks'] = OralTaskPack::validate($d['oralTasks'], $criteria, $content['materials'], $policy['material'], $d['mode']);
        }
        $settings = self::checked(AssignmentInput::assessmentSettings($d['settings']));
        $settings['engine'] = $d['settings']['engine'] ?? 1;
        if ($socratic ? $settings['engine'] !== 3 : !in_array($settings['engine'],[1,2],true)) { throw new \DomainException('지원하지 않는 문답 엔진입니다.'); }
        $blueprint = null;
        if ($d['blueprint'] !== null) {
            $blueprint = $socratic ? self::checked(AssignmentInput::socraticPlan($d['blueprint'], $criteria, $policy['standards'], $policy['material'], $stage === 3))
                : self::checked(AssignmentInput::blueprint($d['blueprint'],$criteria,$content['units'],$policy['material'],$stage === 3 ? $d['mode'] : 'draft'));
            if (!$socratic && $stage === 3 && $blueprint['targets'] > $d['limit']) { throw new \DomainException('확인 목표 수가 문답 제한을 넘습니다.'); }
            unset($blueprint['targets']);
        }
        if ($socratic && $stage === 3 && $blueprint === null) { throw new \DomainException('승인된 소크라테스 문답의 수행 확인 계획이 없습니다.'); }
        $new = self::checked(Authoring::create($actor,$content['title'],$persona));
        $id = (int)$new['id'];
        foreach ($d['figures'] as $figure) {
            $path = $figure['path'] ?? '';
            $bytes = is_string($path) ? ($files[$path] ?? null) : null;
            $image = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if (!$image || $image['mime'] !== ($figure['mime'] ?? '') || $image[0] !== ($figure['width'] ?? 0) || $image[1] !== ($figure['height'] ?? 0)) {
                throw new \DomainException('평가에 필요한 그림이 누락되거나 손상되었습니다.');
            }
            unset($files[$path]);
            $figure['data'] = 'data:'.$image['mime'].';base64,'.base64_encode($bytes);
            $added = self::checked(Figures::add($id,$actor,$figure));
            self::checked(Figures::update($id,$actor,$added['id'],$figure));
        }
        if ($files) { throw new \DomainException('평가에 연결되지 않은 파일이 있습니다.'); }
        $json = static fn(mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $result = $wpdb->update($wpdb->prefix.'oj_essay_assignments',[
            'topic'=>$content['topic'],'materials'=>$json($content['materials']),
            'content_map'=>$json(['units'=>$content['units'],'outOfScope'=>$content['outOfScope']]),
            'rubric'=>$json($policy),'settings'=>$json($settings),'question_limit'=>$socratic ? 0 : $d['limit'],'mode'=>$d['mode'],
            'blueprint'=>$blueprint === null ? null : $json($blueprint),'status'=>$stage === 3 ? 'criteria_confirmed' : $d['stage'],
        ],['id'=>$id,'teacher_id'=>$actor]);
        if ($result === false) { throw new \RuntimeException('평가 저장에 실패했습니다.'); }
        if ($stage === 3) {
            self::checked(Authoring::saveDesign($id,$actor,['revision'=>0,'mode'=>$d['mode'],'limit'=>$d['limit'],
                'durationMinutes'=>$d['durationMinutes'],'questions'=>array_map(static fn(array $c):array=>$c['coreQuestions']??[],$criteria),
                'blueprint'=>$blueprint,'approve'=>true]));
        }
        self::checked(StudentNotes::settings($id,$actor,['revision'=>0,'options'=>$d['noteOptions']]));
        return ['ref'=>(string)$id,'url'=>'/oj-console/addons/oj-essay-interview?assignment_id='.$id];
    }
}
