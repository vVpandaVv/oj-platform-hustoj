<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AccessRouter\Contract;

/** Safe read-only view state for a registered page, never a second redirect or credential. */
final class LoginReturnLocation
{
    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const PAGE = '/^(?:0|[1-9][0-9]{0,5})$/D';
    private const KEY = '/^[a-z0-9][a-z0-9_-]{0,47}$/D';

    /** @param array<string, mixed> $query */
    public static function build(RouteMatch $match, string $path, array $query): string
    {
        $rules = match ($match->route()->key()) {
            'groups.show', 'console.groups.gradebook' => [
                'matrix_size' => '/^(?:10|20|30|40|50|100)$/D', 'matrix_students' => self::PAGE,
                'matrix_activities' => self::PAGE, 'assessment_page' => self::PAGE,
            ],
            'classes.show' => ['type' => '/^problems$/D'],
            'problems.index' => ['page' => self::PAGE, 'offset' => self::PAGE],
            'problems.show', 'submissions.form.problem', 'submissions.problem', 'quizzes.show',
            'quizzes.attempt', 'quizzes.result' => [
                'class_id' => self::ID, 'contest_id' => self::ID, 'contest_problem_number' => self::ID,
            ],
            'addon.readcontents_library.topic' => ['lesson_id' => self::ID],
            'addon.oj_code_arena.play' => ['session' => self::ID],
            'addon.oj_os_lab.learn' => ['mode' => self::KEY, 'exercise' => self::KEY, 'device' => self::KEY, 'memory' => self::KEY],
            'addon.oj_network_lab.learn' => ['course' => self::KEY, 'exercise' => self::KEY, 'scenario' => self::KEY],
            'addon.oj_primm.learn' => ['activity' => self::ID],
            'addon.oj_essay_interview.student' => ['assignment_id' => self::ID],
            'addon.oj_physical_computing.learn', 'addon.oj_physical_computing.lessons',
            'addon.oj_physical_computing.practice_alias', 'addon.oj_physical_computing.samples' => [
                'exerciseId' => self::ID, 'assignmentId' => self::ID, 'mbView' => self::KEY, 'mbBefore' => self::ID,
                'ref' => '/^(?:lesson|class|problem):[1-9][0-9]{0,9}$/D',
            ],
            default => [],
        };
        $view = [];
        foreach ($rules as $key => $pattern) {
            $value = $query[$key] ?? null;
            if ((is_string($value) || is_int($value)) && preg_match($pattern, (string) $value) === 1) {
                $view[$key] = (string) $value;
            }
        }

        return $path . ($view === [] ? '' : '?' . http_build_query($view, '', '&', PHP_QUERY_RFC3986));
    }
}
