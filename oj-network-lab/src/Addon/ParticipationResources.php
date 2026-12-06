<?php
declare(strict_types=1);
namespace OjNetworkLab\Addon;

use DomainException;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/** Resource-only adapter: the trusted parent assessment owns begin/end and its native attempt. */
final class ParticipationResources
{
    public const SOURCE='oj-network-lab';
    public static ?object $runtime=null;
    public static function gateway(): ?object
    {return self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationRuntimeContextV1?self::$runtime->participation():null;}
    private static function actor(int $actor): void
    {if($actor<1||$actor!==get_current_user_id()||(!user_can($actor,AddonCapabilityKeyV1::wordpress(Registration::LEARN))&&!user_can($actor,AddonCapabilityKeyV1::wordpress(Registration::TEACH))))throw new DomainException('이 실습의 원래 이용 권한을 확인하세요.',403);}
    private static function engine(): string
    {
        static $fingerprint;if($fingerprint!==null)return $fingerprint;
        $root=realpath(dirname(OJ_NETWORK_LAB_FILE).'/resources');if(!$root)throw new DomainException('실습 자산을 확인하세요.',503);$files=[];
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS)) as $file)if($file->isFile()&&in_array($file->getExtension(),['js','json','mjs','wasm'],true)){
            $hash=hash_file('sha256',$file->getPathname());if(!$hash)throw new DomainException('실습 자산을 확인하세요.',503);$files[str_replace('\\','/',substr($file->getPathname(),strlen($root)+1))]=$hash;
        }
        if(!$files)throw new DomainException('실습 자산이 비어 있습니다.',503);ksort($files);return $fingerprint=hash('sha256',json_encode($files,JSON_THROW_ON_ERROR));
    }
    public static function revision(array $start): string
    {return hash('sha256',json_encode(['engine'=>self::engine(),'start'=>$start],JSON_THROW_ON_ERROR));}
    private static function ref(string $id,array $state): array
    {return ['source'=>self::SOURCE,'kind'=>'workspace','id'=>$id,'revision'=>self::revision($state),'operations'=>['view','execute','import','export']];}
    public static function resolve(int $actor,array $resource,string $operation,array $payload=[]): array
    {
        self::actor($actor);$host=PracticeTemplates::host();if(!$host)throw new DomainException('공식 실습 자료 연결이 필요합니다.',503);
        $base='/oj-addons/'.self::SOURCE.'/learn';
        if($operation==='choices'){
            if(!$host->allowed($actor))throw new DomainException('실습 자료 선택에는 원래 교사 권한이 필요합니다.',403);
            $query=$payload['query']??[];$cursor=$query['cursor']??'';
            if(!is_string($cursor)||($cursor!==''&&!preg_match('/^(0|[1-9][0-9]{0,5})$/D',$cursor)))throw new DomainException('자료 커서를 확인하세요.',400);
            $offset=$cursor===''?0:(int)$cursor;$rows=$host->workspace(['actor_id'=>$actor,'teacher'=>true,'scope'=>'choices','offset'=>$offset,'limit'=>20]);$items=[];
            foreach($rows as $row){$packed=$host->pack($actor,$row['ref']);$items[]=self::ref($row['ref'],$packed['definition']['start'])+['title'=>$row['title'],'url'=>$base];}
            return ['authorized'=>true,'items'=>$items,'nextCursor'=>count($rows)===20?(string)($offset+20):''];
        }
        if(($resource['source']??null)!==self::SOURCE||($resource['kind']??null)!=='workspace'||!is_string($id=$resource['id']??null))throw new DomainException('실습 자료 식별자를 확인하세요.',403);
        $proof=$payload['authorizedParentResource']??null;$url=$base;
        if($id==='workbench')$state=PracticeTemplates::validate(PracticeTemplates::snapshot($actor,'workbench'));
        elseif($host->allowed($actor)&&($operation==='resolve'||$operation==='open')){
            // Teacher choices/resolve may read only the teacher's original owned ref, never another owner's starter.
            $packed=$host->pack($actor,$id);$state=$packed['definition']['start'];
        }else{
            if(!is_array($proof)||!is_int($proof['classId']??null)||$proof['classId']<1||($proof['ref']??null)!==$id
                ||($proof['parentContext']['student']??null)!==$actor||!is_string($proof['url']??null))throw new DomainException('현재 평가에서 실제 배정한 실습만 열 수 있습니다.',403);
            foreach(['source','kind','id','revision','operations'] as $key)if(($proof[$key]??null)!==($resource[$key]??null))throw new DomainException('배정한 실습 원본·판·작업이 다릅니다.',403);
            $parent=$proof['parentContext'];foreach(['source','assignment','deployment'] as $key)if((!is_string($parent[$key]??null)&&!is_int($parent[$key]??null))||$parent[$key]===''||(isset($payload['scope'][$key])&&$payload['scope'][$key]!==$parent[$key]))throw new DomainException('실제 부모 평가 문맥을 확인하세요.',403);
            $url=$proof['url'];if(parse_url($url,PHP_URL_PATH)!==$base||parse_url($url,PHP_URL_HOST)!==null||str_starts_with($url,'//'))throw new DomainException('공식 실습 주소가 아닙니다.',403);
            parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
            if(($query['lab_ref']??null)!==$id||(int)($query['lab_owner']??0)!==($proof['ownerId']??0))throw new DomainException('배정된 실습 소유자가 다릅니다.',403);
            $state=$host->pageState($query);if(!is_array($state))throw new DomainException('배정된 실습을 다시 여세요.',403);
        }
        $ref=self::ref($id,$state);if(($resource['revision']??null)!==$ref['revision']||($resource['operations']??null)!==$ref['operations'])throw new DomainException('실습의 실행 버전 또는 시작 자료가 바뀌었습니다.',409);
        $out=['authorized'=>true,'resource'=>$ref,'title'=>$state['title']??'네트워크 실습','url'=>$url];
        if($operation==='request'){
            $request=$payload['request']??[];$path=(string)($request['path']??'');$method=strtoupper((string)($request['method']??''));$allowed=$method==='GET'&&$path===$base;
            if($allowed){$q=$request['query']??[];$allowed=$id==='workbench'?empty($q['lab_ref']):(($q['lab_ref']??null)===$id&&(string)($q['lab_owner']??'')===(string)($proof['ownerId']??''));}
            $out['operation']='view';
            if(str_starts_with($path,'/oj-network-lab/v1/projects')){
                $storage='/oj-network-lab/v1/projects';$allowed=in_array($method,['GET','POST'],true)&&$path===$storage;$out['operation']='execute';
                if(preg_match('~^'.preg_quote($storage,'~').'/([1-9][0-9]*)$~D',$path,$match)&&in_array($method,['GET','PUT','DELETE'],true)){
                    $parent=$proof['parentContext']??(self::gateway()?->state($actor)['participation']['context']??null);
                    $key=is_array($parent)?self::parentFingerprint($parent,$ref):null;
                    $allowed=$key!==null&&(new \OjNetworkLab\Storage\Projects($GLOBALS['wpdb']))->participationParent($actor,(int)$match[1])===$key;
                }
            }
            $out['requestAllowed']=$allowed;
        }
        return $out;
    }
    public static function guard(array $request): array
    {
        $gateway=self::gateway();if(!$gateway)return ['allowed'=>true,'managed'=>false];$result=$gateway->guard((int)get_current_user_id(),$request);
        if(($result['allowed']??null)!==true)throw new DomainException($result['message']??'평가에 허용한 화면으로 돌아가세요.',(int)($result['status']??423));return $result;
    }
    public static function parentFingerprint(array $context,array $resource): string
    {
        if(!is_int($context['student']??null)||$context['student']<1||(!is_int($context['attempt']??null)&&!is_string($context['attempt']??null)))throw new DomainException('부모 평가의 실제 응시를 확인하세요.',403);
        return hash('sha256',json_encode([[$context['source'],$context['assignment'],$context['deployment'],$context['student'],$context['attempt']],[$resource['source'],$resource['kind'],$resource['id'],$resource['revision'],$resource['operations']]],JSON_THROW_ON_ERROR));
    }
    public static function parentKey(array $guard): ?string
    {
        if(empty($guard['managed'])||($guard['resource']['source']??null)!==self::SOURCE)return null;
        $state=self::gateway()?->state((int)get_current_user_id());$p=$state['participation']??null;
        if(!$p||$p['status']!=='active'||($p['context']['student']??null)!==get_current_user_id())throw new DomainException('부모 평가의 실제 참여를 먼저 시작하세요.',409);
        return self::parentFingerprint($p['context'],$guard['resource']);
    }
}
