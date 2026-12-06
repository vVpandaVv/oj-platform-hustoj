<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationGatewayV1;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\ParticipationService;
use DomainException;

/** Bound adapter; the source callback still reauthorizes every native operation. */
final class AddonParticipationGateway implements AddonParticipationGatewayV1
{
    public function __construct(private readonly string $source,private readonly ?ParticipationService $service=null,private readonly array $assetConfig=[]){}
    private function service():ParticipationService{return $this->service??throw new DomainException('참여 정책 서비스를 사용할 수 없습니다.',503);}
    private function scope(array $scope):array{if(($scope['source']??$this->source)!==$this->source){throw new DomainException('다른 제공자의 참여를 변경할 수 없습니다.',403);}return ['source'=>$this->source]+$scope;}
    public function policy(int $actor,array $scope):array{return $this->service()->policy($actor,$this->scope($scope));}
    public function savePolicy(int $actor,array $scope,array $policy,int $expectedRevision,string $requestId):array{return $this->service()->savePolicy($actor,$this->scope($scope),$policy,$expectedRevision,$requestId);}
    public function freezePolicy(int $actor,array $scope,int $expectedRevision,string $requestId):array{return $this->service()->freezePolicy($actor,$this->scope($scope),$expectedRevision,$requestId);}
    public function prepare(int $actor,array $scope,string $requestId,array $options=[]):array
    {foreach(['fullscreenSupported'=>'HTTP_X_OJP_FULLSCREEN_SUPPORTED','fullscreenReady'=>'HTTP_X_OJP_FULLSCREEN_READY']as$key=>$header){if(!array_key_exists($key,$options)&&isset($_SERVER[$header])&&in_array($_SERVER[$header],['1','0','true','false'],true)){$options[$key]=in_array($_SERVER[$header],['1','true'],true);}}return $this->service()->prepare($actor,$this->scope($scope),$requestId,$options);}
    public function begin(int $actor,array $context,string $reservationId,string $requestId):array{return $this->service()->begin($actor,$this->scope($context),$reservationId,$requestId);}
    public function resume(int $actor,array $context):array{return $this->service()->resume($actor,$this->scope($context));}
    public function end(int $actor,array $context,string $requestId):array{return $this->service()->end($actor,$this->scope($context),$requestId);}
    public function command(int $actor,array $command):array{$this->service()->assertLeaseSource($command['participationId']??'', $this->source);return $this->service()->command($actor,$command);}
    public function state(int $actor):array{return $this->service()->state($actor);}
    public function monitor(int $actor,array $scope,array $query=[]):array{return $this->service()->monitor($actor,$this->scope($scope),$query);}
    public function events(int $actor,string $participationId,array $batch):array{return $this->service()->events($actor,$participationId,$batch);}
    public function resources(int $actor,array $scope,array $query=[]):array{return $this->service()->resources($actor,$this->scope($scope),$query);}
    public function handoff(int $actor,string $participationId,array $resource,string $requestId):array{return $this->service()->handoff($actor,$participationId,$resource,$requestId);}
    public function guard(int $actor,array $request):array{return $this->service()->guard($actor,$request);}
    public function assets():array{$out=['source'=>$this->source];foreach($this->assetConfig as$key=>$value){$out[$key]=$value instanceof \Closure?$value():$value;}return $out;}
}
