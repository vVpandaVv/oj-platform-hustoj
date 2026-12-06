<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use OjConceptLab\Activities\Catalog;
use OjConceptLab\Frontend\Renderer;
final class PageHandler implements AddonPageHandlerV1 {
    public function __construct(private string $id='',private bool $manage=false){}
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        if ($this->manage && !Registration::can_manage()) return AddonPageResponseV1::html('접근 제한', esc_html('교사 전용 화면입니다.'), 403);
        if ($this->id !== '' && !isset(Catalog::all()[$this->id]) && !Registration::can_manage()) return AddonPageResponseV1::html('찾을 수 없음', esc_html('요청한 체험을 찾을 수 없습니다.'), 404);
        $templates=PracticeTemplates::host();
        try { $state=$templates?->pageState($request->query()); }
        catch (\DomainException) { return AddonPageResponseV1::html('접근 제한', esc_html('수업 화면에서 이 실습을 다시 열어 주세요.'), 403); }
        if ($state && $this->id !== $state['concept']) return AddonPageResponseV1::html('찾을 수 없음', esc_html('요청한 체험을 찾을 수 없습니다.'), 404);
        $controls=$this->manage ? ($templates?->controls((int)get_current_user_id())??'') : '';
        $body=Renderer::render($this->id,$this->manage,$this->manage?($request->query()['school']??null):null,$state,$controls);$title=Catalog::ITEMS[$this->id][0]??'개념 체험';
        if(!$this->manage&&$this->id!==''){
            try{$body.=ParticipationResources::collector((int)get_current_user_id());}
            catch(\DomainException){return AddonPageResponseV1::html('평가 자료 연결 확인',esc_html('평가 자료의 참여 연결을 확인하지 못했습니다. 수업에서 다시 열어 주세요.'),503);}
        }
        return method_exists(AddonPageResponseV1::class,'page')?AddonPageResponseV1::page($title,$body,'standard',true):AddonPageResponseV1::html($title,$body);
    }
}
