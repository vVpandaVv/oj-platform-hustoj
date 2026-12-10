<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/ui-fixture.php';

use CodingPanda\ScienceWebzine\Render;

$output=$argv[1]??'';
if($output===''||!is_dir($output))throw new RuntimeException('Provide an existing preview output directory.');
extract(webzineUiFixture(),EXTR_SKIP);
$pages=['issue'=>Render::issue($revision,$route),'article'=>Render::article($revision,'signals',$route),
    'editor'=>$ui->editor(7,12,$key),'draft'=>$ui->editor(8,12,$key),'student'=>$ui->student(9,12,$now),
    'settings'=>$ui->feedSettings(7,12,$key)];
$flow->completeReview(12,$key,1,$revision['hash'],7,$now);
$pages['review']=$ui->editor(7,12,$key);
$setupFragment=$output.'/setup-fragment.html';
if(is_file($setupFragment))$pages['setup']=file_get_contents($setupFragment).$pages['settings'];
if(is_file($output.'/setup-migration-fragment.html'))$pages['setup-migration']=file_get_contents($output.'/setup-migration-fragment.html');
$root=dirname(__DIR__,2);
copy($root.'/oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-palette.css',$output.'/palette.css');
copy(dirname(__DIR__).'/assets/webzine.css',$output.'/webzine.css');
copy(dirname(__DIR__).'/assets/webzine.js',$output.'/webzine.js');
copy($root.'/oj-integration-rebuild/oj-platform/resources/ui/js/oj-ui.js',$output.'/oj-ui.js');
foreach($pages as $name=>$body){
    $html='<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>웹진 UI 검증 · '.$name.'</title><link rel="stylesheet" href="palette.css"><link rel="stylesheet" href="webzine.css"><style>body{margin:0;padding:24px;background:var(--ojp-color-app);font-family:var(--ojp-font-sans)}.preview-toolbar{display:flex;gap:12px;flex-wrap:wrap;margin:0 auto 24px;max-width:1120px}.preview-toolbar a,.preview-toolbar button{font:inherit;color:var(--ojp-color-ink);background:var(--ojp-color-surface);padding:8px;border:1px solid var(--ojp-color-line);border-radius:4px}@media(max-width:540px){body{padding:12px}}</style><nav class="preview-toolbar" aria-label="검증 화면">';
    foreach(array_keys($pages) as $page)$html.='<a href="'.$page.'.html">'.$page.'</a>';
    $html.='<button type="button" id="preview-theme">테마 바꾸기</button></nav>'.$body.'<script src="oj-ui.js"></script><script src="webzine.js"></script><script>document.getElementById("preview-theme").addEventListener("click",function(){document.documentElement.dataset.ojpScheme=document.documentElement.dataset.ojpScheme==="dark"?"light":"dark";});document.querySelectorAll("form").forEach(function(form){form.addEventListener("submit",function(e){e.preventDefault();});});</script></html>';
    file_put_contents($output.'/'.$name.'.html',$html);
}
echo 'Created '.count($pages)." synthetic UI preview pages.\n";
