<?php
declare(strict_types=1);

namespace LearningMaterials\Materials;

use DomainException;
use LearningMaterials\Support\Capabilities;

final class Assessment_Share {
    public static function providers(array $providers): array {
        $providers['learning-materials'] = [
            'can_import'=>[self::class,'allowed'],'export'=>[self::class,'download'],'import'=>[self::class,'restore'],
            'workspace_provider'=>'learning-materials',
            'from_workspace'=>static fn(int $actor,string $ref): ?string => preg_match('/^material:([1-9][0-9]*)(?::g:[1-9][0-9]*)?$/D', $ref, $m) ? $m[1] : null,
            'to_workspace'=>static fn(int $actor,array $result): string => 'material:'.$result['ref'],
        ];
        return $providers;
    }

    public static function allowed(int $actor): bool {
        return $actor > 0 && get_current_user_id() === $actor && Capabilities::can_manage();
    }

    public static function download(int $actor, string $ref): array {
        if (!self::allowed($actor) || !ctype_digit($ref)) throw new DomainException('학습자료 관리 권한을 확인해 주세요.');
        $m = (new Material_Repository())->find((int)$ref);
        $sharing = new Material_Sharing();
        if (!$m || !$sharing->can_edit($actor,$m) || (!$sharing->available() && $m->uploaded_by_user_id !== $actor)) {
            throw new DomainException('이 자료를 공유할 권한이 없습니다.');
        }
        $definition = ['title'=>$m->title,'description'=>$m->description,'category'=>$m->category,'tags'=>$m->tags,'original_filename'=>$m->original_filename,'source_url'=>$m->source_url];
        $files = [];
        if (!$m->is_google_link()) {
            $storage = new Material_Storage();
            if ($m->file_size > 33554432 || $storage->info($m->storage_filename)['size'] !== $m->file_size) {
                throw new DomainException('학습자료 원본 크기 또는 공유 용량 한도를 확인해 주세요.');
            }
            $files['original'] = $storage->read($m->storage_filename);
            if (strlen($files['original']) !== $m->file_size) throw new DomainException('자료 원본의 길이가 등록 정보와 다릅니다.');
        }
        return ['title'=>$m->title,'definition'=>$definition,'files'=>$files];
    }

    public static function restore(int $actor, array $data, array $files): array {
        if (!self::allowed($actor)) throw new DomainException('학습자료 관리 권한이 필요합니다.');
        foreach (['title','description','category','original_filename','source_url'] as $field) {
            if (!is_string($data[$field] ?? null)) throw new DomainException('자료 이름과 내용을 확인해 주세요.');
        }
        $title = sanitize_text_field($data['title']); $description = sanitize_textarea_field($data['description']);
        if ($title === '' || preg_match_all('/./us',$title)>200 || preg_match_all('/./us',$description)>4000 || !is_array($data['tags'] ?? null) || array_filter($data['tags'], static fn($tag)=>!is_string($tag)))
            throw new DomainException('자료 제목·설명 또는 태그가 올바르지 않습니다.');
        $settings = Material_Settings::from_input(['publication_status'=>'draft','category'=>$data['category'],'tags'=>implode(', ', $data['tags'])], wp_timezone());
        if ($data['source_url'] !== '') {
            if ($files) throw new DomainException('외부 링크 자료의 파일 목록이 올바르지 않습니다.');
            $link = Google_Link::parse($data['source_url']);
            $file = ['storage_filename'=>'','original_filename'=>'Google 공유 링크','extension'=>'google','mime_type'=>'text/html','file_size'=>0,'source_url'=>$link['source_url']];
        } else {
            if (array_keys($files) !== ['original']) throw new DomainException('학습자료 원본 파일이 빠졌습니다.');
            $storage = new Material_Storage();
            $file = $storage->store_archive($data['original_filename'], $files['original']);
            do_action('oj_assessment_share_on_rollback', static fn() => $storage->delete($file['storage_filename']));
        }
        $id = (new Material_Repository())->create($title, $description, $file, $actor, [], $settings, true);
        (new Material_Sharing())->register($actor,$id);
        return ['ref'=>(string)$id,'url'=>home_url('/oj-console/addons/learning-materials/'.$id.'/edit')];
    }
}
