<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Composition;
use CodingPanda\OjPlatform\Kernel\Addon\{AcceptedAddonCatalog,AssessmentParticipationSources};
use CodingPanda\OjPlatform\Kernel\Configuration\PhpConfigLoader;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\SqlParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Module;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;

final class AssessmentParticipationComposition
{
    public function assemble(PhpConfigLoader $loader,DefinitionRegistry $schemas,ApplicationDatabase $database,AcceptedAddonCatalog $addons,AccountShellBundle $accounts,Authorization $permissions,FeatureFlags $features,array $assets):array
    {
        $native=new AssessmentParticipationSources($addons,$accounts->currentAccounts(),$permissions,$features,$accounts->users(),$accounts->profiles());
        $sources=new SourceRegistry($native->load(...),$native->resource(...),$native->resourceSources(...));
        $repository=new SqlParticipationRepository($database);$service=new ParticipationService($repository,$sources,null,$native->actor(...),$native->aiActor(...));
        $accounts->accountErasureParticipants()->register(new \CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\ParticipationAccountErasure($database));
        $runtime=new AssessmentParticipationRuntime($service,$accounts->currentAccounts(),$assets);
        $runtime->attachPageRenderer($accounts->documents()->render(...));
        $accounts->documents()->attachParticipationBootstrap($runtime->bootstrap(...));
        $accounts->webRuntime()->attachParticipationGuard($runtime->request(...));
        $accounts->actionGuard()->attachParticipationGuard($runtime->request(...));
        return ['module'=>new Module($schemas,$loader->load('assessment-participation-schema')),'sources'=>$sources,'service'=>$service,'repository'=>$repository,'runtime'=>$runtime,'assets'=>$assets];
    }
}
