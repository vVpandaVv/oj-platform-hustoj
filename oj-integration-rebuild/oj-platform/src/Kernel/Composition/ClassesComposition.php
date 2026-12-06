<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Composition;

use CodingPanda\OjPlatform\Kernel\Configuration\PhpConfigLoader;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\ClassConsoleMenuAccessRule;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\ClassConsoleRouteAccessRule;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\ClassProblemContextAccessProvider;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\ClassSubmissionContextProvider;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\ClassSubmissionStaffScope;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Kernel\WordPress\WordPressTrackingLogger;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressSchoolRepository;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassAccountErasureParticipant;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassRepository;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassStaffPolicy;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Contract\ClassSubmissionAccess;
use CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassRepository;
use CodingPanda\OjPlatform\Modules\Classes\Module;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\ClassLifecycleActionHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\ClassMembershipActionHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\ExportClassProgressActionHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\SaveClassActionHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassHtml;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassRequestFactory;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassManagementPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassMemberPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassReportPageHandler as ConsoleClassReportPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Route\ClassCatalogPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Route\ClassReportPageHandler;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition;
use CodingPanda\OjPlatform\Shared\Selection\ChoiceProvider;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;
use CodingPanda\OjPlatform\Ui\Icon\IconRenderer;

final class ClassesComposition
{
    /**
     * @param DefinitionRegistry<SchemaTableDefinition> $tableSchemas
     */
    public function assemble(
        ErrorReporter $errors,
        PhpConfigLoader $loader,
        DefinitionRegistry $tableSchemas,
        ApplicationDatabase $database,
        Authorization $permissions,
        AccountShellBundle $accountShell,
        ProblemsBundle $problems,
        SubmissionsBundle $submissions,
        ChoiceProvider $groupChoices,
        Clock $storageClock,
        Clock $siteClock,
        \CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags $features,
        ?\CodingPanda\OjPlatform\Modules\PublicUi\Contract\NativeLearningCatalog $nativeLearning = null,
        ?WorkspaceCatalog $workspace = null,
        ?\Closure $workflowRead = null,
        array $workflowAssets = []
    ): ClassesBundle {
        $repository = new WordPressClassRepository($database, $storageClock);
        $accountErasure = new ClassAccountErasureParticipant($database);
        $accountShell->accountErasureParticipants()->register($accountErasure);
        $staff = new ClassStaffPolicy($repository, $permissions, $accountShell->schoolScope());
        $service = new ClassService(
            $repository,
            $staff,
            $accountShell->users(),
            $problems->submissionProblems(),
            $submissions->projections(),
            $groupChoices,
            $siteClock,
            new \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassProblemChangePublisher($errors),
            self::schoolNames($database, $accountShell->schoolScope())
        );
        $problems->contextAccess()->register(
            new ClassProblemContextAccessProvider($service)
        );
        $html = new ClassHtml(
            $problems->judgeResults(),
            icons: new IconRenderer($accountShell->uiAssets()),
            features: $features
        );
        $assessment = new \CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment(
            $database, $service, $repository, $submissions->projections(), $accountShell->users(), $siteClock
        );
        $teacherAssessment=new \CodingPanda\OjPlatform\Modules\Classes\Application\ClassTeacherAssessment(
            $database,$service,$assessment,$accountShell->currentAccounts(),$siteClock);

        if (function_exists('add_filter') && $database instanceof \CodingPanda\OjPlatform\Modules\PlatformDb\Infrastructure\WordPress\WordPressApplicationDatabase) {
            $sharing = new \CodingPanda\OjPlatform\Modules\Classes\Application\ClassAssessmentShare($service,$assessment,$database->withinAssessmentImport(...));
            add_filter('oj_assessment_share_providers_v2', $sharing->providers(...));
        }
        $requests = new ClassRequestFactory($accountShell->users());

        $classWorkspace = new ClassWorkspace($service, $repository, $workspace, (new WordPressTrackingLogger())->logException(...));
        $classesPagination = new PaginationView();
        $catalog = new ClassCatalogPageHandler(
            $accountShell->publicPages(),
            $accountShell->currentAccounts(),
            $service,
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $html,
            $classesPagination,
            $nativeLearning,
            $submissions->performanceModePolicy(),
            $classWorkspace
        );
        $routes = $accountShell->routeHandlers();
        $routes->register('classes.index', $catalog);
        $routes->register('classes.show', $catalog);
        $report = new ClassReportPageHandler(
            $accountShell->publicPages(),
            $accountShell->currentAccounts(),
            $service,
            $submissions->performanceModePolicy(),
            $html,
            $nativeLearning,
            $assessment
        );
        $routes->register('classes.submissions', $report);
        $routes->register('classes.progress', $report);

        $management = new ClassManagementPageHandler(
            $accountShell->consolePages(),
            $accountShell->currentAccounts(),
            $service,
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $html,
            $groupChoices,
            $classesPagination,
            $nativeLearning,
            $classWorkspace,
            \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassBlockAssets::url(...),
            static function (array $managedPageIds) use ($database): array {
                $counts = array_fill_keys($managedPageIds,0);
                foreach ($database->rows('SELECT class_id, COUNT(*) AS people FROM class_assessment_results WHERE class_id IN ('
                    .implode(',',array_fill(0,count($managedPageIds),'%d')).') GROUP BY class_id',$managedPageIds) as $row) {
                    $counts[(int)$row['class_id']] = (int)$row['people'];
                }
                return $counts;
            }
        );
        foreach ([
            'console.classes.index',
            'console.classes.new',
            'console.classes.edit',
            'console.classes.delete',
            'console.classes.deleted',
        ] as $routeName) {
            $routes->register($routeName, $management);
        }
        $routes->register(
            'console.classes.participants',
            new ClassMemberPageHandler(
                $accountShell->consolePages(),
                $accountShell->currentAccounts(),
                $accountShell->users(),
                $service,
                $accountShell->actionUrls(),
                $accountShell->actionSecurity(),
                $html
            )
        );
        $consoleReport = new ConsoleClassReportPageHandler(
            $accountShell->consolePages(),
            $accountShell->currentAccounts(),
            $service,
            $accountShell->actionUrls(),
            $accountShell->actionSecurity(),
            $submissions->rejudgeControls(),
            $html,
            $nativeLearning,
            $assessment,
            static function (int $actor, string $login, int $classId, int $sid, array $receipt) use ($submissions): ?string {
                $view = $submissions->queries()->view($actor,$login,new \CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionId($sid));
                if (!$view || !$view->detail()) { return null; }
                $summary = $view->summary();
                if (!$summary->isValid() || $summary->classId() !== $classId || $summary->contestId() !== 0
                    || $summary->userLogin() !== $receipt['login'] || $summary->problemId() !== $receipt['problem']
                    || $summary->submittedAt() !== $receipt['at']) { return null; }
                return $submissions->storedSourceDecoders()->view($view->detail()->userSource())->displaySource();
            },
            $workflowRead === null ? null : static function(int $actor,array $context) use ($workflowRead,$features):array {
                if (!$features->isEnabled('assessment_workflow')) { throw new \DomainException('공통 평가 문서 기능이 비활성화되어 있습니다. 기존 수기 기록은 아래에서 확인할 수 있습니다.'); }
                return $workflowRead($actor,$context);
            },
            $workflowAssets
        );
        foreach ([
            'console.classes.submissions',
            'console.classes.progress',
            'console.classes.deleted_submissions',
            'console.classes.deleted_progress',
        ] as $routeName) {
            $routes->register($routeName, $consoleReport);
        }

        $actions = $accountShell->actionHandlers();
        $actions->register('oj_class_problem_assessment', new \CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\ClassAssessmentAction(
            $assessment, $accountShell->actionGuard(), $accountShell->actionResponder(), $errors, $teacherAssessment
        ));
        $actions->register('oj_class_save', new SaveClassActionHandler(
            $service,
            $requests,
            $accountShell->actionGuard(),
            $accountShell->actionResponder(),
            $errors,
            $classWorkspace
        ));
        $actions->register(
            'oj_class_membership_command',
            new ClassMembershipActionHandler(
                $service,
                $accountShell->actionGuard(),
                $accountShell->actionResponder(),
                $errors
            )
        );
        $actions->register(
            'oj_class_lifecycle_command',
            new ClassLifecycleActionHandler(
                $service,
                $accountShell->actionGuard(),
                $accountShell->actionResponder(),
                $errors
            )
        );
        $actions->register(
            'oj_class_export_progress',
            new ExportClassProgressActionHandler(
                $service,
                $accountShell->actionGuard(),
                $accountShell->actionResponder(),
                $errors
            )
        );

        $submissions->contexts()->register(
            new ClassSubmissionContextProvider($service)
        );
        $submissions->staffScopes()->register(
            new ClassSubmissionStaffScope($service)
        );
        $consoleRouteRule = new ClassConsoleRouteAccessRule($service);
        $consoleMenuRule = new ClassConsoleMenuAccessRule($service);
        $accountShell->consoleRouteAccessRules()->register(
            'classes.context',
            $consoleRouteRule
        );
        $accountShell->consoleMenuAccessRules()->register(
            'classes.context',
            $consoleMenuRule
        );
        return new ClassesBundle(
            new Module($tableSchemas, $loader->load('classes-schema')),
            [
                ClassRepository::class => $repository,
                ClassAccountErasureParticipant::class => $accountErasure,
                ClassService::class => $service,
                \CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment::class => $assessment,
                \CodingPanda\OjPlatform\Modules\Classes\Application\ClassTeacherAssessment::class => $teacherAssessment,
                ClassWorkspace::class => $classWorkspace,
                ClassStaffPolicy::class => $staff,
                ClassSubmissionAccess::class => $service,
                ClassHtml::class => $html,
                ClassRequestFactory::class => $requests,
                ClassConsoleRouteAccessRule::class => $consoleRouteRule,
                ClassConsoleMenuAccessRule::class => $consoleMenuRule,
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
