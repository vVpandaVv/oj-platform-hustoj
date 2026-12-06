<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Ui\View\AssessmentPhases;
use CodingPanda\OjPlatform\Ui\View\AssessmentShell;

final class QuizAssessmentReceipts
{
    public static function phases(int $id, bool $published, string $active): string
    {
        $base = '/oj-console/quizzes/'.$id;
        // D-015 standard phase names.
        $links = ['개요'=>$base.'/statistics?assessment=overview','활동 설계'=>$base.'/edit'];
        if ($published) { $links += ['제출 현황'=>$base.'/statistics?assessment=receipts','보고서'=>$base.'/statistics']; }
        return AssessmentPhases::nav($links,$active);
    }

    public static function render(int $id, array $data, array $names, bool $list, int $selected, int $actor): string
    {
        $published = $data['published'];
        $draft = $data['draft'];
        $title = ($draft ?? $published)?->definition()->title() ?? $data['problem']->title();
        $base = '/oj-console/quizzes/'.$id.'/statistics?assessment=receipts';
        $counts = $data['counts'];
        $html = '<header class="ojp-page-header"><div>'.AssessmentShell::breadcrumb('/oj-console/quizzes','퀴즈 목록',$list?'제출 현황':'개요')
            .'<h1>'.self::e($title).'</h1></div>'.AssessmentShell::button($actor).'</header>'
            .self::phases($id,(bool)$published,$list?'제출 현황':'개요');
        if (!$list) {
            return $html.'<section class="ojp-section"><h2>개요</h2><p>연결 문제 #'.$id.' · '.self::e($data['problem']->title()).'</p>'
                .($draft ? '<p>초안 · '.$draft->definition()->questionCount().'문항</p>' : '')
                .($published ? '<p>현재 게시 v'.$published->revisionNumber().' · '.self::e($published->definition()->title()).' · '
                    .$published->definition()->questionCount().'문항</p>' : '<p>게시 전</p>')
                .'<p><a class="ojp-action-link" href="'.$base.'">전체 버전 제출 '.$counts['attempts'].'회 · '.$counts['people'].'명</a></p></section>';
        }
        $html .= '<section class="ojp-section ojp-assessment-receipt"><h2>제출 현황</h2><p>전체 게시 버전 · 학생 제출 '
            .$counts['attempts'].'회 · 제출자 '.$counts['people'].'명</p><div class="ojp-table-wrap"><table class="ojp-table">'
            .'<thead><tr><th>제출자</th><th>응시</th><th>게시 버전</th><th>제출 시각 (UTC)</th><th>제출물</th></tr></thead><tbody>';
        foreach ($data['rows'] as $row) {
            $attempt = (int)$row['id'];
            $uid = (int)$row['user_id'];
            $identity = $names[$uid] ?? null;
            $html .= '<tr id="quiz-receipt-'.$attempt.'"><th scope="row">'.self::e($identity
                ? $identity->displayName().' ('.$identity->userLogin().')' : '사용자 #'.$uid).'</th><td>#'.$attempt
                .($row['attempt_kind'] === 'replacement' ? ' · 대체 응시' : '').'</td><td>v'.(int)$row['revision_no'].'</td><td>'
                .self::e($row['submitted_at']).'</td><td><a class="ojp-action-link" href="'.$base.'&amp;receipt_page='.$data['page'].'&amp;attempt='.$attempt.'#quiz-receipt-'.$attempt.'">제출 답안 보기</a>';
            if ($selected === $attempt) {
                if ($data['answers'] === null) { $html .= '<p>제출 답안을 열 수 없습니다.</p>'; }
                else {
                    $html .= '<dl>';
                    foreach ($data['answers'] as $a) {
                        $html .= '<dt>'.self::e($a['question']).'</dt><dd><pre>'.self::e($a['answer'] === '' ? '응답 없음' : $a['answer']).'</pre></dd>';
                    }
                    $html .= '</dl>';
                }
            }
            $html .= '</td></tr>';
        }
        $html .= ($data['rows'] ? '' : '<tr><td colspan="5">제출된 응시가 없습니다.</td></tr>').'</tbody></table></div>';
        if ($data['pages'] > 1) {
            $page = $data['page'];
            $html .= '<nav class="ojp-pagination" aria-label="접수 페이지">'.($page > 1 ? '<a href="'.$base.'&amp;receipt_page='.($page-1).'">이전</a> ' : '')
                .$page.' / '.$data['pages'].($page < $data['pages'] ? ' <a href="'.$base.'&amp;receipt_page='.($page+1).'">다음</a>' : '').'</nav>';
        }
        return $html.'</section>';
    }

    /** D-016 printed sheet for an auto-graded quiz: score and per-question result, no approval states. */
    public static function sheet(\CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttempt $attempt,
        \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision $revision, string $student, string $today, string $submitted, callable $score): string
    {
        $items = [];
        foreach ($attempt->items() as $item) { $items[$item->questionId()] = $item; }
        $html = '<article class="ojp-report-sheet"><header class="ojp-report-sheet__head"><div><p class="ojp-report-sheet__meta">퀴즈 · 게시 v'
            .$revision->revisionNumber().'</p><h2>'.self::e($revision->definition()->title()).'</h2></div>'
            .'<div class="ojp-report-sheet__student">'.self::e($student).'</div></header>'
            .'<div class="ojp-report-sheet__score"><span>점수</span><strong>'.self::e($score($attempt->score()).' / '.$score($attempt->maxScore())).'</strong></div>'
            .'<table><thead><tr><th>문항</th><th>결과</th><th>점수</th></tr></thead><tbody>';
        $number = 0;
        foreach ($revision->definition()->questions() as $question) {
            $item = $items[$question->id()] ?? null;
            if (!$item && !$question->isEnabled()) { continue; }
            ++$number;
            $answered = $item && $item->hasAnswer();
            $html .= '<tr><td>'.$number.'. '.self::e($question->title()).'</td><td>'
                .($item && $item->isCorrect() ? '정답' : ($answered ? '오답' : '응답 없음')).'</td><td>'
                .self::e($score($item ? $item->pointsAwarded() : 0.0).' / '.$score($question->points())).'</td></tr>';
        }
        $html .= '</tbody></table>';
        foreach (['피드백','잘한 점','다음에 해볼 것','종합 의견'] as $label) {
            $html .= '<section class="ojp-report-sheet__section"><h3>'.$label.'</h3><p class="ojp-report-sheet__empty">작성하지 않음</p></section>';
        }
        return $html.'<footer class="ojp-report-sheet__foot"><span>작성일 '.self::e($today).'</span><span>자동 채점 · 제출 '
            .self::e($submitted).'</span></footer></article>';
    }

    public static function reportToken(int $attempt, int $student, int $revision, float $score, float $maximum, string $started, ?string $submitted): string
    {
        return hash('sha256', json_encode([$attempt,$student,$revision,$score,$maximum,$started,$submitted], JSON_THROW_ON_ERROR));
    }

    public static function workSnapshot(\CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttempt $attempt,
        \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision $revision): string
    {
        $items = [];
        foreach ($attempt->items() as $item) {
            $items[] = [$item->questionId(),$item->choiceId(),$item->selectedChoiceIds(),$item->answerText(),$item->isCorrect(),$item->pointsAwarded()];
        }
        return hash('sha256', json_encode([$attempt->id(),$attempt->userId(),$attempt->revisionId(),$attempt->status(),$attempt->attemptKind(),
            $attempt->score(),$attempt->maxScore(),$attempt->submittedAt(),$revision->contentHash(),$items], JSON_THROW_ON_ERROR));
    }

    /** Only the submitted answer/selected choices, never correct-answer keys or teacher examples. */
    public static function studentWork(\CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttempt $attempt,
        \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision $revision, string $student): array
    {
        $items = [];
        foreach ($attempt->items() as $item) { $items[$item->questionId()] = $item; }
        $sections = [];
        foreach ($revision->definition()->questions() as $question) {
            $item = $items[$question->id()] ?? null;
            if (!$item && !$question->isEnabled()) { continue; }
            $answer = $item?->answerText() ?? '';
            if ($question->type() !== 'short_answer') {
                $selected = $item ? ($item->selectedChoiceIds() ?: [$item->choiceId()]) : [];
                $choices = [];
                foreach ($question->choices() as $choice) {
                    if (in_array($choice->id(), $selected, true)) { $choices[] = $choice->label().' '.$choice->body(); }
                }
                $answer = implode(', ', $choices);
            }
            $sections[] = ['label'=>$question->title(), 'text'=>$answer === '' ? '응답 없음' : $answer];
        }
        return ['student'=>$student, 'activity'=>$revision->definition()->title().' · 게시 v'.$revision->revisionNumber().' · 응시 #'.$attempt->id(), 'sections'=>$sections];
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
