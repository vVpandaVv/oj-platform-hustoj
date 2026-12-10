<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Composition;

use CodingPanda\OjPlatform\Kernel\Configuration\PhpConfigLoader;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\GroupConsoleMenuAccessRule;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\GroupConsoleRouteAccessRule;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\GroupPerformanceModePolicy;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\GroupSubmissionStaffScope;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressSchoolRepository;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupAccountErasureParticipant;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupBulkMemberImportJobAccessRule;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupBulkMemberImportJobHandler;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupBulkMemberImportService;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupRepository;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupService;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupMemberNamesService;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupSubmissionAccess;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressGroupRepository;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressVisibleGroupLabelsHookHandler;
use CodingPanda\OjPlatform\Modules\Groups\Module;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\GroupBulkMembersActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\GroupLifecycleActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\GroupManagerActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\GroupMembershipActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\GroupPasswordResetActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\SaveGroupActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\SaveGroupMemberNamesActionHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\GroupManagementPageHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\GroupMemberPageHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\GroupReportPageHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\GroupHtml;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\GroupRequestFactory;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Route\GroupPageHandler;
use CodingPanda\OjPlatform\Modules\JudgeDb\Contract\JudgeResults;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobDispatcher;
use CodingPanda\OjPlatform\Modules\Jobs\Registry\JobHandlerRegistry;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupWorkspaceAssessments;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;
use CodingPanda\OjPlatform\Modules\AdminConsole\Dashboard\AssessmentTodayDashboardProvider;

final class GroupsComposition
{
    /**
     * @param DefinitionRegistry<SchemaTableDefinition> $tableSchemas
     */
    public function assemble(
        ErrorReporter $errors,
        PhpConfigLoader $loader,
        DefinitionRegistry $tableSchemas,
        ApplicationDatabase $database,
        JudgeResults $judgeResults,
        FeatureFlags $features,
        Authorization $permissions,
        AccountShellBundle $accountShell,
        SubmissionsBundle $submissions,
        JobDispatcher $jobs,
        JobHandlerRegistry $jobHandlers,
        Clock $siteClock,
        ?WorkspaceCatalog $workspace = null,
        ?\Closure $classResults = null,
        ?\CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService $workflow = null,
        array $featureAssets = [],
        ?\CodingPanda\OjPlatform\Modules\Contests\Application\ContestService $contests = null,
        ?\Closure $studentAssessmentVisibility = null
    ): GroupsBundle {
        $repository = new WordPressGroupRepository($database);
        $accountErasure = new GroupAccountErasureParticipant($database);
        $accountShell->accountErasureParticipants()->register($accountErasure);
        $service = new GroupService(
            $repository,
            $permissions,
            $accountShell->users(),
            $accountShell->learnerAccountProvisioner(),
            $accountShell->authorizedPasswordResetter(),
            $submissions->projections(),
            $siteClock,
            $accountShell->schoolScope(),
            self::schoolNames($database, $accountShell->schoolScope())
        );
        $visibleGroupLabels = new WordPressVisibleGroupLabelsHookHandler(
            $service,
            $accountShell->currentAccounts(),
            $loader->load('groups-hooks')
        );
        $workflowRows = $workflow === null ? null : new \CodingPanda\OjPlatform\Kernel\Integration\Learning\WorkflowAssessmentRows($database,$workflow,$service);
        $assessmentSources = $workspace === null ? new class implements \CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentSourceReader {
            public function group(int $actor,int $group,array $selection):array { throw new \DomainException('평가 자료 연결을 확인할 수 없습니다.'); }
        } : new \CodingPanda\OjPlatform\Modules\Groups\Infrastructure\Assessment\WorkspaceAssessmentSourceReader(
            $workspace,$service,$accountShell->currentAccounts(),$features,$classResults,$workflowRows === null ? null : $workflowRows->query(...),
            null,$studentAssessmentVisibility);
        $assessmentLedger = new \CodingPanda\OjPlatform\Modules\Groups\Application\AssessmentLedger(
            $database,$service,$accountShell->currentAccounts(),$accountShell->users(),$siteClock);
        $manualAssessments = new \CodingPanda\OjPlatform\Modules\Groups\Application\ManualAssessmentService($assessmentLedger,$assessmentSources);
        $integratedReports = new \CodingPanda\OjPlatform\Modules\Groups\Application\IntegratedReportService($assessmentLedger,$assessmentSources,$manualAssessments);
        $nativeSources = ['core-manual'=>['label'=>'수기·외부 평가', 'query'=>$manualAssessments->groupRows(...)]];
        if ($contests !== null && $workflowRows !== null) {
            $contestRows = new \CodingPanda\OjPlatform\Kernel\Integration\Learning\ContestGradebookRows($contests, $workflowRows);
            $nativeSources['core-contests'] = ['label'=>'그룹 대회 평가', 'feature'=>'contests', 'query'=>$contestRows->query(...)];
        }
        $feed = $workspace === null ? null : new GroupWorkspaceAssessments($workspace, $service, $features, $accountShell->users(), $siteClock, $accountShell->currentAccounts(), $classResults, $nativeSources);
        $gradebookLayout = $feed === null ? null : new \CodingPanda\OjPlatform\Modules\Groups\Application\GradebookLayoutService($assessmentLedger, $feed);
        $assessmentPages = new \CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\AssessmentWorkspacePageHandler(
            $assessmentLedger,$manualAssessments,$integratedReports,$accountShell->currentAccounts(),$accountShell->consolePages(),$accountShell->publicPages(),
            $accountShell->actionUrls(),$accountShell->actionSecurity(),
            $featureAssets['css']??'/resources/features/group-assessment/workspace.css',
            $featureAssets['js']??'/resources/features/group-assessment/workspace.js',
            $featureAssets['pdf']??'/resources/features/assessment-workflow/report-pdf.js');
        foreach (['console.assessments.manual.index','console.assessments.manual.edit','console.assessments.reports.index',
            'console.assessments.reports.show','assessment_reports.student'] as $assessmentRoute) {
            $accountShell->routeHandlers()->register($assessmentRoute,$assessmentPages);
        }
        $accountShell->actionHandlers()->register('oj_group_assessment',new \CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\AssessmentWorkspaceAction(
            $manualAssessments,$integratedReports,$accountShell->actionGuard(),$errors,$gradebookLayout));
        $bulkImports = new GroupBulkMemberImportService(
            $service,
            $accountShell->users(),
            $jobs
        );
        $memberNames = new GroupMemberNamesService(
            $service,
            $accountShell->users(),
            $accountShell->managedUserNames(),
            $permissions,
            $errors
        );
        $bulkImportHandler = new GroupBulkMemberImportJobHandler($service);
        $bulkImportAccess = new GroupBulkMemberImportJobAccessRule($service);
        $jobHandlers->register($bulkImportHandler);
        $html = new GroupHtml($judgeResults, features: $features);
        $requests = new GroupRequestFactory();
        $routes = $accountShell->routeHandlers();
        $assessmentView = null;
        if ($feed !== null) {
            $assessmentView = new WorkspaceAssessmentView($feed, $gradebookLayout, $accountShell->actionUrls(), $accountShell->actionSecurity());
            $accountShell->dashboardBlocks()->register(new AssessmentTodayDashboardProvider($feed));
        }

        $public = new GroupPageHandler(
            $accountShell->publicPages(),
            $accountShell->currentAccounts(),
            $accountShell->users(),
            $service,
            $submissions->performanceModePolicy(),
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $html,
            $assessmentView
        );
        foreach ([
            'groups.index',
            'groups.show',
            'groups.members',
            'groups.submissions',
            'groups.ranking',
        ] as $routeName) {
            $routes->register($routeName, $public);
        }

        $management = new GroupManagementPageHandler(
            $accountShell->consolePages(),
            $accountShell->currentAccounts(),
            $service,
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $html
        );
        foreach ([
            'console.groups.index',
            'console.groups.new',
            'console.groups.edit',
            'console.groups.delete',
            'console.groups.deleted',
        ] as $routeName) {
            $routes->register($routeName, $management);
        }
        $members = new GroupMemberPageHandler(
            $accountShell->consolePages(),
            $accountShell->currentAccounts(),
            $accountShell->users(),
            $service,
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $html,
            $memberNames
        );
        foreach ([
            'console.groups.members',
            'console.groups.approvals',
            'console.groups.managers',
            'console.groups.bulk_members',
        ] as $routeName) {
            $routes->register($routeName, $members);
        }
        $reports = new GroupReportPageHandler(
            $accountShell->consolePages(),
            $accountShell->currentAccounts(),
            $service,
            $submissions->rejudgeControls(),
            $html,
            $assessmentView
        );
        foreach ([
            'console.groups.submissions',
            'console.groups.gradebook',
            'console.groups.ranking',
            'console.groups.deleted_submissions',
        ] as $routeName) {
            $routes->register($routeName, $reports);
        }

        $actions = $accountShell->actionHandlers();
        $actions->register('oj_group_save', new SaveGroupActionHandler(
            $service,
            $requests,
            $accountShell->actionGuard(),
            $accountShell->actionResponder(),
            $errors
        ));
        foreach ([
            ['oj_group_join', 'join', true],
            ['oj_group_cancel_request', 'cancel', true],
            ['oj_group_leave', 'leave', true],
            ['oj_group_add_member', 'add', false],
            ['oj_group_approve_membership', 'approve', false],
            ['oj_group_reject_membership', 'reject', false],
            ['oj_group_remove_membership', 'remove', false],
            ['oj_group_public_approve_membership', 'approve', true],
            ['oj_group_public_reject_membership', 'reject', true],
            ['oj_group_public_remove_membership', 'remove', true],
        ] as [$action, $operation, $publicRedirect]) {
            $actions->register(
                $action,
                new GroupMembershipActionHandler(
                    $action,
                    $operation,
                    $publicRedirect,
                    $service,
                    $accountShell->actionGuard(),
                    $accountShell->actionResponder(),
                    $errors
                )
            );
        }
        foreach ([
            ['oj_group_grant_manager', true],
            ['oj_group_revoke_manager', false],
        ] as [$action, $enabled]) {
            $actions->register(
                $action,
                new GroupManagerActionHandler(
                    $action,
                    $enabled,
                    $service,
                    $accountShell->actionGuard(),
                    $accountShell->actionResponder(),
                    $errors
                )
            );
        }
        foreach ([
            ['oj_group_archive', true],
            ['oj_group_restore', false],
        ] as [$action, $archived]) {
            $actions->register(
                $action,
                new GroupLifecycleActionHandler(
                    $action,
                    $archived,
                    $service,
                    $accountShell->actionGuard(),
                    $accountShell->actionResponder(),
                    $errors
                )
            );
        }
        $actions->register(
            'oj_group_bulk_members',
            new GroupBulkMembersActionHandler(
                $bulkImports,
                $accountShell->actionGuard(),
                $accountShell->actionResponder(),
                $errors
            )
        );
        $actions->register(
            'oj_group_reset_member_password',
            new GroupPasswordResetActionHandler(
                $service,
                $accountShell->actionGuard(),
                $accountShell->consolePages(),
                $errors
            )
        );

        $actions->register(SaveGroupMemberNamesActionHandler::ACTION, new SaveGroupMemberNamesActionHandler(
            $memberNames,
            $accountShell->actionGuard(),
            $errors
        ));

        $access = new GroupPerformanceModePolicy($service, $features);
        $scope = new GroupSubmissionStaffScope($service, $features);
        $submissions->performanceModes()->register('groups', $access);
        $submissions->staffScopes()->register($scope);
        $consoleRouteRule = new GroupConsoleRouteAccessRule($service);
        $consoleMenuRule = new GroupConsoleMenuAccessRule($service);
        $accountShell->consoleRouteAccessRules()->register(
            'groups.context',
            $consoleRouteRule
        );
        $accountShell->consoleMenuAccessRules()->register(
            'groups.context',
            $consoleMenuRule
        );
        return new GroupsBundle(
            new Module($tableSchemas, $loader->load('groups-schema'), $visibleGroupLabels->connect(...)),
            [
                \CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentSourceReader::class => $assessmentSources,
                \CodingPanda\OjPlatform\Modules\Groups\Application\AssessmentLedger::class => $assessmentLedger,
                \CodingPanda\OjPlatform\Modules\Groups\Application\ManualAssessmentService::class => $manualAssessments,
                \CodingPanda\OjPlatform\Modules\Groups\Application\IntegratedReportService::class => $integratedReports,
                GroupRepository::class => $repository,
                GroupAccountErasureParticipant::class => $accountErasure,
                GroupBulkMemberImportService::class => $bulkImports,
                GroupBulkMemberImportJobHandler::class => $bulkImportHandler,
                GroupBulkMemberImportJobAccessRule::class => $bulkImportAccess,
                GroupService::class => $service,
                WordPressVisibleGroupLabelsHookHandler::class => $visibleGroupLabels,
                GroupMemberNamesService::class => $memberNames,
                GroupSubmissionAccess::class => $service,
                GroupHtml::class => $html,
                GroupRequestFactory::class => $requests,
                GroupPerformanceModePolicy::class => $access,
                GroupSubmissionStaffScope::class => $scope,
                GroupConsoleRouteAccessRule::class => $consoleRouteRule,
                GroupConsoleMenuAccessRule::class => $consoleMenuRule,
            ]
        );
    }

    /**
     * D-013: school names for the "학교" choice on the create form, read once
     * per request and only when someone belongs to several schools.
     *
     * @return \Closure(): array<int, string> school key => name
     */
    private static function schoolNames(ApplicationDatabase $database, SchoolScope $schools): \Closure
    {
        $names = null;

        return static function () use (&$names, $database, $schools): array {
            if ($names === null) {
                $names = [SchoolScope::DEFAULT_SCHOOL => School::DEFAULT_NAME];
                foreach ((new WordPressSchoolRepository($database))->all() as $school) {
                    $names[$schools->keyOf($school->id())] = $school->name();
                }
            }

            return $names;
        };
    }
}
