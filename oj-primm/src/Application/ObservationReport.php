<?php
declare(strict_types=1);
namespace OjPrimm\Application;

final class ObservationReport
{
    public const STAGES = ['predict'=>'예측', 'run'=>'실행 비교', 'investigate'=>'탐구', 'modify'=>'수정', 'make'=>'제작'];

    public static function defaults(): array
    {
        return ['prepare'=>false,'write_draft'=>true,'design_review'=>true,'direction'=>'process', 'stages'=>array_keys(self::STAGES)];
    }

    public static function fingerprints(array $attempt): array
    {
        $values=[];
        if (($attempt['status']??'')!=='process_complete') { return []; }
        foreach(self::STAGES as $key=>$label) {
            $value=trim((string)($attempt['responses'][$key]??''));
            if($value!=='') { $values[$key]=hash('sha256',$value); }
        }
        return $values;
    }

    /** D-016: PRIMM has no score; the stage-completion result stands in for it and is what a teacher approves. */
    public static function result(array $attempt): array
    {
        $done = array_values(array_intersect(array_keys(self::STAGES), array_merge(
            array_filter((array) ($attempt['completed_stages'] ?? []), 'is_string'),
            array_keys(array_filter((array) ($attempt['responses'] ?? []), static fn ($v): bool => is_string($v) && trim($v) !== '')))));
        $status = ($attempt['status'] ?? '') === 'process_complete' ? 'process_complete' : 'in_progress';
        return ['status' => $status, 'stages' => $done, 'total' => count(self::STAGES), 'accepted' => ! empty($attempt['is_accepted']),
            'verified_at' => is_string($attempt['verified_at'] ?? null) ? $attempt['verified_at'] : null];
    }

    /** Changes to any saved response, completion or acceptance invalidate an approved result. */
    public static function resultToken(array $attempt): string
    {
        $responses = [];
        foreach (array_keys(self::STAGES) as $key) { $responses[$key] = hash('sha256', trim((string) ($attempt['responses'][$key] ?? ''))); }
        return hash('sha256', json_encode([self::result($attempt), $responses], JSON_THROW_ON_ERROR));
    }

    /** Exact saved work bound to a print result, including code that does not affect stage completion. */
    public static function sourceToken(array $attempt): string
    {
        $responses=[];
        foreach (array_keys(self::STAGES) as $key) { $responses[$key]=(string)($attempt['responses'][$key]??''); }
        return hash('sha256',json_encode([$attempt['version']??null,self::resultToken($attempt),$responses,(string)($attempt['draft_code']??'')],JSON_THROW_ON_ERROR));
    }

    public static function resultLabel(array $result): string
    {
        $parts = [($result['status'] ?? '') === 'process_complete' ? '과정 완료' : '진행 중'];
        if (! empty($result['accepted'])) { $parts[] = '제작 문제 정답 확인'; }
        $names = array_map(static fn (string $k): string => self::STAGES[$k], array_values(array_intersect((array) ($result['stages'] ?? []), array_keys(self::STAGES))));
        if ($names) { $parts[] = '완료 단계: ' . implode(', ', $names); }
        return implode(' · ', $parts);
    }

    /** Deterministic drafts for the D-016 student sections; teachers edit them before approving. */
    public static function sections(array $attempt): array
    {
        if (! $attempt) { return ['strengths' => '', 'try_next' => '']; }
        $result = self::result($attempt); $names = array_map(static fn (string $k): string => self::STAGES[$k], $result['stages']);
        $strengths = $names && $result['status'] === 'process_complete' ? implode(', ', $names) . ' 단계의 생각을 기록했습니다.' : '';
        if ($result['accepted'] && $strengths !== '') { $strengths .= ($strengths ? ' ' : '') . '제작한 코드가 OJ에서 정답으로 확인되었습니다.'; }
        $missing = array_map(static fn (string $k): string => self::STAGES[$k], array_values(array_diff(array_keys(self::STAGES), $result['stages'])));
        $next = $missing ? '아직 기록하지 않은 ' . implode(', ', $missing) . ' 단계를 마저 기록해 보세요.'
            : ($result['accepted'] ? '같은 프로그램에 다른 입력과 경계값을 넣어 결과를 예측하고 확인해 보세요.' : '제작한 코드를 OJ에 제출해 정답이 확인될 때까지 다듬어 보세요.');
        return ['strengths' => $strengths, 'try_next' => $next];
    }

    public static function individual(array $activity, array $attempt, array $policy): array
    {
        $notes=[]; $feedback='';
        foreach (self::STAGES as $key=>$label) {
            if(!in_array($key,$policy['stages'],true)){continue;}
            $answer=trim((string)($attempt['responses'][$key]??''));
            if ($answer==='') { continue; }
            $quote=preg_match('/\A(.{100})./us',$answer,$m) ? $m[1].'…' : $answer;
            $notes[]=$policy['direction']==='citation' ? $label.': “'.$quote.'”' : $label.' 단계에서 “'.$quote.'”라고 기록함.';
            $feedback=match($key){
                'predict'=>'기록한 예측과 실제 출력이 같은지 비교하고, 그렇게 판단한 코드 한 줄을 찾아보세요.',
                'run'=>'예측과 실행 결과를 비교한 기록에 입력을 바꿨을 때의 관찰을 한 가지 더해 보세요.',
                'investigate'=>'탐구에서 설명한 변수나 조건을 바꾸어 설명이 여전히 맞는지 확인해 보세요.',
                'modify'=>'수정한 부분을 기준으로 원래 코드와 결과가 달라지는 입력을 제시해 보세요.',
                'make'=>'제작한 프로그램에 경계값을 넣고, 예상 결과와 실제 결과를 함께 기록해 보세요.',
            };
        }
        $observation=$notes && ($attempt['status']??'')==='process_complete' ? $activity['title'].' 활동에서 '.implode(' ', $notes) : '';
        // D-017: a 특기사항 draft fits the 500-character limit; the teacher rewrites it from observed evidence before approval.
        if (mb_strlen($observation,'UTF-8') > 500) { $observation=mb_substr($observation,0,499,'UTF-8').'…'; }
        return ['observation'=>$observation, 'next'=>$feedback]+self::sections($attempt);
    }

    public static function compose(array $activity, array $learners, array $attempts): string
    {
        $counts = array_fill_keys(array_keys(self::STAGES), 0);
        $lines = []; $started = 0; $complete = 0; $accepted = 0; $bytes = 0; $omitted = 0;
        foreach ($attempts as $attempt) {
            $uid = (int) $attempt['user_id'];
            if (! isset($learners[$uid])) { continue; }
            ++$started;
            if (($attempt['status'] ?? '') === 'process_complete') { ++$complete; }
            if (!empty($attempt['is_accepted'])) { ++$accepted; }
            $evidence = [];
            foreach (self::STAGES as $key => $label) {
                $answer = trim((string) ($attempt['responses'][$key] ?? ''));
                if ($answer === '') { continue; }
                $linked = $activity['stage_criteria'][$key] ?? [];
                ++$counts[$key]; $evidence[] = $label . ($linked ? ' [' . implode(' / ', $linked) . ']' : '') . ': ' . self::excerpt($answer);
            }
            if (trim((string) ($attempt['draft_code'] ?? '')) !== '') { $evidence[] = "작성 코드:\n" . self::excerpt($attempt['draft_code']); }
            if (!empty($attempt['practice_passed']) && !empty($attempt['practice_checked_at'])) { $evidence[] = '수정 코드 연습 검사 통과 · ' . $attempt['practice_checked_at'] . ' UTC'; }
            if (!empty($attempt['submission_id']) && !empty($attempt['verified_at'])) {
                $evidence[] = '제작 단계 OJ 제출 #' . (int)$attempt['submission_id'] . ' · ' . (!empty($attempt['is_accepted']) ? '정답 확인' : '정답 미확인') . ' · ' . $attempt['verified_at'] . ' UTC';
            }
            if (!$evidence) { continue; } // A started attempt alone is not learning evidence.
            $entry = $learners[$uid] . ' · 학생 #' . $uid . "\n" . implode("\n", $evidence);
            if (strlen($entry) + $bytes > 85000) { ++$omitted; continue; }
            $lines[] = $entry; $bytes += strlen($entry);
        }
        $criteria = array_values(array_filter($activity['assessment_criteria'] ?? [], 'is_string'));
        $goals = array_values(array_filter($activity['lesson']['objectives'] ?? [], 'is_string'));
        $head = [$activity['title'] . ' · 배포 #' . $activity['id'], '대상 ' . count($learners) . '명 · 시작 ' . $started . '명 · 과정 완료 ' . $complete . '명 · 정답 확인 ' . $accepted . '명'];
        if ($goals) { $head[] = '학습 목표: ' . implode(' / ', $goals); }
        if ($criteria) { $head[] = '관찰 기준: ' . implode(' / ', $criteria); }
        $coverage = [];
        foreach (self::STAGES as $key => $label) { $coverage[] = "$label {$counts[$key]}명"; }
        $head[] = '단계별 응답 기록: ' . implode(', ', $coverage);
        if (!$lines) { $lines[] = '작성된 단계 응답이나 코드가 없습니다.'; }
        if ($omitted) { $lines[] = "분량 제한으로 {$omitted}명의 인용을 생략했습니다. 개별 보고서에서 확인하세요."; }
        return implode("\n\n", array_merge($head, $lines));
    }

    private static function excerpt(string $value): string
    {
        return preg_match('/\A(.{600})./us', $value, $match) ? $match[1] . '… (발췌)' : $value;
    }
}
