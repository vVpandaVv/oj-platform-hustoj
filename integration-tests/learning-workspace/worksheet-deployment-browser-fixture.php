<?php
/** Isolated command/response bridge for the Chromium runner. No WordPress site or AI connection. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
use OJAI\Dashboard\Submission\Assignment\Application\{Create_Assignment,Read_Assignments};
use OJAI\Dashboard\Submission\Assignment\Domain\Assignment_Roster_Snapshot;
use OJAI\Dashboard\Submission\Assignment\Infrastructure\WordPress_Assignment_Repository;
use OJAI\Dashboard\Submission\Assignment\Presentation\Assignment_Rest_Controller;
use OJAI\Dashboard\Submission\Teacher\Application\{Control_Teacher_Submission,Read_Teacher_Submissions};
use OJAI\Dashboard\Submission\Teacher\Infrastructure\WordPress_Teacher_Submission_Query;
use OJAI\Dashboard\Submission\Teacher\Presentation\Teacher_Submission_Rest_Controller;
use OJAI\Dashboard\Worksheet\Authoring\Infrastructure\Signed_Cursor_Codec;

$tests=dirname(__DIR__,2).'/oj-ai-dashboard/tests/Contract/';
$official=($argv[1]??'')==='official';
ob_start();
if ($official) {
    require $tests.'submission-studio-rest.php';
    $teacher=$controller;
} else {
    require $tests.'assignment-late-joiners-rest.php';
    $db=new Late_Joiner_Database();
    $wid='01K00000000000000000000001';
    $db->insert('oj_ai_worksheets',['id'=>1,'public_id'=>$wid,'state'=>'active','latest_publication_public_id'=>$publication_id]);
    $db->insert('oj_ai_worksheet_publications',$publication);
    $learners=array_map(static fn($i)=>['learner_user_id'=>$i,'membership_revision'=>'member-'.$i],range(101,140));
    $scope=new Assignment_Roster_Snapshot('group','west','r1','roster-1',$learners);
    $cursor=new Signed_Cursor_Codec($canonical,bin2hex(random_bytes(32)));
    $repo=new WordPress_Assignment_Repository($db,$canonical,$cursor);
    $create=new Create_Assignment($repo,new G3_Roster_Port($scope),new G3_Display_Port(),$ids,$canonical);
    $assign=new Assignment_Rest_Controller($handoff,new Read_Assignments($repo),$create,$canonical,$envelopes,$correlations);
    $reader=new Read_Teacher_Submissions(new WordPress_Teacher_Submission_Query($db,$canonical,$cursor));
    $teacher=new Teacher_Submission_Rest_Controller($handoff,$reader,(new ReflectionClass(Control_Teacher_Submission::class))->newInstanceWithoutConstructor(),$canonical,$envelopes,$correlations);
}
ob_end_clean();
$GLOBALS['oj_ai_rest_actor']=42;
while (($line=fgets(STDIN))!==false) {
    try {
        $m=json_decode($line,true,512,JSON_THROW_ON_ERROR);
        $route=$m['path'];$parts=explode('/',trim($route,'/'));
        $r=new class($m,$parts) {
            public function __construct(private array $m, private array $parts) {}
            public function get_url_params():array {return count($this->parts)>1?[($this->parts[0]==='submissions'?'submission_id':'assignment_id')=>$this->parts[1]]:[];}
            public function get_query_params():array {return $this->m['query'];}
            public function get_json_params():array {return $this->m['body']??[];}
            public function get_header(string $name):string {return $this->m['headers'][strtolower($name)]??'';}
            public function get_method():string {return $this->m['method'];}
        };
        if ($route==='/init') {
            $data=$official?['id'=>$tsq_assignment_id,'publication'=>$tsq_publication_id,'hash'=>$tsq_publication_hash,'submission'=>$tsq_official_submission]:['worksheet'=>$wid,'publication'=>$publication_id,'hash'=>$publication_hash];$status=200;
        } elseif (!$official && $route==='/verify') {
            $data=['assignments'=>$db->get_var('SELECT COUNT(*) FROM oj_ai_assignments'),'targets'=>$db->get_var('SELECT COUNT(*) FROM oj_ai_assignment_targets'),'id'=>$db->get_var('SELECT public_id FROM oj_ai_assignments')];$status=200;
        } else {
            if (!$official && $route==='/assignments') {
                $post=$r->get_method()==='POST';$c=$assign;$check=$post?'permissions_create':'permissions_list';$action=$post?'create':'index';
            } elseif (count($parts)===3 && $parts[0]==='assignments' && $parts[2]==='submissions') {
                $c=$teacher;$check='permissions_index';$action='index';
            } elseif ($official && count($parts)===2 && $parts[0]==='submissions') {
                $c=$teacher;$check='permissions_show';$action='show';
            } else {throw new RuntimeException('Route not allowed: '.$route);}
            $ok=$c->$check($r);$res=$ok===true?$c->$action($r):$ok;
            if ($res instanceof WP_Error) {$status=$res->get_error_data()['status'];$data=['error'=>'denied','status'=>$status];}
            else {$status=$res->get_status();$data=$res->get_data();}
        }
        echo json_encode(['status'=>$status,'body'=>$data],JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable $e) {echo json_encode(['status'=>500,'body'=>['error'=>$e->getMessage()]])."\n";}
}
