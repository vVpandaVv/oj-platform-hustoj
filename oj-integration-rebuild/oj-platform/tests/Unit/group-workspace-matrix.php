<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;

require __DIR__.'/group-workspace-routes.php';
$start = $count;
$accounts->id=3;
$repository->managers[7]=[3];
$roster=array_merge([2],range(20,45));
$repository->members[7]=array_fill_keys($roster,'active');
foreach ($roster as $sid) { $directory->items[$sid]=new UserIdentity($sid,'p'.$sid,'','학생'.$sid); }
$catalog->tools=['lab'=>'실습','second-lab'=>'실습'];
$in=static fn(string $ref,int $sid,string $title,array $extra=[])=>$make($ref,$extra+['group_id'=>7,'student_id'=>$sid,'title'=>$title]);
$catalog->rows=[
    $in('a',2,'공통 제목',['due_at'=>'2026-06-01 12:00:00']),
    $in('a',20,'공통 제목',['state'=>'not_submitted','due_at'=>'2026-06-02 12:00:00']),
    $in('b',2,'점검',['state'=>'unavailable']), $in('c',45,'마지막 학생'), $in('d',20,'과정'),
];
$catalog->byProvider['second-lab']=[$in('a',2,'공통 제목',['url'=>'/oj-console/addons/second-lab/entry','score'=>7])];
$route='console.groups.gradebook';
$doc=static function (string $html): DOMXPath {
    $dom=new DOMDocument();
    $dom->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',LIBXML_NOERROR|LIBXML_NOWARNING);
    return new DOMXPath($dom);
};
$matrix='//*[@id="assessment-matrix"]//table';
$first=$visit($route)->body(); $x=$doc($first);
$ok($x->query($matrix.'/tbody/tr')->length===20 && $x->query($matrix.'/thead/tr/th[@scope="col"]')->length===6,'matrix renders only 20 authorized members and all five assessments');
$ok(str_contains($first,'활성 학생 1~20/27명') && str_contains($first,'평가 5개') && str_contains($first,'학생별 마감'),'explicit roster and column scope; different pupil deadlines not generalized');
$v=static fn(DOMXPath $x,int $row,int $col)=>(string)$x->evaluate('string('.$matrix.'/tbody/tr['.$row.']/td['.$col.'])');
$ok(str_contains($v($x,1,1),'공개 · 0/10점') && str_contains($v($x,2,1),'미제출') && str_contains($v($x,1,2),'조회 불가'),'actual zero, reported missing and source failure are distinct');
$ok($v($x,3,1)==='평가 대상 기록 없음' && $x->query($matrix.'/tbody/tr[3]/td[1]//a')->length===0,'active student without a returned record gets no inferred status or source link');
$detail=$x->evaluate('string('.$matrix.'/tbody/tr[1]/td[1]//a[text()="평가 상세"]/@href)');
$ok(str_starts_with($detail,'#assessment-record-') && str_contains($x->evaluate('string(//*[@id="'.substr($detail,1).'"])'),'구현: 0/5')
    && $x->evaluate('string('.$matrix.'/tbody/tr[1]/td[1]//a[text()="원본"]/@href)')==='/oj-addons/lab/task','matrix links to exact vertical rubric record and original addon page');
$ok($x->query($matrix.'//td[contains(., "구현:")]')->length===0,'rubric remains in the vertical detail, not repeated into the matrix');
$next=$visit($route,['matrix_activities'=>1])->body(); $y=$doc($next);
$ok(str_contains($x->evaluate('string('.$matrix.'/thead)'),'lab:a') && str_contains($y->evaluate('string('.$matrix.'/thead)'),'second-lab:a'),'identical titles and display labels get distinguishable headers');
$ok($next===$first && str_contains($v($y,1,5),'7/10점') && $y->evaluate('string('.$matrix.'/tbody/tr[1]/td[5]//a[text()="원본"]/@href)')==='/oj-console/addons/second-lab/entry','legacy column links show all columns without merging distinct provider records');
$last=$visit($route,['matrix_students'=>999])->body();
$ok(str_contains($last,'활성 학생 21~27/27명') && str_contains($doc($last)->evaluate('string('.$matrix.'/tbody/tr[last()])'),'학생45'),'bounded row navigation reaches active members beyond the first window');
$option='//*[@id="assessment-matrix"]//select[@name="matrix_size"]/option[@selected]';
foreach ([10,20,30,40,50,100] as $size) {
    $s=$doc($visit($route,['matrix_size'=>(string)$size])->body());
    $ok($s->query($matrix.'/tbody/tr')->length===min($size,27) && $s->evaluate('string('.$option.'/@value)')===(string)$size,'accepted row size '.$size);
}
foreach (['0','999999','30junk'] as $invalid) {
    $s=$doc($visit($route,['matrix_size'=>$invalid])->body());
    $ok($s->query($matrix.'/tbody/tr')->length===20 && $s->evaluate('string('.$option.'/@value)')==='20','invalid size falls back to default');
}
$narrow=$visit($route,['matrix_size'=>10,'matrix_students'=>2,'matrix_activities'=>1])->body();
$q=$doc($narrow);
$ok(str_contains($narrow,'활성 학생 21~27/27명') && str_contains($narrow,'평가 5개')
    && str_contains($q->evaluate('string(//a[text()="이전 학생"]/@href)'),'matrix_size=10'),'student links retain size');
$ok(!$q->query('//form[.//select[@name="matrix_size"]]//input[@name="matrix_students" or @name="matrix_activities"]')->length,'changing size resets the roster without hiding columns');
$public=$doc($visit('groups.show',['matrix_size'=>40])->body());
$ok($public->query($matrix.'/tbody/tr')->length===27 && $public->evaluate('string('.$option.'/@value)')==='40','group detail supports the same manager-only control');
$csv=$visit($route,['matrix_students'=>1,'matrix_activities'=>1,'assessment_excel'=>1])->body();
$ok(!str_contains($csv,'평가 대상 기록 없음') && str_contains($csv,'구현: 0/5') && substr_count(trim($csv),"\n")===6,'CSV still exports six returned vertical records, not a matrix of invented cells');
$ok($visit($route,['matrix_size'=>10,'assessment_excel'=>1])->body()===$csv,'changing displayed student count does not restrict CSV');
$catalog->rows=array_map(fn($i)=>$in('p'.$i,2,'활동'.$i),range(1,126));
$catalog->tools=['lab'=>'실습'];
$source2=$visit($route,['assessment_page'=>1])->body(); $z=$doc($source2);
$ok($z->query($matrix.'/thead/tr/th')->length===127 && str_contains($z->evaluate('string('.$matrix.'/thead)'), '활동126')
    && !str_contains($source2,'다음 평가 열'), 'old source links display all deployments including subsequent provider batches');
$paged=$doc($visit($route,['assessment_page'=>1,'matrix_size'=>40])->body());
$ok($paged->query($matrix.'/tbody/tr')->length===27 && $paged->query($matrix.'/thead/tr/th')->length===127,'all columns also appear on the 40-student view');
$ok(str_contains($visit('groups.index',['assessment_view'=>'review'])->body(),'/oj-console/groups/7/gradebook#assessment-matrix'),'all-groups report links to a scoped matrix instead of mixing rosters');
$accounts->id=2;
$learner=$visit('groups.show',['matrix_size'=>100,'matrix_students'=>1,'matrix_activities'=>1,'teacher'=>1])->body();
$ok(!str_contains($learner,'id="assessment-matrix"') && !str_contains($learner,'학생45') && str_contains($learner,'내 평가 기록'),'students cannot opt into class matrix or roster');
printf("Group assessment matrix: %d checks passed.\n",$count-$start);
