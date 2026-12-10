<?php
declare(strict_types=1);

return [
    'id' => 'oj-essay-interview',
    'name' => 'OJ 논술 문답 평가',
    'version' => '2.16.12',
    'main_file' => 'oj-essay-interview.php',
    'requires' => ['oj-platform:^2.18.4'],
    'soft_requires' => [],
    'provides' => ['essay_interview_assessment'],
];
