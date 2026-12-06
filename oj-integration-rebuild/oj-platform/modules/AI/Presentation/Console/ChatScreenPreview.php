<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AI\Application\LearningChatContextFactory;
use CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use DomainException;

final class ChatScreenPreview
{
    public function __construct(private readonly LearningChatContextFactory $contexts, private readonly WordPressUserGateway $users,
        private readonly Authorization $permissions) {}

    public function render(HttpRequest $request): string
    {
        $viewer=$this->users->currentUser();
        if ($viewer===null || !$this->permissions->can($viewer->userId(),'oj_manage_ai_feedback')) { return ''; }
        $escape=static fn(string $v): string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $path=$request->queryString('preview_path','/');
        $login=trim($request->queryString('preview_student'));
        $ids=$request->queryString('preview_problem_ids');
        $html='<section class="ojp-section" id="chat-screen-preview"><h2>학생 기준 전송 미리보기</h2>'
            .'<form method="get" action="#chat-screen-preview" class="ojp-form-stack"><label class="ojp-field"><span>학생 아이디</span><input class="ojp-input" name="preview_student" required value="'.$escape($login).'"></label>'
            .'<label class="ojp-field"><span>학생 화면 경로</span><input class="ojp-input" name="preview_path" required value="'.$escape($path).'" placeholder="/problems/9021?class_id=15"></label>'
            .'<label class="ojp-field"><span>목록에 표시된 문제 번호 (선택)</span><input class="ojp-input" name="preview_problem_ids" value="'.$escape($ids).'" placeholder="1001, 1002"></label>'
            .'<button class="ojp-button" type="submit">전송 자료 확인</button>';
        foreach (['provider_key','page_key','resource_type','resource_id'] as $key) {
            $value=$request->queryString('preview_'.$key);
            if ($value!=='' && strlen($value)<=160) { $html.='<input type="hidden" name="preview_'.$key.'" value="'.$escape($value).'">'; }
        }
        $html.='</form>';
        if ($login==='') { return $html.'</section>'; }
        try {
            $student=$this->users->findByLogin($login);
            if ($student===null || $this->permissions->can($student->userId(),'oj_access_console')) { throw new DomainException('학생 계정을 선택하세요.'); }
            $parts=parse_url($path);
            if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || !ChatScreenPolicy::validPath($parts['path']??'')
                || str_starts_with($path,'/guardian-consent/')) { throw new DomainException('개인 토큰이나 외부 주소가 아닌 사이트 경로를 입력하세요.'); }
            parse_str($parts['query']??'', $query);
            if (str_starts_with($parts['path'],'/submissions/')) { throw new DomainException('학생 본인의 제출·코드 자료는 관리자 미리보기로 열람하지 않습니다.'); }
            foreach (['class_id','contest_id','problem_id'] as $key) {
                if (isset($query[$key]) && (!is_string($query[$key]) || !ctype_digit($query[$key]))) { throw new DomainException('수업·문제·대회 번호는 숫자로 입력하세요.'); }
            }
            $selection=['screen_path'=>$parts['path'],'class_id'=>(int)($query['class_id']??0),'contest_id'=>(int)($query['contest_id']??0),
                'problem_id'=>(int)($query['problem_id']??0),'screen_problem_ids'=>array_slice(preg_split('/[,\s]+/',$ids,-1,PREG_SPLIT_NO_EMPTY),0,20)];
            $keys=['provider_key','page_key','resource_type','resource_id'];
            if ($request->queryString('preview_provider_key')!=='' && str_starts_with($parts['path'],'/oj-addons/')) {
                foreach ($keys as $key) { $selection['addon_context'][$key]=$request->queryString('preview_'.$key); }
            }
            $context=$this->contexts->create($student->userId(),$student->userLogin(),$selection,false,true);
            if (!empty($context['screen_denied'])) { throw new DomainException('읽기 금지: 이 학생에게는 화면 자료가 전송되지 않습니다.'); }
            $visible=$context['problem']??$context['page']??[];
            $html.='<p>학생 권한으로 조회한 화면 자료입니다. 모델 호출은 하지 않습니다. 질문·대화·학생 개인 코드 및 선택한 실습 상태는 표시하지 않습니다.</p>';
            if (str_starts_with($parts['path'],'/oj-addons/') && empty($selection['addon_context'])) { $html.='<p>주소만으로는 선택된 레슨·활동을 알 수 없어 기본 안내만 표시합니다.</p>'; }
            $html.='<pre>'.$escape(json_encode($visible,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre>';
        } catch (DomainException $error) { $html.='<p role="status">'.$escape($error->getMessage()).'</p>'; }
        return $html.'</section>';
    }
}
