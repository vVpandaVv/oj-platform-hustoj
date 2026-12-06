<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Problems\Application\{CodeCompletionTemplatePolicy,ProblemAccessPolicy,ProblemBookService,ProblemCatalogService,ProblemContextAccessRegistry,ProblemXmlMaterializer,QuizAccessPolicy,QuizGrader};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Filesystem\{ProblemDataWorkspace,RootOnlyProblemFileManager};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\{ProblemAssessmentShare,ProblemPlatformDatabase};
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemBookVisibility,ProblemId,ProblemVisibility};

// Exercise the native materializer, grader and filesystem against the same repositories as their domain suites.
require dirname(__DIR__).'/Unit/problems.php';
require dirname(__DIR__).'/Unit/quizzes.php';

if (!function_exists('do_action')) {
    function do_action(string $hook,mixed ...$args): void {}
}

$permissions = new class implements Authorization {
    public function can(int $userId,string $capability,?PermissionContext $context=null):bool { return $userId === 101; }
    public function canAny(int $userId,array $capabilities):bool { return $userId === 101; }
    public function isSuperAdmin(int $userId):bool { return false; }
};
$root = sys_get_temp_dir().'/oj-assessment-share-'.bin2hex(random_bytes(10));
mkdir($root);
try {
    $workspace = new ProblemDataWorkspace(new FixedProblemDataRoot($root));
    $files = new RootOnlyProblemFileManager($workspace);
    $gateway = new MemoryProblemGateway();
    $meta = new MemoryMetadata();
    $links = new MemoryTopicLinks();
    $owners = new MemoryAssignments();
    $quizzes = new MemoryQuizRepository();
    $books = new MemoryProblemBookRepository();
    $access = new ProblemAccessPolicy($permissions,$owners,new MemoryProblemAiAvailability([]),new ProblemContextAccessRegistry());
    $bookService = new ProblemBookService($books,new ProblemCatalogService($gateway,$meta,$owners,$access,$permissions),$permissions);
    $share = new ProblemAssessmentShare($permissions,$access,new QuizAccessPolicy($permissions,$access),
        new ProblemXmlMaterializer($gateway,$meta,$links,new MemoryTopics(),$files,new CodeCompletionTemplatePolicy()),
        $files,$workspace,new MemoryProblemNumberChangeLock(),$gateway,static function(ProblemId $id) use ($gateway):void {
            unset($gateway->items[$id->value()]);
        }, $meta,$owners,$links,$quizzes,$books,$bookService,new ProblemPlatformDatabase(new stdClass()));
    $providers = $share->providers([]);
    $main = $gateway->createNext(problemDraft());
    $quizId = $gateway->createNext(problemDraft('두 번째 문제'));
    $quizzes->saveDraft($quizId,quizDefinition('고유한 퀴즈'),101);
    for ($i=1; $i<=21; ++$i) {
        $workspace->write($main,$i.'.in',$i."\n",null);
        $workspace->write($main,$i.'.out',((int)$i*2)."\n",null);
    }
    $book = $bookService->save(101,null,null,'평가 묶음','bundle','개념과 적용',ProblemBookVisibility::Private,0,[$quizId->value(),$main->value()]);
    $bundle = $providers['oj-problem-book']['export'](101,(string)$book->id());
    problemsSame(42,count($bundle['files']),'공개 예시를 포함한 전체 21쌍의 비공개 채점 파일');
    $saved = $providers['oj-problem-book']['import'](101,$bundle['definition'],$bundle['files']);
    $copy = $books->find((int)$saved['ref']);
    [$quizCopy,$mainCopy] = $copy->problemIds();
    problemsAssert(!$quizCopy->equals($quizId) && !$mainCopy->equals($main),'새 번호 할당');
    problemsSame("42\n",$files->readBinary($mainCopy,'21.out'),'마지막 정답 파일 보존');
    $wrongCases=[];
    for ($i=1; $i<=21; ++$i) {
        $input=(int)trim($files->readBinary($mainCopy,$i.'.in'));
        $answer=$input===21 ? 41 : $input*2;
        if ((string)$answer!==trim($files->readBinary($mainCopy,$i.'.out'))) { $wrongCases[]=$i; }
    }
    problemsSame([21],$wrongCases,'21번째 테스트에서만 틀리는 풀이');
    problemsSame(ProblemVisibility::Archived,$gateway->find($mainCopy)->visibility(),'문제는 미공개');
    problemsSame($bundle, $providers['oj-problem-book']['export'](101,(string)$copy->id()),'퀴즈 원문, 언어, 문제집 순서와 전체 채점 데이터 왕복');
    $revision = $quizzes->draft($quizCopy);
    $question = $revision->definition()->questions()[0];
    $grade = (new QuizGrader())->grade($revision,[$question->id()=>$question->correctChoice()->id()]);
    problemsSame(2.0,$grade->score(),'복원한 퀴즈 정답으로 원래 배점 부여');
    $published = $quizzes->publishDraft($quizId,quizDefinition('게시 당시 시험지'),101);
    $quizzes->saveDraft($quizId,quizDefinition('수정 중인 시험지',1,
        \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizResultPolicy::AfterEnd,'2024-01-01 00:00:00'),101);
    $exam=$providers['oj-quiz']['export'](101,'published:'.$quizId->value().':'.$published->id());
    $draft=$providers['oj-quiz']['export'](101,(string)$quizId->value());
    problemsSame('게시 당시 시험지',$exam['title'],'선택한 불변 게시본');
    problemsSame('수정 중인 시험지',$draft['title'],'현재 편집본');
    $expectedQuiz=\CodingPanda\OjPlatform\Modules\Problems\Application\SharedQuizDefinition::export($quizzes->draft($quizId)->definition());
    problemsSame($expectedQuiz,$draft['definition']['problems'][0]['quiz'],'OJ 퀴즈 파일은 실제 전체 퀴즈 정의를 포함');
    $sharedQuestion=$draft['definition']['problems'][0]['quiz']['questions'][0];
    problemsSame('2 + 2의 값은?',$sharedQuestion['body'],'퀴즈 발문 보존');
    problemsSame([['A','4',true,1,true],['B','5',false,2,true]],$sharedQuestion['choices'],'선택지 원문과 정답·순서·활성 상태 보존');
    problemsSame(2.0,$sharedQuestion['points'],'문항 배점 보존');
    problemsSame('2와 2를 더하면 4입니다.',$sharedQuestion['explanation'],'문항 해설 보존');
    $assertNoStudentRecords=static function(array $value) use (&$assertNoStudentRecords):void {
        foreach($value as$key=>$child){problemsAssert(!in_array($key,['students','submissions','attempts','responses','grades','sessions'],true),'공유 정의에 학생 원장·답안·점수 기록 미포함');if(is_array($child)){$assertNoStudentRecords($child);}}
    };
    $assertNoStudentRecords($draft['definition']);
    if(class_exists(ZipArchive::class)){
        $archive=$root.'/quiz-roundtrip.ojeval.zip';\CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::write($archive,'oj-quiz',$draft['definition'],$draft['files']);
        $decoded=\CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive::read($archive);
        problemsSame(json_decode(json_encode($draft['definition'],JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR),$decoded['definition'],'실제 OJ 평가 ZIP CRC·manifest·전체 정의 왕복');
        if(($artifact=getenv('OJ_TEST_ARTIFACT_DIR'))!==false&&$artifact!==''){if(!is_dir($artifact)){mkdir($artifact,0700,true);}copy($archive,$artifact.'/quiz-roundtrip.ojeval.zip');}
    }
    $newDraft=$providers['oj-quiz']['import'](101,$draft['definition'],$draft['files']);
    $newQuiz=$quizzes->draft(new ProblemId((int)$newDraft['ref']))->definition();
    problemsSame($expectedQuiz,\CodingPanda\OjPlatform\Modules\Problems\Application\SharedQuizDefinition::export($newQuiz),'복원 뒤 문항·선택지·정답·배점·해설 전체 동일');
    problemsSame(null,$newQuiz->resultsAvailableAt(),'새 배포까지 원래 결과 공개 시각을 보류');
    $denied = false;
    try { $providers['oj-problem']['export'](202,(string)$main->value()); } catch (DomainException) { $denied=true; }
    problemsAssert($denied,'권한이 없는 비공개 채점 데이터 내보내기 거부');
    $missing = $bundle['files'];
    unset($missing['problems/1/cases/21.out']);
    $rejected = false;
    try { $providers['oj-problem-book']['import'](101,$bundle['definition'],$missing); } catch (DomainException) { $rejected=true; }
    problemsAssert($rejected,'필수 정답 파일이 누락된 묶음 거부');
    echo "Native assessment sharing: 21 test pairs, ordered problems, private export and quiz grading passed.\n";
} finally {
    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iter as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
    rmdir($root);
}
