<?php
declare(strict_types=1);
require __DIR__.'/ui-fixture.php';

use CodingPanda\ScienceWebzine\{EditorialUi,Render};

function requireUi(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
extract(webzineUiFixture(),EXTR_SKIP);
$editor=$ui->editor(7,12,$key);$draft=$ui->editor(8,12,$key);
$document=new DOMDocument();
$previousErrors=libxml_use_internal_errors(true);
$document->loadHTML('<?xml encoding="UTF-8">'.$editor);
libxml_clear_errors();libxml_use_internal_errors($previousErrors);
$xpath=new DOMXPath($document);$ids=[];
foreach($xpath->query('//*[@id]') as $element){
    $id=$element->getAttribute('id');
    requireUi(!isset($ids[$id]),'duplicate UI element id: '.$id);
    $ids[$id]=$element;
}
foreach($xpath->query('//*[@data-ojwz-open]') as $button){
    $target=$button->getAttribute('data-ojwz-open');
    requireUi(isset($ids[$target])&&$ids[$target]->hasAttribute('data-ojwz-dialog'),'dialog button has no matching form: '.$target);
}
requireUi($xpath->query('//*[@data-ojwz-open]')->length===count($revision['articles'])*2,'an article lost edit/rewrite controls');
requireUi(!str_contains($editor,'<details'),'nested disclosure returned to editorial workspace');
requireUi(!str_contains($editor,'name="feeds[]"'),'settings leaked into editorial workspace');
requireUi(str_contains($editor,'name="digest" value="'.$revision['hash'].'"'),'editing lost revision binding');
requireUi(str_contains($editor,'name="operation" value="complete"')&&!str_contains($editor,'name="operation" value="approve"'),'approval opened before review');
requireUi(!str_contains($draft,'name="operation" value="reject"')&&!str_contains($draft,'name="operation" value="rewrite"'),'draft role received publisher actions');
requireUi(str_contains($ui->student(9,12,$now),'아직 추천한 주제가 없어요.'),'missing student empty state');
$flow->completeReview(12,$key,1,$revision['hash'],7,$now);
$review=$ui->editor(7,12,$key);
requireUi(str_contains($review,'name="operation" value="approve"'),'reviewed issue cannot be approved');
foreach(['sources','facts','privacy','readability'] as $check)requireUi(str_contains($review,'name="check_'.$check.'"'),'missing publication check');
$flow->approve(12,$key,1,$revision['hash'],7,array_fill_keys(['sources','facts','privacy','readability'],true),$now);
requireUi(!str_contains($ui->editor(7,12,$key),'name="operation" value="approve"'),'approved revision offers duplicate approval');
requireUi(str_contains(Render::issue($revision,$route),'article.html'),'cover lost registry article links');
requireUi(!str_contains(Render::issue($revision),$revision['articles'][0]['sections'][0]['body']),'cover leaked full article body');
requireUi(str_contains(Render::article($revision,'signals',$route),'https://example.org/research'),'article lost evidence');
requireUi(str_contains(Render::art('"><script>alert(1)</script>'),'&lt;script&gt;'),'visual alternative text is not escaped');
echo "PASS: UI role separation, revision binding, review-to-approval actions, empty state, source links and escaping.\n";
