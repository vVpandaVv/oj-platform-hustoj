<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Shared\Theme\PlatformTheme as Theme;
use CodingPanda\OjPlatform\Modules\Settings\Domain\SiteSettings;
use CodingPanda\OjPlatform\Modules\Settings\Application\SiteSettingsService;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager,SettingsSnapshot};
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
$base=dirname(__DIR__,2);require_once $base.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
$checks=0;function themeExpect(bool $condition,string $message):void{global $checks;if(!$condition){throw new RuntimeException($message);}++$checks;}
themeExpect(count(Theme::presets())===6,'Six canonical platform presets.');
foreach([...array_values(Theme::presets()),['사용자 흰색','#ffffff'],['사용자 검정','#000000'],['사용자 노랑','#ffff00']] as [$label,$accent]){
    foreach([false,true] as $dark){$colors=Theme::colors($accent,$dark);themeExpect(Theme::contrast($colors['--ojp-color-primary'],$dark?'#151719':'#ffffff')>=4.5,$label.' text contrast');themeExpect(Theme::contrast($colors['--ojp-color-primary'],$colors['--ojp-color-on-accent'])>=4.5,$label.' button contrast');}
    foreach([false,true] as $dark){$colors=Theme::colors($accent,$dark);$surfaces=$dark?['#151719','#1c1c1e','#232325','#2c2c2e']:['#ffffff','#f5f5f7'];$surfaces[]=$colors['--ojp-color-accent-bg'];foreach($surfaces as $surface){themeExpect(Theme::contrast($colors['--ojp-color-link'],$surface)>=4.5,$label.' link contrast on '.$surface);}}
}
foreach(['red','#fff','#000000;}</style><script>alert(1)</script>','url(secret)'] as $bad){try{Theme::normalize(['preset'=>'custom','accent'=>$bad]);throw new RuntimeException('Invalid color accepted.');}catch(InvalidArgumentException){++$checks;}}
$store=new class implements SettingsManager {
    public int $revision=0;public mixed $value=null;
    public function read(string $key,mixed $default=null):SettingsSnapshot{return new SettingsSnapshot($this->revision,$this->value??$default);}
    public function save(string $key,mixed $value,int $expectedRevision):SettingsSnapshot{if($expectedRevision!==$this->revision){throw new RuntimeException('revision conflict');}$this->value=$value;return new SettingsSnapshot(++$this->revision,$value);}
};
$service=new SiteSettingsService($store);$theme=['preset'=>'blue','scheme'=>'dark'];
$service->save('테마 검토실','','','','',[],0,null,$theme);themeExpect($service->current()->theme()===Theme::normalize($theme),'Theme survives settings storage.');
$service->save('보존 확인','','','','',[],1);themeExpect($service->current()->theme()['preset']==='blue','An older form preserves the existing theme.');
try{$service->save('충돌','','','','',[],0,null,['preset'=>'rose']);throw new LogicException('Stale settings were saved.');}catch(RuntimeException){++$checks;}
themeExpect($service->current()->serviceName()==='보존 확인','Stale save preserves branding and theme.');
$round=SiteSettings::fromArray($service->current()->toArray());themeExpect($round->theme()===$service->current()->theme(),'Theme roundtrip.');
if(($argv[1]??'')==='render'){
    $service->save('공통 테마 검토','','','','',[],2,null,[]);
    $pages=new class implements ConsoleResponder{public function respond(string $title,string $content,string $currentMenu,HttpRequest $request,int $status=200):HttpResponse{return HttpResponse::html($content,$status);}};
    $security=new class implements ActionSecurity{public function hiddenFields(string $actionKey):string{return '<input type="hidden" name="action" value="'.$actionKey.'">';}public function verify(string $actionKey,HttpRequest $request):bool{return true;}};
    $urls=new class implements ActionUrlProvider{public function actionUrl():string{return '/fixture-save';}public function ajaxUrl():string{return '/fixture-ajax';}};
    $handler=new \CodingPanda\OjPlatform\Modules\Settings\Presentation\Console\SiteSettingsPageHandler($pages,$service,$urls,$security);
    $response=$handler->handle((new ReflectionClass(RouteMatch::class))->newInstanceWithoutConstructor(),new HttpRequest('GET','/oj-console/settings/site'));
    $rootUrl='file:///'.str_replace('\\','/',$base);
    $assets=new class($rootUrl) implements UiAssetLocator{public function __construct(private string $base){}public function stylesheetUrl():string{return $this->base.'/resources/ui/css/oj-ui-system.css';}public function scriptUrl():string{return $this->base.'/resources/ui/js/oj-ui.js';}public function mathJaxLoaderUrl():string{return 'data:text/javascript,';}public function iconSpriteUrl():string{return $this->base.'/resources/ui/icons/lucide.svg';}public function faviconUrl():string{return $this->base.'/resources/ui/icons/favicon.svg';}};
    $expected=[];foreach(Theme::presets() as $key=>[$label,$accent]){foreach(['light'=>false,'dark'=>true] as $scheme=>$dark){$expected[$key][$scheme]=Theme::colors($accent,$dark);}}
    $customExpected=[];foreach(['#ffffff','#000000','#ffff00'] as $accent){foreach(['light'=>false,'dark'=>true] as $scheme=>$dark){$customExpected[$accent][$scheme]=Theme::colors($accent,$dark);}}
    $body='<main class="ojp-console-main">'.$response->body().'<section data-addon-theme-sample><button class="ojp-button ojp-button--primary">애드온 공통 버튼</button></section></main><script type="application/json" data-theme-expected>'.json_encode($expected,JSON_THROW_ON_ERROR).'</script><script type="application/json" data-theme-custom-expected>'.json_encode($customExpected,JSON_THROW_ON_ERROR).'</script>';
    echo (new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets,'테마 검토',null,static fn():array=>$service->current()->theme()))->render('공통 테마',$body,'ojp-app');exit;
}
echo 'Platform theme: '.$checks." checks passed.\n";
