<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\WordPress;

use CodingPanda\OjPlatform\Shared\Learning\WorkspaceSelectionDenied;
use DomainException;

/** Adds transferable teacher-authored starting states to a native practice workbench. */
class WordPressPracticeTemplate
{
    public function __construct(private string $kind, private string $path, private string $assets,
        private \Closure $teacher, private \Closure $sources, private \Closure $snapshot, private \Closure $validate) {}

    public function allowed(int $actor):bool {return $actor>0 && $actor===get_current_user_id() && ($this->teacher)($actor);}
    private function check(int $actor):void {if(!$this->allowed($actor)) throw new DomainException('교사 권한이 필요합니다.');}

    private function engine():string
    {
        $root=realpath($this->assets);
        if (!$root) throw new DomainException('실습 엔진을 찾을 수 없습니다.');
        static $checked=[];
        if(isset($checked[$root]))return $checked[$root];
        $hashes=[];
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS)) as $file){
            if($file->isFile() && in_array($file->getExtension(),['js','json','mjs','wasm'],true)){
                $hash=hash_file('sha256',$file->getPathname());
                if (!$hash) throw new DomainException('실습 엔진을 확인할 수 없습니다.');
                $hashes[str_replace('\\','/',substr($file->getPathname(),strlen($root)+1))]=$hash;
            }
        }
        if(!$hashes) throw new DomainException('실습 엔진이 비어 있습니다.');
        ksort($hashes);
        return $checked[$root]=hash('sha256',json_encode($hashes,JSON_THROW_ON_ERROR));
    }

    private function design(string $ref,?int $owner=null):?array
    {
        if(!preg_match('/^design:([1-9]\d*)$/D',$ref,$m)) return null;
        $row=get_post((int)$m[1]);
        if(!$row || $row->post_type!=='oj_lab_design' || $row->post_status!=='private' || $row->post_excerpt!==$this->kind
            || ($owner!==null && (int)$row->post_author!==$owner)) throw new DomainException('이 실습 설계를 열 수 없습니다.');
        return json_decode(base64_decode($row->post_content,true),true,64,JSON_THROW_ON_ERROR);
    }

    public function providers(array $registry):array
    {
        $registry[$this->kind]=['can_import'=>$this->allowed(...),'export'=>$this->pack(...),'import'=>$this->restore(...),
            'workspace_provider'=>$this->kind,'from_workspace'=>function(int $a,string $r):?string{
                return $this->allowed($a) && ($this->design($r,$a)!==null || array_key_exists($r,($this->sources)($a))) ? $r : null;
            },'to_workspace'=>static fn(int $actor,array $result)=>(string)$result['ref']];
        return $registry;
    }

    private function read(int $owner,string $ref):array
    {
        $design=$this->design($ref,$owner);
        if($design!==null) return $design;
        if(!array_key_exists($ref,($this->sources)($owner))) throw new DomainException('선택한 실습 원본이 없거나 변경되었습니다.');
        return ['engine'=>$this->engine(),'start'=>($this->validate)(($this->snapshot)($owner,$ref))];
    }

    public function pack(int $actor,string $ref):array
    {
        $this->check($actor);$design=$this->read($actor,$ref);
        return ['title'=>$design['start']['title'],'definition'=>$design,'files'=>[]];
    }

    public function saveStart(int $actor,array $state):array
    {
        $this->check($actor);
        return $this->restore($actor,['engine'=>$this->engine(),'start'=>$state],[]);
    }

    public function restore(int $actor,array $design,array $files):array
    {
        $this->check($actor);
        if($files || !is_string($design['engine']??null) || !hash_equals($this->engine(),$design['engine'])) {
            throw new DomainException('이 실습의 문제와 실행 엔진이 일치하는 플러그인 버전을 사용하세요.');
        }
        $design=['engine'=>$design['engine'],'start'=>($this->validate)($design['start']??[])];
        $id=wp_insert_post(['post_type'=>'oj_lab_design','post_status'=>'private','post_author'=>$actor,'post_excerpt'=>$this->kind,
            'post_title'=>$design['start']['title'],'post_content'=>base64_encode(json_encode($design,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))],true);
        if(is_wp_error($id)||!$id) throw new DomainException('실습 설계를 저장할 수 없습니다.');
        do_action('oj_assessment_share_on_rollback',static fn()=>clean_post_cache($id));
        return ['ref'=>'design:'.$id,'url'=>$this->url($actor,'design:'.$id,$design['start'])];
    }

    private function url(int $owner,string $ref,array $state):string
    {
        $args=['lab_ref'=>$ref,'lab_owner'=>$owner,'lab_ticket'=>wp_create_nonce($this->kind.':'.$owner.':'.$ref)];
        $path=$this->path;
        $item=$state['concept']??$state['game']??null;
        if(is_string($item))$path.='/'.rawurlencode($item);
        return $path.'?'.http_build_query($args);
    }

    private function library(int $actor):array {return ($this->sources)($actor)+$this->designTitles($actor);}
    public function designTitles(int $actor, int $offset=0, ?int $limit=null):array
    {
        global $wpdb;
        $this->check($actor);
        $sql = $wpdb->prepare("SELECT ID, post_title FROM {$wpdb->posts}
            WHERE post_type='oj_lab_design' AND post_status='private' AND post_author=%d AND BINARY post_excerpt=%s
            ORDER BY post_date DESC, ID DESC", $actor, $this->kind);
        if ($limit !== null) {
            $sql .= $wpdb->prepare(' LIMIT %d OFFSET %d', max(0, min(100, $limit)), max(0, $offset));
        }
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') {
            throw new \RuntimeException('실습 설계 목록을 조회하지 못했습니다.');
        }
        $entries=[];
        foreach ($rows as $row) $entries['design:'.$row['ID']] = $row['post_title'];
        return $entries;
    }

    public function controls(int $actor):string
    {
        if(!$this->allowed($actor))return '';
        $kind=esc_attr($this->kind);
        $html='<details class="ojp-section"><summary>공유 실습 자료</summary><button type="button" class="ojp-button" data-oj-share-kind="'.$kind.'">실습 업로드</button>';
        foreach($this->library($actor) as $ref=>$title){
            $html.='<p>'.esc_html($title).' <button class="ojp-button" type="button" data-oj-share-kind="'.$kind.'" data-oj-share-ref="'.esc_attr($ref).'">다운로드</button>';
            if(str_starts_with($ref,'design:')){
                $design=$this->design($ref,$actor);
                $html.=' <a class="ojp-action-link" href="'.esc_url($this->url($actor,$ref,$design['start'])).'">실습 열기</a>';
            }
            $html.='</p>';
        }
        return $html.'</details>';
    }

    public function pageState(array $params):?array
    {
        if(!isset($params['lab_ref']))return null;
        $ref=$params['lab_ref'];$owner=filter_var($params['lab_owner']??null,FILTER_VALIDATE_INT);
        if(!$owner || !is_string($ref) || !is_string($params['lab_ticket']??null) || !wp_verify_nonce($params['lab_ticket'],$this->kind.':'.$owner.':'.$ref))
            throw new DomainException('수업 화면에서 이 실습을 다시 열어 주세요.');
        $design=$this->read($owner,$ref);
        if(!hash_equals($design['engine'],$this->engine())) throw new DomainException('실습 실행 버전이 바뀌었습니다. 교사가 자료를 다시 확인해 주세요.');
        return $design['start'];
    }

    public function workspace(array $q):array
    {
        $actor=$q['actor_id']??0;
        if(!is_int($actor)||$actor<1||$actor!==get_current_user_id()||!is_bool($q['teacher']??null))return [];
        $scope=$q['scope']??'';
        if ($q['teacher'] && in_array($scope,['choices','resolve'],true) && !$this->allowed($actor)) {
            throw new WorkspaceSelectionDenied('교사 권한이 필요합니다.');
        }
        if($scope==='choices' && $q['teacher']){
            $offset=max(0,(int)($q['offset']??0));
            $limit=max(1,min(100,(int)($q['limit']??20)));
            // Built-ins and capped project lists precede private designs in the picker.
            $sources=($this->sources)($actor);
            $entries=array_slice($sources,$offset,$limit,true);
            $remaining=$limit-count($entries);
            if($remaining>0) $entries+=$this->designTitles($actor,max(0,$offset-count($sources)),$remaining);
        }elseif($scope==='resolve' && ($q['class_id']??0)>0 && is_string($ref=$q['ref']??null)){
            $owner=$actor;
            if(preg_match('/^project:([1-9]\d*):/D',$ref,$m))$owner=(int)$m[1];
            elseif(preg_match('/^design:([1-9]\d*)$/D',$ref,$m))$owner=(int)(get_post((int)$m[1])->post_author??0);
            if(!$owner || ($q['teacher']&&$owner!==$actor))return [];
            $state=$this->read($owner,$ref)['start'];
            return [['ref'=>$ref,'title'=>$state['title'],'kind'=>'실습','group_id'=>0,'url'=>$this->url($owner,$ref,$state)]];
        }else return [];
        $rows=[];
        foreach($entries as $ref=>$title){
            $rows[]=['ref'=>$ref,'title'=>$title,'kind'=>'실습','group_id'=>0,'url'=>$this->path];
        }
        return $rows;
    }
}
