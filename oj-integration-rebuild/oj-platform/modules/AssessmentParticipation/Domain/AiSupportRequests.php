<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain;

final class AiSupportRequests
{
    public static function matches(array $request):bool
    {
        $key=(string)($request['key']??'');
        if(($request['kind']??'')==='action'&&in_array($key,['oj_ai_feedback_generate','oj_learning_assistance','oj_problem_ai_generate'],true)){return true;}
        // Server-derived registered route/action names, never a client-supplied purpose flag.
        return preg_match('/(?:^|[.\/])(?:ai|chat|tutor|hint|completion|copilot|feedback)(?:[.\/]|$)/i',$key)===1;
    }
}
