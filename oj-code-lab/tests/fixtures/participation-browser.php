<?php
/* SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);
// Persistent isolated SQLite. Only WP identity/nonce, SDK context and SQL dialect are test boundaries.
define('OJ_CODE_LAB_PARTICIPATION_FIXTURE_ONLY',true);
$argv[]='--sql';require dirname(__DIR__).'/participation.php';
as_user(1);\OjCodeLab\Projects\Sample_Projects::restore_missing();
$template=\OjCodeLab\Projects\Project_Repository::find_sample('number-guess-v1');
$policy=\CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy::defaults();
$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',time()+3600);
$gateway->savePolicy(1,\OjCodeLab\Addon\Participation::scope($template,true),$policy,0,'browser-draft-policy');
$assigned=data(\OjCodeLab\Rest\Controllers\Project_Teacher_Controller::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>'7','settings'=>['dueAt'=>null,'maxSubmissions'=>3]])));
$project=\OjCodeLab\Projects\Project_Repository::find($assigned['id']);
as_user(10);
echo json_encode(['ready'=>true,'id'=>$project['id'],'scope'=>\OjCodeLab\Addon\Participation::scope($project)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";flush();
while(($line=fgets(STDIN))!==false){
    try{
        $q=json_decode($line,true,64,JSON_THROW_ON_ERROR);as_user(($q['teacher']??false)?1:10);$payload=$q['payload']??[];$action=$q['action'];
        $result=match($action){
            'show'=>\OjCodeLab\Rest\Controllers\Project_Student_Controller::show(req(['id'=>$project['id']])),
            'start'=>\OjCodeLab\Rest\Controllers\Project_Student_Controller::start(req(['id'=>$project['id']]+$payload)),
            'save'=>\OjCodeLab\Rest\Controllers\Project_Student_Controller::save(req(['id'=>$project['id']]+$payload)),
            'submit'=>\OjCodeLab\Rest\Controllers\Project_Student_Controller::submit(req(['id'=>$project['id']]+$payload)),
            'policy'=>$gateway->policy(get_current_user_id(),$payload['scope']),
            'state'=>$gateway->state(get_current_user_id()),
            'events'=>$gateway->events(get_current_user_id(),$payload['participationId'],$payload['batch']),
            'monitor'=>$gateway->monitor(get_current_user_id(),$payload['scope'],$payload['query']??[]),
            'command'=>$gateway->command(get_current_user_id(),$payload),
            'inspect'=>['native'=>\OjCodeLab\Projects\Work_Repository::find($project['internalId'],10),'lease'=>$service->state(10),'submissions'=>(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_project_submissions')],
            default=>throw new DomainException('Unknown fixture operation',400),
        };
        if($result instanceof WP_Error){$response=['status'=>status($result),'data'=>['code'=>$result->code,'message'=>$result->message]];}
        else $response=['status'=>200,'data'=>$result instanceof WP_REST_Response?$result->get_data():$result];
    }catch(Throwable $e){$response=['status'=>in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():500,'data'=>['message'=>$e->getMessage(),'type'=>get_class($e)]];}
    echo json_encode($response,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";flush();
}
