<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteDefinition,RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassReportPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassHtml;
use CodingPanda\OjPlatform\Modules\JudgeDb\Contract\{JudgeResult,JudgeResults};
use CodingPanda\OjPlatform\Modules\Problems\Application\{QuizGrader,QuizService};
use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemId,QuizDefinition,QuizQuestion,QuizResultPolicy};
use CodingPanda\OjPlatform\Modules\Problems\Presentation\{ProblemHtml,QuizHtml};
use CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizAdminStatisticsPageHandler;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionRejudgeControlRenderer;

require __DIR__.'/class-problem-assessment.php';
$classFixtures = [$classes,$assessment,$students,$source];
require dirname(__DIR__).'/Unit/quizzes.php';
[$classes,$assessment,$students,$classSource] = $classFixtures;

if (!function_exists('plugins_url')) { function plugins_url(string $path, string $file): string { return '/'.$path; } }
if (!function_exists('apply_filters')) { function apply_filters(string $hook, mixed $value): mixed { return $value; } }
if (!defined('OJ_PLATFORM_FILE')) { define('OJ_PLATFORM_FILE', dirname(__DIR__,2).'/oj-platform.php'); }
if (!defined('OJ_PLATFORM_VERSION')) { define('OJ_PLATFORM_VERSION', 'test'); }
$pages = new class implements ConsoleResponder {
    public function respond(string $title,string $content,string $currentMenu,HttpRequest $request,int $status=200): HttpResponse
    { return HttpResponse::html($content,$status); }
};
$accounts = new class implements CurrentAccountProvider {
    public int $actor = 10;
    public function current(): CurrentAccount { return new CurrentAccount(new UserIdentity($this->actor,'teacher','','교사'),null); }
};
$urls = new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/save'; }
    public function ajaxUrl(): string { return '/ajax'; }
};
$security = new class implements ActionSecurity {
    public function hiddenFields(string $actionKey): string { return ''; }
    public function verify(string $actionKey,HttpRequest $request): bool { return true; }
};
$results = new class implements JudgeResults {
    public function find(int $code): JudgeResult { throw new LogicException('No result lookup expected.'); }
    public function all(): array { return []; }
};
$controls = new class implements SubmissionRejudgeControlRenderer { public function render(string $returnPath): string { return ''; } };
$route = static fn(string $key,array $parameters): RouteMatch => new RouteMatch(RouteDefinition::fromArray([
    'name'=>$key,'owner_module'=>'classes','feature_key'=>'classes','path'=>'/report','area'=>'console','methods'=>['GET'],
    'authentication'=>'authenticated','response_type'=>'html',
]),$parameters);
$classCalls = [];
$classSnapshots = array_map(static fn(array $row): string=>$row['workSnapshot'], $assessment->teacher(10,1,receipts:true)['rows']);
$classSnapshotText = implode(',',array_map(static fn(int $id): string=>$id.':'.$classSnapshots[$id],[30,60]));
$classHandler = new ClassReportPageHandler($pages,$accounts,$classes,$urls,$security,$controls,new ClassHtml($results),null,$assessment,
    static function(int $actor,string $login,int $classId,int $sid,array $receipt) use (&$classCalls): ?string {
        $classCalls[] = compact('actor','login','classId','sid','receipt');
        return $sid === 105 ? '0' : null;
    });
$classRequest = static fn(array $query): HttpRequest => new HttpRequest('GET','/report',$query+['snapshots'=>$classSnapshotText]);
$classRoute = $route('console.classes.progress',['class_id'=>'1']);
foreach (['0','false'] as $off) {
    $response = $classHandler->handle($classRoute,$classRequest(['student_work'=>$off,'assessment'=>'grading']));
    quizSame(200,$response->status(),'Default/off report request succeeds without a source read.');
    quizSame([],$classCalls,'Default/off report request never obtains originals.');
}
$response = $classHandler->handle($classRoute,$classRequest(['assessment'=>'report','student_work'=>'1','students'=>'30,60']));
quizSame(200,$response->status(),'The managed class originals endpoint succeeds.');
quizSame('private, no-store',$response->headers()['Cache-Control'],'Originals are not cacheable.');
$classWork = json_decode($response->body(),true,512,JSON_THROW_ON_ERROR)['work'];
quizSame([30,60],array_keys($classWork),'Class work remains mapped to each requested student.');
quizAssert((bool)$classCalls,'Opt-in reaches the existing source callback.');
foreach ($classCalls as $call) { quizSame(10,$call['actor'],'Original actor identity is preserved.'); quizSame(1,$call['classId'],'Original class context is preserved.'); }
$classCalls = [];
foreach ([['students'=>'30,999'],['students'=>'0'],['students'=>'30,30'],['students'=>'30','assessment'=>'grading']] as $extra) {
    $r = $classHandler->handle($classRoute,$classRequest($extra+['assessment'=>'report','student_work'=>'1']));
    quizAssert(in_array($r->status(),[400,403],true),'Malformed or foreign student print requests are denied.');
}
$accounts->actor = 30;
quizSame(403,$classHandler->handle($classRoute,$classRequest(['assessment'=>'report','student_work'=>'1','students'=>'30']))->status(),'Learners cannot request the teacher appendix.');
quizSame([],$classCalls,'Denied endpoint requests cannot obtain originals.');

$printRepo = new MemoryQuizRepository();
$printQuiz = new QuizService($printRepo,$catalog,$quizAccess,new QuizGrader());
$short = static fn(string $key,string $title,int $order): QuizQuestion => new QuizQuestion(0,$key,$title,'질문','short_answer','TEACHER_EXPLANATION',1,$order,true,[],['PRIVATE_MODEL']);
$choice = quizDefinition('선택 문항')->questions()[0];
$definition = new QuizDefinition('학생 응시 원문','',5,QuizResultPolicy::Full,null,true,true,true,[
    $short('10101010-1010-4010-8010-101010101010','숫자 답안',1),
    $short('20202020-2020-4020-8020-202020202020','긴 답안',2),
    $short('30303030-3030-4030-8030-303030303030','빈 답안',3),
    new QuizQuestion(0,$choice->key(),$choice->title(),$choice->body(),$choice->type(),'TEACHER_EXPLANATION',2,4,true,$choice->choices()),
]);
$printQuiz->publish(1,$problemId,$definition);
$a = $printQuiz->start(2,$problemId,str_repeat('1',64));
$revision = $printQuiz->attempt(1,$problemId,$a->id())['revision'];
$questions = $revision->definition()->questions();
$long = "<script>alert('student')</script>\n".str_repeat("line <&>\n",1200);
$a = $printQuiz->submit(2,$problemId,$a->id(),[$questions[0]->id()=>'0',$questions[1]->id()=>$long,$questions[3]->id()=>$questions[3]->choices()[1]->id()]);
$b = $printQuiz->start(4,$problemId,str_repeat('2',64));
$b = $printQuiz->submit(4,$problemId,$b->id(),[$questions[0]->id()=>'OTHER_STUDENT']);
$unfinished = $printQuiz->start(5,$problemId,str_repeat('3',64));
$accounts->actor = 1;
$quizHtml = new QuizHtml(new ProblemHtml(new \CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\WordPressProblemTopicDictionary([])));
$quizHandler = new QuizAdminStatisticsPageHandler($pages,$accounts,$students,$printQuiz,$quizHtml);
$quizRoute = $route('console.quizzes.statistics',['problem_id'=>(string)$problemId->value()]);
$query = ['assessment'=>'report-sheets','revision_id'=>(string)$revision->id(),'attempts'=>$a->id().','.$b->id().','.$unfinished->id()];
$printRepo->sourceReads = $printRepo->summaryReads = 0;
$offResponse = $quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$query));
$off = json_decode($offResponse->body(),true,512,JSON_THROW_ON_ERROR);
quizSame(2,count($off['sheets']),'Only completed learner submissions are printable.');
quizSame(0,$printRepo->sourceReads,'Default quiz printing does not read written answers or selected choices.');
quizSame(3,$printRepo->summaryReads,'Default quiz printing reads only the requested result summaries.');
quizAssert(!array_key_exists('work',$off) && !str_contains($offResponse->body(),'OTHER_STUDENT') && !str_contains($offResponse->body(),"alert('student')"),'Default quiz output contains no student originals.');
$quizSnapshotText = implode(',',array_map(static fn($attempt): string=>$attempt->id().':'.\CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizAssessmentReceipts::reportToken(
    $attempt->id(),$attempt->userId(),$attempt->revisionId(),$attempt->score(),$attempt->maxScore(),$attempt->startedAt(),$attempt->submittedAt()),[$a,$b]));
$onQuery = ['attempts'=>$a->id().','.$b->id(),'include_work'=>'1','snapshots'=>$quizSnapshotText]+$query;
$onResponse = $quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$onQuery));
$on = json_decode($onResponse->body(),true,512,JSON_THROW_ON_ERROR);
quizSame(4,$printRepo->sourceReads,'Opt-in reads and rechecks only the two selected attempt originals.');
quizSame('0',$on['work'][0]['sections'][0]['text'],'Quiz zero answer is not empty.');
quizSame($long,$on['work'][0]['sections'][1]['text'],'Quiz written answer is exact and untruncated.');
quizSame('응답 없음',$on['work'][0]['sections'][2]['text'],'Missing quiz answer is truthful.');
quizSame('B 5',$on['work'][0]['sections'][3]['text'],'Only the actually selected choice is printed, not the correct answer.');
quizSame('OTHER_STUDENT',$on['work'][1]['sections'][0]['text'],'Second student appendix uses that student\'s response.');
quizAssert(!str_contains($onResponse->body(),'PRIVATE_MODEL') && !str_contains($onResponse->body(),'TEACHER_EXPLANATION'),'Model answers and explanations never enter the appendix response.');
quizSame($a,$printQuiz->attempt(1,$problemId,$a->id())['attempt'],'Printing never mutates the submitted attempt.');
$wrong = $onQuery; $wrong['revision_id'] = (string)($revision->id()+1000);
quizSame(409,$quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$wrong))->status(),'Wrong revision cannot leak originals.');
$wrong = $onQuery; $wrong['snapshots'] = $a->id().':'.str_repeat('0',64);
quizSame(409,$quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$wrong))->status(),'A changed quiz snapshot must reload instead of mixing scores and answers.');
$printRepo->sourceReads = 0;
$printRepo->attemptReadHook = static function($attempt,int $read) use ($a) {
    if ($read < 3 || $attempt?->id() !== $a->id()) { return $attempt; }
    $items = $attempt->items();
    $item = $items[1];
    $items[1] = new \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttemptItem($item->questionId(),null,'changed during print',$item->isCorrect(),$item->pointsAwarded());
    return new \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttempt($attempt->id(),$attempt->attemptKey(),$attempt->problemId(),$attempt->revisionId(),$attempt->userId(),$attempt->status(),
        $attempt->score(),$attempt->maxScore(),$attempt->startedAt(),$attempt->submittedAt(),$items,$attempt->attemptKind(),$attempt->parentAttemptId());
};
quizSame(409,$quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$onQuery))->status(),'Quiz originals changing while loading must abort instead of mixing source snapshots.');
$printRepo->attemptReadHook = null;
$accounts->actor = 2;
quizSame(403,$quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz',$onQuery))->status(),'Learner cannot print classmates\' quiz originals.');
$accounts->actor = 1;
$quizPage = $quizHandler->handle($quizRoute,new HttpRequest('GET','/quiz'));
quizAssert(preg_match('/<input[^>]+data-report-include-work[^>]*>/', $quizPage->body(), $option) === 1 && !str_contains($option[0],'checked')
    && str_contains($quizPage->body(),'학생 작성 내용 포함') && !str_contains($quizPage->body(),'OTHER_STUDENT'),'Quiz checkbox is visible, default-off, without eager originals.');
$adapterFixture = new class($a) {
    public array $queries = [];
    public function __construct(private $attempt) {}
    public function prepare(string $sql, mixed ...$values): string { return vsprintf($sql,$values); }
    public function get_row(string $sql,string $format): array {
        $this->queries[] = $sql; $a = $this->attempt;
        return ['id'=>$a->id(),'attempt_key'=>$a->attemptKey(),'problem_id'=>$a->problemId()->value(),'quiz_revision_id'=>$a->revisionId(),
            'user_id'=>$a->userId(),'status'=>$a->status(),'score'=>$a->score(),'max_score'=>$a->maxScore(),'started_at'=>$a->startedAt(),
            'submitted_at'=>$a->submittedAt(),'attempt_kind'=>$a->attemptKind()];
    }
    public function get_results(string $sql,string $format): array {
        $this->queries[] = $sql;
        if (str_contains($sql,'FROM `quiz_attempt_item_choices`') && !str_contains($sql,'AS `answered`')) { return []; }
        $rows = [];
        foreach ($this->attempt->items() as $i=>$item) {
            $row = ['id'=>$i+1,'question_id'=>$item->questionId(),'is_correct'=>(int)$item->isCorrect(),'points_awarded'=>$item->pointsAwarded()];
            $rows[] = $row + (str_contains($sql,'AS `answered`') ? ['answered'=>(int)$item->hasAnswer()] : ['choice_id'=>$item->choiceId(),'answer_text'=>$item->answerText()]);
        }
        return $rows;
    }
};
$nativeRepo = new \CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\WordPressQuizRepository(
    new \CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\ProblemPlatformDatabase($adapterFixture));
$summaryOnly = $nativeRepo->summaryAttempt($a->id());
quizSame([true,true,false,true],array_map(static fn($item): bool=>$item->hasAnswer(),$summaryOnly->items()),'Native source-free projection preserves answer presence, including zero.');
foreach ($summaryOnly->items() as $item) { quizSame(null,$item->answerText(),'Summary query must not obtain answer text.'); quizSame(null,$item->choiceId(),'Summary query must not obtain selected choice identifiers.'); }
quizSame(2,count($adapterFixture->queries),'Source-free projection does not issue a choice-source query.');
quizAssert(!str_contains($adapterFixture->queries[1],'`question_id`, `choice_id`, `answer_text`'),'Native summary query never selects original answer fields.');
$nativeOriginal = $nativeRepo->attempt($a->id());
quizSame($long,$nativeOriginal->items()[1]->answerText(),'The unchanged student/original access path still reads exact source.');
if (in_array('--work-fixtures',$argv,true)) {
    file_put_contents($argv[array_search('--work-fixtures',$argv,true)+1],json_encode(['classHtml'=>$reportHtml,'quizHtml'=>$quizPage->body(),'attemptIds'=>[$a->id(),$b->id()],'quizOff'=>$off,'quizOn'=>$on,'long'=>$long],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
echo "Assessment report originals: class endpoint scope/default-off, quiz exact answers/zero/missing/permissions and no grade changes passed.\n";
