<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizChoice;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizDefinition;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizResultPolicy;
use DomainException;

final class SharedQuizDefinition
{
    public static function export(QuizDefinition $quiz): array
    {
        $questions = [];
        foreach ($quiz->questions() as $question) {
            $choices = [];
            foreach ($question->choices() as $choice) {
                $choices[] = [$choice->label(), $choice->body(), $choice->isCorrect(), $choice->sortOrder(), $choice->isEnabled()];
            }
            $questions[] = ['title' => $question->title(), 'body' => $question->body(), 'type' => $question->type(),
                'explanation' => $question->explanation(), 'points' => $question->points(), 'sort' => $question->sortOrder(),
                'enabled' => $question->isEnabled(), 'choices' => $choices, 'answers' => $question->acceptedAnswers()];
        }
        $config = $quiz->config();
        $config['results_available_at'] = null;
        return $config + ['questions' => $questions];
    }

    public static function restore(array $data): QuizDefinition
    {
        $keys = new QuizKeyFactory();
        $questions = [];
        if (!is_array($data['questions'] ?? null) || !array_is_list($data['questions']) || count($data['questions']) > 50) {
            throw new DomainException('퀴즈 문항 목록을 확인해 주세요.');
        }
        foreach ($data['questions'] as $question) {
            $choices = [];
            if (!is_array($question['choices'] ?? null) || !array_is_list($question['choices'])) {
                throw new DomainException('퀴즈 선택지 목록을 확인해 주세요.');
            }
            foreach ($question['choices'] as $entry) {
                if (!is_array($entry) || !array_is_list($entry) || count($entry) !== 5) {
                    throw new DomainException('퀴즈 선택지 형식을 확인해 주세요.');
                }
                $choices[] = new QuizChoice(0, $keys->uuid(), ...$entry);
            }
            $questions[] = new QuizQuestion(0, $keys->uuid(), $question['title'], $question['body'],
                $question['type'], $question['explanation'], $question['points'], $question['sort'],
                $question['enabled'], $choices, $question['answers']);
        }
        return new QuizDefinition($data['title'], $data['description'], $data['attempt_limit'],
            QuizResultPolicy::from($data['result_policy']), $data['results_available_at'], $data['public_statistics'],
            $data['protect_published'], $data['enabled'], $questions, true);
    }
}
