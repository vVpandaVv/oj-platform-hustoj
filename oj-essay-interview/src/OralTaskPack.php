<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

/** Lossless mapping of the text-based oral assignment format to native fixed targets. */
final class OralTaskPack
{
    private static function keys(mixed $row, array $keys, string $name): void
    {
        if (!is_array($row) || array_diff($keys, array_keys($row)) || array_diff(array_keys($row), $keys)) {
            throw new \DomainException($name . '의 필수 항목 또는 지원하지 않는 항목을 확인하세요.');
        }
    }

    private static function rows(mixed $rows, int $max, string $name): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > $max) {
            throw new \DomainException($name . ' 목록의 형식 또는 개수가 지원 범위를 벗어납니다.');
        }
        return $rows;
    }

    private static function id(mixed $id, array $used, string $name): string
    {
        if (!is_string($id) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $id) || isset($used[$id])) {
            throw new \DomainException($name . ' 식별자가 중복되거나 올바르지 않습니다.');
        }
        return $id;
    }

    private static function words(mixed $text, int $max, string $name): string
    {
        if (!AssignmentInput::validText($text, $max)) {
            throw new \DomainException($name . '의 텍스트 길이와 UTF-8 인코딩을 확인하세요.');
        }
        return trim($text);
    }

    /** Convert the archived prototype. Physical assets are consumed exactly once. */
    public static function upgrade(array $d, array &$files): array
    {
        self::keys($d, ['kind','title','subject','topic','instructions','settings','materials','problems','criteria'], '구술 평가');
        if ($d['kind'] !== 'oj-essay-interview') { throw new \DomainException('구술 평가 유형이 일치하지 않습니다.'); }
        self::keys($d['settings'], ['tone','questionLimit','timeLimitMinutes','answerPolicy'], '문답 설정');
        $tasks = ['instructions'=>$d['instructions'], 'answerPolicy'=>$d['settings']['answerPolicy'], 'materials'=>[], 'problems'=>[]];
        $materials = [];
        foreach (self::rows($d['materials'], 10, '학습 자료') as $item) {
            self::keys($item, ['id','title','visibility','filename','mediaType','path'], '자료');
            $path = $item['path'];
            if ($item['mediaType'] !== 'text/plain' || !is_string($path) || !str_starts_with($path,'assets/')) {
                throw new \DomainException('시안의 연결 자료는 UTF-8 일반 텍스트 파일만 지원합니다.');
            }
            $key = substr($path, 7);
            $body = self::words($files[$key] ?? null, AssignmentInput::MAX_MATERIAL, '연결 자료 ' . $key);
            unset($files[$key]);
            $materials[] = ['name'=>$item['title'], 'text'=>$body];
            $tasks['materials'][] = array_intersect_key($item, array_flip(['id','title','visibility','filename']));
        }
        $byId = [];
        $criteria = [];
        foreach (self::rows($d['criteria'], 8, '루브릭') as $c) {
            self::keys($c, ['id','title','unobservedScore','levels'], '루브릭');
            $key = self::id($c['id'], $byId, '루브릭');
            $byId[$key] = count($criteria);
            foreach (self::rows($c['levels'], 10, '점수 단계') as $level) {
                self::keys($level, ['score','description'], '점수 단계');
            }
            $criteria[] = ['label'=>$c['title'], 'goal'=>$c['title'], 'levels'=>$c['levels'],
                'unobservedScore'=>$c['unobservedScore'], 'coreQuestions'=>[]];
        }
        foreach (self::rows($d['problems'], AssignmentInput::MAX_QUESTIONS, '문항') as $problem) {
            self::keys($problem, ['id','title','prompt','followUps','materialIds','criterionIds'], '문항');
            $links = $problem['criterionIds'];
            if (!is_array($links) || !array_is_list($links) || count($links) !== 1 || !is_string($links[0]) || !isset($byId[$links[0]])) {
                throw new \DomainException('문항마다 기존 루브릭 한 항목을 연결해야 합니다. 한 문항과 여러 루브릭 항목의 연결은 지원하지 않습니다.');
            }
            $idx = $byId[$links[0]];
            $candidates = self::rows($problem['followUps'], 8, '보충 질문');
            $criteria[$idx]['coreQuestions'][] = ['question'=>$problem['prompt'], 'followUp'=>$candidates[0] ?? ''];
            $tasks['problems'][] = array_diff_key($problem, ['criterionIds'=>true])
                + ['target'=>'c'.($idx+1).'t'.count($criteria[$idx]['coreQuestions'])];
        }
        return ['title'=>$d['title'], 'topic'=>$d['topic'], 'stage'=>'design_approved', 'mode'=>'fixed',
            'limit'=>$d['settings']['questionLimit'], 'durationMinutes'=>$d['settings']['timeLimitMinutes'],
            'persona'=>['subject'=>$d['subject'],'tone'=>$d['settings']['tone']], 'criteria'=>$criteria, 'materials'=>$materials,
            'material'=>AssignmentInput::engineMaterial($materials, []), 'helpEnabled'=>true, 'aids'=>[], 'units'=>[], 'outOfScope'=>'',
            'blueprint'=>null, 'figures'=>[], 'learningGoals'=>[], 'standards'=>[], 'settings'=>['engine'=>2],
            'noteOptions'=>StudentNotes::options([]), 'oralTasks'=>$tasks];
    }

    public static function validate(mixed $tasks, array $criteria, array $materials, string $private, string $mode): array
    {
        self::keys($tasks, ['instructions','answerPolicy','materials','problems'], '문항별 자료');
        self::words($tasks['instructions'], 4000, '학생 안내');
        self::words($tasks['answerPolicy'], 3000, '학습 도움 정책');
        if ($mode !== 'fixed') { throw new \DomainException('문항별 자료가 있는 평가에는 공통 질문 방식을 사용하세요.'); }
        $names = array_column($materials, 'name');
        $ids = $titles = [];
        foreach (self::rows($tasks['materials'], 10, '연결 자료') as $m) {
            self::keys($m, ['id','title','visibility','filename'], '문항별 자료');
            $ids[self::id($m['id'], $ids, '자료')] = true;
            $title = self::words($m['title'], 80, '자료 제목');
            self::words($m['filename'], 180, '자료 파일명');
            if (!in_array($m['visibility'], ['student','teacher'], true)) {
                throw new \DomainException('자료 공개 범위는 student 또는 teacher로 지정해야 합니다.');
            }
            if (!in_array($title,$names,true) || isset($titles[$title])) { throw new \DomainException('문항과 연결한 학습 자료의 이름이 없거나 겹칩니다.'); }
            $titles[$title] = true;
        }
        $targets = [];
        foreach ($criteria as $ci => $c) {
            foreach ($c['coreQuestions'] ?? [] as $qi => $pair) {
                $targets['c'.($ci+1).'t'.($qi+1)] = $pair;
            }
        }
        $used = $questions = $problemIds = [];
        $sentences = AssignmentInput::sentencesFor($private, $criteria);
        foreach (self::rows($tasks['problems'], AssignmentInput::MAX_QUESTIONS, '문항') as $p) {
            self::keys($p, ['id','title','target','prompt','followUps','materialIds'], '문항');
            $problemIds[self::id($p['id'], $problemIds, '문항')] = true;
            self::words($p['title'], 200, '문항 제목');
            $target = $p['target'];
            $prompt = self::words($p['prompt'], 500, '공통 질문');
            $probes = self::rows($p['followUps'], 8, '보충 질문');
            if (!is_string($target) || isset($used[$target]) || ($targets[$target]['question'] ?? null) !== $prompt
                || ($targets[$target]['followUp'] ?? '') !== ($probes[0] ?? '')) {
                throw new \DomainException('문항의 루브릭 연결, 공통 질문 또는 첫 보충 질문이 평가 설계와 다릅니다.');
            }
            $used[$target] = true;
            $links = [];
            foreach (self::rows($p['materialIds'], 10, '문항별 자료') as $id) {
                if (!is_string($id) || !isset($ids[$id]) || isset($links[$id])) { throw new \DomainException('문항에서 참조한 자료가 없거나 중복됩니다.'); }
                $links[$id] = true;
            }
            foreach ([$prompt, ...$probes] as $question) {
                $question = self::words($question, 500, '질문');
                $normalized = AssignmentInput::comparable($question);
                if ($normalized === '' || isset($questions[$normalized]) || AssignmentInput::leaks($question, $sentences)) {
                    throw new \DomainException('공통·보충 질문이 중복되었거나 비공개 자료·채점 기준을 노출합니다.');
                }
                $questions[$normalized] = true;
            }
        }
        if (!$used || array_keys($used) !== array_keys($targets)) {
            throw new \DomainException('문항의 순서와 개수는 루브릭의 공통 질문 순서와 일치해야 합니다.');
        }
        return $tasks;
    }

    /** Apply native editor changes to their existing question slots before validating the material links. */
    public static function edited(array $tasks, array $criteria, array $materials, string $private, string $mode): array|\WP_Error
    {
        foreach ($tasks['problems'] as &$p) {
            if (!preg_match('/^c(\d+)t(\d+)$/D', $p['target'], $m)) { continue; }
            $pair = $criteria[(int)$m[1]-1]['coreQuestions'][(int)$m[2]-1] ?? null;
            if (!$pair) { continue; }
            $p['prompt'] = $pair['question'];
            if (($pair['followUp'] ?? '') !== ($p['followUps'][0] ?? '')) {
                array_shift($p['followUps']);
                if (($pair['followUp'] ?? '') !== '') { array_unshift($p['followUps'], $pair['followUp']); }
            }
        }
        unset($p);
        try { return self::validate($tasks, $criteria, $materials, $private, $mode); }
        catch (\DomainException $e) { return new \WP_Error('essay_oral_tasks', $e->getMessage(), ['status'=>400]); }
    }
}

