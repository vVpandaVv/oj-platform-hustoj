<?php
declare(strict_types=1);

namespace EduGames\Typing;

use DomainException;
use EduGames\Support\Capabilities;

final class Assessment_Share
{
    private const FIELDS = ['language','durationSeconds','minAccuracy','maxAttempts','samples','version','lineEnding'];

    public static function providers(array $providers): array
    {
        $providers['edu-games-typing'] = [
            'can_import'=>static fn(int $actor): bool => $actor === get_current_user_id() && Capabilities::can_manage(),
            'export'=>[self::class,'export'], 'import'=>[self::class,'restore'],
            'workspace_provider'=>'edu-games',
            'from_workspace'=>static fn(int $actor,string $ref):?string=>preg_match('/^typing:([1-9]\d*):(?:[1-9]\d*|pending)$/D',$ref,$m)?$m[1]:null,
            'to_workspace'=>static fn(int $actor,array $result):string=>'typing:'.$result['ref'].':pending',
        ];
        return $providers;
    }

    public static function export(int $actor, string $ref): array
    {
        $row = Service::owned((int)$ref);
        if ($actor !== get_current_user_id() || is_wp_error($row)) {
            throw new DomainException('타이핑 평가를 공유할 권한이 필요합니다.');
        }
        $config = json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR);
        $config['lineEnding'] ??= 'enter';
        $definition = ['title'=>$row['title'], 'config'=>array_intersect_key($config, array_flip(self::FIELDS))];
        if(!empty($config['rubric']))$definition['config']['rubric']=$config['rubric'];
        self::validate($definition);
        return ['title'=>$row['title'], 'definition'=>$definition, 'files'=>[]];
    }

    private static function validate(array $definition): void
    {
        $config = $definition['config'] ?? null;
        if (!is_string($definition['title'] ?? null) || trim($definition['title']) === '' || mb_strlen($definition['title']) > 191
            || !is_array($config) || array_diff(array_keys($definition), ['title','config'])
            || array_diff(array_keys($config), [...self::FIELDS,'rubric']) || array_diff(self::FIELDS, array_keys($config))
            || !in_array($config['language'], ['python','c'], true) || !in_array($config['durationSeconds'], [60,180,300,600], true)
            || !(is_float($config['minAccuracy']) || is_int($config['minAccuracy'])) || $config['minAccuracy'] < 70 || $config['minAccuracy'] > 100
            || !in_array($config['maxAttempts'], [1,2,3], true) || !in_array($config['lineEnding'], ['enter','space-enter'], true)
            || !is_string($config['version']) || !Rules::supports($config['version'])
            || !is_array($config['samples']) || !array_is_list($config['samples']) || !$config['samples'] || count($config['samples']) > 30) {
            throw new DomainException('평가 제목과 타이핑 검정 규칙을 확인해 주세요.');
        }
        if(array_key_exists('rubric',$config)){
            try{Rubric::normalize($config['rubric']);}catch(\InvalidArgumentException $e){throw new DomainException($e->getMessage());}
        }
        $ids = [];
        foreach ($config['samples'] as $sample) {
            if (!is_array($sample) || !is_string($sample['id'] ?? null) || !preg_match('/^[a-zA-Z0-9._:-]{1,160}$/D', $sample['id'])
                || isset($ids[$sample['id']]) || ($sample['language'] ?? null) !== $config['language']
                || !is_string($sample['title'] ?? null) || trim($sample['title']) === ''
                || !is_string($sample['content'] ?? null) || trim($sample['content']) === '' || strlen($sample['content']) > 131072
                || array_diff(array_keys($sample), ['id','title','language','content','sourceKind','languageVersion','expectedOutput'])) {
                throw new DomainException('타이핑 지문 원본과 순서를 확인해 주세요.');
            }
            foreach ($sample as $value) {
                if (!is_string($value)) throw new DomainException('타이핑 지문 형식이 잘못되었습니다.');
            }
            $ids[$sample['id']] = true;
        }
    }

    public static function restore(int $actor, array $definition, array $files): array
    {
        if ($files || $actor !== get_current_user_id() || !Capabilities::can_manage()) {
            throw new DomainException('타이핑 평가 파일과 권한을 확인해 주세요.');
        }
        self::validate($definition);
        global $wpdb;
        $config = $definition['config'];
        if(isset($config['rubric']))$config['rubric']=Rubric::normalize($config['rubric']);
        $config['sampleIds'] = array_column($config['samples'], 'id');
        $config['contexts'] = [];
        $config['targetCount'] = 0;
        $config['previewRequired'] = true;
        if (!$wpdb->insert(Repository::table('evaluations'), ['owner_id'=>$actor,'title'=>$definition['title'],
            'status'=>'draft','config_json'=>wp_json_encode($config),'audit_json'=>'[]','created_at'=>gmdate('Y-m-d H:i:s')])) {
            throw new DomainException('타이핑 평가 사본을 저장하지 못했습니다.');
        }
        return ['ref'=>(string)$wpdb->insert_id, 'url'=>home_url('/oj-console/addons/edu-games/typing-evaluations')];
    }
}
