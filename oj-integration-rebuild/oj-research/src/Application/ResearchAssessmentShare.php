<?php
declare(strict_types=1);

namespace CodingPanda\OjResearch\Application;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1 as Problems;
use CodingPanda\OjResearch\Domain\PilotProtocol as Pilot;
use CodingPanda\OjResearch\Domain\ResearchProtocol as Legacy;
use DomainException;

final class ResearchAssessmentShare
{
    public const TYPE = 'ojr_share_design';
    public function __construct(private ResearchService $research) {}

    public static function normalize(array $content, array $groups=[], array $raters=[], string $consent='', int $actor=0, bool $private=true): array
    {
        $title = Pilot::text($content['title'] ?? '',191);
        $protocol=$content['protocol'] ?? [];
        $input=array_replace($protocol,['title'=>$title,'groups'=>$groups,'raters'=>$raters]);
        if (isset($protocol['type']) && $protocol['type'] !== Pilot::TYPE) { throw new DomainException('지원하지 않는 연구 형식입니다.'); }
        if (($protocol['type'] ?? '') === Pilot::TYPE) {
            foreach (['survey_items','before_items'] as $field) {
                if (isset($input[$field])) {
                    if (!is_array($input[$field]) || !array_is_list($input[$field]) || count(array_filter($input[$field],'is_string'))!==count($input[$field])) {
                        throw new DomainException('연구 설문을 확인하세요.');
                    }
                    $input[$field]=implode("\n",$input[$field]);
                }
            }
            $input['notes']['consent']='';
            $input['notes']['period']='';
            if (isset($input['setup'])) {
                foreach (['reference','start_date','end_date'] as $k) { $input['setup'][$k]=''; }
                $input['setup']['notes']['consent']=''; $input['setup']['notes']['period']='';
            }
            $result=Pilot::validate($input,$private);
            $eligible=array_merge($result['practice'],$result['pretest'],$result['posttest']);
            foreach ($protocol['materials'] ?? [] as $number=>$material) {
                if (!in_array((int)$number,$eligible,true) || !is_array($material)) { throw new DomainException('문제별 연구 자료 연결을 확인하세요.'); }
                $row=['reviewed'=>false];
                foreach (['topic','difficulty','answer','explanation','errors','source','version'] as $field) {
                    $row[$field]=Pilot::text($material[$field] ?? '',$field==='answer'?50000:12000);
                }
                $result['materials'][(int)$number]=$row;
            }
        } else {
            if (($protocol['rubric'] ?? null)!==Legacy::RUBRIC) { throw new DomainException('독립 채점 루브릭의 항목과 점수를 확인하세요.'); }
            $input=array_replace($input,$protocol['forms'] ?? [],['consent_reference'=>$consent]);
            $result=Legacy::validate($input,$actor,$private);
        }
        return ['title'=>$title,'protocol'=>$result];
    }

    private static function ids(array $p): array
    {
        $sets=isset($p['type']) ? [$p['practice'],$p['pretest'],$p['posttest']] : array_column($p['lessons'],'problems');
        return array_values(array_unique(array_merge(...$sets)));
    }

    public function canImport(int $actor): bool { return $this->research->canShare($actor); }

    private function check(int $actor): void
    {
        if (!$this->canImport($actor)) { throw new DomainException('수업 연구를 운영할 권한이 필요합니다.'); }
    }

    public function design(int $actor,int $id): array
    {
        $this->check($actor);
        $post=get_post($id);
        if (!$post || $post->post_type!==self::TYPE || $post->post_status!=='private' || (int)$post->post_author!==$actor) {
            throw new DomainException('내가 가져온 연구 설계를 선택하세요.');
        }
        return self::normalize(json_decode(base64_decode($post->post_content,true),true,512,JSON_THROW_ON_ERROR));
    }

    public function list(int $actor): array
    {
        $this->check($actor);
        return get_posts(['post_type'=>self::TYPE,'post_status'=>'private','author'=>$actor,'numberposts'=>-1,'suppress_filters'=>true]);
    }

    public function providers(array $providers): array
    {
        $providers['research']=['can_import'=>$this->canImport(...),'export'=>$this->export(...),'import'=>$this->import(...),
            'workspace_provider'=>'oj-research',
            'from_workspace'=>static function(int $actor,string $ref):?string {
                if (preg_match('/^study:([1-9][0-9]*)$/D',$ref,$m)) { return $m[1]; }
                return preg_match('/^design:[1-9][0-9]*$/D',$ref)?$ref:null;
            },'to_workspace'=>static fn(int $actor,array $result):string=>$result['ref']];
        return $providers;
    }

    public function workspace(array $query): array
    {
        $actor=$query['actor_id'];
        if ($actor<1 || $query['class_id']<1) { return []; }
        $ref=$query['ref'];
        $groups=$query['group_ids'];
        $row=static fn(string $ref,string $title,int $group,string $url):array=>['ref'=>$ref,'title'=>$title,'group_id'=>$group,'kind'=>'수업 연구','url'=>$url];
        if (!$query['teacher']) {
            if ($query['scope']!=='resolve') { return []; }
            $current=$this->research->workspaceStudyFor($actor,$groups);
            if (!$current) { return []; }
            $s=$current['study'];
            if ($ref!=='study:'.$s['id'] && $ref!=='design:'.($s['data']['shared_design_id']??0)) { return []; }
            return [$row($ref,$s['title'],$current['group'],'/research')];
        }
        if (!$this->canImport($actor)) { return []; }
        if ($query['scope']==='resolve' && preg_match('/^design:([1-9][0-9]*)$/D',$ref,$m)) {
            try { $d=$this->design($actor,(int)$m[1]); } catch (DomainException) { return []; }
            return [$row($ref,$d['title'],0,'/oj-console/research?shared_design='.$m[1])];
        }
        $rows=[];
        foreach ($this->research->listFor($actor) as $s) {
            $match=array_values(array_intersect($groups,$s['data']['protocol']['groups']));
            $source='study:'.$s['id'];
            if ($match && ($query['scope']==='choices' || $ref===$source)) {
                $rows[]=$row($source,$s['title'],(int)$match[0],'/oj-console/research/'.$s['id']);
            }
        }
        if ($query['scope']==='choices') {
            foreach ($this->list($actor) as $post) {
                $rows[]=$row('design:'.$post->ID,$post->post_title,0,'/oj-console/research?shared_design='.$post->ID);
            }
        }
        return array_slice($rows,$query['offset'],$query['limit']);
    }

    public function export(int $actor,string $ref): array
    {
        $this->check($actor);
        if (preg_match('/^design:([1-9]\d*)$/D',$ref,$m)) { $content=$this->design($actor,(int)$m[1]); }
        else {
            if (!preg_match('/^[1-9]\d*$/D',$ref)) { throw new DomainException('연구 번호를 확인하세요.'); }
            $study=$this->research->managed($actor,(int)$ref);
            $content=self::normalize(['title'=>$study['title'],'protocol'=>$study['data']['protocol']]);
        }
        unset($content['protocol']['groups'],$content['protocol']['raters'],$content['protocol']['consent_reference']);
        $files=[]; $items=Problems::export($actor,self::ids($content['protocol']),$files);
        return ['title'=>$content['title'],'definition'=>['study'=>$content,'problems'=>$items],'files'=>$files];
    }

    public function import(int $actor,array $definition,array $files):array
    {
        $this->check($actor);
        $content=self::normalize($definition['study'] ?? []);
        $p=&$content['protocol'];
        $map=Problems::restore($actor,self::ids($p),$definition['problems'] ?? [],$files);
        $convert=static fn(array $ids)=>array_map(static fn(int $id)=>$map[$id],$ids);
        if (isset($p['type'])) {
            foreach (['practice','pretest','posttest'] as $field) { $p[$field]=$convert($p[$field]); }
            $materials=[];
            foreach ($p['materials'] as $number=>$material) { $materials[$map[$number]]=$material; }
            $p['materials']=$materials;
        } else {
            foreach ($p['lessons'] as &$lesson) { $lesson['problems']=$convert($lesson['problems']); }
            unset($lesson);
        }
        // WordPress text filters must not alter programming examples or teacher instructions.
        $id=wp_insert_post(['post_type'=>self::TYPE,'post_status'=>'private','post_author'=>$actor,'post_title'=>$content['title'],
            'post_content'=>base64_encode(json_encode($content,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))],true);
        if (is_wp_error($id) || !$id) { throw new DomainException('연구 설계를 저장할 수 없습니다.'); }
        do_action('oj_assessment_share_on_rollback',static fn()=>clean_post_cache($id));
        return ['ref'=>'design:'.$id,'url'=>home_url('/oj-console/research?shared_design='.$id)];
    }
}

