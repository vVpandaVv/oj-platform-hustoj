<?php
declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use ReadContents\Library\Editor\Content\{ContentNode, TopicSharing};
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use DomainException;

final class ReadingAssessmentShare
{
    public const MATERIAL = 'readcontents-library';
    public const CHECK = 'readcontents-check';
    public const POST = 'rc_reading_check';
    private const SCOPE = '_rc_assessment_scope';

    public static function register(): void
    {
        add_filter('oj_assessment_share_providers_v2',[self::class,'providers']);
        add_action('init', static function ():void {
            register_post_type(self::POST,['public'=>false,'show_ui'=>false,'supports'=>['title','author']]);
        });
        add_action('admin_post_rc_create_reading_check',[self::class,'create']);
    }

    public static function allowed(int $actor):bool
    {
        return $actor > 0 && $actor === get_current_user_id() && class_exists(AddonCapabilityKeyV1::class)
            && current_user_can(AddonCapabilityKeyV1::wordpress(AddonRoutes::CAPABILITY_EDIT));
    }

    public static function providers(array $providers):array
    {
        foreach ([self::MATERIAL,self::CHECK] as $kind) {
            $providers[$kind] = ['can_import'=>[self::class,'allowed'],
                'export'=>static fn(int $actor,string $ref):array=>self::export($actor,$kind,$ref),
                'import'=>static fn(int $actor,array $data,array $files):array=>self::restore($actor,$kind,$data,$files)];
        }
        $providers[self::MATERIAL] += ['workspace_provider'=>AddonRoutes::ADDON_ID,
            'from_workspace'=>static fn(int $actor,string $ref):?string => preg_match('/\Arc:(topic|chapter|section|lesson):([1-9][0-9]*)\z/D',$ref,$m)
                && (new ContentRepository())->getNode($m[2])?->type->value === $m[1] ? $m[2] : null,
            'to_workspace'=>static fn(int $actor,array $result):string=>'rc:'.$result['scope'].':'.$result['ref'],
            'from_observation_path'=>[self::class,'scopeFromPath'],'to_observation_path'=>[self::class,'scopePath']];
        return $providers;
    }

    public static function scopeFromPath(int $actor,string $path):string
    {
        if (!preg_match('~\A/oj-addons/readcontents-library/(topic/)?([A-Za-z0-9_-]{1,96})\z~D',$path,$parts)) {
            throw new DomainException('읽기자료 목표 경로를 확인해 주세요.');
        }
        $type=$parts[1] ? 'topic' : 'lesson';
        $repo=new ContentRepository();
        $matches=array_values(array_filter($repo->getNodesBySlug($parts[2]),static fn(ContentNode $n):bool=>$n->type->value===$type));
        if (count($matches)!==1) { throw new DomainException('관찰 경로와 일치하는 읽기자료가 여러 개이거나 없습니다.'); }
        return self::editable($actor,$repo,$matches[0]->id)->id;
    }

    public static function scopePath(int $actor,array $result):string
    {
        $node=self::editable($actor,new ContentRepository(),(string)$result['ref']);
        if (!in_array($node->type->value,['topic','lesson'],true)) { throw new DomainException('관찰 경로에 연결할 레슨이나 교재가 필요합니다.'); }
        return AddonRoutes::BASE_PATH.'/'.($node->type->value==='topic' ? 'topic/' : '').$node->slug;
    }

    public static function editable(int $actor, ContentRepository $repo, string $id):ContentNode
    {
        $node = $repo->getNode($id);
        $access = TopicSharing::forWorkspace($repo->getNode(...));
        $topic = $access->topicOf($node);
        if (!self::allowed($actor) || !$node || !$topic || !$access->canEdit($actor,$topic)
            || (!$access->available() && (int)get_post_field('post_author',(int)$topic->id) !== $actor)) {
            throw new DomainException('이 읽기자료를 공유할 권한이 없습니다.');
        }
        return $node;
    }

    private static function design(int $actor,string $id):\WP_Post
    {
        $post = ctype_digit($id) ? get_post((int)$id) : null;
        if (!$post || $post->post_type !== self::POST || $post->post_status !== 'draft' || (int)$post->post_author !== $actor) {
            throw new DomainException('읽기 확인 평가를 찾을 수 없습니다.');
        }
        return $post;
    }

    public static function export(int $actor,string $kind,string $ref):array
    {
        if (!self::allowed($actor)) { throw new DomainException('읽기자료를 공유할 권한이 없습니다.'); }
        $design = $kind === self::CHECK ? self::design($actor,$ref) : null;
        $id = $design ? (string)get_post_meta($design->ID,self::SCOPE,true) : $ref;
        $repo = new ContentRepository();
        $node = self::editable($actor,$repo,$id);
        $package = (new ContentPackageService($repo))->exportNode($node->id);
        $files = $rows = $keys = [];
        $media = new ReadingShareMedia();
        $add = static function(array $item, int $parent, string $type) use (&$rows,&$keys,$package,$media,$actor,&$files):int {
            $key = count($rows)+1;
            if (isset($keys[$item['id']]) || $item['type'] !== $type) { throw new DomainException('읽기자료의 목차 연결을 확인해 주세요.'); }
            $keys[$item['id']] = $key;
            $row = ['type'=>$type,'title'=>$item['title'],'parent'=>$parent,'order'=>$item['order'],
                'contentType'=>$item['contentType'],'schemaVersion'=>$item['schemaVersion'],'metadata'=>$item['metadata']];
            if ($type === 'lesson') {
                $doc = $package['lessonDocuments'][$item['id']] ?? throw new DomainException('레슨 본문이 없습니다.');
                unset($doc['revision'],$doc['lessonId']);
                $row['document'] = $media->transfer($doc,$actor,$files,false);
            }
            $rows[] = $row;
            return $key;
        };
        $topic = $add($package['tree']['topic'],0,'topic');
        foreach ($package['tree']['chapters'] as $chapter) {
            $chapterId = $add($chapter['chapter'],$topic,'chapter');
            foreach ($chapter['sections'] as $section) {
                $sectionId = $add($section['section'],$chapterId,'section');
                foreach ($section['lessons'] as $lesson) { $add($lesson,$sectionId,'lesson'); }
            }
        }
        $title = $design ? $design->post_title : $node->title;
        return ['title'=>$title,'definition'=>['schema'=>1,'title'=>$title,'scope'=>$keys[$id],'nodes'=>$rows],'files'=>$files];
    }

    public static function restore(int $actor,string $kind,array $data,array $files):array
    {
        if (!self::allowed($actor) || ($data['schema'] ?? null) !== 1 || !is_string($data['title'] ?? null) || trim($data['title']) === ''
            || !is_int($data['scope'] ?? null) || !is_array($data['nodes'] ?? null) || !array_is_list($data['nodes'])
            || count($data['nodes'])>2000 || !isset($data['nodes'][$data['scope']-1])) { throw new DomainException('읽기자료 파일 구성을 확인해 주세요.'); }
        $repo = new ContentRepository();
        $media = new ReadingShareMedia();
        $map = [];
        $parents = ['topic'=>null,'chapter'=>'topic','section'=>'chapter','lesson'=>'section'];
        foreach ($data['nodes'] as $i=>$row) {
            $type = $row['type'] ?? '';
            $parent = $row['parent'] ?? null;
            if (!array_key_exists($type,$parents) || !is_int($parent) || !is_string($row['title'] ?? null)
                || ($type==='topic' ? ($i!==0 || $parent!==0) : (!isset($map[$parent]) || $map[$parent]->type->value !== $parents[$type]))) {
                throw new DomainException('읽기자료 목차 순서가 올바르지 않습니다.');
            }
            $node = $repo->createNode(['type'=>$type,'title'=>$row['title'],'slug'=>'shared-'.bin2hex(random_bytes(10)),
                'parentId'=>$parent ? $map[$parent]->id : null,'status'=>'draft','order'=>$row['order'],'contentType'=>$row['contentType'],
                'schemaVersion'=>$row['schemaVersion'],'metadata'=>$row['metadata']]);
            $map[$i+1] = $node;
            if ($type==='topic') { TopicSharing::forWorkspace($repo->getNode(...))->register($actor,$node); }
            if ($type==='lesson') {
                $doc = $media->transfer($row['document'],$actor,$files,true);
                $repo->saveLessonDocument($node->id,array_intersect_key($doc,array_flip(['plateValue','assets','visuals','schemaVersion'])));
            }
        }
        $scope = $map[$data['scope']];
        $ref = $kind === self::CHECK ? (string)self::newDesign($actor,$data['title'],$scope) : $scope->id;
        return ['ref'=>$ref,'url'=>AddonRoutes::consoleEditPath($map[1]->id),'scope'=>$scope->type->value];
    }

    public static function newDesign(int $actor,string $title,ContentNode $scope):int
    {
        $id = wp_insert_post(['post_type'=>self::POST,'post_author'=>$actor,'post_status'=>'draft','post_title'=>sanitize_text_field($title)],true);
        if (!$id || is_wp_error($id)) { throw new DomainException('읽기 확인 평가를 만들지 못했습니다.'); }
        if (!update_post_meta($id,self::SCOPE,$scope->id)) {
            wp_delete_post($id,true);
            throw new DomainException('평가에 레슨 범위를 연결하지 못했습니다.');
        }
        return (int)$id;
    }

    public static function create():void
    {
        check_admin_referer('rc_create_reading_check');
        try {
            $actor = get_current_user_id();
            $node = self::editable($actor,new ContentRepository(),(string)absint($_POST['scope'] ?? 0));
            self::newDesign($actor,$node->title.' 읽기 확인',$node);
        } catch (\Throwable $e) { wp_die(esc_html($e->getMessage()),'', ['response'=>400]); }
        wp_safe_redirect(home_url(AddonRoutes::CONSOLE_BASE_PATH));
        exit;
    }
}
