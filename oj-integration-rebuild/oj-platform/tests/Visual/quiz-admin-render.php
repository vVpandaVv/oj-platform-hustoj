<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit;}
function has_action(string $hook):bool{return in_array($hook,['oj_assessment_share_upload_button','oj_assessment_share_download_button'],true);}
function esc_attr(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function do_action(string $hook,mixed ...$args):void{if(has_action($hook)){echo(new ReflectionMethod(\CodingPanda\OjPlatform\Kernel\WordPress\AssessmentSharing::class,'button'))->invoke(null,$args[0],$args[1]??null);}}
function apply_filters(string $hook,mixed $value,mixed ...$args):mixed{return $hook==='oj_platform_assessment_share_head'?'<script src="/resources/ui/js/assessment-share.js" data-endpoint="/share" data-nonce="fixture-nonce"></script>':$value;}
ob_start();require dirname(__DIR__).'/Unit/quiz-publication.php';ob_end_clean();
$repository->saveDraft(new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId(1000),quizDefinition('개념 확인 퀴즈'),1);
$listHtml=$list->handle($route,new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET','/oj-console/quizzes'))->body();
$assets=new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator{public function stylesheetUrl():string{return '/resources/ui/css/oj-ui-system.css';}public function scriptUrl():string{return '/resources/ui/js/oj-ui.js';}public function mathJaxLoaderUrl():string{return '/resources/features/mathjax/js/loader.js';}public function iconSpriteUrl():string{return '/resources/ui/icons/lucide.svg';}public function faviconUrl():string{return '/resources/ui/icons/favicon.svg';}};
$site=new class implements \CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider,\CodingPanda\OjPlatform\Modules\Settings\Contract\SiteBrandingProvider{public function logoutUrl(string $redirectPath='/login'):string{return '/logout';}public function logoutFields():string{return '';}public function serviceName():string{return 'OJ Platform';}public function shortDescription():string{return '';}public function supportLine():string{return '';}};
$shell=new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets),$site,$site);
echo $shell->render('퀴즈 관리',$listHtml,'problems.quiz',$accounts->current()->identity(),[]);
