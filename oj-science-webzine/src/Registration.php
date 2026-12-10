<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssetBundleDefinitionV1,AddonCapabilityDefinitionV1,AddonManifestBuilderV1,AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1,AddonPublicMenuDefinitionV1,AddonPublicPageDefinitionV1,AddonRegistrationGatewayV1,AddonRuntimeContextV1,AddonSchoolRuntimeContextV1};
use Closure;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonConsoleLocalNavBuilderV1,AddonConsoleLocalNavItemV1,AddonConsoleMenuDefinitionV1,AddonConsolePageDefinitionV1};

final class Registration
{
    public const ID='oj-science-webzine';
    private const KEY='addon.oj_science_webzine.';
    private const READ='oj_science_webzine_read';
    private ?AddonSchoolRuntimeContextV1 $runtime=null;
    public function __construct(private readonly Issues $issues, private readonly ?Closure $routePath=null,
        private readonly ?EditorialUi $ui=null) {}
    public function school(int $actor):int
    {
        if($actor<1||$this->runtime===null)throw new \DomainException('denied');
        $school=$this->runtime->schools();$scope=$school->homeSchoolKey($actor);
        if(!$school->belongsTo($actor,$scope))throw new \DomainException('denied');
        return $scope;
    }
    public function ready(): bool { return $this->runtime!==null; }
    public function register(AddonRegistrationGatewayV1 $gateway):void
    {
        $gateway->register(self::ID,function(AddonManifestBuilderV1 $addon):void{
            $addon->manifest('oj_science_webzine',VERSION,dirname(__DIR__).'/oj-science-webzine.php','>=2.22.1 <3.0.0','^1.17','이달의 발견','oj-science-webzine/README.md');
            $addon->capability(new AddonCapabilityDefinitionV1(self::READ,'이달의 발견 웹진 읽기','learner'));
            $addon->capability(new AddonCapabilityDefinitionV1(Settings::CAP,'이달의 발견 설정','operator'));
            $bundle=self::KEY.'styles';
            $addon->assetBundle(new AddonAssetBundleDefinitionV1($bundle,'oj-science-webzine-ui',['assets/webzine.css'],['assets/webzine.js'],[],VERSION));
            $pages=['index'=>'','issue'=>'/issues/{issue_key}','article'=>'/issues/{issue_key}/articles/{article_slug}'];
            if($this->ui!==null){
                $addon->capability(new AddonCapabilityDefinitionV1(EditorialUi::SUGGEST,'이달의 발견 주제 추천','learner'));
                $addon->capability(new AddonCapabilityDefinitionV1(EditorialUi::REVIEW,'이달의 발견 편집 검토','educator'));
                $addon->capability(new AddonCapabilityDefinitionV1(EditorialUi::DRAFT,'이달의 발견 초안 편집','educator'));
                $pages+=['suggest'=>'/suggest','review'=>'/review/{issue_key}','edit-draft'=>'/edit-draft/{issue_key}'];
            }
            foreach($pages as $key=>$suffix){
                $handler=new class($this->page(...)) implements AddonPageHandlerV1 {
                    public function __construct(private readonly Closure $page){}
                    public function handle(AddonPageRequestV1 $request):AddonPageResponseV1{return ($this->page)($request);}
                };
                $addon->publicPage(new AddonPublicPageDefinitionV1(self::KEY.$key,Render::ROOT.$suffix,$handler,match($key){'suggest'=>EditorialUi::SUGGEST,'review'=>EditorialUi::REVIEW,'edit-draft'=>EditorialUi::DRAFT,default=>self::READ},[$bundle]));
            }
            foreach(['settings'=>Settings::PATH]+($this->ui!==null?['desk'=>'/oj-console/addons/oj-science-webzine']:[]) as $key=>$path){
                $handler=new class($this->console(...)) implements AddonPageHandlerV1{
                    public function __construct(private readonly Closure $page){}
                    public function handle(AddonPageRequestV1 $request):AddonPageResponseV1{return ($this->page)($request);}
                };
                $addon->consolePage(new AddonConsolePageDefinitionV1(self::KEY.$key,$path,$handler,$key==='settings'?Settings::CAP:EditorialUi::DRAFT,[$bundle]));
            }
            $menu=self::KEY.'editor-menu';
            $addon->consoleMenu(new AddonConsoleMenuDefinitionV1($menu,'이달의 발견','classes',self::KEY.($this->ui!==null?'desk':'settings'),$this->ui!==null?EditorialUi::DRAFT:Settings::CAP,65));
            if($addon instanceof AddonConsoleLocalNavBuilderV1){
                if($this->ui!==null)$addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(self::KEY.'nav-editor','편집 검토',$menu,self::KEY.'desk',10));
                $addon->consoleLocalNav(new AddonConsoleLocalNavItemV1(self::KEY.'nav-settings','설정',$menu,self::KEY.'settings',100));
            }
            $addon->publicMenu(new AddonPublicMenuDefinitionV1(self::KEY.'menu','이달의 발견','learning_support',self::KEY.'index',self::READ,65,'learner'));
            $addon->onReady(function(AddonRuntimeContextV1 $runtime):void{
                if($runtime instanceof AddonSchoolRuntimeContextV1){$this->runtime=$runtime;Settings::bind($runtime,$this->routePath);}
            });
        });
    }
    private function console(AddonPageRequestV1 $request):AddonPageResponseV1
    {
        if($this->runtime===null)return AddonPageResponseV1::unavailable('웹진 연결이 준비되지 않았어요.','addon_runtime_unavailable');
        try{
            $actor=$request->actorUserId();$school=$this->school($actor);
            $key=Workflow::local(time())->modify('first day of previous month')->format('Y-m');
            if($request->routeKey()===self::KEY.'settings'){
                $body=Settings::form($actor,isset($request->query()['saved']));
                if(!Installer::migrationPending()&&$this->ui!==null&&$this->ui->allowed($actor,$school,Settings::CAP))$body.=$this->ui->feedSettings($actor,$school,$key);
                return AddonPageResponseV1::page('웹진 설정',$body,'wide',true);
            }
            if($this->ui===null||!$this->ui->allowed($actor,$school,EditorialUi::DRAFT))throw new \DomainException('denied');
            return AddonPageResponseV1::page('웹진 편집 검토',$this->ui->editor($actor,$school,$key),'wide',true);
        }catch(\DomainException $e){
            if($e->getMessage()==='denied')return AddonPageResponseV1::html('접근 제한','이 화면은 사용할 수 없어요.',403);
            if($e->getMessage()==='legacy_migration_required')return AddonPageResponseV1::unavailable('기존 웹진 데이터의 WordPress DB 이관을 먼저 완료해 주세요.','webzine_migration_required');
            return AddonPageResponseV1::unavailable('웹진 연결이 준비되지 않았어요.','addon_runtime_unavailable');
        }catch(\Throwable){return AddonPageResponseV1::unavailable('웹진 연결이 준비되지 않았어요.','addon_runtime_unavailable');}
    }
    private function page(AddonPageRequestV1 $request):AddonPageResponseV1
    {
        if($this->runtime===null)return AddonPageResponseV1::unavailable('웹진 연결이 준비되지 않았어요.','addon_runtime_unavailable');
        $user=$request->actorUserId();
        $p=$request->parameters();
        $key=$p['issue_key']??null;
        try{
            $scope=$this->school($user);
            if($key!==null)Issue::month($key);
            if($this->ui!==null){
                if($request->routeKey()===self::KEY.'suggest'){
                    if(!$this->ui->allowed($user,$scope,EditorialUi::SUGGEST))throw new \DomainException('denied');
                    return AddonPageResponseV1::page('주제 추천',$this->ui->student($user,$scope,time()),'wide');
                }
                if($request->routeKey()===self::KEY.'review'&&$key!==null){
                    if(!$this->ui->allowed($user,$scope,EditorialUi::REVIEW))throw new \DomainException('denied');
                    return AddonPageResponseV1::page('웹진 편집 검토',$this->ui->editor($user,$scope,$key),'wide');
                }
                if($request->routeKey()===self::KEY.'edit-draft'&&$key!==null){
                    if(!$this->ui->allowed($user,$scope,EditorialUi::DRAFT))throw new \DomainException('denied');
                    return AddonPageResponseV1::page('웹진 초안 편집',$this->ui->editor($user,$scope,$key),'wide');
                }
            }
            $published=$key===null?$this->issues->latest($scope):$this->issues->published($scope,$key);
        }catch(\DomainException $e){
            if($e->getMessage()==='denied')return AddonPageResponseV1::html('접근 제한','이 화면은 사용할 수 없어요.',403);
            if($e->getMessage()==='legacy_migration_required')return AddonPageResponseV1::unavailable('기존 웹진 데이터의 WordPress DB 이관을 먼저 완료해 주세요.','webzine_migration_required');
            return AddonPageResponseV1::html('찾을 수 없음','이 호를 찾을 수 없어요.',404);
        }catch(\Throwable){
            return AddonPageResponseV1::unavailable('웹진 연결이 준비되지 않았어요.','addon_runtime_unavailable');
        }
        $nav='';
        if($this->ui!==null){
            $links='';
            if($this->ui->allowed($user,$scope,EditorialUi::SUGGEST))$links.='<a href="'.htmlspecialchars($this->ui->pageUrl('suggest'),ENT_QUOTES,'UTF-8').'">주제 추천</a>';
            if($this->ui->allowed($user,$scope,EditorialUi::REVIEW)){
                $review=Workflow::local(time())->modify('first day of previous month')->format('Y-m');
                $links.='<a href="'.htmlspecialchars($this->ui->pageUrl('review',$review),ENT_QUOTES,'UTF-8').'">편집 검토</a>';
            }elseif($this->ui->allowed($user,$scope,EditorialUi::DRAFT)){
                $review=Workflow::local(time())->modify('first day of previous month')->format('Y-m');
                $links.='<a href="'.htmlspecialchars($this->ui->pageUrl('edit-draft',$review),ENT_QUOTES,'UTF-8').'">초안 편집</a>';
            }
            if($links!=='')$nav='<nav class="ojwz-articles" aria-label="웹진 편집 메뉴">'.$links.'</nav>';
        }
        if($published===null){
            if($key===null)return AddonPageResponseV1::html('이달의 발견',$nav.'<section class="ojwz"><h1>이달의 발견</h1><p>세상을 읽는 월간 정보과학</p><p>아직 발행된 호가 없어요.</p></section>');
            return AddonPageResponseV1::html('찾을 수 없음','이 호를 찾을 수 없어요.',404);
        }
        $slug=$p['article_slug']??null;
        if($slug!==null){
            $article=Issue::detail($published,$slug);
            if($article===null)return AddonPageResponseV1::html('찾을 수 없음','이 기사를 찾을 수 없어요.',404);
            return AddonPageResponseV1::page($article['title'],Render::article($published,$slug,$this->routePath)??'','wide');
        }
        return AddonPageResponseV1::page('이달의 발견',$nav.Render::issue($published,$this->routePath),'wide');
    }
}
