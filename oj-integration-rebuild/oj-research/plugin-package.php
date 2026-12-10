<?php
declare(strict_types=1);
return [
    'slug' => 'oj-research',
    'main_file' => 'oj-research.php',
    'version' => '1.5.1',
    'requires_plugins' => ['oj-platform'],
    'requires_platform' => '^2.18.4',
    'requires_addon_api' => '>=1.16.0 <2.0.0',
    'include' => ['oj-research.php', 'plugin-package.php', 'README.md', 'CHANGELOG.md', 'src', 'config', 'assets'],
];
