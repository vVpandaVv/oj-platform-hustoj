<?php
declare(strict_types=1);
$core=getenv('OJ_PLATFORM_ROOT')?:dirname(__DIR__,2);
ob_start();try{require $core.'/tests/Unit/group-workspace-assessments.php';}finally{ob_end_clean();}
$content=$studentHtml.'<section><h2>계정 화면 모드</h2>'.\CodingPanda\OjPlatform\Ui\Component\ColorSchemeChoice::render().'</section>';
echo 'OJ_CORE_CONTROL_FIXTURE:'.json_encode(['html'=>$content,'source'=>'modules/Groups/Presentation/WorkspaceAssessmentView.php::report, original isolated GroupWorkspaceAssessments service fixture; ColorSchemeChoice::render'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
