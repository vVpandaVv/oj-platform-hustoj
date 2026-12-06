<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteDefinition,RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Groups\Application\{GroupService,GroupWorkspaceAssessments};
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\{GroupHtml,WorkspaceAssessmentView};
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\GroupReportPageHandler;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Route\GroupPageHandler;
use CodingPanda\OjPlatform\Modules\JudgeDb\Application\JudgeResultCatalog;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\{PerformanceModePolicy,SubmissionRejudgeControlRenderer};

require __DIR__.'/learning-spaces.php';
require __DIR__.'/group-workspace-assessments.php';
$start = $count;
$repository = new LearningGroups();
$directory = new LearningUsers();
$repository->groups[7] = LearningGroup::fromRow(['id'=>7,'owner_user_id'=>1,'name'=>'교실','visibility'=>'public','enabled'=>1]);
$repository->managers[7] = [3];
$repository->members[7] = [2=>'active',20=>'active'];
$service = new GroupService($repository,new LearningAuthorization(),$directory,new LearningProvisioner($directory),
    new LearningPasswordResetter(),new LearningSubmissions());
$flags->enabled = true;
$catalog->tools=['lab'=>'코드랩'];
$catalog->rows=[$make('self',['group_id'=>7,'student_id'=>2,'state'=>'confirmed','title'=>'내 과제']),
    $make('peer',['group_id'=>7,'student_id'=>20,'title'=>'동료만의 과제'])];
$assessments=new WorkspaceAssessmentView(new GroupWorkspaceAssessments($catalog,$service,$flags,$directory,$clock,$accounts));
$pages=new class implements PageResponder,ConsoleResponder {
    public function guest(string $title,string $content,HttpRequest $request,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
    public function authenticated(string $title,string $content,HttpRequest $request,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
    public function respond(string $title,string $content,string $currentMenu,HttpRequest $request,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
};
$html=new GroupHtml(new JudgeResultCatalog());
$public=new GroupPageHandler($pages,$accounts,$directory,$service,new class implements PerformanceModePolicy {
    public function restrictsOwnSubmissionDetails(int $userId): bool { return false; }
},new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/action'; } public function ajaxUrl(): string { return '/ajax'; }
},new class implements ActionSecurity {
    public function hiddenFields(string $key): string { return ''; } public function verify(string $key,HttpRequest $request): bool { return true; }
},$html,$assessments);
$console=new GroupReportPageHandler($pages,$accounts,$service,new class implements SubmissionRejudgeControlRenderer {
    public function render(string $returnPath): string { return ''; }
},$html,$assessments);
$visit=static function(string $route,array $query=[]) use($public,$console): HttpResponse {
    $staff=str_starts_with($route,'console.');
    $path=match($route) {
        'console.groups.gradebook'=>'/oj-console/groups/7/gradebook',
        'console.groups.submissions'=>'/oj-console/groups/7/submissions',
        'groups.index'=>'/groups', 'groups.show'=>'/groups/7',
        default=>throw new LogicException('Unknown test route: '.$route),
    };
    $match=new RouteMatch(RouteDefinition::fromArray(['name'=>$route,'owner_module'=>'groups','feature_key'=>'groups',
        'path'=>$path,'area'=>$staff ? 'console' : 'public','methods'=>['GET'],'authentication'=>'authenticated','response_type'=>'html']),['group_id'=>'7']);
    return ($staff ? $console : $public)->handle($match,new HttpRequest('GET',$path,$query));
};
$accounts->id=2;
$body=$visit('groups.show',['teacher'=>'1','student_id'=>20])->body();
$ok(str_contains($body,'내 과제')&&!str_contains($body,'동료만의 과제')&&!str_contains($body,'구현: 0/5'),'group learner page ignores role and id overrides');
$ok($visit('groups.index',['assessment_view'=>'review'])->status()===403,'learner cannot open teacher report');
$ok($visit('console.groups.submissions',['assessment_excel'=>1])->status()===403,'learner cannot fetch CSV directly');
$ok($visit('console.groups.gradebook')->status()===403 && $visit('console.groups.gradebook',['assessment_excel'=>1])->status()===403,'learner cannot open private gradebook or its export');
$accounts->id=3;
$ok(str_contains($visit('groups.index',['assessment_view'=>'review'])->body(),'동료만의 과제'),'teacher report traverses current managed groups');
$download=['assessment_excel'=>1];
$status=$visit('console.groups.submissions',$download);
$ok(str_contains($status->body(),'평가 활동 제출 현황') && !str_contains($status->body(),'Excel 미리보기')
    && !str_contains($status->body(),'구현: 0/5') && !isset($status->headers()['Content-Disposition']),
    'submission screen must never serve the teacher gradebook or CSV even if export parameter is supplied');
$ok(str_contains($visit('console.groups.gradebook')->body(),'Excel 미리보기'),'dedicated teacher gradebook includes preview');
$response=$visit('console.groups.gradebook',$download);
$ok(isset($response->headers()['Content-Disposition']) && str_contains($response->body(),'동료만의 과제')
    && $response->headers()['Cache-Control']==='private, no-store','authorized private CSV response');
$repository->members[7][20]='pending';
$ok(!str_contains($visit('console.groups.gradebook',$download)->body(),'동료만의 과제'),'re-read roster before download');
$catalog->tools['broken']='장애 도구';
$response=$visit('console.groups.gradebook',$download);
$ok(!isset($response->headers()['Content-Disposition'])&&str_contains($response->body(),'장애 도구'),'provider failure returns warning not partial attachment');
$repository->managers[7]=[];
$ok($visit('console.groups.gradebook',$download)->status()===403,'manager revoked after preview cannot download');
$catalog->tools=[];
$accounts->id=2;
$ok(!str_contains($visit('groups.show')->body(),'내 평가 활동'),'existing group page remains without providers');
printf("Group assessment routes: %d checks passed.\n",$count-$start);
