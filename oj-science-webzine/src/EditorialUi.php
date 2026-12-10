<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use Closure;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use DomainException;

final class EditorialUi
{
    public const SUGGEST='oj_science_webzine_suggest';
    public const REVIEW='oj_science_webzine_review';
    public const DRAFT='oj_science_webzine_draft_editor';
    private const READ='oj_science_webzine_read';
    public const ACTION='oj_science_webzine_editorial';

    public function __construct(private readonly Workflow $flow,private readonly Closure $authorize,
        private readonly Closure $route,private readonly Closure $locked,private readonly ?Closure $rewriteWriter=null,private readonly ?Closure $settings=null){}

    private static function esc(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public function allowed(int $actor,int $school,string $cap):bool
    {
        $configured=$this->settings!==null?($this->settings)('OJ_WEBZINE_SCHOOL'):getenv('OJ_WEBZINE_SCHOOL');
        if(is_int($configured))$configured=(string)$configured;
        if($actor<1||!is_string($configured)||$configured!==(string)$school)return false;
        if($cap!==self::DRAFT)return ($this->authorize)($actor,AddonCapabilityKeyV1::wordpress($cap));
        return ($this->authorize)($actor,AddonCapabilityKeyV1::wordpress(self::DRAFT))
            ||($this->authorize)($actor,AddonCapabilityKeyV1::wordpress(self::REVIEW));
    }
    public function pageUrl(string $mode,string $key=''):string
    {
        return ($this->route)('addon.oj_science_webzine.'.$mode,$key===''?[]:['issue_key'=>$key]);
    }
    private static function field(string $key,string $value):string
    {
        return '<input type="hidden" name="'.self::esc($key).'" value="'.self::esc($value).'">';
    }
    private function form(string $op,int $school,string $key=''):string
    {
        return '<form method="post" action="'.self::esc(\admin_url('admin-post.php')).'">'
            .self::field('action',self::ACTION).self::field('operation',$op).self::field('issue',$key)
            .self::field('token',\wp_create_nonce(self::ACTION.':'.$school.':'.$op.':'.$key));
    }

    public function student(int $actor,int $school,int $now):string
    {
        $own=$this->flow->own($school,$actor,$now);
        $html='<section class="ojwz ojwz-work"><header class="ojwz-work-heading"><div><p class="ojwz-eyebrow">이달의 발견 · 주제 추천</p><h1>다음 호에 읽고 싶은 주제</h1><p>궁금한 기술이나 원리를 알려 주세요.</p></div><a class="ojwz-button ojwz-button-secondary" href="'.self::esc($this->pageUrl('index')).'">웹진 보기</a></header><div class="ojwz-suggest-layout"><section class="ojwz-panel"><h2>주제 추천하기</h2>'
            .$this->form('suggest',$school)
            .'<label for="ojwz-topic">주제</label><input id="ojwz-topic" name="topic" required minlength="2" maxlength="70" aria-describedby="ojwz-topic-help" placeholder="예: 휴머노이드"><p id="ojwz-topic-help" class="ojwz-help">이름, 학번, 연락처는 쓰지 않아요. 주제는 2~70자로 적어 주세요.</p>'
            .'<label for="ojwz-category">분류</label><select id="ojwz-category" name="category">';
        foreach(Workflow::CATEGORIES as $c)$html.='<option>'.self::esc($c).'</option>';
        $html.='</select><label class="ojwz-check"><input type="checkbox" name="privacy" value="1" required> 개인정보를 입력하지 않았어요.</label>'
            .'<button type="submit">주제 추천</button></form></section><section class="ojwz-panel"><div class="ojwz-toolbar"><h2>내 추천</h2><span class="ojwz-badge">'.count($own).'개</span></div>';
        if($own===[])$html.='<div class="ojwz-empty"><p>아직 추천한 주제가 없어요.</p><p class="ojwz-help">궁금한 주제를 추천하면 이곳에서 확인할 수 있어요.</p></div>';
        foreach($own as $r){
            $html.=$this->form('withdraw',$school)
                .'<p><span class="ojwz-meta">'.self::esc($r['issue_key']).'호</span><br><strong>'.self::esc($r['topic']).'</strong></p>'.self::field('receipt',$r['receipt'])
                .'<button class="ojwz-button-secondary" type="submit" aria-label="'.self::esc($r['topic']).' 추천 철회">추천 철회</button></form>';
        }
        return $html.'</section></div></section>';
    }

    public function feedSettings(int $actor,int $school,string $key):string
    {
        if(!$this->allowed($actor,$school,Settings::CAP))throw new DomainException('denied');
        $catalog=$this->flow->feedCatalog();$chosen=$catalog->selection($school);$health=$catalog->health($school);
        $html='<section class="ojwz ojwz-work"><header class="ojwz-work-heading"><div><p class="ojwz-eyebrow">수집 설정</p><h2>RSS 수집 출처 설정</h2><p>기사를 만들 때 참고할 출처를 골라 주세요.</p></div><span class="ojwz-badge" data-ojwz-feed-count data-ojwz-feed-limit="'.FeedCatalog::LIMIT.'" aria-live="polite">'.count($chosen).' / '.FeedCatalog::LIMIT.'개 선택</span></header>'
            .'<p class="ojwz-notice">최대 '.FeedCatalog::LIMIT.'개를 고를 수 있어요. 모두 끄면 새 RSS 수집을 쉬어요. 보관된 자료와 검토본은 유지돼요.</p>'
            .'<p class="ojwz-help">발표와 보도는 기사 후보예요. 발행 전에는 원문과 연구자료를 확인해 주세요.</p>'
            .$this->form('feeds',$school,$key);
        foreach(['국내','해외'] as $region){
            $html.='<fieldset class="ojwz-feed-group"><legend>'.self::esc($region).'</legend><div class="ojwz-feed-grid">';
            foreach(FeedCatalog::all() as $id=>[$label,$group,$topic,,, $site]){
                if($group!==$region)continue;
                $last=$health[$id]??null;
                $status=$last===null?'아직 확인 안 됨':Workflow::local((int)$last['checked'])->format('m/d H:i')
                    .' · '.(FeedCatalog::LABELS[$last['status']]??'미확인')
                    .($last['status']==='ok'?' '.(int)$last['items'].'건':'');
                $html.='<div class="ojwz-feed-choice"><label class="ojwz-check"><input type="checkbox" name="feeds[]" value="'.self::esc($id).'"'
                    .(in_array($id,$chosen,true)?' checked':'').'> <strong>'.self::esc($label).'</strong></label><p class="ojwz-help">'.self::esc($topic).'</p>'
                    .'<p class="ojwz-meta">'.self::esc($status).'</p><a class="ojwz-text-link" href="'.self::esc($site).'" rel="noopener noreferrer">원 출처</a></div>';
            }
            $html.='</div></fieldset>';
        }
        return $html.'<p class="ojwz-notice" data-ojwz-feed-warning hidden>선택한 출처가 너무 많아요. 최대 '.FeedCatalog::LIMIT.'개까지 골라 주세요.</p><button type="submit" data-ojwz-feed-save>수집 출처 저장</button></form></section>';
    }

    public function editor(int $actor,int $school,string $key):string
    {
        if(!$this->allowed($actor,$school,self::DRAFT))throw new DomainException('denied');
        $canPublish=$this->allowed($actor,$school,self::REVIEW);
        $state=$this->flow->editorial($school,$key);$r=$state['revision'];
        $labels=['collecting'=>'수집 중','review_ready'=>'검토 대기','review_complete'=>'검토 완료','approved'=>'발행 승인','rejected'=>'반려','held'=>'발행 보류','published'=>'발행 완료'];
        $html='<section class="ojwz ojwz-work" data-ojwz-editor><header class="ojwz-work-heading"><div><p class="ojwz-eyebrow">이달의 발견 · 편집실</p><h1>'.self::esc($key).'호 편집 검토</h1></div><span class="ojwz-badge">'.self::esc($labels[$state['status']]??'상태 확인 중').'</span></header>';
        if($r===null)return $html.'<div class="ojwz-empty"><h2>검토할 원고가 아직 없어요.</h2><p>원고가 준비되면 이곳에서 읽고 수정할 수 있어요.</p></div></section>';
        $html.='<div class="ojwz-status-line"><span>검토본 '.$r['revision'].'</span><span>기사 '.count($r['articles']).'개</span><span>발행 예정 '.self::esc(Workflow::local($state['due'])->format('m/d H:i')).' KST</span></div>';
        if($state['last_rejection']??false)$html.='<p class="ojwz-notice">반려 기록: 검토본 '.(int)$state['last_rejection']['revision'].' · '.self::esc(Workflow::local($state['last_rejection']['at'])->format('m/d H:i')).'</p>';
        $html.='<div class="ojwz-editor-layout"><div class="ojwz-editor-main"><div class="ojwz-article-picker" hidden><label for="ojwz-article-choice">검토할 기사</label><select id="ojwz-article-choice" data-ojwz-article-choice>';
        foreach($r['articles'] as $i=>$a)$html.='<option value="ojwz-article-'.$i.'">'.($i+1).'. '.self::esc($a['title']).'</option>';
        $html.='</select></div>';
        foreach($r['articles'] as $i=>$a){
            $html.='<article class="ojwz-panel ojwz-editor-article" id="ojwz-article-'.$i.'" data-ojwz-article><header><p class="ojwz-eyebrow">'.self::esc($a['category']).'</p><h2>'.self::esc($a['title']).'</h2><p class="ojwz-deck">'.self::esc($a['summary']).'</p></header>';
            if(($state['published']['revision']??null)!==$r['revision']){
                $html.='<div class="ojwz-toolbar ojwz-article-tools"><button type="button" class="ojwz-button-secondary" data-ojwz-open="ojwz-edit-'.$i.'">직접 수정</button>';
                if($canPublish&&$this->rewriteWriter!==null)$html.='<button type="button" class="ojwz-button-secondary" data-ojwz-open="ojwz-rewrite-'.$i.'">AI로 다시 쓰기</button>';
                $html.='</div>';
            }
            $html.='<div class="ojwz-prose">';
            foreach($a['sections'] as $section)$html.='<section><h3>'.self::esc($section['heading']).'</h3><p>'.nl2br(self::esc($section['body'])).'</p></section>';
            $html.='</div><section class="ojwz-sources"><h3>이 기사의 출처</h3><ul>';
            foreach($a['sources'] as $s)$html.='<li><a href="'.self::esc($s['url']).'" rel="noopener noreferrer">'.self::esc($s['title']).'</a></li>';
            $html.='</ul></section>';
            if(($state['published']['revision']??null)!==$r['revision']){
                $fields=self::field('rev',(string)$r['revision']).self::field('digest',$r['hash']).self::field('article',$a['id']);
                $html.='<section class="ojwz-dialog" data-ojwz-dialog id="ojwz-edit-'.$i.'" aria-labelledby="ojwz-edit-title-'.$i.'"><div class="ojwz-dialog-heading"><h2 id="ojwz-edit-title-'.$i.'">기사 직접 수정</h2><button type="button" class="ojwz-button-secondary" data-ojwz-close aria-label="기사 수정 닫기">닫기</button></div><p class="ojwz-help">'.self::esc($a['title']).'</p>'
                    .$this->form('edit',$school,$key).$fields
                    .'<label>제목 <input name="title" required maxlength="42" value="'.self::esc($a['title']).'"></label>'
                    .'<label>요약 <textarea name="summary" required maxlength="90">'.self::esc($a['summary']).'</textarea></label>';
                foreach($a['sections'] as $sectionIndex=>$section){
                    $html.='<label>단락 '.($sectionIndex+1).' 소제목 <input name="heading_'.$sectionIndex.'" required maxlength="60" value="'.self::esc($section['heading']).'"></label>'
                        .'<label>단락 '.($sectionIndex+1).' 본문 <textarea name="body_'.$sectionIndex.'" required maxlength="650" rows="5">'.self::esc($section['body']).'</textarea></label>';
                }
                $html.='<p class="ojwz-notice">저장하면 새 검토본이 만들어져요. 검토와 발행 승인이 다시 필요해요.</p><div class="ojwz-toolbar"><button type="submit">수정한 기사 저장</button><button type="button" class="ojwz-button-secondary" data-ojwz-close>취소</button></div></form></section>';
                if($canPublish&&$this->rewriteWriter!==null){
                    $html.='<section class="ojwz-dialog" data-ojwz-dialog id="ojwz-rewrite-'.$i.'" aria-labelledby="ojwz-rewrite-title-'.$i.'"><div class="ojwz-dialog-heading"><h2 id="ojwz-rewrite-title-'.$i.'">AI로 다시 쓰기</h2><button type="button" class="ojwz-button-secondary" data-ojwz-close aria-label="AI 재작성 닫기">닫기</button></div><p class="ojwz-help">'.self::esc($a['title']).'</p>'
                        .$this->form('rewrite',$school,$key).$fields
                        .'<label>수정 의견 <textarea name="feedback" required minlength="2" maxlength="220" rows="3" placeholder="예: 어려운 용어를 먼저 설명하고 예시는 하나로 줄여 주세요."></textarea></label>'
                        .'<p class="ojwz-notice">의견과 공개 근거를 설정된 AI 서버로 보내요. 학생 개인정보와 내부 링크는 쓰지 마세요. 새 원고는 다시 검토해야 해요.</p>'
                        .'<div class="ojwz-toolbar"><button type="submit">이 기사 다시 쓰기</button><button type="button" class="ojwz-button-secondary" data-ojwz-close>취소</button></div></form></section>';
                }
            }
            $html.='</article>';
        }
        $html.='</div><aside class="ojwz-panel ojwz-review-panel" aria-labelledby="ojwz-review-title"><h2 id="ojwz-review-title">검토와 발행</h2>';
        if($state['status']==='published')$html.='<p class="ojwz-notice">발행된 검토본이에요. 학생은 웹진에서 읽을 수 있어요.</p><a class="ojwz-button ojwz-button-secondary" href="'.self::esc($this->pageUrl('issue',$key)).'">발행된 호 보기</a>';
        elseif($state['approval']!==null)$html.='<p class="ojwz-notice">발행을 승인했어요. 예약 작업에서 출처를 다시 확인한 뒤 발행해요.</p>';
        elseif($state['status']==='rejected')$html.='<p class="ojwz-notice">반려된 검토본이에요. 원고를 수정한 뒤 다시 검토해 주세요.</p>';
        if(!in_array($state['status'],['published','rejected'],true)){
            $fields=self::field('rev',(string)$r['revision']).self::field('digest',$r['hash']);
            $reviewed=($state['review']['revision']??null)===$r['revision'];
            if(!$reviewed&&$state['approval']===null){
                $html.=$this->form('complete',$school,$key).$fields
                    .'<p class="ojwz-help">기사와 출처를 모두 확인한 뒤 검토를 마쳐 주세요. 발행 승인은 다음 단계예요.</p><button type="submit">검토 완료</button></form>';
            }
            if($reviewed)$html.='<p class="ojwz-meta">현재 검토본의 검토를 마쳤어요.</p>';
            if($canPublish&&$reviewed&&$state['approval']===null){
                $html.=$this->form('approve',$school,$key).$fields;
            foreach(['sources'=>'출처','facts'=>'사실','privacy'=>'개인정보','readability'=>'중학생 눈높이'] as $id=>$label){
                $html.='<label class="ojwz-check"><input type="checkbox" name="check_'.$id.'" value="1" required> '.$label.' 확인</label>';
            }
                $html.='<button type="submit">이 검토본 발행 승인</button></form>';
            }
            if($canPublish)$html.=$this->form('reject',$school,$key).$fields.'<button class="ojwz-button-secondary" type="submit">이 검토본 반려</button></form>';
        }
        return $html.'</aside></div></section>';
    }

    /** Return a registry URL, never an externally supplied redirect target. */
    public function submit(int $actor,int $school,string $method,array $body,int $now):string
    {
        $read=static function(string $field,int $limit=400)use($body):string{
            $v=$body[$field]??'';if(!is_string($v)||strlen($v)>$limit)throw new DomainException('invalid_form');return $v;
        };
        $op=$read('operation',12);$key=$read('issue',7);
        $cap=match($op){'suggest','withdraw'=>self::SUGGEST,'edit','complete'=>self::DRAFT,'approve','reject','rewrite'=>self::REVIEW,'feeds'=>Settings::CAP,default=>throw new DomainException('invalid_form')};
        if($method!=='POST'||!$this->allowed($actor,$school,$cap)
            ||!\wp_verify_nonce($read('token',100),self::ACTION.':'.$school.':'.$op.':'.$key))throw new DomainException('denied');
        if($cap===self::SUGGEST&&$key!=='')throw new DomainException('invalid_form');
        return ($this->locked)(function()use($read,$op,$key,$cap,$school,$actor,$now,$body):string{
            if($op==='feeds'){
                Issue::month($key);
                $before=$this->flow->feedCatalog()->selection($school);
                $this->flow->feedCatalog()->save($school,$body['feeds']??[]);
                Settings::recordFeeds($actor,$school,$before,$this->flow->feedCatalog()->selection($school));
                return $this->pageUrl('settings');
            }
            if($op==='suggest')$this->flow->suggest($school,$actor,$read('topic',300),$read('category',120),$read('privacy',1)==='1',$now);
            if($op==='withdraw')$this->flow->withdraw($school,$actor,$read('receipt',32),$now);
            if($cap===self::REVIEW||$cap===self::DRAFT){
                Issue::month($key);$raw=$read('rev',8);$digest=$read('digest',64);
                if(!preg_match('/^[1-9][0-9]{0,7}$/D',$raw)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new DomainException('invalid_form');
                if($op==='complete')$this->flow->completeReview($school,$key,(int)$raw,$digest,$actor,$now);
                elseif($op==='reject')$this->flow->reject($school,$key,(int)$raw,$digest,$actor,$now);
                elseif($op==='edit'||$op==='rewrite'){
                    $id=$read('article',64);
                    if(!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$id))throw new DomainException('invalid_form');
                    if($op==='edit')$this->flow->edit($school,$key,(int)$raw,$digest,$id,$now,$read);
                    else{
                        if($this->rewriteWriter===null)throw new DomainException('rewrite_disabled');
                        $this->flow->rewrite($school,$key,(int)$raw,$digest,$id,$now,$read('feedback',920),$this->rewriteWriter);
                    }
                }
                else{
                    $checks=[];foreach(Issue::CHECKS as $label)$checks[$label]=$read('check_'.$label,1)==='1';
                    $this->flow->approve($school,$key,(int)$raw,$digest,$actor,$checks,$now);
                }
            }
            if($cap===self::SUGGEST)return $this->pageUrl('suggest');
            return $this->pageUrl($this->allowed($actor,$school,self::REVIEW)?'review':'edit-draft',$key);
        });
    }
}

