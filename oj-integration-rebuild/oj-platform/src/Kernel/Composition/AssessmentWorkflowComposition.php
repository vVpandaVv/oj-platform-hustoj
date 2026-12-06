<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Composition;

use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AssessmentWorkflowSources;
use CodingPanda\OjPlatform\Kernel\Configuration\PhpConfigLoader;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\SourceRegistry;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Module;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation\Action\WorkflowActionHandler;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation\WorkflowPageHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteUrlProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRouter;
use CodingPanda\OjPlatform\Shared\Ai\AssessmentAiExecutor;

final class AssessmentWorkflowComposition
{
    public function assemble(PhpConfigLoader $loader, DefinitionRegistry $schemas, ApplicationDatabase $database,
        AcceptedAddonCatalog $addons, AccountShellBundle $accounts, Authorization $permissions,
        FeatureFlags $features, AiTaskRouter $ai, ErrorReporter $errors, RouteUrlProvider $urls, array $featureAssets=[]): array
    {
        $loaders=new AssessmentWorkflowSources($addons,$accounts->currentAccounts(),$permissions,$features);
        $sources=new SourceRegistry($loaders->load(...));
        $repository=new WordPressWorkflowRepository($database);
        $executor=new AssessmentAiExecutor($ai);
        $service=new WorkflowService($repository,$sources,$executor);
        $accounts->actionHandlers()->register(WorkflowActionHandler::NAME,
            new WorkflowActionHandler($service,$accounts->actionGuard(),$features,$errors,$accounts->currentAccounts()));
        $pages=new WorkflowPageHandler($service,$accounts->currentAccounts(),$accounts->consolePages(),$accounts->publicPages(),
            $accounts->actionUrls(),$accounts->actionSecurity(),$urls,
            $featureAssets['css']??'/resources/features/assessment-workflow/workspace.css',
            $featureAssets['js']??'/resources/features/assessment-workflow/workspace.js',
            $featureAssets['pdf']??'/resources/features/assessment-workflow/report-pdf.js');
        $accounts->routeHandlers()->register('console.assessment_workflow.workbench',$pages);
        $accounts->routeHandlers()->register('assessment_workflow.result',$pages);
        return ['module'=>new Module($schemas,$loader->load('assessment-workflow-schema')), 'sources'=>$sources,
            'service'=>$service,'repository'=>$repository,'executor'=>$executor];
    }
}
