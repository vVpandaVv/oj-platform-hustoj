<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use OjConceptLab\Activities\Catalog;
use DomainException;

/** A concept experiment is a parent-authorized resource, not an assessment attempt. */
final class ParticipationResources
{
    private static ?AddonRuntimeContextV1 $runtime=null;
    public static function connect(AddonRuntimeContextV1 $runtime):void { if($runtime->snapshot()->status()==='accepted')self::$runtime=$runtime; }

    public static function query(int $actor,array $resource,string $operation,array $payload=[]):array
    {
        if($actor<1 || $actor!==get_current_user_id() || !Registration::can_learn()
            || ($resource['source']??'oj-concept-lab')!=='oj-concept-lab')throw new DomainException('개념 체험 열람 권한을 확인하세요.',403);
        if($operation==='choices'){
            $query=$payload['query']??[];
            if(!is_array($query)||!is_string($query['cursor']??'')||!preg_match('/^(|0|[1-9][0-9]{0,6})$/D',$query['cursor']??'')
                ||(isset($query['limit'])&&!is_int($query['limit'])))throw new DomainException('자료 선택 범위를 확인하세요.',400);
            $offset=(int)($query['cursor']??0);$limit=max(1,min(100,$query['limit']??20));
            $rows=WorkspaceProvider::query(['actor_id'=>$actor,'teacher'=>true,'scope'=>'choices','offset'=>$offset,'limit'=>$limit]);$items=[];
            foreach($rows as $row){
                $ref=$row['ref']??'';
                if(preg_match('/^concept:([a-z0-9-]+)$/D',$ref,$m))$items[]=self::resolve($actor,['kind'=>'activity','id'=>$m[1]],[])['item'];
                elseif(self::classScope($payload['scope']??null)&&preg_match('/^design:([1-9][0-9]*)$/D',$ref,$m))$items[]=self::resolve($actor,['kind'=>'design','id'=>$m[1]],$payload)['item'];
            }
            return ['authorized'=>true,'items'=>$items,'nextCursor'=>count($rows)===$limit?(string)($offset+count($rows)):''];
        }
        if(!in_array($operation,['resolve','open','request'],true))throw new DomainException('자료 동작을 확인하세요.',400);
        $resolved=self::resolve($actor,$resource,$payload);$item=$resolved['item'];
        if(($operation!=='resolve'||isset($resource['revision']))&&(!is_string($resource['revision']??null)||!hash_equals($item['revision'],$resource['revision'])))throw new DomainException('체험 원본이나 시작 조건이 바뀌었습니다.',409);
        if(($resource['operations']??['view'])!==['view'])throw new DomainException('선택한 개념 체험만 열 수 있습니다.',403);
        $answer=['authorized'=>true,'resource'=>array_intersect_key($item,array_flip(['source','kind','id','revision','operations'])),'title'=>$item['title'],'url'=>$item['url']];
        if($operation==='request'){
            $request=$payload['request']??[];if(!is_array($request))throw new DomainException('체험 요청을 확인하세요.',400);
            $allowed=($request['kind']??'')==='route'&&($request['key']??'')==='addon.oj_concept_lab.activity.'.str_replace('-','_',$resolved['concept'])
                &&in_array(strtoupper((string)($request['method']??'')),['GET','HEAD'],true);
            $query=$request['query']??[];
            if($item['kind']==='design'){
                parse_str((string)parse_url($item['url'],PHP_URL_QUERY),$expected);
                foreach(['lab_ref','lab_owner','lab_ticket'] as $key)$allowed=$allowed&&isset($query[$key])&&(string)$query[$key]===(string)($expected[$key]??'');
            }elseif(isset($query['lab_ref']))$allowed=false;
            $answer+=['requestAllowed'=>$allowed,'operation'=>'view'];
        }
        return $answer;
    }

    private static function resolve(int $actor,array $resource,array $payload):array
    {
        $kind=$resource['kind']??'';$id=$resource['id']??'';
        if(!is_string($id)||!in_array($kind,['activity','design'],true))throw new DomainException('개념 체험을 선택하세요.',400);
        $host=PracticeTemplates::host();
        if($kind==='activity'){
            $rows=WorkspaceProvider::query(['actor_id'=>$actor,'teacher'=>false,'scope'=>'resolve','ref'=>'concept:'.$id]);
            if(count($rows)!==1)throw new DomainException('현재 열 수 있는 체험이 아닙니다.',403);
            $definition=['concept'=>$id,'examples'=>Catalog::data($id)];$url=$rows[0]['url'];$title=$rows[0]['title'];$concept=$id;
        }else{
            if(!$host||!preg_match('/^[1-9][0-9]{0,17}$/D',$id))throw new DomainException('실습 시작 조건을 확인하세요.',400);
            if(isset($payload['scope'])&&!self::classScope($payload['scope']))throw new DomainException('비공개 시작 자료는 원래 배정된 수업에서만 연결할 수 있습니다.',403);
            $ref='design:'.$id;$proof=$payload['authorizedParentResource']??null;
            if($host->allowed($actor)){
                $pack=$host->pack($actor,$ref);$definition=$pack['definition'];
                $rows=$host->workspace(['actor_id'=>$actor,'teacher'=>true,'scope'=>'resolve','class_id'=>1,'ref'=>$ref]);
                if(count($rows)!==1)throw new DomainException('본인의 체험 설계를 선택하세요.',403);
                $url=$rows[0]['url'];
            }else{
                if(!is_array($proof)||($proof['source']??null)!=='oj-concept-lab'||($proof['kind']??null)!=='design'||($proof['id']??null)!==$id
                    ||($proof['ref']??null)!==$ref||!is_int($proof['classId']??null)||$proof['classId']<1
                    ||!self::classScope($proof['parentContext']??null)||(string)$proof['parentContext']['assignment']!==(string)$proof['classId']
                    ||($proof['parentContext']['student']??null)!==$actor||!is_string($proof['url']??null)
                    ||($proof['revision']??null)!==($resource['revision']??null)||($proof['operations']??null)!==['view'])throw new DomainException('인가된 수업에서 선택한 체험을 다시 열어 주세요.',403);
                $url=$proof['url'];parse_str((string)parse_url($url,PHP_URL_QUERY),$params);
                if(($params['lab_ref']??null)!==$ref||(int)($params['lab_owner']??0)!==($proof['ownerId']??0))throw new DomainException('수업 실습 연결을 확인하세요.',403);
                $state=$host->pageState($params);$post=get_post((int)$id);
                if(!$state||!$post)throw new DomainException('체험 시작 조건을 확인하세요.',403);
                $definition=json_decode(base64_decode($post->post_content,true),true,64,JSON_THROW_ON_ERROR);
                if(($definition['start']??null)!==$state)throw new DomainException('체험 시작 조건이 변경되었습니다.',409);
            }
            $concept=$definition['start']['concept']??'';$title=$definition['start']['title']??'';
            if(!isset(Catalog::all(false,Catalog::closed_ids($actor,true))[$concept]))throw new DomainException('현재 열 수 있는 체험이 아닙니다.',403);
        }
        $revision=hash('sha256',json_encode($definition,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return ['concept'=>$concept,'item'=>['source'=>'oj-concept-lab','kind'=>$kind,'id'=>$id,'revision'=>$revision,'operations'=>['view'],'title'=>$title,'url'=>$url]];
    }

    private static function classScope(mixed $scope):bool
    {
        return is_array($scope)&&($scope['source']??null)==='core-classes'
            &&((is_int($scope['assignment']??null)&&$scope['assignment']>0)||(is_string($scope['assignment']??null)&&preg_match('/^[1-9][0-9]{0,17}$/D',$scope['assignment'])===1));
    }

    public static function collector(int $actor):string
    {
        $gateway=self::$runtime&&method_exists(self::$runtime,'participation')?self::$runtime->participation():null;if(!$gateway)return '';
        $state=$gateway->state($actor);$participation=$state['participation']??null;if(!is_array($participation)||($participation['status']??'')!=='active')return '';
        $assets=$gateway->assets();$escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=json_encode(['participation'=>$participation,'api'=>$assets['api'],'nonce'=>$assets['nonce']],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$escape($assets['style']).'"><script type="application/json" data-ojp-participation-collector>'.$json.'</script><script defer src="'.$escape($assets['script']).'"></script>';
    }
}
