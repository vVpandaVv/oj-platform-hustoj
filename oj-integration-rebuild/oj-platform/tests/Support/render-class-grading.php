<?php
declare(strict_types=1);

// Use the original SQL/source/permission regression data with the production view.
ob_start();
require dirname(__DIR__).'/Integration/class-teacher-assessment.php';
ob_end_clean();
$state = $assessment->teacher(10,1);
$grade = \CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentView::teacher(
    $classReport,$state,'/save','<input type="hidden" name="nonce" value="fixture-only">','',
    'grading','/resources/features/assessment-report/report.js',
    ['style'=>'/resources/features/assessment-report/class-assessment.css']);
echo 'OJ_CLASS_FIXTURE:'.json_encode(['grading'=>$grade,'report'=>$reportHtml],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
