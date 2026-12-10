<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus,CurrentAccountProvider,UserProfileRepository,WordPressUserGateway};
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use DomainException;

final class AssessmentParticipationSources
{
    public function __construct(private readonly AcceptedAddonCatalog $catalog,private readonly CurrentAccountProvider $accounts,private readonly Authorization $permissions,private readonly FeatureFlags $features,private readonly WordPressUserGateway $users,private readonly UserProfileRepository $profiles){}
    public function actor(int $actor):void
    {
        $a=$this->accounts->current();if($actor<1||$a->identity()?->userId()!==$actor||$a->profile()?->userId()!==$actor||!$a->isActive()){throw new DomainException('사용 가능한 본인 계정으로 로그인하세요.',403);}
    }
    /** Internal AI execution uses the original request owner, not the worker's browser session. */
    public function aiActor(int $actor):void
    {
        if($actor<1){throw new DomainException('AI 요청자의 이용 가능한 계정을 확인할 수 없습니다.',403);}
        $identity=$this->users->findById($actor);$profile=$this->profiles->find($actor);
        if($identity?->userId()!==$actor||$profile?->userId()!==$actor||$profile->accessStatus()!==AccessStatus::Active){throw new DomainException('AI 요청자의 이용 가능한 계정을 확인할 수 없습니다.',403);}
    }
    private function manifest(string $source,int $actor,bool $aiExecution=false):AddonManifest
    {
        if($aiExecution){$this->aiActor($actor);}else{$this->actor($actor);}if(!$this->catalog->isFrozen()||!$this->features->isEnabled('assessment_participation')||!$this->features->isEnabled(AddonCapabilityKeys::FEATURE_KEY)){throw new DomainException('참여 제공자가 준비되지 않았습니다.',503);}
        $entry=$this->catalog->find($source);$m=$entry?->isAccepted()?$entry->manifest():null;if($m===null){throw new DomainException('사용할 수 없는 참여 제공자입니다.',403);}
        foreach(array_merge($m->consolePages(),$m->publicPages())as$page){if($this->permissions->can($actor,AddonCapabilityKeys::capabilityKey($page->capability()))){return $m;}}
        throw new DomainException('제공자의 원래 이용 권한이 없습니다.',403);
    }
    public function load(string $source,int $actor,array $context,string $op,array $payload=[]):array
    {$m=$this->manifest($source,$actor,$op==='ai.authorize');$fn=$m->participationSource();if($fn===null){throw new DomainException('참여 제공자가 등록되지 않았습니다.',403);}return $fn($actor,$context,$op,$payload);}
    public function resource(string $source,int $actor,array $resource,string $op,array $payload=[]):array
    {$m=$this->manifest($source,$actor);$fn=$m->participationResources();if($fn===null){throw new DomainException('허용 자료 제공자가 등록되지 않았습니다.',403);}return $fn($actor,$resource,$op,$payload);}
    public function resourceSources(int $actor):array
    {$this->actor($actor);if(!$this->catalog->isFrozen()){return [];}$out=[];foreach($this->catalog->accepted()as$id=>$entry){try{if($this->manifest($id,$actor)->participationResources()!==null){$out[]=$id;}}catch(DomainException){}}return $out;}
}
