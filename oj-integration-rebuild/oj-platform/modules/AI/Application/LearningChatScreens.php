<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Application;

use Closure;
use CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblemProvider;
use DomainException;

final class LearningChatScreens
{
    public function __construct(private readonly LearningAssistanceSettingsService $settings,
        private readonly LearningProblemProvider $problems, private readonly Closure $classAccess,
        private readonly Closure $notices, private readonly Closure $restricted) {}

    public function policy(): ChatScreenPolicy { return $this->settings->current()->screenPolicy; }

    public static function publicText(string $html): string
    {
        if (!preg_match('/<(?:[a-z][a-z0-9]*[\s>\/]|!--)/i',$html)) { return $html; }
        $doc=new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
            LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) { return ''; }
        $xpath=new \DOMXPath($doc);
        foreach ($xpath->query('//script|//style|//template|//noscript|//iframe|//form|//input|//textarea|//button|//*[@hidden or @aria-hidden="true"]|//comment()') as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//*[@style]') as $node) {
            if (preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i',$node->getAttribute('style'))) { $node->parentNode?->removeChild($node); }
        }
        foreach ($xpath->query('//br|//p|//div|//pre|//li|//tr') as $node) { $node->appendChild($doc->createTextNode("\n")); }
        return trim($doc->getElementsByTagName('body')->item(0)?->textContent ?? '');
    }

    public function select(int $actor, array $selection, ChatScreenPolicy $policy): array
    {
        $path = $selection['screen_path'] ?? '/private';
        if (!is_string($path) || !ChatScreenPolicy::validPath($path)) { throw new DomainException('화면 경로가 올바르지 않습니다.'); }
        $result = ['screen_path'=>$path, 'screen_problem_ids'=>[], 'problem_id'=>0,'submission_id'=>0,'class_id'=>0,'contest_id'=>0];
        $class = (int) ($selection['class_id'] ?? 0);
        if ($policy->denies($path)) { return $result + ['screen_denied'=>true]; }
        if (!empty($selection['contest_id']) || ($this->restricted)($actor)) { return $result + ['screen_denied'=>true]; }
        if ($policy->limits($path)) { return $result + ['screen_limited'=>true]; }
        if (preg_match('~^/(problems|submit)/([1-9][0-9]*)(?:/(statistics|ranking|submissions))?$~D', $path,$m)
            || ($path === '/submit' && ($m = [null,'submit',(int)($selection['problem_id'] ?? 0)]))) {
            $id = (int) $m[2];
            if ($id <= 0 || $policy->denies('/problems/' . $id) || ($class && ($policy->denies('/classes/'.$class)
                || !($this->classAccess)($actor,$class,$id)))) { return $result + ['screen_denied'=>true]; }
            if ($policy->limits('/problems/'.$id) || ($class && $policy->limits('/classes/'.$class))) { return $result + ['screen_limited'=>true]; }
            $result['problem_id']=$id; $result['class_id']=$class;
            if (!$class && $policy->allows('code')) { $result['draft_source']=$selection['draft_source']??''; }
        } elseif (preg_match('~^/submissions/([1-9][0-9]*)$~D', $path,$m)) {
            $result['submission_id']=(int)$m[1];
        } elseif (str_starts_with($path,'/oj-addons/') && $policy->allows('addon') && !empty($selection['addon_context'])) {
            if (($selection['addon_context']['resource_type'] ?? '') === 'catalog' && !$policy->allows('list')) { return $result + ['screen_limited'=>true]; }
            $result['addon_context']=$selection['addon_context'];
            if (!empty($selection['addon_snapshot'])) {
                if (!$policy->allows('workspace') || !$policy->allows('code')) { throw new DomainException('관리자가 실습 상태 전송을 제한했습니다. 선택을 해제해 주세요.'); }
                $result['addon_snapshot']=$selection['addon_snapshot'];
            }
        } elseif (in_array($path,['/','/problems'],true) && $policy->allows('list')) {
            $result['screen_problem_ids']=array_slice(array_values(array_filter(array_unique(array_map('intval',$selection['screen_problem_ids']??[])),static fn($v)=>$v>0)),0,20);
        }
        return $result;
    }

    public function guide(int $actor, array $selection, ChatScreenPolicy $policy): array
    {
        $path=$selection['screen_path']; $page=$policy->guide($path);
        if (!empty($selection['screen_limited']) || !$policy->allows('list')) { return $page; }
        if ($path==='/' && !$policy->denies('/notices')) {
            foreach (($this->notices)($actor) as $item) {
                if (!$policy->denies('/notices/'.$item->noticeId())) {
                    $page['sections'][]=['label'=>'공지','kind'=>'text','content'=>LearningChatContextFactory::excerpt($item->title(),240)];
                }
            }
        }
        $ids=$selection['screen_problem_ids'];
        if ($ids!==[]) {
            $rows=$this->problems->findManyForUser($actor,$ids);
            foreach ($ids as $id) {
                $p=$rows[$id]??null;
                if ($p===null || !$p->isPublished() || $policy->denies('/problems/'.$id)) { continue; }
                $page['sections'][]=['label'=>'문제 '.$id,'kind'=>'text','content'=>LearningChatContextFactory::excerpt($p->title(),240)
                    . ($p->effectiveDifficulty()!==null?' · 난이도 '.$p->effectiveDifficulty():'')];
            }
        }
        return $page;
    }
}
