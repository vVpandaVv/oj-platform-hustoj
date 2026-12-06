<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Route\ClassCatalogPageHandler;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\PerformanceModePolicy;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;

require dirname(__DIR__).'/Fixtures/class-workspace-ui.php';
$bindings=[['type'=>'activity','title'=>'','items'=>[['provider'=>'studio','ref'=>'r2'],['provider'=>'studio','ref'=>'r1']]],
    ['type'=>'results','title'=>'Restricted results','items'=>[]]];
d013Check($store->saveSections(205,0,$bindings),'Prepare ordered, untitled assignments.');
$restricted = new class implements PerformanceModePolicy { public function restrictsOwnSubmissionDetails(int $userId): bool { return $userId === 5; } };
$handler=new ClassCatalogPageHandler($ui,$ui,$classes,$ui,$ui,$html,new PaginationView(),performanceMode:$restricted,workspace:$workspace);
$render=static function(int $who) use ($handler,$ui,$route) {
    $ui->user=$who;
    return $handler->handle($route('classes.show','public',205),new HttpRequest('GET','/classes/205'))->body();
};
$class=$repository->find(205);
$public=$workspace->publicMaterials($class,3);
$writes=$pdo->query('SELECT total_changes()')->fetchColumn();
d013Check($public->pickerPage('studio',1)['status']==='denied' && $public->resolve('studio','generic')===null,
    'Public staff preview cannot select new materials or resolve an unassigned reference.');
$catalog->overrides['r2']=['url'=>'/oj-console/addons/studio/edit','context'=>'PRIVATE_CONTEXT'];
$metadata=$public->resolve('studio','r2');
d013Check($metadata===['title'=>'현재 studio r2','kind'=>'실습','url'=>null], 'Authorized staff metadata has no action URL or teacher context.');
$teacher=$render(3);
d013Check(str_contains($teacher,'현재 studio r1') && strpos($teacher,'현재 studio r2') < strpos($teacher,'현재 studio r1')
    && !str_contains($teacher,'PRIVATE_CONTEXT') && !str_contains($teacher,'/oj-console/addons/studio'), 'Preview preserves real titles, kinds and order, without console actions.');
$student=$render(5);
d013Check(str_contains($student,'/one/studio/r1')&&!str_contains($student,'현재 studio r2')&&!str_contains($student,'Restricted results'),
    'A performance-mode learner opens only an assigned activity for their own group, never the results block.');
$catalog->on=false;
d013Check(!str_contains($render(5),'현재 studio') && $repository->find(205)->workspaceSections()===$bindings,'Inactive provider is hidden but bindings remain unchanged.');
$catalog->on=true;
d013Check(str_contains($render(5),'/one/studio/r1') && !str_contains($render(6),'/one/studio/r1'), 'Only the correct student regains the live link.');
d013Check($writes===$pdo->query('SELECT total_changes()')->fetchColumn(),'Rendering and role transitions made no database writes.');
$readerOnly=new class implements \CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog {
    public array $queries=[];
    public function providers(bool $teacher,bool $assessmentsOnly=false): array { return $teacher ? [] : ['readcontents-library'=>'Reader']; }
    public function query(string $provider,array $q,?int &$sourceCount=null): array {
        $this->queries[]=$q;
        return [['ref'=>$q['ref'],'title'=>'Independent lesson','kind'=>'Lesson','group_id'=>$q['ref']==='private'?9:0,
            'url'=>'/oj-addons/readcontents-library/independent?lesson_id=7']];
    }
};
$readerPreview=new \CodingPanda\OjPlatform\Modules\Classes\Application\WorkspaceMaterials($readerOnly,205,3,true,[9],null,
    ['readcontents-library'=>['public'=>true,'private'=>true]]);
d013Check($readerPreview->resolve('readcontents-library','public')['url']==='/oj-addons/readcontents-library/independent?lesson_id=7'
    && $readerPreview->resolve('readcontents-library','private')===null && $readerPreview->resolve('readcontents-library','unassigned')===null,
    'A co-instructor can preview an independently readable resource, never a group-only or unassigned row through this fallback.');
foreach ($readerOnly->queries as $query) {
    d013Check($query['actor_id']===3 && !$query['teacher'] && $query['class_id']===0 && $query['group_ids']===[],
        'Independent preview uses the real actor and never supplies learner membership.');
}
echo "Public class activities: restricted learner, group scope, staff metadata-only projection, no writes and offline restoration passed.\n";
