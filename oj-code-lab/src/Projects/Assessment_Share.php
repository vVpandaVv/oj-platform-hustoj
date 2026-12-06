<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Support\Capabilities;
use OjCodeLab\Support\Dataset_File;
use OjCodeLab\Database\Dataset_Repository;
use OjCodeLab\Datasets\Upload_Store;
use OjCodeLab\Rest\Controllers\Dataset_Controller;
use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1;

final class Assessment_Share {
    public static function register(array $providers): array {
        $providers['oj-code-lab'] = ['can_import' => [self::class, 'allowed'],
            'export' => [self::class, 'pack'], 'import' => [self::class, 'restore'],
            'workspace_provider' => 'oj-code-lab',
            'from_workspace' => static fn(int $actor, string $ref): ?string => self::allowed($actor)
                && preg_match('/^code-lab:([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/D', $ref, $match) ? $match[1] : null,
            'to_workspace' => static fn(int $actor, array $result): string => 'code-lab:' . $result['ref']];
        return $providers;
    }

    public static function allowed(int $actor): bool {
        return $actor > 0 && $actor === get_current_user_id() && Capabilities::can_manage_projects();
    }

    public static function pack(int $actor, string $ref): array {
        if (!self::allowed($actor)) { throw new \DomainException('프로젝트를 공유할 권한이 없습니다.'); }
        $project = self::checked(Project_Repository::find($ref));
        if (!is_array($project) || ($project['kind'] === 'template' ? !Project_Access::can_edit_template($project,$actor)
            : ($project['ownerUserId'] !== $actor || is_wp_error(Project_Access::authorize($project,$actor,Project_Access::ASSIGN))))) {
            throw new \DomainException('프로젝트 원본 및 배포 그룹의 관리 권한을 확인해 주세요.');
        }
        $definition = array_intersect_key($project, array_flip(['title','summary','brief','starter','solution','rubric','settings']));
        $definition['settings']['solutionReleased'] = false;
        $definition['settings']['dueAt'] = null;
        $files = [];
        $definition['datasets'] = [];
        foreach ($definition['settings']['verification']['datasets'] ?? [] as $index => $id) {
            $row = self::checked(Dataset_Repository::find($id));
            $file = self::checked(Dataset_Controller::read_recommended($row, $actor))->get_data();
            $slot = $index + 1;
            $path = 'datasets/' . $slot . '.' . $file['format'];
            $definition['datasets'][] = ['label'=>$row['label'], 'fileName'=>$file['fileName'], 'path'=>$path];
            $definition['settings']['verification']['datasets'][$index] = $slot;
            $files[$path] = $file['content'];
        }
        $problemIds = [];
        foreach ($definition['brief']['links'] ?? [] as $index => $link) {
            if (preg_match('~^'.preg_quote(rtrim(home_url('/problems'), '/'), '~').'/([1-9][0-9]*)/?(?:[?#].*)?$~D', $link['url'], $match)) {
                $problemIds[] = (int)$match[1];
                $definition['brief']['links'][$index]['url'] = 'oj-problem:'.$match[1];
            }
        }
        $definition['problems'] = $problemIds ? AddonAssessmentProblemsV1::export($actor,$problemIds,$files) : [];
        return ['title' => $definition['title'], 'definition' => $definition, 'files' => $files];
    }

    private static function checked(mixed $value): mixed {
        if (is_wp_error($value)) { throw new \DomainException($value->get_error_message()); }
        return $value;
    }

    public static function restore(int $actor, array $definition, array $files): array {
        $keys = ['title','summary','brief','starter','solution','rubric','settings','datasets','problems'];
        if (!self::allowed($actor) || array_diff($keys, array_keys($definition)) || array_diff(array_keys($definition), $keys)) {
            throw new \DomainException('코드랩 템플릿의 구성과 가져오기 권한을 확인하세요.');
        }
        $datasets = $definition['datasets'];
        if (!is_array($datasets) || !array_is_list($datasets) || count($datasets) > 5
            || ($definition['settings']['verification']['datasets'] ?? []) !== ($datasets ? range(1,count($datasets)) : [])) {
            throw new \DomainException('검증에 사용할 데이터와 파일 연결을 확인하세요.');
        }
        foreach ($datasets as $index => $dataset) {
            $path = $dataset['path'] ?? '';
            $label = $dataset['label'] ?? null;
            if (!is_string($path) || !isset($files[$path]) || !is_string($dataset['fileName'] ?? null)
                || !is_string($label) || trim($label) === '' || !preg_match('/^.{1,191}$/uD', $label)) { throw new \DomainException('검증 데이터 파일을 확인하세요.'); }
            $file = self::checked(Dataset_File::normalize($files[$path], $dataset['fileName']));
            $key = self::checked(Upload_Store::store_bytes($file['content'], true));
            $definition['settings']['verification']['datasets'][$index] = self::checked(Dataset_Repository::create([
                'source'=>'assessment', 'label'=>sanitize_text_field($label), 'icon'=>'', 'fileName'=>$file['fileName'], 'uploadKey'=>$key, 'createdBy'=>$actor,
            ]));
            unset($files[$path]);
        }
        $problemIds = [];
        foreach ($definition['brief']['links'] ?? [] as $index => $link) {
            if (is_string($link['url'] ?? null) && preg_match('/^oj-problem:([1-9][0-9]*)$/D', $link['url'], $match)) { $problemIds[$index]=(int)$match[1]; }
        }
        if ($problemIds || $definition['problems']) {
            $mapped = AddonAssessmentProblemsV1::restore($actor,array_values($problemIds),$definition['problems'],$files);
            foreach ($problemIds as $index => $original) { $definition['brief']['links'][$index]['url'] = home_url('/problems/'.$mapped[$original]); }
        }
        if ($files) { throw new \DomainException('프로젝트에 연결되지 않은 파일이 있습니다.'); }
        $rubric = self::checked(Project_Schema::rubric($definition['rubric']));
        $settings = self::checked(Project_Schema::settings($definition['settings']));
        $settings['verification'] = self::checked(Verification::config($definition['settings']['verification'] ?? null, $rubric));
        $settings['solutionReleased'] = false;
        $settings['dueAt'] = null;
        $project = ['title' => self::checked(Project_Schema::title($definition['title'])),
            'summary' => self::checked(Project_Schema::summary($definition['summary'])),
            'brief' => self::checked(Project_Schema::brief($definition['brief'], $rubric)),
            'starter' => self::checked(Project_Cells::sanitize_authored($definition['starter'], '스타터')),
            'solution' => self::checked(Project_Cells::sanitize_authored($definition['solution'], '예시 답안')),
            'rubric' => $rubric, 'settings' => $settings,
            'ownerUserId' => $actor, 'kind' => 'template', 'status' => 'active', 'visibility' => 'private'];
        $id = self::checked(Project_Repository::insert($project));
        return ['ref' => $id, 'url' => '/oj-console/addons/oj-code-lab/projects/templates'];
    }
}
