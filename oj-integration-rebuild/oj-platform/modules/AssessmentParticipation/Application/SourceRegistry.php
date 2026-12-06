<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Context;
use DomainException;

final class SourceRegistry
{
    private array $sources=[];
    private array $resources=[];
    public function __construct(private readonly ?\Closure $sourceResolver=null,private readonly ?\Closure $resourceResolver=null,private readonly ?\Closure $resourceProviders=null){}
    public function resourceSources(int $actor):array{return array_values(array_unique(array_merge(array_keys($this->resources),$this->resourceProviders?->__invoke($actor)??[])));}
    public function register(string $source,callable $loader):void{if(isset($this->sources[$source])){throw new DomainException('참여 원본이 중복되었습니다.');}$this->sources[$source]=\Closure::fromCallable($loader);}
    public function registerResources(string $source,callable $loader):void{if(isset($this->resources[$source])){throw new DomainException('자료 제공자가 중복되었습니다.');}$this->resources[$source]=\Closure::fromCallable($loader);}
    public function load(int $actor,array $context,string $operation,array $payload=[]):array
    {
        if($actor<1){throw new DomainException('로그인이 필요합니다.',403);}$scope=Context::scope($context);$source=$scope['source'];
        $data=isset($this->sources[$source])?($this->sources[$source])($actor,$context,$operation,$payload):($this->sourceResolver?->__invoke($source,$actor,$context,$operation,$payload));
        if(!is_array($data)||($data['authorized']??null)!==true||!is_bool($data['teacher']??null)||!is_bool($data['policyRequired']??null)||!is_string($data['revision']??null)||$data['revision']===''||!is_array($data['scope']??null)||Context::scope($data['scope'])!==$scope){throw new DomainException('원본 참여 권한·배포·판을 확인할 수 없습니다.',403);}
        if(in_array($operation,['policy.save','policy.freeze','release','extend','ack','monitor'],true)&&!$data['teacher']){throw new DomainException('담당 교사 권한이 필요합니다.',403);}
        if(isset($context['student'])&&$context['student']!==$actor&&!$data['teacher']){throw new DomainException('본인 참여만 열 수 있습니다.',403);}
        if(isset($data['policyScope'])&&Context::scope($data['policyScope'])['source']!==$source){throw new DomainException('다른 제공자의 정책을 연결할 수 없습니다.',403);}
        if(isset($data['preparationRevision'])){Context::native($scope+['student'=>$actor,'attempt'=>$data['preparationRevision']]);}
        if(isset($data['requiredResources'])){$data['requiredResources']=array_map(Context::resource(...),$data['requiredResources']);}
        return $data;
    }
    public function resource(int $actor,array $resource,string $operation,array $payload=[]):array
    {
        $source=$resource['source']??'';
        $data=isset($this->resources[$source])?($this->resources[$source])($actor,$resource,$operation,$payload):($this->resourceResolver?->__invoke($source,$actor,$resource,$operation,$payload));
        if(!is_array($data)||($data['authorized']??null)!==true){throw new DomainException('자료·도구의 원래 열람 권한을 확인하세요.',403);}
        if($operation!=='choices'){
            $original=Context::resource($resource);$actual=Context::resource($data['resource']??[]);
            if($actual!==$original){throw new DomainException('선택한 자료의 원본·판·작업이 변경되었습니다.',409);}
            $url=$data['url']??'';if(!is_string($url)||strlen($url)>4096||(!str_starts_with($url,'/')&&!str_starts_with($url,'https://'))||str_starts_with($url,'//')||preg_match('/[\x00-\x20]/',$url)){throw new DomainException('자료 연결 주소를 확인하세요.',403);}
        }
        return $data;
    }
}
