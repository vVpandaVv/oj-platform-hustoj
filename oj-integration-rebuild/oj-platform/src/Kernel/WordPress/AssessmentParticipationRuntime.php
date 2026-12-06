<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\WordPress;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\ParticipationService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use DomainException;

/** WordPress transport only. A policy never replaces the original permission callback. */
final class AssessmentParticipationRuntime
{
    public const REST='/oj-platform/v1/participation';
    private array $nativeCommands=[];
    private ?\Closure $pageRenderer=null;
    public function attachPageRenderer(callable $renderer):void{if($this->pageRenderer!==null){throw new \LogicException('참여 안내 렌더 중복 연결');}$this->pageRenderer=\Closure::fromCallable($renderer);}
    public function registerNativeCommands(string $source,callable $handler):void
    {if(isset($this->nativeCommands[$source])){throw new \LogicException('기본 평가 명령 중복');}$this->nativeCommands[$source]=\Closure::fromCallable($handler);}
    public function __construct(private readonly ParticipationService $service,private readonly CurrentAccountProvider $accounts,private readonly array $assets){}
    public function actor():int{return $this->accounts->current()->identity()?->userId()??0;}
    public function bootstrap(int $actor):string
    {
        if($actor<1||$actor!==$this->actor()){return '';}
        $assets=(new AddonParticipationGateway('oj-platform',$this->service,$this->assets))->assets();
        try{$current=$this->service->state($actor);}catch(\Throwable){$current=['managed'=>false,'participation'=>null,'unavailable'=>true];}
        $e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<link rel="stylesheet" href="'.$e($assets['style']).'"><script src="'.$e($assets['script']).'" defer></script>'
            .'<script type="application/json" data-ojp-participation-collector>'.json_encode($current+['actor'=>$actor,'api'=>$assets['api'],'nonce'=>$assets['nonce']],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE).'</script>';
    }
    public function request(array $descriptor):?HttpResponse
    {
        $actor=$this->actor();if($actor<1){return null;}
        try{$r=$this->service->guard($actor,$descriptor);}catch(\Throwable $e){return HttpResponse::html('평가 참여 상태를 확인할 수 없습니다. 잠시 뒤 본인 평가로 돌아가 주세요.',503);}
        if($r['allowed']){return null;}$url=htmlspecialchars($r['returnUrl'],ENT_QUOTES,'UTF-8');
        $content='<main class="ojp-workspace"><h1>평가 참여 중입니다</h1><p>'.htmlspecialchars($r['message'],ENT_QUOTES,'UTF-8').'</p><a class="ojp-button" href="'.$url.'">평가로 돌아가기</a></main>';
        return HttpResponse::html($this->pageRenderer===null?$content:($this->pageRenderer)('평가 참여 중',$content,'ojp-app',$actor),423);
    }
    public function dispatch(int $actor,array $input):array
    {
        $source=$input['source']??'';$action=$input['action']??'';$p=$input['payload']??[];
        if(!is_string($source)||!preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D',$source)||!is_string($action)||!is_array($p)){throw new DomainException('참여 요청 형식을 확인하세요.',400);}
        $g=new AddonParticipationGateway($source,$this->service,$this->assets);
        $permission=$this->service->guard($actor,['kind'=>'participation','key'=>$action,'method'=>'POST']+(isset($p['scope'])?['scope'=>$p['scope']]:[]));if(!$permission['allowed']){throw new DomainException($permission['message'],423);}
        return match($action){
            'native'=>isset($this->nativeCommands[$source])?($this->nativeCommands[$source])($actor,$p):throw new DomainException('등록된 기본 평가가 아닙니다.',403),
            'state'=>$g->state($actor),
            'policy'=>$g->policy($actor,$p['scope']??[]),
            'savePolicy'=>$g->savePolicy($actor,$p['scope']??[],$p['policy']??[],$p['expectedRevision']??-1,$p['requestId']??''),
            'freezePolicy'=>$g->freezePolicy($actor,$p['scope']??[],$p['expectedRevision']??-1,$p['requestId']??''),
            'prepare'=>$g->prepare($actor,$p['scope']??[],$p['requestId']??'',$p['options']??[]),
            'begin'=>$g->begin($actor,$p['context']??[],$p['reservationId']??'',$p['requestId']??''),
            'resume'=>$g->resume($actor,$p['context']??[]),
            'end'=>$g->end($actor,$p['context']??[],$p['requestId']??''),
            'command'=>$g->command($actor,$p),
            'monitor'=>$g->monitor($actor,$p['scope']??[],$p['query']??[]),
            'events'=>$g->events($actor,$p['participationId']??'',$p['batch']??[]),
            'resources'=>$g->resources($actor,$p['scope']??[],$p['query']??[]),
            'handoff'=>$g->handoff($actor,$p['participationId']??'',$p['resource']??[],$p['requestId']??''),
            'recovery'=>$this->service->recovery($actor,$p['participationId']??''),
            default=>throw new DomainException('지원하지 않는 참여 요청입니다.',400),
        };
    }
    public function register():void
    {
        if(!function_exists('add_action')){return;}
        add_action('rest_api_init',function():void{
            register_rest_route('oj-platform/v1','/participation',['methods'=>'POST','permission_callback'=>function($r){
                return $this->actor()>0&&wp_verify_nonce($r->get_header('X-WP-Nonce'),'wp_rest')!==false;
            },'callback'=>function($r){try{return $this->dispatch($this->actor(),$r->get_json_params()??[]);}catch(\Throwable $e){$status=$e instanceof DomainException&&in_array($e->getCode(),[400,403,404,409,423,503],true)?$e->getCode():503;return new \WP_Error('ojp_participation',$e instanceof DomainException?$e->getMessage():'참여 요청을 처리하지 못했습니다.',['status'=>$status]);}}]);
        });
        add_filter('rest_request_before_callbacks',function($response,$handler,$r){
            if($response!==null||$this->actor()<1||$r->get_route()===self::REST){return $response;}
            $d=['kind'=>'rest','key'=>$r->get_route(),'path'=>$r->get_route(),'method'=>$r->get_method(),'parameters'=>$r->get_url_params(),'query'=>$r->get_query_params(),'body'=>$r->get_json_params()??$r->get_body_params()];
            try{$result=$this->service->guard($this->actor(),$d);return $result['allowed']?$response:new \WP_Error('ojp_participation_access',$result['message'],['status'=>423,'returnUrl'=>$result['returnUrl']]);}
            catch(\Throwable){return new \WP_Error('ojp_participation_unavailable','평가 참여 상태를 확인하지 못했습니다.',['status'=>503]);}
        },99,3);
        // Core routes have already run at priority zero. Unmatched WordPress pages retain their handlers.
        add_action('template_redirect',function():void{if($this->actor()<1){return;}$r=$this->request($this->wordpressDescriptor());if($r!==null){status_header($r->status());nocache_headers();echo $r->body();exit;}},1);
        add_action('admin_init',function():void{if($this->actor()<1){return;}$d=$this->wordpressDescriptor();if(in_array(basename($d['path']),['admin-post.php','admin-ajax.php'],true)){$d['kind']='action';$d['key']=is_scalar($_REQUEST['action']??null)?(string)$_REQUEST['action']:'';}$r=$this->request($d);if($r!==null){status_header($r->status());nocache_headers();echo $r->body();exit;}},1);
        add_action('wp_head',function():void{echo $this->bootstrap($this->actor());},99);
    }
    private function wordpressDescriptor():array
    {$path=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/';return ['kind'=>'wp','key'=>$path,'path'=>$path,'method'=>strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET')),'parameters'=>[],'query'=>function_exists('wp_unslash')?wp_unslash($_GET):$_GET,'body'=>function_exists('wp_unslash')?wp_unslash($_POST):$_POST];}
}
