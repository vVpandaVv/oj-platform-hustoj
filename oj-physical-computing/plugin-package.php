<?php
declare(strict_types=1);
return [
    'id' => 'oj-physical-computing', 'name' => '피지컬 컴퓨팅', 'version' => '1.2.0-rc.1',
    'main_file' => 'oj-physical-computing.php', 'requires' => ['oj-platform:^2.18.0'],
    'soft_requires' => [], 'provides' => ['physical_computing_practice', 'physical_computing_assessment'],
];
